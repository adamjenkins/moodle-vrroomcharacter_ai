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
 * Speech at a learner's pace: how fast a part is played, and that every part of a line is, until it is stopped.
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {playLine, rateFor, WAIT} from 'vrroomcharacter_ai/player-lazy';

globalThis.window ??= globalThis;
const TEN = 'one two three four five six seven eight nine ten';

test('a fast voice is played slower, a slow one as it is, never slower than words hold together', () => {
    // Ten words in 3 seconds: 200 a minute.
    assert.equal(rateFor(TEN, 3, 145), 0.73);
    assert.equal(rateFor(TEN, 3, 145, 'slower'), 0.58);
    assert.equal(rateFor(TEN, 5, 145), 1, '120 a minute');
    assert.equal(rateFor(TEN, 1.5, 145), 0.65, '400 a minute');
    assert.equal(rateFor(TEN, 3, 0), 1, 'as the voice does');
    assert.equal(rateFor(TEN, 3, 0, 'slower'), 0.8);
    assert.equal(rateFor('Good evening!', 1, 145), 0.85, 'too short to count');
    assert.equal(rateFor('こんばんは。どなたですか。', 3, 145), 0.85, 'no spaces to count');
    assert.equal(rateFor(TEN, NaN, 145), 0.85);
    // A boy's voice, made 1.32 times quicker: it may be played as much slower.
    assert.equal(rateFor(TEN, 2, 145, '', 1.32), 0.49);
    assert.equal(rateFor(TEN, 1, 145, '', 1.32), 0.49);
    assert.equal(rateFor('Yes.', 1, 145, '', 1.32), 0.64);
    assert.equal(rateFor(TEN, 3, 145, 'fast'), 1.3, 'too fast on purpose: 260 a minute');
    assert.equal(rateFor(TEN, 2, 145, 'fast'), 1, 'fast already');
    assert.equal(rateFor('Who are you?', 1, 145, 'fast'), 1.5);
});

test('every part is played at its rate; a line stopped fetches no more', async() => {
    const played = [];
    globalThis.Audio = class {
        constructor(src) {
            this.src = src;
            this.duration = 3;
        }
        play() {
            played.push([this.src, this.playbackRate, this.preservesPitch]);
            setTimeout(() => this.onended(), 1);
            return Promise.resolve();
        }
    };
    const part = (chunk) => Promise.resolve({text: TEN, count: 2, mimetype: 'audio/wav', audio: 'QUJD' + chunk});
    const state = {cancelled: false, heard: 0};
    await playLine(part, state, 145);
    assert.deepEqual(played, [['data:audio/wav;base64,QUJD0', 0.73, true], ['data:audio/wav;base64,QUJD1', 0.73, true]]);
    assert.equal(state.heard, 2 * (TEN.length + 1));
    played.length = 0;
    const stopped = {cancelled: false, heard: 0};
    await playLine((chunk) => {
        stopped.cancelled = true;
        return part(chunk);
    }, stopped, 145);
    assert.deepEqual(played, []);
});

test('a voice that does not come is not waited for, and no more than two are asked for at once', async(t) => {
    t.mock.timers.enable({apis: ['setTimeout']});
    const answers = [];
    let asked = 0;
    const never = () => {
        asked++;
        return new Promise((resolve) => answers.push(resolve));
    };
    const state = () => ({cancelled: false, heard: 0});
    const first = assert.rejects(playLine(never, state(), 145), /too long/);
    const second = assert.rejects(playLine(never, state(), 145), /too long/);
    await assert.rejects(playLine(never, state(), 145), /busy/);
    assert.equal(asked, 2);
    t.mock.timers.tick(WAIT);
    await Promise.all([first, second]);
    // Given up, but the server still works on them: nothing more until it has answered.
    await assert.rejects(playLine(never, state(), 145), /busy/);
    answers.forEach((answer) => answer({}));
    await new Promise((resolve) => setImmediate(resolve));
    const third = assert.rejects(playLine(never, state(), 145), /too long/);
    assert.equal(asked, 3);
    t.mock.timers.tick(WAIT);
    await third;
    answers.at(-1)({});
});
