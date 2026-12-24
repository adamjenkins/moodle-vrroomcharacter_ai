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

import {test} from 'node:test';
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
