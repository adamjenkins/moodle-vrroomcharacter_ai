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
 * Whether somebody speaks into the microphone, and when. Speech is what stands out from the sound of the room itself: a quiet
 * voice in a quiet room counts, a fan does not.
 *
 * @module     vrroomcharacter_ai/ear-lazy
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** How many samples an analyser keeps, the most it can (0.7 s): no word falls between two looks. */
const SAMPLES = 32768;
/** The loudness (RMS, 0..1) is taken of so many ms at a time, a part. */
const PART = 40;
/** Speech lasts so many parts at the least; a click or a knock is shorter. */
const WORD = 3;
/** The room's own loudness is that of the third quietest of so many parts (1 s, a stretch): people pause between words. */
const STRETCH = 25;
const QUIET_PART = 2;
/** The room is what was heard in so many stretches before, or after: a fan may start or stop, and browsers learn to take it out. */
const AROUND = 4;
/** Speech is so many times as loud as the room (6 dB). */
const OVER_ROOM = 2;
/** The least loudness taken as speech, however quiet the room (-48 dB). */
const LEAST = 0.004;
/** So much is speech in any case until there is another stretch to compare with. */
const SURE = 0.03;
/** Once somebody has spoken, less than this share of their loudest is silence: breath, or somebody far away. */
const FADED = 0.1;

/**
 * How loud speech is at the least in each stretch.
 *
 * @param {number[]} loud The loudness of each part
 * @returns {number[]}
 */
const speechLevels = (loud) => {
    const quiet = (parts) => [...parts].sort((a, b) => a - b)[Math.min(QUIET_PART, parts.length - 1)];
    const stretches = Array.from({length: Math.ceil(loud.length / STRETCH)},
        (none, i) => loud.slice(i * STRETCH, (i + 1) * STRETCH));
    // The last one is not whole yet, and says nothing of the others.
    const rooms = stretches.filter((parts) => parts.length === STRETCH).map(quiet);
    return stretches.map((parts, i) => {
        const around = [rooms.slice(Math.max(0, i - AROUND), i), rooms.slice(i + 1, i + 1 + AROUND)].filter((some) => some.length);
        const room = around.length ? Math.max(...around.map((some) => Math.min(...some))) : quiet(parts);
        const level = Math.max(LEAST, room * OVER_ROOM);
        return around.length ? level : Math.min(level, SURE);
    });
};

/**
 * Where in these parts somebody speaks.
 *
 * @param {number[]} loud The loudness of each part, the newest last
 * @returns {number[]} The first part of speech and the last; [-1, -1] when there is none
 */
export const speechIn = (loud) => {
    const levels = speechLevels(loud);
    // Each part is as loud as the quietest of the last three.
    const held = loud.map((none, i) => i < WORD - 1 ? 0 : Math.min(...loud.slice(i - WORD + 1, i + 1)));
    const spoken = held.map((v, i) => v > levels[Math.floor(i / STRETCH)]);
    const first = spoken.indexOf(true);
    if (first < 0) {
        return [-1, -1];
    }
    const still = FADED * held.reduce((most, v, i) => spoken[i] ? Math.max(most, v) : most, 0);
    return [first - WORD + 1, held.map((v, i) => spoken[i] && v > still).lastIndexOf(true)];
};

/**
 * Listens along with a recording that begins now.
 *
 * @param {MediaStream} stream
 * @returns {Object|null} {look() → {deaf (the browser gives no sound to look at), first, last (when speech began and when it
 *     ended, as Date.now(); 0 when nobody has spoken)}, close()}; null when the browser cannot
 */
export const createEar = (stream) => {
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) {
        return null;
    }
    const audio = new AudioContextClass();
    const analyser = audio.createAnalyser();
    analyser.fftSize = SAMPLES;
    audio.createMediaStreamSource(stream).connect(analyser);
    const data = new Float32Array(SAMPLES);
    const size = Math.round(audio.sampleRate * PART / 1000);
    const ms = size / audio.sampleRate * 1000;
    const loud = [];
    const ends = [];
    let heard = Date.now();
    return {
        look() {
            const now = Date.now();
            heard = Math.max(heard, now - SAMPLES / audio.sampleRate * 1000);
            if (audio.state && audio.state !== 'running') {
                // It gives zeros, which are not silence.
                heard = now;
            } else {
                analyser.getFloatTimeDomainData(data);
            }
            for (; now - heard >= ms; heard += ms) {
                const at = Math.max(0, SAMPLES - Math.round((now - heard) / 1000 * audio.sampleRate));
                loud.push(Math.sqrt(data.subarray(at, at + size).reduce((sum, v) => sum + v * v, 0) / size));
                ends.push(heard + ms);
            }
            const [first, last] = speechIn(loud);
            return {deaf: !loud.length, first: first < 0 ? 0 : ends[first] - ms, last: last < 0 ? 0 : ends[last]};
        },
        close() {
            audio.close();
        },
    };
};
