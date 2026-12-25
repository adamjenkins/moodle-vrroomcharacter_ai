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

namespace vrroomcharacter_ai;

use vrroomcharacter_ai\external\say;
use vrroomcharacter_ai\external\start;
use vrroomcharacter_ai\local\ai\waiting_room;
use vrroomcharacter_ai\local\conversation_manager;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the waiting room for the AI's answers: a class that talks holds no more than a few processes of the web server.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(waiting_room::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(conversation_manager::class)]
final class waiting_room_test extends \advanced_testcase {
    use fixtures_trait;

    /** @var array[] The places this test holds. */
    private array $places = [];

    #[\Override]
    protected function tearDown(): void {
        // Given back whatever the test found, so that its own fault is what one reads.
        array_map(fn($place) => $this->go($place), $this->places);
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * What somebody who wants an answer is told.
     *
     * @param callable $ask
     * @return string The error code; '' when they were let in
     */
    private static function told(callable $ask): string {
        try {
            $ask();
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * Takes a place and keeps it until go().
     *
     * @param array|null $place
     * @return array|null The same
     */
    private function hold(?array $place): ?array {
        if (!empty($place['lock'])) {
            $this->places[$place['lock']->get_key()] = $place;
        }
        return $place;
    }

    /**
     * Gives a place back.
     *
     * @param array $place
     * @param bool $answered
     * @return void
     */
    private function go(array $place, bool $answered = true): void {
        unset($this->places[$place['lock']->get_key()]);
        waiting_room::leave($place, $answered);
    }

    /**
     * So many answers at once, with locks that hold within one connection.
     *
     * @param int $most
     * @return void
     */
    private function room_for(int $most): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = \core\lock\db_record_lock_factory::class;
        set_config('answersatonce', $most, 'vrroomcharacter_ai');
    }

    /**
     * A conversation of somebody.
     *
     * @param int $userid
     * @return int Its id
     */
    private function talk(int $userid): int {
        global $DB;
        return (int)$DB->insert_record(conversation_manager::CONVS, ['vrroomid' => 1, 'attemptid' => 1, 'userid' => $userid,
            'characterid' => 'c-officer', 'timecreated' => 1, 'timemodified' => 1]);
    }

    /**
     * Asks for a place as say() does, with the conversation as it stands.
     *
     * @param int $conv
     * @return array waiting_room::enter()
     */
    private function enter(int $conv): array {
        global $DB;
        return $this->hold(waiting_room::enter($DB->get_record(conversation_manager::CONVS, ['id' => $conv], '*', MUST_EXIST)));
    }

    /**
     * A talk that finds no place: told so at once, with nothing said, no script in its stead and no call used up; the same line is
     * answered when there is room, and its place is free again afterwards, also when the AI fails.
     *
     * @return void
     */
    public function test_a_full_room_leaves_the_talk_as_it_was(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->room_for(2);
        $this->fake_ai([self::reply(1)]);
        set_config('ratetalk', 1, 'vrroomcharacter_ai');
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $conv = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer')['conversationid'];
        \cache::make('vrroomcharacter_ai', 'rate')->purge();
        $others = [$this->hold(waiting_room::now_or_not()), $this->hold(waiting_room::now_or_not())];
        $this->assertNull($this->hold(waiting_room::now_or_not()));
        $before = $DB->get_record(conversation_manager::CONVS, ['id' => $conv]);
        $lines = $DB->count_records(conversation_manager::TURNS, ['convid' => $conv]);
        $ask = fn() => say::execute($conv, 'Here is my laptop.');
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('error:aibusy', self::told($ask));
        }
        $this->assertSame([], $this->prompts);
        $after = $DB->get_record(conversation_manager::CONVS, ['id' => $conv]);
        $this->assertNotNull($after->waitsince);
        $after->waitsince = $after->waitasked = null;
        $this->assertEquals($before, $after);
        $this->assertSame($lines, $DB->count_records(conversation_manager::TURNS, ['convid' => $conv]));
        $this->assertFalse(conversation_manager::fell_back((int)$attempt->id, 'c-officer'));

        $this->go($others[0]);
        $this->assertSame('Thank you.', $ask()['text']);
        $this->assertCount(1, $this->prompts);
        $this->assertSame($lines + 2, $DB->count_records(conversation_manager::TURNS, ['convid' => $conv]));
        $this->assertNull($DB->get_field(conversation_manager::CONVS, 'waitsince', ['id' => $conv]));
        $again = $this->hold(waiting_room::now_or_not());
        $this->assertNotNull($again, 'the talk has left');
        $this->assertNull($this->hold(waiting_room::now_or_not()), 'and only the talk');
        $this->go($again);

        set_config('ratetalk', 0, 'vrroomcharacter_ai');
        $this->failing_ai();
        $this->assertSame('error:aifailed', self::told($ask));
        $this->assertDebuggingCalled();
        $this->assertTrue(conversation_manager::fell_back((int)$attempt->id, 'c-officer'));
        $free = $this->hold(waiting_room::now_or_not());
        $this->assertNotNull($free);
        $this->go($free);
        $this->go($others[1]);
    }

    /**
     * Who has waited longest is next; who has stopped asking holds nobody up, and has their old place when they come back.
     *
     * @return void
     */
    public function test_the_longest_waiting_is_next(): void {
        $this->room_for(1);
        $clock = $this->mock_clock_with_frozen();
        [$anna, $ben, $cleo, $dora] = array_map(fn($id) => $this->talk($id), [5, 6, 7, 8]);
        $place = null;
        $ask = function (int $conv) use (&$place): string {
            return self::told(function () use ($conv, &$place) {
                $place = $this->enter($conv);
            });
        };
        $inside = $this->hold(waiting_room::now_or_not());
        foreach ([$anna, $ben, $cleo] as $who) {
            $this->assertSame('error:aibusy', $ask($who));
            $clock->bump(1);
        }
        $this->go($inside);
        // There is room, but it is Anna's.
        $this->assertSame('error:aibusy', $ask($cleo));
        $this->assertSame('error:aibusy', $ask($ben));
        $this->assertSame('', $ask($anna));
        $this->go($place);
        // Ben's network is gone for a while; somebody new does not go before those who wait.
        $clock->bump(4);
        $this->assertSame('error:aibusy', $ask($cleo));
        $clock->bump(4);
        $this->assertSame('error:aibusy', $ask($dora));
        $this->assertSame('', $ask($cleo));
        // He comes back: he has waited longer than Dora.
        $this->assertSame('error:aibusy', $ask($ben));
        $this->go($place);
        $this->assertSame('error:aibusy', $ask($dora));
        $this->assertSame('', $ask($ben));
        $this->go($place);
    }

    /**
     * Bug: conversations that said they had asked at a time still to come (an altered backup) counted as people in line, for ever,
     * and nobody on the site got an answer. They do not teach the room how long an answer takes either.
     *
     * @return void
     */
    public function test_a_time_to_come_is_no_waiting(): void {
        global $DB;
        $this->room_for(3);
        foreach ([1, 2, 3] as $userid) {
            $DB->update_record(conversation_manager::CONVS, (object)['id' => $this->talk($userid), 'waitsince' => 1,
                'waitasked' => 9999999999]);
        }
        $me = $this->talk(4);
        $this->assertSame('', self::told(fn() => $this->go($this->enter($me))));
        $this->assertFalse(\cache::make('vrroomcharacter_ai', 'rate')->get('usual3'));
    }

    /**
     * Who has been let in does not count among those who wait: every free place is taken.
     *
     * @return void
     */
    public function test_let_in_is_not_waiting(): void {
        global $DB;
        $this->room_for(3);
        $clock = $this->mock_clock_with_frozen();
        $inside = array_map(fn() => $this->hold(waiting_room::now_or_not()), range(1, 3));
        [$anna, $ben, $cleo] = array_map(fn($id) => $this->talk($id), [5, 6, 7]);
        foreach ([$anna, $ben, $cleo] as $who) {
            $this->assertSame('error:aibusy', self::told(fn() => $this->enter($who)));
            $clock->bump(1);
        }
        array_map(fn($place) => $this->go($place), $inside);
        foreach ([$anna, $ben, $cleo] as $who) {
            $this->assertSame('', self::told(fn() => $this->enter($who)));
        }
        // How long she has asked still stands there, should her process die.
        $this->assertNotNull($DB->get_field(conversation_manager::CONVS, 'waitasked', ['id' => $anna]));
    }

    /**
     * After a slow spell of the AI the first in line may still wait, and so the room learns that answers are quick again.
     *
     * @return void
     */
    public function test_a_slow_spell_passes(): void {
        $this->room_for(3);
        $clock = $this->mock_clock_with_frozen();
        $rate = \cache::make('vrroomcharacter_ai', 'rate');
        $rate->set('usual3', 38.0);
        $anna = $this->talk(5);
        for ($i = 0; $i < 6; $i++) {
            $inside = array_map(fn() => $this->hold(waiting_room::now_or_not()), range(1, 3));
            $this->assertSame('error:aibusy', self::told(fn() => $this->enter($anna)));
            $clock->bump(4);
            array_map(fn($place) => $this->go($place), $inside);
        }
        $this->assertLessThan(6, $rate->get('usual3'));
    }

    /**
     * The answer has the time that is left of the viewer's patience; a wait that is hopeless ends at once, and the script steps in;
     * so it may when the student asked until the viewer gave up; without a limit nobody waits.
     *
     * @return void
     */
    public function test_nobody_waits_in_vain(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $this->room_for(1);
        $clock = $this->mock_clock_with_frozen(time());
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $conv = (int)start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer')['conversationid'];
        $fellback = fn() => conversation_manager::fell_back((int)$attempt->id, 'c-officer');
        $inside = $this->enter($this->talk(5));
        $this->assertSame(40, $inside['seconds']);
        $anna = $this->talk(6);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('error:aibusy', self::told(fn() => $this->enter($anna)));
            $clock->bump(5);
        }
        $this->go($inside, false);
        $place = $this->enter($anna);
        $this->assertSame(waiting_room::PATIENCE - 20, $place['seconds']);

        // A class at once: the first wait, for the others it would take too long.
        $told = [];
        foreach (range(11, 22) as $userid) {
            $one = $this->talk($userid);
            $told[] = self::told(fn() => $this->enter($one));
        }
        $this->assertSame(['error:aibusy' => 7, 'error:aifailed' => 5], array_count_values($told));
        $clock->bump(1);
        $this->assertFalse($fellback());
        $this->assertSame('error:aifailed', self::told(fn() => say::execute($conv, 'Hello.')));
        $this->assertSame([], $this->prompts);
        $this->assertTrue($fellback());

        // Asked for longer than the viewer waits, with no word from the server: what it saw itself is enough.
        $set = fn(array $values) => $DB->update_record(conversation_manager::CONVS, (object)(['id' => $conv] + $values));
        $set(['fallback' => null, 'waitsince' => 1000, 'waitasked' => 1000 + waiting_room::LONG - 1]);
        $this->assertFalse($fellback());
        $set(['waitasked' => 1000 + waiting_room::LONG]);
        $this->assertTrue($fellback());

        $this->go($place);
        set_config('answersatonce', 0, 'vrroomcharacter_ai');
        $this->assertSame(['lock' => null, 'seconds' => 40], array_diff_key($this->enter($this->talk(30)), ['from' => 1]));
    }

    /**
     * The same person opened again while the first line waits: the talk goes on, and the next line is a new one, whoever sends it.
     * That somebody asked in vain is not forgotten.
     *
     * @return void
     */
    public function test_opened_again_while_waiting(): void {
        global $DB;
        $fx = $this->setup_room([self::ai_character(['opening' => 'Next, please.'])]);
        $this->fake_ai([self::reply(1)]);
        $this->room_for(1);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $clock = $this->mock_clock_with_frozen(time());
        $open = fn(string $who = 'c-officer') => start::execute((int)$fx->cm->id, (int)$attempt->id, $who);
        $first = $open();
        $inside = $this->hold(waiting_room::now_or_not());
        $this->assertSame('error:aibusy', self::told(fn() => say::execute($first['conversationid'], 'Hello.')));
        $second = $open();
        $this->assertSame($first['conversationid'], $second['conversationid']);
        $this->assertSame($first['turn']['text'], $second['turn']['text']);
        // Reading and typing is no waiting: the next line is a new one, with all the time there is.
        $this->go($inside);
        $clock->bump(35);
        $row = $DB->get_record(conversation_manager::CONVS, ['id' => $first['conversationid']]);
        $place = $this->hold(waiting_room::enter($row));
        $this->assertSame(40, $place['seconds']);
        $this->go($place);

        // Opened again by somebody who had asked in vain until the viewer gave up: a fresh talk, and the script may stand in.
        $since = time() - waiting_room::LONG - 5;
        $DB->update_record(conversation_manager::CONVS, (object)['id' => $first['conversationid'], 'waitsince' => $since,
            'waitasked' => $since + waiting_room::LONG]);
        $this->assertTrue(conversation_manager::fell_back((int)$attempt->id, 'c-officer'));
        $this->assertNotSame($first['conversationid'], $open()['conversationid']);
        $this->assertTrue(conversation_manager::fell_back((int)$attempt->id, 'c-officer'));
    }
}
