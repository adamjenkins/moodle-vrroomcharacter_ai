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

/**
 * Hook callbacks: the "AI conversations" page in a VR room's secondary navigation, for those who see its reports.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * Adds the page's link to a VR room's secondary navigation.
     *
     * @param \core\hook\navigation\secondary_extend $hook
     * @return void
     */
    public static function extend_secondary(\core\hook\navigation\secondary_extend $hook): void {
        global $PAGE;
        $cm = $PAGE->cm;
        if (!$cm || $cm->modname !== 'vrroom' || during_initial_install()) {
            return;
        }
        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/vrroom:viewreports', $context) || !local\conversation_manager::site_enabled()) {
            return;
        }
        $hook->get_secondaryview()->add(
            get_string('conversations', 'vrroomcharacter_ai'),
            new \moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]),
            \navigation_node::TYPE_CUSTOM,
            null,
            'vrroomcharacter_ai_conversations'
        );
    }
}
