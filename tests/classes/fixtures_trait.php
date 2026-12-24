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

use mod_vrroom\local\instance_manager;

/**
 * Shared test helpers: a VR room with an AI character, and a fake core AI manager (adapted from mod_talkwithai's
 * fake_ai_manager_trait).
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait fixtures_trait {
    /** @var string[] The prompts the fake AI was sent. */
    protected array $prompts = [];
    /** @var string The officer's persona. */
    protected static string $persona = 'You are Sam, an airport security officer. You are polite but firm and follow the rules.';
    /** @var string The officer's goal. */
    protected static string $goal = 'The traveller puts the laptop and liquids in the tray and walks through the scanner.';

    /**
     * An AI character (with a scripted fallback ending in "goal").
     *
     * @param array $ai The ai card
     * @param array $extra Other keys
     * @return array
     */
    protected static function ai_character(array $ai = [], array $extra = []): array {
        return $extra + [
            'id' => 'c-officer',
            'name' => 'Security officer',
            'place' => ['position' => [1, 0, 2], 'yaw' => 0],
            'persona' => self::$persona,
            'goal' => self::$goal,
            'ai' => $ai + ['enabled' => true, 'steps' => 2],
            'dialogue' => [
                'start' => 'hello',
                'lines' => [
                    'hello' => ['text' => 'Laptops out, please.', 'replies' => [
                        ['text' => 'Here it is.', 'end' => 'goal'],
                    ]],
                ],
            ],
        ];
    }

    /**
     * A course, a VR room whose first scene holds the characters (an AI officer and a scripted cook by default), an
     * objective met by the officer's goal ending, an enrolled student who accepted the AI policy, and a teacher.
     *
     * @param array[]|null $characters
     * @return \stdClass course, vrroom, cm, context, student, teacher
     */
    protected function setup_room(?array $characters = null): \stdClass {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['summary' => '']);
        $module = $generator->create_module('vrroom', [
            'course' => $course->id,
            'stations' => [
                ['title' => 'Vase', 'text' => '<p>Vase</p>', 'questionbankentryid' => 0, 'required' => 1, 'points' => 1,
                    'mediatype' => 'none'],
            ],
        ]);
        $characters = $characters ?? [
            self::ai_character(),
            ['id' => 'c-cook', 'name' => 'Cook', 'place' => ['position' => [3, 0, 2], 'yaw' => 0],
                'dialogue' => ['start' => 'a', 'lines' => ['a' => ['text' => 'Hungry?']]]],
        ];
        $row = $DB->get_record('vrroom_scenes', ['vrroomid' => $module->id], '*', IGNORE_MULTIPLE);
        $scene = json_decode($row->scenejson, true);
        $scene['characters'] = $characters;
        $DB->set_field('vrroom_scenes', 'scenejson', json_encode($scene), ['id' => $row->id]);
        $graph = instance_manager::get_graph((int)$module->id);
        $graph['objectives'][] = ['id' => 'talk', 'type' => 'interact', 'title' => 'Get through security',
            'target' => 'c-officer-goal', 'points' => 1];
        $DB->set_field('vrroom', 'graphjson', json_encode($graph), ['id' => $module->id]);
        $DB->set_field('vrroom_graphs', 'graphjson', json_encode($graph), ['vrroomid' => $module->id]);
        $cm = get_fast_modinfo($course)->get_cm($module->cmid);
        $context = \context_module::instance($cm->id);
        $student = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        \core_ai\manager::user_policy_accepted((int)$student->id, $context->id);
        \core_ai\manager::user_policy_accepted((int)$teacher->id, $context->id);
        \mod_vrroom\local\character\host::set_brains_for_testing(['ai' => new brain()]);
        return (object)[
            'course' => $course,
            'vrroom' => $DB->get_record('vrroom', ['id' => $module->id], '*', MUST_EXIST),
            'cm' => $cm,
            'context' => $context,
            'student' => $student,
            'teacher' => $teacher,
        ];
    }

    /**
     * The student's attempt in progress.
     *
     * @param \stdClass $fx
     * @param \stdClass|null $user
     * @return \stdClass
     */
    protected function attempt(\stdClass $fx, ?\stdClass $user = null): \stdClass {
        [$attempt] = \mod_vrroom\local\attempt\attempt_manager::start_or_resume(
            $fx->cm,
            $fx->vrroom,
            (int)($user ?? $fx->student)->id
        );
        return $attempt;
    }

    /**
     * Puts a fake core AI manager in the DI container: generate_text is available, and each call returns the next
     * of $replies (arrays are JSON-encoded; the last is repeated). The prompts sent are collected in $this->prompts.
     *
     * @param array $replies
     * @return void
     */
    protected function fake_ai(array $replies): void {
        $this->prompts = [];
        $prompts = &$this->prompts;
        $replies = array_map(fn($r) => is_array($r) ? json_encode($r) : $r, $replies);
        \core\di::set(\core_ai\manager::class, new class ($replies, $prompts) extends \core_ai\manager {
            /** @var string[] */
            private array $replies;
            /** @var array */
            private array $prompts;

            /**
             * Constructor (none of the parent's dependencies).
             *
             * @param string[] $replies
             * @param array $prompts Receives the prompts, by reference
             */
            public function __construct(array $replies, array &$prompts) {
                $this->replies = $replies;
                $this->prompts = &$prompts;
            }

            #[\Override]
            public function is_action_available(string $actionclass): bool {
                return true;
            }

            #[\Override]
            public function process_action(\core_ai\aiactions\base $action): \core_ai\aiactions\responses\response_base {
                $this->prompts[] = $action->get_configuration('prompttext');
                $text = $this->replies[count($this->prompts) - 1] ?? end($this->replies);
                $response = new \core_ai\aiactions\responses\response_generate_text(success: true);
                $response->set_response_data(['generatedcontent' => $text]);
                return $response;
            }
        });
    }

    /**
     * Puts a fake core AI manager in the DI container whose generate_text is available but always fails.
     *
     * @return void
     */
    protected function failing_ai(): void {
        \core\di::set(\core_ai\manager::class, new class extends \core_ai\manager {
            /**
             * Constructor (none of the parent's dependencies).
             */
            public function __construct() {
            }

            #[\Override]
            public function is_action_available(string $actionclass): bool {
                return true;
            }

            #[\Override]
            public function process_action(\core_ai\aiactions\base $action): \core_ai\aiactions\responses\response_base {
                throw new \InvalidArgumentException('blocked');
            }
        });
    }

    /**
     * An AI reply.
     *
     * @param int $progress
     * @param bool $attempt
     * @param string $reply
     * @return array
     */
    protected static function reply(int $progress, bool $attempt = true, string $reply = 'Thank you.'): array {
        return ['reply' => $reply, 'mood' => 'happy', 'gesture' => 'nod', 'progress' => $progress, 'attempt' => $attempt];
    }

    /**
     * A recording as the browsers make them, with this many packets of 60 ms.
     *
     * @param string $type webm, ogg or mp4
     * @param int $packets
     * @param int $rate Samples a second an MP4 gives
     * @return string
     */
    protected static function sound(string $type, int $packets, int $rate = 48000): string {
        // Opus, 60 ms in one frame: configuration 3, mono, code 0.
        $packet = chr(3 << 3) . 'abc';
        if ($type === 'ogg') {
            $page = fn(array $parts) => 'OggS' . str_repeat("\0", 22) . chr(count($parts))
                . implode('', array_map(fn($part) => chr(strlen($part)), $parts)) . implode('', $parts);
            $sound = $page(['OpusHead' . str_repeat("\0", 11)]) . $page(['OpusTags' . str_repeat("\0", 8)]);
            foreach (array_chunk(array_fill(0, $packets, $packet), 50) as $parts) {
                $sound .= $page($parts);
            }
            return $sound;
        }
        if ($type === 'mp4') {
            // Frames of 1024 samples: some listed at the front, the others in a piece.
            $box = fn(string $name, string $body) => pack('N', strlen($body) + 8) . $name . $body;
            $front = fn(int $count) => $box('moov', $box('trak', $box('mdia', $box('minf', $box(
                'stbl',
                $box('stsd', pack('NNN', 0, 1, 36) . 'mp4a' . str_repeat("\0", 24) . pack('nn', $rate, 0))
                    . $box('stsz', pack('NNN', 0, 4, $count))
            )))));
            return $box('ftyp', 'iso5') . $front(1) . $box('moof', $box('traf', $box('trun', pack('NN', 0, $packets - 1))))
                . $box('mdat', str_repeat('abcd', $packets));
        }
        // A live WebM: its Segment and Cluster give no size.
        $element = fn(string $id, string $body) => hex2bin($id) . pack('N', 0x10000000 | strlen($body)) . $body;
        return $element('1a45dfa3', 'webm') . hex2bin('1853806701ffffffffffffff')
            . $element('1654ae6b', $element('ae', $element('86', 'A_OPUS'))) . hex2bin('1f43b67501ffffffffffffff')
            . str_repeat($element('a3', "\x81\0\0\x80" . $packet), $packets);
    }
}
