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
 * The teacher's report on the goals of a VR room's AI characters: which are met, and which look hard to reach.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../../config.php');

use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\goal_report;

$id = required_param('id', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'vrroom');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/vrroom:viewreports', $context);
if (!conversation_manager::site_enabled()) {
    throw new moodle_exception('error:disabled', 'vrroomcharacter_ai');
}

$url = new moodle_url('/mod/vrroom/character/ai/goalreport.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
$title = get_string('goalreport', 'vrroomcharacter_ai');
$PAGE->set_title(format_string($cm->name) . ': ' . $title);
$PAGE->set_heading(format_string($course->fullname));

$groupid = goal_report::group($cm, true);
$records = goal_report::get((int)$cm->instance, $groupid);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
groups_print_activity_menu($cm, $url);
if ($records) {
    echo html_writer::tag('p', get_string('goalreport_intro', 'vrroomcharacter_ai', goal_report::MIN_STUDENTS));
    $table = new \vrroomcharacter_ai\output\goals_table($cm, $records, goal_report::characters((int)$cm->instance));
    $table->out();
    if ($alone = goal_report::alone_count((int)$cm->instance, $groupid)) {
        echo html_writer::tag('p', get_string('goalreport_alone', 'vrroomcharacter_ai', $alone));
    }
} else {
    echo $OUTPUT->notification(get_string('goalreport_empty', 'vrroomcharacter_ai'), 'info', false);
}
echo $OUTPUT->footer();
