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
    /** The shortest window, in seconds: over its limit the user only has to wait a moment. */
    const WINDOW = MINSECS;

    /** The services with their setting, and the default limits: calls in so many seconds. */
    const SERVICES = [
        'talk' => ['ratetalk', [MINSECS => 20, HOURSECS => 300, DAYSECS => 1000]],
        'speak' => ['ratespeech', [MINSECS => 60, HOURSECS => 900, DAYSECS => 3000]],
        'transcribe' => ['ratespeech', [MINSECS => 60, HOURSECS => 900, DAYSECS => 3000]],
    ];

    /** What the name of each window's setting ends in. */
    const SETTINGS = [MINSECS => '', HOURSECS => 'hour', DAYSECS => 'day'];

    /** Seconds to wait for another call of the same user to be counted. */
    const TURN = 5;

    /**
     * Records one call, or says that the user has used up a budget.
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
     * Whether the user has used up the budget of the hour or the day: waiting a moment does not help.
     *
     * @param string $service A key of SERVICES
     * @param int $userid
     * @param int|null $now The current time, for tests
     * @return bool
     */
    public static function used_up(string $service, int $userid, ?int $now = null): bool {
        $stamps = \cache::make('vrroomcharacter_ai', 'rate')->get($service . '_' . $userid);
        $limits = array_diff_key(self::limits($service), [self::WINDOW => 0]);
        return is_array($stamps) && self::is_over($stamps, $limits, $now ?? time());
    }

    /**
     * The limits of a service that the site has not switched off.
     *
     * @param string $service A key of SERVICES
     * @return int[] Seconds => most calls
     */
    private static function limits(string $service): array {
        if (!isset(self::SERVICES[$service])) {
            throw new \coding_exception('Unknown service ' . $service);
        }
        [$setting, $limits] = self::SERVICES[$service];
        foreach ($limits as $window => $default) {
            $limit = get_config('vrroomcharacter_ai', $setting . self::SETTINGS[$window]);
            $limits[$window] = $limit === false ? $default : (int)$limit;
        }
        return array_filter($limits, fn($limit) => $limit > 0);
    }

    /**
     * Whether one of the budgets is used up.
     *
     * @param int[] $stamps When the calls were
     * @param int[] $limits Seconds => most calls
     * @param int $now
     * @return bool
     */
    private static function is_over(array $stamps, array $limits, int $now): bool {
        foreach ($limits as $window => $limit) {
            if (count(array_filter($stamps, fn($stamp) => (int)$stamp > $now - $window)) >= $limit) {
                return true;
            }
        }
        return false;
    }

    /**
     * Records one call, or refuses it when the user has used up a budget: of the minute, the hour or the day.
     *
     * @param string $service A key of SERVICES
     * @param int $userid
     * @param int|null $now The current time, for tests
     * @throws \moodle_exception error:ratelimit when the limit is reached
     */
    public static function check(string $service, int $userid, ?int $now = null): void {
        $limits = self::limits($service);
        if (!$limits) {
            return;
        }
        $now = $now ?? time();
        $key = $service . '_' . $userid;
        // Counted and recorded one after the other: calls sent at once would all pass the count.
        $lock = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_rate')->get_lock($key, self::TURN);
        if (!$lock) {
            throw new \moodle_exception('error:ratelimit', 'vrroomcharacter_ai');
        }
        try {
            $cache = \cache::make('vrroomcharacter_ai', 'rate');
            $stamps = $cache->get($key);
            $stamps = array_values(array_filter(
                is_array($stamps) ? $stamps : [],
                fn($stamp) => (int)$stamp > $now - max(array_keys($limits))
            ));
            if (self::is_over($stamps, $limits, $now)) {
                throw new \moodle_exception('error:ratelimit', 'vrroomcharacter_ai');
            }
            $stamps[] = $now;
            $cache->set($key, $stamps);
        } finally {
            $lock->release();
        }
    }

    /**
     * Takes back the last call recorded: it was not served.
     *
     * @param string $service A key of SERVICES
     * @param int $userid
     */
    public static function give_back(string $service, int $userid): void {
        $key = $service . '_' . $userid;
        $lock = \core\lock\lock_config::get_lock_factory('vrroomcharacter_ai_rate')->get_lock($key, self::TURN);
        if (!$lock) {
            // One call too many on the count is better than one lost from it.
            return;
        }
        try {
            $cache = \cache::make('vrroomcharacter_ai', 'rate');
            $stamps = $cache->get($key);
            if (is_array($stamps) && $stamps) {
                array_pop($stamps);
                $cache->set($key, $stamps);
            }
        } finally {
            $lock->release();
        }
    }
}
