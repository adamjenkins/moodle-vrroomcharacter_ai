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

use backup;
use backup_controller;
use restore_controller;
use vrroomcharacter_ai\external\say;
use vrroomcharacter_ai\external\start;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/backup/moodle2/backup_plan_builder.class.php');
require_once($CFG->dirroot . '/backup/moodle2/restore_plan_builder.class.php');
require_once($CFG->dirroot . '/mod/vrroom/character/ai/backup/moodle2/backup_vrroomcharacter_ai_subplugin.class.php');
require_once($CFG->dirroot . '/mod/vrroom/character/ai/backup/moodle2/restore_vrroomcharacter_ai_subplugin.class.php');
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Backup and restore: conversations go with their attempts, with user data only (mod_vrroom's attempt element calls
 * this sub-plugin). Restore helper adapted from mod_vrroom's backup_restore_test.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_vrroomcharacter_ai_subplugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_vrroomcharacter_ai_subplugin::class)]
final class backup_restore_test extends \advanced_testcase {
    use fixtures_trait;

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * Backs a course up and restores it as a new course.
     *
     * @param \stdClass $course
     * @param \cm_info $cm
     * @param bool $users
     * @param callable|null $alter Given the activity's XML in the backup, gives what stands there instead
     * @return int The new course id
     */
    private function backup_and_restore(\stdClass $course, \cm_info $cm, bool $users, ?callable $alter = null): int {
        global $CFG, $USER;
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($users);
        $activitysetting = $bc->get_plan()->get_setting('vrroom_' . $cm->id . '_userinfo');
        $activitysetting->set_status(\backup_setting::NOT_LOCKED);
        $activitysetting->set_value($users);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        if ($alter) {
            $file = $CFG->backuptempdir . '/' . $backupid . '/activities/vrroom_' . $cm->id . '/vrroom.xml';
            file_put_contents($file, $alter(file_get_contents($file)));
        }

        $newcourseid = \restore_dbops::create_new_course('Restored course', 'restored_' . $course->id, $course->category);
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($users);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return (int)$newcourseid;
    }

    /**
     * With user data the conversation and its lines come back on the restored attempt; without, nothing.
     *
     * @return void
     */
    public function test_conversations_follow_attempts(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        say::execute($started['conversationid'], 'Here is my laptop.', -1);
        $this->setAdminUser();
        $DB->set_field('vrroomcharacter_ai_conv', 'idle', 2, ['id' => $started['conversationid']]);
        $said = $DB->get_field('vrroomcharacter_ai_turn', 'id', ['convid' => $started['conversationid'],
            'speaker' => 'student'], MUST_EXIST);
        $lost = ['said' => 'Here is my own laptop.', 'lost' => '[[11,3]]'];
        $DB->update_record('vrroomcharacter_ai_turn', $lost + ['id' => $said]);
        $goal = ['vrroomid' => $fx->vrroom->id, 'attemptid' => $attempt->id, 'userid' => $fx->student->id,
            'characterid' => 'c-officer', 'talk' => '*', 'goalid' => 'g1', 'goaltext' => 'Shows the laptop', 'optional' => 1,
            'quote' => 'here is my laptop', 'turnid' => $said, 'timeclaimed' => 100, 'timemet' => 101, 'turns' => 1,
            'hints' => 2, 'again' => 1, 'timecreated' => 50];
        $DB->insert_record('vrroomcharacter_ai_goal', $goal);
        $DB->insert_record('vrroomcharacter_ai_goal', ['goalid' => 'g2', 'quote' => null, 'turnid' => null,
            'timeclaimed' => null, 'timemet' => null, 'turns' => null] + $goal);

        $newcourseid = $this->backup_and_restore($fx->course, $fx->cm, true);
        $instances = get_fast_modinfo($newcourseid)->get_instances_of('vrroom');
        $newvrroomid = (int)reset($instances)->instance;
        $conv = $DB->get_record('vrroomcharacter_ai_conv', ['vrroomid' => $newvrroomid], '*', MUST_EXIST);
        $newattempt = $DB->get_record('vrroom_attempts', ['id' => $conv->attemptid], '*', MUST_EXIST);
        $this->assertEquals($newvrroomid, $newattempt->vrroomid);
        $this->assertEquals($fx->student->id, $conv->userid);
        $this->assertSame('c-officer', $conv->characterid);
        $this->assertEquals(1, $conv->progress);
        $this->assertEquals(2, $conv->idle);
        $lines = $DB->get_records('vrroomcharacter_ai_turn', ['convid' => $conv->id], 'id ASC');
        $this->assertSame(
            ['Laptops out, please.', 'Here is my laptop.', 'Thank you.'],
            array_values(array_column($lines, 'text'))
        );
        $this->assertSame($lost, array_intersect_key((array)array_values($lines)[1], $lost));
        // The goals: on the new attempt, and the proof in the restored line.
        $goals = array_values($DB->get_records('vrroomcharacter_ai_goal', ['vrroomid' => $newvrroomid], 'id ASC'));
        $this->assertCount(2, $goals);
        $restored = array_intersect_key((array)$goals[0], $goal);
        $newline = array_values($lines)[1]->id;
        $this->assertNotEquals($said, $newline);
        $this->assertEquals(['vrroomid' => $newvrroomid, 'attemptid' => $newattempt->id, 'turnid' => $newline] + $goal, $restored);
        $this->assertNull($goals[1]->turnid);
        $this->assertNull($goals[1]->timemet);

        $newcourseid = $this->backup_and_restore($fx->course, $fx->cm, false);
        $instances = get_fast_modinfo($newcourseid)->get_instances_of('vrroom');
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_conv', ['vrroomid' => reset($instances)->instance]));
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_goal', ['vrroomid' => reset($instances)->instance]));
    }

    /**
     * Bugs: an altered backup's words were stored as they came, and the pages for teachers printed the status as HTML; the lines of
     * a conversation that was left out went to the one before it.
     *
     * @return void
     */
    public function test_an_altered_backup(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        say::execute($started['conversationid'], 'Here is my laptop.', -1);
        $this->setAdminUser();
        $DB->set_field('vrroomcharacter_ai_conv', 'status', '<b>x', ['id' => $started['conversationid']]);
        $DB->set_field('vrroomcharacter_ai_turn', 'strategy', '<b>x', ['convid' => $started['conversationid']]);
        $DB->set_field('vrroomcharacter_ai_turn', 'signs', 'short,<b>x', ['convid' => $started['conversationid']]);
        $DB->set_field('vrroomcharacter_ai_turn', 'glitch', '<b>x', ['convid' => $started['conversationid']]);
        $DB->set_field('vrroomcharacter_ai_turn', 'said', 'Hm.', ['convid' => $started['conversationid']]);
        $DB->set_field('vrroomcharacter_ai_turn', 'lost', '[[2,9]]', ['convid' => $started['conversationid']]);
        // A conversation of somebody else's in this student's attempt.
        $conv = $DB->get_record('vrroomcharacter_ai_conv', ['id' => $started['conversationid']]);
        $wrong = $DB->insert_record('vrroomcharacter_ai_conv', ['userid' => $fx->teacher->id, 'status' => 'open'] + (array)$conv);
        $DB->insert_record('vrroomcharacter_ai_turn', ['convid' => $wrong, 'speaker' => 'student', 'text' => 'Not mine.',
            'timecreated' => 1]);

        $newcourseid = $this->backup_and_restore($fx->course, $fx->cm, true);
        $instances = get_fast_modinfo($newcourseid)->get_instances_of('vrroom');
        $convs = $DB->get_records('vrroomcharacter_ai_conv', ['vrroomid' => (int)reset($instances)->instance]);
        $this->assertCount(1, $convs);
        $this->assertSame('closed', reset($convs)->status);
        $lines = $DB->get_records('vrroomcharacter_ai_turn', ['convid' => reset($convs)->id], 'id ASC');
        $this->assertNotContains('Not mine.', array_column($lines, 'text'));
        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertSame(['short', null, null], [$line->signs, $line->strategy, $line->glitch]);
            $this->assertSame([null, null], [$line->said, $line->lost], 'lost words that are not in the line');
        }
    }

    /**
     * Bug: a conversation in an altered backup could say that it waits for the AI, and until long after today. Such a one stood
     * before everybody on the site who wanted an answer, and held back the voices made in advance.
     *
     * @return void
     */
    public function test_a_restored_talk_waits_for_nothing(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        $began = (int)$DB->get_field('vrroomcharacter_ai_conv', 'timecreated', ['id' => $started['conversationid']]);
        $this->setAdminUser();
        $alter = function (string $xml): string {
            $xml = preg_replace('~(<conv id="\d+">)~', '$1<waitsince>1</waitsince><waitasked>9999999999</waitasked>', $xml, -1, $n);
            $this->assertSame(1, $n);
            $conv = strpos($xml, '<conv ');
            $end = strpos($xml, '<lines>', $conv);
            $own = preg_replace('~(<timemodified>)\d+~', '${1}9999999999', substr($xml, $conv, $end - $conv), -1, $n);
            $this->assertSame(1, $n);
            return substr($xml, 0, $conv) . $own . substr($xml, $end);
        };
        $newcourseid = $this->backup_and_restore($fx->course, $fx->cm, true, $alter);
        $instances = get_fast_modinfo($newcourseid)->get_instances_of('vrroom');
        $conv = $DB->get_record('vrroomcharacter_ai_conv', ['vrroomid' => (int)reset($instances)->instance], '*', MUST_EXIST);
        $this->assertNull($conv->waitsince);
        $this->assertNull($conv->waitasked);
        $this->assertLessThanOrEqual(time(), (int)$conv->timemodified);
        $this->assertSame($began, (int)$conv->timecreated, 'a time that has been stays');
    }
}
