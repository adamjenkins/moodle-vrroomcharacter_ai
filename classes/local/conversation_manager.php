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

use mod_vrroom\local\attempt\attempt_manager;
use vrroomcharacter_ai\local\ai\ai_client;
use vrroomcharacter_ai\local\ai\goal_prompt;
use vrroomcharacter_ai\local\ai\prompt_builder;
use vrroomcharacter_ai\local\ai\response_parser;
use vrroomcharacter_ai\local\ai\waiting_room;

/**
 * Conversations with AI characters: who may hold one, starting one, one student turn, and the ending.
 *
 * The server keeps the count (adapted from mod_talkwithai's attempt_manager and send_message): the AI only judges
 * each turn −1/0/+1 and whether it was a real attempt; the server clamps that, adds it up and decides the ending
 * itself, then records it in the student's VR room attempt through mod_vrroom's host::record_ending(), so objectives,
 * grades and completion work as they do for a scripted ending.
 *
 * A teacher's preview (no attempt, attempt id 0) holds a conversation too, but records nothing: it lives in the
 * teacher's session only, under a negative id, and its ending is never recorded.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class conversation_manager {
    /** A conversation still going. */
    const OPEN = 'open';
    /** Ended at the goal. */
    const GOAL = 'goal';
    /** Ended kindly after enough real attempts with some progress. */
    const EFFORT = 'effort';
    /** Ended without an ending: replaced by a new conversation, or at the turn limit. */
    const CLOSED = 'closed';

    /** Stored as the mood of the line with which a character goes on with a closed talk. */
    const BACK = 'back';

    /** Longest student turn, in characters. */
    const MAX_TEXT = 1000;

    /** Seconds after its last line for which a closed talk may be gone on with. */
    const RESUME_WITHIN = 12 * HOURSECS;

    /** Most communication strategies counted with one character in an attempt. */
    const MAX_STRATEGIES = 5;

    /** Sign on a character's line: the student had pressed Hint. */
    const PRESSED = 'hint';
    /** Sign on a character's line: the student had been silent for a while. */
    const SILENCE = 'silence';
    /** A line the author's next one was said to without the AI, which did not answer in time; and that one. */
    const ALONE = 'alone';
    /** Seconds the AI has for an answer while the person has a line of the author's to go on with. */
    const GOES_ON = 25;
    /** Times in a row the person goes on without the AI, before the script takes over. */
    const MOST_ALONE = 2;
    /** What the AI is told the student said when they pressed Hint. */
    const SAYS_NOTHING = '(says nothing, looks at you and waits for you to go on)';
    /** Most sentences of the character's own that the AI is told not to say again. */
    const MOST_SAID = 12;

    /** Turn table. */
    const TURNS = 'vrroomcharacter_ai_turn';
    /** Conversation table. */
    const CONVS = 'vrroomcharacter_ai_conv';
    /** Most preview conversations kept in a session. */
    const MAX_PREVIEWS = 10;
    /** The longest whole number a browser keeps exactly. */
    const MAX_BROWSER_INT = 2 ** 53 - 1;
    /** @var int Seconds past the AI call's time limit after which a pending turn's lock lapses by itself. */
    const PENDING_GRACE = 20;

    /**
     * Whether AI characters are switched on for the site (the plugin not disabled on the VR room's sub-plugin page).
     *
     * @return bool
     */
    public static function site_enabled(): bool {
        if (!empty(get_config('vrroomcharacter_ai', 'disabled'))) {
            return false;
        }
        if (class_exists(\mod_vrroom\local\character\host::class)) {
            return array_key_exists('ai', \mod_vrroom\local\character\host::enabled());
        }
        return true;
    }

    /**
     * A character of an activity as stored in its scenes (persona and goal included), or null.
     *
     * @param int $vrroomid
     * @param string $characterid
     * @return array|null
     */
    public static function find_character(int $vrroomid, string $characterid): ?array {
        foreach ($characterid === '' ? [] : self::characters($vrroomid) as $character) {
            if ((string)($character['id'] ?? '') === $characterid) {
                return $character;
            }
        }
        return null;
    }

    /**
     * Every character of an activity as stored in its scenes.
     *
     * @param int $vrroomid
     * @return array[]
     */
    public static function characters(int $vrroomid): array {
        $all = array_map(
            fn($scene) => \mod_vrroom\local\scene\room_characters::of(is_array($scene) ? $scene : []),
            array_values(\mod_vrroom\local\instance_manager::get_scenes($vrroomid))
        );
        return array_values(array_filter(array_merge(...$all), 'is_array'));
    }

    /**
     * Checks that the current user may start a conversation with a character, every id bound to the activity whose
     * context the caller validated: the attempt is the user's own, in progress and in this activity (attempt id 0: a
     * preview, for a user who may manage the activity); the character is in this activity's scenes and is an AI
     * character; the site, course and AI policy allow it.
     *
     * @param \cm_info $cm The VR room activity (its context already validated)
     * @param int $attemptid 0 for a teacher's preview
     * @param string $characterid
     * @return array{0: ?\stdClass, 1: array, 2: array} [attempt (null in a preview), character, card]
     * @throws \moodle_exception
     */
    public static function require_can_start(\cm_info $cm, int $attemptid, string $characterid): array {
        global $USER;
        $context = \context_module::instance($cm->id);
        require_capability('mod/vrroom:view', $context);
        if (!self::site_enabled()) {
            throw new \moodle_exception('error:disabled', 'vrroomcharacter_ai');
        }
        $attempt = null;
        if ($attemptid === 0) {
            require_capability('mod/vrroom:manage', $context);
        } else {
            [$attempt, , $attemptcm] = attempt_manager::require_own_open_attempt($attemptid, (int)$USER->id);
            if ((int)$attemptcm->id !== (int)$cm->id) {
                throw new \moodle_exception('errornotyourattempt', 'mod_vrroom');
            }
        }
        [$character, $card] = self::require_ai_character((int)$cm->instance, $characterid, $attempt);
        self::require_ai($context);
        return [$attempt, $character, $card];
    }

    /**
     * The current user's conversation and its activity, for a web service to validate the context of. Only the
     * user's own conversations are found (a preview's in their session).
     *
     * @param int $convid
     * @return array{0: \stdClass, 1: \cm_info, 2: \context_module} [conversation, cm, context]
     * @throws \moodle_exception error:noconversation
     */
    public static function own_conversation(int $convid): array {
        global $DB, $USER;
        $conv = $convid < 0 ? self::preview_conv($convid) : $DB->get_record(self::CONVS, ['id' => $convid, 'userid' => $USER->id]);
        if (!$conv) {
            throw new \moodle_exception('error:noconversation', 'vrroomcharacter_ai');
        }
        $vrroom = $DB->get_record('vrroom', ['id' => $conv->vrroomid], 'id, course', MUST_EXIST);
        [, $cm] = get_course_and_cm_from_instance($vrroom->id, 'vrroom', $vrroom->course);
        return [$conv, $cm, \context_module::instance($cm->id)];
    }

    /**
     * Checks that the current user may go on with their conversation (after own_conversation() and the context
     * check): the attempt is still theirs, in progress and in this activity, and the character is still an AI
     * character there.
     *
     * @param \stdClass $conv
     * @param \cm_info $cm
     * @return array{0: ?\stdClass, 1: array, 2: array} [attempt (null in a preview), character, card]
     * @throws \moodle_exception
     */
    public static function require_can_continue(\stdClass $conv, \cm_info $cm): array {
        global $USER;
        $context = \context_module::instance($cm->id);
        require_capability('mod/vrroom:view', $context);
        if (!self::site_enabled()) {
            throw new \moodle_exception('error:disabled', 'vrroomcharacter_ai');
        }
        $attempt = null;
        if (self::is_preview($conv)) {
            require_capability('mod/vrroom:manage', $context);
        } else {
            [$attempt, , $attemptcm] = attempt_manager::require_own_open_attempt((int)$conv->attemptid, (int)$USER->id);
            if ((int)$attemptcm->id !== (int)$cm->id || (int)$attempt->vrroomid !== (int)$conv->vrroomid) {
                throw new \moodle_exception('error:noconversation', 'vrroomcharacter_ai');
            }
        }
        [$character, $card] = self::require_ai_character((int)$cm->instance, (string)$conv->characterid, $attempt);
        return [$attempt, $character, $card];
    }

    /**
     * Goes on with the student's open conversation with the character, when they closed it a while ago at the same point of
     * the story (resume()); else starts a fresh one (an earlier open one in the attempt is closed) and gives its opening
     * line: the script's opening for the story as it stands when that is one by condition, else the card's
     * opening, else the scripted dialogue's first line, else a greeting by the AI.
     *
     * @param \cm_info $cm
     * @param \stdClass|null $attempt The attempt; null in a teacher's preview
     * @param array $character
     * @param array $card
     * @param string $line The line the script opens with now, from the browser ('' when it does not say). Only a preview, which has
     *     no record of the story, goes by it (openings)
     * @param bool $asksagain Whether the page asks again when the server's record is not where the page is
     * @return array{0: \stdClass, 1: array} [conversation, turn]
     * @throws \moodle_exception error:storybehind when it is not, and the page asks again
     */
    public static function start(
        \cm_info $cm,
        ?\stdClass $attempt,
        array $character,
        array $card,
        string $line = '',
        bool $asksagain = false
    ): array {
        global $DB, $USER;
        $context = \context_module::instance($cm->id);
        $now = time();
        if ($attempt) {
            $opens = openings::now($attempt, $character);
            if ($asksagain && !openings::is_now($character, $line, $opens)) {
                throw new \moodle_exception('error:storybehind', 'vrroomcharacter_ai');
            }
            $line = $opens;
        }
        $conditional = character_settings::opening_by_condition($character, $line);
        $opening = $conditional
            ?: ($card['opening'] !== '' ? $card['opening'] : character_settings::scripted_opening($character));
        $opening = $opening === '' ? '' : self::plain($opening, $context);
        $mood = 'neutral';
        $gesture = 'wave';
        $list = goals::for_talk($card, $conditional === '' ? null : $line);
        $conv = (object)[
            'id' => 0,
            'vrroomid' => (int)$cm->instance,
            'attemptid' => $attempt ? (int)$attempt->id : 0,
            'userid' => (int)$USER->id,
            'characterid' => (string)$card['id'],
            'status' => self::OPEN,
            'opening' => $conditional === '' ? null : $line,
            'progress' => 0,
            'steps' => (int)$card['steps'],
            'turns' => 0,
            'attempts' => 0,
            'idle' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        if (rate_limiter::used_up('talk', (int)$USER->id)) {
            self::fails_to_start($conv, 'ratelimit');
            throw new \moodle_exception('error:ratelimit', 'vrroomcharacter_ai');
        }
        $earlier = $attempt ? self::resume($attempt, $card, $conv->opening) : null;
        if ($earlier) {
            return $earlier;
        }
        $rows = $list ? goals::rows($conv, $list) : [];
        self::count_goals($conv, $rows);
        $place = null;
        if ($opening === '' && rate_limiter::allows('talk', (int)$USER->id)) {
            $place = waiting_room::now_or_not();
            if (!$place) {
                rate_limiter::give_back('talk', (int)$USER->id);
            }
        }
        if ($opening === '' && !$place) {
            $opening = self::own_words('onemomentopening', $card);
        } else if ($opening === '') {
            $result = null;
            try {
                if ($attempt) {
                    // The AI may take its time: nothing else this student's page asks waits for it.
                    \core\session\manager::write_close();
                }
                $story = self::story($cm, $attempt, $conv, lostwords::of_attempt($card, $attempt));
                $plan = $list ? self::plan($list, $rows, !empty($story['waits']), false) : null;
                $result = self::ask($card, [], $conv, $context, (int)$USER->id, [], [], '', $story, $plan);
            } catch (\moodle_exception $e) {
                self::fails_to_start($conv, 'aifailed');
                throw $e;
            } finally {
                waiting_room::leave($place, $result !== null);
            }
            $opening = $result['reply'];
            $mood = $result['mood'];
            $gesture = $result['gesture'] ?: 'wave';
        }

        if (!$attempt) {
            goals::save($conv, $rows);
            $conv->id = self::preview_store($conv, [self::line('character', $opening, null, null, $mood)]);
            return [$conv, self::turn($conv, $opening, $mood, $gesture) + self::goal_count($rows)];
        }
        $unused = self::unused($conv, $opening);
        if ($unused) {
            return [$unused, self::turn($unused, $opening, $mood, $gesture) + self::goal_count($rows)];
        }
        $transaction = $DB->start_delegated_transaction();
        $DB->set_field_select(
            self::CONVS,
            'status',
            self::CLOSED,
            'attemptid = ? AND characterid = ? AND status = ?',
            [$conv->attemptid, $conv->characterid, self::OPEN]
        );
        $conv->id = $DB->insert_record(self::CONVS, $conv);
        $DB->insert_record(self::TURNS, self::line('character', $opening, null, null, $mood) + ['convid' => $conv->id]);
        $transaction->allow_commit();

        return [$conv, self::turn($conv, $opening, $mood, $gesture) + self::goal_count($rows)];
    }

    /**
     * The open conversation in which the character has said this very opening and nothing has happened since. Opening a talk again
     * and again makes no new one each time.
     *
     * @param \stdClass $conv The new conversation, not stored yet
     * @param string $opening What the character says
     * @return \stdClass|null
     */
    private static function unused(\stdClass $conv, string $opening): ?\stdClass {
        global $DB;
        $where = ['attemptid' => $conv->attemptid, 'characterid' => $conv->characterid, 'status' => self::OPEN];
        $open = $DB->get_records(self::CONVS, $where, 'id DESC', '*', 0, 1);
        $last = reset($open);
        if (
            !$last || $last->opening !== $conv->opening || $last->fallback !== null || $last->waitsince !== null
                || (int)$last->steps !== $conv->steps
        ) {
            return null;
        }
        $lines = array_values(self::turns($last));
        return count($lines) === 1 && $lines[0]->text === $opening && (string)$lines[0]->strategy === '' ? $last : null;
    }

    /**
     * Records that a talk could not begin, so that the script stands in and its goal counts. Once is enough: until the AI has
     * answered the student again, the record of before holds.
     *
     * @param \stdClass $conv The new conversation, not stored yet
     * @param string $why
     * @return void
     */
    private static function fails_to_start(\stdClass $conv, string $why): void {
        global $DB;
        if ($conv->attemptid && !self::fell_back($conv->attemptid, $conv->characterid)) {
            $DB->insert_record(self::CONVS, (object)(['status' => self::CLOSED, 'fallback' => $why] + (array)$conv));
        }
    }

    /**
     * Before a line is stored: the conversation is still there. The AI takes its time, and the attempt may have been deleted
     * meanwhile; a line without its conversation would never be deleted.
     *
     * @param \stdClass $conv
     * @return void
     * @throws \moodle_exception error:noconversation
     */
    private static function require_stored(\stdClass $conv): void {
        global $DB;
        if (!$DB->record_exists(self::CONVS, ['id' => $conv->id])) {
            throw new \moodle_exception('error:noconversation', 'vrroomcharacter_ai');
        }
    }

    /**
     * Records that the script takes over from the AI in this conversation.
     *
     * @param \stdClass $conv
     * @param string $why
     * @return void
     */
    private static function falls_back(\stdClass $conv, string $why): void {
        global $DB;
        if (!self::is_preview($conv)) {
            $DB->update_record(
                self::CONVS,
                (object)['id' => $conv->id, 'fallback' => $why, 'waitsince' => null, 'waitasked' => null]
            );
        }
    }

    /**
     * Whether the student may ask the AI for a line now.
     *
     * @param \stdClass $conv
     * @return bool False when they have to wait a moment: the limit of the minute
     * @throws \moodle_exception error:ratelimit at the limit of the hour or the day: the script takes over
     */
    private static function may_ask(\stdClass $conv): bool {
        if (rate_limiter::used_up('talk', (int)$conv->userid)) {
            self::falls_back($conv, 'ratelimit');
            throw new \moodle_exception('error:ratelimit', 'vrroomcharacter_ai');
        }
        return rate_limiter::allows('talk', (int)$conv->userid);
    }

    /**
     * Goes on with a conversation the student closed before its end: walked away, or was called away. The character says in
     * a line of the server's own where they were, and progress stands. Not after RESUME_WITHIN, nor once the script opens
     * with another line (the story has moved on), nor with one the AI failed in, that reached the turn limit, or in which
     * the student had said nothing yet.
     *
     * @param \stdClass $attempt
     * @param array $card
     * @param string|null $opening The line the script opens with now, when by condition
     * @return array|null [conversation, turn], or null to start afresh
     */
    private static function resume(\stdClass $attempt, array $card, ?string $opening): ?array {
        global $DB;
        $convs = $DB->get_records(
            self::CONVS,
            ['attemptid' => $attempt->id, 'characterid' => $card['id'], 'status' => self::OPEN],
            'id DESC',
            '*',
            0,
            1
        );
        $conv = reset($convs);
        if (
            !$conv || $conv->opening !== $opening || $conv->fallback !== null
                || (int)$conv->timemodified < time() - self::RESUME_WITHIN
        ) {
            return null;
        }
        return self::held(
            $conv,
            fn() => self::resume_held($conv, $card, $opening),
            function () use ($conv, $card) {
                // Closed and opened again while the AI answers their last line: the same talk, and that answer is stored in it.
                $line = self::latest_line($conv);
                $list = goals::for_talk($card, $conv->opening);
                return $line ? [$conv, self::turn($conv, (string)$line->text, 'neutral', 'wave')
                    + self::goal_count($list ? goals::rows($conv, $list) : [])] : null;
            }
        );
    }

    /**
     * resume(), with the conversation held.
     *
     * @param \stdClass $conv
     * @param array $card
     * @param string|null $opening
     * @return array|null [conversation, turn], or null to start afresh
     */
    private static function resume_held(\stdClass $conv, array $card, ?string $opening): ?array {
        global $DB;
        if ($conv->status !== self::OPEN || $conv->fallback !== null) {
            return null;
        }
        $lines = self::turns($conv);
        $said = count(array_filter($lines, fn($line) => $line->speaker === 'student'));
        $last = end($lines) ?: null;
        $waits = !empty($conv->waitsince) && $conv->waitasked >= time() - waiting_room::LEFT;
        if (!empty($conv->waitsince)) {
            // Asked in vain until the viewer gave up: as after any other failure of the AI, which must not be forgotten.
            $vain = $conv->waitasked >= $conv->waitsince + waiting_room::LONG;
            $conv->waitsince = null;
            $conv->waitasked = null;
            $DB->update_record(self::CONVS, (object)(['id' => $conv->id, 'waitsince' => null, 'waitasked' => null]
                + ($vain ? ['fallback' => 'aifailed'] : [])));
            if ($vain) {
                return null;
            }
        }
        if (!$said && $waits && $last) {
            // Opened again while their first line waits for the AI: the same talk; the next line is a new one.
            $list = goals::for_talk($card, $conv->opening);
            return [$conv, self::turn($conv, $last->text, 'neutral', 'wave')
                + self::goal_count($list ? goals::rows($conv, $list) : [])];
        }
        if (!$said || !$last || $said >= (int)(get_config('vrroomcharacter_ai', 'maxturns') ?: 40)) {
            return null;
        }
        // Closed again before saying anything: the same line, not one on top of it.
        $list = goals::for_talk($card, $conv->opening);
        $rows = $list ? goals::rows($conv, $list) : [];
        $text = (string)$last->text;
        if ($last->mood !== self::BACK) {
            // A short way in, not the whole old line: the next lead line, else what was said last of all.
            $inhand = goals::in_hand($rows);
            $line = goals::lead($inhand);
            if ($line !== '') {
                $inhand->leads++;
                goals::save($conv, $rows);
            }
            $sentences = spoken::sentences($text);
            $text = self::own_words('welcomeback', $card, $line !== '' ? $line : (string)end($sentences));
            $DB->insert_record(self::TURNS, self::line('character', $text, null, null, self::BACK) + ['convid' => $conv->id]);
        }
        return [$conv, self::turn($conv, $text, 'neutral', 'wave') + self::goal_count($rows)];
    }

    /**
     * One student turn: the AI's answer in role and its judgement; the server's count and ending.
     *
     * When the AI call fails, no line is stored, only that the character's script takes over (fell_back()). A student
     * over the limit of the minute is asked for a moment's patience and stays with the AI: the script must not be a prize for
     * sending lines too fast. At the limit of the hour or the day it takes over.
     *
     * @param \stdClass $conv The open conversation (updated in place)
     * @param \stdClass|null $attempt The VR room attempt; null in a teacher's preview
     * @param array $card
     * @param string $text What the student said
     * @param int $interrupted How many characters of the character's last line had been spoken when the student cut
     *     in; -1 when they did not
     * @param array $places The places the browser sent with the turn, {id, name, words}: untrusted (class places)
     * @return array The turn
     * @throws \moodle_exception error:ended, error:turnlimit, error:emptytext, error:aifailed, error:ratelimit; error:aibusy when
     *     others are first: nothing has happened, and the page sends the line again
     */
    public static function say(
        \stdClass $conv,
        ?\stdClass $attempt,
        array $card,
        string $text,
        int $interrupted = -1,
        array $places = []
    ): array {
        $text = trim(\core_text::substr(trim($text), 0, self::MAX_TEXT));
        if ($text === '') {
            throw new \moodle_exception('error:emptytext', 'vrroomcharacter_ai');
        }
        return self::held(
            $conv,
            fn() => self::say_held($conv, $attempt, $card, $text, $interrupted, $places),
            // The student's previous turn still waits for the AI (a thinking model, or Ollama serving one request at a time):
            // nothing is stored or counted, and no second call queues behind the first.
            fn() => self::turn($conv, self::own_words('stillthinking', $card), 'thinking', '')
        );
    }

    /**
     * Does something with a conversation while no other request does: from reading it and its goals to storing them. Two at the
     * same moment would each store what they had read, and one could take back the other's tick.
     *
     * @param \stdClass $conv Brought up to date in place once the lock is taken; a preview lives in the session and needs none
     * @param callable $do
     * @param callable $busy What to do instead when another request holds the conversation
     * @return mixed What either returns
     * @throws \moodle_exception error:noconversation when it has been deleted
     */
    private static function held(\stdClass $conv, callable $do, callable $busy) {
        global $DB;
        if (self::is_preview($conv)) {
            return $do();
        }
        $lock = self::pending_lock($conv);
        if (!$lock) {
            return $busy();
        }
        try {
            self::require_stored($conv);
            foreach ((array)$DB->get_record(self::CONVS, ['id' => $conv->id], '*', MUST_EXIST) as $field => $value) {
                $conv->$field = $value;
            }
            return $do();
        } finally {
            $lock->release();
        }
    }

    /**
     * Stores what a turn changed, all of it or nothing.
     *
     * @param \stdClass $conv
     * @param callable $store
     * @return mixed What $store returns
     * @throws \moodle_exception error:noconversation
     */
    private static function stored(\stdClass $conv, callable $store) {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            self::require_stored($conv);
            $result = $store();
            $DB->update_record(self::CONVS, $conv);
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $e) {
            // Undone here and not at the end of the request: the conversation's lock is given back after it, for good.
            $transaction->rollback($e);
        }
    }

    /**
     * say(), with the conversation held.
     *
     * @param \stdClass $conv
     * @param \stdClass|null $attempt
     * @param array $card
     * @param string $text Not empty
     * @param int $interrupted
     * @param array $places
     * @return array The turn
     * @throws \moodle_exception As say()
     */
    private static function say_held(
        \stdClass $conv,
        ?\stdClass $attempt,
        array $card,
        string $text,
        int $interrupted,
        array $places
    ): array {
        global $DB;
        if ($conv->status !== self::OPEN) {
            throw new \moodle_exception('error:ended', 'vrroomcharacter_ai');
        }
        $list = goals::for_talk($card, $conv->opening ?? null);
        $maxturns = $list ? goals::setting('goalturns') : (int)(get_config('vrroomcharacter_ai', 'maxturns') ?: 40);
        // What the student has lost nobody hears: from here on the line is what the character heard of it.
        $lost = lostwords::of_attempt($card, $attempt);
        $taken = $lost->take($text);
        $text = $taken['heard'];
        $silent = $taken['silent'];
        $gap = lostwords::is_gap($text);
        $turns = $lost->lines(self::turns($conv));
        // The student's lines, not $conv->turns: a turn that was only asking the way is not counted there.
        if (count(array_filter($turns, fn($t) => $t->speaker === 'student')) >= $maxturns) {
            $conv->status = self::CLOSED;
            $conv->fallback = 'turnlimit';
            $conv->timemodified = time();
            if (!self::is_preview($conv)) {
                $DB->update_record(self::CONVS, $conv);
            }
            throw new \moodle_exception('error:turnlimit', 'vrroomcharacter_ai');
        }
        if (!self::may_ask($conv)) {
            return self::turn($conv, self::own_words('onemoment', $card), 'thinking', '');
        }
        $vrroom = $DB->get_record('vrroom', ['id' => $conv->vrroomid], 'id, course', MUST_EXIST);
        [, $cm] = get_course_and_cm_from_instance($vrroom->id, 'vrroom', $vrroom->course);
        $context = \context_module::instance($cm->id);
        $story = self::story($cm, $attempt, $conv, $lost);
        $rows = $list ? goals::rows($conv, $list) : [];
        $inhand = empty($story['waits']) ? goals::in_hand($rows) : null;
        if ($story && $inhand && (!$story['guide'] || !$story['next'] || $story['next']['self'])) {
            // This talk is what the student is to do now: "What should I do?" is a question to this person.
            $story['busy'] = true;
        }
        // Asked what to do now, a guide says it; the others say who the guide is.
        $asksnext = empty($story['busy']) && understanding::asks_next($text) && story::answer($story) !== '';
        $target = $asksnext ? ($story['next'] ?? null) : null;
        if ($places) {
            $finder = \core\di::get(places::class);
            $allowed = $finder->allowed_ids($cm, (string)$conv->characterid, $attempt);
            $places = $lost->map($finder->for_prompt($places, $allowed, $text . ' ' . ($target['name'] ?? '')));
        }
        $waits = !empty($story['waits']);
        if ($waits) {
            // No kind close after many tries either: mod_vrroom does not take an ending whose task is still locked.
            $card['effort'] = 0;
        }
        $plan = $list ? self::plan($list, $rows, $waits, (int)$conv->idle + 1 >= goals::setting('hintafter')
            && ((int)$conv->idle + 1) % goals::setting('hintafter') === 0) : null;

        $last = end($turns) ?: null;
        $cut = null;
        if (
            $interrupted >= 0 && $last && $last->speaker === 'character' && $last->spokenchars === null
                && $interrupted < \core_text::strlen((string)$last->text)
        ) {
            $cut = $interrupted;
        }
        $prompturns = $turns;
        if ($cut !== null) {
            $prompturns[count($prompturns) - 1] = (object)(['spokenchars' => $cut] + (array)$last);
            $spoke = array_filter(array_slice($turns, 0, -1), fn($line) => $line->speaker === 'character');
            goals::unsaid($rows, (string)$last->text, $cut, array_map(fn($line) => (string)$line->text, $spoke));
        }
        $heard = $prompturns;
        $prompturns[] = (object)['speaker' => 'student', 'text' => $text];

        $strategy = understanding::strategy($text);
        $signs = $card['check'] && !$asksnext && !$silent ? understanding::signs($text, $turns, self::language($card)[0]) : [];
        $marked = $silent ? [] : array_values(array_filter(spoken::sentences($text), fn($part) => spoken::asks($part)));
        $leading = $inhand && !$silent && !$asksnext && !self::asks_first($text, $turns) ? $inhand : null;
        if ($plan) {
            // Who missed a word asks for it: with the author's line behind it there was no room for that (2026-12-30).
            $now = $gap ? null : $leading;
            $stuck = understanding::is_sure($signs) || (!empty($story['busy']) && understanding::asks_next($text));
            $plan = ($silent ? ['ends' => ''] : [])
                + ['marked' => implode(' ', $marked), 'word' => understanding::asks_word($text)]
                + self::lead_plan($plan, $card, $conv, $rows, $heard, $now, $stuck);
        }

        // Without an answer of the AI's the talk goes on with the author's line, after a gap too.
        $line = $leading && !self::is_alone($turns) ? (goals::lead($leading) ?: (string)(end($leading->lines) ?: '')) : '';
        try {
            $result = self::answer(
                $card,
                $prompturns,
                $conv,
                $context,
                $places,
                $signs,
                $strategy,
                $story,
                $plan,
                $line !== '' ? self::GOES_ON : waiting_room::PATIENCE
            );
        } catch (\moodle_exception $e) {
            if ($line === '' || $e->errorcode !== 'error:aifailed') {
                throw $e;
            }
            return self::goes_on($conv, $rows, $inhand, $turns, $taken, $line, $cut);
        }
        // The mark is for the model to read, not for the character to say.
        $result['reply'] = str_replace(lostwords::MARK, '...', $result['reply']);
        if ($silent) {
            // Whatever the model makes of a line nobody heard, it answers and proves nothing.
            $result = ['gesture' => $result['point'] === '' ? $result['gesture'] : '', 'point' => '', 'wayto' => '',
                'askedway' => false, 'roleway' => false, 'progress' => 0, 'attempt' => false, 'met' => [], 'help' => '',
                'lost' => '', 'asked' => '', 'answer' => '', 'stuck' => false] + $result;
        }

        $pointed = array_values(array_filter($places, fn($p) => $p['id'] === $result['point']))[0] ?? null;
        if ($pointed && !places::is_about($pointed, $text, $result['reply'])) {
            $result['point'] = '';
            $result['gesture'] = '';
        }
        if ($result['askedway']) {
            // Asking the way never takes progress away.
            $result['progress'] = max(0, $result['progress']);
        }
        if ($result['roleway'] || $result['point'] !== '') {
            // And being told it gives none, whatever the model says (gemma3:12b gave progress for it: the café's goal was
            // reached by asking for the terrace), unless the goal names what the student asked for.
            $name = array_column($places, 'name', 'id')[$result['point']] ?? $result['wayto'];
            $result['progress'] = places::named_in((string)$card['goal'], $name) ? $result['progress'] : 0;
        }
        if ($target && !$target['self'] && in_array($target['target'], array_column($places, 'id'), true)) {
            // The guide points at who or what comes next, whatever the model made of it.
            $result['point'] = $target['target'];
            $result['gesture'] = 'point';
        }
        if ($strategy !== '' || $signs || $asksnext) {
            // Asking to hear it again is a good strategy and being lost is no fault: never a step back.
            $result['progress'] = max(0, $result['progress']);
        }
        if ($strategy !== '' && !understanding::is_goal((string)$card['goal'])) {
            // Nor progress, whatever the model says (gemma3:12b gave it 6 times of 6): it would lead to any goal.
            $result['progress'] = 0;
        }
        if ($list) {
            $said = [0 => $text];
            foreach ($turns as $at => $line) {
                if ($line->speaker === 'student') {
                    // A preview's lines have no ids: their place in the talk stands for one, never 0 (the character opens).
                    $said[(int)($line->id ?? $at)] = $line->text;
                }
            }
            ksort($said);
            $said = array_diff_key($said, [0 => 1]) + [0 => $text];
            $asked = $result['asked'] !== '' && goals::says($text, $result['asked']);
            $claims = goals::without_lost(goal_prompt::claims($plan, $result['met']), $text, $result['lost']);
            $claims = goals::with_question($claims, match (true) {
                $asked => $result['asked'],
                $result['asked'] === '' && count($marked) === 1 => $marked[0],
                default => '',
            });
            goals::claim($rows, $claims, $said, goals::setting('ticksperturn'));
            $ticked = $waits || $silent ? 0
                : goals::tick($rows, goals::setting('ticksperturn'), self::lines_said($conv, $turns) + 1);
            if ($ticked) {
                goals::answered($rows);
            }
            $result = ['progress' => min(1, $ticked), 'attempt' => !$silent] + $result;
            $conv->idle = $ticked ? 0 : (int)$conv->idle + ($waits || $silent ? 0 : 1);
            // Asking the way comes first too, unless the person was only taken to be asked for it.
            $leads = ($plan['leads'] || $ticked) && !$gap && !($result['wayto'] !== '' && $result['point'] !== '');
            $passed = $plan['leads'] && $leads && !$ticked && $inhand->timeclaimed === null && goals::tried($inhand);
            // The next goal's hint has its own time.
            $conv->idle = $passed ? 0 : $conv->idle;
        } else if ($waits) {
            // The goal belongs to a task the story has not come to: nothing the student says can reach it yet.
            $result['progress'] = min(0, $result['progress']);
        }
        if (!$list && $gap && (int)$conv->progress + $result['progress'] >= max(1, (int)$conv->steps)) {
            // No talk ends on a line half heard: the next whole one can earn the last point.
            $result['progress'] = min(0, $result['progress']);
        }
        $conv->progress = max(0, (int)$conv->progress + $result['progress']);
        self::count_goals($conv, $rows);
        $elsewhere = $list && $result['point'] === '' && !$result['roleway'];
        if (!$waits && !$silent && ($result['wayto'] === '' || $elsewhere || $result['progress'] > 0)) {
            // A turn that was only asking the way is left out of the effort count: neither a try nor a wasted turn. So are those
            // while the goal waits for the story, and those nobody heard.
            $conv->turns = (int)$conv->turns + 1;
            $conv->attempts = (int)$conv->attempts + ($result['attempt'] ? 1 : 0);
        }
        $ending = match (true) {
            $waits => '',
            // Complete by a tick of this turn: a talk opened again after its end does not end a second time.
            (bool)$list => ($ticked || $passed) && goals::complete($rows) ? self::GOAL : '',
            $gap => '',
            default => self::ending($conv, $card),
        };
        // Nobody can answer a question for the missing word any more.
        $closes = $gap && $ending !== '';
        if ($closes) {
            $rest = array_filter(spoken::sentences($result['reply']), fn($sentence) => !spoken::asks($sentence));
            $result['reply'] = $plan['closing'] !== '' ? '' : implode(' ', $rest);
        }
        $lines = array_values(array_filter($heard, fn($line) => $line->speaker !== 'student'));
        $number = count($turns) - count($lines) + 1;
        // Who asked to hear it again may.
        $before = self::said($strategy === '' ? $lines : array_slice($lines, 0, -1));
        $answer = '';
        $guess = false;
        if ($list) {
            // A question gets its answer, but no yes to what may be a wrong guess at an amount. The way to a place is in the reply.
            $language = self::language($card)[0];
            $guess = $plan['amounts'] && $marked && ($asked ? $ticked && spoken::is_proof($result['asked'], $rows)
                : spoken::may_guess($text, $rows, (bool)$ticked, $language));
            $answers = match (true) {
                !$plan['amounts'] => $asked || $marked,
                $asked => !$guess && ($ticked || spoken::is_open($result['asked'], $language)),
                // The AI left the question out; its answer stands all the same.
                default => $marked && !$guess,
            };
            // Who asks what to say is helped by the reply, unless the AI reports a question apart from the words that say they are
            // lost. An amount may be the very answer they were asked for, so there the reply helps all the same.
            $apart = $asked && !$plan['amounts'] && self::is_apart($text, $result['asked'], $result['lost']);
            $gives = $plan['amounts'] && spoken::gives_away($result['answer'], $rows, $language);
            $answers = $answers && !$closes && !$gives && ($ticked || !($plan['stuck'] || ($result['stuck'] && !$apart)));
            if (($guess || $gives) && $result['reply'] === $result['answer']) {
                // Nor by way of an empty reply.
                $result['reply'] = '';
            }
            // Nor is a line that leads to a goal they have just met an answer, unless their question itself met it: then what the
            // author wrote about that very matter answers it, if it was not said yet ("Who is he?" got "Hmm, indeed.", 2026-12-25).
            $met = array_filter($rows, fn($row) => $row->timemet !== null && $row->turnid === 0);
            $told = array_filter($met, fn($row) => $asked && spoken::is_met_by($result['asked'], $row));
            $copies = array_map(fn($row) => in_array($row, $told, true)
                ? array_slice($row->lines, 0, (int)$row->leads) : $row->lines, $met);
            $follows = $inhand && in_array($inhand, $told, true) ? goals::lead(goals::to_say($rows)) : $plan['lead'];
            $answer = $answers && $result['point'] === '' ? array_reduce(
                array_merge([$follows], ...array_values($copies)),
                fn($answer, $line) => spoken::uncopied($answer, $line),
                $result['answer']
            ) : '';
        }
        if ($list && $ending === '') {
            // The last words send the student on to what opens only when the goals are done.
            $open = spoken::unfinished($result['reply'], $plan['closing']);
            $result['cut'] = $open !== $result['reply'] && $answer === '';
            $emptied = $open === '' && $result['reply'] !== '' && $answer === '';
            $result['reply'] = $emptied ? (string)(end($lines)->text ?? $result['reply']) : $open;
        }
        if ($list) {
            // They have answered, but unsure: gemma3:12b said "Oh dear" to nearly every "Water? I don't know" (2026-12-24). Not
            // that they are right: a goal may be met by what the person holds to be wrong.
            $unsure = !$closes && $plan['amounts'] && $ticked && ($result['stuck'] || $guess) && $answer === '';
            if ($ending !== '' ? $plan['closing'] !== '' : $leads && goals::lead(goals::to_say($rows)) !== '') {
                // The author's line follows: before it the AI only takes up what was said; who is sure of an amount and got no
                // right answer says nothing of the AI's, which may be a yes to a wrong one.
                $own = $unsure ? self::own_words('answerheard', $card) : ($answer ?: $result['reply']);
                $result['reply'] = $plan['amounts'] && !$ticked && $answer === '' ? '' : spoken::small(
                    $own,
                    implode(' ', [$card['persona'], $card['holds'] ?? '', $plan['wants'], $plan['closing'], ...$before,
                        ...array_merge([], ...array_map(fn($row) => $row->lines, array_values($rows)))]),
                    $text,
                    self::language($card)[0],
                    $answer !== ''
                );
                if ($answer !== '' && $result['reply'] === '') {
                    // Only what the person cannot know was in it.
                    $result['reply'] = self::own_words('answerunknown', $card);
                }
            } else if ($answer !== '') {
                $result['reply'] = spoken::answered($answer, $result['reply']);
            } else if ($unsure) {
                $asks = array_filter(spoken::sentences($result['reply']), fn($sentence) => spoken::asks($sentence));
                $result['reply'] = implode(' ', [self::own_words('answerheard', $card), ...$asks]);
            }
            $result['reply'] = self::spoken($result, $card, $plan, $rows, $before, $ending !== '', $leads, $passed, $answer !== '');
            // After a gap no line of the author's is said, so none is counted, and the one of before does not come again either.
            $again = $inhand && !$plan['leads'] && !$gap;
            if ($again && !empty($inhand->repeats)) {
                // Asked to hear the line that was cut off.
                $inhand->repeats = false;
                $inhand->leads++;
            }
            $line = $again && $ending === '' ? (string)($inhand->lines[(int)$inhand->leads - 1] ?? '') : '';
            if ($line !== '' && !spoken::asks($result['reply'])) {
                // It had promised to say it again, slower, and then said nothing (2026-12-24).
                $result['reply'] = spoken::leading($result['reply'], $line, $before);
            }
            $result['reply'] = spoken::capital($result['reply']);
        }
        $alone = $result['reply'] === '' && $ending === '';
        if ($alone) {
            // The AI said nothing, and nothing stands beside it: the author's next line, or the script, as without an answer.
            $next = $list && !self::is_alone($turns) ? goals::to_say($rows) : null;
            $line = goals::lead($next);
            $result['reply'] = $line ?: (string)($next ? end($next->lines) : '');
            if ($result['reply'] === '') {
                self::falls_back($conv, 'aifailed');
                throw new \moodle_exception('error:aifailed', 'vrroomcharacter_ai');
            }
            $next->leads += $line !== '' ? 1 : 0;
        } else if ($result['reply'] === '') {
            $result['reply'] = self::own_words('answerheard', $card);
        }
        $extra = $list
            ? self::goal_extras($conv, $card, $plan, $rows, $result, $ending, $number >= $maxturns) : [];
        if ($ending !== '') {
            $conv->status = $ending;
        }
        $conv->fallback = null;
        $conv->waitsince = null;
        $conv->waitasked = null;
        $conv->timemodified = time();
        $over = !empty($extra['over']);

        $student = self::student_line($taken, $result['progress'], $result['attempt']);
        // The way to a place that is not in the room is a matter of the talk, as any other.
        $waysonly = $result['wayto'] !== '' && $result['progress'] === 0 && !$elsewhere;
        $student['signs'] = $signs ? implode(',', $signs) : ($waysonly ? 'way' : null);
        $counted = $strategy !== '' && self::strategies($conv) < self::MAX_STRATEGIES;
        $student['strategy'] = $counted ? $strategy : null;
        $reply = self::line('character', $result['reply'], null, null, $result['mood']);
        // The author's glitch in front of the reply: never on the last one, nor for a student who is lost or has just asked
        // for a repeat.
        $glitch = $ending === '' && !$over && !$silent && !$signs && $strategy === '' ? glitches::before($card, $number) : null;
        $reply['glitch'] = $glitch['kind'] ?? null;
        $reply['signs'] = $alone ? self::ALONE : null;
        $answer = self::turn($conv, $result['reply'], $result['mood'], $result['gesture'], $result['point'])
            + ($glitch ? ['glitch' => $glitch] : []) + ($counted ? ['counted' => $strategy] : [])
            + self::lost_words($taken) + $extra;
        if (self::is_preview($conv)) {
            if ($cut !== null) {
                $last->spokenchars = $cut;
            }
            goals::save($conv, $rows, count($turns));
            self::preview_store($conv, array_merge($turns, [(object)$student, (object)$reply]));
            return $answer;
        }

        $lineid = self::stored($conv, function () use ($DB, $conv, $rows, $cut, $last, $student, $reply) {
            if ($cut !== null) {
                $DB->set_field(self::TURNS, 'spokenchars', $cut, ['id' => $last->id]);
            }
            $lineid = (int)$DB->insert_record(self::TURNS, $student + ['convid' => $conv->id]);
            $DB->insert_record(self::TURNS, $reply + ['convid' => $conv->id]);
            goals::save($conv, $rows, $lineid);
            return $lineid;
        });

        if ($counted && $attempt) {
            self::record_strategy($attempt, (string)$conv->characterid, $strategy, (int)$lineid);
        }
        if ($ending !== '' && $attempt) {
            self::record_ending($attempt, (string)$conv->characterid, $ending);
            if ($ending === self::EFFORT && $card['effortcounts']) {
                self::record_ending($attempt, (string)$conv->characterid, self::GOAL);
            }
        }
        return $answer;
    }

    /**
     * The AI's answer, once there is a place for it: a few at a time for the site, and one for a conversation (held()).
     *
     * @param array $card
     * @param \stdClass[] $turns
     * @param \stdClass $conv
     * @param \context $context
     * @param array[] $places
     * @param string[] $signs
     * @param string $strategy
     * @param array|null $story
     * @param array|null $plan
     * @param int $patience Seconds from the first asking to the answer
     * @return array ask()
     * @throws \moodle_exception
     */
    private static function answer(
        array $card,
        array $turns,
        \stdClass $conv,
        \context $context,
        array $places,
        array $signs,
        string $strategy,
        ?array $story,
        ?array $plan,
        int $patience = waiting_room::PATIENCE
    ): array {
        $place = null;
        $result = null;
        try {
            if (!self::is_preview($conv)) {
                // A turn the viewer gave up on must not hold the student's session lock either, or the next turn
                // would wait for it before it could be told that the AI still thinks. A preview keeps its
                // session: it is stored there.
                \core\session\manager::write_close();
            }
            $place = waiting_room::enter($conv, $patience);
            $result = self::ask(
                $card,
                $turns,
                $conv,
                $context,
                (int)$conv->userid,
                $places,
                $signs,
                $strategy,
                $story,
                $plan,
                $place['seconds']
            );
        } catch (\Throwable $e) {
            if (($e->errorcode ?? '') !== 'error:aibusy') {
                self::falls_back($conv, 'aifailed');
            }
            throw $e;
        } finally {
            waiting_room::leave($place, $result !== null);
        }
        return $result;
    }

    /**
     * Whether the person has gone on without the AI as often in a row as they may.
     *
     * @param \stdClass[] $turns
     * @return bool
     */
    private static function is_alone(array $turns): bool {
        $lines = array_filter($turns, fn($line) => $line->speaker !== 'student');
        $last = array_slice(array_values($lines), -self::MOST_ALONE);
        return count($last) === self::MOST_ALONE && !array_filter($last, fn($line) => ($line->signs ?? '') !== self::ALONE);
    }

    /**
     * The AI did not answer in time: the person says the author's next line, nothing is ticked or counted as a try, and the talk
     * goes on. An answer that comes later has nobody to go to.
     *
     * @param \stdClass $conv Updated in place
     * @param \stdClass[] $rows
     * @param \stdClass $inhand The goal in hand, of $rows
     * @param \stdClass[] $turns
     * @param array $taken What the student said and what was heard of it (lostwords::take())
     * @param string $line What the person says now
     * @param int|null $cut How much of the person's last line was heard, when the student cut in
     * @return array The turn
     */
    private static function goes_on(
        \stdClass $conv,
        array $rows,
        \stdClass $inhand,
        array $turns,
        array $taken,
        string $line,
        ?int $cut
    ): array {
        global $DB;
        $inhand->leads += goals::lead($inhand) !== '' ? 1 : 0;
        $student = ['signs' => self::ALONE] + self::student_line($taken, 0, false);
        $reply = ['signs' => self::ALONE] + self::line('character', $line, null, null, 'neutral');
        $answer = self::turn($conv, $line, 'neutral', '') + self::lost_words($taken) + self::goal_count($rows);
        $last = end($turns) ?: null;
        $conv->fallback = null;
        $conv->waitsince = null;
        $conv->waitasked = null;
        $conv->timemodified = time();
        if (self::is_preview($conv)) {
            if ($cut !== null) {
                $last->spokenchars = $cut;
            }
            goals::save($conv, $rows);
            self::preview_store($conv, array_merge($turns, [(object)$student, (object)$reply]));
            return $answer;
        }
        self::stored($conv, function () use ($DB, $conv, $rows, $cut, $last, $student, $reply) {
            if ($cut !== null) {
                $DB->set_field(self::TURNS, 'spokenchars', $cut, ['id' => $last->id]);
            }
            $DB->insert_record(self::TURNS, $student + ['convid' => $conv->id]);
            $DB->insert_record(self::TURNS, $reply + ['convid' => $conv->id]);
            goals::save($conv, $rows);
        });
        return $answer;
    }

    /**
     * Whether the activity shows the Hint button in a talk with goals.
     *
     * @param int $vrroomid
     * @return bool False with an older mod_vrroom, which has no such option, nor the button
     */
    public static function has_hint(int $vrroomid): bool {
        global $DB;
        return !empty($DB->get_record('vrroom', ['id' => $vrroomid], '*', MUST_EXIST)->characterhint);
    }

    /**
     * The person brings up the next goal by themselves: because the student pressed Hint, or has been silent for a while. It is not
     * a line of the student's, and nothing is ever ticked by it.
     *
     * @param \stdClass $conv The open conversation (updated in place)
     * @param \stdClass|null $attempt
     * @param array $card
     * @param bool $pressed Whether the student pressed Hint: one answer of the AI's. In a silence the author's next line comes
     *     without the AI, once until the student speaks again
     * @return array The turn; its text is '' when there is nothing to say
     * @throws \moodle_exception As say()
     */
    public static function bring(\stdClass $conv, ?\stdClass $attempt, array $card, bool $pressed): array {
        return self::held(
            $conv,
            fn() => self::bring_held($conv, $attempt, $card, $pressed),
            // While the AI answers the student there is no silence to break.
            fn() => $pressed ? self::turn($conv, self::own_words('stillthinking', $card), 'thinking', '')
                : self::turn($conv, '', 'neutral', '')
        );
    }

    /**
     * bring(), with the conversation held.
     *
     * @param \stdClass $conv
     * @param \stdClass|null $attempt
     * @param array $card
     * @param bool $pressed
     * @return array The turn
     * @throws \moodle_exception As say()
     */
    private static function bring_held(\stdClass $conv, ?\stdClass $attempt, array $card, bool $pressed): array {
        global $DB;
        if ($conv->status !== self::OPEN) {
            throw new \moodle_exception('error:ended', 'vrroomcharacter_ai');
        }
        $vrroom = $DB->get_record('vrroom', ['id' => $conv->vrroomid], 'id, course', MUST_EXIST);
        if ($pressed && !self::has_hint((int)$vrroom->id)) {
            throw new \moodle_exception('error:nohint', 'vrroomcharacter_ai');
        }
        $list = goals::for_talk($card, $conv->opening ?? null);
        [, $cm] = get_course_and_cm_from_instance($vrroom->id, 'vrroom', $vrroom->course);
        $lost = lostwords::of_attempt($card, $attempt);
        $story = $list ? self::story($cm, $attempt, $conv, $lost) : null;
        $rows = $list ? goals::rows($conv, $list) : [];
        $inhand = empty($story['waits']) ? goals::in_hand($rows) : null;
        $turns = $lost->lines(self::turns($conv));
        $last = end($turns) ?: null;
        $line = goals::lead($inhand);
        if (!$inhand || (!$pressed && ($line === '' || ($last->signs ?? '') === self::SILENCE))) {
            return self::turn($conv, '', 'neutral', '') + self::goal_count($rows);
        }
        $result = ['reply' => $line, 'mood' => 'neutral', 'gesture' => ''];
        if ($pressed) {
            if (!self::may_ask($conv)) {
                return self::turn($conv, self::own_words('onemoment', $card), 'thinking', '');
            }
            if ($story) {
                $story['busy'] = true;
            }
            $lines = array_filter($turns, fn($turn) => $turn->speaker !== 'student');
            $plan = ['help' => false, 'ends' => '', 'pressed' => (int)$inhand->asked + 1]
                + self::lead_plan(self::plan($list, $rows, false, false), $card, $conv, $rows, $turns, $inhand, true);
            $context = \context_module::instance($cm->id);
            $silent = (object)['speaker' => 'student', 'text' => self::SAYS_NOTHING];
            $patience = $line !== '' ? self::GOES_ON : waiting_room::PATIENCE;
            try {
                $result = self::answer($card, [...$turns, $silent], $conv, $context, [], [], '', $story, $plan, $patience);
            } catch (\moodle_exception $e) {
                if ($line === '' || $e->errorcode !== 'error:aifailed') {
                    throw $e;
                }
                // The author's line needs no AI.
                $result = ['reply' => ''] + $result;
            }
            $said = self::said($lines);
            $result['reply'] = str_replace(lostwords::MARK, '...', $result['reply']);
            $result['reply'] = $line !== '' ? spoken::leading($result['reply'], $line, $said)
                : spoken::once($result['reply'], $said);
            $inhand->asked++;
        }
        $inhand->leads += $line !== '' ? 1 : 0;
        $reply = self::line('character', $result['reply'], null, null, $result['mood']);
        $reply['signs'] = $pressed ? self::PRESSED : self::SILENCE;
        $answer = self::turn($conv, $result['reply'], $result['mood'], $result['gesture']) + self::goal_count($rows);
        $conv->timemodified = time();
        $conv->fallback = null;
        $conv->waitsince = null;
        $conv->waitasked = null;
        if (self::is_preview($conv)) {
            goals::save($conv, $rows);
            self::preview_store($conv, array_merge($turns, [(object)$reply]));
            return $answer;
        }
        self::stored($conv, function () use ($DB, $conv, $rows, $reply) {
            $DB->insert_record(self::TURNS, $reply + ['convid' => $conv->id]);
            goals::save($conv, $rows);
        });
        return $answer;
    }

    /**
     * The student answers the glitch in front of the character's latest line. Asking for a repeat (the room's button, or
     * words for it) counts as a communication strategy, once for each glitch; the line itself is with the room already.
     *
     * @param \stdClass $conv
     * @param \stdClass|null $attempt The attempt; null in a teacher's preview
     * @param string $text What the student said; '' for the button
     * @param array $card
     * @return array {repair: whether they asked for a repeat, counted: the strategy counted now, else '', lost: the words nobody
     *     heard, only when they asked with other words}
     */
    public static function repair(\stdClass $conv, ?\stdClass $attempt, string $text, array $card): array {
        global $DB;
        $text = trim(\core_text::substr(trim($text), 0, self::MAX_TEXT));
        $taken = lostwords::of_attempt($card, $attempt)->take($text);
        $strategy = $text === '' ? understanding::ASK_AGAIN : understanding::strategy($taken['heard']);
        $words = self::lost_words($taken);
        $turns = self::turns($conv);
        $last = end($turns) ?: null;
        if ($strategy === '' || !$last || $last->speaker !== 'character' || (string)$last->glitch === '') {
            return ['repair' => false, 'counted' => ''];
        }
        if ((string)$last->strategy !== '' || self::strategies($conv) >= self::MAX_STRATEGIES) {
            return ['repair' => true, 'counted' => ''] + $words;
        }
        if (self::is_preview($conv)) {
            $last->strategy = $strategy;
            self::preview_store($conv, $turns);
            return ['repair' => true, 'counted' => $strategy] + $words;
        }
        $DB->set_field(self::TURNS, 'strategy', $strategy, ['id' => $last->id]);
        if ($attempt) {
            self::record_strategy($attempt, (string)$conv->characterid, $strategy, (int)$last->id);
        }
        return ['repair' => true, 'counted' => $strategy] + $words;
    }

    /**
     * How many strategies have been counted with the conversation's character, in all of the attempt's conversations: a
     * student cannot earn more by opening it again.
     *
     * @param \stdClass $conv
     * @return int
     */
    private static function strategies(\stdClass $conv): int {
        global $DB;
        if (self::is_preview($conv)) {
            return count(array_filter(self::turns($conv), fn($line) => (string)$line->strategy !== ''));
        }
        return $DB->count_records_sql(
            'SELECT COUNT(t.id) FROM {' . self::TURNS . '} t JOIN {' . self::CONVS . '} c ON c.id = t.convid
              WHERE c.attemptid = ? AND c.characterid = ? AND t.strategy IS NOT NULL',
            [$conv->attemptid, $conv->characterid]
        );
    }

    /**
     * Records a communication strategy in the VR room attempt through mod_vrroom, on the line it was earned on.
     *
     * @param \stdClass $attempt
     * @param string $characterid
     * @param string $strategy
     * @param int $lineid
     * @return void
     */
    private static function record_strategy(\stdClass $attempt, string $characterid, string $strategy, int $lineid): void {
        $host = \mod_vrroom\local\character\host::class;
        if (method_exists($host, 'record_strategy')) {
            $host::record_strategy($attempt, $characterid, $strategy, 't' . $lineid);
        }
    }

    /**
     * The signs of a line that the plugin knows, of those in a backup.
     *
     * @param string $signs Commas between
     * @return string
     */
    public static function known_signs(string $signs): string {
        $known = [understanding::NO_PROGRESS, understanding::SHORT, understanding::DONT_KNOW, understanding::OTHER_LANGUAGE,
            'way', self::PRESSED, self::SILENCE, self::ALONE];
        return implode(',', array_intersect(explode(',', $signs), $known));
    }

    /**
     * Whether the script has taken over from the AI for a character in an attempt, by the server's own record: its AI
     * call failed or a conversation ran into the turn limit, and the AI has not answered the student since. A new
     * conversation alone does not undo it: the script's ending may still be on its way from the browser.
     *
     * @param int $attemptid
     * @param string $characterid
     * @return bool
     */
    public static function fell_back(int $attemptid, string $characterid): bool {
        global $DB;
        $last = $DB->get_field_sql(
            'SELECT MAX(id) FROM {' . self::CONVS . '} WHERE attemptid = ? AND characterid = ? AND (fallback IS NOT NULL OR '
                . waiting_room::gave_up_sql() . ')',
            [$attemptid, $characterid]
        );
        return $last && !$DB->record_exists_sql(
            'SELECT 1 FROM {' . self::CONVS . '} c JOIN {' . self::TURNS . '} t ON t.convid = c.id
              WHERE c.attemptid = ? AND c.characterid = ? AND c.id > ? AND t.speaker = ?',
            [$attemptid, $characterid, $last, 'student']
        );
    }

    /**
     * Whether the site was upgraded since the AI last spoke with the student (or since the attempt began): Moodle refuses
     * every request meanwhile, so a line said then never reached this plugin and only the browser knows that the script
     * took over. The upgrade itself is the server's own evidence; nothing the browser says is trusted.
     *
     * @param \stdClass $attempt
     * @param string $characterid
     * @return bool
     */
    public static function upgraded_since(\stdClass $attempt, string $characterid): bool {
        global $DB;
        $spoke = $DB->get_field_sql(
            'SELECT MAX(timemodified) FROM {' . self::CONVS . '} WHERE attemptid = ? AND characterid = ?',
            [$attempt->id, $characterid]
        );
        return $DB->record_exists_select('upgrade_log', 'timemodified > ?', [max((int)$spoke, (int)$attempt->timestart)]);
    }

    /**
     * Takes the "turn pending" lock of a student's talks with a character, or returns false when another request holds it. One for
     * all conversations of the two: they share the goals, and an old one may still be answered when a new one has begun. A lock row
     * (core's db_record_lock_factory, not the site's lock factory: MariaDB's GET_LOCK is re-entrant within a
     * connection and ignores the lifetime) that expires on its own a little after the AI call's own time limit, so a
     * request that died cannot block the conversation.
     *
     * @param \stdClass $conv
     * @return \core\lock\lock|false
     */
    public static function pending_lock(\stdClass $conv): \core\lock\lock|false {
        $factory = new \core\lock\db_record_lock_factory('vrroomcharacter_ai');
        $talk = 'talk_' . $conv->attemptid . '_' . $conv->characterid;
        return $factory->get_lock($talk, 0, ai_client::timeout() + self::PENDING_GRACE);
    }

    /**
     * The ending a conversation has reached, decided by the server from its own count: 'goal' when the progress
     * reaches the goal's steps; 'effort' when the card's effort is on, that many turns are taken, the net progress is
     * above 0 and at least half the student's turns were real attempts; '' while it goes on.
     *
     * @param \stdClass $conv {progress, turns, attempts, steps}
     * @param array $card
     * @return string
     */
    public static function ending(\stdClass $conv, array $card): string {
        if ((int)$conv->progress >= max(1, (int)$conv->steps)) {
            return self::GOAL;
        }
        $effort = (int)$card['effort'];
        if (
            $effort > 0 && (int)$conv->turns >= $effort && (int)$conv->progress > 0
                && 2 * (int)$conv->attempts >= (int)$conv->turns
        ) {
            return self::EFFORT;
        }
        return '';
    }

    /**
     * The character's latest line in a conversation.
     *
     * @param \stdClass $conv
     * @return \stdClass|null
     */
    public static function latest_line(\stdClass $conv): ?\stdClass {
        $lines = array_filter(self::turns($conv), fn($t) => $t->speaker === 'character');
        return $lines ? end($lines) : null;
    }

    /**
     * A conversation's lines, oldest first.
     *
     * @param \stdClass $conv
     * @return \stdClass[]
     */
    public static function turns(\stdClass $conv): array {
        global $DB, $SESSION;
        if (self::is_preview($conv)) {
            return array_map(fn($t) => (object)$t, $SESSION->vrroomcharacter_ai_previews[(int)$conv->id]['turns'] ?? []);
        }
        return array_values($DB->get_records(self::TURNS, ['convid' => $conv->id], 'id ASC'));
    }

    /**
     * Whether a conversation is a teacher's preview (kept in the session, never recorded).
     *
     * @param \stdClass $conv
     * @return bool
     */
    public static function is_preview(\stdClass $conv): bool {
        return (int)$conv->id < 0 || (int)$conv->attemptid === 0;
    }

    /**
     * The conversation's language as a BCP 47 tag ("en-GB") and its English name ("English"): the character's own when its
     * card names one, else the user's Moodle language.
     *
     * @param array $card
     * @return array{0: string, 1: string}
     */
    public static function language(array $card): array {
        $parts = explode('_', ($card['language'] ?? '') !== '' ? $card['language'] : current_language());
        $tag = $parts[0] . (isset($parts[1]) && strlen($parts[1]) === 2 ? '-' . strtoupper($parts[1]) : '');
        $name = $tag;
        if (class_exists('\\Locale')) {
            $display = \Locale::getDisplayLanguage($tag, 'en');
            if ($display !== '' && strcasecmp($display, $tag) !== 0) {
                $name = $display;
            }
        }
        return [$tag, $name];
    }

    /**
     * One of the plugin's own lines for a character to say, in the character's language when this site has it.
     *
     * @param string $identifier
     * @param array $card
     * @param string|null $a
     * @return string
     */
    private static function own_words(string $identifier, array $card, ?string $a = null): string {
        $language = $card['language'] ?? '';
        return $language !== '' && get_string_manager()->translation_exists($language, false)
            ? (new \lang_string($identifier, 'vrroomcharacter_ai', $a))->out($language)
            : get_string($identifier, 'vrroomcharacter_ai', $a);
    }

    /**
     * Deletes conversations and their turns.
     *
     * @param string $select SQL WHERE on the conversation table
     * @param array $params
     * @return void
     */
    public static function delete_where(string $select, array $params): void {
        global $DB;
        $ids = $DB->get_fieldset_select(self::CONVS, 'id', $select, $params);
        foreach (array_chunk($ids, 500) as $chunk) {
            [$in, $inparams] = $DB->get_in_or_equal($chunk);
            $DB->delete_records_select(self::TURNS, "convid $in", $inparams);
            $DB->delete_records_select(self::CONVS, "id $in", $inparams);
        }
    }

    /**
     * The character with an AI card, in an activity's scenes.
     *
     * @param int $vrroomid
     * @param string $characterid
     * @param \stdClass|null $attempt The attempt, whose page may go on as it was loaded; null in a preview
     * @return array{0: array, 1: array} [character, card]
     * @throws \moodle_exception error:notaicharacter, also when the teacher keeps the room's characters scripted
     */
    private static function require_ai_character(int $vrroomid, string $characterid, ?\stdClass $attempt): array {
        $host = \mod_vrroom\local\character\host::class;
        $allowed = $attempt !== null && method_exists($host, 'attempt_allows') ? $host::attempt_allows($attempt, $characterid)
            : !method_exists($host, 'room_allows') || $host::room_allows($vrroomid);
        if (!$allowed) {
            throw new \moodle_exception('error:notaicharacter', 'vrroomcharacter_ai');
        }
        $character = self::find_character($vrroomid, $characterid);
        $card = $character ? character_settings::of($character) : null;
        if (!$card) {
            throw new \moodle_exception('error:notaicharacter', 'vrroomcharacter_ai');
        }
        return [$character, $card];
    }

    /**
     * Checks the AI can be used here by the current user.
     *
     * @param \context $context
     * @return void
     * @throws \moodle_exception error:aiunavailable, error:policy
     */
    private static function require_ai(\context $context): void {
        global $USER;
        if (!ai_client::available($context)) {
            throw new \moodle_exception('error:aiunavailable', 'vrroomcharacter_ai');
        }
        if (!ai_client::policy_accepted((int)$USER->id, $context)) {
            throw new \moodle_exception('error:policy', 'vrroomcharacter_ai');
        }
    }

    /**
     * Where the student is in the room's story, with the character's last line of an earlier talk of theirs in `said`.
     *
     * @param \cm_info $cm
     * @param \stdClass|null $attempt
     * @param \stdClass $conv The conversation now (without an id yet when it starts)
     * @param lostwords $lost The words the student has lost: neither they nor what took them are told
     * @return array|null
     */
    private static function story(\cm_info $cm, ?\stdClass $attempt, \stdClass $conv, lostwords $lost): ?array {
        global $DB;
        $context = \context_module::instance($cm->id);
        $story = story::of($cm, (string)$conv->characterid, $attempt, fn($text) => self::plain($text, $context));
        if (!$story) {
            return null;
        }
        // Only a talk in which the student said something.
        $said = $DB->get_records_sql(
            'SELECT t.id, t.text FROM {' . self::TURNS . '} t JOIN {' . self::CONVS . "} c ON c.id = t.convid
              WHERE c.attemptid = ? AND c.characterid = ? AND c.id <> ? AND t.speaker = 'character'
                AND EXISTS (SELECT 1 FROM {" . self::TURNS . "} s WHERE s.convid = c.id AND s.speaker = 'student' AND s.id < t.id)
           ORDER BY t.id DESC",
            [$conv->attemptid, $conv->characterid, (int)($conv->id ?? 0)],
            0,
            1
        );
        $line = $said ? prompt_builder::neutralise((string)reset($said)->text, '') : '';
        return $lost->story(['said' => prompt_builder::cut($line, story::MAX_LINE)] + $story);
    }

    /**
     * What the prompt is told of a list of goals: which are done, whether this reply is the last or may be, and the goal a
     * hint is due for.
     *
     * @param array $list goals::for_talk()
     * @param \stdClass[] $rows goals::rows()
     * @param bool $waits Whether nothing can be ticked yet
     * @param bool $hintdue
     * @return array goal_prompt::instructions()
     */
    private static function plan(array $list, array $rows, bool $waits, bool $hintdue): array {
        $order = array_flip(array_keys($rows));
        $open = goals::open($rows, true);
        $kept = count(array_filter(goals::kept($rows), fn($row) => !$row->optional));
        $limit = goals::setting('ticksperturn');
        $done = goals::complete($rows) || $waits;
        $hinted = $hintdue && !$waits && !goals::kept($rows) ? (goals::open($rows)[0] ?? null) : null;
        // A line that leads there is the hint: one beside it drew the student away from it (the first talks, 2026-12-24).
        $hinted = $hinted && empty($hinted->lines) ? $hinted : null;
        return [
            'goals' => array_map(fn($row) => ['text' => $row->goaltext, 'open' => $row->timeclaimed === null,
                'optional' => (bool)$row->optional, 'again' => !empty($row->again),
                'tried' => (int)$row->tries > 0], array_values($rows)),
            'closing' => $list['closing'],
            // A goal claimed before and kept is ticked this turn for certain; one still open only if it is met now.
            'ends' => match (true) {
                $done => '',
                !$open && $kept <= $limit => 'now',
                count($open) === 1 && $kept + 1 <= $limit => 'if',
                default => '',
            },
            'last' => $open ? $order[$open[0]->goalid] + 1 : 0,
            'hint' => $hinted ? $order[$hinted->goalid] + 1 : 0,
        ];
    }

    /**
     * Whether the student asks for something that comes before all else: to hear it again, in easier words, or what it means. Asked
     * twice running, that is no way on any more.
     *
     * @param string $text
     * @param \stdClass[] $turns The conversation before it
     * @return bool
     */
    private static function asks_first(string $text, array $turns): bool {
        $asks = fn(string $line): bool => understanding::strategy($line) !== '' || understanding::asks_word($line)
            || understanding::asks_meaning($line);
        $lines = array_filter($turns, fn($line) => $line->speaker === 'student');
        return $asks($text) && !($lines && $asks((string)end($lines)->text));
    }

    /**
     * plan() with what the person does to lead the talk on.
     *
     * @param array $plan
     * @param array $card
     * @param \stdClass $conv
     * @param \stdClass[] $rows
     * @param \stdClass[] $turns
     * @param \stdClass|null $inhand The goal in hand; null when something else comes first
     * @param bool $stuck Whether the student is lost for certain
     * @return array goal_prompt::instructions()
     */
    private static function lead_plan(
        array $plan,
        array $card,
        \stdClass $conv,
        array $rows,
        array $turns,
        ?\stdClass $inhand,
        bool $stuck
    ): array {
        $order = array_flip(array_keys($rows));
        $then = goals::open($rows, true)[1] ?? null;
        $lines = self::said(array_filter($turns, fn($line) => $line->speaker !== 'student'));
        $sentences = array_merge([], ...array_map(fn($line) => spoken::sentences($line), $lines));
        return [
            'wants' => goals::wants($card, $conv->opening ?? null),
            'holds' => trim((string)($card['holds'] ?? '')) !== '',
            'amounts' => (bool)spoken::amounts((string)($card['holds'] ?? ''), self::language($card)[0]),
            'before' => $turns ? self::heard(end($turns)) : '',
            'leads' => $inhand !== null,
            'now' => $inhand ? $order[$inhand->goalid] + 1 : 0,
            'then' => $then ? $order[$then->goalid] + 1 : 0,
            'lead' => goals::lead($inhand),
            'help' => goals::helps($inhand),
            'stuck' => $stuck,
            'said' => array_slice(array_values(array_unique($sentences)), -self::MOST_SAID),
        ] + $plan;
    }

    /**
     * What the character has said, without the words that only took a talk up again.
     *
     * @param \stdClass[] $lines
     * @return string[]
     */
    private static function said(array $lines): array {
        $own = array_filter($lines, fn($line) => $line->mood !== self::BACK);
        return array_values(array_map(fn($line) => self::heard($line), $own));
    }

    /**
     * What the student heard of a line: up to where they cut in.
     *
     * @param \stdClass $line
     * @return string
     */
    private static function heard(\stdClass $line): string {
        $cut = $line->spokenchars ?? null;
        return $cut === null ? (string)$line->text : \core_text::substr((string)$line->text, 0, (int)$cut);
    }

    /**
     * Whether the student's question and the words that say they are lost are two parts of their turn, by what the AI reports.
     *
     * @param string $text The student's turn
     * @param string $asked The question in it
     * @param string $lost The words that say they are lost, '' when none are reported
     * @return bool
     */
    private static function is_apart(string $text, string $asked, string $lost): bool {
        $place = goals::find($lost, $text);
        return $place && goals::find($asked, $text, [$place]);
    }

    /**
     * What the person says in the end: the AI's answer and, for the goal now in hand, the author's next line; or the last line.
     *
     * @param array $result ask()
     * @param array $card
     * @param array $plan lead_plan() before the turn
     * @param \stdClass[] $rows After the turn; the line said is counted
     * @param string[] $said What the person said before
     * @param bool $ends Whether the talk ends with it
     * @param bool $leads Whether the person leads on; false when the student asked for something that comes first
     * @param bool $passed Whether the goal has just been passed over
     * @param bool $answers Whether the reply answers a question of the student's
     * @return string
     */
    private static function spoken(
        array $result,
        array $card,
        array $plan,
        array $rows,
        array $said,
        bool $ends,
        bool $leads,
        bool $passed,
        bool $answers
    ): string {
        $next = goals::to_say($rows);
        $line = goals::lead($next);
        $reply = $result['reply'];
        if ($passed && $result['help'] !== '') {
            // Without a line of the author's the reply itself goes on to the next goal.
            $reply = $answers ? spoken::answered($reply, $result['help'])
                : $result['help'] . ($ends || $line !== '' ? '' : ' ' . $reply);
        }
        // The line it was told to leave to us: said all the same, it does not belong in front of another goal's.
        $reply = !$answers && ($ends || $leads) ? spoken::without($reply, $plan['lead']) : $reply;
        if ($ends) {
            return spoken::closing($reply, $plan['closing'], $said, $answers);
        }
        if (!$leads) {
            return $reply;
        }
        if ($line === '') {
            $once = $answers ? $reply : spoken::once($reply, $said);
            if (!goals::in_hand($rows) && !goals::complete($rows) && !spoken::asks($once)) {
                // Their last words proved all that was left, and one tick a turn is the limit: the talk ends with their next
                // line, so something is asked that they can answer.
                return trim($once . ' ' . self::own_words('anythingelse', $card));
            }
            // Who is lost may hear the question again: without it nothing would be left that they could answer.
            $lost = $plan['stuck'] || !empty($result['stuck']);
            return $lost && str_contains($reply, '?') && !str_contains($once, '?') ? $reply : $once;
        }
        $next->leads++;
        return spoken::leading($reply, $line, $said, $answers);
    }

    /**
     * What a turn with a list of goals adds: the count, the hint, the person's last line, and the end at the turn limit.
     *
     * @param \stdClass $conv Closed in place at the limit
     * @param array $card
     * @param array $plan plan() before the turn
     * @param \stdClass[] $rows After the turn; the hinted goal's count goes up
     * @param array $result ask(); its reply gets the last words
     * @param string $ending
     * @param bool $limit Whether the student has said as many lines as a conversation may have
     * @return array {goals, hint?, over?}
     */
    private static function goal_extras(
        \stdClass $conv,
        array $card,
        array $plan,
        array $rows,
        array &$result,
        string $ending,
        bool $limit
    ): array {
        $extra = self::goal_count($rows);
        if ($ending !== '') {
            return $extra;
        }
        if ($limit) {
            // Not complete, and nothing is lost: the ticks stay, and the next talk goes on with them.
            $conv->status = self::CLOSED;
            $result['reply'] = trim($result['reply'] . ' ' . self::own_words('goodbyefornow', $card));
            return $extra + ['over' => true];
        }
        $hinted = $result['progress'] === 0 ? (array_values($rows)[$plan['hint'] - 1] ?? null) : null;
        if (!empty($result['cut']) && !str_contains($result['reply'], '?')) {
            // Without its last words the reply leaves nothing to answer.
            $hinted = goals::in_hand($rows);
        }
        if ($hinted && $hinted->timeclaimed === null && $hinted->timepassed === null) {
            $hinted->hints++;
            // The goal copied is no hint: it speaks about the student, not to them.
            $own = $result['hint'] !== '' && !goals::find($hinted->goaltext, $result['hint']);
            $hint = $own ? $result['hint'] : get_string('hintgoal', 'vrroomcharacter_ai', $hinted->goaltext);
            $extra['hint'] = $hint;
        }
        return $extra;
    }

    /**
     * Puts the count of a list into the conversation, where the points of a character without one are.
     *
     * @param \stdClass $conv
     * @param \stdClass[] $rows
     * @return void
     */
    private static function count_goals(\stdClass $conv, array $rows): void {
        if ($rows) {
            ['met' => $conv->progress, 'total' => $conv->steps] = goals::count($rows);
        }
    }

    /**
     * The count for the browser.
     *
     * @param \stdClass[] $rows
     * @return array {goals: {met, total}}, or [] without a list
     */
    private static function goal_count(array $rows): array {
        return $rows ? ['goals' => goals::count($rows)] : [];
    }

    /**
     * How many lines the student has said in this talk, in all its conversations of the attempt.
     *
     * @param \stdClass $conv
     * @param \stdClass[] $turns The conversation's lines
     * @return int
     */
    private static function lines_said(\stdClass $conv, array $turns): int {
        global $DB;
        $now = count(array_filter($turns, fn($turn) => $turn->speaker === 'student'));
        if (self::is_preview($conv)) {
            return $now;
        }
        $talk = $conv->opening === null ? 'c.opening IS NULL' : 'c.opening = ?';
        return $now + $DB->count_records_sql(
            'SELECT COUNT(t.id) FROM {' . self::TURNS . '} t JOIN {' . self::CONVS . "} c ON c.id = t.convid
              WHERE c.attemptid = ? AND c.characterid = ? AND c.id <> ? AND t.speaker = 'student' AND $talk",
            array_merge([$conv->attemptid, $conv->characterid, $conv->id], $conv->opening === null ? [] : [$conv->opening])
        );
    }

    /**
     * One AI call: the prompt built, the reply read.
     *
     * @param array $card
     * @param array $turns
     * @param \stdClass $conv
     * @param \context $context
     * @param int $userid
     * @param array[] $places The places the character may point at (places::for_prompt())
     * @param string[] $signs The signs that the student is lost
     * @param string $strategy The communication strategy of their latest line
     * @param array|null $story Where the student is in the room's story (story::of())
     * @param array|null $plan With a list of goals: plan()
     * @param int $seconds How long the AI may take; 0 for the site's limit
     * @return array {reply, mood, gesture, point, wayto, askedway, roleway, progress, attempt}; the reply is '' only for a line of
     *     the student's in a talk with goals
     * @throws \moodle_exception error:aifailed
     */
    private static function ask(
        array $card,
        array $turns,
        \stdClass $conv,
        \context $context,
        int $userid,
        array $places = [],
        array $signs = [],
        string $strategy = '',
        ?array $story = null,
        ?array $plan = null,
        int $seconds = 0
    ): array {
        [, $language] = self::language($card);
        $prompt = (new prompt_builder())->build($card, $turns, $conv, $language, $places, $signs, $strategy, $story, $plan);
        $reply = ai_client::generate($prompt, $context, $userid, $seconds);
        $result = (new response_parser())->parse($reply, array_column($places, 'id'));
        if ($result['reply'] === '' && (!$plan || !$turns || !empty($plan['pressed']) || !$result['read'])) {
            // Nothing to say is no answer. Only a line judged for its goals still counts: the author's lines can stand alone.
            throw new \moodle_exception('error:aifailed', 'vrroomcharacter_ai');
        }
        return $result;
    }

    /**
     * Records an ending in the VR room attempt through mod_vrroom.
     *
     * @param \stdClass $attempt
     * @param string $characterid
     * @param string $ending
     * @return void
     */
    private static function record_ending(\stdClass $attempt, string $characterid, string $ending): void {
        $host = \mod_vrroom\local\character\host::class;
        if (!method_exists($host, 'record_ending')) {
            debugging('vrroomcharacter_ai: mod_vrroom has no host::record_ending(); ending not recorded', DEBUG_DEVELOPER);
            return;
        }
        $host::record_ending($attempt, $characterid, $ending);
    }

    /**
     * A line of a conversation, as a turn row without its conversation id.
     *
     * @param string $speaker 'student' or 'character'
     * @param string $text
     * @param int|null $progress
     * @param bool|null $attempt
     * @param string|null $mood
     * @return array
     */
    private static function line(string $speaker, string $text, ?int $progress, ?bool $attempt, ?string $mood): array {
        return [
            'speaker' => $speaker,
            'text' => $text,
            'said' => null,
            'lost' => null,
            'progress' => $progress,
            'attempt' => $attempt === null ? null : (int)$attempt,
            'mood' => $mood,
            'spokenchars' => null,
            'signs' => null,
            'strategy' => null,
            'glitch' => null,
            'timecreated' => time(),
        ];
    }

    /**
     * A line of the student's: what the character heard of it, and the whole of it beside that when words were lost.
     *
     * @param array $taken lostwords::take()
     * @param int $progress
     * @param bool $attempt
     * @return array
     */
    private static function student_line(array $taken, int $progress, bool $attempt): array {
        $lost = $taken['places'] ? ['said' => $taken['said'], 'lost' => json_encode($taken['places'])] : [];
        return $lost + self::line('student', $taken['heard'], $progress, $attempt, null);
    }

    /**
     * The words of a line that nobody heard, for the browser.
     *
     * @param array $taken lostwords::take()
     * @return array {lost: string[]}, or [] when all was heard
     */
    private static function lost_words(array $taken): array {
        return $taken['words'] ? ['lost' => $taken['words']] : [];
    }

    /**
     * Keeps a preview conversation in the session (the oldest dropped past MAX_PREVIEWS).
     *
     * @param \stdClass $conv Its id is kept when negative, else a new negative id is given
     * @param array $turns The lines, oldest first (arrays or objects)
     * @return int The conversation's id
     */
    private static function preview_store(\stdClass $conv, array $turns): int {
        global $SESSION;
        $previews = is_array($SESSION->vrroomcharacter_ai_previews ?? null) ? $SESSION->vrroomcharacter_ai_previews : [];
        $id = (int)($conv->id ?? 0);
        if ($id >= 0) {
            do {
                $id = -random_int(1, self::MAX_BROWSER_INT);
            } while (isset($previews[$id]));
        }
        $conv->id = $id;
        unset($previews[$id]);
        $previews[$id] = ['conv' => (array)$conv, 'turns' => array_map(fn($t) => (array)$t, $turns)];
        $SESSION->vrroomcharacter_ai_previews = array_slice($previews, -self::MAX_PREVIEWS, null, true);
        return $id;
    }

    /**
     * A preview conversation of the session, or null.
     *
     * @param int $id
     * @return \stdClass|null
     */
    private static function preview_conv(int $id): ?\stdClass {
        global $SESSION, $USER;
        $entry = $SESSION->vrroomcharacter_ai_previews[$id] ?? null;
        if (!is_array($entry) || (int)($entry['conv']['userid'] ?? 0) !== (int)$USER->id) {
            return null;
        }
        return (object)$entry['conv'];
    }

    /**
     * A turn for the viewer ({text, gesture?, point?, mood?, progress 0..1, done, listen}). `done` is ''
     * while the conversation goes on (the AMD source turns it into false).
     *
     * @param \stdClass $conv
     * @param string $text
     * @param string $mood
     * @param string $gesture
     * @param string $point The id of the place it points at, with the gesture "point"
     * @return array
     */
    private static function turn(\stdClass $conv, string $text, string $mood, string $gesture, string $point = ''): array {
        $done = in_array($conv->status, [self::GOAL, self::EFFORT], true) ? $conv->status : '';
        return [
            'text' => $text,
            'mood' => $mood,
            'gesture' => $gesture,
            'point' => $point,
            'progress' => round(min(1, max(0, (int)$conv->progress / max(1, (int)$conv->steps))), 3),
            'done' => $done,
            'listen' => $conv->status === self::OPEN,
        ];
    }

    /**
     * Teacher-written text as plain text (filters and multi-language content applied), as mod_vrroom shows a
     * character's lines.
     *
     * @param string $text
     * @param \context $context
     * @return string
     */
    private static function plain(string $text, \context $context): string {
        return trim(html_entity_decode(
            strip_tags(format_string($text, true, ['context' => $context, 'escape' => false])),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        ));
    }
}
