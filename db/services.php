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
 * Web services of VR Room Character AI.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'vrroomcharacter_ai_start' => [
        'classname' => \vrroomcharacter_ai\external\start::class,
        'description' => 'Start a conversation with an AI character of a VR room: returns its id and the opening line.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
    'vrroomcharacter_ai_say' => [
        'classname' => \vrroomcharacter_ai\external\say::class,
        'description' => 'Say something to an AI character and get its reply, with the progress towards its goal.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
    'vrroomcharacter_ai_bring' => [
        'classname' => \vrroomcharacter_ai\external\bring::class,
        'description' => 'An AI character goes on by itself: the student pressed Hint, or has been silent for a while.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
    'vrroomcharacter_ai_repair' => [
        'classname' => \vrroomcharacter_ai\external\repair::class,
        'description' => 'Ask an AI character to say again a line the student saw a glitch in front of; no call to the AI.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
    'vrroomcharacter_ai_speak' => [
        'classname' => \vrroomcharacter_ai\external\speak::class,
        'description' => 'Speak one part of an AI character\'s latest line with the site\'s speech server.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
    'vrroomcharacter_ai_read' => [
        'classname' => \vrroomcharacter_ai\external\read::class,
        'description' => 'Read one part of a line of a character\'s script aloud with the site\'s speech server.',
        'type' => 'read',
        'ajax' => true,
        'readonlysession' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
    'vrroomcharacter_ai_transcribe' => [
        'classname' => \vrroomcharacter_ai\external\transcribe::class,
        'description' => 'Turn a student\'s recorded words to an AI character into text with the site\'s speech server.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/vrroom:view, mod/vrroom:attempt',
    ],
];
