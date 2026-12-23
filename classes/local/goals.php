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
 * The list of goals a student meets in a talk with an AI character: what a teacher writes, what the AI claims, what counts.
 *
 * The AI reports the goals it thinks the student has met, each with the student's own words. Here plain PHP checks each
 * claim, keeps the record and says when the list is done; the AI never decides that (owner's brief, 2026-12-23). The check
 * proves that the student said the words, not that they meet the goal: that judgement stays the AI's.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class goals {
    /** The table: one row for each goal of a talk a student has begun. */
    const TABLE = 'vrroomcharacter_ai_goal';
    /** Most goals in one list. */
    const MOST = 8;
    /** Longest goal, in characters. */
    const MAX_TEXT = 120;
    /** Longest last line, in characters. */
    const MAX_CLOSING = 300;
    /** The talk of a list without an opening of its own. */
    const EVERY = '*';
    /** What an id looks like. */
    const ID_PATTERN = '/^[a-z][a-z0-9]{1,19}$/D';
    /** Ticks a student turn when the site says nothing: one mistake of the AI cannot finish a talk. */
    const TICKS = 1;
    /** Most ticks a site may allow. */
    const MAX_TICKS = 2;
    /** Student lines in one conversation when the site says nothing. */
    const TURNS = 30;
    /** Student turns without a tick before a hint, when the site says nothing. */
    const HINT_AFTER = 3;
    /** How near (0 to 1) the words of a claim must be to a goal's. */
    const NEAR = 0.8;
    /** Letters of writing without spaces between words. */
    const SPACELESS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}ー';

    /**
     * What is wrong with a card's lists.
     *
     * @param mixed $goals The card's goals
     * @param mixed $closing The card's last lines
     * @return string[] Error messages
     */
    public static function problems($goals, $closing): array {
        $wrong = [get_string('error:goals', 'vrroomcharacter_ai', (object)['most' => self::MOST, 'length' => self::MAX_TEXT])];
        $lineid = fn($entry) => !array_key_exists('opening', $entry)
            || (is_string($entry['opening']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $entry['opening']));
        if (!is_array($goals) || !array_is_list($goals) || !is_array($closing) || !array_is_list($closing)) {
            return $wrong;
        }
        $lists = [];
        foreach ($goals as $goal) {
            if (
                !is_array($goal) || array_diff(array_keys($goal), ['id', 'text', 'optional', 'opening']) || !$lineid($goal)
                    || !is_string($goal['id'] ?? null) || !preg_match(self::ID_PATTERN, $goal['id'])
                    || !is_string($goal['text'] ?? null) || trim($goal['text']) === ''
                    || \core_text::strlen($goal['text']) > self::MAX_TEXT || !is_bool($goal['optional'] ?? false)
            ) {
                return $wrong;
            }
            $lists[$goal['opening'] ?? self::EVERY][] = $goal;
        }
        foreach ($closing as $line) {
            if (
                !is_array($line) || array_diff(array_keys($line), ['text', 'opening']) || !$lineid($line)
                    || !is_string($line['text'] ?? null) || \core_text::strlen($line['text']) > self::MAX_CLOSING
            ) {
                return $wrong;
            }
        }
        foreach ($lists as $list) {
            $texts = array_map(fn($goal) => self::normalise($goal['text']), $list);
            if (
                count($list) > self::MOST || count(array_unique(array_column($list, 'id'))) < count($list)
                    || count(array_unique($texts)) < count($texts)
            ) {
                return $wrong;
            }
            if (!array_filter($list, fn($goal) => empty($goal['optional']))) {
                return [get_string('error:goalsrequired', 'vrroomcharacter_ai')];
            }
        }
        return [];
    }

    /**
     * The list of one talk: the one for the line it opens with, else the one for every other opening.
     *
     * @param array $card The character's card (character_settings::of())
     * @param string|null $opening The line it opened with, when by condition
     * @return array|null {talk, goals: [{id, text, optional}], closing}; null for a card without a list
     */
    public static function for_talk(array $card, ?string $opening): ?array {
        foreach ([$opening ?? $card['usualline'] ?? '', null] as $line) {
            $of = fn(array $entries) => array_values(array_filter($entries, fn($entry) => ($entry['opening'] ?? null) === $line));
            $goals = $of($card['goals'] ?? []);
            if ($goals) {
                $closing = $of($card['closing'] ?? []);
                return [
                    'talk' => $line ?? self::EVERY,
                    'goals' => array_map(fn($goal) => ['id' => $goal['id'], 'text' => trim($goal['text']),
                        'optional' => !empty($goal['optional'])], $goals),
                    'closing' => trim((string)($closing[0]['text'] ?? '')),
                ];
            }
        }
        return null;
    }

    /**
     * The student's record of a list, in its order; goals met for the first time get a row. A preview's stays in the session.
     *
     * @param \stdClass $conv The conversation; a preview's keeps its rows in `goalrows`
     * @param array $list for_talk()
     * @return \stdClass[] goal id => row
     */
    public static function rows(\stdClass $conv, array $list): array {
        global $DB;
        $where = ['attemptid' => (int)$conv->attemptid, 'characterid' => $conv->characterid, 'talk' => $list['talk']];
        $preview = conversation_manager::is_preview($conv);
        $had = $preview ? ($conv->goalrows ?? []) : array_column($DB->get_records(self::TABLE, $where, 'id ASC'), null, 'goalid');
        $rows = [];
        foreach ($list['goals'] as $goal) {
            $row = $had[$goal['id']] ?? null;
            if (!$row) {
                $row = (object)($where + ['vrroomid' => (int)$conv->vrroomid, 'userid' => (int)$conv->userid,
                    'goalid' => $goal['id'], 'goaltext' => $goal['text'], 'optional' => (int)$goal['optional'], 'quote' => null,
                    'turnid' => null, 'timeclaimed' => null, 'timemet' => null, 'turns' => null, 'hints' => 0, 'again' => 0,
                    'timecreated' => time()]);
                $row->id = $preview ? 0 : $DB->insert_record(self::TABLE, $row);
            }
            // The teacher's list as it is now decides what is required and how it reads.
            $row->goaltext = $goal['text'];
            $row->optional = (int)$goal['optional'];
            $rows[$goal['id']] = $row;
        }
        return $rows;
    }

    /**
     * Stores the record.
     *
     * @param \stdClass $conv
     * @param \stdClass[] $rows
     * @param int $lineid The id of the student's line this turn, for the claims made on it (their turnid is 0 until now)
     * @return void
     */
    public static function save(\stdClass $conv, array $rows, int $lineid = 0): void {
        global $DB;
        foreach ($rows as $row) {
            if ($row->turnid !== null && (int)$row->turnid === 0) {
                $row->turnid = $lineid;
            }
        }
        if (conversation_manager::is_preview($conv)) {
            $conv->goalrows = $rows;
            return;
        }
        foreach ($rows as $row) {
            $DB->update_record(self::TABLE, $row);
        }
    }

    /**
     * Takes the AI's claims that hold: the goal is on the list and not claimed yet, and the quoted words are the student's own,
     * in one message, and prove no other goal. At most one more than may be ticked, so that no single answer fills the list; a
     * claim not taken can be made again from the same message.
     *
     * @param \stdClass[] $rows rows(), changed in place
     * @param array $met The claims, [{goal: its words, quote}]
     * @param string[] $messages The student's messages in this conversation, line id => text; this turn's under 0
     * @param int $limit Ticks allowed in a turn
     * @return int How many were taken
     */
    public static function claim(array $rows, array $met, array $messages, int $limit): int {
        $used = [];
        foreach ($rows as $row) {
            if ($row->timeclaimed !== null && isset($messages[(int)$row->turnid])) {
                $place = self::find((string)$row->quote, $messages[(int)$row->turnid], $used[(int)$row->turnid] ?? []);
                if ($place) {
                    $used[(int)$row->turnid][] = $place;
                }
            }
        }
        $taken = 0;
        // Asked for its words once: a goal asked about again this turn is not kept for another.
        $asked = array_filter($rows, fn($row) => !empty($row->again));
        foreach ($rows as $row) {
            $row->again = 0;
        }
        foreach ($met as $claim) {
            $row = self::named($rows, (string)($claim['goal'] ?? ''));
            $quote = (string)($claim['quote'] ?? '');
            if ($taken > $limit || !$row || $row->timeclaimed !== null) {
                continue;
            }
            // The newest message first: that is the one the AI was asked about.
            foreach (array_reverse($messages, true) as $id => $message) {
                $place = self::find($quote, $message, $used[$id] ?? []);
                if ($place) {
                    $used[$id][] = $place;
                    $row->quote = \core_text::substr(trim($quote), 0, conversation_manager::MAX_TEXT);
                    $row->turnid = $id;
                    $row->timeclaimed = time();
                    $taken++;
                    break;
                }
            }
            if ($row->timeclaimed === null && !in_array($row, $asked, true) && self::normalise($quote) !== 'empty') {
                // Words the student never said prove nothing: the AI is asked for theirs with the next line.
                $row->again = (int)!array_filter($messages, fn($message) => self::find($quote, $message));
            }
        }
        return $taken;
    }

    /**
     * The goal the AI named: its words, or nearly (it drops a word, or adds "[done]"), when no other goal is as near.
     *
     * @param \stdClass[] $rows
     * @param string $name
     * @return \stdClass|null
     */
    public static function named(array $rows, string $name): ?\stdClass {
        // Writing without spaces is compared letter by letter.
        $parts = fn(string $text): array => array_values(array_unique(preg_match('/[' . self::SPACELESS . ']/u', $text)
            ? mb_str_split(str_replace(' ', '', $text), 1, 'UTF-8') : explode(' ', $text)));
        $name = self::normalise($name);
        if ($name === '') {
            return null;
        }
        $best = [];
        foreach ($rows as $row) {
            $goal = self::normalise($row->goaltext);
            if ($goal === $name) {
                return $row;
            }
            [$own, $said] = [$parts($goal), $parts($name)];
            $best[$row->goalid] = 2 * count(array_intersect($own, $said)) / (count($own) + count($said));
        }
        arsort($best);
        [$first, $second] = array_values($best) + [0, 0];
        return $first >= self::NEAR && $first > $second ? $rows[array_key_first($best)] : null;
    }

    /**
     * Ticks claimed goals, the required ones first and then the oldest claims, up to the limit.
     *
     * @param \stdClass[] $rows Changed in place
     * @param int $limit
     * @param int $lines How many lines the student has said in this talk so far, this one included
     * @return int How many were ticked
     */
    public static function tick(array $rows, int $limit, int $lines): int {
        $claimed = self::kept($rows);
        foreach (array_slice($claimed, 0, $limit) as $row) {
            $row->timemet = time();
            $row->turns = $lines;
        }
        return min($limit, count($claimed));
    }

    /**
     * Goals claimed and not ticked yet, in the order they will be.
     *
     * @param \stdClass[] $rows
     * @return \stdClass[]
     */
    public static function kept(array $rows): array {
        $claimed = array_values(array_filter($rows, fn($row) => $row->timeclaimed !== null && $row->timemet === null));
        usort($claimed, fn($a, $b) => [(int)$a->optional, (int)$a->timeclaimed] <=> [(int)$b->optional, (int)$b->timeclaimed]);
        return $claimed;
    }

    /**
     * Goals the student has still to meet: not claimed, the required ones first.
     *
     * @param \stdClass[] $rows
     * @param bool $required Only those
     * @return \stdClass[]
     */
    public static function open(array $rows, bool $required = false): array {
        $open = array_values(array_filter($rows, fn($row) => $row->timeclaimed === null && !($required && $row->optional)));
        usort($open, fn($a, $b) => (int)$a->optional <=> (int)$b->optional);
        return $open;
    }

    /**
     * Whether every required goal is ticked.
     *
     * @param \stdClass[] $rows
     * @return bool
     */
    public static function complete(array $rows): bool {
        return $rows && !array_filter($rows, fn($row) => !$row->optional && $row->timemet === null);
    }

    /**
     * Ticked goals and all goals, the optional ones too.
     *
     * @param \stdClass[] $rows
     * @return array{met: int, total: int}
     */
    public static function count(array $rows): array {
        return ['met' => count(array_filter($rows, fn($row) => $row->timemet !== null)), 'total' => count($rows)];
    }

    /**
     * A site setting, within its limits.
     *
     * @param string $name ticksperturn, goalturns or hintafter
     * @return int
     */
    public static function setting(string $name): int {
        [$default, $max] = ['ticksperturn' => [self::TICKS, self::MAX_TICKS], 'goalturns' => [self::TURNS, 200],
            'hintafter' => [self::HINT_AFTER, 50]][$name];
        $value = (int)get_config('vrroomcharacter_ai', $name);
        return $value < 1 ? $default : min($max, $value);
    }

    /**
     * Where words stand in a message as one run of whole words, clear of places already used.
     *
     * "tea" is not in "teacher": where words are written with spaces, a run begins and ends with a word. Japanese and other
     * writing without spaces has no such edges, so there the letters alone count, whatever spaces were typed.
     *
     * @param string $quote
     * @param string $message
     * @param array[] $used Places [from, to) not to touch
     * @return int[]|null [from, to), counted in letters and digits; null when they are not there
     */
    public static function find(string $quote, string $message, array $used = []): ?array {
        $quote = self::normalise($quote);
        $message = self::normalise($message);
        if ($quote === '') {
            return null;
        }
        $spaceless = (bool)preg_match('/[' . self::SPACELESS . ']/u', $quote);
        if ($spaceless) {
            $quote = str_replace(' ', '', $quote);
            $message = str_replace(' ', '', $message);
        }
        $length = mb_strlen($quote, 'UTF-8');
        for ($at = 0; ($at = mb_strpos($message, $quote, $at, 'UTF-8')) !== false; $at++) {
            $before = $at > 0 ? mb_substr($message, $at - 1, 1, 'UTF-8') : ' ';
            $after = mb_substr($message, $at + $length, 1, 'UTF-8');
            if (
                !self::edge($before, mb_substr($quote, 0, 1, 'UTF-8'))
                    || !self::edge($after === '' ? ' ' : $after, mb_substr($quote, -1, 1, 'UTF-8'))
            ) {
                continue;
            }
            $letters = fn(string $text): int => mb_strlen(str_replace(' ', '', $text), 'UTF-8');
            $from = $letters(mb_substr($message, 0, $at, 'UTF-8'));
            $to = $from + $letters($quote);
            if (!array_filter($used, fn($place) => $from < $place[1] && $place[0] < $to)) {
                return [$from, $to];
            }
        }
        return null;
    }

    /**
     * Whether a word can end between two characters that stand side by side.
     *
     * @param string $outside
     * @param string $inside
     * @return bool
     */
    private static function edge(string $outside, string $inside): bool {
        return $outside === ' ' || (bool)preg_match('/[' . self::SPACELESS . ']/u', $outside . $inside);
    }

    /**
     * A text for comparing: small letters and digits with single spaces, no apostrophes, full-width letters as plain ones.
     *
     * @param string $text
     * @return string
     */
    public static function normalise(string $text): string {
        if (class_exists('\Normalizer')) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace("/['’‘]/u", '', $text) ?? '';
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text) ?? '');
    }

    /**
     * Whether a reply already says a line: four words in five of it, in any order.
     *
     * @param string $reply
     * @param string $line
     * @return bool
     */
    public static function says(string $reply, string $line): bool {
        $line = self::normalise($line);
        $reply = self::normalise($reply);
        if ($line === '' || str_contains(str_replace(' ', '', $reply), str_replace(' ', '', $line))) {
            return true;
        }
        $words = explode(' ', $line);
        $said = array_flip(explode(' ', $reply));
        return count($words) > 2 && count(array_filter($words, fn($word) => isset($said[$word]))) >= 0.8 * count($words);
    }

    /**
     * A reply with the person's last line.
     *
     * @param string $reply The AI's reply
     * @param string $closing The last line, '' for none
     * @param string $before The person's line before this one; '' when the student asked to hear it again
     * @return string
     */
    public static function with_closing(string $reply, string $closing, string $before): string {
        $sentences = fn(string $text): array => preg_split('/(?<=[.!?。！？…])\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $anew = fn(string $text, string $said): array => array_filter(
            $sentences($text),
            fn($sentence) => !array_filter($sentences($said), fn($other) => self::alike($sentence, $other))
        );
        $own = $anew($reply, $before);
        $rest = $anew(implode(' ', $own), $closing);
        if (self::says(implode(' ', $own), $closing) && count($rest) === count($own)) {
            // No last line, or the AI has it in words of its own.
            return implode(' ', $own) ?: $reply;
        }
        // The teacher's last line is whole or not there at all; the talk never ends on nothing.
        return implode(' ', $rest && self::says($before, $closing) ? $rest : [...$rest, $closing]);
    }

    /**
     * Whether two sentences say nearly the same: three words in four of the shorter one, and more than a "Thank you."
     *
     * @param string $one
     * @param string $other
     * @return bool
     */
    private static function alike(string $one, string $other): bool {
        [$one, $other] = array_map(fn($text) => array_unique(explode(' ', self::normalise($text))), [$one, $other]);
        $shorter = min(count($one), count($other));
        return $shorter > 2 && 4 * count(array_intersect($one, $other)) >= 3 * $shorter;
    }
}
