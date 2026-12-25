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

namespace vrroomcharacter_ai\local\speech;

/**
 * The speech recognition model on the settings page. Left empty while the server speaks, it is easily overlooked: characters
 * have the server's voices, and nothing shows that the server hears nobody. Then a warning stands at the setting.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class listening_setting extends \admin_setting_configtext {
    #[\Override]
    public function output_html($data, $query = '') {
        global $OUTPUT;
        if (!server::can_speak() || server::can_listen()) {
            return parent::output_html($data, $query);
        }
        $browser = !empty(get_config('vrroomcharacter_ai', 'browserspeech'));
        $words = get_string($browser ? 'sttmodel_browser' : 'sttmodel_nobody', 'vrroomcharacter_ai');
        $description = $this->description;
        $warning = $OUTPUT->notification($words, \core\output\notification::NOTIFY_WARNING, false);
        $this->description = $warning . "\n\n" . $description;
        $html = parent::output_html($data, $query);
        $this->description = $description;
        return $html;
    }
}
