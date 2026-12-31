# VR Room Character AI (`vrroomcharacter_ai`)

AI characters for the VR room activity (`mod_vrroom`). A teacher switches a room character to AI in the room
editor and gives it a **persona** (who it is, how it behaves) and **goals** (what the student does in the talk).
In the room, a student walks up to the character and talks with it freely, by typing or, when speech is set up, out
loud. The character answers in role through the site's AI and leads the conversation from one goal to the next.

**Needs VR room 0.2.9 or later and an AI provider in Moodle.** Without a provider the characters play their scripts.

It is built for practice, not testing. The AI reports a goal as met only with the student's own words as proof; Moodle
checks that the student said them, ticks the goal and keeps the tick. The talk ends when every required goal is met, or when
the character has helped with the goals that were not and gone on. A goal passed over like this is never ticked, and the
teacher sees it as such, but the talk counts as finished: the character closes the scene and the VR room records the
character's **goal** ending, so objectives, grades and completion work as they do for a scripted dialogue. The AI never
decides that a talk is complete.

A character can also have one goal in words instead of a list. Then the AI judges each turn (+1, 0 or -1), the server keeps
the count, and a "that's enough" close can let a student go kindly who kept trying (the **effort** ending).

Every character keeps its scripted dialogue as the fallback. Without an AI provider, with AI tools switched off in the
course or the activity, or with this plugin disabled or uninstalled, the character runs its script exactly as before. The teacher can
also keep all the characters of one activity to their scripts (*Characters* in the activity's settings).

The script takes over too when the AI fails, at the turn limit, at the limit of one person for the hour or the day, when
the AI is switched off during a talk, and for a student who has not accepted the site's AI policy. A scripted ending called `goal` then counts as the AI's would, so give the script one. While the AI talks, only
the AI's own goal counts.

## Requirements

- Moodle 5.3 (`$plugin->requires` 5.3.0, `$plugin->supported = [503, 503]`), with an AI provider that offers
  *Generate text* (*Site administration > General > AI*), for example Ollama.
- `mod_vrroom` 0.2.9 (version 2026122402) or later (the `vrroomcharacter` sub-plugin type, the brain base class and
  `host::record_ending()`).
- Optional: a speech server with the OpenAI-style audio API (`/audio/speech`, `/audio/transcriptions`) for voices and
  speech recognition. Without one, the browser's own speech can be used.

## Installation

1. Copy this repository to `public/mod/vrroom/character/ai` in your Moodle code.
2. Visit *Site administration > Notifications* to install it.
3. Connect the AI and, if you want them, the voices, as follows.

### Connect the AI

1. *Site administration > General > AI > AI providers*: create a provider, for example Ollama with the address of your
   Ollama server, or a cloud service with its key.
2. In the provider's settings switch on *Generate text* and enter the model, for example `gemma3:12b`.
3. In the course and the activity leave the AI tools switched on. Each student accepts the site's AI policy once, when they
   first talk to a character.

### Connect the voices

1. In this plugin's settings enter the address of a speech server that offers `/v1/audio/speech`, the way OpenAI does, and
   its key if it needs one. For an Ollama server with the model `lfm3-audio` its address is enough.
2. Enter the speech model and the default voices, one female and one male.
3. For students who speak, enter a speech recognition model that the same server offers (`/v1/audio/transcriptions`); on
   Ollama `lfm3-audio` does both. Left empty, the server does not listen, and the settings page says so. **The site needs
   HTTPS**: over plain HTTP browsers do not give a page the microphone.

Without a speech server the browser's own voices and recognition are used, where the browser has them. If your server is on
your own network, allow its address and port in *Site administration > General > Security > HTTP security*.

When you update mod_vrroom with `rsync --delete`, add `--exclude='/character/*/'` or the update deletes this
plugin. Do not exclude `character` itself: mod_vrroom's `character/README.txt` must stay, or the `vrroomcharacter`
sub-plugin type disappears and every VR room backup fails with `incorrect_subplugin_type`.

## Settings

*Site administration > Plugins > Activity modules > VR room > VR Room Character AI*. An administrator can switch AI
characters off site-wide on the VR room's sub-plugin page; their characters then use their scripts.

| Setting | Name | Default |
|---|---|---|
| Default progress to reach the goal | `defaultsteps` | 3 |
| Default "that's enough" turns | `defaulteffort` | 0 (off) |
| Most turns in a conversation | `maxturns` | 40 |
| Goals met with one line (1 or 2) | `ticksperturn` | 1 |
| Student lines in a talk with goals | `goalturns` | 30 |
| Lines before a hint | `hintafter` | 2 |
| AI time limit, seconds (at most 44) | `aitimeout` | 40 |
| AI turns per user per minute, hour, day (0 = no limit) | `ratetalk`, `ratetalkhour`, `ratetalkday` | 20, 300, 1000 |
| AI answers at once, for the whole site | `answersatonce` | 3 |
| Speech server URL (Ollama's address is enough, with model `lfm3-audio` and voice `female` or `male`) | `speechurl` | empty (no server) |
| API key | `speechapikey` | empty |
| Default female voice, default male voice | `voicefemale`, `voicemale` | female, male |
| Speech model / default voice / audio format | `ttsmodel`, `voice`, `speechformat` | empty, empty, mp3 |
| Speed of speech, words a minute | `speechpace` | 145 |
| Read scripted lines aloud | `readscript` | on |
| Space for voices made in advance, MB | `speechspace` | 300 |
| Speech recognition model | `sttmodel` | empty |
| Browser speech as fallback | `browserspeech` | on |
| Speech calls per user per minute, hour, day (0 = no limit) | `ratespeech`, `ratespeechhour`, `ratespeechday` | 60, 900, 3000 |
| Consent notice for speech recognition | `consent` | a short notice |

The page sends recordings as WAV (16 kHz, one channel), made by the browser from what it records (WebM or MP4), because some
servers take nothing else. Tried: Ollama with `lfm3-audio` reads WAV and refuses WebM (2026-12-25).

When listening fails, the student is told so in a few words and can type. The speech server's answer is in the web server's error
log when *Site administration > Development > Debugging* is set to DEVELOPER; the key is never written there.

The limits for the hour and the day are far above what a student needs. Who reaches one, a teacher too, goes on with the
character's script. A recording may be 20 seconds long; the page stops recording at 15.

### Choosing the AI model

A VR room waits 45 seconds for each reply, then the character falls back to its script. The plugin stops an AI call
at the AI time limit, and a turn the student sends while the previous one is still waiting gets a short "still
thinking" answer instead of queueing behind it (Ollama answers one request at a time).

Use a fast instruction model for live conversation. Thinking models, such as qwen3 or deepseek-r1 (including tunes
built on them), think before every reply and often take longer than the VR room waits. On a test server,
gemma3:12b on Ollama answered a warm turn in 2.7 s with clean JSON (2026-12-22).

## A character's AI card

In the room editor's character panel (drawn by mod_vrroom), stored on the character under `ai`:

| Field | Meaning |
|---|---|
| AI character (`enabled`) | Switches the character to AI. Needs the persona and a goal or a list of goals. |
| Goals (`goals`), last words (`closing`) | See below. |
| Language level or audience (`level`) | Optional, e.g. "A2 learners of English". |
| Speaks (`language`) | The language of the character's lines, its voice and the microphone. Default: the student's Moodle language. |
| Progress to reach the goal (`steps`) | 1–20. |
| "That's enough" after turns (`effort`) | 0–50; 0 = off. |
| "That's enough" counts as the goal (`effortcounts`) | Also records the goal ending on the kind close. |
| Voice (`voicekind`) | The site's default, female or male voice. |
| Voice by name (`voice`) | One particular voice of the speech server; used instead of the choice above. |
| Opening line (`opening`) | Optional; else the scripted dialogue's first line, else a greeting by the AI. |
| Checks understanding (`check`) | On by default, see below. |
| Glitch lines (`glitches`), first at reply (`glitchfirst`), then every (`glitchevery`) | Optional, see below. |
| Lost words (`lostwords`, in the editor `lostwordlines`) | Optional, see below. |

The persona and the goal never reach the browser: the student would read the answer key.

### Goals, and lines that lead to them

Write what the student does, one thing each ("Asks how much something costs"), up to eight, and tick *Optional* where a
talk can do without it. For each goal you can write up to three **lead lines**: what the character says to bring the
student to it, from gentle to plain. The character says them word for word, each once; when a
student speaks before the voice has got to it, and says nothing that meets a goal, its last sentence comes once more. A
student's question is answered first, in one short sentence. After the last line the character helps, and
then goes on to the next goal, so that nobody is stuck. A goal passed over like this is not ticked, and the report and the
transcript say *Went on without it*; the talk can still finish, which counts for objectives, grade and completion. When a
student presses *Hint*, the character speaks: it brings up the next goal, with your next lead line if there is one left. A
goal without lead lines also gets a hint on the screen after several lines that meet no goal. Hints and help never cost
anything: taking a hint is part of talking with people, and a goal met after one is met in full. You can hide the *Hint*
button in the activity's settings; the character still helps a student who gets no further.

*Holds to* is what the character is sure of, for example that the rent is £700. It does not give way there. It does not
decide what meets a goal: a student who reads the £800 on the door says it rightly, also when the landlady disagrees. When
this field names an amount and the student says a wrong one, the character does not correct it if one of your lead lines
comes next: it only says your line.

*Wants*, what the character wants from the talk, is shown in the editor when your version of VR room has this field. With an
older one it can only be set in a room's scenario file.

### A talk that was broken off

A student who closes a talk before its end can come back to it: the character says where they were ("You are back! I was
saying: ..."), and the progress stands. After twelve hours, or once the script opens with another line, it starts afresh.

### Different openings as the story goes on

A script may open with another line once a task is done. The AI then opens with that line too. And when the opening that
holds now does not lead to the script's `goal`, while another opening does, the character plays its script for that talk,
also in AI mode: its goal could not count yet. So give the AI's part of the story the openings that lead to `goal`, and the
hints before and after it the others. (Needs a VR room version that does this.)

### Checking understanding, and asking again

The server looks for signs that a student is lost: two turns in a row without progress, a very short answer after a turn
without progress, "I don't know" and the like, or a line in another writing system. The character then asks whether they
understood and says it again more simply, never two turns running. Another language in the same alphabet is not noticed.

A student who asks for a repeat ("Sorry, what was that?"), for slower or simpler words, or says they don't understand
uses a communication strategy. It never costs progress, and with a VR room version that counts strategies it is counted,
at most five times with one character in an attempt. The phrases are English and a few Japanese ones
(`classes/local/understanding.php`). A transcript shows both.

### Glitch lines

Short lines you write yourself, shown in front of some of the character's replies until the student asks to hear it
again; then the reply itself is shown, without another call to the AI, which knows nothing of it. One on each line, used
in turn, at fixed replies, the same for every student. Start a line with its kind unless it is garbled: `static: Kzzt...`,
`fast: Iwasjustsaying...`, `language ja: ...`. The last line of a conversation never has one, nor does a reply to a student
who is lost or has asked for a repeat. Needs a VR room version that shows them.

### Lost words

A story can take a word from the student: while they hold a certain thing of the room, this character does not hear that word from
them, and they have to say it another way. Give the thing with a rule of the room, and write its id and the words in *Lost words*, one
thing to a line:

    n_sorry: sorry, forgive me

In a room's file it is `"lostwords": [{"item": "n_sorry", "words": ["sorry", "forgive me"]}]`; both count.

- Capitals, punctuation, full-width letters and simple English endings make no difference ("boxes" for "box", "carried" for "carry"),
  and a contraction counts as its words ("I'm" for "I am"). Other words are left alone: list "apologise" too if it is to be lost.
  Irregular forms ("broke") and other spellings are words of their own.
- The word is taken out on the server, before the AI, the goals or the record see it. The AI is told only that a word was not heard.
- Words for help and for stopping are always heard; add more under *Words that are never lost* in the site settings.
- A teacher's preview holds nothing, so there every word is heard.
- The room sends what the student did every two seconds: a word said at once after it was lost may still be heard.
- Do not write the word in the character's role, goals or lines: the character would say it.

### Directions, and their limits

A character that gives directions (a VR room setting of the character) answers "Where is …?" from the room's own list of
places and from its role, and points at the place. A role that says where things are should match the room.

- A small model now and then makes up a place that the room does not have, most often a toilet, in spite of its
  instructions (seen with `gemma3:12b`). If students are likely to ask for one, say in the character's role where it is, or
  that there is none.
- It may give the right words without pointing. It points only at a place that the student or its answer speaks of.

## Known limits

- The AI knows the character's card: its role, goals and lines. The card is not sent to the browser, but a student who keeps
  at it may talk the character into saying parts of it. Do not write anything there that students must not learn.
- The AI judges what the student's words mean, and it makes mistakes: now and then a right answer is not ticked at once, or
  a loose one is. Use the goals for practice, not for marks that matter.
- The AI can take a wrong number, time or name as right, also when the character knows better. Where one exact answer
  matters, use a question of the room: Moodle marks it.
- The message for a refused microphone permission has an automatic test but was not shown in a browser. Speaking was tried in
  Chromium only, not in Firefox, Safari or a headset.
- Tested with `gemma3:12b` on Ollama. Other models may follow the instructions less well.
- Recordings from Firefox and Safari have not been tried with the real browsers.

## Teachers

*AI conversations* in the activity's navigation lists every conversation (sortable by student, character, status,
progress, turns, real attempts and dates) and shows each transcript. A report shows for each goal how many students meet it. A teacher's preview of the room can talk to the
characters too; previews are not recorded.

## Privacy

Conversations are stored per VR room attempt and are exported and deleted with the attempt (mod_vrroom's privacy
provider asks this plugin). With a line in which words were lost, both the whole line and what the character heard are stored. What
a student says is sent to the site's AI provider through Moodle's AI subsystem;
recordings for speech recognition go to the speech server (or the browser's recognition service) and are not stored.

## Licence

GNU GPL v3 or later. © 2026 Adam Jenkins.
