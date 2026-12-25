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
 * Whether somebody speaks into the microphone, and when. Speech stands out from the sound of the room itself, has the tone of a
 * voice, and is about as loud as this person was before: a quiet voice in a quiet room counts; a fan, a knock, a rustle, and
 * somebody else further away do not.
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
/** Speech with pauses no longer than so many parts (0.5 s) is one phrase. */
const PAUSE = 12;
/** So many parts of a phrase have the tone of a voice at the least: "no" has five or more. */
const TONE = 3;
/** A tone repeats itself so exactly (1: without any change). */
const REPEATS = 0.6;
/** The tones of voices, in Hz, from a deep man's to a child's. */
const DEEPEST = 70;
const HIGHEST = 400;
/** What a tone is looked for in has about so many samples in a second. */
const TONE_RATE = 4000;
/** A phrase is at least this share (-12 dB) as loud as the person usually is. */
const AS_USUAL = 0.25;
/** A phrase is as loud as its parts are but for the loudest fifth. */
const LOUDNESS = 0.8;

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
 * How loud a sound is.
 *
 * @param {Float32Array} samples
 * @returns {number} RMS, 0..1
 */
export const loudnessOf = (samples) => Math.sqrt(samples.reduce((sum, v) => sum + v * v, 0) / samples.length);

/**
 * Whether a sound has the tone of a voice: it repeats itself as often in a second as vocal cords do.
 *
 * @param {Float32Array} samples One part
 * @param {number} rate Samples in a second
 * @returns {boolean}
 */
export const hasTone = (samples, rate) => {
    const step = Math.max(1, Math.round(rate / TONE_RATE));
    const few = Array.from({length: Math.floor(samples.length / step)},
        (none, i) => samples.subarray(i * step, (i + 1) * step).reduce((sum, v) => sum + v, 0) / step);
    const mean = few.reduce((sum, v) => sum + v, 0) / few.length;
    const wave = few.map((v) => v - mean);
    const alike = (lag) => {
        let both = 0;
        let one = 0;
        let other = 0;
        for (let i = lag; i < wave.length; i++) {
            both += wave[i] * wave[i - lag];
            one += wave[i] ** 2;
            other += wave[i - lag] ** 2;
        }
        return both / (Math.sqrt(one * other) || 1);
    };
    // Every sound is like itself a moment later. A tone becomes unlike itself first, and then like itself again; a thud does not.
    let lag = 1;
    const longest = Math.floor(rate / step / DEEPEST);
    while (lag < longest && alike(lag) > 0) {
        lag++;
    }
    for (lag = Math.max(lag, Math.floor(rate / step / HIGHEST)); lag <= longest; lag++) {
        if (alike(lag) >= REPEATS) {
            return true;
        }
    }
    return false;
};

/**
 * Where in these parts somebody speaks.
 *
 * @param {number[]} loud The loudness of each part, the newest last
 * @param {boolean[]} tones Whether each part has the tone of a voice
 * @param {number} [usual] How loud this person usually is; 0 when that is not known
 * @returns {Object} {first, last (the first part of speech and the last; -1 when there is none), loud (how loud it is), faint
 *     (there was a voice, but not as loud as usual)}
 */
export const speechIn = (loud, tones, usual = 0) => {
    const levels = speechLevels(loud);
    // Each part is as loud as the quietest of the last three.
    const held = loud.map((none, i) => i < WORD - 1 ? 0 : Math.min(...loud.slice(i - WORD + 1, i + 1)));
    const spoken = held.map((v, i) => v > levels[Math.floor(i / STRETCH)]);
    const still = FADED * held.reduce((most, v, i) => spoken[i] ? Math.max(most, v) : most, 0);
    const phrases = [];
    spoken.forEach((is, i) => {
        if (is && i - (phrases.at(-1)?.at(-1) ?? -Infinity) <= PAUSE) {
            phrases.at(-1).push(i);
        } else if (is) {
            phrases.push([i]);
        }
    });
    const loudness = (parts) => parts.map((i) => loud[i]).sort((x, y) => x - y)[Math.floor(parts.length * LOUDNESS)];
    const toned = (parts) => tones.slice(parts[0] - WORD + 1, parts.at(-1) + 1).filter(Boolean).length;
    const near = phrases.filter((parts) => loudness(parts) >= usual * AS_USUAL);
    if (!near.some((parts) => toned(parts) >= TONE)) {
        return {first: -1, last: -1, loud: 0, faint: phrases.some((parts) => toned(parts) >= TONE)};
    }
    // Who speaks also says "it" and "of", which have little tone.
    const own = near.filter((parts) => toned(parts) > 0).flat();
    const last = own.filter((i) => held[i] > still).at(-1) ?? own.at(-1);
    return {first: own[0] - WORD + 1, last, loud: loudness(own), faint: false};
};

/**
 * Listens along with a recording that begins now.
 *
 * @param {MediaStream} stream
 * @param {number} [usual] How loud this person usually is; 0 when that is not known
 * @returns {Object|null} {look() → {deaf (the browser gives no sound to look at), first, last (when speech began and when it
 *     ended, as Date.now(); 0 when nobody has spoken), loud, faint (speechIn()'s)}, close()}; null when the browser cannot
 */
export const createEar = (stream, usual = 0) => {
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
    const tones = [];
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
                const part = data.subarray(at, at + size);
                loud.push(loudnessOf(part));
                tones.push(hasTone(part, audio.sampleRate));
                ends.push(heard + ms);
            }
            const {first, last, ...speech} = speechIn(loud, tones, usual);
            return {...speech, deaf: !loud.length, first: first < 0 ? 0 : ends[first] - ms, last: last < 0 ? 0 : ends[last]};
        },
        close() {
            audio.close();
        },
    };
};
