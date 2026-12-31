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

use Psr\Http\Message\ResponseInterface;
use core\http_client;
use vrroomcharacter_ai\local\character_settings;
use vrroomcharacter_ai\local\conversation_manager;

/**
 * The site's speech server, in the OpenAI style (adapted from mod_talkwithai's speech engines): many servers offer
 * the same two endpoints, hosted and self-hosted (an Ollama box with a speech front end, Speaches, Kokoro-FastAPI,
 * LocalAI, vLLM):
 *
 * - POST {url}/audio/speech         JSON {model, input, voice, response_format} → audio bytes
 * - POST {url}/audio/transcriptions multipart {file, model, language} → JSON {text}
 *
 * Without a server, or when it fails, the browser's own speech is the fallback (when the site allows it).
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class server {
    /** Longest recording accepted for transcription, in bytes (4 MB, about two minutes of 16 kHz WAV). */
    const MAX_UPLOAD_BYTES = 4194304;

    /** Recording types the browser may send, with the file extension used in the upload. */
    const UPLOAD_TYPES = [
        'audio/wav' => 'wav',
        'audio/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'mp4',
    ];

    /** Longest recording, in seconds: a little more than the page's own limit (MAX_RECORDING in source-lazy.js). */
    const MAX_SECONDS = 20;

    /** Audio formats the server may be asked to produce, with their MIME types. */
    const OUTPUT_FORMATS = [
        'mp3' => 'audio/mpeg',
        'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        'aac' => 'audio/aac',
        'flac' => 'audio/flac',
    ];

    /** Ollama's speech voices are "female" or "male", with one of these languages after it (from mod_talkwithai). */
    const LANGUAGES = [
        'en-gb' => 'british-english', 'en-us' => 'american-english', 'en' => 'british-english',
        'ar' => 'arabic', 'zh' => 'chinese', 'da' => 'danish', 'nl' => 'dutch', 'fi' => 'finnish',
        'fr' => 'french', 'de' => 'german', 'el' => 'greek', 'he' => 'hebrew', 'it' => 'italian',
        'ja' => 'japanese', 'ko' => 'korean', 'pl' => 'polish', 'pt' => 'portuguese', 'es' => 'spanish',
        'sv' => 'swedish', 'tr' => 'turkish',
    ];

    /** Writings that one language of LANGUAGES has for itself; Japanese and Chinese: voice_saying(). */
    const WRITINGS = ['Hangul' => 'ko', 'Greek' => 'el', 'Arabic' => 'ar', 'Hebrew' => 'he'];

    /**
     * Waves a second where a woman's voice ends and a man's: of 5400 lines measured (2026-12-31), 99 in 100 women's were above
     * the first and 99 in 100 men's below the second.
     */
    const LOWEST_FEMALE = 140;
    /** See LOWEST_FEMALE. */
    const HIGHEST_MALE = 210;
    /** How often a line is made when it comes in the wrong voice. */
    const TRIES = 3;

    /** Words a minute that learners of about B1 follow; the voices measured speak 165 to 229 (2026-12-23). */
    const PACE = 145;

    /** Seconds a request may take. */
    const TIMEOUT = 30;
    /** Seconds a voice may take that a student waits for, those before it included; the page waits as long (player-lazy). */
    const NOW = 20;

    /**
     * The base URL without a trailing slash, e.g. "http://speech.example.org:8000/v1". A server's bare address, as an Ollama
     * provider is entered, gets the "/v1" these services are under.
     *
     * @return string
     */
    public static function base_url(): string {
        $url = rtrim(self::config('speechurl'), '/');
        return $url !== '' && (string)parse_url($url, PHP_URL_PATH) === '' ? $url . '/v1' : $url;
    }

    /**
     * Whether the server is set up to speak.
     *
     * @return bool
     */
    public static function can_speak(): bool {
        return self::base_url() !== '' && self::config('ttsmodel') !== '';
    }

    /**
     * Whether the lines of rooms' scripts are read aloud on this site.
     *
     * @return bool
     */
    public static function reads_script(): bool {
        return !empty(get_config('vrroomcharacter_ai', 'readscript')) && conversation_manager::site_enabled() && self::can_speak();
    }

    /**
     * Whether the server is set up to listen.
     *
     * @return bool
     */
    public static function can_listen(): bool {
        return self::base_url() !== '' && self::config('sttmodel') !== '';
    }

    /**
     * How fast characters speak, in words a minute: the browser plays a faster voice slower.
     *
     * @return int 0 for as fast as the voice does
     */
    public static function pace(): int {
        $pace = get_config('vrroomcharacter_ai', 'speechpace');
        return $pace === false ? self::PACE : min(300, max(0, (int)$pace));
    }

    /**
     * The voice of a character: the one its card names, else the site's female or male voice when the card asks for that,
     * else the site's default voice.
     *
     * @param array $card
     * @return string A voice name, or '' for the server's own default
     */
    public static function voice_of(array $card): string {
        $kind = in_array($card['voicekind'] ?? '', character_settings::VOICE_KINDS, true) ? $card['voicekind'] : '';
        foreach ([(string)($card['voice'] ?? ''), $kind === '' ? '' : self::config('voice' . $kind)] as $voice) {
            if (trim($voice) !== '') {
                return trim($voice);
            }
        }
        return self::config('voice');
    }

    /**
     * The same person's voice for words of another language, where the server's voices are named by language (Ollama).
     *
     * @param string $voice voice_of()
     * @param string $language BCP 47 tag of the words
     * @return string The voice itself when the server has none for that language
     */
    public static function voice_for(string $voice, string $language): string {
        if (!preg_match('/^(female|male)(-|$)/', $voice, $m)) {
            return $voice;
        }
        $other = self::voice_in($m[1], $language);
        return $other === $m[1] ? $voice : $other;
    }

    /**
     * The same person's voice for the language that words are written in, where their writing tells it: somebody with an English
     * voice says a Japanese line in the Japanese one. Words in Latin or Cyrillic letters are left to the voice as it is.
     *
     * @param string $voice voice_of()
     * @param string $words
     * @param string $around All that the person says: Chinese characters alone are Japanese for somebody who also uses kana
     *     or has a Japanese voice
     * @return string
     */
    public static function voice_saying(string $voice, string $words, string $around = ''): string {
        $count = fn(string $of) => (int)preg_match_all('/[' . $of . ']/u', $words);
        $letters = $count('\p{L}');
        $kana = '\p{Hiragana}\p{Katakana}';
        if ($letters && 2 * $count($kana . '\p{Han}') >= $letters) {
            $ja = str_ends_with($voice, '-japanese') || preg_match('/[' . $kana . ']/u', $words . $around);
            return self::voice_for($voice, $ja ? 'ja' : 'zh');
        }
        foreach (self::WRITINGS as $writing => $language) {
            if ($letters && 2 * $count('\p{' . $writing . '}') >= $letters) {
                return self::voice_for($voice, $language);
            }
        }
        return $voice;
    }

    /**
     * How much smaller or larger than the server's voice a character sounds.
     *
     * @param array $card
     * @return float 1 for the voice as it is
     */
    public static function lift_of(array $card): float {
        return character_settings::VOICE_AGES[$card['voiceage'] ?? ''] ?? 1.0;
    }

    /**
     * The same words by a younger or an older speaker: a WAV said to have more samples a second is higher in pitch and in the
     * resonances of the throat, as a small speaker is. It is quicker too, which the browser makes up for (player-lazy).
     *
     * @param array $sound {mimetype, audio}
     * @param float $lift lift_of()
     * @return array The sound; one that is no WAV as it was
     */
    public static function aged(array $sound, float $lift): array {
        $wav = $sound['audio'];
        if ($lift === 1.0 || strlen($wav) < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 8) !== 'WAVEfmt ') {
            return $sound;
        }
        ['rate' => $rate, 'block' => $block] = unpack('Vrate/Vbytes/vblock', substr($wav, 24, 10));
        $rate = (int)round($rate * $lift);
        return ['audio' => substr_replace($wav, pack('VV', $rate, $rate * $block), 24, 8)] + $sound;
    }

    /**
     * Turns text into audio. Now and then the speech model says a line in a man's voice when asked for a woman's, or the other way
     * round: such a sound is made again.
     *
     * @param string $text
     * @param string $voice The voice (voice_of()); empty for the server's own default
     * @param string $language BCP 47 tag of the conversation
     * @param int $timeout Seconds it may take
     * @return array {mimetype: string, audio: string (binary)}
     * @throws \moodle_exception error:speechnotconfigured or error:speechfailed
     */
    public static function synthesise(
        string $text,
        string $voice = '',
        string $language = '',
        int $timeout = self::TIMEOUT
    ): array {
        $start = microtime(true);
        $best = null;
        $far = INF;
        for ($try = 1; $try <= self::TRIES; $try++) {
            $left = (int)floor($timeout - (microtime(true) - $start));
            if ($best && $left < $timeout / 2) {
                break;
            }
            try {
                $sound = self::make($text, $voice, $language, $best ? $left : $timeout);
            } catch (\Throwable $e) {
                if ($best) {
                    break;
                }
                throw $e;
            }
            $off = self::off($sound['audio'], $voice);
            if ($off < $far) {
                [$best, $far] = [$sound, $off];
            }
            if ($off <= 0) {
                break;
            }
        }
        return $best;
    }

    /**
     * How far a sound is from the voice it was asked for.
     *
     * @param string $audio
     * @param string $voice
     * @return float Waves a second too low for a woman or too high for a man; 0 when it is right or nothing can be said
     */
    private static function off(string $audio, string $voice): float {
        if (!preg_match('/^(female|male)(-|$)/', trim($voice), $m)) {
            return 0;
        }
        $pitch = pitch::of($audio);
        return $pitch === null ? 0 : max(0, $m[1] === 'female' ? self::LOWEST_FEMALE - $pitch : $pitch - self::HIGHEST_MALE);
    }

    /**
     * Asks the server for a sound once.
     *
     * @param string $text
     * @param string $voice The voice (voice_of()); empty for the server's own default
     * @param string $language BCP 47 tag of the conversation
     * @param int $timeout Seconds it may take
     * @return array {mimetype: string, audio: string (binary)}
     * @throws \moodle_exception error:speechnotconfigured or error:speechfailed
     */
    private static function make(
        string $text,
        string $voice,
        string $language,
        int $timeout
    ): array {
        if (!self::can_speak()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        $format = self::config('speechformat');
        $format = isset(self::OUTPUT_FORMATS[$format]) ? $format : 'mp3';
        $voice = self::voice_in(trim($voice), $language);
        $ask = fn(string $format) => self::post(self::base_url() . '/audio/speech', [
            'headers' => self::headers() + ['Content-Type' => 'application/json'],
            'body' => json_encode(['model' => self::config('ttsmodel'), 'input' => $text]
                + ($voice !== '' ? ['voice' => $voice] : []) + ['response_format' => $format]),
            'timeout' => $timeout,
        ]);
        $response = $ask($format);
        if ($response->getStatusCode() === 400 && $format !== 'wav') {
            // Ollama makes WAV only and refuses the others; every browser plays it.
            $format = 'wav';
            $response = $ask($format);
        }
        self::expect($response);
        $audio = self::fix_wav((string)$response->getBody());
        if ($audio === '') {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        $type = strtolower(trim((string)strtok($response->getHeaderLine('Content-Type'), ';')));
        return ['mimetype' => str_starts_with($type, 'audio/') ? $type : self::OUTPUT_FORMATS[$format], 'audio' => $audio];
    }

    /**
     * The voice as the server knows it: a bare "female" or "male" (Ollama) speaks the conversation's language.
     *
     * @param string $voice
     * @param string $language BCP 47 tag
     * @return string
     */
    public static function voice_in(string $voice, string $language): string {
        if (!in_array($voice, ['female', 'male'], true)) {
            return $voice;
        }
        $tag = strtolower(str_replace('_', '-', trim($language)));
        $name = self::LANGUAGES[$tag] ?? self::LANGUAGES[(string)strtok($tag, '-')] ?? '';
        return $name === '' ? $voice : $voice . '-' . $name;
    }

    /**
     * Corrects the sizes in a WAV header written for streaming (0xFFFFFFFF, as Ollama's), so that a browser knows how long
     * the sound is (from mod_talkwithai).
     *
     * @param string $wav Audio; anything but WAV is given back as it is
     * @return string
     */
    private static function fix_wav(string $wav): string {
        $length = strlen($wav);
        if ($length < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE') {
            return $wav;
        }
        $wav = substr_replace($wav, pack('V', $length - 8), 4, 4);
        // Walk the chunks to the data chunk.
        $offset = 12;
        while ($offset + 8 <= $length) {
            if (substr($wav, $offset, 4) === 'data') {
                return substr_replace($wav, pack('V', $length - $offset - 8), $offset + 4, 4);
            }
            $size = unpack('V', substr($wav, $offset + 4, 4))[1];
            $offset += 8 + $size + ($size % 2);
        }
        return $wav;
    }

    /**
     * Turns a recording into text.
     *
     * @param string $audio The audio bytes
     * @param string $mimetype A key of UPLOAD_TYPES
     * @param string $language BCP 47 tag of the conversation
     * @return string
     * @throws \moodle_exception error:speechnotconfigured or error:speechfailed
     */
    public static function transcribe(string $audio, string $mimetype, string $language = ''): string {
        if (!self::can_listen()) {
            throw new \moodle_exception('error:speechnotconfigured', 'vrroomcharacter_ai');
        }
        if ($audio === '' || strlen($audio) > self::MAX_UPLOAD_BYTES || !isset(self::UPLOAD_TYPES[$mimetype])) {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        // The page sends 16 seconds at the most; what comes from elsewhere may be hours in few bytes.
        $seconds = recording::seconds($audio, $mimetype, self::MAX_SECONDS);
        if ($seconds === null || $seconds > self::MAX_SECONDS) {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        $multipart = [
            ['name' => 'file', 'contents' => $audio, 'filename' => 'speech.' . self::UPLOAD_TYPES[$mimetype],
                'headers' => ['Content-Type' => $mimetype]],
            ['name' => 'model', 'contents' => self::config('sttmodel')],
            ['name' => 'response_format', 'contents' => 'json'],
        ];
        $primary = strtolower((string)strtok($language, '-_'));
        if (preg_match('/^[a-z]{2,3}$/', $primary)) {
            $multipart[] = ['name' => 'language', 'contents' => $primary];
        }
        $response = self::post(self::base_url() . '/audio/transcriptions', ['headers' => self::headers(),
            'multipart' => $multipart]);
        self::expect($response);
        $data = json_decode((string)$response->getBody(), true);
        if (!is_array($data) || !isset($data['text'])) {
            throw new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai');
        }
        return trim((string)$data['text']);
    }

    /**
     * One of the plugin's settings, trimmed.
     *
     * @param string $name
     * @return string
     */
    private static function config(string $name): string {
        return trim((string)get_config('vrroomcharacter_ai', $name));
    }

    /**
     * The request headers, with the API key when one is set.
     *
     * @return array
     */
    private static function headers(): array {
        $key = self::config('speechapikey');
        return $key !== '' ? ['Authorization' => 'Bearer ' . $key] : [];
    }

    /**
     * Sends a POST request through core's HTTP client (from the DI container, so tests can mock it; it applies the
     * site's cURL block list and proxy settings).
     *
     * @param string $url
     * @param array $options Guzzle request options
     * @return ResponseInterface
     * @throws \moodle_exception error:speechfailed on a network error
     */
    private static function post(string $url, array $options): ResponseInterface {
        $client = \core\di::get(http_client::class);
        try {
            return $client->post($url, $options + ['timeout' => self::TIMEOUT, 'http_errors' => false]);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            throw self::failed($e->getMessage());
        }
    }

    /**
     * Throws error:speechfailed unless the response is 200.
     *
     * @param ResponseInterface $response
     * @throws \moodle_exception
     */
    private static function expect(ResponseInterface $response): void {
        if ($response->getStatusCode() !== 200) {
            throw self::failed('HTTP ' . $response->getStatusCode() . ' '
                . \core_text::substr((string)$response->getBody(), 0, 300));
        }
    }

    /**
     * What the user is told, with the reason for the developers' log and debugging output; never with the key.
     *
     * @param string $reason
     * @return \moodle_exception
     */
    private static function failed(string $reason): \moodle_exception {
        $key = self::config('speechapikey');
        $reason = 'vrroomcharacter_ai speech: ' . ($key === '' ? $reason : str_replace($key, '***', $reason));
        debugging($reason, DEBUG_DEVELOPER);
        return new \moodle_exception('error:speechfailed', 'vrroomcharacter_ai', '', null, $reason);
    }
}
