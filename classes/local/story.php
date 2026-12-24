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
 * Where the student is in the room's story, in words for the prompt: what they have done, what they carry, whom they talked to,
 * and for a guide what comes next.
 *
 * It comes from mod_vrroom's own record of the attempt (host::story()), never from the browser. Without it a character knew of
 * nothing: a student with the drawing in their bag said "I have it" and heard "I do not know what you mean" (2026-12-23).
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class story {
    /** Most tasks, things and people named: a small model minds a short list. */
    const MOST = 4;
    /** Longest description of a thing, in characters. */
    const MAX_TEXT = 50;
    /** Longest line quoted from an earlier talk, in characters. */
    const MAX_LINE = 120;
    /** The guide, for somebody who has never heard their name. */
    const A_GUIDE = 'the person here who shows them around (you do not know their name)';

    /** Parts of a name that many people share. */
    const TITLES = ['the', 'mr', 'mrs', 'ms', 'miss', 'mx', 'dr', 'prof', 'professor', 'sir', 'lady', 'st'];

    /**
     * The story so far for a character, its texts plain.
     *
     * @param \cm_info $cm The activity, its context and the user's capability already checked
     * @param string $characterid
     * @param \stdClass|null $attempt The caller's own attempt; null in a teacher's preview
     * @param callable $plain Teacher-written text to plain text
     * @return array|null As mod_vrroom's host::story(); null in a preview or when mod_vrroom cannot say
     */
    public static function of(\cm_info $cm, string $characterid, ?\stdClass $attempt, callable $plain): ?array {
        $host = \mod_vrroom\local\character\host::class;
        $story = $attempt && method_exists($host, 'story') ? $host::story($cm, $characterid, $attempt) : null;
        if (!$story) {
            return null;
        }
        $line = fn($text): string => prompt_builder::neutralise($plain((string)$text), '');
        $story['done'] = array_map($line, $story['done']);
        $story['guides'] = array_map($line, $story['guides']);
        foreach (['carries', 'met'] as $list) {
            $story[$list] = array_map(fn($entry) => array_map($line, $entry), $story[$list]);
        }
        $character = conversation_manager::find_character((int)$cm->instance, $characterid) ?? [];
        if (empty($character[character_settings::KEY]['knowsstory'])) {
            // A woman of ancient Croton sent the student to "Kuba" (2026-12-24): only who has a name in their card can know it.
            $card = implode("\n", array_map($line, self::texts($character)));
            $story['guides'] = array_values(array_unique(array_map(
                fn($name) => self::names($card, $name) ? $name : self::A_GUIDE,
                $story['guides']
            )));
        }
        if (!$story['guide'] && empty($character[character_settings::KEY]['knowsstory'])) {
            // The student's tasks, talks and clues are the student's own. Told of a clue as true, a teacher who was never to have
            // heard of Pythagoras saw his picture too (2026-12-23). What the script lets the student show this
            // very person is theirs to know: "I have it".
            $shown = self::shown_to($character);
            $story['carries'] = array_values(array_filter(
                $story['carries'],
                fn($thing) => in_array($thing['id'] ?? '', $shown, true)
            ));
            $story['done'] = $story['met'] = [];
        }
        // The room beyond an open door, for a guide who speaks of their own room only; an older mod_vrroom does not tell it.
        $story['onward'] = $line($story['onward'] ?? '');
        if ($story['next']) {
            foreach (['title', 'name', 'room'] as $key) {
                $story['next'][$key] = $line($story['next'][$key]);
            }
        }
        return $story;
    }

    /**
     * What a character's card says in words: its role and what it can say, no ids.
     *
     * @param array $character The scene character
     * @return string[]
     */
    private static function texts(array $character): array {
        $ai = (array)($character[character_settings::KEY] ?? []);
        $lists = [$ai['goals'] ?? [], $ai['closing'] ?? [], $ai['wants'] ?? [], $character['dialogue']['lines'] ?? []];
        $texts = [$character['persona'] ?? '', $character['goal'] ?? '', $ai['holds'] ?? '', $ai['opening'] ?? ''];
        foreach ($lists as $list) {
            foreach (array_filter((array)$list, 'is_array') as $entry) {
                $texts = array_merge($texts, [$entry['text'] ?? ''], (array)($entry['leads'] ?? []));
            }
        }
        return array_filter($texts, 'is_string');
    }

    /**
     * Whether a card names somebody: by the whole name, or by a part of it, as "Kuba" for Kuba Nowak. A name with capitals has to
     * stand there as it is written ("You will help" names no Will), and its title alone names nobody.
     *
     * @param string $card The card's texts
     * @param string $name
     * @return bool
     */
    private static function names(string $card, string $name): bool {
        if ($name === \core_text::strtolower($name)) {
            // Japanese and other writing without capitals.
            return (bool)goals::find($name, $card);
        }
        $has = fn(string $words): bool =>
            (bool)preg_match('/(?<![\p{L}\p{M}\p{N}])' . preg_quote($words, '/') . '(?![\p{L}\p{M}\p{N}])/u', $card);
        if ($has(trim($name))) {
            return true;
        }
        foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $small = \core_text::strtolower($part);
            if ($part !== $small && !in_array($small, self::TITLES, true) && $has($part) && !$has($small)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The items a student can show a character: those its script has a reply for.
     *
     * @param array $character The scene character
     * @return string[] Item ids
     */
    private static function shown_to(array $character): array {
        $replies = array_merge(...array_map(
            fn($line) => array_values(array_filter((array)($line['replies'] ?? []), 'is_array')),
            array_values(array_filter((array)($character['dialogue']['lines'] ?? []), 'is_array'))
        ));
        return array_values(array_filter(array_column($replies, 'show'), 'is_string'));
    }

    /**
     * The part of the prompt that tells it.
     *
     * @param array|null $story of(); with `said`: the character's last line in an earlier talk, when there was one
     * @return string '' when there is nothing to tell
     */
    public static function prompt(?array $story): string {
        if (!$story) {
            return '';
        }
        $lines = [];
        if ($story['done']) {
            $done = array_slice($story['done'], 0, self::MOST);
            $lines[] = '- Done by the student, the newest first: "' . implode('", "', $done) . '".';
        }
        if ($story['carries']) {
            $things = array_map(function ($thing) {
                $text = \core_text::strlen($thing['text']) > self::MAX_TEXT
                    ? rtrim(\core_text::substr($thing['text'], 0, self::MAX_TEXT)) . '...' : $thing['text'];
                return $thing['name'] . ($text === '' ? '' : ' (' . $text . ')');
            }, array_slice($story['carries'], 0, self::MOST));
            $lines[] = '- The student has with them: ' . implode('; ', $things) . '.';
        }
        if ($story['met']) {
            $lines[] = '- The student has talked with: '
                . implode(', ', array_unique(array_column(array_slice($story['met'], 0, self::MOST), 'name'))) . '.';
        }
        if (($story['said'] ?? '') !== '') {
            $lines[] = '- You two have talked before. You ended with: "' . $story['said'] . '".';
        }
        if ($lines) {
            array_unshift($lines, 'THE STORY SO FAR (it is true; use it when it helps, never recite it):');
            if ($story['done'] || $story['carries']) {
                $lines[] = '- "It", "this", "I have it": the student means one of these things, or what they have just done.'
                    . ' Show that you understand.';
            }
            $lines[] = '- Speak only of what you could have seen, heard or been told. What your role does not know, you do'
                . ' not know.';
        }
        return implode("\n", array_merge($lines, self::next($story)));
    }

    /**
     * What comes next: a guide says it, the others send the student to a guide.
     *
     * @param array $story
     * @return string[]
     */
    private static function next(array $story): array {
        $lines = [];
        $next = $story['next'];
        if ($story['guide'] && $next) {
            $lines[] = 'WHAT COMES NEXT (you guide the student; they must never have to guess):';
            $lines[] = '- The next task of the student is "' . $next['title'] . '"' . match (true) {
                $next['self'] => ', and it is done with YOU, in this talk: say plainly what you need from them.',
                $next['name'] === '' => '.',
                $next['here'] => ': ' . $next['name'] . ', here in this place.',
                default => ': ' . $next['name'] . ($next['room'] === '' ? '' : ', in another place (' . $next['room'] . ')') . '.',
            };
            $lines[] = '- When the student asks what to do, is stuck or talks of other things, say this in your own words:'
                . ' to whom or where to go, and why.';
            // It made up what to talk about there ("ask him about the stone", gemma3:12b, 2026-12-23).
            $lines[] = '- Of that task you know only what stands here and in your role. Never make up a detail, a thing or a'
                . ' question for it.'
                . ($next['name'] === '' || $next['self'] ? '' : ' Asked for more, you say: ask ' . $next['name'] . '.');
        } else if ($story['guide'] && ($story['onward'] ?? '') !== '') {
            $lines[] = 'THE WAY ON: a door here is open and leads to "' . $story['onward'] . '".';
            $lines[] = '- When the student asks where it leads or what lies behind it, say so in your own words. Of that place you'
                . ' know only its name and what stands in your role. Never make up who or what is there.';
        } else if (!$story['guide'] && $story['guides'] && empty($story['busy'])) {
            $lines[] = 'WHEN THE STUDENT ASKS WHAT TO DO NEXT: you do not know it. Send them to '
                . implode(' or ', $story['guides']) . ', who does.';
        }
        if ($story['waits']) {
            $lines[] = 'NOT YET: something else in the story has to happen before the goal above. Talk with the student, but do not'
                . ' agree to it or finish it now: "progress" is 0.'
                . ($story['guide'] || !$story['guides'] ? '' : ' Send them to ' . implode(' or ', $story['guides']) . '.');
        }
        return $lines;
    }

    /**
     * What the character does about a student who asks what to do next.
     *
     * @param array|null $story
     * @return string '' when it has nothing to say to that
     */
    public static function answer(?array $story): string {
        if (!empty($story['busy'])) {
            // This talk is what they are to do: nobody is sent away from it.
            return '';
        }
        if ($story && $story['guide'] && $story['next']) {
            return 'THIS TURN: the student asks what to do. Tell them now, in one or two short and easy sentences, what comes next'
                . ' (see WHAT COMES NEXT), as your role would. No riddle, and do not ask whether they understood.';
        }
        if ($story && $story['guide'] && ($story['onward'] ?? '') !== '') {
            return 'THIS TURN: the student asks what to do. Tell them now, in one or two short and easy sentences, that the way on'
                . ' is open and leads to "' . $story['onward'] . '" (see THE WAY ON), as your role would.';
        }
        if ($story && !$story['guide'] && $story['guides']) {
            return 'THIS TURN: the student asks what to do. Send them kindly to ' . implode(' or ', $story['guides']) . '.';
        }
        return '';
    }
}
