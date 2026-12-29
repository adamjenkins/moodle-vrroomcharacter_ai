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

use mod_vrroom\local\character\host;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the brain: launch config, editor fields, the host's use of it.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\brain::class)]
final class brain_test extends \advanced_testcase {
    use fixtures_trait;

    #[\Override]
    protected function tearDown(): void {
        host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * An AI character reaches the viewer with this brain's config and module, never the persona or goal, and the host
     * does not drop it as a leak.
     *
     * @return void
     */
    public function test_launch_config_reaches_the_viewer(): void {
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $characters = host::prepare_characters([self::ai_character()], $fx->cm, $attempt);
        $brain = $characters[0][host::LAUNCH_KEY] ?? null;
        $this->assertNotNull($brain);
        $this->assertSame('ai', $brain['name']);
        $this->assertSame('vrroomcharacter_ai/source-lazy', $brain['module']);
        $this->assertTrue($brain['config']['policy']);
        $json = json_encode($characters);
        $this->assertStringNotContainsString('airport security officer', $json);
        $this->assertStringNotContainsString('laptop and liquids', $json);
        $this->assertArrayNotHasKey('ai', $characters[0]);
    }

    /**
     * Scripted here: no AI provider, the card off, the plugin disabled, the course's AI tools off.
     *
     * @return void
     */
    public function test_stays_scripted_without_ai(): void {
        global $DB;
        $fx = $this->setup_room();
        $brain = new brain();
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        // No provider on a fresh test site.
        $this->assertNull($brain->launch_config($fx->cm, self::ai_character(), $attempt));

        $this->fake_ai([self::reply(1)]);
        $this->assertNotNull($brain->launch_config($fx->cm, self::ai_character(), $attempt));
        $this->assertNull($brain->launch_config($fx->cm, self::ai_character(['enabled' => false]), $attempt));
        $DB->set_field('course', 'enableaitools', 0, ['id' => $fx->course->id]);
        $this->assertNull($brain->launch_config($fx->cm, self::ai_character(), $attempt));
        $DB->set_field('course', 'enableaitools', 1, ['id' => $fx->course->id]);
        set_config('disabled', 1, 'vrroomcharacter_ai');
        $this->assertNull($brain->launch_config($fx->cm, self::ai_character(), $attempt));
    }

    /**
     * Making the launch config only reads the AI policy: a student who has not accepted it is told so, and nothing is
     * recorded on their behalf (core's user_policy_accepted() would record an acceptance).
     *
     * @return void
     */
    public function test_launch_config_does_not_accept_the_policy(): void {
        global $DB;
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(1)]);
        $student = $this->getDataGenerator()->create_and_enrol($fx->course, 'student');
        $this->setUser($student);
        $attempt = $this->attempt($fx, $student);
        $config = (new brain())->launch_config($fx->cm, self::ai_character(), $attempt);
        $this->assertFalse($config['policy']);
        $this->assertFalse($DB->record_exists('ai_policy_register', ['userid' => $student->id]));
    }

    /**
     * The room editor's card: the contract's fields, with labels; the scene check hands the card to the brain.
     *
     * @return void
     */
    public function test_editor_fields_and_scene_check(): void {
        $this->resetAfterTest();
        host::set_brains_for_testing(['ai' => new brain()]);
        $fields = (new brain())->editor_fields();
        // Where the room's editor can draw a list of goals, that is all there is to say about the aim of a talk.
        $aim = in_array('goals', host::FIELD_TYPES, true) ? ['goals'] : ['steps', 'effort', 'effortcounts'];
        $wants = in_array('wants', host::FIELD_TYPES, true) ? ['wants'] : [];
        $this->assertSame(
            ['enabled', 'level', 'language', ...$aim, 'holds', ...$wants, 'knowsstory', 'voicekind', 'voice', 'voiceage',
                'opening', 'check', 'glitches', 'glitchfirst', 'glitchevery', 'lostwordlines'],
            array_column($fields, 'name')
        );
        $this->assertSame([], array_diff(array_column($fields, 'name'), \vrroomcharacter_ai\local\character_settings::KEYS));
        foreach ($fields as $field) {
            $this->assertNotSame('', $field['label']);
            $this->assertStringNotContainsString('[[', $field['label'] . ($field['help'] ?? ''));
        }
        $this->assertSame([], host::validate_character(self::ai_character(), 'characters[0]'));
        // A room of a later version with a right answer is not refused.
        $goal = fn($right) => host::validate_character(self::ai_character(['goals' => [
            ['id' => 'often', 'text' => 'Says how often', 'right' => $right]]]), 'characters[0]');
        $this->assertSame([[], []], [$goal('twice a day'), $goal('')]);
        // Nor is it taken unread. Asked of this plugin itself: a later mod_vrroom leaves out what it has no field for.
        $goal = fn($right) => (new brain())->validate(self::ai_character(['goals' => [
            ['id' => 'often', 'text' => 'Says how often', 'right' => $right]]]));
        $this->assertCount(1, $goal(str_repeat('a', 101)));
        $this->assertCount(1, $goal(2));
        $errors = host::validate_character(self::ai_character(['effort' => 99]), 'characters[0]');
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('characters[0]: ', $errors[0]);
    }

    /**
     * The "AI conversations" link is offered to those who see the reports, never to students, and not while AI
     * characters are off for the site.
     *
     * @return void
     */
    public function test_navigation_nodes(): void {
        $fx = $this->setup_room();
        $brain = new brain();

        $this->setUser($fx->teacher);
        $nodes = $brain->navigation_nodes($fx->cm);
        $this->assertCount(2, $nodes);
        $this->assertSame('vrroomcharacter_ai_conversations', $nodes[0]['key']);
        $this->assertSame(get_string('conversations', 'vrroomcharacter_ai'), $nodes[0]['text']);
        $this->assertStringEndsWith('/mod/vrroom/character/ai/transcripts.php', $nodes[0]['url']->get_path(false));
        $this->assertEquals($fx->cm->id, $nodes[0]['url']->get_param('id'));
        $this->assertSame('vrroomcharacter_ai_goals', $nodes[1]['key']);
        $this->assertStringEndsWith('/mod/vrroom/character/ai/goalreport.php', $nodes[1]['url']->get_path(false));
        $this->assertEquals($fx->cm->id, $nodes[1]['url']->get_param('id'));

        $this->setUser($fx->student);
        $this->assertSame([], $brain->navigation_nodes($fx->cm));

        $this->setUser($fx->teacher);
        set_config('disabled', 1, 'vrroomcharacter_ai');
        $this->assertSame([], $brain->navigation_nodes($fx->cm));
    }
}
