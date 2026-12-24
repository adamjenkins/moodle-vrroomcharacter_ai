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
 * The teacher's view of a VR room's AI conversations: the list (sortable), and one conversation's transcript.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../../config.php');

use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\goal_report;

$id = required_param('id', PARAM_INT);
$convid = optional_param('conv', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'vrroom');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/vrroom:viewreports', $context);
if (!conversation_manager::site_enabled()) {
    throw new moodle_exception('error:disabled', 'vrroomcharacter_ai');
}

$url = new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]);
if ($convid) {
    $url->param('conv', $convid);
}
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
$title = get_string('conversations', 'vrroomcharacter_ai');
$PAGE->set_title(format_string($cm->name) . ': ' . $title);
$PAGE->set_heading(format_string($course->fullname));

// Which group the page is limited to (separate groups without access to all: the teacher's own group).
$groupid = goal_report::group($cm, true);

// Character names by id, from the activity's scenes.
$names = [];
foreach (goal_report::characters((int)$cm->instance) as $characterid => $character) {
    $names[$characterid] = format_string((string)($character['name'] ?? ''), true, ['context' => $context]);
}

if ($convid) {
    // One conversation, bound to this activity (and the group the teacher may see).
    $conv = $DB->get_record('vrroomcharacter_ai_conv', ['id' => $convid, 'vrroomid' => $cm->instance], '*', MUST_EXIST);
    if ($groupid !== null && !groups_is_member($groupid, $conv->userid)) {
        throw new moodle_exception('error:noconversation', 'vrroomcharacter_ai');
    }
    $user = core_user::get_user($conv->userid, '*', MUST_EXIST);
    $PAGE->navbar->add($title, new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]));

    echo $OUTPUT->header();
    // The goals of this talk, over all its conversations in the attempt.
    $goals = goal_report::of_conversation($conv);
    $table = $goals ? (new \vrroomcharacter_ai\output\talk_goals_table($url, $goals))->html() : '';
    $name = $names[$conv->characterid] ?? s($conv->characterid);
    $transcript = new \vrroomcharacter_ai\output\transcript($conv, $user, $name, $table);
    echo $OUTPUT->render_from_template('vrroomcharacter_ai/transcript', $transcript->export_for_template($OUTPUT));
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
groups_print_activity_menu($cm, new moodle_url('/mod/vrroom/character/ai/transcripts.php', ['id' => $cm->id]));
$table = new \vrroomcharacter_ai\output\conversations_table($cm, $names, $groupid);
$table->out(50, true);
echo $OUTPUT->footer();
