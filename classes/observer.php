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
 * What the plugin does when a room is saved.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * The room or its story was saved: its new lines get their voices.
     *
     * @param \core\event\base $event mod_vrroom's scene_updated or graph_updated
     * @return void
     */
    public static function room_saved(\core\event\base $event): void {
        $cm = get_coursemodule_from_id('vrroom', $event->contextinstanceid);
        if ($cm && local\speech\server::reads_script() && local\speech\store::has_space()) {
            task\make_voices::queue((int)$cm->instance);
        }
    }
}
