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
 * Plays a character's line part by part, as slowly as the site wants it: the voices of a speech server speak faster than a
 * learner follows, and few servers take a speed. The browser keeps the pitch.
 *
 * @module     vrroomcharacter_ai/player-lazy
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @var {number} Never played slower than this (of the speed the voice spoke at): the words would come apart. */
const SLOWEST = 0.65;
/** @var {number} The rate of a part too short to count its words a minute, and of writing without spaces. */
const PLAIN = 0.85;
/** @var {number} How much slower a line is that the student asked to hear more slowly. */
const SLOWER = 0.8;
/** @var {number} Words a minute of somebody who speaks too fast, so that the student asks for slower words. */
const FAST = 260;
/** @var {number} The rate no voice is sped up over. */
const FASTEST = 1.5;
/** @var {number} Milliseconds of silence where a noise hid a word. */
const PAUSE = 450;
/** @var {number} Milliseconds to wait for a voice; then the line stays silent. */
export const WAIT = 6000;
/** @var {number} Most voices asked for at once: a speech server that is busy gets no queue from one page. */
const MOST = 2;
/** @var {number} Milliseconds to wait for a sound's length. */
const LENGTH_WAIT = 2000;

/**
 * How fast to play a part.
 *
 * @param {string} text Its words
 * @param {number} seconds How long it is as made
 * @param {number} pace Words a minute wanted, 0 for as made
 * @param {string} [manner] 'slower': the student asked for it more slowly; 'fast': somebody who speaks too fast
 * @param {number} [lift] How much quicker a voice age made the part
 * @returns {number} The playback rate
 */
export const rateFor = (text, seconds, pace, manner = '', lift = 1) => {
    const words = String(text).split(/\s+/).filter((word) => /[\p{L}\p{N}]/u.test(word)).length;
    const own = words / (seconds / 60);
    let rate = 1;
    if (manner === 'fast') {
        rate = own > 0 && Number.isFinite(own) && words > 3 ? FAST / own : FASTEST;
        return Math.round(Math.min(FASTEST, Math.max(1, rate)) * 100) / 100;
    }
    if (pace > 0 && (words < 4 || !Number.isFinite(own) || own <= 0)) {
        rate = Math.min(1, PLAIN / lift);
    } else if (pace > 0) {
        rate = Math.min(1, Math.max(SLOWEST / lift, pace / own));
    }
    return Math.round(rate * (manner === 'slower' ? SLOWER : 1) * 100) / 100;
};

/**
 * Plays one part to its end, or until state.cancelled.
 *
 * @param {Object} part {text, pause (a silence comes before it), lift (rateFor()), mimetype, audio (base64)}
 * @param {Object} state {cancelled, volume (0..1, optional)}; gets `audio`, the element, to pause it by
 * @param {number} pace As rateFor()
 * @param {string} [manner] As rateFor()
 * @returns {Promise<void>} Rejects when it cannot be played
 */
const playPart = async(part, state, pace, manner) => {
    const audio = new Audio(`data:${part.mimetype};base64,${part.audio}`);
    state.audio = audio;
    audio.volume = state.volume ?? 1;
    if (pace > 0 || manner) {
        if (!(audio.duration > 0)) {
            await new Promise((resolve) => {
                audio.onloadedmetadata = resolve;
                audio.onerror = resolve;
                window.setTimeout(resolve, LENGTH_WAIT);
            });
        }
        audio.preservesPitch = true;
        audio.playbackRate = rateFor(part.text, audio.duration, pace, manner, part.lift || 1);
    }
    if (part.pause) {
        await new Promise((resolve) => window.setTimeout(resolve, PAUSE));
    }
    if (state.cancelled) {
        return;
    }
    await new Promise((resolve, reject) => {
        audio.onended = resolve;
        audio.onpause = resolve;
        audio.onerror = () => reject(new Error('Audio failed'));
        audio.play().catch(reject);
    });
};

let asked = 0;

/**
 * Asks for a part, for WAIT at most. One given up counts until the server has answered it: it is still at work on it.
 *
 * @param {Function} fetchPart As playLine()
 * @param {number} chunk
 * @returns {Promise<Object>} Rejects when too many are asked for already, or it takes too long
 */
const ask = (fetchPart, chunk) => new Promise((resolve, reject) => {
    if (asked >= MOST) {
        reject(new Error('The speech server is busy'));
        return;
    }
    asked++;
    const timer = setTimeout(() => reject(new Error('The voice takes too long')), WAIT);
    const over = () => {
        asked--;
        clearTimeout(timer);
    };
    fetchPart(chunk).then((part) => {
        over();
        resolve(part);
        return part;
    }).catch((error) => {
        over();
        reject(error);
    });
});

/**
 * Plays every part of a line, each fetched as the one before it ends.
 *
 * @param {Function} fetchPart (number) => Promise of {text, count, mimetype, audio}
 * @param {Object} state {cancelled, heard}: heard counts the characters played
 * @param {number} pace As rateFor()
 * @param {string} [manner] As rateFor()
 * @returns {Promise<void>}
 */
export const playLine = async(fetchPart, state, pace, manner = '') => {
    let count = 1;
    for (let chunk = 0; chunk < count && !state.cancelled; chunk++) {
        const part = await ask(fetchPart, chunk);
        count = part.count;
        if (state.cancelled) {
            return;
        }
        await playPart(part, state, pace, manner);
        if (!state.cancelled) {
            state.heard += part.text.length + 1;
        }
    }
};
