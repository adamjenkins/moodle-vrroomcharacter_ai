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
 * The microphone and a talk that is closed: see the names of the tests.
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {mock, test} from 'node:test';
import assert from 'node:assert/strict';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

test('a talk closed while the browser asks for the microphone records nothing', async() => {
    let allow = null;
    let stopped = 0;
    let recorded = 0;
    globalThis.window = globalThis;
    Object.defineProperty(globalThis, 'navigator', {configurable: true, value: {mediaDevices: {
        getUserMedia: () => new Promise((resolve) => {
            allow = () => resolve({getTracks: () => [{stop: () => stopped++}]});
        }),
    }}});
    globalThis.MediaRecorder = class {
        state = 'inactive';
        start() {
            recorded++;
            this.state = 'recording';
            setTimeout(() => this.onstop(), 20);
        }
        stop() {
            this.state = 'inactive';
        }
    };
    const source = createSource({policy: true, userid: 5, speech: {listen: 'server'}},
        {cmid: 2, attemptid: 3, characterid: 'c-officer'});
    const heard = source.listen();
    await new Promise((resolve) => setTimeout(resolve, 5));
    source.close();
    allow();
    assert.equal(await heard, '');
    assert.equal(recorded, 0, 'nothing is recorded');
    assert.equal(stopped, 1, 'the microphone is let go');
});

/**
 * A browser that records as they do, WebM, and reads it back as sound; what is sent and what the student is told is kept.
 *
 * @param {Object} change {answer (the web service's), refuses (getUserMedia()'s error), reads (false: cannot decode), secure,
 *     Recognition, fallback, full (the element in full screen), userid, consent (the site's notice)}
 * @returns {Object} {source, sent, told, regions}
 */
const browser = ({answer = () => ({text: 'Hello.'}), refuses = null, reads = true, secure = true, Recognition, fallback = false,
        full = null, userid = 5, consent = ''} = {}) => {
    const sent = [];
    const told = [];
    const regions = [];
    globalThis.window = globalThis;
    globalThis.document = {fullscreenElement: full};
    globalThis.isSecureContext = secure;
    globalThis.SpeechRecognition = Recognition;
    Object.defineProperty(globalThis, 'navigator', {configurable: true, value: {mediaDevices: {
        getUserMedia: () => refuses ? Promise.reject(Object.assign(new Error('No'), {name: refuses}))
            : Promise.resolve({getTracks: () => []}),
    }}});
    globalThis.MediaRecorder = class {
        state = 'inactive';
        mimeType = 'audio/webm;codecs=opus';
        start() {
            this.state = 'recording';
            setTimeout(() => {
                this.ondataavailable({data: new Blob(['WEBM'])});
                this.onstop();
            }, 2);
        }
    };
    globalThis.OfflineAudioContext = class {
        constructor(channels, length, rate) {
            this.rate = rate;
        }
        decodeAudioData() {
            return reads ? Promise.resolve({numberOfChannels: 2, sampleRate: this.rate,
                getChannelData: (i) => Float32Array.from(i ? [0, 1, -1] : [0, 1, 0])}) : Promise.reject(new Error('Unable to decode'));
        }
    };
    globalThis.FileReader = class {
        readAsDataURL(blob) {
            blob.arrayBuffer().then((bytes) => {
                this.result = `data:${blob.type};base64,${Buffer.from(bytes).toString('base64')}`;
                return this.onload();
            });
        }
    };
    globalThis.amdStubs = {
        'core/ajax': {'default': {call: ([{methodname, args}]) => {
            if (methodname !== 'vrroomcharacter_ai_transcribe') {
                return [Promise.resolve({})];
            }
            sent.push(args);
            return [new Promise((resolve) => resolve(answer()))];
        }}},
        'core/str': {getString: (name) => Promise.resolve(name)},
        'core/toast': {
            add: async(message) => told.push(await message),
            addToastRegion: async(parent) => regions.push(parent),
        },
    };
    const source = createSource({policy: true, userid, speech: {listen: 'server', browserfallback: fallback, consent}},
        {cmid: 2, attemptid: 3, characterid: 'c'});
    return {source, sent, told, regions};
};

/** Speech recognition in the browser that hears this, or gives this error. */
const recognition = (text, error = '') => class {
    start() {
        setTimeout(() => {
            if (error) {
                this.onerror({error});
            } else {
                this.onresult({results: text ? [[{transcript: text}]] : []});
            }
            this.onend();
        }, 2);
    }
};

/** What is told comes without being waited for. */
const settled = () => new Promise((resolve) => setTimeout(resolve, 10));

test('what is sent to the speech server is WAV, one channel of 16 bits at 16 kHz, whatever the browser records', async() => {
    const {source, sent, told} = browser();
    assert.equal(await source.listen(), 'Hello.');
    assert.equal(sent[0].mimetype, 'audio/wav');
    const wav = Buffer.from(sent[0].audio, 'base64');
    assert.equal(wav.toString('latin1', 0, 4) + wav.toString('latin1', 8, 16), 'RIFFWAVEfmt ');
    assert.deepEqual([wav.readUInt32LE(4), wav.readUInt16LE(20), wav.readUInt16LE(22), wav.readUInt32LE(24),
        wav.readUInt32LE(28), wav.readUInt16LE(32), wav.readUInt16LE(34)], [wav.length - 8, 1, 1, 16000, 32000, 2, 16]);
    assert.deepEqual([wav.readUInt32LE(40), wav.length], [6, 50]);
    assert.deepEqual([wav.readInt16LE(44), wav.readInt16LE(46), wav.readInt16LE(48)], [0, 32767, -16383]);
    await settled();
    assert.deepEqual(told, []);
});

test('a recording the browser cannot read back goes as it was', async() => {
    const {source, sent} = browser({reads: false});
    assert.equal(await source.listen(), 'Hello.');
    assert.equal(sent[0].mimetype, 'audio/webm;codecs=opus');
    assert.equal(Buffer.from(sent[0].audio, 'base64').toString(), 'WEBM');
});

test('a student is told when nothing comes of the microphone', async() => {
    const down = () => Promise.reject(Object.assign(new Error('The speech service did not work.'), {errorcode: 'error:speechfailed'}));
    for (const [name, change] of [
        ['micfailed', {answer: down}],
        ['micblocked', {refuses: 'NotAllowedError'}],
        ['micnohttps', {refuses: 'NotAllowedError', secure: false}],
        ['micnone', {refuses: 'NotFoundError'}],
        // The microphone is the same for the browser's recognition: it is not asked for a second time.
        ['micblocked', {refuses: 'NotAllowedError', fallback: true, Recognition: recognition('Never heard')}],
    ]) {
        const {source, told} = browser(change);
        await assert.rejects(source.listen());
        await settled();
        assert.deepEqual(told, [name]);
    }
    const {source, told} = browser({answer: () => ({text: ''})});
    assert.equal(await source.listen(), '');
    await settled();
    assert.deepEqual(told, ['micempty']);
});

test('when the server fails, the student is asked to say it again, and the browser listens from then on', async() => {
    const down = () => Promise.reject(new Error('The speech service did not work.'));
    const {source, sent, told} = browser({answer: down, fallback: true, Recognition: recognition('My laptop.')});
    assert.equal(await source.listen(), 'My laptop.');
    assert.equal(await source.listen(), 'My laptop.');
    await settled();
    assert.equal(sent.length, 1);
    assert.deepEqual(told, ['micagain']);
});

test('in full screen it is said there', async() => {
    const full = {querySelector: () => null};
    const {source, told, regions} = browser({answer: () => ({text: ''}), full});
    await source.listen();
    await settled();
    assert.deepEqual([regions, told], [[full], ['micempty']]);
});

/** A promise, or this word when it takes longer than so many ms. */
const within = (promise, ms) => {
    let timer = null;
    return Promise.race([promise, new Promise((resolve) => {
        timer = setTimeout(() => resolve('too late'), ms);
    })]).finally(() => clearTimeout(timer));
};

/**
 * Bug (Chromium, 2026-12-25): six frames were drawn in 16 s. The loudness was looked at once a frame, 43 ms of it, so nobody was
 * heard speaking, and the recording went on to its limit of 15 s.
 */
test('a recording ends soon after the words, however slowly the room is drawn', async() => {
    const {source} = browser();
    const began = Date.now();
    const frames = [];
    globalThis.requestAnimationFrame = (f) => frames.push(setTimeout(f, 700));
    globalThis.cancelAnimationFrame = () => frames.forEach(clearTimeout);
    globalThis.MediaRecorder = class {
        state = 'inactive';
        start() {
            this.state = 'recording';
        }
        stop() {
            this.state = 'inactive';
            this.ondataavailable({data: new Blob(['WEBM'])});
            this.onstop();
        }
    };
    globalThis.AudioContext = class {
        sampleRate = 48000;
        createAnalyser() {
            // Somebody speaks from 0.1 s to 0.5 s; the newest sound comes last.
            return {fftSize: 2048, getFloatTimeDomainData: (data) => data.forEach((value, i) => {
                const at = (Date.now() - began) / 1000 - (data.length - i) / 48000;
                data[i] = at > 0.1 && at < 0.5 ? 0.2 * Math.sin(2 * Math.PI * 140 * at) : 0;
            })};
        }
        createMediaStreamSource() {
            return {connect: () => undefined};
        }
        close() {
            this.closed = true;
        }
    };
    const heard = await within(source.listen(), 4000);
    source.close();
    delete globalThis.AudioContext;
    assert.equal(heard, 'Hello.');
    assert.ok(Date.now() - began > 1500, 'not before the silence was long enough');
});

/** Bug (Chromium over HTTP, 2026-12-25): the browser's recognition gave no sign at all, and the student was told nothing. */
test('without HTTPS the student is told so, also when the browser says nothing', async() => {
    const {source, told} = browser({secure: false, fallback: true, Recognition: class {
        start() {
            this.started = true;
        }
        abort() {
            this.started = false;
        }
    }});
    Object.defineProperty(globalThis, 'navigator', {configurable: true, value: {}});
    const page = createSource({policy: true, userid: 5, speech: {listen: 'server', browserfallback: true}},
        {cmid: 2, attemptid: 3, characterid: 'c'});
    source.close();
    assert.equal(await within(page.listen().catch(() => 'refused'), 7000), 'refused');
    await settled();
    assert.deepEqual(told, ['micnohttps']);
});

/** Bug: the notice was remembered for the browser's tab, so the next student at a shared computer was recorded without it. */
test('each person agrees to the notice, and again when it says something else', async() => {
    const kept = new Map();
    globalThis.sessionStorage = {getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value)};
    const asked = [];
    const speaks = async(userid, consent, agrees = true) => {
        const {source, sent} = browser({userid, consent});
        Object.assign(globalThis.amdStubs, {
            'core/modal_save_cancel': {'default': {create: async({body}) => {
                asked.push([userid, body]);
                return {getRoot: () => ({on: (event, then) => event === (agrees ? 'save' : 'hidden') && setTimeout(then, 1)})};
            }}},
            'core/modal_events': {'default': {save: 'save', hidden: 'hidden'}},
        });
        await (agrees ? source.listen() : assert.rejects(source.listen()));
        return sent.length;
    };
    assert.equal(await speaks(1, 'Your voice goes to A.'), 1);
    assert.equal(await speaks(1, 'Your voice goes to A.'), 1);
    assert.deepEqual(asked, [[1, 'Your voice goes to A.']], 'once a session');
    assert.equal(await speaks(2, 'Your voice goes to A.', false), 0, 'nothing is recorded of who does not agree');
    assert.equal(await speaks(2, 'Your voice goes to A.'), 1);
    assert.equal(await speaks(1, 'Your voice goes to B.'), 1);
    assert.equal(await speaks(1, 'Your voice goes to B.'), 1);
    delete globalThis.sessionStorage;
    assert.deepEqual(asked.slice(1), [[2, 'Your voice goes to A.'], [2, 'Your voice goes to A.'], [1, 'Your voice goes to B.']]);
});

/**
 * Listens in a room that sounds like this, with the clock run by hand.
 *
 * @param {Function} loudness (seconds since the recording began) → the loudness (RMS) then, or [loudness, tone (Hz)]
 * @param {Object} [options] {arg (listen()'s), state (the AudioContext's), stopat (s: the student presses the button), and what
 *     browser() takes}
 * @returns {Promise<Object>} {text, sent (requests), told, took (s), seconds (of sound sent)}
 */
const inRoom = async(loudness, {arg, state = 'running', stopat = 0, ...change} = {}) => {
    const {source, sent, told} = browser(change);
    mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date'], now: 1000000});
    let began = 0;
    let length = 0;
    globalThis.MediaRecorder = class {
        state = 'inactive';
        mimeType = 'audio/webm';
        start() {
            this.state = 'recording';
            began = Date.now();
        }
        stop() {
            this.state = 'inactive';
            length = (Date.now() - began) / 1000;
            this.ondataavailable({data: new Blob(['WEBM'])});
            this.onstop();
        }
    };
    globalThis.OfflineAudioContext = class {
        decodeAudioData() {
            return Promise.resolve({numberOfChannels: 1, sampleRate: 100, getChannelData: () => new Float32Array(length * 100)});
        }
    };
    globalThis.AudioContext = class {
        sampleRate = 48000;
        state = state;
        createAnalyser() {
            return {getFloatTimeDomainData: (data) => {
                const now = (Date.now() - began) / 1000;
                for (let i = 0; i < data.length; i++) {
                    const at = now - (data.length - i) / 48000;
                    // As loud above zero as below.
                    const [loud, tone] = at < 0 || state !== 'running' ? [0] : [loudness(at)].flat();
                    data[i] = loud * (tone ? Math.SQRT2 * Math.sin(2 * Math.PI * tone * at) : i % 2 ? 1 : -1);
                }
            }};
        }
        createMediaStreamSource() {
            return {connect: () => undefined};
        }
        close() {
            this.state = 'closed';
        }
    };
    try {
        let result = null;
        const listening = source.listen(arg).then((text) => {
            result = {text, took: length};
            return text;
        });
        listening.catch(() => undefined);
        for (let i = 0; i < 700 && !result; i++) {
            await new Promise((resolve) => setImmediate(resolve));
            if (stopat && began && Date.now() - began >= stopat * 1000) {
                source.listen.stop();
            }
            mock.timers.tick(50);
        }
        await new Promise((resolve) => setImmediate(resolve));
        const seconds = sent.length ? (Buffer.from(sent[0].audio, 'base64').length - 44) / 200 : 0;
        return {...result, sent: sent.length, told, seconds};
    } finally {
        source.close();
        mock.timers.reset();
        delete globalThis.AudioContext;
    }
};

/** Somebody speaks this loud between these seconds, in syllables, over the room's own sound. */
const voice = (from, to, loud, room = 0) => (at) => at > from && at < to && at % 0.3 < 0.22 ? [loud, 140] : room;

/** Bug (2026-12-26): a speech model makes "Thank you." of noise, which automatic sending made the student's line. */
test('when nobody speaks nothing is sent to the speech server', async() => {
    for (const [what, loudness] of [
        ['silence', () => 0],
        ['a fan', (at) => 0.05 + 0.005 * Math.sin(at * 7)],
        // As measured in Chromium.
        ['a fan the browser takes out after a while', (at) => at < 11 ? 0.019 : Math.max(0.006, 0.019 - (at - 11) * 0.006)],
        ['a fan that starts', (at) => at < 4 ? 0.001 : 0.03],
        ['a click', (at) => at > 2 && at < 2.03 ? 0.5 : 0.001],
        ['rustling', (at) => at > 2 && at % 1.3 < 0.4 ? 0.1 : 0.001],
        ['somebody knocks on the table', (at) => at > 2 && at % 1.3 < 0.2 ? [0.2, 50] : 0.001],
    ]) {
        const {text, sent, told} = await inRoom(loudness);
        assert.deepEqual([what, text, sent, told], [what, '', 0, ['micempty']]);
    }
});

test('a quiet voice is heard, and one in a loud room, and a word cut short by the button', async() => {
    for (const [what, loudness, options] of [
        ['quiet', voice(1, 3, 0.012, 0.001), {}],
        ['quiet with a hum', voice(1, 3, 0.02, 0.006), {}],
        ['loud room', voice(1, 3, 0.15, 0.05), {}],
        ['at once', voice(0, 2.5, 0.1, 0.002), {}],
        ['a short word', voice(0, 0.22, 0.05, 0.002), {stopat: 0.4}],
    ]) {
        const {text, sent, took} = await inRoom(loudness, options);
        assert.deepEqual([what, text, sent], [what, 'Hello.', 1]);
        assert.ok(took < 5.2, `${what}: it ends soon after the words, not after ${took} s`);
    }
});

test('a browser that gives no sound to look at sends the recording as it is', async() => {
    const {text, sent, took} = await inRoom(() => 0, {state: 'suspended', arg: {quiet: true}});
    assert.deepEqual([text, sent, Math.round(took)], ['Hello.', 1, 15]);
});

test('a microphone that opened by itself gives up after 8 s and says nothing of it', async() => {
    const {text, sent, told, took} = await inRoom(() => 0.001, {arg: {quiet: true}});
    assert.deepEqual([text, sent, told, Math.round(took)], ['', 0, [], 8]);
    const pressed = await inRoom(() => 0.001, {arg: {quiet: false}});
    assert.deepEqual([pressed.told, Math.round(pressed.took)], [['micempty'], 15]);
    // Heard, but the server finds no words in it.
    const none = await inRoom(voice(1, 2, 0.1), {arg: {quiet: true}, answer: () => ({text: ''})});
    assert.deepEqual([none.text, none.sent, none.told], ['', 1, []]);
});

test('who begins late may speak as long, and the silence before is not sent', async() => {
    const {text, took, seconds} = await inRoom(voice(7, 40, 0.1, 0.002), {arg: {quiet: true}});
    assert.equal(text, 'Hello.');
    assert.ok(took > 21.8 && took < 22.6, `it ended after ${took} s`);
    assert.ok(seconds > 15 && seconds < 16.5, `${seconds} s were sent; the server takes 20`);
});

/** The owner's report (2026-12-26): with a little noise around, lines came that nobody had said. */
test('once the student has spoken, a voice much softer than theirs is somebody else', async() => {
    const kept = {};
    globalThis.sessionStorage = {getItem: (key) => kept[key] ?? null, setItem: (key, value) => {
        kept[key] = value;
    }};
    const own = voice(1, 3, 0.1, 0.001);
    const other = voice(1, 6, 0.012, 0.001);
    const hands = {arg: {quiet: true}};
    assert.equal((await inRoom(own, hands)).sent, 1);
    assert.deepEqual([(await inRoom(other, hands)).sent, (await inRoom(other, {...hands, userid: 6})).sent], [0, 1], 'each has a voice');
    assert.equal((await inRoom(voice(1, 3, 0.04, 0.001), hands)).sent, 1, 'they may speak softly');
    const both = await inRoom((at) => at < 7 ? other(at) : voice(7, 9, 0.1, 0.001)(at), hands);
    assert.equal(both.sent, 1);
    assert.ok(both.seconds < 3.3, `only the student is sent, not ${both.seconds} s`);
    // They sit further away now: the button is pressed, nothing is heard, and the next time it is.
    const pressed = await inRoom(other);
    assert.deepEqual([pressed.sent, pressed.told], [0, ['micempty']]);
    assert.equal((await inRoom(other)).sent, 1);
    delete globalThis.sessionStorage;
});

test('the sound after the last word is not sent', async() => {
    const {sent, seconds} = await inRoom(voice(1, 3, 0.1, 0.002));
    assert.equal(sent, 1);
    assert.ok(seconds > 2.7 && seconds < 3.2, `${seconds} s were sent`);
});

test('a microphone that opened by itself: no speech for the browser is no news, a microphone that fails is', async() => {
    const none = browser({fallback: true, Recognition: recognition('', 'no-speech')});
    delete globalThis.MediaRecorder;
    const page = () => createSource({policy: true, userid: 5, speech: {listen: 'browser'}}, {cmid: 2, attemptid: 3, characterid: 'c'});
    assert.equal(await page().listen({quiet: true}), '');
    await settled();
    assert.deepEqual(none.told, []);
    await assert.rejects(page().listen());
    await settled();
    assert.deepEqual(none.told, ['micempty']);
    const blocked = browser({refuses: 'NotAllowedError'});
    await assert.rejects(blocked.source.listen({quiet: true}));
    await settled();
    assert.deepEqual(blocked.told, ['micblocked']);
});
