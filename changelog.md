# Changelog

All notable changes to this plugin are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.1.5] - 2026-12-31

`mod_vrroom` 0.2.9 (2026122402) or later, as before. Database: two new columns, `said` and `lost`, in `vrroomcharacter_ai_turn`
(savepoint 2026123000).

### Added

- Lost words (`ai.lostwords`, or *Lost words* in the editor): `[{"item": "n_sorry", "words": ["sorry", "forgive me"]}]`. While the
  student's attempt holds the item, the server takes these words out of each line, in every simple form of theirs, before it goes to the
  AI, the goals or the record of what was heard. The AI is told only that something was not heard. Still one call for a turn.
- The transcript shows the whole line with the lost words struck through. The turn table has two new columns for it, `said` and `lost`;
  they are backed up, exported and deleted with the line.
- The page shows a lost word going up in smoke (standing still with reduced motion; it needs VR room 0.2.11, with an older one only
  the message is shown), and says it to screen readers, in the list view and in a headset. `vrroomcharacter_ai_say` and `vrroomcharacter_ai_repair` return the words as `lost`.
- *Words that are never lost* in the site settings, added to those for help and for stopping. A card that would take one is refused.
- When the latest line has a gap, the AI is told to say back the words before it and ask what came then. After a line heard whole it is
  told to say nothing of missing words. No goal is in hand in a turn with a gap and no lead line is added, also when a goal was
  ticked. The line held back is not counted as said. When the AI does not answer in time, the lead line is said as before.

### Changed

- For characters with points, while one point is missing: the AI gives it only when the student has done all that the goal asks.
- For characters with points, a line with a gap never earns the last point and does not end the talk for effort either. The next
  whole line can. The prompt for such a line says nothing of a last reply.
- The AI is told to let its mood be heard and never to name it, and that its closing words are never the goal itself.

### Fixed

- A character with a voice named `female-…` or `male-…` (Ollama) says words written in kana, Chinese characters, Hangul, Greek, Arabic
  or Hebrew with its voice for that language, sentence by sentence, in the script and in what the AI says. Chinese characters alone
  count as Japanese when the character also uses kana or has a Japanese voice.
- The pitch of a line made with such a voice is measured: one that is clearly a man's for a woman, or a woman's for a man, is made
  again, twice at most, and the nearest is kept. Only the first 20 seconds of a sound are measured.
- Characters with goals: answers to questions such as "Who is Dev?" were thrown away when the AI also called the student stuck (20 of
  35). The prompt now says what `stuck` is, and that a question about a person, a thing, a word or what was just said belongs in
  `asked`. When the AI reports such a question apart from the words that say the student is lost, it is answered as well, except
  by a character who holds an amount.
- A character who holds an amount no longer answers with one that an open goal wants the student to tell ("How many pills for one
  day?"). Only the AI's `stuck` had kept such answers back (`spoken::gives_away()`).
- What an author's line says of a matter answers a question about it that met the line's own goal, when it was not said yet
  (`spoken::is_met_by()`). It was taken out as a line that leads to a goal already met: "Who is Mr Westinghouse?" got only "Hmm,
  indeed." in 9 of 20 talks, and in none of 20 now.
- `answer` asks for every question in the student's turn, and says that a character always knows what they like, feel or think. "Do
  you like your job?" beside another question got a strange answer or "I don't know" from gemma3:12b.
- A character no longer says "…" when the AI's reply is empty. Its answer to the student's question stands for it, else the author's
  line; without one the script takes over, as when the AI does not answer. What the AI reported of the goals counts. JSON that breaks off
  is no longer read aloud: it is no answer.
- A line with a gap: the prompt no longer holds THE LAST STEP or THE LAST REPLY beside the order to ask, which gemma4:e4b met with an
  empty reply in 13 of 53 lines. When such a line ends the talk, only the closing words are said.

## [0.1.4] - 2026-12-29

`mod_vrroom` 0.2.9 (2026122402) or later, as before; talking in a headset comes with 0.2.12. No database change.

### Added

- Talking to the characters in a VR headset, by voice: VR room asks `prepare()` for the AI policy, the notice about the microphone and
  the browser's permission before the headset goes on. What is said about the microphone during a talk is shown in the room there. Needs
  VR room 0.2.12 or later.

### Fixed

- In a teacher's preview the character answered nothing after its first line: the conversation's number was longer than a browser keeps.

## [0.1.3] - 2026-12-26

`mod_vrroom` 0.2.9 (2026122402) or later, as before; talking without hands comes with 0.2.11. No database change.

### Changed

- What the microphone hears goes to the speech server only when it has the tone of a voice and is, from the second time on, at
  least a quarter as loud as the student usually is. Knocks, rustling, breath and people further away no longer become the
  student's line. How loud each person is stays in their browser tab (`sessionStorage`). A student whom the microphone does not
  hear after they pressed the button is measured anew.
- The sound after the last word is no longer sent.

## [0.1.2] - 2026-12-26

`mod_vrroom` 0.2.9 (2026122402) or later, as before. No database change.

### Added

- A warning at *Speech recognition model* on the settings page when the speech server speaks but does not listen, as no model is
  set there. It says that the browser's own speech recognition is used, or that nobody can use the microphone.
- For hands-free talk in a later VR room: `listen({quiet: true})`, for a microphone that opened by itself, waits 8 s for the first
  word and does not tell the student when nothing was heard. What is wrong with the microphone is still told. A VR room that calls
  `listen()` works as before.

### Fixed

- A recording in which nobody speaks is no longer sent to the speech server: `lfm3-audio` made "Thank you." of noise. The new
  module `ear-lazy` takes as speech what is twice as loud as the room's own sound for 0.12 s, not what is over a fixed
  level (0.03): a quiet voice counts, a fan or a click does not. Where the browser gives no sound to look at, all is sent as before.
- The limit of 15 s counts from the first word, and the silence before it is not sent; it counted from the press of the button.

### Security

- The server decides which of a character's talks begins, by its own record of the attempt. It went by what the page said, so a
  student could meet the goals of another point of the story. `vrroomcharacter_ai_start` has a new optional parameter,
  `asksagain`: the page is told when that record is behind it (`error:storybehind`) and asks again. A preview has no record and
  goes by the page, as before. Found in our own audit.
- A restored conversation waits for nothing and has no time still to come; an altered backup could keep characters from answering.
  Found in our own audit.
- **Privacy:** the notice before the microphone is remembered for the person and for its text; it was remembered for the browser's
  tab, so the next student at a shared computer was not asked.

### Changed

- Every `PARAM_RAW` a web service returns has its reason beside it.

## [0.1.1] - 2026-12-25

Requires Moodle 5.3 and `mod_vrroom` 0.2.9 (2026122402) or later, as before.

### Fixed

- Speech recognition with Ollama: it refused the browsers' WebM (HTTP 400, "Failed to load image or audio file") and reads WAV.
  The page now makes a WAV of each recording (`wav-lazy`: 16 bits, one channel, 16 kHz, by the browser's own decoder) and sends
  the recording as it was only when the browser cannot read it back.
- When nothing comes of the microphone the student is told why in a few words, also in full screen, and can type; it ended without
  a word. Refused by the browser, no HTTPS, no microphone, nothing heard, the server failed: `mic...` strings.
- A recording ended at its limit of 15 s where few frames were drawn (6 in 16 s in a loaded Chromium): the loudness was looked at
  once a frame, 43 ms of it. It is looked at 4 times a second now, 0.7 s of it, without the frames.
- Browser recognition that neither begins nor says why (Chromium without HTTPS) is given up: after 5 s without HTTPS, 30 s with.
- When the server fails and the browser's own recognition takes over, the student is asked to say it again (it began to listen a
  second time without telling them), and the browser listens for the rest of that talk.
- A failed speech request carries the server's answer as the exception's debug info, and the API key is taken out of it.
- When the student's latest words prove all that was left (one goal is ticked a turn), the character asks the new string
  `anythingelse`, and the talk ends with the next line; it said only "Good to hear." and left the student in silence.
- The prompt quotes what stands before a question mark where the AI fills in `asked` (`plan['marked']`), in place of asking it to
  look for a question. On the same 54 questions gemma3:12b left `asked` empty 11 times before and never after; 4 of the 11 had no
  answer either ("Do you like pasta?").
- No yes to a guess that the AI took for a question and that met a goal by itself ("Two pounds?" where it is 2.20):
  `spoken::is_proof()`.
- `answer` asks for the meaning when the student asks what a word means (`understanding::asks_word()`, as before). Asked for an
  answer from the role, gemma3:12b left it empty 9 times of 10 for "Sorry, what does loose mean?"; now 0 of 12.
- Missing strings `strategy_ask-again` and `strategy_not-understood`. A test asks for the words of every strategy and sign.
- `goal_report` and `talk_goals_table` count `asked` (*Hint* pressed) with `hints` (shown on the screen); the column is "Hints".

## [0.1.0] - 2026-12-25

Requires Moodle 5.3 and `mod_vrroom` 0.2.9 (2026122402) or later (the `vrroomcharacter` sub-plugin type and its host).

### Added

- `\vrroomcharacter_ai\brain` (extends `\mod_vrroom\local\character\brain`): `validate()` checks the `ai` card,
  `launch_config()` gives the viewer ids, limits, the speech setup and the AI policy state (never the persona, goal or
  opening), `amd_module()` is `vrroomcharacter_ai/source-lazy`, `editor_fields()` describes the card.
- `brain::script_stands_in()`: whether mod_vrroom may take the scripted `goal` or `effort` from the browser, from the
  server's own record (`vrroomcharacter_ai_conv.fallback`: `aifailed`, `turnlimit` or `ratelimit`, until the AI has answered the
  student again) or the AI policy status. Over the minute's limit `say` answers with a request to wait, not an error; over the hour's or the day's the script takes over.
- Card keys `language`, `check`, `glitches`, `glitchfirst`, `glitchevery`. Turn columns `signs`, `strategy`, `glitch`.
  `say` returns an optional `glitch` {kind, text, lang}; the web service `vrroomcharacter_ai_repair` answers one. Counted
  strategies go to `host::record_strategy()` when mod_vrroom has it, at most `conversation_manager::MAX_STRATEGIES` for a
  character in an attempt. `host::room_allows()`, when there, keeps a whole activity scripted.
- Web services `vrroomcharacter_ai_start`, `_say`, `_speak` and `_transcribe`. Each id is bound to the activity whose
  context is checked: the attempt is the caller's own, in progress and in that activity (0: a preview, for
  `mod/vrroom:manage`, kept in the session); the character is an AI character of its scenes.
- The prompt (adapted from mod_talkwithai): persona and goal in the activity's instructions, the student's words
  fenced by a random code and neutralised. The JSON reply `{reply, mood, gesture, progress, attempt}` is clamped; the
  server decides `goal` or `effort` and calls `\mod_vrroom\local\character\host::record_ending()`.
- Goal lists: `ai.goals` [{id, text, optional, opening}] and `ai.closing`; table `vrroomcharacter_ai_goal`, column
  `vrroomcharacter_ai_conv.idle`; `local\goals` (claims, evidence, ticks), `local\ai\goal_prompt`, `local\goal_report`,
  `goalreport.php`, `brain::activity_notice()`, cache `goalproblems`, settings `ticksperturn`, `goalturns`, `hintafter`. The
  `start` and `say` turns may have `goals` {met, total}, `hint` and `over`.
- Lead lines `ai.goals[].leads`, `ai.holds`, and `ai.wants` [{text, opening}], in the editor
  where mod_vrroom has the field; columns `tries`,
  `leads`, `asked`, `timepassed` of `vrroomcharacter_ai_goal`; `local\spoken` puts the author's line behind the AI's sentence.
  The AI reports a question of the student's and its answer (`asked`, `answer`); the answer stands in front of the author's
  line, also when that line names the same price. A short question or one with a number, to a character whose *Holds to*
  names an amount, may be a wrong guess and gets no yes (`spoken::is_open()`); one taken for a goal gets `answerheard`. A
  question of another matter that the AI did not report is no such guess (`spoken::may_guess()`), and its `answer` is said; a
  line that leads to the goal just met is no answer. An answer with a number nobody gave the
  character becomes the string `answerunknown`. A lead line cut off comes again as its last sentence, once
  (`goals::unsaid()`), and not after words that meet a goal (`goals::answered()`).
- `goals::with_question()`: where the AI copies the words of a goal that asks for a question in place of the student's, the
  student's own question from the same answer (`asked`) is the proof, when it claims no other goal. Asking the way to a place
  that is not in the room is a turn of the talk as any other: it is counted and gets no sign `way`.
- `goals::to_say()`: when the student's words have proved every goal and one still waits for its tick (one a turn), the character
  says that goal's line, where it fell silent after one sentence; the goal the latest words prove is ticked first, so that
  nobody is asked for what they have just said.
- A guide of a room whose guides speak of it only (`"guides": "room"`) is told the name of the room beyond its open door, where
  mod_vrroom's `host::story()` gives `onward`; with an older mod_vrroom nothing changes.
- `goals::complete()`: a required goal is ticked, or passed over (`timepassed`) after the character helped; the ending is `goal`
  either way. The report (`passed`) and the transcript tell a passed-over goal apart.
- `local\speech\recording` counts a recording's length in its frames (WebM, Ogg, MP4, WAV): at most 20 seconds.
- `local\ai\ai_client` checks the course's and the activity's AI switches and the AI policy before every call.
- `local\story` puts `\mod_vrroom\local\character\host::story()` into the prompt (tasks done, items, people met, the next
  open main task for a character with `guide`). `understanding::asks_next()`; the server makes the guide's `point`. While
  the character's own goal task is locked (`waits`) there is no progress and no ending.
- The prompt's last reply judges first and copies the goal's words into `closing` before it speaks; the opening line tells
  the talks of one goal apart.
- `understanding::asks_meaning()`: "What do you mean?" is no sign of being lost; the prompt asks for a plain explanation.
  The prompt's last step quotes the goal.
- Directions: `vrroomcharacter_ai_say` takes `places` (`{id, name, words}`, from the viewer's `context.places()`),
  untrusted: only ids in `\mod_vrroom\local\character\host::place_ids()` are kept (none without that method), at most 12
  go into the prompt, and nothing about them is stored. The turn's `point` is one of those ids, always with the gesture
  `point`; a "point" with no place, or at one the turn does not speak of, makes no
  gesture. The model sees codes (p1, p2...), not ids. Asking the way never takes
  progress away, being told it gives none unless the goal names that place, and such a turn is left out of the effort
  count. The student's latest turn is marked in the transcript.
- Tables `vrroomcharacter_ai_conv` and `vrroomcharacter_ai_turn`; backup and restore under each attempt; privacy
  provider implementing `\mod_vrroom\privacy\vrroomcharacter_provider`.
- `transcripts.php`: the sortable list of conversations (`table_sql`) and each transcript, linked from the activity's
  navigation for `mod/vrroom:viewreports` through `brain::navigation_nodes()`, which mod_vrroom
  asks each enabled brain for (core never dispatches `secondary_extend` on module pages).
- AMD module `source-lazy`: `createSource(config, context)` with `start`, `say`, `close`, and `speak`, `listen` when
  speech is available; core's AI policy dialogue when the student has not accepted it yet.
- Admin settings for defaults, limits and the speech server; `pix/icon.svg`.
- Setting `aitimeout` (default 40 s, at most 44): the AI call's HTTP client gets that timeout, through the DI
  container core's providers read it from. A turn on a conversation whose previous turn is still waiting on the AI
  (a `db_record_lock_factory` lock that lapses after the time limit plus 20 s) is answered with the string
  `stillthinking` at once; the student's session is released before the AI call so that turn is not held behind it.
- The AI policy dialogue resolves only once `core_ai_get_policy_status` reports the acceptance stored.
