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
 * A recording as speech servers read it. Browsers record WebM (Chrome, Edge, Firefox), Ogg (Firefox) or MP4 (Safari), and
 * Ollama refuses WebM: the browser itself turns its own recording into a WAV.
 *
 * @module     vrroomcharacter_ai/wav-lazy
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** Samples in a second: what speech recognition works with; 15 seconds take 480 KB. */
const RATE = 16000;

/**
 * Samples as a WAV file: one channel, 16 bits.
 *
 * @param {Float32Array} samples From -1 to 1
 * @param {number} rate Samples in a second
 * @returns {ArrayBuffer}
 */
const wavOf = (samples, rate) => {
    const bytes = new DataView(new ArrayBuffer(44 + samples.length * 2));
    const word = (at, letters) => [...letters].forEach((letter, i) => bytes.setUint8(at + i, letter.charCodeAt(0)));
    word(0, 'RIFF');
    bytes.setUint32(4, 36 + samples.length * 2, true);
    word(8, 'WAVEfmt ');
    bytes.setUint32(16, 16, true);
    bytes.setUint16(20, 1, true);
    bytes.setUint16(22, 1, true);
    bytes.setUint32(24, rate, true);
    bytes.setUint32(28, rate * 2, true);
    bytes.setUint16(32, 2, true);
    bytes.setUint16(34, 16, true);
    word(36, 'data');
    bytes.setUint32(40, samples.length * 2, true);
    samples.forEach((sample, i) => bytes.setInt16(44 + i * 2, Math.round(Math.max(-1, Math.min(1, sample)) * 32767), true));
    return bytes.buffer;
};

/**
 * The recording as WAV; as it was when the browser cannot read it.
 *
 * @param {Blob} blob
 * @param {number} [from] What is before, in ms, is left out
 * @param {number} [to] What is after, in ms, is left out
 * @returns {Promise<Blob>}
 */
export const toWav = async(blob, from = 0, to = Infinity) => {
    try {
        const Offline = window.OfflineAudioContext || window.webkitOfflineAudioContext;
        // Decoding brings the sound to the context's rate.
        const sound = await new Offline(1, 1, RATE).decodeAudioData(await blob.arrayBuffer());
        const channels = Array.from({length: sound.numberOfChannels}, (none, i) => sound.getChannelData(i)
            .subarray(Math.floor(from / 1000 * sound.sampleRate), Math.ceil(to / 1000 * sound.sampleRate)));
        const samples = channels[0].map((none, i) => channels.reduce((sum, channel) => sum + channel[i], 0) / channels.length);
        return samples.length ? new Blob([wavOf(samples, sound.sampleRate)], {type: 'audio/wav'}) : blob;
    } catch (e) {
        window.console.warn('vrroomcharacter_ai: the recording goes as it is', e);
        return blob;
    }
};
