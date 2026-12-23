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

namespace vrroomcharacter_ai\local;

/**
 * Per-user limits on calls to the AI and the speech server (adapted from mod_talkwithai's speech rate_limiter).
 *
 * Each user gets a sliding one-minute budget per service, set by the administrator; 0 switches a limit off. The counts
 * live in an application cache keyed on the user id, so they hold across sessions and browsers.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rate_limiter {
    /** Length of the sliding window, in seconds. */
    const WINDOW = 60;

    /** The services with their setting and default limit per minute. */
    const SERVICES = [
        'talk' => ['ratetalk', 20],
        'speak' => ['ratespeech', 60],
        'transcribe' => ['ratespeech', 60],
    ];

    /**
     * Records one call, or says that the user has used up the window's budget.
     *
     * @param string $service A key of SERVICES
     * @param int $userid
     * @return bool
     */
    public static function allows(string $service, int $userid): bool {
        try {
            self::check($service, $userid);
            return true;
        } catch (\moodle_exception $e) {
            return false;
        }
    }

    /**
     * Records one call, or refuses it when the user has used up the window's budget.
     *
     * @param string $service A key of SERVICES
     * @param int $userid
     * @param int|null $now The current time, for tests
     * @throws \moodle_exception error:ratelimit when the limit is reached
     */
    public static function check(string $service, int $userid, ?int $now = null): void {
        if (!isset(self::SERVICES[$service])) {
            throw new \coding_exception('Unknown service ' . $service);
        }
        [$setting, $default] = self::SERVICES[$service];
        $limit = get_config('vrroomcharacter_ai', $setting);
        $limit = $limit === false ? $default : (int)$limit;
        if ($limit <= 0) {
            return;
        }
        $now = $now ?? time();
        $cache = \cache::make('vrroomcharacter_ai', 'rate');
        $key = $service . '_' . $userid;
        $stamps = $cache->get($key);
        $stamps = array_values(array_filter(is_array($stamps) ? $stamps : [], fn($t) => (int)$t > $now - self::WINDOW));
        if (count($stamps) >= $limit) {
            throw new \moodle_exception('error:ratelimit', 'vrroomcharacter_ai');
        }
        $stamps[] = $now;
        $cache->set($key, $stamps);
    }

    /**
     * Takes back the last call recorded: it was not served.
     *
     * @param string $service A key of SERVICES
     * @param int $userid
     */
    public static function give_back(string $service, int $userid): void {
        $cache = \cache::make('vrroomcharacter_ai', 'rate');
        $stamps = $cache->get($service . '_' . $userid);
        if (is_array($stamps) && $stamps) {
            array_pop($stamps);
            $cache->set($service . '_' . $userid, $stamps);
        }
    }
}
