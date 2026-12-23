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
 * The lines of a room's script read aloud, each kept once it was made: the same text with the same voice is asked of the
 * speech server once for everybody. In the site's cache directory, so "Purge all caches" empties it. What is said in a
 * talk with the AI is never kept.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class store {
    /** Seconds to wait for another student's request that makes the same sound. */
    const WAIT = 20;

    /**
     * A text as sound, kept or newly made.
     *
     * @param string $text
     * @param string $voice As server::synthesise()
     * @param string $language BCP 47 tag
     * @param float $lift As server::aged()
     * @return array {mimetype: string, audio: string (binary)}
     * @throws \moodle_exception as server::synthesise()
     */
    public static function speak(string $text, string $voice, string $language, float $lift = 1.0): array {
        $setup = array_map(
            fn($name) => (string)get_config('vrroomcharacter_ai', $name),
            ['speechurl', 'ttsmodel', 'speechformat']
        );
        $key = sha1(json_encode([$setup, $voice, $language, $text, ...($lift === 1.0 ? [] : [$lift])]));
        $file = make_cache_directory('vrroomcharacter_ai/speech/' . substr($key, 0, 2)) . '/' . $key;
        if ($kept = self::kept($file)) {
            return $kept;
        }
        // A class opens the same talk at once: one of them has it made.
        $lock = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai')->get_lock($key, self::WAIT);
        try {
            if ($kept = self::kept($file)) {
                return $kept;
            }
            $made = server::aged(server::synthesise($text, $voice, $language), $lift);
            // Whole or not at all, for whoever reads it meanwhile.
            $new = $file . '.' . random_string(8);
            if (file_put_contents($new, $made['mimetype'] . "\n" . $made['audio']) !== false) {
                rename($new, $file);
            }
            return $made;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * A kept sound.
     *
     * @param string $file
     * @return array|null As speak()
     */
    private static function kept(string $file): ?array {
        $content = is_readable($file) ? (string)file_get_contents($file) : '';
        [$type, $audio] = explode("\n", $content, 2) + [1 => ''];
        return $audio === '' ? null : ['mimetype' => $type, 'audio' => $audio];
    }
}
