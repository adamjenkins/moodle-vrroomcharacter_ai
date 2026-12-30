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
 * Several students talk at the same moment, and there is one speech server: the voices come late. A stand-in for the server does
 * one thing after the other, as measured on 23 December 2026: the AI's answer 4 s, a sentence as sound 1.2 s. The clock is the
 * test's own.
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createReader} from 'vrroomcharacter_ai/reader-lazy';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

globalThis.window ??= globalThis;

/** Milliseconds of an answer, of a sentence made into sound, and of one heard. */
const ANSWER = 4000;
const SOUND = 1200;
const HEARD = 3000;
/** Voices the site asks the speech server for at once (turnstile::AT_ONCE). */
const AT_ONCE = 4;

/**
 * Lets the clock run in steps, and everything that waits for it.
 *
 * @param {Object} t The test's context
 * @param {number} ms
 */
const run = async(t, ms) => {
    for (let gone = 0; gone < ms; gone += 100) {
        t.mock.timers.tick(100);
        for (let k = 0; k < 6; k++) {
            await new Promise((resolve) => setImmediate(resolve));
        }
    }
};

/** @returns {Object} One worker: work(ms) → Promise, when it has been done after all that came before */
const oneWorker = () => {
    let last = Promise.resolve();
    return {work(ms) {
        last = last.then(() => new Promise((resolve) => setTimeout(resolve, ms)));
        return last;
    }};
};

/** Each sound the page plays: [when, its words]. */
const listen = () => {
    const played = [];
    globalThis.Audio = class {
        constructor(src) {
            this.words = Buffer.from(src.split(',')[1], 'base64').toString();
            this.duration = HEARD / 1000;
        }
        play() {
            played.push([Date.now(), this.words]);
            this.timer = setTimeout(() => this.onended?.(), HEARD);
            return Promise.resolve();
        }
        pause() {
            clearTimeout(this.timer);
            this.onpause?.();
        }
    };
    return played;
};

/**
 * One student's page.
 *
 * @param {string} name
 * @param {Object} server {say(name) → Promise, speak(name, line, chunk) → Promise}
 * @param {Object} [more] More of the room's context
 * @returns {Promise<Object>} {source, calls}
 */
const page = async(name, server, more = {}) => {
    // A page of its own counts its own requests.
    const {createSource: create} = name ? await import(`../../amd/src/source-lazy.js?${name}`) : {createSource};
    const calls = [];
    let line = 0;
    const answer = {
        'vrroomcharacter_ai_start': async() => ({conversationid: name, turn: {text: 'Hello.', done: '', listen: true}}),
        'vrroomcharacter_ai_say': async() => {
            await server.say(name);
            line++;
            return {text: `${name} ${line}`, done: '', listen: true};
        },
        'vrroomcharacter_ai_speak': (args) => server.speak(name, line, args.chunk),
    };
    globalThis.amdStubs ??= {'core/ajax': {default: {call: ([{methodname, args}]) =>
        [globalThis.pages[args.conversationid ?? args.characterid](methodname, args)]}}};
    globalThis.pages = {...globalThis.pages, [name]: (methodname, args) => {
        calls.push([methodname.slice('vrroomcharacter_ai_'.length), args]);
        return answer[methodname](args);
    }};
    const source = create({policy: true, speech: {speak: 'server', pace: 0, ...more.speech}}, {cmid: 1, attemptid: 1, characterid: name,
        ...more});
    await source.start();
    return {source, calls};
};
const part = (words, count = 1) => ({text: words, count, mimetype: 'audio/wav', audio: Buffer.from(words).toString('base64')});

test('a voice that comes after nine seconds is heard while its line stands', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    const played = listen();
    const {source} = await page('late', {speak: async() => {
        await new Promise((resolve) => setTimeout(resolve, 9000));
        return part('late 0');
    }});
    source.speak({text: 'Hello.'}).catch(() => undefined);
    await run(t, 14000);
    assert.deepEqual(played.map(([, words]) => words), ['late 0']);
});

test('a line answered before its voice came is not one cut off, and its voice is not heard over the next', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    const played = listen();
    const {source, calls} = await page('quick', {say: async() => undefined, speak: async(name, line) => {
        await new Promise((resolve) => setTimeout(resolve, line ? 500 : 3000));
        return part(`line ${line}`);
    }});
    source.speak({text: 'Hello.'}).catch(() => undefined);
    await run(t, 1000);
    const turn = await source.say('Hi!');
    assert.equal(calls.find(([what]) => what === 'say')[1].interrupted, -1);
    source.speak(turn).catch(() => undefined);
    await run(t, 6000);
    assert.deepEqual(played.map(([, words]) => words), ['line 1']);
    // Cut off while it is heard, it is.
    source.speak(turn).catch(() => undefined);
    await run(t, 1500);
    await source.say('Wait!');
    assert.equal(calls.filter(([what]) => what === 'say')[1][1].interrupted, 0);
});

for (const [students, least] of [[1, 1], [2, 1], [5, 0.9]]) {
    test(`${students} at once: the voices are heard`, async(t) => {
        t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
        const played = listen();
        const worker = oneWorker();
        let waiting = 0;
        let most = 0;
        const shown = [];
        const server = {
            say: () => worker.work(ANSWER),
            speak: async(name, line, chunk) => {
                if (waiting >= AT_ONCE) {
                    throw Object.assign(new Error('busy'), {errorcode: 'error:speechbusy'});
                }
                waiting++;
                most = Math.max(most, waiting);
                await worker.work(SOUND);
                waiting--;
                return part(`${name} ${line} ${chunk}`, 2);
            },
        };
        // The pages are loaded before the clock runs: on a slow machine it would run out first.
        const sources = [];
        for (let k = 0; k < students; k++) {
            sources.push((await page(`s${students}${k}`, server)).source);
        }
        const talk = async(k) => {
            const source = sources[k];
            await new Promise((resolve) => setTimeout(resolve, 700 * k));
            for (let round = 0; round < 4; round++) {
                const turn = await source.say('A line.');
                shown.push([Date.now(), turn.text]);
                let over = false;
                source.speak(turn).catch(() => undefined).then(() => {
                    over = true;
                    return undefined;
                }).catch(() => undefined);
                // They read it and think of an answer; a voice that has begun by then is heard to its end.
                await new Promise((resolve) => setTimeout(resolve, 15000));
                while (!over && played.some(([, words]) => words === `${turn.text} 0`)) {
                    await new Promise((resolve) => setTimeout(resolve, 300));
                }
            }
        };
        const talks = [...Array(students).keys()].map(talk);
        await run(t, 200000);
        await Promise.all(talks);
        const waits = shown.map(([at, line]) => played.filter(([, words]) => words === `${line} 0`).map(([when]) => when - at)[0]);
        const heard = waits.filter((wait) => wait !== undefined);
        const whole = shown.filter(([, line]) => played.some(([, words]) => words === `${line} 1`)).length;
        const middle = [...heard].sort((a, b) => a - b)[Math.floor(heard.length / 2)];
        t.diagnostic(`${students}: ${heard.length} of ${shown.length} lines heard, ${whole} to the end, middle wait ${middle} ms, `
            + `longest ${Math.max(...heard)} ms, at most ${most} at the server`);
        assert.ok(heard.length >= least * shown.length, `${heard.length} of ${shown.length} lines heard`);
    });
}

test('told that others are first, the page asks again with the same line, until it is answered or the talk is over', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    listen();
    let refusals = 3;
    const {source, calls} = await page('patient', {speak: async() => part('x'), say: async() => {
        if (refusals-- > 0) {
            throw Object.assign(new Error('busy'), {errorcode: 'error:aibusy'});
        }
    }});
    const said = () => calls.filter(([what]) => what === 'say');
    let turn = null;
    source.say('Hello there.').then((answer) => {
        turn = answer;
        return undefined;
    }).catch(() => undefined);
    await run(t, 9000);
    assert.equal(turn?.text, 'patient 1');
    assert.equal(said().length, 4);
    assert.equal(new Set(said().map(([, args]) => JSON.stringify(args))).size, 1);
    // Any other fault is not asked again, and nobody asks for somebody who has left.
    refusals = 100;
    const left = assert.rejects(source.say('And you?'));
    await run(t, 2500);
    source.close();
    const before = said().length;
    await run(t, 6000);
    assert.equal(said().length, before);
    await left;
});

test('a gap in the network while a line waits does not end the talk; a request that may have been let in is not sent twice', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    listen();
    const busy = () => Object.assign(new Error('busy'), {errorcode: 'error:aibusy'});
    const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    let steps = [];
    const {source, calls} = await page('gap', {speak: async() => part('x'), say: async() => {
        const step = steps.shift();
        if (step) {
            await pause(step[0]);
            throw step[1];
        }
    }});
    const said = () => calls.filter(([what]) => what === 'say').length;
    const say = async(list, ms) => {
        steps = list;
        const before = said();
        let end = 'waits';
        source.say('Hello.').then((turn) => {
            end = turn.text;
            return undefined;
        }).catch((error) => {
            end = error.message;
        });
        await run(t, ms);
        return [end, said() - before];
    };
    assert.deepEqual(await say([[100, busy()], [100, new TypeError('no network')], [100, busy()]], 9000), ['gap 1', 4]);
    // Without having been told to wait, or after so long that the AI may have been asked: over, as before.
    assert.deepEqual(await say([[100, new TypeError('no network')]], 9000), ['no network', 1]);
    assert.deepEqual(await say([[100, busy()], [3500, new TypeError('cut off')]], 9000), ['cut off', 2]);
    assert.deepEqual(await say([[100, busy()], [1000, new TypeError('cut off')]], 9000), ['cut off', 2], 'let in, perhaps');
    // And not for longer than the viewer waits.
    const [end, tries] = await say(Array.from({length: 60}, () => [100, busy()]), 60000);
    assert.equal(end, 'busy');
    assert.ok(tries > 15 && tries < 30, `${tries} tries`);
});

test('the sound switched off silences a voice that came late, whatever the room still knows of it', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    const played = listen();
    let muted = false;
    const {source} = await page('mute', {speak: async(name, line, chunk) => {
        await new Promise((resolve) => setTimeout(resolve, chunk ? 100 : 9000));
        return part(`part ${chunk}`, 8);
    }}, {muted: () => muted});
    let over = false;
    source.speak({text: 'Hello.'}).then(() => {
        over = true;
        return undefined;
    }).catch(() => undefined);
    await run(t, 14000);
    muted = true;
    await run(t, 1500);
    const heard = played.length;
    assert.ok(over && heard < 4);
    await run(t, 9000);
    assert.equal(played.length, heard);
});

test('a voice says that it is alive: while it is waited for, while it sounds, and no more once it was stopped', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    listen();
    const {Audio: Plain} = globalThis;
    let stuck = false;
    globalThis.Audio = class extends Plain {
        play() {
            this.currentTime = 0;
            this.ticks = setInterval(() => {
                this.currentTime += stuck ? 0 : 0.25;
                this.ontimeupdate?.();
            }, 250);
            return super.play();
        }
        pause() {
            clearInterval(this.ticks);
            super.pause();
        }
    };
    const signs = [];
    const from = Date.now();
    const {source} = await page('alive', {speak: async(name, line, chunk) => {
        await new Promise((resolve) => setTimeout(resolve, chunk ? 9000 : 6000));
        return part(`part ${chunk}`, 3);
    }}, {sounding: (seconds) => signs.push([Date.now() - from, seconds])});
    source.speak({text: 'Hello. How are you? Good.'}).catch(() => undefined);
    // At once: so long may the first part take.
    assert.deepEqual(signs, [[0, 22]]);
    // The room's own rule: no sign in time, and the voice is let go.
    const letgo = () => signs.findIndex(([at, seconds], i) => (signs[i + 1]?.[0] ?? Date.now() - from) - at > (seconds ?? 5) * 1000);
    await run(t, 14000);
    assert.equal(letgo(), -1, JSON.stringify(signs.slice(-3)));
    // Heard from 6 s to 9 s, and the next part comes at 15 s: waited for again.
    assert.ok(signs.some(([at, seconds]) => at > 8900 && at < 9500 && seconds === 22));
    await run(t, 2000);
    // A sound that hangs gives no sign.
    stuck = true;
    await run(t, 200);
    const before = signs.length;
    await run(t, 800);
    assert.equal(signs.length, before);
    stuck = false;
    await run(t, 500);
    assert.ok(signs.length > before);
    source.hush();
    const last = signs.length;
    await run(t, 30000);
    assert.equal(signs.length, last);
    // Nothing sounds: no harm. And a room that knows nothing of it is served as before.
    source.hush();
    const {source: old} = await page('older room', {speak: async() => part('x')});
    await Promise.race([old.speak({text: 'Hello.'}), run(t, 5000)]);
});

/**
 * A room that lets a voice go whose next sign does not come in time.
 *
 * @param {Object} speech More of the speech config
 * @returns {Object} {more: for page(), use(source), letgo()}
 */
const strict = (speech) => {
    let source = null;
    let timer = null;
    let count = 0;
    return {
        more: {speech, sounding: (seconds = 5) => {
            clearTimeout(timer);
            timer = setTimeout(() => {
                count++;
                source.hush();
            }, seconds * 1000);
        }},
        use(one) {
            source = one;
        },
        over: () => clearTimeout(timer),
        letgo: () => count,
    };
};

/**
 * A browser's own voice.
 *
 * @param {Object} tells {letters: how many it says in a second at rate 1, boundaries: [[ms, name]]}
 * @returns {Object[]} What it was given to say: {text, rate, ended}
 */
const browserVoice = (tells) => {
    const said = [];
    let timers = [];
    globalThis.SpeechSynthesisUtterance = class {
        constructor(text) {
            this.text = text;
        }
    };
    globalThis.document ??= {documentElement: {lang: 'en'}};
    globalThis.speechSynthesis = {
        speak(one) {
            const line = {text: one.text, rate: one.rate, ended: false};
            said.push(line);
            timers = [setTimeout(() => one.onstart?.(), 100),
                ...tells.boundaries.map(([ms, name]) => setTimeout(() => one.onboundary?.({charIndex: 1, name}), ms)),
                setTimeout(() => {
                    line.ended = true;
                    one.onend?.();
                }, 100 + one.text.length / tells.letters / one.rate * 1000)];
        },
        cancel() {
            timers.forEach((timer) => clearTimeout(timer));
        },
    };
    return said;
};

test('a speech server that says nothing gives way to the browser voice before the room lets go', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    listen();
    const said = browserVoice({letters: 14, boundaries: []});
    const room = strict({browserfallback: true});
    const {source} = await page('silent server', {speak: () => new Promise(() => undefined)}, room.more);
    room.use(source);
    source.speak({text: 'Hello. How are you today?'}).then(room.over).catch(room.over);
    await run(t, 30000);
    assert.equal(room.letgo(), 0);
    assert.deepEqual(said.map(({text, ended}) => [text, ended]), [['Hello. How are you today?', true]]);
});

test('no healthy voice of a browser is cut: told by sentences only, said slowly, or written without spaces', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    listen();
    const english = 'This is a long sentence that takes its time. '.repeat(4);
    const japanese = 'こちらの窓口で書類に名前と住所を書いてから'.repeat(5);
    const cases = [
        ['sentences', english, '', {letters: 13, boundaries: [[100, 'sentence'], [3000, 'sentence']]}],
        ['slowly', english, 'slower', {letters: 13, boundaries: []}],
        ['japanese', japanese, '', {letters: 4.2, boundaries: []}],
        ['japanese slowly', japanese, 'slower', {letters: 4.2, boundaries: []}],
        ['words', english, '', {letters: 6, boundaries: Array.from({length: 60}, (_, i) => [600 * i, 'word'])}],
    ];
    for (const [name, text, counted, tells] of cases) {
        const said = browserVoice(tells);
        const room = strict({speak: 'browser', pace: 145});
        const {source} = await page(name, {}, room.more);
        room.use(source);
        source.speak({text, counted}).then(room.over).catch(room.over);
        await run(t, 90000);
        assert.deepEqual([name, room.letgo(), said[0].ended], [name, 0, true]);
    }
});

test('a line of the script that hangs is over, and one that only comes late is not', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']});
    let hangs = false;
    let paused = 0;
    globalThis.Audio = class {
        constructor() {
            this.duration = 8;
            this.currentTime = 0;
        }
        play() {
            this.ticks = setInterval(() => {
                if (hangs && this.currentTime >= 1) {
                    return;
                }
                this.currentTime += 0.25;
                this.ontimeupdate?.();
                if (this.currentTime >= this.duration) {
                    clearInterval(this.ticks);
                    this.onended?.();
                }
            }, 250);
            return Promise.resolve();
        }
        pause() {
            clearInterval(this.ticks);
            paused++;
            this.onpause?.();
        }
    };
    const {amdStubs} = globalThis;
    globalThis.amdStubs = {'core/ajax': {default: {call: () => [new Promise((resolve) => {
        setTimeout(() => resolve(part('Ben')), 15000);
    })]}}};
    const reader = createReader({pace: 0}, {cmid: 1, attemptid: 1});
    const over = [];
    const read = () => reader.read('ben', 'a').then(() => over.push(Date.now()));
    read();
    // Fifteen seconds until it comes, eight of sound.
    await run(t, 22000);
    assert.equal(over.length, 0);
    await run(t, 2000);
    assert.equal(over.length, 1);
    assert.equal(paused, 0);
    hangs = true;
    const from = Date.now();
    read();
    paused = 0;
    await run(t, 24000);
    globalThis.amdStubs = amdStubs;
    assert.equal(over.length, 2);
    assert.ok(over[1] - from > 20000 && over[1] - from < 22500, String(over[1] - from));
    assert.equal(paused, 1);
});
