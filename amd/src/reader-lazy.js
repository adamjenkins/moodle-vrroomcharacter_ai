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
 * Reads the lines of a room's script aloud (brain::reader()): the room says which line of whom is on the screen, the
 * server looks its words up and has the site's speech server speak them.
 *
 * @module     vrroomcharacter_ai/reader-lazy
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {PATIENCE, playLine, WAIT} from 'vrroomcharacter_ai/player-lazy';

/** Seconds a sound may stand still before the line is over: whoever speaks next waits for it. */
const STILL = 5;

/**
 * The reader of one room.
 *
 * @param {Object} config {pace: words a minute, 0 for as fast as the voice does}
 * @param {Object} context {cmid, attemptid (0 in a preview)}
 * @returns {Object} {read(characterid, line, manner) → Promise, over when it was heard or stopped; stop()}; manner: '',
 *     'slower' (the student asked for slower words), or the kind of a line that comes through wrong (glitch.js);
 *     call(rule, action, loudness) → Promise: what a rule has somebody call out
 */
export const createReader = (config, context) => {
    let state = null;
    const stop = () => {
        if (state) {
            state.over();
            state.cancelled = true;
            state.audio?.pause();
            state = null;
        }
    };
    /**
     * Speaks what the server finds under these arguments.
     *
     * @param {Object} what {characterid, line, glitch} or {rule, action}
     * @param {string} manner As the player's
     * @param {number} volume 0..1
     * @param {number} wait As the player's
     * @returns {Promise<void>}
     */
    const speak = (what, manner, volume, wait) => {
        stop();
        let still = 0;
        const mine = {cancelled: false, heard: 0, volume, over: () => clearTimeout(still), alive: (seconds = STILL) => {
            clearTimeout(still);
            still = setTimeout(() => (state === mine ? stop() : undefined), seconds * 1000);
        }};
        state = mine;
        return playLine((chunk) => new Promise((resolve, reject) => {
            Ajax.call([{methodname: 'vrroomcharacter_ai_read', args: {
                cmid: context.cmid,
                attemptid: context.attemptid || 0,
                chunk,
                ...what,
            }}])[0].then(resolve).catch(reject);
        }), mine, Number(config.pace) || 0, manner, wait).finally(mine.over);
    };
    return {
        read: (characterid, line, manner = '') => speak(
            {characterid, line, glitch: manner !== '' && manner !== 'slower'},
            ['slower', 'fast'].includes(manner) ? manner : '',
            1,
            PATIENCE
        ),
        call: (rule, action, loudness) => speak({rule, action}, '', loudness, WAIT),
        stop,
    };
};
