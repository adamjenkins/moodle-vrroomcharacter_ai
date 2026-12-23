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

/**
 * English strings for VR Room Character AI.
 *
 * @package    vrroomcharacter_ai
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['aitimeout'] = 'AI time limit';
$string['aitimeout_desc'] = 'How many seconds one AI reply may take before the character gives up on it (at most 44: the VR room stops waiting at 45 seconds and uses the scripted dialogue). A turn sent while the previous one is still waiting gets a "still thinking" answer instead of queueing behind it. Thinking models (for example qwen3 or deepseek-r1) are often too slow for live conversation; prefer a fast instruction model such as gemma3:12b.';
$string['answersatonce'] = 'AI answers at once';
$string['answersatonce_desc'] = 'How many answers the whole site asks the AI for at the same time. Other students wait without holding up the web server, and who has waited longest is next; where the line is too long, the scripted dialogue steps in. 3 is right for an AI server of your own that answers one after the other; a cloud service can do more, for example 20. 0 = no limit.';
$string['browserspeech'] = 'Browser speech as fallback';
$string['browserspeech_desc'] = 'When no speech server is set, or it fails, use the browser\'s own speech: its voices to read the characters\' lines aloud, and its speech recognition for the microphone. Some browsers send recordings to their maker\'s cloud for recognition (see the consent notice below).';
$string['cachedef_goalproblems'] = 'How many goals of a VR room look hard to reach';
$string['cachedef_rate'] = 'Recent calls per user, for the AI characters\' rate limits';
$string['character'] = 'Character';
$string['checked'] = 'seemed lost: {$a}';
$string['consent'] = 'Consent notice for speech recognition';
$string['consent_default'] = '<p>When you use the microphone, your voice is recorded and turned into text by a speech recognition service. Depending on the site\'s settings and your browser, this may happen on a server outside this site. Only use the microphone if you agree; you can always type instead.</p>';
$string['consent_desc'] = 'Shown to a student the first time they press the microphone in a room, before anything is recorded. Say where their voice goes. Leave empty to show nothing.';
$string['consentaccept'] = 'Use the microphone';
$string['consenttitle'] = 'Your voice';
$string['conversations'] = 'AI conversations';
$string['defaulteffort'] = 'Default "that\'s enough" turns';
$string['defaulteffort_desc'] = 'For a character whose card leaves it out: after this many turns, a student who kept trying and made some progress is let go kindly ("good effort, let\'s move on"). 0 switches this off. At most 50.';
$string['defaultname'] = 'the character';
$string['defaultsteps'] = 'Default progress to reach the goal';
$string['defaultsteps_desc'] = 'For a character whose card leaves it out: how much progress reaches the goal. The AI judges each student turn -1, 0 or +1. 1 to 20.';
$string['error:aibusy'] = 'The AI is busy; others are first.';
$string['error:aifailed'] = 'The character could not answer just now.';
$string['error:aiunavailable'] = 'No AI is available for this room.';
$string['error:cardkey'] = 'The AI card\'s setting "{$a}" is not valid.';
$string['error:cardobject'] = 'The AI card must be a set of named settings.';
$string['error:disabled'] = 'AI characters are switched off on this site.';
$string['error:emptytext'] = 'Say something first.';
$string['error:ended'] = 'This conversation has ended.';
$string['error:goals'] = 'A list of goals is not right: at most {$a->most} goals, each different, with 1 to {$a->length} characters.';
$string['error:goalsrequired'] = 'At least one goal must not be optional.';
$string['error:needsgoal'] = 'An AI character needs a goal: where to take the conversation.';
$string['error:needspersona'] = 'An AI character needs a persona: who it is and how it behaves.';
$string['error:noconversation'] = 'That conversation was not found.';
$string['error:notaicharacter'] = 'That character is not an AI character in this room.';
$string['error:policy'] = 'You need to accept the AI policy first.';
$string['error:ratelimit'] = 'Too many requests in a short time. Wait a moment and try again.';
$string['error:speechbusy'] = 'The speech service is busy; others are first.';
$string['error:speechfailed'] = 'The speech service did not work.';
$string['error:speechnotconfigured'] = 'No speech server is set up.';
$string['error:turnlimit'] = 'This conversation is long enough. Close it and start again to go on.';
$string['field_check'] = 'Checks understanding';
$string['field_check_help'] = 'When a student seems lost (two turns without progress, very short answers, "I don\'t know", another language), the character asks whether they understood and says it again more simply.';
$string['field_effort'] = '"That\'s enough" after turns';
$string['field_effort_help'] = 'After this many turns, a student who kept trying and made some progress is let go kindly, even if the goal is not reached. 0 = off.';
$string['field_effortcounts'] = '"That\'s enough" counts as the goal';
$string['field_effortcounts_help'] = 'When the character lets a student go kindly, record the goal ending too, so objectives that need the goal are met.';
$string['field_enabled'] = 'AI character';
$string['field_enabled_help'] = 'The character talks freely in role through the site\'s AI, steering towards its goal. Without AI on the site, it uses its scripted dialogue.';
$string['field_glitches'] = 'Glitch lines';
$string['field_glitches_help'] = 'Optional: short lines the room shows in front of some replies, until the student asks to hear it again. One on each line, used in turn. Start a line with its kind if it is not garbled: "static: Kzzt...", "fast: Iwasjustsaying...", "language ja: ...". The AI knows nothing of them. At most 20 lines of 200 characters.';
$string['field_glitchevery'] = 'Glitch every';
$string['field_glitchevery_help'] = 'After the first glitch, one in every this many replies has one. At least 2.';
$string['field_glitchfirst'] = 'First glitch at reply';
$string['field_glitchfirst_help'] = 'Which of the character\'s replies has the first glitch; the opening line does not count.';
$string['field_goals'] = 'Goals for the student';
$string['field_goals_help'] = 'What the student does in the talk, one thing each, such as "Asks how much something costs". The talk is complete when every goal that is not optional is met.';
$string['field_holds'] = 'Holds to';
$string['field_holds_help'] = 'Optional: what the character is sure of whatever the student says, in one to three sentences, e.g. "You have never heard of anyone called Pythagoras. If the student insists, you are puzzled, never convinced." Use it when a character must not know something, or must not give way.';
$string['field_knowsstory'] = 'Knows the student\'s story';
$string['field_knowsstory_help'] = 'The character knows which tasks the student has done, whom they have met and what they carry, as a guide does. Off, it knows only what the student tells it, and the things its script lets the student show it.';
$string['field_language'] = 'Speaks';
$string['field_language_help'] = 'The language the character replies in, and in which its voice and the microphone work. Choose the language being practised when students may use Moodle in another one.';
$string['field_language_student'] = 'The student\'s Moodle language';
$string['field_level'] = 'Language level or audience';
$string['field_level_help'] = 'Optional: who the students are, so the character pitches its words, e.g. "A2 learners of English" or "first-year nursing students".';
$string['field_opening'] = 'Opening line';
$string['field_opening_help'] = 'Optional: the character\'s first line. Empty: the scripted dialogue\'s first line, or a greeting by the AI. Do not copy the goal into it.';
$string['field_steps'] = 'Progress to reach the goal';
$string['field_steps_help'] = 'The AI judges each turn -1, 0 or +1 towards the goal; this much progress reaches it.';
$string['field_voice'] = 'Voice by name';
$string['field_voice_help'] = 'Optional: one particular voice of the speech server for this character, by its name. It is used instead of the choice above.';
$string['field_voiceage'] = 'Voice age';
$string['field_voicekind'] = 'Voice';
$string['field_voicekind_help'] = 'Which of the site\'s voices the character speaks with. Without a speech server the browser chooses a voice itself.';
$string['goalreport'] = 'Goals';
$string['goalreport_advice'] = 'A goal works best when it says one thing the student can say in one line.';
$string['goalreport_averageturns'] = 'Average lines until met';
$string['goalreport_empty'] = 'Nothing to show yet. The goals appear here when students have talked to an AI character that has a list of goals.';
$string['goalreport_everyopening'] = 'Any other opening';
$string['goalreport_goal'] = 'Goal';
$string['goalreport_gone'] = 'No longer on the list';
$string['goalreport_hard'] = 'Hard to reach';
$string['goalreport_hinted'] = 'Talks with a hint';
$string['goalreport_hints'] = 'Hints shown';
$string['goalreport_intro'] = 'How students get on with each goal of the AI characters. "Talks with a hint" counts the talks that got as far as the goal. A goal can be marked as hard to reach once {$a} students have tried it. If you change the words of a goal, it is counted afresh.';
$string['goalreport_met'] = 'Students who met it';
$string['goalreport_none'] = 'None yet';
$string['goalreport_notice'] = '{$a} goals look hard to reach.';
$string['goalreport_noticelink'] = 'See the goals';
$string['goalreport_noticeone'] = 'One goal looks hard to reach.';
$string['goalreport_optional'] = 'Optional';
$string['goalreport_problem'] = 'What to look at';
$string['goalreport_share'] = '{$a->part} of {$a->whole} ({$a->percent}%)';
$string['goalreport_students'] = 'Students';
$string['goalreport_talk'] = 'Talk that opens with';
$string['goalreport_talks'] = 'Talks';
$string['goalreport_why_hint'] = 'Many students need the hint for this goal.';
$string['goalreport_why_met'] = 'Few students meet this goal.';
$string['goalturns'] = 'Student lines in a talk with goals';
$string['goalturns_desc'] = 'After this many lines the character says goodbye. The talk is not complete then, but the goals already met stay, and the student can talk again.';
$string['goodbyefornow'] = 'I have to go on now. Come back and talk to me again!';
$string['hintafter'] = 'Lines before a hint';
$string['hintafter_desc'] = 'When a student says this many lines in a row without meeting a goal, a hint is shown on the screen.';
$string['hintgoal'] = 'Try this next: {$a}';
$string['interrupted'] = 'cut off after {$a} characters';
$string['lastturn'] = 'Last turn';
$string['line'] = 'Line';
$string['maxturns'] = 'Most turns in a conversation';
$string['maxturns_desc'] = 'A conversation ends after this many student turns (each turn sends the whole conversation to the AI).';
$string['onemoment'] = 'One moment, please. Give me a minute, then say it again.';
$string['onemomentopening'] = 'Hello! One moment, please.';
$string['pluginname'] = 'VR Room Character AI';
$string['privacy:conversations'] = 'AI character conversations';
$string['privacy:goals'] = 'AI character goals';
$string['privacy:metadata:conv'] = 'A conversation a student had with an AI character in a VR room attempt.';
$string['privacy:metadata:conv:attemptid'] = 'The VR room attempt.';
$string['privacy:metadata:conv:attempts'] = 'How many of the student\'s turns the AI judged real attempts.';
$string['privacy:metadata:conv:characterid'] = 'The character.';
$string['privacy:metadata:conv:fallback'] = 'Why the character\'s script took over from the AI, when it did.';
$string['privacy:metadata:conv:progress'] = 'The progress made towards the character\'s goal.';
$string['privacy:metadata:conv:status'] = 'Whether the conversation is open or how it ended.';
$string['privacy:metadata:conv:timecreated'] = 'When the conversation started.';
$string['privacy:metadata:conv:timemodified'] = 'When it last changed.';
$string['privacy:metadata:conv:turns'] = 'How many turns the student took.';
$string['privacy:metadata:conv:userid'] = 'The student.';
$string['privacy:metadata:conv:vrroomid'] = 'The VR room activity.';
$string['privacy:metadata:conv:waitasked'] = 'When the student\'s page last asked for a place at the AI, while a line waits for one.';
$string['privacy:metadata:conv:waitsince'] = 'Since when the student\'s line waits for a place at the AI.';
$string['privacy:metadata:core_ai'] = 'What the student says to a character is sent, with the conversation so far, to the site\'s AI provider through Moodle\'s AI subsystem, which keeps its own record of each request.';
$string['privacy:metadata:goal'] = 'A goal of a student\'s talk with an AI character, and whether the student has met it.';
$string['privacy:metadata:goal:attemptid'] = 'The VR room attempt.';
$string['privacy:metadata:goal:characterid'] = 'The character.';
$string['privacy:metadata:goal:goalid'] = 'Which goal of the list it is.';
$string['privacy:metadata:goal:goaltext'] = 'The goal as the teacher wrote it.';
$string['privacy:metadata:goal:hints'] = 'How often the student was shown its hint.';
$string['privacy:metadata:goal:optional'] = 'Whether the goal is optional.';
$string['privacy:metadata:goal:quote'] = 'The student\'s own words that show the goal was met.';
$string['privacy:metadata:goal:talk'] = 'Which of the character\'s talks it belongs to.';
$string['privacy:metadata:goal:timeclaimed'] = 'When those words were found in what the student said.';
$string['privacy:metadata:goal:timecreated'] = 'When the student began the talk.';
$string['privacy:metadata:goal:timemet'] = 'When the goal was ticked.';
$string['privacy:metadata:goal:turnid'] = 'The line those words are in.';
$string['privacy:metadata:goal:turns'] = 'How many lines the student had said when the goal was ticked.';
$string['privacy:metadata:goal:userid'] = 'The student.';
$string['privacy:metadata:goal:vrroomid'] = 'The VR room activity.';
$string['privacy:metadata:speechserver'] = 'When the site has a speech server, the characters\' lines are sent to it to be read aloud, and the student\'s recorded voice to be turned into text. Recordings are not stored in Moodle.';
$string['privacy:metadata:speechserver:audio'] = 'The student\'s recorded voice.';
$string['privacy:metadata:speechserver:text'] = 'The character\'s line to be read aloud.';
$string['privacy:metadata:turn'] = 'A line said in a conversation with an AI character.';
$string['privacy:metadata:turn:attempt'] = 'Whether the AI judged a student\'s line a real attempt.';
$string['privacy:metadata:turn:progress'] = 'The progress a student\'s line made.';
$string['privacy:metadata:turn:signs'] = 'The signs in a student\'s line that they were lost, for which the character checked their understanding.';
$string['privacy:metadata:turn:speaker'] = 'Who said it: the student or the character.';
$string['privacy:metadata:turn:strategy'] = 'The communication strategy the student used, such as asking for a repeat.';
$string['privacy:metadata:turn:text'] = 'What was said.';
$string['privacy:metadata:turn:timecreated'] = 'When it was said.';
$string['progress'] = 'Progress';
$string['progresschange'] = 'Progress change';
$string['progressof'] = '{$a->progress} of {$a->steps}';
$string['ratespeech'] = 'Speech calls per user per minute';
$string['ratespeech_desc'] = 'How many lines one user may have read aloud, or recordings turned into text, in a minute. 0 = no limit.';
$string['ratetalk'] = 'AI turns per user per minute';
$string['ratetalk_desc'] = 'How many times one user may talk to AI characters in a minute, across all rooms. 0 = no limit.';
$string['readscript'] = 'Read scripted lines aloud';
$string['readscript_desc'] = 'Characters also speak the lines of their script with the speech server\'s voices, not only what the AI says. Each line is made once and kept. Students switch it off with the room\'s sound button.';
$string['realattempt'] = 'Real attempt';
$string['realattempts'] = 'Real attempts';
$string['settings_ai'] = 'Conversations';
$string['settings_ai_desc'] = 'AI characters use the site\'s AI provider (Site administration > General > AI) for text generation. A course with AI tools switched off, or a site with no provider, keeps every character on its scripted dialogue.';
$string['settings_speech'] = 'Speech';
$string['settings_speech_desc'] = 'A speech server with the OpenAI-style audio API (/audio/speech and /audio/transcriptions), such as one in front of an Ollama box, Speaches, Kokoro-FastAPI or LocalAI. Without one, the browser\'s speech is used when allowed below.';
$string['sign_dontknow'] = '"I don\'t know"';
$string['sign_language'] = 'another language';
$string['sign_noprogress'] = 'two turns without progress';
$string['sign_short'] = 'a very short answer';
$string['speaker'] = 'Speaker';
$string['speechapikey'] = 'API key';
$string['speechapikey_desc'] = 'Optional: sent as a bearer token.';
$string['speechformat'] = 'Audio format';
$string['speechformat_desc'] = 'The format the speech server is asked to produce.';
$string['speechpace'] = 'Speed of speech';
$string['speechpace_desc'] = 'How fast characters speak, in words a minute. About 145 suits learners at B1; a voice that speaks faster is played slower, at the same pitch. When a student asks for slower words, the answer is slower still. 0: as fast as the voice does.';
$string['speechspace'] = 'Space for voices (MB)';
$string['speechspace_desc'] = 'The most space the voices of scripted lines may take. They are made in advance when a room is saved, and deleted once no room has the line any more. Beyond it, a line is made when it is first said and kept until the caches are purged. 0: nothing is made in advance.';
$string['speechurl'] = 'Speech server URL';
$string['speechurl_desc'] = 'The base URL, ending before /audio, e.g. http://speech.example.org:8000/v1. For Ollama its address is enough, e.g. http://ollama.example.org:11434. Empty: no speech server.';
$string['started'] = 'Started';
$string['status'] = 'Status';
$string['status_closed'] = 'Closed';
$string['status_effort'] = 'Good effort';
$string['status_goal'] = 'Goal reached';
$string['status_open'] = 'Open';
$string['stillthinking'] = 'Sorry, I am still thinking about what you said before. Give me a moment, then say it again.';
$string['strategy_slower'] = 'asked for slower or simpler words';
$string['sttmodel'] = 'Speech recognition model';
$string['sttmodel_desc'] = 'The model for /audio/transcriptions, e.g. whisper-1 or Systran/faster-whisper-small. Empty: the server does not listen.';
$string['task_cleanvoices'] = 'Delete voices no room needs';
$string['task_makevoices'] = 'Make the voices of a room';
$string['ticksperturn'] = 'Goals met with one line';
$string['ticksperturn_desc'] = 'How many goals one line of the student can tick, 1 or 2. When a line meets more, the others are ticked with the next lines.';
$string['transcriptgoals'] = 'Goals of this talk';
$string['transcriptgoals_met'] = 'Met';
$string['transcriptgoals_open'] = 'Open';
$string['transcriptgoals_waiting'] = 'Said, not ticked yet';
$string['transcriptgoals_words'] = 'The student\'s words';
$string['transcriptlines'] = 'What was said';
$string['transcriptof'] = '{$a->user} with {$a->character}';
$string['transcriptsummary'] = '{$a->status}: progress {$a->progress} of {$a->steps}, {$a->turns} turns, {$a->attempts} real attempts.';
$string['ttsmodel'] = 'Speech model';
$string['ttsmodel_desc'] = 'The model for /audio/speech, e.g. tts-1, kokoro, or lfm3-audio on Ollama. Empty: the server does not speak.';
$string['turns'] = 'Turns';
$string['viewtranscript'] = 'Transcript';
$string['voice'] = 'Default voice';
$string['voice_desc'] = 'The voice of a character whose card asks for neither a female nor a male voice, e.g. alloy or af_heart; on Ollama female or male, which then speaks the character\'s language.';
$string['voiceage_adult'] = 'Adult';
$string['voiceage_child'] = 'Child';
$string['voiceage_old'] = 'Old';
$string['voiceage_youth'] = 'Youth';
$string['voicefemale'] = 'Default female voice';
$string['voicefemale_desc'] = 'The voice of characters whose card says "Female". On Ollama: female. On other servers the name of a voice, e.g. nova or af_heart. Empty: the default voice above.';
$string['voicekind_default'] = 'The site\'s default';
$string['voicekind_female'] = 'Female';
$string['voicekind_male'] = 'Male';
$string['voicemale'] = 'Default male voice';
$string['voicemale_desc'] = 'The voice of characters whose card says "Male". On Ollama: male. On other servers the name of a voice, e.g. onyx or am_michael. Empty: the default voice above.';
$string['voices'] = 'Voices';
$string['voices_make'] = 'Make the voices now';
$string['voices_nospace'] = 'The space for voices on this site is used up. The other lines are made when they are first said.';
$string['voices_queued'] = 'The voices will be made in the next few minutes. This waits while somebody talks with an AI character.';
$string['voices_ready'] = '{$a->ready} of {$a->all} voices ready';
$string['welcomeback'] = 'You are back! I was saying: {$a}';
