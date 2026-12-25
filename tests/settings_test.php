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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

/**
 * Tests of the plugin's settings page.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\local\speech\listening_setting::class)]
final class settings_test extends \advanced_testcase {
    /**
     * Bug: with a speech server and a speech model, but no speech recognition model, nothing on the settings page said that the
     * server does not listen. A warning says so at that setting, and only then.
     *
     * @return void
     */
    public function test_a_server_that_only_speaks_is_pointed_out(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $shown = function (string $url, string $speaks, string $listens): string {
            set_config('speechurl', $url, 'vrroomcharacter_ai');
            set_config('ttsmodel', $speaks, 'vrroomcharacter_ai');
            set_config('sttmodel', $listens, 'vrroomcharacter_ai');
            $html = '';
            foreach (admin_get_root(true)->locate('vrroomcharacter_ai')->settings as $setting) {
                $one = $setting->output_html($setting->get_setting());
                if ($setting->name === 'sttmodel') {
                    $html = $one;
                } else {
                    $this->assertStringNotContainsString('The speech server does not listen.', $one, $setting->name);
                }
            }
            $this->assertStringContainsString('/audio/transcriptions', $html);
            return $html;
        };
        $server = 'http://speech.example.org/v1';
        $warned = $shown($server, 'kokoro', '');
        $this->assertStringContainsString('own speech recognition is used', $warned);

        // Without the browser's speech nobody listens.
        set_config('browserspeech', 0, 'vrroomcharacter_ai');
        $warned = $shown($server, 'kokoro', ' ');
        $this->assertStringContainsString('cannot use the microphone', $warned);

        foreach ([['', '', ''], [$server, 'kokoro', 'whisper-1'], [$server, '', ''], ['', 'kokoro', '']] as $case) {
            $this->assertStringNotContainsString('The speech server does not listen.', $shown(...$case), json_encode($case));
        }
    }
}
