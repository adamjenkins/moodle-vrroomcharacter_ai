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

namespace vrroomcharacter_ai\local\ai;

use core_ai\aiactions\generate_text;

/**
 * The room characters' way to Moodle's core AI: whether it can be used here, and one generate_text call.
 *
 * No AI placement is involved (as mod_talkwithai): the plugin calls the manager itself, after checking that a
 * provider offers generate_text, that the course allows AI tools and that the user accepted the AI policy
 * (lessons-moodle.md "Core AI": available, then policy, then process_action()). The manager comes from the DI
 * container, so tests replace it.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_client {
    /** @var int Seconds an AI call may take when the site sets none: under the viewer's 45 s. */
    const DEFAULT_TIMEOUT = 40;
    /** @var int The longest an admin may allow: a turn still has to reach the viewer within its 45 s. */
    const MAX_TIMEOUT = 44;

    /**
     * Whether the site, the course and the activity can give an AI character its words here (the user's policy aside).
     *
     * @param \context $context The activity's context
     * @return bool
     */
    public static function available(\context $context): bool {
        if (self::behat_stub()) {
            return true;
        }
        if (!class_exists(\core_ai\manager::class)) {
            return false;
        }
        try {
            $manager = \core\di::get(\core_ai\manager::class);
            return $manager->is_action_available(generate_text::class)
                && \core_ai\manager::is_ai_tools_enabled_in_course($context) && self::activity_allows($context);
        } catch (\Throwable $e) {
            debugging('vrroomcharacter_ai: core AI check failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * Whether the teacher has left core's AI tools on for the activity, the generating of text among them.
     *
     * @param \context $context
     * @return bool
     */
    private static function activity_allows(\context $context): bool {
        $record = $context->contextlevel == CONTEXT_MODULE
            ? \core_ai\manager::get_ai_fields_from_course_module((int)$context->instanceid) : null;
        if (!$record) {
            return true;
        }
        // Null: never chosen, and that means yes.
        $actions = json_decode((string)$record->enabledaiactions, true);
        return ($record->enableaitools === null || (int)$record->enableaitools !== 0)
            && (!is_array($actions) || !array_key_exists('generate_text', $actions) || !empty($actions['generate_text']));
    }

    /**
     * Whether the user has accepted the site's AI policy. Only reads it: core's user_policy_accepted() RECORDS an
     * acceptance (public/ai/classes/manager.php:342), so it must never be called on the student's behalf; the student
     * accepts in core's own policy dialogue (the AMD source shows it).
     *
     * @param int $userid
     * @param \context $context
     * @return bool
     */
    public static function policy_accepted(int $userid, \context $context): bool {
        return self::behat_stub() || \core_ai\manager::get_user_policy_status($userid);
    }

    /**
     * How long one AI call may take, in seconds (setting aitimeout).
     *
     * @return int
     */
    public static function timeout(): int {
        $seconds = (int)get_config('vrroomcharacter_ai', 'aitimeout');
        return $seconds > 0 ? min($seconds, self::MAX_TIMEOUT) : self::DEFAULT_TIMEOUT;
    }

    /**
     * Asks the AI for text.
     *
     * @param string $prompt
     * @param \context $context The activity's context
     * @param int $userid The user the call is made for
     * @param int $seconds How long it may take; 0 for the site's limit
     * @return string The generated text
     * @throws \moodle_exception error:aifailed when the provider fails or throws; error:aiunavailable when the AI has been
     *     switched off meanwhile, or the user has not accepted the AI policy
     */
    public static function generate(string $prompt, \context $context, int $userid, int $seconds = 0): string {
        if (self::behat_stub()) {
            return self::stub_reply($prompt);
        }
        // Checked for every line, not only when a talk begins: core's manager asks for neither.
        if (!self::available($context) || !self::policy_accepted($userid, $context)) {
            throw new \moodle_exception('error:aiunavailable', 'vrroomcharacter_ai');
        }
        // Core's providers take their HTTP client from the DI container when they send (Ollama:
        // ai/provider/ollama/classes/abstract_processor.php query_ai_api()), and core_ai has no time limit of its own:
        // for this call only, they get a client that gives up before the viewer does, with the site client's handlers.
        $site = \core\di::get(\core\http_client::class);
        \core\di::set(
            \core\http_client::class,
            new \core\http_client(['timeout' => $seconds ?: self::timeout(), 'handler' => $site->getConfig('handler')])
        );
        try {
            $manager = \core\di::get(\core_ai\manager::class);
            $response = $manager->process_action(new generate_text(
                contextid: $context->id,
                userid: $userid,
                prompttext: $prompt
            ));
        } catch (\Exception $e) {
            // A blocked request can throw \InvalidArgumentException from core's error factory (lessons-moodle.md).
            debugging('vrroomcharacter_ai: AI call failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            throw new \moodle_exception('error:aifailed', 'vrroomcharacter_ai');
        } finally {
            \core\di::set(\core\http_client::class, $site);
        }
        if (!$response->get_success()) {
            throw new \moodle_exception('error:aifailed', 'vrroomcharacter_ai');
        }
        return (string)($response->get_response_data()['generatedcontent'] ?? '');
    }

    /**
     * Whether the Behat stub stands in for the AI: only on a Behat test site, and only when a scenario switched it on
     * (config vrroomcharacter_ai/behatstub).
     *
     * @return bool
     */
    public static function behat_stub(): bool {
        return defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING
            && !empty(get_config('vrroomcharacter_ai', 'behatstub'));
    }

    /**
     * The Behat stub's reply: a fixed line that counts every turn as progress and a real attempt, or no progress
     * when the student's latest line contains "nonsense".
     *
     * @param string $prompt
     * @return string JSON
     */
    private static function stub_reply(string $prompt): string {
        $nonsense = (bool)preg_match('/Student[^:\n]*:[^\n]*nonsense[^\n]*\n+--- END OF TRANSCRIPT/i', $prompt);
        return json_encode([
            'reply' => $nonsense ? 'Sorry, I did not follow that.' : 'Thank you, that helps.',
            'mood' => $nonsense ? 'thinking' : 'happy',
            'gesture' => $nonsense ? 'shrug' : 'nod',
            'progress' => $nonsense ? 0 : 1,
            'attempt' => !$nonsense,
        ]);
    }
}
