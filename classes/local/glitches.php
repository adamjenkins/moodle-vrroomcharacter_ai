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

/**
 * The glitches of an AI character: short lines its author wrote, which the room shows in front of some of the AI's
 * replies until the student asks to hear it again. When is a fixed pattern, the same for every student, so a run can be
 * repeated and nobody has more chances than another; the AI knows nothing of it.
 *
 * On the card they are text, one to a line: "Kzzt... wel-- frie--", or with its kind first ("static: Kzzt..."), or for
 * another language with that too ("language ja: すみません").
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class glitches {
    /** The kinds the room can show; the first is the default. */
    const KINDS = ['garbled', 'fast', 'language', 'static'];
    /** Most glitch lines a character may have. */
    const MAX_LINES = 20;
    /** Longest glitch line. */
    const MAX_LENGTH = 200;
    /** The reply that glitches first, when the card does not say: the second after the opening line. */
    const DEFAULT_FIRST = 2;
    /** How many replies later the next one does, when the card does not say. */
    const DEFAULT_EVERY = 4;
    /** Highest number either may be. */
    const MAX_NUMBER = 40;

    /**
     * The glitch lines written on a card.
     *
     * @param string $text
     * @return array[] each {kind, text, lang}
     */
    public static function parse(string $text): array {
        $glitches = [];
        foreach (preg_split('/\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $line = trim($line);
            $kind = self::KINDS[0];
            $lang = '';
            $kinds = implode('|', self::KINDS);
            if (preg_match('/^(' . $kinds . ')(?:\s+([a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?))?\s*:\s*(.*)$/u', $line, $m)) {
                [, $kind, $lang, $line] = $m;
            }
            if ($line !== '') {
                $glitches[] = ['kind' => $kind, 'text' => $line, 'lang' => $lang];
            }
        }
        return $glitches;
    }

    /**
     * Whether a card's glitch lines are within the limits.
     *
     * @param mixed $text
     * @return bool
     */
    public static function valid($text): bool {
        if (!is_string($text)) {
            return false;
        }
        $glitches = self::parse($text);
        return count($glitches) <= self::MAX_LINES
            && !array_filter($glitches, fn($glitch) => \core_text::strlen($glitch['text']) > self::MAX_LENGTH);
    }

    /**
     * The glitch in front of a reply, or null: the character's first-th reply after its opening, then every every-th,
     * the lines used in turn. Never two replies in a row.
     *
     * @param array $card
     * @param int $number Which reply after the opening line this is, from 1
     * @return array|null {kind, text, lang}
     */
    public static function before(array $card, int $number): ?array {
        $glitches = self::parse((string)($card['glitches'] ?? ''));
        $first = max(1, (int)($card['glitchfirst'] ?? self::DEFAULT_FIRST));
        $every = max(2, (int)($card['glitchevery'] ?? self::DEFAULT_EVERY));
        if (!$glitches || $number < $first || ($number - $first) % $every !== 0) {
            return null;
        }
        return $glitches[intdiv($number - $first, $every) % count($glitches)];
    }
}
