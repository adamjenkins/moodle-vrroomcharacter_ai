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
 * Directions: the viewer's places go with each student turn, read at that moment, and the turn's point comes back; a
 * viewer without places(), or one that throws, leaves the talk working.
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

// The source reads browser globals when it is made.
globalThis.window ??= globalThis;

/**
 * Starts a conversation against a server that points at z-cafe.
 *
 * @param {Object} context More of the viewer's context
 * @returns {Promise<Object>} {source, said (the arguments of each say call)}
 */
const talk = async(context) => {
    const said = [];
    globalThis.amdStubs = {
        'core/ajax': {default: {call: (requests) => requests.map(({methodname, args}) => {
            const turn = {text: 'Behind you.', mood: 'happy', gesture: '', point: '', progress: 0, done: '', listen: true};
            if (methodname === 'vrroomcharacter_ai_start') {
                return Promise.resolve({conversationid: 7, turn});
            }
            said.push(args);
            return Promise.resolve({...turn, gesture: 'point', point: 'z-cafe'});
        })}},
    };
    const source = createSource({policy: true, userid: 5, speech: {}},
        {cmid: 2, attemptid: 3, characterid: 'c-officer', ...context});
    const opening = await source.start();
    assert.equal(opening.point, undefined);
    return {source, said};
};

test('each turn carries the places as they are then, and the point comes back', async() => {
    let words = 'behind you';
    const {source, said} = await talk({places: () => [{id: 'z-cafe', name: 'Café', words, extra: 1}]});
    const turn = await source.say('Where is the café?');
    assert.equal(turn.point, 'z-cafe');
    assert.equal(turn.gesture, 'point');
    words = 'on your left';
    await source.say('And now?');
    assert.deepEqual(said.map((args) => args.places), [
        [{id: 'z-cafe', name: 'Café', words: 'behind you'}],
        [{id: 'z-cafe', name: 'Café', words: 'on your left'}],
    ]);
    const many = await talk({places: () => Array.from({length: 60}, (v, i) => ({id: 'p' + i, name: 'P', words: ''}))});
    await many.source.say('Hello');
    assert.equal(many.said[0].places.length, 40);
});

test('no places() in the viewer, or one that throws: the turn goes without places', async() => {
    const old = await talk({});
    await old.source.say('Hello');
    assert.deepEqual(old.said[0].places, []);
    const broken = await talk({places: () => {
        throw new Error('no scene');
    }});
    await broken.source.say('Hello');
    assert.deepEqual(broken.said[0].places, []);
});
