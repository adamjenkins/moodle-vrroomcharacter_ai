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
 * Hint and the student's silence (source-lazy): what the server is asked, and when there is a Hint at all.
 *
 * Run from the plugin's directory: node --import ./tests/js/support/amd-names.mjs --test tests/js/hint.test.mjs
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

globalThis.window ??= globalThis;
const wait = globalThis.setTimeout;
globalThis.setTimeout = (f, ms, ...rest) => wait(f, Math.min(ms || 0, 5), ...rest);

/**
 * An open conversation.
 *
 * @param {Object} config More of the launch config
 * @param {Array} refusals Error codes the next asks are refused with
 * @returns {Promise<Object>} {source, asked}
 */
const talking = async(config, refusals = []) => {
    const asked = [];
    globalThis.amdStubs = {'core/ajax': {default: {call: ([{methodname, args}]) => {
        if (methodname === 'vrroomcharacter_ai_start') {
            return [Promise.resolve({conversationid: 7, turn: {text: 'Hello.', listen: true}})];
        }
        asked.push([methodname, args]);
        const errorcode = refusals.shift();
        return [errorcode ? Promise.reject({errorcode}) : Promise.resolve({text: 'Look at me.', listen: true})];
    }}}};
    const source = createSource({policy: true, userid: 5, speech: {}, ...config}, {cmid: 2, attemptid: 3, characterid: 'c'});
    await source.start();
    return {source, asked};
};

test('Hint asks the character to go on, and waits while others are first', async() => {
    const {source, asked} = await talking({hint: true}, ['error:aibusy']);
    assert.equal((await source.hint()).text, 'Look at me.');
    const ask = ['vrroomcharacter_ai_bring', {conversationid: 7, pressed: true}];
    assert.deepEqual(asked, [ask, ask]);
});

test('no Hint where the activity has none', async() => {
    assert.equal((await talking({hint: false})).source.hint, undefined);
    assert.equal((await talking({})).source.hint, undefined);
});

test('a silence brings the next line', async() => {
    const {source, asked} = await talking({});
    assert.equal((await source.goOn()).text, 'Look at me.');
    assert.deepEqual(asked, [['vrroomcharacter_ai_bring', {conversationid: 7, pressed: false}]]);
});
