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
 * What prepare() asks on the page before a headset goes on, and the word about the microphone said in the room.
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import * as lazy from 'vrroomcharacter_ai/source-lazy';

globalThis.window ??= globalThis;
globalThis.document ??= {};

/**
 * A browser with a microphone the student allows or not, on a site whose policy they have accepted.
 *
 * @param {boolean} allowed
 * @returns {Object} {asked, toasts, stopped}
 */
const setup = (allowed) => {
    const seen = {asked: 0, toasts: [], stopped: 0};
    Object.defineProperty(globalThis, 'navigator', {configurable: true, value: {mediaDevices: {getUserMedia: async() => {
        seen.asked++;
        if (!allowed) {
            throw Object.assign(new Error('no'), {name: 'NotAllowedError'});
        }
        return {getTracks: () => [{stop: () => seen.stopped++}]};
    }}}});
    globalThis.MediaRecorder = class {};
    window.MediaRecorder = globalThis.MediaRecorder;
    globalThis.amdStubs = {
        'core/str': {getString: async(name) => name},
        'core/toast': {add: async(text) => seen.toasts.push(await text), addToastRegion: async() => undefined},
    };
    return seen;
};
const config = (listen) => ({policy: true, userid: 5, speech: {listen}});

test('prepare() asks for the microphone, lets go of it, and says whether one can be heard', async() => {
    const yes = setup(true);
    assert.equal(await lazy.prepare([config('server'), config('server')]), true);
    assert.deepEqual([yes.asked, yes.stopped], [1, 1]);
    await assert.rejects((setup(false), lazy.prepare([config('server')])));
    const none = setup(true);
    assert.equal(await lazy.prepare([config('')]), false);
    assert.equal(none.asked, 0, 'nothing is asked where nothing listens');
});

test('a word about the microphone is said in the room where the page is not seen', async() => {
    const seen = setup(false);
    const told = [];
    const source = (tell) => lazy.createSource(config('server'), {cmid: 2, attemptid: 3, characterid: 'x', tell});
    await assert.rejects(source((text) => told.push(text) > 0).listen());
    await new Promise((resolve) => setTimeout(resolve, 5));
    assert.deepEqual([told, seen.toasts], [['micblocked'], []]);
    await assert.rejects(source(() => false).listen());
    await new Promise((resolve) => setTimeout(resolve, 5));
    assert.deepEqual(seen.toasts, ['micblocked']);
});
