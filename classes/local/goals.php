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
 * claim, keeps the record and says when the list is done; the AI never decides that. The check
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
    const HINT_AFTER = 2;
    /** Most lead lines of a goal: what the person says to bring the student to it, from gentle to plain. */
    const MOST_LEADS = 3;
    /** Longest lead line, in characters. */
    const MAX_LEAD = 200;
    /** Longest `right` of a goal, in characters: a key of later versions, which this one accepts and does not use. */
    const MAX_RIGHT = 100;
    /** Lines a student may say with a goal in hand and not meet it; after them, and the last lead line, the person helps. */
    const TRIES = 2;
    /** The same for a goal without lead lines, where the AI leads alone. */
    const TRIES_ALONE = 5;
    /** Words up to which the student's words need the line they answer to prove anything ("Yes, of course"). */
    const BARE = 3;
    /** Longest text of what a person wants from a talk, in characters. */
    const MAX_WANTS = 300;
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
                !is_array($goal) || array_diff(array_keys($goal), ['id', 'text', 'optional', 'opening', 'leads', 'right'])
                    || !$lineid($goal)
                    || !is_string($goal['id'] ?? null) || !preg_match(self::ID_PATTERN, $goal['id'])
                    || !is_string($goal['text'] ?? null) || trim($goal['text']) === ''
                    || \core_text::strlen($goal['text']) > self::MAX_TEXT || !is_bool($goal['optional'] ?? false)
                    || !self::good_leads($goal) || !is_string($goal['right'] ?? '')
                    || \core_text::strlen($goal['right'] ?? '') > self::MAX_RIGHT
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
     * Whether a goal's lead lines are right: none, or a few with words in them.
     *
     * @param array $goal
     * @return bool
     */
    private static function good_leads(array $goal): bool {
        $leads = $goal['leads'] ?? null;
        return !array_key_exists('leads', $goal) || (is_array($leads) && array_is_list($leads) && $leads
            && count($leads) <= self::MOST_LEADS && !array_filter($leads, fn($line) => !is_string($line) || trim($line) === ''
                || \core_text::strlen($line) > self::MAX_LEAD));
    }

    /**
     * What is wrong with what a person wants from the talks.
     *
     * @param mixed $wants [{text, opening?}]
     * @return bool Whether it is right
     */
    public static function good_wants($wants): bool {
        return is_array($wants) && array_is_list($wants) && !array_filter($wants, fn($one) => !is_array($one)
            || array_diff(array_keys($one), ['text', 'opening']) || !is_string($one['text'] ?? null)
            || trim($one['text']) === '' || \core_text::strlen($one['text']) > self::MAX_WANTS
            || (array_key_exists('opening', $one)
                && !(is_string($one['opening']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $one['opening']))));
    }

    /**
     * What the person wants from the talk with this opening.
     *
     * @param array $card
     * @param string|null $opening As for_talk()
     * @return string '' when the card says nothing
     */
    public static function wants(array $card, ?string $opening): string {
        $texts = [];
        foreach ($card['wants'] ?? [] as $one) {
            $texts[$one['opening'] ?? self::EVERY] = $one['text'];
        }
        return trim($texts[$opening ?? $card['usualline'] ?? ''] ?? $texts[self::EVERY] ?? '');
    }

    /**
     * The list of one talk: the one for the line it opens with, else the one for every other opening.
     *
     * @param array $card The character's card (character_settings::of())
     * @param string|null $opening The line it opened with, when by condition
     * @return array|null {talk, goals: [{id, text, optional, leads}], closing}; null for a card without a list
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
                        'optional' => !empty($goal['optional']),
                        'leads' => array_map('trim', $goal['leads'] ?? [])], $goals),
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
                    'tries' => 0, 'leads' => 0, 'asked' => 0, 'timepassed' => null,
                    'timecreated' => time()]);
                $row->id = $preview ? 0 : $DB->insert_record(self::TABLE, $row);
            }
            // The teacher's list as it is now decides what is required and how it reads.
            $row->goaltext = $goal['text'];
            $row->optional = (int)$goal['optional'];
            $row->lines = $goal['leads'] ?? [];
            $row->repeats = false;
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
     * The claims, without those whose words only say that the student does not know: those meet no goal but one about
     * understanding. An answer beside them that the goal names itself counts all the same: "Water? I don't know."
     *
     * @param array $claims {goal, quote}
     * @param string $message The student's latest turn
     * @param string $lost Its words that say they do not know, by the AI
     * @return array
     */
    public static function without_lost(array $claims, string $message, string $lost): array {
        if (self::normalise($lost) === '') {
            return $claims;
        }
        $rest = trim(str_replace(self::normalise($lost), ' ', self::normalise($message)));
        $kept = [];
        foreach ($claims as $claim) {
            $goal = (string)($claim['goal'] ?? '');
            if (self::find((string)($claim['quote'] ?? ''), $lost) && !understanding::is_goal($goal)) {
                $named = array_filter(explode(' ', $rest), fn($word) => \core_text::strlen($word) > 3 && self::find($word, $goal));
                if (!$named) {
                    continue;
                }
                $claim['quote'] = $rest;
            }
            $kept[] = $claim;
        }
        return $kept;
    }

    /**
     * Whether a goal is met by asking something.
     *
     * @param string $goal
     * @return bool
     */
    public static function is_question(string $goal): bool {
        return (bool)preg_match('/\\b(?:ask|asks|asking)\\b|尋ね|聞[いくけこ]|訊/iu', $goal);
    }

    /**
     * The claims, with the student's question where the AI copied the goal's words in place of theirs. It does so for about one
     * right claim in three where the goal and the question are nearly the same words ("How can I get to Park Road?", gemma3:12b,
     * 2026-12-24), and copies the question itself beside it. Only a goal that asks for a question, and only when the AI claims
     * no other: with two such claims it was wrong most times.
     *
     * @param array $claims {goal, quote}
     * @param string $question The student's own question in the latest turn, '' for none
     * @return array
     */
    public static function with_question(array $claims, string $question): array {
        $claim = reset($claims);
        if (
            count($claims) === 1 && $question !== '' && self::is_question((string)$claim['goal'])
                && self::normalise((string)$claim['quote']) === self::normalise((string)$claim['goal'])
        ) {
            return [['quote' => $question] + $claim];
        }
        return $claims;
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
        $taught = [];
        foreach ($met as $claim) {
            // Words that do a goal of before once more prove no other one now: the AI is asked about that one again.
            $row = self::named($rows, (string)($claim['goal'] ?? ''));
            $place = $row && $row->timeclaimed !== null
                ? self::find((string)($claim['quote'] ?? ''), $messages[0] ?? '', $used[0] ?? []) : null;
            if ($place) {
                $used[0][] = $taught[] = $place;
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
                if ($place && $id !== 0 && !in_array($row, $asked, true) && !self::stands_alone($quote, $message)) {
                    // An old "Yes" answered an old line.
                    continue;
                }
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
                $row->again = (int)(!array_filter($messages, fn($message) => self::find($quote, $message))
                    || ($taught && self::find($quote, $messages[0]) && !self::find($quote, $messages[0], $taught)));
            }
        }
        return $taken;
    }

    /**
     * Whether words of an earlier line prove something without the line they answered: more than a few, or a question.
     *
     * @param string $quote
     * @param string $message
     * @return bool
     */
    private static function stands_alone(string $quote, string $message): bool {
        $plain = self::normalise($quote);
        $few = preg_match('/[' . self::SPACELESS . ']/u', $plain) ? mb_strlen($plain, 'UTF-8') <= 2 * self::BARE
            : count(explode(' ', $plain)) <= self::BARE;
        return !$few || (bool)array_filter(
            spoken::sentences($message),
            fn($sentence) => spoken::asks($sentence) && self::find($quote, $sentence)
        );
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
     * Ticks claimed goals, up to the limit: the required ones first, of these what the student's latest words prove, then the
     * oldest claims. So a goal that waits was proved before, and what the person says to it does not ask for what was just said.
     *
     * @param \stdClass[] $rows Changed in place
     * @param int $limit
     * @param int $lines How many lines the student has said in this talk so far, this one included
     * @return int How many were ticked
     */
    public static function tick(array $rows, int $limit, int $lines): int {
        $claimed = self::kept($rows);
        $now = fn($row) => (int)$row->optional * 2 + (int)($row->turnid !== 0);
        // A stable sort: the order of kept() stays among equals.
        usort($claimed, fn($a, $b) => $now($a) <=> $now($b));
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
     * Goals the student has still to meet: not claimed nor passed over, the required ones first.
     *
     * @param \stdClass[] $rows
     * @param bool $required Only those
     * @return \stdClass[]
     */
    public static function open(array $rows, bool $required = false): array {
        $open = array_values(array_filter($rows, fn($row) => $row->timeclaimed === null
            && $row->timepassed === null && !($required && $row->optional)));
        usort($open, fn($a, $b) => (int)$a->optional <=> (int)$b->optional);
        return $open;
    }

    /**
     * The goal in hand: the first required one that is still open, in the order of the list. What the person says leads to it.
     *
     * @param \stdClass[] $rows
     * @return \stdClass|null
     */
    public static function in_hand(array $rows): ?\stdClass {
        return self::open($rows, true)[0] ?? null;
    }

    /**
     * The goal whose line the person says next: the one in hand; when the student's words have proved them all and one still waits
     * for its tick, that one, for the talk goes on until then. Not one proved by the latest words: they have just said it.
     *
     * @param \stdClass[] $rows
     * @return \stdClass|null
     */
    public static function to_say(array $rows): ?\stdClass {
        return self::in_hand($rows) ?? array_values(array_filter(self::kept($rows), fn($row) => !$row->optional
            && $row->turnid !== 0))[0] ?? null;
    }

    /**
     * The next lead line of a goal, not said yet; of one that was cut off and comes again, only its last sentence.
     *
     * @param \stdClass|null $row
     * @return string '' when it has none left
     */
    public static function lead(?\stdClass $row): string {
        $line = $row ? (string)($row->lines[(int)$row->leads] ?? '') : '';
        return empty($row->repeats) ? $line : self::short($line);
    }

    /**
     * Whether the person helps when the student's next line does not meet the goal either: its lead lines are all said, and the
     * student had enough tries; more of them where the author wrote no such lines.
     *
     * @param \stdClass|null $row
     * @return bool
     */
    public static function helps(?\stdClass $row): bool {
        if (!$row || empty($row->lines)) {
            return $row && (int)$row->tries + 1 >= self::TRIES_ALONE;
        }
        return self::lead($row) === '' && max((int)$row->tries + 1, (int)$row->leads) >= self::TRIES;
    }

    /**
     * Counts a line of the student's that did not meet the goal in hand. With enough of them the goal is passed over: nobody stays
     * stuck. It is never ticked for that.
     *
     * @param \stdClass $row
     * @return bool Whether it is passed over now
     */
    public static function tried(\stdClass $row): bool {
        $helps = self::helps($row);
        $row->tries++;
        $row->timepassed = $helps ? time() : null;
        return $helps;
    }

    /**
     * The student cut in before they had heard the lead line at the end of what was said: unless their words meet a goal
     * (answered()), it comes again, in short and only once.
     *
     * @param \stdClass[] $rows Its count goes back
     * @param string $text What the person said last
     * @param int $heard How many characters of it the student heard
     * @param string[] $before What the person said before that
     * @return void
     */
    public static function unsaid(array $rows, string $text, int $heard, array $before = []): void {
        $last = fn(\stdClass $row): string => (string)($row->lines[(int)$row->leads - 1] ?? '');
        $whole = array_filter($rows, fn($row) => $last($row) !== '' && str_ends_with($text, $last($row)));
        // Two goals may ask alike in the end: the one whose whole line was said comes first.
        foreach ($whole + $rows as $row) {
            $line = $last($row);
            $short = self::short($line);
            if ($line !== '' && str_ends_with($text, $short)) {
                $length = \core_text::strlen($whole ? $line : $short);
                $cut = $heard < \core_text::strlen($text) - intdiv($length, 2);
                $row->repeats = $cut && !array_filter($before, fn($said) => str_ends_with($said, $short));
                $row->leads -= (int)$row->repeats;
                return;
            }
        }
    }

    /**
     * The student's words have met a goal: who answers to the point has understood, and a line cut off does not come again. The
     * last line of a goal still open does, for nothing else would lead there.
     *
     * @param \stdClass[] $rows Changed in place
     * @return void
     */
    public static function answered(array $rows): void {
        foreach ($rows as $row) {
            if (!empty($row->repeats) && ($row->timeclaimed !== null || isset($row->lines[(int)$row->leads + 1]))) {
                $row->repeats = false;
                $row->leads++;
            }
        }
    }

    /**
     * A line in short: its last sentence, the one that asks.
     *
     * @param string $line
     * @return string
     */
    private static function short(string $line): string {
        $sentences = spoken::sentences($line);
        return (string)end($sentences);
    }

    /**
     * Whether nothing required is left: every such goal is ticked, or the person has helped with it.
     *
     * @param \stdClass[] $rows
     * @return bool
     */
    public static function complete(array $rows): bool {
        return $rows && !array_filter($rows, fn($row) => !$row->optional && $row->timemet === null
            && $row->timepassed === null);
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
}
