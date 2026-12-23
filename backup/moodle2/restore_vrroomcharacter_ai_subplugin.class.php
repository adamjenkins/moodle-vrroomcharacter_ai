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
        if (!$data->attemptid || !$data->vrroomid || !$data->userid) {
            return;
        }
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
        if (!$data->attemptid || !$data->vrroomid || !$data->userid) {
            return;
        }
        // The line is restored by now: the conversations come before the goals in the backup.
        $data->turnid = empty($data->turnid) ? null
            : ($this->get_mappingid($this->get_namefor('line'), $data->turnid) ?: null);
        $DB->insert_record('vrroomcharacter_ai_goal', $data);
    }
}
