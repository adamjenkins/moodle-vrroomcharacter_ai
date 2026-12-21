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
 * The AI policy dialogue and the start of a conversation: start() must not call the server before the server has
 * the student's acceptance (core's policy modal stores it with its own, slower, web service call).
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

// The source reads browser globals when it is made.
globalThis.window ??= globalThis;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * A server where accepting the policy takes `acceptms`, and the policy modal the student answers.
 *
 * @param {number} acceptms How long the server takes to store the acceptance after Save
 * @returns {Object} {server, modal, calls}
 */
const setup = (acceptms) => {
    const server = {accepted: false};
    const calls = [];
    const handlers = {};
    const modal = {
        getRoot: () => ({on: (event, fn) => {
            handlers[event] = fn;
        }}),
        // The student presses Save: core's modal sends the acceptance, which lands later.
        save: () => {
            setTimeout(() => {
                server.accepted = true;
            }, acceptms);
            handlers.save?.();
        },
    };
    globalThis.amdStubs = {
        'core/ajax': {default: {call: (requests) => requests.map(({methodname, args}) => {
            calls.push(methodname);
            if (methodname === 'vrroomcharacter_ai_start') {
                return server.accepted
                    ? Promise.resolve({conversationid: 7, turn: {text: 'Next, please.', mood: 'neutral', gesture: 'wave',
                        progress: 0, done: '', listen: true}})
                    : Promise.reject(new Error('You need to accept the AI policy first.'));
            }
            return Promise.reject(new Error('Unexpected call ' + methodname + JSON.stringify(args)));
        })}},
        'core/modal_events': {default: {save: 'save', hidden: 'hidden'}},
        'core_ai/policy': {default: {
            preconfigurePolicyState: () => undefined,
            getPolicyStatus: async() => server.accepted,
        }},
        'core_ai/policymodal': {default: {create: async() => modal}},
        'core_ai/repository': {getPolicyStatus: async() => ({status: server.accepted})},
    };
    return {server, modal, calls};
};

test('the first opening after accepting the AI policy waits for the server to have the acceptance', async() => {
    const {modal} = setup(300);
    const source = createSource({policy: false, userid: 5, speech: {}}, {cmid: 2, attemptid: 3, characterid: 'c-officer'});
    const started = source.start();
    await sleep(20);
    modal.save();
    const turn = await started;
    assert.equal(turn.text, 'Next, please.');
    assert.equal(turn.done, false);
});

test('a student who already accepted starts at once, and a declined policy rejects start()', async() => {
    const {server, calls} = setup(0);
    server.accepted = true;
    const turn = await createSource({policy: true, userid: 5, speech: {}},
        {cmid: 2, attemptid: 3, characterid: 'c-officer'}).start();
    assert.equal(turn.text, 'Next, please.');
    assert.deepEqual(calls, ['vrroomcharacter_ai_start']);

    const second = setup(0);
    let hidden;
    second.modal.getRoot = () => ({on: (event, fn) => {
        if (event === 'hidden') {
            hidden = fn;
        }
    }});
    const started = createSource({policy: false, userid: 5, speech: {}}, {cmid: 2, attemptid: 3, characterid: 'x'})
        .start();
    await sleep(20);
    hidden();
    await assert.rejects(started);
    assert.deepEqual(second.calls, []);
});
