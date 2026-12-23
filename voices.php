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
 * The voices of a room's script: how many of its lines are ready to be heard at once, and a button that has the others made.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../../config.php');

use vrroomcharacter_ai\local\speech\script;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\store;

$id = required_param('id', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'vrroom');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/vrroom:manage', $context);
if (!server::reads_script()) {
    throw new moodle_exception('error:disabled', 'vrroomcharacter_ai');
}

$url = new moodle_url('/mod/vrroom/character/ai/voices.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
$title = get_string('voices', 'vrroomcharacter_ai');
$PAGE->set_title(format_string($cm->name) . ': ' . $title);
$PAGE->set_heading(format_string($course->fullname));

if (optional_param('make', false, PARAM_BOOL) && confirm_sesskey()) {
    \vrroomcharacter_ai\task\make_voices::queue((int)$cm->instance);
    redirect($url, get_string('voices_queued', 'vrroomcharacter_ai'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$sounds = array_keys(script::sounds((int)$cm->instance, $context));
$ready = count(store::ready($sounds));

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string('voices_ready', 'vrroomcharacter_ai', ['ready' => $ready, 'all' => count($sounds)]));
if ($ready < count($sounds)) {
    if (store::has_space()) {
        echo $OUTPUT->single_button(new moodle_url($url, ['make' => 1]), get_string('voices_make', 'vrroomcharacter_ai'), 'post');
    } else {
        echo $OUTPUT->notification(get_string('voices_nospace', 'vrroomcharacter_ai'), 'info', false);
    }
}
echo $OUTPUT->footer();
