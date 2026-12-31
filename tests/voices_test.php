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

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use vrroomcharacter_ai\local\conversation_manager;
use vrroomcharacter_ai\local\speech\script;
use vrroomcharacter_ai\local\speech\pitch;
use vrroomcharacter_ai\local\speech\server;
use vrroomcharacter_ai\local\speech\store;
use vrroomcharacter_ai\local\speech\wav;
use vrroomcharacter_ai\task\clean_voices;
use vrroomcharacter_ai\task\make_voices;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Voices made in advance: which sounds a room needs, the task that makes them, the space they may take, and their end.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(script::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(store::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(wav::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(server::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(pitch::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(make_voices::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(clean_voices::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
final class voices_test extends \advanced_testcase {
    use fixtures_trait;

    /** @var array Requests the speech server received. */
    private array $requests = [];

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * A room whose cook says two lines, one of them wrong at first, and calls out a third; and a speech server.
     *
     * @return \stdClass As setup_room()
     */
    private function setup_voices(): \stdClass {
        global $DB;
        $fx = $this->setup_room([['id' => 'c-cook', 'name' => 'Cook', 'place' => ['position' => [1, 0, 2], 'yaw' => 0],
            'ai' => ['enabled' => false, 'voice' => 'male-french', 'voiceage' => 'old'],
            'dialogue' => ['start' => 'a', 'lines' => [
                'a' => ['text' => 'Hungry?', 'glitch' => ['kind' => 'language', 'text' => 'Hunger?', 'lang' => 'de'], 'replies' => [
                    ['text' => 'Yes.', 'next' => 'b'], ['text' => 'No.', 'end' => 'goal']]],
                'b' => ['text' => 'Eat! — BANG — Eat!', 'replies' => []],
                'c' => ['text' => 'It is {time:now}.', 'replies' => []],
            ]]]]);
        $graph = \mod_vrroom\local\instance_manager::get_graph((int)$fx->vrroom->id);
        $graph['rules'] = [['id' => 'r', 'on' => ['on' => 'start'], 'actions' => [
            ['do' => 'say', 'text' => 'It smells good here.'], ['do' => 'say', 'character' => 'c-cook', 'text' => 'Come in!']]]];
        $DB->set_field('vrroom_graphs', 'graphjson', json_encode($graph), ['vrroomid' => $fx->vrroom->id]);
        $this->requests = [];
        $sound = fn() => new Response(200, ['Content-Type' => 'audio/wav'], self::sound([0, 1000, -1000, 32767]));
        $stack = HandlerStack::create(new MockHandler(array_map($sound, range(1, 20))));
        $stack->push(Middleware::history($this->requests));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
        set_config('speechurl', 'http://ollama.example.org:11434', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'lfm3-audio', 'vrroomcharacter_ai');
        set_config('readscript', 1, 'vrroomcharacter_ai');
        return $fx;
    }

    /**
     * A 16-bit WAV.
     *
     * @param int[] $samples
     * @return string
     */
    private static function sound(array $samples): string {
        $data = pack('v*', ...array_map(fn($sample) => $sample & 0xFFFF, $samples));
        return 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($data)) . $data;
    }

    /**
     * A sound of any length from the speech server is measured by its start: the memory does not grow with it.
     */
    public function test_pitch_of_a_long_sound(): void {
        $wave = [];
        for ($i = 0; $i < 24000; $i++) {
            $wave[] = (int)round(9000 * sin(2 * M_PI * 200 * $i / 24000));
        }
        $second = substr(self::sound($wave), 44);
        $long = substr(self::sound($wave), 0, 44) . str_repeat($second, 120);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->assertEqualsWithDelta(200, pitch::of($long), 10);
        $this->assertLessThan(20 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertNull(pitch::of(substr($long, 0, 60)));
    }

    /**
     * What the speech server was asked for, "voice: words".
     *
     * @return string[]
     */
    private function asked(): array {
        return array_map(function ($request) {
            $sent = json_decode((string)$request['request']->getBody(), true);
            return $sent['voice'] . ': ' . $sent['input'];
        }, $this->requests);
    }

    /**
     * Runs the tasks waiting for a room's voices.
     *
     * @return void
     */
    private function run_waiting(): void {
        $this->expectOutputRegex('/made|deleted|^$/');
        $this->runAdhocTasks(make_voices::class);
    }

    /**
     * Saved, a room gets the voice of everything its characters say, each once; saved again, only what is new. No room has a
     * line any more: a day later it is deleted, and no other.
     *
     * @return void
     */
    public function test_made_when_saved_and_deleted_when_gone(): void {
        global $DB;
        $fx = $this->setup_voices();
        $event = fn() => \mod_vrroom\event\scene_updated::create(['context' => $fx->context, 'objectid' => $fx->vrroom->id,
            'other' => ['scenecount' => 1]]);
        $event()->trigger();
        $event()->trigger();
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(make_voices::class));
        $this->run_waiting();
        $said = ['male-french: Hungry?', 'male-german: Hunger?', 'male-french: Eat!', 'male-french: Come in!'];
        $this->assertEqualsCanonicalizing($said, $this->asked());
        $keys = array_keys(script::sounds((int)$fx->vrroom->id, $fx->context));
        $this->assertCount(4, $keys);
        $this->assertEqualsCanonicalizing($keys, store::ready($keys));

        $row = $DB->get_record('vrroom_scenes', ['vrroomid' => $fx->vrroom->id], '*', IGNORE_MULTIPLE);
        $DB->set_field('vrroom_scenes', 'scenejson', str_replace('Hungry?', 'Thirsty?', $row->scenejson), ['id' => $row->id]);
        make_voices::queue((int)$fx->vrroom->id);
        $this->run_waiting();
        $this->assertSame('male-french: Thirsty?', $this->asked()[4]);
        $this->assertCount(5, $this->requests);
        (new clean_voices())->execute();
        $this->assertCount(4, store::ready($keys), 'made today: another save may still want it');
        $DB->set_field('files', 'timecreated', time() - 2 * DAYSECS, store::AREA);
        (new clean_voices())->execute();
        $this->assertCount(3, store::ready($keys));
        $this->assertSame(4, $DB->count_records_select('files', "component = 'vrroomcharacter_ai' AND filename <> '.'"));
    }

    /**
     * Bug: a talk whose time was still to come (an altered backup) held the voices back for ever.
     *
     * @return void
     */
    public function test_a_talk_to_come_holds_nothing_back(): void {
        global $DB;
        $fx = $this->setup_voices();
        $DB->insert_record(conversation_manager::CONVS, ['vrroomid' => $fx->vrroom->id, 'attemptid' => 1,
            'userid' => $fx->student->id, 'characterid' => 'c-cook', 'timecreated' => time(), 'timemodified' => 9999999999]);
        make_voices::queue((int)$fx->vrroom->id);
        $this->run_waiting();
        $this->assertCount(4, $this->requests);
    }

    /**
     * The task gives way to somebody who talks with an AI character, and tries again; it stops where the space ends, and a line
     * said then is made and kept in the cache directory.
     *
     * @return void
     */
    public function test_holds_back_and_stops(): void {
        global $DB;
        $fx = $this->setup_voices();
        $conv = $DB->insert_record(conversation_manager::CONVS, ['vrroomid' => $fx->vrroom->id, 'attemptid' => 1,
            'userid' => $fx->student->id, 'characterid' => 'c-cook', 'timecreated' => time(), 'timemodified' => time()]);
        make_voices::queue((int)$fx->vrroom->id);
        $task = \core\task\manager::get_next_adhoc_task(time());
        $this->expectOutputRegex('/the others later.*the others later.*no space for more/s');
        $task->execute();
        \core\task\manager::adhoc_task_complete($task);
        $this->assertSame([], $this->requests);
        $waiting = array_values(\core\task\manager::get_adhoc_tasks(make_voices::class));
        $this->assertCount(1, $waiting);
        $this->assertGreaterThan(time() + 30, $waiting[0]->get_next_run_time());

        $DB->set_field(conversation_manager::CONVS, 'timemodified', time() - 600, ['id' => $conv]);
        // So it does while somebody's page waits for a voice; and only one such task runs at a time.
        store::speak('Come here!', 'male-french');
        $this->assertCount(1, $this->requests);
        $waiting[0]->execute();
        $this->assertCount(1, $this->requests);
        $this->assertSame(1, $waiting[0]->get_concurrency_limit());
        \cache::make('vrroomcharacter_ai', 'rate')->purge();
        $this->requests = [];
        set_config('speechspace', 0, 'vrroomcharacter_ai');
        $size = store::size();
        $waiting[0]->execute();
        $this->assertSame([], $this->requests);
        $first = store::speak('Come in!', 'male-french', 0.94);
        $this->assertEquals($first, store::speak('Come in!', 'male-french', 0.94));
        $this->assertCount(1, $this->requests);
        $this->assertSame($size, store::size());
        // Switched off, nothing is queued.
        set_config('readscript', 0, 'vrroomcharacter_ai');
        $before = count(\core\task\manager::get_adhoc_tasks(make_voices::class));
        \mod_vrroom\event\graph_updated::create(['context' => $fx->context, 'objectid' => $fx->vrroom->id,
            'other' => ['version' => 2, 'vrroomid' => (int)$fx->vrroom->id]])->trigger();
        $this->assertCount($before, \core\task\manager::get_adhoc_tasks(make_voices::class));
    }

    /**
     * Bug: a person who speaks two languages said both with one voice, and an English voice read Japanese as Chinese. Words in
     * the writing of another language are said by the same person's voice for it; a name in an English line changes nothing.
     *
     * @return void
     */
    public function test_a_voice_for_each_language(): void {
        $fx = $this->setup_room([['id' => 'c-guide', 'name' => 'Guide', 'place' => ['position' => [1, 0, 2], 'yaw' => 0],
            'ai' => ['enabled' => false, 'voice' => 'female-british-english'],
            'dialogue' => ['start' => 'a', 'lines' => [
                'a' => ['text' => 'Hi! I am your guide around the campus today. こんにちは！今日はキャンパスをご案内します。', 'replies' => []],
                'b' => ['text' => '管理棟', 'replies' => []],
                'c' => ['text' => 'This is the Student Hall, 学生ホール.', 'replies' => []],
                'd' => ['text' => '안녕하세요.', 'replies' => []],
            ]]]]);
        $voices = array_column(script::sounds((int)$fx->vrroom->id, $fx->context), 'voice', 'text');
        $this->assertSame([
            'Hi! I am your guide around the campus today.' => 'female-british-english',
            'こんにちは！今日はキャンパスをご案内します。' => 'female-japanese',
            '管理棟' => 'female-japanese',
            'This is the Student Hall, 学生ホール.' => 'female-british-english',
            '안녕하세요.' => 'female-korean',
        ], $voices);
        $this->assertSame('female-japanese', server::voice_saying('female-japanese', '管理棟'));
        $this->assertSame('male-chinese', server::voice_saying('male-french', '你好'));
        $this->assertSame('alloy', server::voice_saying('alloy', 'こんにちは'));
    }

    /**
     * Bug: now and then the speech model says a woman's line in a man's voice. Such a sound is made again, twice at most.
     *
     * @return void
     */
    public function test_a_woman_keeps_a_womans_voice(): void {
        $this->setup_voices();
        $tone = fn(int $hertz) => self::sound(array_map(
            fn($i) => (int)(9000 * sin(2 * M_PI * $hertz * $i / 24000) + 4000 * sin(4 * M_PI * $hertz * $i / 24000)),
            range(0, 23999)
        ));
        $serve = function (int ...$tones) use ($tone) {
            $this->requests = [];
            $stack = HandlerStack::create(new MockHandler(array_map(
                fn($hertz) => new Response(200, ['Content-Type' => 'audio/wav'], $tone($hertz)),
                $tones
            )));
            $stack->push(Middleware::history($this->requests));
            \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
        };
        $heard = fn(int $hertz) => md5($tone($hertz));
        $say = fn(string $voice) => md5(server::synthesise('The bus stop is right beside it.', $voice)['audio']);
        $serve(120, 220, 230);
        $this->assertSame($heard(220), $say('female-british-english'));
        $this->assertCount(2, $this->requests);
        $serve(110, 130, 120, 220);
        $this->assertSame($heard(130), $say('female-japanese'), 'the best of three');
        $this->assertCount(3, $this->requests);
        $serve(240, 120);
        $this->assertSame($heard(120), $say('male-polish'));
        $serve(120, 220);
        $this->assertSame($heard(120), $say('alloy'), 'nobody knows how this voice should sound');
    }

    /**
     * Half the size on the telephone's scale (the bytes of G.711's own tables), with the rate it had; no other sound is touched.
     *
     * @return void
     */
    public function test_half_the_size(): void {
        $small = wav::pack(['mimetype' => 'audio/wav', 'audio' => self::sound([0, 1000, -1000, 32767, -32768, 8, 100])]);
        $this->assertSame('ffce4e8000fef2', bin2hex(substr($small['audio'], 58, 7)));
        $format = unpack('Vsize/vcode/vchannels/Vrate/Vbytes/vblock/vbits', substr($small['audio'], 16, 20));
        $this->assertSame([18, 7, 1, 24000, 24000, 1, 8], array_values($format));
        $this->assertSame(strlen($small['audio']) - 8, unpack('V', substr($small['audio'], 4, 4))[1]);
        $this->assertSame($small, wav::pack($small));
        $this->assertSame(['audio' => 'MP3'], wav::pack(['audio' => 'MP3']));
    }
}
