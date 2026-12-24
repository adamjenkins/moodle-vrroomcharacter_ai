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
 * Version information for VR Room Character AI.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'vrroomcharacter_ai';
$plugin->version = 2026122501;
$plugin->release = '0.1.1';
$plugin->maturity = MATURITY_BETA;
// Moodle 5.3.0 (the v5.3.0 tag's public/version.php: 2026100500.00). Moodle 5.3 only, as mod_vrroom.
$plugin->requires = 2026100500;
$plugin->supported = [503, 503];
// Needs mod_vrroom with the vrroomcharacter sub-plugin type and all of its character host that this plugin asks: the
// activity's settings Characters and Hint, the student's story and tasks, places, counted strategies and the lines that lead
// to a goal (2026122402, which is 0.2.9).
$plugin->dependencies = ['mod_vrroom' => 2026122402];
