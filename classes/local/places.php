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

namespace vrroomcharacter_ai\local;

use vrroomcharacter_ai\local\ai\prompt_builder;

/**
 * The places a character may send the student to in one turn, and point at (DESIGN.md "Giving directions and pointing").
 *
 * The room's viewer sends them with each student turn: an id, a name and where it is from where the visitor stands. All of
 * it is untrusted text from the browser. mod_vrroom's host::place_ids() says which ids the character may point at (the
 * target of an unfinished find-it task is not among them); any other id is dropped here, before the prompt is built.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class places {
    /** Most places read from a request. */
    const MAX_SENT = 40;
    /** Most places in a prompt (it grows with each one, and the models are small). */
    const MAX_PROMPT = 12;
    /** Longest name, in characters. */
    const MAX_NAME = 60;
    /** Longest description of where a place is, in characters. */
    const MAX_WORDS = 120;

    /**
     * The ids the character may point at for this student, from mod_vrroom. None when mod_vrroom cannot say: this plugin
     * cannot tell which things a task asks the student to find, so it would risk giving an answer away.
     *
     * @param \cm_info $cm The activity, its context and the user's capability already checked
     * @param string $characterid
     * @param \stdClass|null $attempt The caller's own attempt; null in a teacher's preview
     * @return string[]
     */
    public function allowed_ids(\cm_info $cm, string $characterid, ?\stdClass $attempt): array {
        $host = \mod_vrroom\local\character\host::class;
        return method_exists($host, 'place_ids') ? $host::place_ids($cm, $characterid, $attempt) : [];
    }

    /**
     * The places for one turn's prompt: known ids only, plain one-line text, those the student named first, then the
     * viewer's order.
     *
     * @param array $sent What the browser sent: arrays {id, name, words}
     * @param string[] $allowed The ids the character may point at
     * @param string $said What the student said
     * @return array[] At most MAX_PROMPT arrays {id, name, words}
     */
    public function for_prompt(array $sent, array $allowed, string $said): array {
        $named = [];
        $others = [];
        $seen = [];
        foreach (array_slice($sent, 0, self::MAX_SENT) as $place) {
            $id = (string)($place['id'] ?? '');
            $name = self::line((string)($place['name'] ?? ''), self::MAX_NAME);
            if ($name === '' || in_array($id, $seen, true) || !in_array($id, $allowed, true)) {
                continue;
            }
            $seen[] = $id;
            $clean = ['id' => $id, 'name' => $name, 'words' => self::line((string)($place['words'] ?? ''), self::MAX_WORDS)];
            if (self::names($said, $name)) {
                $named[] = $clean;
            } else {
                $others[] = $clean;
            }
        }
        return array_slice(array_merge($named, $others), 0, self::MAX_PROMPT);
    }

    /**
     * Whether a text (a character's goal) names a place: its whole name, with or without its own "the".
     *
     * @param string $text
     * @param string $name
     * @return bool
     */
    public static function named_in(string $text, string $name): bool {
        $plain = fn(string $s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', \core_text::strtolower($s)) ?? '');
        $name = preg_replace('/^the /', '', $plain($name));
        return $name !== '' && str_contains($plain($text), $name);
    }

    /**
     * Whether a turn is about a place: the student named it, or the character's reply does or says where it is with the
     * place's own words. The model sometimes pairs the right words with another place's code (the cash machine of its role,
     * pointed out at a customer: 5 of 8 times on gemma3:12b), and a wrong point is worse than none.
     *
     * @param array $place {name, words}
     * @param string $said What the student said
     * @param string $reply What the character answers
     * @return bool
     */
    public static function is_about(array $place, string $said, string $reply): bool {
        if (self::named_in($said, $place['name']) || self::named_in($reply, $place['name'])) {
            return true;
        }
        foreach (preg_split('/[,、，]/u', $place['words']) ?: [] as $part) {
            if (self::named_in($reply, $part)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether what the student said names a place: its whole name, or one of the name's longer words.
     *
     * @param string $said
     * @param string $name
     * @return bool
     */
    private static function names(string $said, string $name): bool {
        $said = \core_text::strtolower($said);
        $name = \core_text::strtolower($name);
        if (str_contains($said, $name)) {
            return true;
        }
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (\core_text::strlen($word) >= 4 && str_contains($said, $word)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Browser text as one short line of plain text that cannot pose as a part of the prompt.
     *
     * @param string $text
     * @param int $max
     * @return string
     */
    private static function line(string $text, int $max): string {
        $text = prompt_builder::neutralise(clean_param($text, PARAM_TEXT), '');
        return trim(\core_text::substr($text, 0, $max));
    }
}
