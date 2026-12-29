// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * The free-talk dialogue source of an AI character: the room's
 * viewer loads it for a character whose launch data carries this brain's config, and calls createSource().
 *
 * Each turn goes to the server (vrroomcharacter_ai_start / _say), which asks the site's AI, keeps the count and decides
 * the ending; the browser never claims one. Speech is optional: the site's speech server through
 * vrroomcharacter_ai_speak / _transcribe, or the browser's own speech when the site allows it.
 *
 * @module     vrroomcharacter_ai/source-lazy
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import ModalEvents from 'core/modal_events';
import ModalSaveCancel from 'core/modal_save_cancel';
import Policy from 'core_ai/policy';
import PolicyModal from 'core_ai/policymodal';
import {getPolicyStatus as serverPolicyStatus} from 'core_ai/repository';
import {getString} from 'core/str';
import {add as addToast, addToastRegion} from 'core/toast';
import {createEar} from 'vrroomcharacter_ai/ear-lazy';
import {playLine, rateFor} from 'vrroomcharacter_ai/player-lazy';
import {goUpInSmoke} from 'vrroomcharacter_ai/smoke-lazy';
import {toWav} from 'vrroomcharacter_ai/wav-lazy';

/** Longest recording, in ms from the first word (the server takes 20 s). */
const MAX_RECORDING = 15000;
/** How long (ms) to wait for the first word, when the microphone opened by itself; else MAX_RECORDING. */
const QUIET_WAIT = 8000;
/** What is sent begins so long (ms) before the first word, and ends so long after the last. */
const AROUND_SPEECH = 500;
/** Silence after speech that ends a recording, in ms. */
const SILENCE_END = 1500;
/** How often (ms) a recording is looked at for silence. Not with the frames: a slow room draws one in seconds, a headset none. */
const LOOK = 250;
/** How long (ms) the browser's speech recognition may take to begin: without HTTPS, and with (it may ask the student first). */
const RECOGNITION_HTTP = 5000;
const RECOGNITION_BEGIN = 30000;
/** How often, and how many times, to ask the server whether it has stored the policy acceptance. */
const POLICY_POLL_MS = 250;
const POLICY_POLLS = 40;
/** Most places sent with a turn (the server reads no more). */
const MAX_PLACES = 40;
/** The answer that says: what the student has just done has not reached the server. Asked again after so long (ms) each time. */
const STORY_BEHIND = 'error:storybehind';
const STORY_PAUSES = [1000, 1500, 2500];
/** The sessionStorage key, before the person's id and the notice's: they agreed to the microphone notice. */
const CONSENT_KEY = 'vrroomcharacter_ai_micconsent';

/** The sessionStorage key, before the person's id: how loud they were the last few times, and how many times that is. */
const LOUDNESS_KEY = 'vrroomcharacter_ai_loudness_';
const LOUDNESS_TIMES = 5;

/** How long (ms) a word about the microphone stays. */
const MIC_TOLD = 8000;
/** What went wrong with the microphone, by the browser's names for it (getUserMedia()'s, then speech recognition's): a string. */
const MIC_WRONG = {
    NotAllowedError: 'micblocked',
    SecurityError: 'micblocked',
    NotFoundError: 'micnone',
    NotReadableError: 'micnone',
    'not-allowed': 'micblocked',
    'service-not-allowed': 'micblocked',
    'audio-capture': 'micnone',
    'no-speech': 'micempty',
};

/** Answers that say "not now": the site is being upgraded, its database or the session's lock could not be had. */
const NOT_NOW = ['upgraderunning', 'dbconnectionfailed', 'sessionwaiterr'];

/** The answer that says: others are first. Asked again after this long (ms), up to half as much more by chance. */
const OTHERS_FIRST = 'error:aibusy';
const OTHERS_PAUSE = 1500;
/** A browser without a network fails at once: a request that fails later (ms) may have been let in, and is not sent twice. */
const OTHERS_QUICK = 300;
/** How long (ms) a line is sent again: the viewer gives up after 45 s. */
const OTHERS_PATIENCE = 42000;
/** How often (ms) to look whether the sound was switched off while a voice is waited for or heard. */
const MUTE_LOOK = 500;
/** Seconds a browser's own voice may take to begin. */
const BROWSER_START = 20;
/** The letters it says at the least in a second, or the signs of a writing without spaces. */
const BROWSER_LETTERS = 8;
const BROWSER_SIGNS = 3;
/** Seconds more, to be sure. */
const BROWSER_MORE = 5;
/** After how long (ms) the room is told that others are first. */
const OTHERS_TOLD = 5000;

/** How long (ms) before each further try after one of them; well inside the viewer's 45 s for an answer. */
const AGAIN_AFTER = [3000, 8000];

/**
 * Calls a web service; a native Promise (never chain .finally() onto core/ajax's jQuery promise). What the site refused
 * with "not now" it has not looked at, so it is sent again, twice at most.
 *
 * @param {string} methodname
 * @param {Object} args
 * @param {number[]} [pauses] Before each further try
 * @returns {Promise<Object>}
 */
const call = async(methodname, args, pauses = AGAIN_AFTER) => {
    try {
        return await new Promise((resolve, reject) => {
            Ajax.call([{methodname, args}])[0].then(resolve).catch(reject);
        });
    } catch (error) {
        if (!pauses.length || !error || !NOT_NOW.includes(error.errorcode)) {
            throw error;
        }
    }
    await new Promise((resolve) => setTimeout(resolve, pauses[0]));
    return call(methodname, args, pauses.slice(1));
};

/**
 * The server's turn as the viewer's Turn.
 *
 * @param {Object} turn {text, mood, gesture, point, progress, done ('' | 'goal' | 'effort'), listen, glitch?, counted?,
 *     goals?, hint?, over?}
 * @returns {Object} Turn
 */
const toTurn = (turn) => ({
    text: String(turn.text || ''),
    mood: turn.mood || undefined,
    gesture: turn.gesture || undefined,
    point: turn.point || undefined,
    progress: Math.max(0, Math.min(1, Number(turn.progress) || 0)),
    done: (turn.done === 'goal' || turn.done === 'effort') ? turn.done : false,
    listen: !!turn.listen,
    // Shown first in place of the text, until the student asks for a repeat (repair()).
    glitch: turn.glitch || undefined,
    // The communication strategy the server counted for the student's line.
    counted: turn.counted || undefined,
    // A list of goals: how many are met; a hint outside the role play; the talk over with goals still open.
    goals: turn.goals || undefined,
    hint: turn.hint || undefined,
    over: !!turn.over,
});

/**
 * The places the character may give directions to, from where the visitor stands now; none when the viewer has no such
 * list or it fails, and the talk goes on without.
 *
 * @param {Object} context The viewer's context; places() is optional
 * @returns {Object[]} [{id, name, words}]
 */
const placesNow = (context) => {
    try {
        const places = typeof context.places === 'function' ? context.places() : [];
        return Array.from(places || []).slice(0, MAX_PLACES).map((place) => ({
            id: String(place.id),
            name: String(place.name),
            words: String(place.words ?? ''),
        }));
    } catch (e) {
        window.console.warn('vrroomcharacter_ai: places', e);
        return [];
    }
};

/**
 * Asks the student to accept the site's AI policy, when they have not yet (core's own dialogue).
 *
 * @param {Object} config The launch config
 * @returns {Promise<void>} Resolves once accepted; rejects when declined
 */
const ensurePolicy = async(config) => {
    if (config.policy) {
        return;
    }
    Policy.preconfigurePolicyState(config.userid, false);
    if (await Policy.getPolicyStatus(config.userid)) {
        config.policy = true;
        return;
    }
    const modal = await PolicyModal.create();
    await new Promise((resolve, reject) => {
        let accepted = false;
        modal.getRoot().on(ModalEvents.save, () => {
            accepted = true;
            resolve();
        });
        modal.getRoot().on(ModalEvents.hidden, () => {
            if (!accepted) {
                reject(new Error('AI policy not accepted'));
            }
        });
    });
    // Core's modal stores the acceptance with its own web service call, sent on Save and not awaited: wait until the
    // server has it, or the start call would arrive first and be refused (2026-12-22).
    for (let i = 0; i < POLICY_POLLS; i++) {
        const result = await serverPolicyStatus(config.userid);
        if (result?.status) {
            break;
        }
        await new Promise((resolve) => setTimeout(resolve, POLICY_POLL_MS));
    }
    config.policy = true;
};

/**
 * A short number for a text, another one for another text.
 *
 * @param {string} text
 * @returns {string}
 */
const numberOf = (text) => Array.from(text).reduce((sum, sign) => (sum * 31 + sign.codePointAt(0)) % 4294967291, 7).toString(36);

/**
 * Asks each person once per browser session before the microphone is used, when the site has a consent notice. The next one at
 * the same computer is asked too, and everybody when the notice says something else.
 *
 * @param {string} notice The notice, HTML from the site's settings
 * @param {number} userid Who is signed in
 * @returns {Promise<void>} Resolves when agreed; rejects when not
 */
const ensureConsent = async(notice, userid) => {
    const key = `${CONSENT_KEY}_${userid}_${numberOf(notice || '')}`;
    if (!notice || window.sessionStorage?.getItem(key)) {
        return;
    }
    const modal = await ModalSaveCancel.create({
        title: getString('consenttitle', 'vrroomcharacter_ai'),
        body: notice,
        buttons: {save: getString('consentaccept', 'vrroomcharacter_ai')},
        show: true,
        removeOnClose: true,
    });
    await new Promise((resolve, reject) => {
        let agreed = false;
        modal.getRoot().on(ModalEvents.save, () => {
            agreed = true;
            resolve();
        });
        modal.getRoot().on(ModalEvents.hidden, () => {
            if (!agreed) {
                reject(new Error('Microphone notice declined'));
            }
        });
    });
    window.sessionStorage?.setItem(key, '1');
};

/**
 * Reads a Blob as base64 (no data: prefix).
 *
 * @param {Blob} blob
 * @returns {Promise<string>}
 */
const toBase64 = (blob) => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).replace(/^data:[^,]*,/, ''));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
});

/**
 * Says shortly what is the matter with the microphone, also in full screen. Never throws.
 *
 * @param {string} name A string of this plugin
 * @param {Function} [tell] The room's way to say it where the page is not seen (context.tell()): true when it did
 * @returns {Promise<void>}
 */
const tellOfMicrophone = async(name, tell) => {
    try {
        if (typeof tell === 'function' && tell(await getString(name, 'vrroomcharacter_ai'))) {
            return;
        }
        const full = document.fullscreenElement || document.webkitFullscreenElement;
        if (full && !full.querySelector('.toast-wrapper')) {
            await addToastRegion(full);
        }
        await addToast(getString(name, 'vrroomcharacter_ai'), {type: 'warning', closeButton: true, delay: MIC_TOLD});
    } catch (e) {
        window.console.warn('vrroomcharacter_ai: microphone', e);
    }
};

/**
 * What to say of an error of the microphone or of the speech recognition.
 *
 * @param {Error} e
 * @returns {string} A string of this plugin
 */
const microphoneWords = (e) => {
    const name = MIC_WRONG[e.name] || MIC_WRONG[e.message] || 'micfailed';
    // Without HTTPS browsers keep the microphone to themselves.
    return name === 'micblocked' && window.isSecureContext === false ? 'micnohttps' : name;
};

/**
 * Whether a recording has gone on long enough.
 *
 * @param {number} began When it began, as Date.now()
 * @param {Object|undefined} heard What the ear has heard; none when the browser cannot look
 * @param {boolean} quiet The microphone opened by itself
 * @returns {boolean}
 */
const isOver = (began, heard, quiet) => {
    const now = Date.now();
    if (heard?.first) {
        return now - heard.last > SILENCE_END || now - heard.first >= MAX_RECORDING;
    }
    return now - began >= (quiet && heard && !heard.deaf ? QUIET_WAIT : MAX_RECORDING);
};

/**
 * How loud this person was the last few times they spoke, kept for the browser tab.
 *
 * @param {number} userid
 * @returns {number[]}
 */
const loudnesses = (userid) => {
    try {
        return JSON.parse(window.sessionStorage.getItem(LOUDNESS_KEY + userid)) || [];
    } catch (e) {
        return [];
    }
};

/**
 * How loud this person usually is: the loudest of the last few times; from three on the second, as one may have been a shout.
 *
 * @param {number} userid
 * @returns {number} 0 when that is not known
 */
const usualLoudness = (userid) => {
    const times = loudnesses(userid).sort((a, b) => b - a);
    return times[times.length > 2 ? 1 : 0] ?? 0;
};

/**
 * Remembers how loud this person was.
 *
 * @param {number} userid
 * @param {number|null} loud null: what is known of them no longer holds
 */
const keepLoudness = (userid, loud) => {
    try {
        window.sessionStorage.setItem(LOUDNESS_KEY + userid,
            JSON.stringify(loud === null ? [] : [...loudnesses(userid), loud].slice(-LOUDNESS_TIMES)));
    } catch (e) {
        // Without storage every phrase is measured against the room only.
    }
};

/**
 * Records the student until they stop, fall silent after speaking, say nothing at all, or have spoken for MAX_RECORDING.
 *
 * @param {Object} control {stop: function|null, closed: boolean}; stop is set while recording
 * @param {boolean} quiet The microphone opened by itself
 * @param {number} usual How loud the student usually is; 0 when that is not known
 * @returns {Promise<Object>} {blob (empty when nobody spoke, or the talk was closed before it began), from, to (ms into it: they
 *     speak between these), loud (how loud they were), faint (somebody spoke, not as loud as the student usually is)}
 */
const record = async(control, quiet, usual) => {
    const stream = await navigator.mediaDevices.getUserMedia({audio: true});
    if (control.closed) {
        // Closed while the browser asked for the microphone.
        stream.getTracks().forEach((t) => t.stop());
        return {blob: new Blob([])};
    }
    const recorder = new MediaRecorder(stream);
    const chunks = [];
    const ear = createEar(stream, usual);
    const began = Date.now();
    let looking = null;
    let heard;
    const done = new Promise((resolve) => {
        recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
        recorder.onstop = () => {
            clearInterval(looking);
            // The last word may have come since the last look.
            heard = ear?.look();
            stream.getTracks().forEach((t) => t.stop());
            ear?.close();
            resolve(new Blob(chunks, {type: recorder.mimeType || 'audio/webm'}));
        };
    });
    const stop = () => recorder.state === 'recording' && recorder.stop();
    control.stop = stop;
    recorder.start();
    looking = setInterval(() => {
        if (isOver(began, ear?.look(), quiet)) {
            stop();
        }
    }, LOOK);
    const blob = await done;
    control.stop = null;
    if (heard && !heard.deaf && !heard.first) {
        // Speech recognition makes words of silence and noise.
        return {blob: new Blob([]), faint: heard.faint};
    }
    return heard?.first ? {blob, loud: heard.loud, from: Math.max(0, heard.first - began - AROUND_SPEECH),
        to: heard.last - began + AROUND_SPEECH} : {blob};
};

/**
 * The browser's speech recognition, one utterance.
 *
 * @param {string} lang BCP 47 tag
 * @param {Object} control {stop: function|null}
 * @returns {Promise<string>}
 */
const recogniseInBrowser = (lang, control) => new Promise((resolve, reject) => {
    const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!Recognition) {
        reject(new Error('No speech recognition in this browser'));
        return;
    }
    const recognition = new Recognition();
    recognition.lang = lang;
    recognition.interimResults = false;
    recognition.maxAlternatives = 1;
    let text = '';
    const http = window.isSecureContext === false;
    // Some browsers neither begin nor say why not.
    const begin = setTimeout(() => {
        recognition.abort();
        reject(new Error(http ? 'not-allowed' : 'Speech recognition did not begin'));
    }, http ? RECOGNITION_HTTP : RECOGNITION_BEGIN);
    recognition.onstart = () => clearTimeout(begin);
    recognition.onresult = (e) => {
        text = Array.from(e.results).map((r) => r[0].transcript).join(' ');
    };
    recognition.onerror = (e) => {
        clearTimeout(begin);
        reject(new Error(e.error || 'Speech recognition failed'));
    };
    recognition.onend = () => {
        clearTimeout(begin);
        control.stop = null;
        resolve(text.trim());
    };
    control.stop = () => recognition.stop();
    recognition.start();
});

/**
 * How this browser can listen to the student, as the site has it.
 *
 * @param {Object} speech The launch config's
 * @returns {Object} {serverListen, browserListen}
 */
const waysToListen = (speech) => {
    const canRecord = !!(navigator.mediaDevices?.getUserMedia && window.MediaRecorder);
    const canRecognise = !!(window.SpeechRecognition || window.webkitSpeechRecognition);
    return {
        serverListen: speech.listen === 'server' && canRecord,
        browserListen: (speech.listen === 'browser' || (speech.listen === 'server' && speech.browserfallback)) && canRecognise,
    };
};

/**
 * Asks on the page all that a talk by voice will need, before a headset hides the page: the AI policy, the notice about the
 * microphone, and the browser's own question for it.
 *
 * @param {Object[]} configs The launch configs of the activity's characters
 * @returns {Promise<boolean>} Whether the student can talk by voice; rejects when they declined
 */
export const prepare = async(configs) => {
    const config = configs[0];
    const speech = config?.speech || {};
    const {serverListen, browserListen} = waysToListen(speech);
    if (!serverListen && !browserListen) {
        return false;
    }
    await ensurePolicy(config);
    configs.forEach((one) => {
        one.policy = true;
    });
    await ensureConsent(speech.consent, config.userid);
    const stream = await navigator.mediaDevices.getUserMedia({audio: true});
    stream.getTracks().forEach((t) => t.stop());
    return true;
};

/**
 * Makes the free-talk source for one AI character.
 *
 * @param {Object} config The brain's launch config (brain::launch_config())
 * @param {Object} context {cmid, attemptid (0 in a teacher's preview), characterid, sceneid, name, preview,
 *     opening? (the line its script opens with now),
 *     hold? (fn), places? (fn), muted? (fn),
 *     tell? (fn(text): says it in the room, where the page is not seen, as in a headset; true when it did),
 *     waiting? (fn: others are first; called again and again after 5 s of it),
 *     sounding? (fn(seconds): the line's voice lives, and its next sign comes within so many seconds, 5 when it does not say)}
 * @returns {Object} {start, say, goOn, repair, hush, close, hint?, listen?, speak?}
 */
export const createSource = (config, context) => {
    const speech = config.speech || {};
    let conversationid = 0;
    let closed = false;
    // Speaking: the line being spoken, how much of it has been heard, and how to stop it.
    let speaking = null;
    const recording = {stop: null, closed: false};

    const stopSpeaking = () => {
        if (speaking) {
            speaking.cancel();
        }
    };

    /**
     * How many characters of the last line had been spoken when the student cut in; -1 when it was not being spoken, or when
     * its voice had not come yet: a student who has read it and answers interrupts nobody.
     *
     * @returns {number}
     */
    const interruptedAt = () => {
        if (!speaking || speaking.finished || !speaking.sounding) {
            return -1;
        }
        return speaking.heard;
    };

    /**
     * Sends the student's line until it is answered: while others are first it is sent again, over a short gap in the network
     * too. The server says when it would take too long.
     *
     * @param {Object} line The arguments
     * @param {string} method The web service
     * @returns {Promise<Object>} The turn
     */
    const untilAnswered = async(line, method = 'vrroomcharacter_ai_say') => {
        const from = Date.now();
        for (let refused = false; ; refused = true) {
            const sent = Date.now();
            try {
                return await call(method, line);
            } catch (error) {
                const code = error && error.errorcode;
                const gap = refused && !code && Date.now() - sent < OTHERS_QUICK;
                if (closed || (code !== OTHERS_FIRST && !gap) || Date.now() - from > OTHERS_PATIENCE) {
                    throw error;
                }
            }
            if (Date.now() - from >= OTHERS_TOLD && typeof context.waiting === 'function') {
                context.waiting();
            }
            await new Promise((resolve) => setTimeout(resolve, OTHERS_PAUSE * (1 + Math.random() / 2)));
            if (closed) {
                throw new Error('The conversation was closed');
            }
        }
    };

    /**
     * Begins the talk the page's story is at. The room sends what the student did every two seconds, so the server may not know of
     * it yet: then it is asked again, and at last it decides by what it knows.
     *
     * @returns {Promise<Object>} {conversationid, turn}
     */
    const begin = async() => {
        for (let tries = 0; ; tries++) {
            const asksagain = tries < STORY_PAUSES.length;
            try {
                return await call('vrroomcharacter_ai_start', {
                    cmid: context.cmid,
                    attemptid: context.attemptid || 0,
                    characterid: context.characterid,
                    opening: String(context.opening || ''),
                    asksagain,
                });
            } catch (error) {
                if (closed || !asksagain || !error || error.errorcode !== STORY_BEHIND) {
                    throw error;
                }
            }
            await new Promise((resolve) => setTimeout(resolve, STORY_PAUSES[tries]));
        }
    };

    /**
     * Shows the words of the student's line that nobody heard; the answer does not wait for it.
     *
     * @param {Object} result The server's answer; lost: the words
     * @returns {Object} The answer
     */
    const shown = (result) => {
        if (!closed) {
            goUpInSmoke(result.lost, context.tell);
        }
        return result;
    };

    const source = {
        /**
         * Opens a fresh conversation: the AI policy first, when needed.
         *
         * @returns {Promise<Object>} The opening Turn
         */
        async start() {
            // Reading the policy can take a while: hold the viewer's 45 s clock meanwhile (context.hold, mod_vrroom
            // 2026122100+ main f1c33cd2); a viewer without it gets the bare promise. A decline rejects: scripted.
            const policy = ensurePolicy(config);
            await (typeof context.hold === 'function' ? context.hold(policy) : policy);
            const result = await begin();
            conversationid = result.conversationid;
            return toTurn(result.turn);
        },

        /**
         * The student's line; the character's answer.
         *
         * @param {string} text
         * @returns {Promise<Object>} Turn
         */
        async say(text) {
            if (closed || !conversationid) {
                throw new Error('The conversation is not open');
            }
            const interrupted = interruptedAt();
            stopSpeaking();
            const line = {
                conversationid,
                text: String(text).slice(0, config.maxlength || 1000),
                interrupted,
                places: placesNow(context),
            };
            return toTurn(shown(await untilAnswered(line)));
        },

        /**
         * The student has been silent for a while: the author's next line, without the AI.
         *
         * @returns {Promise<Object>} Turn; its text is '' when there is nothing to say
         */
        async goOn() {
            return toTurn(await call('vrroomcharacter_ai_bring', {conversationid, pressed: false}));
        },

        /**
         * The student's answer to a glitch in front of the last line. The AI is not asked: the room has the line and
         * shows it at once.
         *
         * @param {string} text What they said; '' for the room's own button
         * @returns {Promise<Object>} {repair: whether they asked for a repeat; false when they said something else,
         *     counted: the communication strategy counted for it, or ''}
         */
        repair(text) {
            return call('vrroomcharacter_ai_repair', {
                conversationid,
                text: String(text || '').slice(0, config.maxlength || 1000),
            }).then(shown).then((result) => ({repair: !!result.repair, counted: result.counted || ''}));
        },

        /**
         * The room's sound was switched off: silent now, and the talk goes on.
         */
        hush() {
            stopSpeaking();
        },

        /**
         * The bubble closed: stop speaking and listening. Never throws.
         */
        close() {
            closed = true;
            recording.closed = true;
            try {
                stopSpeaking();
                recording.stop?.();
            } catch (e) {
                window.console.warn('vrroomcharacter_ai: close', e);
            }
        },
    };

    if (config.hint) {
        /**
         * The student pressed Hint: the character brings up what comes next.
         *
         * @returns {Promise<Object>} Turn
         */
        source.hint = async() => {
            if (closed || !conversationid) {
                throw new Error('The conversation is not open');
            }
            stopSpeaking();
            return toTurn(await untilAnswered({conversationid, pressed: true}, 'vrroomcharacter_ai_bring'));
        };
    }

    if (speech.speak === 'server' || speech.speak === 'browser') {
        const pace = Number(speech.pace) || 0;
        const speakOnServer = (state) => playLine((chunk) => call('vrroomcharacter_ai_speak', {conversationid, chunk}),
            state, pace, state.manner);

        const speakInBrowser = (state, text) => new Promise((resolve, reject) => {
            if (!window.speechSynthesis) {
                reject(new Error('No speech synthesis in this browser'));
                return;
            }
            state.browser = true;
            const utterance = new SpeechSynthesisUtterance(text);
            utterance.lang = speech.lang || document.documentElement.lang || 'en';
            utterance.rate = rateFor('', 0, pace, state.manner);
            utterance.onboundary = (e) => {
                state.heard = e.charIndex;
                // Some voices tell of sentences only, and none makes the time given at the start any shorter.
                if (e.name === 'word' && ++words > 1 && Date.now() > until - BROWSER_MORE * 1000) {
                    state.alive();
                }
            };
            // Many browsers' voices tell nothing between their start and their end.
            state.alive(BROWSER_START);
            utterance.onstart = () => {
                state.sounding = true;
                const letters = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}]/u.test(text)
                    ? BROWSER_SIGNS : BROWSER_LETTERS;
                until = Date.now() + (text.length / letters / utterance.rate + BROWSER_MORE) * 1000;
                state.alive(Math.ceil((until - Date.now()) / 1000));
            };
            let until = 0;
            let words = 0;
            utterance.onend = resolve;
            utterance.onerror = resolve;
            window.speechSynthesis.cancel();
            window.speechSynthesis.speak(utterance);
        });

        /**
         * Speaks a turn's text: the speech server chunk by chunk, else (or when it fails) the browser's voices.
         *
         * @param {Object} turn
         * @returns {Promise<void>}
         */
        source.speak = async(turn) => {
            stopSpeaking();
            if (closed || !turn?.text || (typeof context.muted === 'function' && context.muted())) {
                return;
            }
            // "Could you say that more slowly?": the answer is.
            const manner = turn.counted === 'slower' ? 'slower' : '';
            const state = {heard: 0, finished: false, cancelled: false, manner: manner, cancel: () => {
                state.cancelled = true;
                state.audio?.pause();
                if (state.browser) {
                    window.speechSynthesis?.cancel();
                }
            }, alive: (seconds) => {
                // One that was stopped says nothing more: the room would take it for the line after it.
                if (!state.cancelled && typeof context.sounding === 'function') {
                    context.sounding(seconds);
                }
            }};
            speaking = state;
            // A voice may come late and outlive the room's own patience with it: the sound switch silences it all the same.
            const looking = setInterval(() => {
                if (typeof context.muted === 'function' && context.muted()) {
                    state.cancel();
                }
            }, MUTE_LOOK);
            try {
                if (speech.speak === 'server') {
                    try {
                        await speakOnServer(state);
                    } catch (e) {
                        if (!speech.browserfallback || state.cancelled) {
                            throw e;
                        }
                        await speakInBrowser(state, turn.text);
                    }
                } else {
                    await speakInBrowser(state, turn.text);
                }
            } finally {
                clearInterval(looking);
                state.finished = true;
            }
        };
    }

    const {serverListen, browserListen} = waysToListen(speech);
    if (serverListen || browserListen) {
        // Once the server has failed, the browser listens for the rest of the talk, where it can.
        let serverFailed = false;
        const listenAtServer = async(quiet) => {
            const {blob, from, to, loud, faint} = await record(recording, quiet, usualLoudness(config.userid));
            if (faint && !quiet) {
                // They pressed the button and spoke: they sit further away now, or have another microphone.
                keepLoudness(config.userid, null);
            }
            if (closed || !blob.size) {
                return '';
            }
            const wav = await toWav(blob, from, to);
            const result = await call('vrroomcharacter_ai_transcribe', {
                conversationid,
                mimetype: wav.type,
                audio: await toBase64(wav),
            });
            if (result.text && loud) {
                keepLoudness(config.userid, loud);
            }
            return result.text;
        };
        const listenOnce = async(quiet) => {
            if (serverListen && !serverFailed) {
                try {
                    return await listenAtServer(quiet);
                } catch (e) {
                    if (closed || !browserListen || MIC_WRONG[e.name]) {
                        throw e;
                    }
                    window.console.warn('vrroomcharacter_ai: server speech recognition failed, using the browser', e);
                    serverFailed = true;
                    // What they said is gone.
                    tellOfMicrophone('micagain', context.tell);
                }
            }
            return recogniseInBrowser(speech.lang || 'en', recording);
        };
        /**
         * Records the student's voice and gives the text (the consent notice first, once a session). When nothing comes of it they
         * are told, and can type.
         *
         * @param {Object} [options]
         * @param {boolean} [options.quiet] The microphone opened by itself: that nothing was heard is no news to the student
         * @returns {Promise<string>} '' when nothing was heard
         */
        const listen = async({quiet = false} = {}) => {
            await ensureConsent(speech.consent, config.userid);
            if (closed) {
                return '';
            }
            stopSpeaking();
            try {
                const text = await listenOnce(quiet);
                if (!closed && !text && !quiet) {
                    tellOfMicrophone('micempty', context.tell);
                }
                return text;
            } catch (e) {
                if (quiet && e.message === 'no-speech') {
                    return '';
                }
                if (!closed) {
                    tellOfMicrophone(microphoneWords(e), context.tell);
                }
                throw e;
            }
        };
        listen.stop = () => recording.stop?.();
        source.listen = listen;
    }

    return source;
};
