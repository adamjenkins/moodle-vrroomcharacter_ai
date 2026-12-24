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
 * How long a recording is, counted from its sound frames: the sizes and times written in a file can say anything.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording {
    /** WebM elements that hold others: Segment, Cluster, BlockGroup, Tracks, TrackEntry. */
    const WEBM_HOLDERS = ['18538067', '1f43b675', 'a0', '1654ae6b', 'ae'];
    /** MP4 boxes that hold others. */
    const MP4_HOLDERS = ['moov', 'trak', 'mdia', 'minf', 'stbl', 'moof', 'traf'];
    /** Samples in one sound frame of an MP4. */
    const MP4_FRAME = 1024;
    /** Samples in a second, at the most. */
    const MP4_RATE = 48000;
    /** And at the least. */
    const MP4_LEAST_RATE = 8000;

    /**
     * The length of a recording.
     *
     * @param string $audio The audio bytes
     * @param string $mimetype A key of server::UPLOAD_TYPES
     * @param float $most Seconds after which counting stops
     * @return float|null Seconds; null when it is no such recording, or none that a browser makes
     */
    public static function seconds(string $audio, string $mimetype, float $most): ?float {
        $seconds = match ($mimetype) {
            'audio/wav' => self::wav($audio),
            'audio/webm' => self::webm($audio, $most),
            'audio/ogg' => self::ogg($audio, $most),
            'audio/mp4' => self::mp4($audio),
            default => 0,
        };
        return $seconds > 0 ? $seconds : null;
    }

    /**
     * A plain WAV: all its bytes at the rate its head gives.
     *
     * @param string $audio
     * @return float 0 when it is none
     */
    private static function wav(string $audio): float {
        if (strlen($audio) < 44 || substr($audio, 0, 4) !== 'RIFF' || substr($audio, 8, 8) !== 'WAVEfmt ') {
            return 0;
        }
        $format = unpack('vcode/vchannels/Vrate/Vbytes/vblock/vbits', substr($audio, 20, 16));
        $bytes = $format['rate'] * $format['channels'] * $format['bits'] / 8;
        return $format['code'] === 1 && $bytes > 0 ? strlen($audio) / $bytes : 0;
    }

    /**
     * A WebM with Opus sound (Chrome, Edge, Firefox).
     *
     * @param string $audio
     * @param float $most
     * @return float 0 when it is none
     */
    private static function webm(string $audio, float $most): float {
        if (substr($audio, 0, 4) !== "\x1A\x45\xDF\xA3") {
            return 0;
        }
        $seconds = 0;
        $opus = false;
        $length = strlen($audio);
        for ($at = 0; $at < $length && $seconds <= $most;) {
            $idlength = self::vint_length($audio[$at]);
            $id = bin2hex(substr($audio, $at, $idlength));
            $at += $idlength;
            if ($at >= $length) {
                break;
            }
            $sizelength = self::vint_length($audio[$at]);
            $size = self::vint(substr($audio, $at, $sizelength));
            $at += $sizelength;
            if (in_array($id, self::WEBM_HOLDERS, true)) {
                // On into it, whatever size it gives: a live recording gives none.
                continue;
            }
            if ($id === '86') {
                if (rtrim(substr($audio, $at, $size), "\0") !== 'A_OPUS') {
                    return 0;
                }
                $opus = true;
            } else if (($id === 'a3' || $id === 'a1') && $size > 0 && $at < $length) {
                $head = self::vint_length($audio[$at]) + 3;
                if ($size <= $head || $at + $head >= $length) {
                    break;
                }
                if (ord($audio[$at + $head - 1]) & 0x06) {
                    // Several packets in one block: no browser does that.
                    return 0;
                }
                $seconds += self::opus(substr($audio, $at + $head, 2));
            }
            $at += $size;
        }
        return $opus ? $seconds : 0;
    }

    /**
     * An Ogg with Opus sound (Firefox).
     *
     * @param string $audio
     * @param float $most
     * @return float 0 when it is none
     */
    private static function ogg(string $audio, float $most): float {
        $seconds = 0;
        $opus = false;
        $packet = '';
        $length = strlen($audio);
        for ($at = 0; $at + 27 <= $length && $seconds <= $most;) {
            if (substr($audio, $at, 4) !== 'OggS') {
                return 0;
            }
            $count = ord($audio[$at + 26]);
            $sizes = array_map('ord', str_split(substr($audio, $at + 27, $count)));
            $at += 27 + $count;
            foreach ($count ? $sizes : [] as $size) {
                // Its beginning is all that is needed.
                $packet .= strlen($packet) < 8 ? substr($audio, $at, min($size, 8)) : '';
                $at += $size;
                if ($size === 255) {
                    // It goes on in the next piece.
                    continue;
                }
                if ($packet === 'OpusHead') {
                    $opus = true;
                } else if (!$opus) {
                    return 0;
                } else if ($packet !== 'OpusTags') {
                    $seconds += self::opus($packet);
                }
                $packet = '';
            }
        }
        return $seconds;
    }

    /**
     * An MP4 with AAC sound (Safari): its sound frames, whether listed at the front or in pieces.
     *
     * @param string $audio
     * @return float 0 when it is none
     */
    private static function mp4(string $audio): float {
        if (substr($audio, 4, 4) !== 'ftyp') {
            return 0;
        }
        $frames = 0;
        $rate = 0;
        $length = strlen($audio);
        for ($at = 0; $at + 8 <= $length;) {
            ['size' => $size, 'type' => $type] = unpack('Nsize/a4type', substr($audio, $at, 8));
            if (in_array($type, self::MP4_HOLDERS, true)) {
                $at += 8;
                continue;
            }
            if ($type === 'stsd' && substr($audio, $at + 20, 4) !== 'mp4a') {
                // Another sound has frames of another length.
                return 0;
            }
            if ($type === 'stsd' && $at + 50 <= $length) {
                $given = unpack('n', substr($audio, $at + 48, 2))[1];
                if ($given > 0 && $given < self::MP4_LEAST_RATE) {
                    // No browser records so thin a sound, and taken for more it would pass as shorter than it is.
                    return 0;
                }
                $given = $given === 0 || $given > self::MP4_RATE ? self::MP4_RATE : $given;
                // Of several, the one that makes the recording longest.
                $rate = $rate ? min($rate, $given) : $given;
            }
            if ($type === 'stsz' && $at + 20 <= $length) {
                $frames += unpack('N', substr($audio, $at + 16, 4))[1];
            } else if ($type === 'trun' && $at + 16 <= $length) {
                $frames += unpack('N', substr($audio, $at + 12, 4))[1];
            }
            if ($size === 1 && $at + 16 <= $length) {
                $size = unpack('J', substr($audio, $at + 8, 8))[1];
            }
            if ($size < 8) {
                // To the end of the file, or broken.
                break;
            }
            $at += $size;
        }
        return $rate ? $frames * self::MP4_FRAME / $rate : 0;
    }

    /**
     * How long one Opus packet sounds (RFC 6716, 3.1 and 3.2).
     *
     * @param string $packet Its first two bytes
     * @return float Seconds
     */
    private static function opus(string $packet): float {
        if ($packet === '') {
            return 0;
        }
        $first = ord($packet[0]);
        $config = $first >> 3;
        $milliseconds = match (true) {
            $config < 12 => [10, 20, 40, 60][$config & 3],
            $config < 16 => [10, 20][$config & 1],
            default => [2.5, 5, 10, 20][$config & 3],
        };
        $frames = match ($first & 3) {
            0 => 1,
            3 => ord($packet[1] ?? "\0") & 0x3F,
            default => 2,
        };
        return $milliseconds * $frames / 1000;
    }

    /**
     * How many bytes a WebM number takes, by its first one.
     *
     * @param string $first
     * @return int
     */
    private static function vint_length(string $first): int {
        $length = 1;
        for ($bit = 0x80; $bit > 1 && !(ord($first) & $bit); $bit >>= 1) {
            $length++;
        }
        return $length;
    }

    /**
     * A WebM number.
     *
     * @param string $bytes
     * @return int
     */
    private static function vint(string $bytes): int {
        $value = ord($bytes[0]) & ((1 << (8 - strlen($bytes))) - 1);
        for ($i = 1; $i < strlen($bytes); $i++) {
            $value = ($value << 8) | ord($bytes[$i]);
        }
        return $value;
    }
}
