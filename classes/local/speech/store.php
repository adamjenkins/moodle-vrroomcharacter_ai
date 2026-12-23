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
 * The lines of rooms' scripts read aloud, each kept once it was made: the same words by the same voice are asked of the speech
 * server once for every room and everybody. In a file area of the site, up to the space the administrator gives it; beyond
 * that in the cache directory, which "Purge all caches" empties. What is said in a talk with the AI is never kept.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class store {
    /** Where the files are: the system context, item 0. */
    const AREA = ['component' => 'vrroomcharacter_ai', 'filearea' => 'speech', 'itemid' => 0, 'filepath' => '/'];
    /** Megabytes the file area may take, by default. */
    const SPACE = 300;
    /** Seconds the task that makes sounds in advance waits for a student's request that makes the same one. */
    const WAIT = 5;
    /** Seconds after a page asked for a sound that was not there in which nothing is made in advance. */
    const FIRST = 30;

    /**
     * The name of a sound: what it is made of.
     *
     * @param string $text
     * @param string $voice As the server knows it (server::voice_in())
     * @param float $lift As server::aged()
     * @return string
     */
    public static function key(string $text, string $voice, float $lift): string {
        $setup = array_map(
            fn($name) => (string)get_config('vrroomcharacter_ai', $name),
            ['speechurl', 'ttsmodel', 'speechformat']
        );
        return sha1(json_encode([$setup, $voice, $lift, $text]));
    }

    /**
     * A text as sound, kept or newly made.
     *
     * @param string $text
     * @param string $voice As key()
     * @param float $lift As key()
     * @param bool $ahead Made in advance: no student waits for it
     * @return array {mimetype: string, audio: string (binary)}
     * @throws \moodle_exception as server::synthesise(); error:speechbusy when another request still makes it, or others are first
     */
    public static function speak(string $text, string $voice, float $lift = 1.0, bool $ahead = false): array {
        $key = self::key($text, $voice, $lift);
        if ($kept = self::kept($key)) {
            return $kept;
        }
        if (!$ahead) {
            \cache::make('vrroomcharacter_ai', 'rate')->set('voiceasked', time());
        }
        // A class opens the same talk at once: one of them has it made, the others' pages ask again in a moment.
        $lock = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai')
            ->get_lock($key, $ahead ? self::WAIT : 0, 2 * server::TIMEOUT);
        if (!$lock) {
            throw $ahead ? new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai') : turnstile::busy();
        }
        try {
            if ($kept = self::kept($key)) {
                return $kept;
            }
            $sound = $ahead ? server::synthesise($text, $voice)
                : turnstile::pass(fn() => server::synthesise($text, $voice, '', server::NOW));
            $made = wav::pack(server::aged($sound, $lift));
            self::keep($key, $made);
            return $made;
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a page has just asked for a sound that was not there.
     *
     * @return bool
     */
    public static function somebody_waits(): bool {
        return (int)\cache::make('vrroomcharacter_ai', 'rate')->get('voiceasked') > time() - self::FIRST;
    }

    /**
     * Which of these sounds the file area has.
     *
     * @param string[] $keys
     * @return string[]
     */
    public static function ready(array $keys): array {
        return array_values(array_intersect($keys, array_map(fn($file) => $file->get_filename(), self::files())));
    }

    /**
     * Whether the file area may take more.
     *
     * @return bool
     */
    public static function has_space(): bool {
        return self::size() < self::space();
    }

    /**
     * The bytes the sounds take.
     *
     * @return int
     */
    public static function size(): int {
        global $DB;
        return (int)$DB->get_field('files', 'SUM(filesize)', ['contextid' => SYSCONTEXTID] + self::AREA);
    }

    /**
     * The bytes they may take.
     *
     * @return int
     */
    public static function space(): int {
        $space = get_config('vrroomcharacter_ai', 'speechspace');
        return max(0, $space === false ? self::SPACE : (int)$space) * 1024 * 1024;
    }

    /**
     * Deletes the sounds no room has any more.
     *
     * @param string[] $wanted The keys of those to keep
     * @param int $before Only those made before this time: a room that is being saved may just have made its own
     * @return int How many
     */
    public static function clean(array $wanted, int $before): int {
        $wanted = array_flip($wanted);
        $gone = array_filter(self::files(), fn($file) => !isset($wanted[$file->get_filename()])
            && $file->get_timecreated() < $before);
        array_walk($gone, fn($file) => $file->delete());
        return count($gone);
    }

    /**
     * The files of the area.
     *
     * @return \stored_file[]
     */
    private static function files(): array {
        return get_file_storage()->get_area_files(
            SYSCONTEXTID,
            self::AREA['component'],
            self::AREA['filearea'],
            self::AREA['itemid'],
            'id',
            false
        );
    }

    /**
     * The path of a sound in the cache directory.
     *
     * @param string $key
     * @return string
     */
    private static function path(string $key): string {
        return make_cache_directory('vrroomcharacter_ai/speech/' . substr($key, 0, 2)) . '/' . $key;
    }

    /**
     * A kept sound.
     *
     * @param string $key
     * @return array|null As speak()
     */
    private static function kept(string $key): ?array {
        $file = get_file_storage()->get_file(SYSCONTEXTID, ...[...array_values(self::AREA), $key]);
        if ($file) {
            return ['mimetype' => $file->get_mimetype(), 'audio' => $file->get_content()];
        }
        $path = self::path($key);
        [$type, $audio] = explode("\n", is_readable($path) ? (string)file_get_contents($path) : '', 2) + [1 => ''];
        return $audio === '' ? null : ['mimetype' => $type, 'audio' => $audio];
    }

    /**
     * Keeps a sound.
     *
     * @param string $key
     * @param array $made {mimetype, audio}
     * @return void
     */
    private static function keep(string $key, array $made): void {
        if (self::has_space()) {
            get_file_storage()->create_file_from_string(
                ['contextid' => SYSCONTEXTID, 'filename' => $key, 'mimetype' => $made['mimetype']] + self::AREA,
                $made['audio']
            );
            return;
        }
        // Whole or not at all, for whoever reads it meanwhile.
        $path = self::path($key);
        $new = $path . '.' . random_string(8);
        if (file_put_contents($new, $made['mimetype'] . "\n" . $made['audio']) !== false) {
            rename($new, $path);
        }
    }
}
