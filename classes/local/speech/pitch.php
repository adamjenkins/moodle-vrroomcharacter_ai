<?php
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

namespace vrroomcharacter_ai\local\speech;

/**
 * How high a voice in a WAV sound speaks: enough to tell a woman's from a man's.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pitch {
    /** Samples a second the sound is thinned out to. */
    const RATE = 4000;
    /** Samples of a piece that is measured (40 ms), and the shortest and longest wave looked for (400 to 70 a second). */
    const PIECE = 160;
    /** See PIECE. */
    const SHORTEST = 10;
    /** See PIECE. */
    const LONGEST = 57;
    /** Fewer pieces with a voice in them than this say nothing. */
    const ENOUGH = 6;
    /** Seconds of a sound that are measured, from its start: a server may send one of any length. */
    const SECONDS = 20;

    /**
     * The middle pitch of a sound.
     *
     * @param string $wav
     * @return float|null Waves a second; null when it is no plain 16-bit WAV of one channel, or has too little voice in it
     */
    public static function of(string $wav): ?float {
        $samples = self::thinned($wav);
        $found = [];
        $end = count($samples) - self::PIECE - self::LONGEST;
        for ($at = 0; $at < $end; $at += self::PIECE) {
            $wave = self::wave(array_slice($samples, $at, self::PIECE + self::LONGEST));
            if ($wave) {
                $found[] = self::RATE / $wave;
            }
        }
        sort($found);
        return count($found) < self::ENOUGH ? null : $found[intdiv(count($found), 2)];
    }

    /**
     * The sound with RATE samples a second, each the mean of those it stands for.
     *
     * @param string $wav
     * @return float[] Empty for a sound that cannot be measured
     */
    private static function thinned(string $wav): array {
        if (strlen($wav) < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 8) !== 'WAVEfmt ') {
            return [];
        }
        $format = unpack('Vsize/vcode/vchannels/Vrate/Vbytes/vblock/vbits', substr($wav, 16, 20));
        $data = strpos($wav, 'data', min(strlen($wav), 20 + $format['size']));
        $step = intdiv($format['rate'], self::RATE);
        if ($format['code'] !== 1 || $format['bits'] !== 16 || $format['channels'] !== 1 || $data === false || $step < 1) {
            return [];
        }
        $samples = [];
        foreach (str_split(substr($wav, $data + 8, 2 * $step * self::RATE * self::SECONDS), 2 * $step) as $piece) {
            if (strlen($piece) < 2 * $step) {
                break;
            }
            $sum = 0;
            foreach (unpack('v*', $piece) as $sample) {
                $sum += $sample > 32767 ? $sample - 65536 : $sample;
            }
            $samples[] = $sum / $step;
        }
        return $samples;
    }

    /**
     * The length of the wave that a piece of the sound repeats.
     *
     * @param float[] $samples PIECE + LONGEST of them
     * @return int|null In samples; null for silence and for sounds without a pitch
     */
    private static function wave(array $samples): ?int {
        $loud = 0;
        for ($i = 0; $i < self::PIECE; $i++) {
            $loud += $samples[$i] ** 2;
        }
        if ($loud < self::PIECE * 500 ** 2) {
            return null;
        }
        $like = [];
        for ($lag = self::SHORTEST - 1; $lag <= self::LONGEST; $lag++) {
            $same = $other = 0;
            for ($i = 0; $i < self::PIECE; $i++) {
                $same += $samples[$i] * $samples[$i + $lag];
                $other += $samples[$i + $lag] ** 2;
            }
            $like[$lag] = $other > 0 ? $same / sqrt($loud * $other) : 0;
        }
        // Two waves are as much alike as one: the first good peak counts.
        $good = max(.6, .88 * max($like));
        for ($lag = self::SHORTEST; $lag < self::LONGEST; $lag++) {
            if ($like[$lag] >= $good && $like[$lag] >= $like[$lag - 1] && $like[$lag] >= $like[$lag + 1]) {
                return $lag;
            }
        }
        return null;
    }
}
