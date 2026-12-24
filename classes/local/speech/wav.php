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
 * WAV sounds made smaller for keeping: 8 bits a sample on the logarithmic scale of the telephone (G.711 mu-law) in place of 16,
 * half the size. Browsers play it as any WAV.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class wav {
    /** The largest sample the scale takes, and what it adds before the logarithm (G.711). */
    const CLIP = 32635;
    /** See CLIP. */
    const BIAS = 132;

    /**
     * A sound at half its size.
     *
     * @param array $sound {mimetype, audio}
     * @return array The sound; anything but a plain 16-bit WAV as it was
     */
    public static function pack(array $sound): array {
        $wav = $sound['audio'];
        if (strlen($wav) < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 8) !== 'WAVEfmt ') {
            return $sound;
        }
        $format = unpack('Vsize/vcode/vchannels/Vrate/Vbytes/vblock/vbits', substr($wav, 16, 20));
        if (
            $format['code'] !== 1 || $format['bits'] !== 16 || $format['channels'] < 1
                || 20 + $format['size'] > strlen($wav)
        ) {
            return $sound;
        }
        $data = strpos($wav, 'data', 20 + $format['size']);
        if ($data === false) {
            return $sound;
        }
        $scale = self::scale();
        $small = '';
        // In pieces: a number in PHP takes many times the room of a sample.
        foreach (str_split(substr($wav, $data + 8), 65536) as $piece) {
            foreach (unpack('v*', substr($piece, 0, strlen($piece) & ~1)) as $sample) {
                $small .= $scale[$sample >> 2];
            }
        }
        ['channels' => $channels, 'rate' => $rate] = $format;
        $count = strlen($small);
        $body = 'WAVEfmt ' . pack('VvvVVvvv', 18, 7, $channels, $rate, $rate * $channels, $channels, 8, 0)
            . 'fact' . pack('VV', 4, intdiv($count, $channels)) . 'data' . pack('V', $count) . $small . ($count % 2 ? "\0" : '');
        return ['audio' => 'RIFF' . pack('V', strlen($body)) . $body] + $sound;
    }

    /**
     * The mu-law byte of each sample, by its upper 14 bits (the scale knows no more).
     *
     * @return string[]
     */
    private static function scale(): array {
        static $scale = [];
        for ($i = count($scale); $i < 16384; $i++) {
            $sample = $i << 2;
            $sample = $sample > 32767 ? $sample - 65536 : $sample;
            $sign = $sample < 0 ? 0x80 : 0;
            $size = min(abs($sample), self::CLIP) + self::BIAS;
            $exponent = (int)floor(log($size >> 7, 2));
            $scale[] = chr(~($sign | ($exponent << 4) | (($size >> ($exponent + 3)) & 0x0F)) & 0xFF);
        }
        return $scale;
    }
}
