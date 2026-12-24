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

use vrroomcharacter_ai\local\goal_report;
use vrroomcharacter_ai\output\goals_table;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the goal report: its numbers, which goals look hard to reach, groups, sorting and the activity page's warning.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(goal_report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(goals_table::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(brain::class)]
final class goal_report_test extends \advanced_testcase {
    use fixtures_trait;

    /** @var int The last attempt id given out. */
    private int $attemptid = 1000;

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * A room whose officer has two goals for every opening, one goal for the opening "back" (by condition) and one for the
     * usual opening when asked for.
     *
     * @param bool $usual Whether the usual opening "hello" has a list of its own
     * @return \stdClass As setup_room()
     */
    private function goals_room(bool $usual = false): \stdClass {
        $goals = [
            ['id' => 'g1', 'text' => 'Shows the laptop'],
            ['id' => 'g2', 'text' => 'Says thanks', 'optional' => true],
            ['id' => 'g1', 'text' => 'Asks for the bag', 'opening' => 'back'],
        ];
        if ($usual) {
            $goals[] = ['id' => 'g1', 'text' => 'Returns the greeting', 'opening' => 'hello'];
        }
        return $this->setup_room([self::ai_character(['goals' => $goals], ['dialogue' => [
            'start' => [['when' => ['x'], 'line' => 'back'], ['line' => 'hello']],
            'lines' => ['hello' => ['text' => 'Laptops out, please.'], 'back' => ['text' => 'You again!']],
        ]])]);
    }

    /**
     * Records a talk: one conversation with some lines of the student (and an answer to each), and a goal.
     *
     * @param \stdClass $fx
     * @param int $userid
     * @param int $lines The student's lines
     * @param int|null $met The student's lines when the goal was met; null for not met
     * @param int $hints
     * @param array $goal Other values of the goal's row; `opening` is the conversation's
     * @return int The attempt's id
     */
    private function talk(\stdClass $fx, int $userid, int $lines, ?int $met, int $hints = 0, array $goal = []): int {
        global $DB;
        $opening = $goal['opening'] ?? null;
        unset($goal['opening']);
        $row = $goal + ['vrroomid' => $fx->vrroom->id, 'attemptid' => ++$this->attemptid, 'userid' => $userid,
            'characterid' => 'c-officer', 'talk' => '*', 'goalid' => 'g1', 'goaltext' => 'Shows the laptop', 'optional' => 0,
            'quote' => $met === null ? null : 'my laptop', 'turnid' => null, 'timeclaimed' => $met === null ? null : 100,
            'timemet' => $met === null ? null : 100, 'turns' => $met, 'hints' => $hints, 'timecreated' => 50];
        $DB->insert_record('vrroomcharacter_ai_goal', $row);
        if ($lines) {
            $convid = $DB->insert_record('vrroomcharacter_ai_conv', ['vrroomid' => $row['vrroomid'],
                'attemptid' => $row['attemptid'], 'userid' => $userid, 'characterid' => $row['characterid'],
                'opening' => $opening, 'turns' => $lines]);
            for ($i = 0; $i < $lines; $i++) {
                foreach (['student', 'character'] as $speaker) {
                    $DB->insert_record('vrroomcharacter_ai_turn', ['convid' => $convid, 'speaker' => $speaker, 'text' => 'x']);
                }
            }
        }
        return $row['attemptid'];
    }

    /**
     * Students for the talks.
     *
     * @param \stdClass $fx
     * @param int $count
     * @return int[] User ids
     */
    private function students(\stdClass $fx, int $count): array {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (int)$this->getDataGenerator()->create_and_enrol($fx->course, 'student')->id;
        }
        return $ids;
    }

    /**
     * Nothing for a room nobody has talked in; then students, talks, met, average, hints; another room's rows do not count.
     *
     * @return void
     */
    public function test_numbers(): void {
        $fx = $this->goals_room();
        $this->assertSame([], goal_report::get((int)$fx->vrroom->id));

        [$a, $b, $c] = $this->students($fx, 3);
        $this->talk($fx, $a, 6, null, 2);
        $this->talk($fx, $a, 2, 2);
        $this->talk($fx, $b, 5, 5, 1);
        $this->talk($fx, $c, 2, null);
        $this->talk($fx, $c, 9, 9, 3, ['vrroomid' => $fx->vrroom->id + 1]);

        $records = goal_report::get((int)$fx->vrroom->id);
        $this->assertCount(1, $records);
        $this->assertSame('Shows the laptop', $records[0]->goaltext);
        $this->assertTrue($records[0]->onlist);
        $this->assertSame(3, $records[0]->students);
        $this->assertSame(4, $records[0]->talks);
        $this->assertSame(2, $records[0]->met);
        $this->assertEqualsWithDelta(3.5, $records[0]->averageturns, 0.001);
        // The last student's talk ended before the goal: it did not reach it.
        $this->assertSame(3, $records[0]->reached);
        $this->assertSame(2, $records[0]->hinted);
        $this->assertSame(3, $records[0]->hints);
        // Lines are the student's own; the third student said too little.
        $this->assertSame(2, $records[0]->talkers);
        $this->assertSame(2, $records[0]->talkersmet);
        $this->assertSame([], $records[0]->problems);
    }

    /**
     * The hint's threshold: 2 of 5 talks is a problem, 2 of 6 is not, and four students are too few.
     *
     * @return void
     */
    public function test_hint_threshold(): void {
        $fx = $this->goals_room();
        $students = $this->students($fx, 6);
        foreach (array_slice($students, 0, 4) as $i => $userid) {
            $this->talk($fx, $userid, 4, 4, $i < 2 ? 1 : 0);
        }
        $this->assertSame([], goal_report::get((int)$fx->vrroom->id)[0]->problems);
        $this->talk($fx, $students[4], 4, 4);
        $this->assertSame([goal_report::PROBLEM_HINT], goal_report::get((int)$fx->vrroom->id)[0]->problems);
        $this->talk($fx, $students[5], 4, 4);
        $this->assertSame([], goal_report::get((int)$fx->vrroom->id)[0]->problems);
    }

    /**
     * The threshold of meeting it: 2 of 5 students with three lines is a problem, 3 of 6 is not; students with two lines do
     * not count.
     *
     * @return void
     */
    public function test_met_threshold(): void {
        $fx = $this->goals_room();
        $students = $this->students($fx, 9);
        foreach (array_slice($students, 0, 4) as $i => $userid) {
            $this->talk($fx, $userid, 3, $i < 2 ? 3 : null);
        }
        foreach (array_slice($students, 6) as $userid) {
            $this->talk($fx, $userid, 2, null);
        }
        $this->assertSame([], goal_report::get((int)$fx->vrroom->id)[0]->problems);
        $this->talk($fx, $students[4], 3, null);
        $this->assertSame([goal_report::PROBLEM_MET], goal_report::get((int)$fx->vrroom->id)[0]->problems);
        $this->talk($fx, $students[5], 3, 3);
        $this->assertSame([], goal_report::get((int)$fx->vrroom->id)[0]->problems);
    }

    /**
     * A conversation's lines count for the list of its opening; one without a list counts for every other opening; the usual
     * opening's own list is found though the conversation does not name its line.
     *
     * @return void
     */
    public function test_openings(): void {
        $fx = $this->goals_room(true);
        [$a, $b, $c] = $this->students($fx, 3);
        $this->talk($fx, $a, 4, null, 0, ['talk' => 'back', 'opening' => 'back', 'goaltext' => 'Asks for the bag']);
        $this->talk($fx, $b, 4, null, 0, ['opening' => 'elsewhere']);
        $this->talk($fx, $c, 4, null, 0, ['talk' => 'hello', 'goaltext' => 'Returns the greeting']);
        // Another talk of the same attempt, with nothing said in it.
        $this->talk($fx, $a, 0, null, 0, ['attemptid' => $this->attemptid - 2]);

        $records = array_column(goal_report::get((int)$fx->vrroom->id), null, 'talk');
        $this->assertSame(['*', 'back', 'hello'], array_keys($records));
        $this->assertSame(1, $records['back']->talkers);
        $this->assertSame(1, $records['hello']->talkers);
        $this->assertSame(2, $records['*']->students);
        $this->assertSame(1, $records['*']->talkers);
    }

    /**
     * A goal taken off the card, or in its old words, is shown as no longer on the list and is no problem.
     *
     * @return void
     */
    public function test_goals_no_longer_on_the_list(): void {
        $fx = $this->goals_room();
        foreach ($this->students($fx, 5) as $userid) {
            $this->talk($fx, $userid, 5, null, 1, ['goaltext' => 'Shows the laptop and says why']);
        }
        $this->talk($fx, (int)$fx->student->id, 5, 5);
        $records = goal_report::get((int)$fx->vrroom->id);
        $this->assertSame(['Shows the laptop', 'Shows the laptop and says why'], array_column($records, 'goaltext'));
        $this->assertSame([true, false], array_column($records, 'onlist'));
        $this->assertSame([], $records[1]->problems);
    }

    /**
     * Only a group's members count; nobody for group 0. A teacher without access to all groups is limited to their own.
     *
     * @return void
     */
    public function test_groups(): void {
        global $DB;
        $fx = $this->goals_room();
        [$a, $b] = $this->students($fx, 2);
        $this->talk($fx, $a, 3, 3);
        $this->talk($fx, $b, 3, null);
        $generator = $this->getDataGenerator();
        $group = $generator->create_group(['courseid' => $fx->course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $a]);

        $this->assertSame(2, goal_report::get((int)$fx->vrroom->id)[0]->students);
        $records = goal_report::get((int)$fx->vrroom->id, (int)$group->id);
        $this->assertSame([1, 1], [$records[0]->students, $records[0]->met]);
        $this->assertSame([], goal_report::get((int)$fx->vrroom->id, 0));

        $this->setUser($fx->teacher);
        $this->assertNull(goal_report::group($fx->cm));
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $fx->cm->id]);
        rebuild_course_cache($fx->course->id, true);
        $assistant = $generator->create_and_enrol($fx->course, 'teacher');
        $this->setUser($assistant);
        $cm = get_fast_modinfo($fx->course->id)->get_cm($fx->cm->id);
        $this->assertSame(0, goal_report::group($cm));
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $assistant->id]);
        // The groups a user may see are kept in the session.
        $this->setUser($assistant);
        $this->assertSame((int)$group->id, goal_report::group($cm));
    }

    /**
     * The warning: for a teacher when a goal looks hard to reach, in the singular and the plural, with a link to the report;
     * none for a student, for a room without problems, or with AI characters switched off.
     *
     * @return void
     */
    public function test_activity_notice(): void {
        $fx = $this->goals_room();
        $brain = new brain();
        $this->setUser($fx->teacher);
        $this->assertSame('', $brain->activity_notice($fx->cm));

        $students = $this->students($fx, 5);
        foreach ($students as $userid) {
            $this->talk($fx, $userid, 4, null, 1);
        }
        // The count is kept for a few minutes.
        $this->assertSame('', $brain->activity_notice($fx->cm));
        \cache::make('vrroomcharacter_ai', 'goalproblems')->purge();
        $notice = $brain->activity_notice($fx->cm);
        $this->assertStringContainsString(get_string('goalreport_noticeone', 'vrroomcharacter_ai'), $notice);
        $this->assertStringContainsString('/mod/vrroom/character/ai/goalreport.php?id=' . $fx->cm->id, $notice);

        foreach ($students as $userid) {
            $this->talk($fx, $userid, 4, null, 1, ['goalid' => 'g2', 'goaltext' => 'Says thanks']);
        }
        \cache::make('vrroomcharacter_ai', 'goalproblems')->purge();
        $this->assertStringContainsString(
            get_string('goalreport_notice', 'vrroomcharacter_ai', 2),
            $brain->activity_notice($fx->cm)
        );

        $this->setUser($fx->student);
        $this->assertSame('', $brain->activity_notice($fx->cm));
        $this->setUser($fx->teacher);
        set_config('disabled', 1, 'vrroomcharacter_ai');
        $this->assertSame('', $brain->activity_notice($fx->cm));
    }

    /**
     * The table sorts by what is shown, both ways, and says in words which goal is a problem; the teacher's text is escaped.
     *
     * @return void
     */
    public function test_table(): void {
        global $PAGE;
        $fx = $this->goals_room();
        foreach ($this->students($fx, 5) as $i => $userid) {
            $this->talk($fx, $userid, 4, $i < 1 ? 4 : null);
            $this->talk($fx, $userid, 4, 2, 0, ['goalid' => 'g2', 'goaltext' => 'Says thanks']);
        }
        $this->talk($fx, (int)$fx->student->id, 4, null, 0, ['goalid' => 'g9', 'goaltext' => 'Old <b>goal</b>']);
        $PAGE->set_context($fx->context);
        $PAGE->set_url('/mod/vrroom/character/ai/goalreport.php', ['id' => $fx->cm->id]);
        $records = goal_report::get((int)$fx->vrroom->id);
        $table = new goals_table($fx->cm, $records, goal_report::characters((int)$fx->vrroom->id));
        $ids = fn(array $sort) => array_column($table->sorted($sort), 'goalid');
        $this->assertSame(['g1', 'g2', 'g9'], $ids([]));
        $this->assertSame(['g9', 'g2', 'g1'], $ids(['goal' => SORT_ASC]));
        $this->assertSame(['g2', 'g1', 'g9'], $ids(['met' => SORT_DESC]));
        $this->assertSame(['g9', 'g2', 'g1'], $ids(['averageturns' => SORT_ASC]));
        $this->assertSame(['g1', 'g2', 'g9'], $ids(['charactername' => SORT_DESC, 'problem' => SORT_DESC]));

        ob_start();
        $table->out();
        $html = ob_get_clean();
        $this->assertSame(1, substr_count($html, get_string('goalreport_why_met', 'vrroomcharacter_ai')));
        $this->assertSame(1, substr_count($html, get_string('goalreport_hard', 'vrroomcharacter_ai')));
        $this->assertStringContainsString('1 of 5 (20%)', $html);
        $this->assertStringContainsString('Security officer', $html);
        $this->assertStringContainsString('Old &lt;b&gt;goal&lt;/b&gt;', $html);
        $this->assertStringContainsString(get_string('goalreport_gone', 'vrroomcharacter_ai'), $html);
    }

    /**
     * Bug: a goal the character helped with and went on without was "Open" for the teacher, though the talk had ended as finished.
     * It is told apart, counted, and never as met.
     *
     * @return void
     */
    public function test_a_goal_passed_over_is_told_apart(): void {
        global $PAGE;
        $fx = $this->goals_room();
        [$a, $b, $c] = $this->students($fx, 3);
        $this->talk($fx, $a, 4, 4);
        $attemptid = $this->talk($fx, $b, 6, null, 0, ['timepassed' => 100]);
        $this->talk($fx, $b, 0, null, 0, ['attemptid' => $attemptid, 'goalid' => 'g2', 'goaltext' => 'Says thanks']);
        // Met after all.
        $this->talk($fx, $c, 8, 8, 0, ['timepassed' => 100]);
        [$laptop, $thanks] = goal_report::get((int)$fx->vrroom->id);
        $this->assertSame([2, 1, 3, 3], [$laptop->met, $laptop->passed, $laptop->talks, $laptop->reached]);
        $this->assertSame(0, $thanks->passed);

        $PAGE->set_context($fx->context);
        $PAGE->set_url('/mod/vrroom/character/ai/goalreport.php', ['id' => $fx->cm->id]);
        $table = new goals_table($fx->cm, [$laptop, $thanks], goal_report::characters((int)$fx->vrroom->id));
        $this->assertSame(['g2', 'g1'], array_column($table->sorted(['passed' => SORT_ASC]), 'goalid'));
        ob_start();
        $table->out();
        $html = ob_get_clean();
        $this->assertStringContainsString('Talks that went on without it', $html);
        $this->assertStringContainsString('1 of 3 (33%)', $html);

        $goals = goal_report::of_conversation((object)['attemptid' => $attemptid, 'characterid' => 'c-officer',
            'vrroomid' => $fx->vrroom->id, 'opening' => null]);
        $table = new \vrroomcharacter_ai\output\talk_goals_table($PAGE->url, $goals);
        $html = $table->html();
        $this->assertSame([1, 1], [substr_count($html, 'Went on without it'), substr_count($html, '>Open<')]);
        $this->assertSame(['g2', 'g1'], array_column($table->sorted(['state' => SORT_ASC]), 'goalid'));

        // Bug: with words found good in the talk's last line, the report counted it as passed over and the transcript did not.
        $goals[array_key_first($goals)]->timeclaimed = 101;
        $html = (new \vrroomcharacter_ai\output\talk_goals_table($PAGE->url, $goals))->html();
        $this->assertSame(1, substr_count($html, 'Went on without it'));
    }

    /**
     * A conversation's goals are those of its talk, in the order of the list.
     *
     * @return void
     */
    public function test_of_conversation(): void {
        global $DB;
        $fx = $this->goals_room(true);
        $userid = (int)$fx->student->id;
        $attemptid = $this->talk($fx, $userid, 1, null, 0, ['talk' => 'hello', 'goaltext' => 'Returns the greeting']);
        $this->talk($fx, $userid, 1, null, 0, ['attemptid' => $attemptid, 'opening' => 'other']);
        $this->talk($fx, $userid, 0, null, 0, ['attemptid' => $attemptid, 'goalid' => 'g2', 'goaltext' => 'Says thanks']);
        [$usual, $other] = array_values($DB->get_records('vrroomcharacter_ai_conv', ['attemptid' => $attemptid], 'id ASC'));
        $this->assertSame(['Returns the greeting'], array_column(goal_report::of_conversation($usual), 'goaltext'));
        $this->assertSame(['Shows the laptop', 'Says thanks'], array_column(goal_report::of_conversation($other), 'goaltext'));
        $other->attemptid = 1;
        $this->assertSame([], goal_report::of_conversation($other));
    }

    /**
     * Bug (0.1.0, Aiko at the bike shop, 2026-12-25): she pressed Hint, the character gave one, and both tables said 0 hints: they
     * counted only those shown on the screen.
     *
     * @return void
     */
    public function test_a_hint_the_character_says_counts_too(): void {
        global $PAGE;
        $fx = $this->goals_room();
        [$a, $b] = $this->students($fx, 2);
        $attemptid = $this->talk($fx, $a, 2, null, 0, ['asked' => 2]);
        $this->talk($fx, $b, 2, 2, 1, ['asked' => 1]);
        [$record] = goal_report::get((int)$fx->vrroom->id);
        $this->assertSame([4, 2, 2], [$record->hints, $record->hinted, $record->reached]);
        $goals = goal_report::of_conversation((object)['attemptid' => $attemptid, 'characterid' => 'c-officer',
            'vrroomid' => $fx->vrroom->id, 'opening' => null]);
        $PAGE->set_url('/');
        $table = new \vrroomcharacter_ai\output\talk_goals_table($PAGE->url, $goals);
        $this->assertSame('2', $table->col_hints(reset($goals)));
    }
}
