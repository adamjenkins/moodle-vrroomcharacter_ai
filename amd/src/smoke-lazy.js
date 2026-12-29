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
 * A word the student has lost: the server says which words of their line nobody heard, and here they go up in smoke, in the
 * talk where it is drawn. A few words say it too: to who listens to the page, in the list view and in a headset.
 *
 * @module     vrroomcharacter_ai/smoke-lazy
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';
import {add as addToast, addToastRegion} from 'core/toast';

/** The student's lines in the talk (mod_vrroom's talklog). */
const LINES = '[data-region="vrroom-npc-log"] .vrroom-npc-mine p';
/** How long (ms) the words stay in the list view. */
const TOLD = 8000;
/** A screen reader needs an empty region first, and time (ms) to read it. */
const SAID_AFTER = 150;
const SAID_FOR = 10000;

/**
 * Lets the words of a line go up in smoke. They stay to be read, struck through.
 *
 * @param {HTMLElement|undefined} line The line, text only
 * @param {string[]} words In the line's order
 * @returns {boolean} Whether they were all there; else nothing is changed
 */
const smoke = (line, words) => {
    if (!line) {
        return false;
    }
    const text = line.textContent;
    const parts = [];
    let at = 0;
    for (const word of words) {
        const from = text.indexOf(word, at);
        if (from < 0) {
            return false;
        }
        const gone = document.createElement('s');
        gone.className = 'vrroomcharacter_ai-lost';
        gone.textContent = word;
        parts.push(text.slice(at, from), gone);
        at = from + word.length;
    }
    line.replaceChildren(...parts, text.slice(at));
    return true;
};

/**
 * Says something to those who listen to the page.
 *
 * @param {string} message
 * @param {HTMLElement} parent Where: in full screen nothing else is read
 */
const sayAloud = (message, parent) => {
    const region = document.createElement('div');
    region.className = 'visually-hidden';
    region.setAttribute('role', 'status');
    parent.append(region);
    setTimeout(() => {
        region.textContent = message;
    }, SAID_AFTER);
    setTimeout(() => region.remove(), SAID_FOR);
};

/**
 * Shows and says which words nobody heard. Never throws: the talk goes on.
 *
 * @param {string[]|undefined} words The words, as the student said them; none: nothing happens
 * @param {Function} [tell] The room's way to say it where the page is not seen (context.tell()): true when it did
 * @returns {Promise<void>}
 */
export const goUpInSmoke = async(words, tell) => {
    if (!Array.isArray(words) || !words.length) {
        return;
    }
    try {
        const shown = smoke(Array.from(document.querySelectorAll(LINES)).pop(), words);
        const message = await getString('lostwords_gone', 'vrroomcharacter_ai', words.join(', '));
        if (typeof tell === 'function' && tell(message)) {
            return;
        }
        const full = document.fullscreenElement || document.webkitFullscreenElement;
        if (shown) {
            sayAloud(message, full || document.body);
            return;
        }
        if (full && !full.querySelector('.toast-wrapper')) {
            await addToastRegion(full);
        }
        // A toast takes HTML, and these are the student's words.
        const safe = document.createElement('div');
        safe.textContent = message;
        await addToast(safe.innerHTML, {type: 'info', closeButton: true, delay: TOLD});
    } catch (e) {
        window.console.warn('vrroomcharacter_ai: lost words', e);
    }
};
