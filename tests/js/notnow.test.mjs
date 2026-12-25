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
 * The site is being upgraded while a student talks: the line is said again by itself, twice at most, and an error of any
 * other kind is not.
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

globalThis.window ??= globalThis;
// No waiting in a test.
const wait = globalThis.setTimeout;
globalThis.setTimeout = (f, ms, ...rest) => wait(f, Math.min(ms || 0, 5), ...rest);

const turn = {text: 'Go on.', mood: 'neutral', gesture: '', progress: 0, done: '', listen: true};

/**
 * An open conversation whose next lines are answered so: an errorcode is a refusal, null the character's answer.
 *
 * @param {Array} answers
 * @returns {Promise<Object>} {source, said: the lines the server was given}
 */
const talking = async(answers) => {
    const said = [];
    globalThis.amdStubs = {
        'core/ajax': {default: {call: ([{methodname, args}]) => {
            if (methodname === 'vrroomcharacter_ai_start') {
                return [Promise.resolve({conversationid: 7, turn})];
            }
            said.push(args.text);
            const errorcode = answers.shift();
            return [errorcode ? Promise.reject({errorcode}) : Promise.resolve(turn)];
        }}},
    };
    const source = createSource({policy: true, userid: 5, speech: {}}, {cmid: 2, attemptid: 3, characterid: 'c-officer'});
    await source.start();
    return {source, said};
};

test('a line said while the site is being upgraded is said again by itself', async() => {
    const {source, said} = await talking(['upgraderunning', 'upgraderunning', null]);
    assert.equal((await source.say('Here is my laptop')).text, 'Go on.');
    assert.deepEqual(said, ['Here is my laptop', 'Here is my laptop', 'Here is my laptop']);
});

test('after two more tries it gives up, and the script takes over', async() => {
    const {source, said} = await talking(['upgraderunning', 'upgraderunning', 'upgraderunning', null]);
    await assert.rejects(source.say('Hello'), {errorcode: 'upgraderunning'});
    assert.equal(said.length, 3);
});

test('a line the AI failed on is not said again', async() => {
    const {source, said} = await talking(['error:aifailed', null]);
    await assert.rejects(source.say('Hello'), {errorcode: 'error:aifailed'});
    assert.equal(said.length, 1);
});

/**
 * A page that opens the talk "again"; the server's answers to it, an errorcode or null for the talk.
 *
 * @param {Array} answers
 * @returns {Object} {source, asked: whether the page said each time that it asks again}
 */
const opening = (answers) => {
    const asked = [];
    globalThis.amdStubs = {
        'core/ajax': {default: {call: ([{args}]) => {
            asked.push([args.opening, args.asksagain]);
            const errorcode = answers.shift();
            return [errorcode ? Promise.reject({errorcode}) : Promise.resolve({conversationid: 7, turn})];
        }}},
    };
    return {asked, source: createSource({policy: true, userid: 5, speech: {}},
        {cmid: 2, attemptid: 3, characterid: 'c-officer', opening: 'again'})};
};

test('a talk the record of the story is behind of is asked for again, and in the end the server decides', async() => {
    const behind = 'error:storybehind';
    const {source, asked} = opening([behind, behind, null]);
    assert.equal((await source.start()).text, 'Go on.');
    assert.deepEqual(asked, [['again', true], ['again', true], ['again', true]]);
    const late = opening([behind, behind, behind, null]);
    assert.equal((await late.source.start()).text, 'Go on.');
    assert.deepEqual(late.asked, [['again', true], ['again', true], ['again', true], ['again', false]]);
    const down = opening(['error:aifailed', null]);
    await assert.rejects(down.source.start(), {errorcode: 'error:aifailed'});
    assert.equal(down.asked.length, 1);
});
