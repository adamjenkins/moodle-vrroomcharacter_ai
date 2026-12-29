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

namespace vrroomcharacter_ai\privacy;

use core_privacy\local\request\writer;
use vrroomcharacter_ai\external\say;
use vrroomcharacter_ai\external\start;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the privacy provider (called by mod_vrroom's provider for each attempt).
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\privacy\provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    use \vrroomcharacter_ai\fixtures_trait;

    #[\Override]
    public function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * Every table in the metadata; export and delete of an attempt's conversations; deleting attempts in mod_vrroom
     * deletes them.
     *
     * @return void
     */
    public function test_export_and_delete(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        say::execute($started['conversationid'], 'Here is my laptop.', -1);
        $lost = ['said' => 'Here is my own laptop.', 'lost' => '[[11,3]]'];
        $DB->update_record('vrroomcharacter_ai_turn', $lost + ['id' => $DB->get_field(
            'vrroomcharacter_ai_turn',
            'id',
            ['convid' => $started['conversationid'], 'speaker' => 'student']
        )]);

        $names = array_map(fn($i) => $i->get_name(), provider::get_metadata(
            new \core_privacy\local\metadata\collection('vrroomcharacter_ai')
        )->get_collection());
        $this->assertContains('vrroomcharacter_ai_conv', $names);
        $this->assertContains('vrroomcharacter_ai_turn', $names);
        $this->assertContains('vrroomcharacter_ai_goal', $names);

        provider::export_attempt_data($fx->context, $attempt, ['attempt 1']);
        $data = writer::with_context($fx->context)->get_data(['attempt 1',
            get_string('privacy:conversations', 'vrroomcharacter_ai'), $started['conversationid']]);
        $this->assertSame('c-officer', $data->character);
        $this->assertCount(3, $data->lines);
        $this->assertSame('Here is my laptop.', $data->lines[1]['text']);
        $this->assertSame($lost, array_intersect_key($data->lines[1], $lost), 'the line as it was said');
        $this->assertSame('happy', $data->lines[2]['mood']);
        $this->assertEquals(2, $data->steps);

        // Every field that is stored is declared; only the keys between the tables are not worth a word.
        $declared = [];
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('vrroomcharacter_ai'));
        foreach ($collection->get_collection() as $item) {
            $declared[$item->get_name()] = array_keys($item->get_privacy_fields());
        }
        foreach (['vrroomcharacter_ai_conv', 'vrroomcharacter_ai_turn', 'vrroomcharacter_ai_goal'] as $table) {
            $stored = array_diff(array_keys($DB->get_columns($table)), ['id', 'convid']);
            $this->assertEqualsCanonicalizing(array_values($stored), $declared[$table], $table);
        }

        provider::delete_attempts_data([(int)$attempt->id]);
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_conv'));
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_turn'));

        // Deleting an attempt in mod_vrroom takes its conversations.
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        $this->setAdminUser();
        \mod_vrroom\local\attempt\attempt_manager::delete_attempt($attempt);
        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_conv'));
    }

    /**
     * Every field of the goal table is in the metadata; an attempt's goals are exported with the student's words, and deleted
     * with the attempt, also when it has no conversation left; another attempt's stay.
     *
     * @return void
     */
    public function test_goals(): void {
        global $DB;
        $fx = $this->setup_room();
        $attempt = $this->attempt($fx);
        $goal = ['vrroomid' => $fx->vrroom->id, 'attemptid' => $attempt->id, 'userid' => $fx->student->id,
            'characterid' => 'c-officer', 'talk' => '*', 'goalid' => 'g1', 'goaltext' => 'Shows the laptop', 'optional' => 0,
            'quote' => 'here is my laptop', 'turnid' => 5, 'timeclaimed' => 100, 'timemet' => 100, 'turns' => 2, 'hints' => 1,
            'again' => 0, 'tries' => 2, 'leads' => 1, 'asked' => 3, 'timepassed' => null, 'timecreated' => 50];
        $DB->insert_record('vrroomcharacter_ai_goal', $goal);
        $DB->insert_record('vrroomcharacter_ai_goal', ['goalid' => 'g2', 'goaltext' => 'Says thanks', 'quote' => null,
            'turnid' => null, 'timeclaimed' => null, 'timemet' => null, 'turns' => null, 'hints' => 0] + $goal);
        $other = $DB->insert_record('vrroomcharacter_ai_goal', ['attemptid' => $attempt->id + 1] + $goal);

        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('vrroomcharacter_ai'));
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'vrroomcharacter_ai_goal') {
                $this->assertEqualsCanonicalizing(array_keys($goal), array_keys($item->get_privacy_fields()));
            }
        }

        provider::export_attempt_data($fx->context, $attempt, ['attempt 1']);
        $data = writer::with_context($fx->context)->get_data(['attempt 1', get_string('privacy:goals', 'vrroomcharacter_ai')]);
        $this->assertSame(['Shows the laptop', 'Says thanks'], array_column($data->goals, 'goal'));
        $this->assertSame('here is my laptop', $data->goals[0]['quote']);
        $this->assertNull($data->goals[1]['timemet']);

        $this->assertSame(0, $DB->count_records('vrroomcharacter_ai_conv'));
        provider::delete_attempts_data([(int)$attempt->id]);
        $this->assertEquals([$other], $DB->get_fieldset_select('vrroomcharacter_ai_goal', 'id', '1 = 1'));
    }
}
