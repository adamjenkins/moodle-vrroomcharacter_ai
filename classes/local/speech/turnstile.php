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

use vrroomcharacter_ai\local\rate_limiter;

/**
 * Lets only a few voices at a time to the speech server. It makes one after the other, so more would only wait there, each with
 * a process of the web server that waits with it: a class that talks would leave none for anybody else's page. Who finds it full
 * is told so at once, and the page asks again while the line stands (player-lazy); nobody queues for a line that is gone.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class turnstile {
    /** Voices asked for at once by the whole site: with fewer the speech server stands idle between two, more only wait in it. */
    const AT_ONCE = 4;

    /**
     * Makes a voice when there is room.
     *
     * @param callable $make fn(): mixed
     * @return mixed What it gives
     * @throws \moodle_exception error:speechbusy when there is none now
     */
    public static function pass(callable $make) {
        $locks = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_voice');
        $first = random_int(0, self::AT_ONCE - 1);
        for ($i = 0; $i < self::AT_ONCE; $i++) {
            if ($lock = $locks->get_lock('voice' . ($first + $i) % self::AT_ONCE, 0, server::NOW + 10)) {
                try {
                    return $make();
                } finally {
                    $lock->release();
                }
            }
        }
        throw self::busy();
    }

    /**
     * Not now. Being told so costs a student none of the calls they have a minute.
     *
     * @return \moodle_exception
     */
    public static function busy(): \moodle_exception {
        global $USER;
        rate_limiter::give_back('speak', (int)$USER->id);
        return new \moodle_exception('error:speechbusy', 'vrroomcharacter_ai');
    }
}
