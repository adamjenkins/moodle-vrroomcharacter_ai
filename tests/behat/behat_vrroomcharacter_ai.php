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

/**
 * Behat steps of VR Room Character AI.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

use Behat\Gherkin\Node\TableNode;
use vrroomcharacter_ai\local\conversation_manager;

/**
 * Steps that give a VR room an AI character and hold conversations with it through the stub AI.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_vrroomcharacter_ai extends behat_base {
    /**
     * Pages of an activity: "Conversations" (the AI conversations of a VR room, by its name).
     *
     * @param string $type The page
     * @param string $identifier The VR room's name
     * @return moodle_url
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        if (strtolower($type) !== 'conversations') {
            throw new Exception('Unknown vrroomcharacter_ai page "' . $type . '"');
        }
        $cm = $this->get_cm_by_activity_name('vrroom', $identifier);
        return new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]);
    }

    /**
     * Switches the stub AI on: every turn is progress and a real attempt, except one containing "nonsense".
     *
     * @Given /^the VR room character AI stub is on$/
     * @return void
     */
    public function the_stub_is_on(): void {
        set_config('behatstub', 1, 'vrroomcharacter_ai');
    }

    /**
     * Puts an AI character in a VR room's first scene.
     *
     * @Given /^the VR room "(?P<name>(?:[^"]|\\")*)" has an AI character "(?P<character>(?:[^"]|\\")*)" with id "(?P<id>[A-Za-z0-9_-]+)" needing "(?P<steps>\d+)" steps$/
     * @param string $name The activity's name
     * @param string $character The character's name
     * @param string $id Its id
     * @param string $steps Progress that reaches the goal
     * @return void
     */
    public function the_room_has_an_ai_character(string $name, string $character, string $id, string $steps): void {
        global $DB;
        $vrroom = $DB->get_record('vrroom', ['name' => $name], '*', MUST_EXIST);
        $row = $DB->get_record('vrroom_scenes', ['vrroomid' => $vrroom->id], '*', IGNORE_MULTIPLE);
        $scene = json_decode($row->scenejson, true);
        $scene['characters'][] = [
            'id' => $id,
            'name' => $character,
            'place' => ['position' => [1, 0, 2], 'yaw' => 0],
            'persona' => 'A polite airport security officer who follows the rules.',
            'goal' => 'The traveller puts the laptop in the tray and walks through.',
            'ai' => ['enabled' => true, 'steps' => (int)$steps],
            'dialogue' => ['start' => 'hello', 'lines' => ['hello' => ['text' => 'Laptops out, please.']]],
        ];
        $DB->set_field('vrroom_scenes', 'scenejson', json_encode($scene), ['id' => $row->id]);
    }

    /**
     * A user talks to an AI character in their attempt, line by line (one column: what they say).
     *
     * @Given /^"(?P<user>(?:[^"]|\\")*)" talks to "(?P<id>[A-Za-z0-9_-]+)" in the VR room "(?P<name>(?:[^"]|\\")*)" saying:$/
     * @param string $username
     * @param string $id The character's id
     * @param string $name The activity's name
     * @param TableNode $lines
     * @return void
     */
    public function user_talks_to(string $username, string $id, string $name, TableNode $lines): void {
        global $DB, $USER;
        $user = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $vrroom = $DB->get_record('vrroom', ['name' => $name], '*', MUST_EXIST);
        [, $cm] = get_course_and_cm_from_instance($vrroom->id, 'vrroom');
        $previous = $USER;
        \core\session\manager::set_user($user);
        try {
            [$attempt] = \mod_vrroom\local\attempt\attempt_manager::start_or_resume($cm, $vrroom, (int)$user->id);
            [$attempt, $character, $card] = conversation_manager::require_can_start($cm, (int)$attempt->id, $id);
            [$conv] = conversation_manager::start($cm, $attempt, $character, $card);
            foreach ($lines->getRows() as $row) {
                conversation_manager::say($conv, $attempt, $card, (string)$row[0]);
                if ($conv->status !== conversation_manager::OPEN) {
                    break;
                }
            }
        } finally {
            \core\session\manager::set_user($previous);
        }
    }
}
