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

namespace vrroomcharacter_ai\task;

use vrroomcharacter_ai\local\speech\script;
use vrroomcharacter_ai\local\speech\store;

/**
 * Deletes the kept voices of lines that no room has any more.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clean_voices extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('task_cleanvoices', 'vrroomcharacter_ai');
    }

    #[\Override]
    public function execute() {
        global $DB;
        $before = time() - DAYSECS;
        $wanted = [];
        foreach ($DB->get_fieldset('vrroom', 'id') as $vrroomid) {
            $cm = get_coursemodule_from_instance('vrroom', $vrroomid);
            if (!$cm) {
                continue;
            }
            $wanted += script::sounds((int)$vrroomid, \context_module::instance($cm->id));
        }
        mtrace('  ' . store::clean(array_keys($wanted), $before) . ' deleted');
    }
}
