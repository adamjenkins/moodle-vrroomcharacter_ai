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
 * A lost word goes up in smoke (smoke-lazy, called by source-lazy): in the line where the talk is drawn, and in words for those
 * who listen to the page, use the list view or wear a headset.
 *
 * Run from the plugin's directory: node --import ./tests/js/support/amd-names.mjs --test tests/js/lostwords.test.mjs
 *
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createSource} from 'vrroomcharacter_ai/source-lazy';

const wait = globalThis.setTimeout;
globalThis.setTimeout = (f, ms, ...rest) => wait(f, Math.min(ms || 0, 5), ...rest);
globalThis.window = globalThis;

/** As much of an element as is used here. */
class Element {
    attributes = {};
    className = '';
    children = [];
    log = [];
    get textContent() {
        return this.children.map((child) => typeof child === 'string' ? child : child.textContent).join('');
    }
    set textContent(text) {
        this.children = [String(text)];
        this.log.push(text);
    }
    get innerHTML() {
        return this.textContent.replace(/&/g, '&amp;').replace(/</g, '&lt;');
    }
    setAttribute(name, value) {
        this.attributes[name] = value;
    }
    append(...children) {
        this.children.push(...children);
        this.appended = [...(this.appended || []), ...children];
    }
    replaceChildren(...children) {
        this.children = children;
    }
    querySelector() {
        return null;
    }
    remove() {
        this.removed = true;
    }
}

/**
 * A page with an open talk.
 *
 * @param {Object} answer The server's answer to each line
 * @param {Object} change {lines (the student's in the talk drawn; none: the list view), full (the element in full screen), tell}
 * @returns {Promise<Object>} {source, lines, body, toasts, regions}
 */
const page = async(answer, {lines = [], full = null, tell} = {}) => {
    const body = new Element();
    const toasts = [];
    const regions = [];
    const drawn = lines.map((text) => {
        const line = new Element();
        line.textContent = text;
        return line;
    });
    globalThis.document = {body, fullscreenElement: full, createElement: () => new Element(), querySelectorAll: () => drawn};
    globalThis.amdStubs = {
        'core/ajax': {'default': {call: ([{methodname}]) => [Promise.resolve(methodname === 'vrroomcharacter_ai_start'
            ? {conversationid: 7, turn: {text: 'Hello.', listen: true}} : answer)]}},
        'core/str': {getString: (name, component, a) => Promise.resolve(`${name}: ${a}`)},
        'core/toast': {add: async(message) => toasts.push(await message), addToastRegion: async(parent) => regions.push(parent)},
    };
    const source = createSource({policy: true, userid: 5, speech: {}}, {cmid: 2, attemptid: 3, characterid: 'c', tell});
    await source.start();
    return {source, lines: drawn, body, toasts, regions};
};
const settled = () => new Promise((resolve) => wait(resolve, 40));

test('the words go up in smoke in the last line, and a screen reader is told', async() => {
    const {source, lines, body, toasts} = await page({text: 'Pardon?', lost: ['SORRY', 'sorry']},
        {lines: ['I am sorry.', 'SORRY! So <b>sorry, all.']});
    assert.equal((await source.say('SORRY! So <b>sorry, all.')).text, 'Pardon?');
    await settled();
    assert.deepEqual(lines[0].children, ['I am sorry.'], 'an older line stays');
    assert.equal(lines[1].textContent, 'SORRY! So <b>sorry, all.', 'the words can still be read');
    assert.deepEqual(lines[1].children.map((part) => part.className || part),
        ['', 'vrroomcharacter_ai-lost', '! So <b>', 'vrroomcharacter_ai-lost', ', all.']);
    const [region] = body.appended;
    assert.deepEqual([region.attributes.role, region.className], ['status', 'visually-hidden']);
    assert.deepEqual(region.log, ['lostwords_gone: SORRY, sorry'], 'said once, in a region that stood there empty');
    assert.equal(region.removed, true);
    assert.deepEqual(toasts, []);
});

test('in full screen the words are said inside it', async() => {
    const full = new Element();
    const {source, body} = await page({text: 'Pardon?', lost: ['sorry']}, {lines: ['sorry'], full});
    await source.say('sorry');
    await settled();
    assert.equal(full.appended.length, 1);
    assert.equal(body.appended, undefined);
});

test('the list view shows a message, as text', async() => {
    const {source, toasts, body} = await page({text: 'Pardon?', lost: ['<i>sorry']});
    await source.say('<i>sorry');
    await settled();
    assert.deepEqual(toasts, ['lostwords_gone: &lt;i>sorry']);
    assert.equal(body.appended, undefined, 'a toast is read aloud by itself');
});

test('in a headset the room says it', async() => {
    const told = [];
    const {source, toasts, body} = await page({text: 'Pardon?', lost: ['sorry']}, {lines: ['sorry'], tell: (text) => {
        told.push(text);
        return true;
    }});
    await source.say('sorry');
    await settled();
    assert.deepEqual(told, ['lostwords_gone: sorry']);
    assert.deepEqual([toasts, body.appended], [[], undefined]);
});

test('asking for a repeat shows it too; a line that was heard shows nothing', async() => {
    const asked = await page({repair: true, counted: '', lost: ['sorry']});
    assert.deepEqual(await asked.source.repair('sorry, what?'), {repair: true, counted: ''});
    await settled();
    assert.equal(asked.toasts.length, 1);
    const heard = await page({text: 'Good.'}, {lines: ['Hello.']});
    await heard.source.say('Hello.');
    await settled();
    assert.deepEqual([heard.toasts, heard.body.appended, heard.lines[0].children], [[], undefined, ['Hello.']]);
});

test('a line drawn differently keeps its words, and the message is shown', async() => {
    const {source, lines, toasts} = await page({text: 'Pardon?', lost: ['for  give']}, {lines: ['for give']});
    await source.say('for  give');
    await settled();
    assert.deepEqual(lines[0].children, ['for give']);
    assert.equal(toasts.length, 1);
});

test('a page that cannot show it goes on with the talk', async() => {
    const {source} = await page({text: 'Pardon?', lost: ['sorry']});
    globalThis.document = {};
    const warn = console.warn;
    let warned = 0;
    console.warn = () => warned++;
    try {
        assert.equal((await source.say('sorry')).text, 'Pardon?');
        await settled();
    } finally {
        console.warn = warn;
    }
    assert.equal(warned, 1);
});

test('with less movement the puff stands still', () => {
    const css = readFileSync(new URL('../../styles.css', import.meta.url), 'utf8');
    const still = css.slice(0, css.indexOf('@media (prefers-reduced-motion: no-preference)'));
    assert.match(still, /\.vrroomcharacter_ai-lost::after/);
    assert.doesNotMatch(still, /animation|transition/);
    assert.match(css.slice(still.length), /animation: vrroomcharacter_ai-puff/);
});
