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
 * Backup of VR Room Character AI: an attempt's conversations and goals go with it, with user data.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds an attempt's AI conversations, their lines and the goals of its talks to mod_vrroom's attempt element.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_vrroomcharacter_ai_subplugin extends backup_subplugin {
    /**
     * The structure under each attempt (mod_vrroom adds attempts only with user data).
     *
     * @return backup_subplugin_element
     */
    protected function define_attempt_subplugin_structure() {
        $subplugin = $this->get_subplugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $convs = new backup_nested_element('convs');
        $conv = new backup_nested_element('conv', ['id'], ['userid', 'characterid', 'status', 'progress', 'steps',
            'turns', 'attempts', 'fallback', 'opening', 'idle', 'timecreated', 'timemodified']);
        $lines = new backup_nested_element('lines');
        $line = new backup_nested_element('line', ['id'], ['speaker', 'text', 'said', 'lost', 'progress', 'attempt',
            'mood', 'spokenchars', 'signs', 'strategy', 'glitch', 'timecreated']);
        $goals = new backup_nested_element('goals');
        $goal = new backup_nested_element('goal', ['id'], ['userid', 'characterid', 'talk', 'goalid', 'goaltext',
            'optional', 'quote', 'turnid', 'timeclaimed', 'timemet', 'turns', 'hints', 'again', 'tries', 'leads', 'asked',
            'timepassed', 'timecreated']);

        $subplugin->add_child($wrapper);
        $wrapper->add_child($convs);
        $convs->add_child($conv);
        $conv->add_child($lines);
        $lines->add_child($line);
        // After the conversations: a goal names the line its proof is in, and the restore maps that.
        $wrapper->add_child($goals);
        $goals->add_child($goal);

        $conv->set_source_table('vrroomcharacter_ai_conv', ['attemptid' => backup::VAR_PARENTID], 'id ASC');
        $line->set_source_table('vrroomcharacter_ai_turn', ['convid' => backup::VAR_PARENTID], 'id ASC');
        $goal->set_source_table('vrroomcharacter_ai_goal', ['attemptid' => backup::VAR_PARENTID], 'id ASC');
        $conv->annotate_ids('user', 'userid');
        $goal->annotate_ids('user', 'userid');
        return $subplugin;
    }
}
