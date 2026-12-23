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

namespace vrroomcharacter_ai\external;

use core_external\external_api;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/vrroom/character/ai/tests/classes/fixtures_trait.php');

/**
 * Tests of the speak and transcribe services against a mocked OpenAI-style speech server.
 *
 * @package    vrroomcharacter_ai
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\external\speak::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\external\transcribe::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\vrroomcharacter_ai\local\speech\server::class)]
final class speech_test extends \advanced_testcase {
    use \vrroomcharacter_ai\fixtures_trait;

    /** @var array Requests the mock server received. */
    private array $requests = [];

    #[\Override]
    protected function tearDown(): void {
        \mod_vrroom\local\character\host::set_brains_for_testing(null);
        parent::tearDown();
    }

    /**
     * A speech server that answers with these responses.
     *
     * @param Response[] $responses
     * @return void
     */
    private function mock_server(array $responses): void {
        $this->requests = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
        set_config('speechurl', 'http://speech.example.org/v1/', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'kokoro', 'vrroomcharacter_ai');
        set_config('sttmodel', 'whisper-1', 'vrroomcharacter_ai');
        set_config('voice', 'af_heart', 'vrroomcharacter_ai');
    }

    /**
     * Speak reads only the character's own latest line, with the card's voice; transcribe sends the recording and
     * returns the text; neither works for another user's conversation.
     *
     * @return void
     */
    public function test_speak_and_transcribe(): void {
        $fx = $this->setup_room([self::ai_character(['voice' => 'bm_george'])]);
        $this->fake_ai([self::reply(0)]);
        $this->mock_server([
            new Response(200, ['Content-Type' => 'audio/mpeg'], 'MP3BYTES'),
            new Response(200, ['Content-Type' => 'application/json'], '{"text":"Here is my laptop."}'),
        ]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');

        $audio = external_api::clean_returnvalue(speak::execute_returns(), speak::execute($started['conversationid'], 0));
        $this->assertSame('Laptops out, please.', $audio['text']);
        $this->assertSame('audio/mpeg', $audio['mimetype']);
        $this->assertSame('MP3BYTES', base64_decode($audio['audio']));
        $sent = json_decode((string)$this->requests[0]['request']->getBody(), true);
        $this->assertSame('http://speech.example.org/v1/audio/speech', (string)$this->requests[0]['request']->getUri());
        $this->assertSame(['model' => 'kokoro', 'input' => 'Laptops out, please.', 'voice' => 'bm_george',
            'response_format' => 'mp3'], $sent);

        $text = external_api::clean_returnvalue(
            transcribe::execute_returns(),
            transcribe::execute($started['conversationid'], 'audio/webm;codecs=opus', base64_encode('WEBM'))
        );
        $this->assertSame('Here is my laptop.', $text['text']);
        $this->assertSame(
            'http://speech.example.org/v1/audio/transcriptions',
            (string)$this->requests[1]['request']->getUri()
        );

        $other = $this->getDataGenerator()->create_and_enrol($fx->course, 'student');
        $this->setUser($other);
        $this->expectException(\moodle_exception::class);
        speak::execute($started['conversationid'], 0);
    }

    /**
     * Ollama as the speech server, entered as its bare address and with the default format: the request goes under /v1, the
     * refused MP3 is asked for again as WAV, a bare "female" speaks the character's language, and the sizes in the WAV's
     * header, written for streaming, are put right.
     *
     * @return void
     */
    public function test_ollama_speaks(): void {
        $fx = $this->setup_room([self::ai_character(['language' => 'ja'])]);
        $this->fake_ai([self::reply(0)]);
        $sound = str_repeat('ab', 100);
        $head = fn(int $riff, int $data) => 'RIFF' . pack('V', $riff) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', $data);
        $this->mock_server([
            new Response(400, ['Content-Type' => 'application/json'], '{"error":{"message":"use wav or pcm"}}'),
            new Response(200, ['Content-Type' => 'audio/wav'], $head(0xFFFFFFFF, 0xFFFFFFFF) . $sound),
        ]);
        set_config('speechurl', 'http://ollama.example.org:11434', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'lfm3-audio:latest', 'vrroomcharacter_ai');
        set_config('voice', 'female', 'vrroomcharacter_ai');
        $this->setUser($fx->student);
        $started = start::execute((int)$fx->cm->id, (int)$this->attempt($fx)->id, 'c-officer');

        $audio = speak::execute($started['conversationid'], 0);
        $this->assertSame('audio/wav', $audio['mimetype']);
        $this->assertSame($head(236, 200) . $sound, base64_decode($audio['audio']));
        $this->assertSame(
            'http://ollama.example.org:11434/v1/audio/speech',
            (string)$this->requests[1]['request']->getUri()
        );
        $sent = json_decode((string)$this->requests[1]['request']->getBody(), true);
        $this->assertSame(['model' => 'lfm3-audio:latest', 'input' => 'Laptops out, please.', 'voice' => 'female-japanese',
            'response_format' => 'wav'], $sent);
    }

    /**
     * On Ollama a bare "female" or "male" speaks the talk's language, and English without a country is British.
     *
     * @param string $language The card's language
     * @param string $voice The voice asked for
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('accents')]
    public function test_accent(string $language, string $voice): void {
        $this->resetAfterTest();
        $this->mock_server([new Response(200, ['Content-Type' => 'audio/wav'], 'sound')]);
        set_config('speechurl', 'http://ollama.example.org:11434', 'vrroomcharacter_ai');
        set_config('ttsmodel', 'lfm3-audio:latest', 'vrroomcharacter_ai');
        \vrroomcharacter_ai\local\speech\server::synthesise('Hello.', 'male', $language);
        $this->assertSame($voice, json_decode((string)$this->requests[0]['request']->getBody(), true)['voice']);
    }

    /**
     * Languages of a talk, and the voice each has.
     *
     * @return array[]
     */
    public static function accents(): array {
        return [
            'English' => ['en', 'male-british-english'],
            'British' => ['en-GB', 'male-british-english'],
            'American' => ['en_us', 'male-american-english'],
            'Australian, which the server lacks' => ['en-AU', 'male-british-english'],
            'French' => ['fr', 'male-french'],
        ];
    }

    /**
     * Whose voice speaks: the one a card names, else the site's female or male voice, else the site's default.
     *
     * @return void
     */
    public function test_voice_of(): void {
        $this->resetAfterTest();
        set_config('voice', 'alloy', 'vrroomcharacter_ai');
        set_config('voicefemale', 'nova', 'vrroomcharacter_ai');
        set_config('voicemale', 'onyx', 'vrroomcharacter_ai');
        $voice = fn(array $ai) => \vrroomcharacter_ai\local\speech\server::voice_of(
            \vrroomcharacter_ai\local\character_settings::of(self::ai_character($ai))
        );
        $this->assertSame('alloy', $voice([]));
        $this->assertSame('nova', $voice(['voicekind' => 'female']));
        $this->assertSame('onyx', $voice(['voicekind' => 'male']));
        $this->assertSame('fable', $voice(['voicekind' => 'male', 'voice' => 'fable']));
        set_config('voicemale', '', 'vrroomcharacter_ai');
        $this->assertSame('alloy', $voice(['voicekind' => 'male']));
    }

    /**
     * Without a speech server the services refuse.
     *
     * @return void
     */
    public function test_no_server(): void {
        $fx = $this->setup_room();
        $this->fake_ai([self::reply(0)]);
        $this->setUser($fx->student);
        $attempt = $this->attempt($fx);
        $started = start::execute((int)$fx->cm->id, (int)$attempt->id, 'c-officer');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:speechnotconfigured', 'vrroomcharacter_ai'));
        speak::execute($started['conversationid'], 0);
    }
}
