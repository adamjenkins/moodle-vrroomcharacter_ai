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

namespace vrroomcharacter_ai\local\ai;

use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\rate_limiter;

/**
 * Lets only so many of the site's talks to the AI at a time. A student who waits for an answer holds a process of the web server;
 * an AI server of one's own answers one after the other (4 s each, measured on 23 December 2026), so a class would hold them
 * all, and nobody else's page would come. Who finds no place is told so at once and holds nothing: the page asks again
 * (source-lazy), and who has waited longest is next. Where the line is too long, the script steps in at once.
 *
 * A place is a lock, so it is free again when its process dies. How long somebody has waited stands in their conversation
 * (waitsince, waitasked) until the line is answered: neither a purged cache nor a gap in the network sends them to the back.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class waiting_room {
    /** Answers at once when the site sets none: right for an AI server that answers one after the other. */
    const AT_ONCE = 3;
    /** Seconds from the first asking to the answer: the viewer gives up after 45. */
    const PATIENCE = 40;
    /** Seconds after which somebody who has not asked again holds nobody else up: the page asks every 1.5 to 2.3 s. */
    const LEFT = 7;
    /** Seconds after which a line that was not asked again is not the same one. */
    const GONE = 60;
    /** Seconds somebody has to have asked for that the script may stand in, when the server never came to say so. */
    const LONG = 30;
    /** Seconds from being let in to the answer while others wait, until some have been counted. */
    const USUAL = 5;
    /** Seconds a place may be held at the longest, over the AI's time limit. */
    const GRACE = 10;
    /** Seconds the clocks of two web servers may be apart. A time later than that is no asking: nobody waits for it. */
    const APART = 5;

    /**
     * Lets a talk in, or not now.
     *
     * @param \stdClass $conv The conversation; waitsince and waitasked are kept in it
     * @param int $patience Seconds from the first asking to the answer
     * @return array {lock: the place (leave()), seconds: how long the answer may take, from: when it was let in}
     * @throws \moodle_exception error:aibusy when others are first; error:aifailed when it would take too long
     */
    public static function enter(\stdClass $conv, int $patience = self::PATIENCE): array {
        global $DB;
        $most = self::at_once();
        $now = self::now();
        if ($most <= 0) {
            return ['lock' => null, 'seconds' => min(ai_client::timeout(), $patience), 'from' => $now];
        }
        $preview = conversation_manager::is_preview($conv);
        $same = !$preview && !empty($conv->waitsince) && $conv->waitasked > $now - self::GONE;
        $since = $same ? (int)$conv->waitsince : (int)$now;
        $before = $preview ? 0 : $DB->count_records_select(
            conversation_manager::CONVS,
            'waitasked > :left AND waitasked <= :now AND id <> :me AND (waitsince < :since OR (waitsince = :same AND id < :mine))',
            ['left' => (int)$now - self::LEFT, 'now' => (int)$now + self::APART, 'me' => $conv->id, 'since' => $since,
                'same' => $since, 'mine' => $conv->id]
        );
        $waited = max(0, (int)$now - $since);
        $usual = min($patience / 2, self::usual($most));
        // A place for each who comes before, and one more.
        $lock = $before < $most ? self::place($most, $before + 1) : null;
        if ($lock && $waited > 0 && $patience - $waited < $usual) {
            $lock->release();
            throw new \moodle_exception('error:aifailed', 'vrroomcharacter_ai');
        }
        if ($lock) {
            if (!$preview && !empty($conv->waitasked)) {
                // They wait no more, their place counts instead. How long they asked still stands there, should this process die.
                $DB->update_record(conversation_manager::CONVS, (object)['id' => $conv->id,
                    'waitsince' => $since - self::LEFT, 'waitasked' => $conv->waitasked - self::LEFT]);
            }
            $seconds = $waited > 0 ? min(ai_client::timeout(), $patience - $waited) : min(ai_client::timeout(), $patience);
            return ['lock' => $lock, 'seconds' => $seconds, 'from' => $now];
        }
        // Those before them and one inside have to go first, then their own answer takes as long.
        if ($waited + (($before + 1) / $most + 1) * $usual > $patience) {
            throw new \moodle_exception('error:aifailed', 'vrroomcharacter_ai');
        }
        if (!$preview) {
            $DB->update_record(
                conversation_manager::CONVS,
                (object)['id' => $conv->id, 'waitsince' => $since, 'waitasked' => (int)$now]
            );
        }
        rate_limiter::give_back('talk', (int)$conv->userid);
        throw new \moodle_exception('error:aibusy', 'vrroomcharacter_ai');
    }

    /**
     * A place for something that does not wait: the AI's own first words.
     *
     * @return array|null As enter(); null when there is none now
     */
    public static function now_or_not(): ?array {
        $most = self::at_once();
        $lock = $most > 0 ? self::place($most, 1) : null;
        return $most > 0 && !$lock ? null : ['lock' => $lock, 'seconds' => ai_client::timeout(), 'from' => self::now()];
    }

    /**
     * A talk has its answer, or none.
     *
     * @param array|null $place enter(); null when it was not let in
     * @param bool $answered Whether the AI answered: only then does the time count
     * @return void
     */
    public static function leave(?array $place, bool $answered): void {
        global $DB;
        if (empty($place['lock'])) {
            return;
        }
        $place['lock']->release();
        $now = self::now();
        // How long it takes while nobody waits says nothing about a full room.
        $asked = 'waitasked > ? AND waitasked <= ?';
        $times = [(int)$now - self::LEFT, (int)$now + self::APART];
        if ($answered && $DB->record_exists_select(conversation_manager::CONVS, $asked, $times)) {
            $most = self::at_once();
            \cache::make('vrroomcharacter_ai', 'rate')
                ->set('usual' . $most, round(0.7 * self::usual($most) + 0.3 * ($now - $place['from']), 2));
        }
    }

    /**
     * Whether somebody has asked for so long that the viewer has given up, and the server never came to say that it takes too
     * long: SQL on the conversation. Asked often is what the server saw itself; nothing the browser says is trusted.
     *
     * @return string
     */
    public static function gave_up_sql(): string {
        return '(waitsince IS NOT NULL AND waitasked >= waitsince + ' . self::LONG . ')';
    }

    /**
     * How many answers the site asks the AI for at once.
     *
     * @return int 0 for as many as come
     */
    public static function at_once(): int {
        $most = get_config('vrroomcharacter_ai', 'answersatonce');
        return $most === false ? self::AT_ONCE : max(0, (int)$most);
    }

    /**
     * How long an answer takes in a full room of this size: the time it stands in line at the AI server included. Never so long
     * that the first in line may not wait: only while somebody waits does the room learn that the AI is quick again.
     *
     * @param int $most
     * @return float Seconds
     */
    private static function usual(int $most): float {
        return min(self::PATIENCE / 2, (float)(\cache::make('vrroomcharacter_ai', 'rate')->get('usual' . $most) ?: self::USUAL));
    }

    /**
     * Takes a place, if so many are free.
     *
     * @param int $most How many there are
     * @param int $free How many have to be free
     * @return \core\lock\lock|null
     */
    private static function place(int $most, int $free): ?\core\lock\lock {
        $locks = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_answer');
        $first = random_int(0, $most - 1);
        $got = [];
        for ($i = 0; $i < $most && count($got) < $free; $i++) {
            if ($lock = $locks->get_lock('answer' . ($first + $i) % $most, 0, ai_client::timeout() + self::GRACE)) {
                $got[] = $lock;
            }
        }
        $mine = count($got) === $free ? array_pop($got) : null;
        array_walk($got, fn($lock) => $lock->release());
        return $mine;
    }

    /**
     * The time.
     *
     * @return float
     */
    private static function now(): float {
        return (float)\core\di::get(\core\clock::class)->now()->format('U.u');
    }
}
