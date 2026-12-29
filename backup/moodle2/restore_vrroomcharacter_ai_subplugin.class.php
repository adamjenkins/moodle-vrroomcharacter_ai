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
 * Restore of VR Room Character AI: an attempt's conversations and goals, mapped to the restored attempt.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\glitches;
use vrroomcharacter_ai\local\lostwords;
use vrroomcharacter_ai\local\understanding;

/**
 * Restores the conversations and goals under each restored attempt.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_vrroomcharacter_ai_subplugin extends restore_subplugin {
    /**
     * The paths under each attempt.
     *
     * @return restore_path_element[]
     */
    protected function define_attempt_subplugin_structure() {
        return [
            new restore_path_element($this->get_namefor('conv'), $this->get_pathfor('/convs/conv')),
            new restore_path_element($this->get_namefor('line'), $this->get_pathfor('/convs/conv/lines/line')),
            new restore_path_element($this->get_namefor('goal'), $this->get_pathfor('/goals/goal')),
        ];
    }

    /**
     * One conversation.
     *
     * @param array $data
     * @return void
     */
    public function process_vrroomcharacter_ai_conv($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->attemptid = $this->get_new_parentid('vrroom_attempt');
        $data->vrroomid = $this->get_new_parentid('vrroom');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$this->is_of_attempt($data)) {
            // Its lines come next, and would go to the conversation before it.
            $this->set_mapping($this->get_namefor('conv'), $oldid, 0);
            return;
        }
        $known = [conversation_manager::OPEN, conversation_manager::GOAL, conversation_manager::EFFORT,
            conversation_manager::CLOSED];
        $data->status = in_array($data->status, $known, true) ? $data->status : conversation_manager::CLOSED;
        // Nobody waits in it for the AI, whatever the file says: that would hold up everybody on the site.
        $data->waitsince = null;
        $data->waitasked = null;
        $data->timecreated = min((int)$data->timecreated, time());
        $data->timemodified = min((int)$data->timemodified, time());
        $newid = $DB->insert_record('vrroomcharacter_ai_conv', $data);
        $this->set_mapping($this->get_namefor('conv'), $oldid, $newid);
    }

    /**
     * One line of a conversation.
     *
     * @param array $data
     * @return void
     */
    public function process_vrroomcharacter_ai_line($data) {
        global $DB;
        $data = (object)$data;
        $data->convid = $this->get_new_parentid($this->get_namefor('conv'));
        if (!$data->convid) {
            return;
        }
        $oldid = $data->id;
        $data->speaker = $data->speaker === 'student' ? 'student' : 'character';
        // The transcript has words for these and no others.
        $data->signs = conversation_manager::known_signs((string)($data->signs ?? '')) ?: null;
        $data->strategy = self::known($data->strategy ?? null, array_keys(understanding::STRATEGIES));
        $data->glitch = self::known($data->glitch ?? null, glitches::KINDS);
        // Lost words only on a line of the student's, and where they are in it.
        $said = $data->speaker === 'student' ? (string)($data->said ?? '') : '';
        $places = lostwords::stored($data->lost ?? null, $said);
        $data->said = $places ? $said : null;
        $data->lost = $places ? json_encode($places) : null;
        $newid = $DB->insert_record('vrroomcharacter_ai_turn', $data);
        $this->set_mapping($this->get_namefor('line'), $oldid, $newid);
    }

    /**
     * One goal of a talk.
     *
     * @param array $data
     * @return void
     */
    public function process_vrroomcharacter_ai_goal($data) {
        global $DB;
        $data = (object)$data;
        $data->attemptid = $this->get_new_parentid('vrroom_attempt');
        $data->vrroomid = $this->get_new_parentid('vrroom');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$this->is_of_attempt($data)) {
            return;
        }
        // The line is restored by now: the conversations come before the goals in the backup.
        $data->turnid = empty($data->turnid) ? null
            : ($this->get_mappingid($this->get_namefor('line'), $data->turnid) ?: null);
        $DB->insert_record('vrroomcharacter_ai_goal', $data);
    }

    /**
     * Whether a record belongs to the attempt restored last: that one is of the same activity and the same user. An attempt that
     * was not restored leaves the one before it there.
     *
     * @param \stdClass $data attemptid, vrroomid, userid: the new ones
     * @return bool
     */
    private function is_of_attempt(\stdClass $data): bool {
        global $DB;
        return $data->attemptid && $data->vrroomid && $data->userid && $DB->record_exists(
            'vrroom_attempts',
            ['id' => $data->attemptid, 'vrroomid' => $data->vrroomid, 'userid' => $data->userid]
        );
    }

    /**
     * A value that the plugin knows.
     *
     * @param string|null $value
     * @param string[] $known
     * @return string|null
     */
    private static function known(?string $value, array $known): ?string {
        return in_array($value, $known, true) ? $value : null;
    }
}
