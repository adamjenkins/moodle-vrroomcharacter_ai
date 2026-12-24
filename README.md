# VR Room Character AI (`vrroomcharacter_ai`)

AI characters for the VR room activity (`mod_vrroom`). A teacher switches a room character to AI in the room
editor and gives it a **persona** (who it is, how it behaves) and a **goal** (where to take the conversation).
In the room, a student walks up to the character and talks with it freely, by typing or, when speech is set up, out
loud. The character answers in role through the site's AI and steers the conversation towards its goal.

It is built for practice, not testing. Each turn the AI judges whether the student moved towards the goal (+1, 0
or −1); the server keeps the count. When the progress reaches the goal, the character closes the scene in its own
words and the VR room records the character's **goal** ending, so objectives, grades and completion work as they do
for a scripted dialogue. A teacher can also set a "that's enough" close: after a number of turns, a student who kept
trying and made some progress is let go kindly (the **effort** ending, which can count as the goal too).

Every character keeps its scripted dialogue as the fallback. Without an AI provider, with AI tools switched off in the
course, or with this plugin disabled or uninstalled, the character runs its script exactly as before. The teacher can
also keep all the characters of one activity to their scripts (*Characters* in the activity's settings).

The script takes over too when the AI fails, at the turn limit, and for a student who has not accepted the site's AI
policy. A scripted ending called `goal` then counts as the AI's would, so give the script one. While the AI talks, only
the AI's own goal counts.

## Requirements

- Moodle 5.3 (`$plugin->requires` 5.3.0, `$plugin->supported = [503, 503]`), with an AI provider that offers
  *Generate text* (*Site administration > General > AI*), for example Ollama.
- `mod_vrroom` 0.2.9 (version 2026122300) or later (the `vrroomcharacter` sub-plugin type, the brain base class and
  `host::record_ending()`).
- Optional: a speech server with the OpenAI-style audio API (`/audio/speech`, `/audio/transcriptions`) for voices and
  speech recognition. Without one, the browser's own speech can be used.

## Installation

1. Copy this repository to `public/mod/vrroom/character/ai` in your Moodle code.
2. Visit *Site administration > Notifications* to install it.
3. Set up an AI provider with *Generate text*, if the site has none.
4. Optionally enter a speech server in the settings below.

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
| AI time limit, seconds (at most 44) | `aitimeout` | 40 |
| AI turns per user per minute | `ratetalk` | 20 |
| Speech server URL (Ollama's address is enough, with model `lfm3-audio` and voice `female` or `male`) | `speechurl` | empty (no server) |
| API key | `speechapikey` | empty |
| Default female voice, default male voice | `voicefemale`, `voicemale` | female, male |
| Speech model / default voice / audio format | `ttsmodel`, `voice`, `speechformat` | empty, empty, mp3 |
| Speech recognition model | `sttmodel` | empty |
| Browser speech as fallback | `browserspeech` | on |
| Speech calls per user per minute | `ratespeech` | 60 |
| Consent notice for speech recognition | `consent` | a short notice |

### Choosing the AI model

A VR room waits 45 seconds for each reply, then the character falls back to its script. The plugin stops an AI call
at the AI time limit, and a turn the student sends while the previous one is still waiting gets a short "still
thinking" answer instead of queueing behind it (Ollama answers one request at a time).

Use a fast instruction model for live conversation. Thinking models, such as qwen3 or deepseek-r1 (including tunes
built on them), think before every reply and often take longer than the VR room waits. On the MAVR test server,
gemma3:12b on Ollama answered a warm turn in 2.7 s with clean JSON (2026-12-22).

## A character's AI card

In the room editor's character panel (drawn by mod_vrroom), stored on the character under `ai`:

| Field | Meaning |
|---|---|
| AI character (`enabled`) | Switches the character to AI. Needs the persona and the goal. |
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

The persona and the goal never reach the browser: the student would read the answer key.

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

### Directions, and their limits

A character that gives directions (a VR room setting of the character) answers "Where is …?" from the room's own list of
places and from its role, and points at the place. A role that says where things are should match the room.

- A small model now and then makes up a place that the room does not have, most often a toilet, in spite of its
  instructions (seen with `gemma3:12b`). If students are likely to ask for one, say in the character's role where it is, or
  that there is none.
- It may give the right words without pointing. It points only at a place that the student or its answer speaks of.

## Teachers

*AI conversations* in the activity's navigation lists every conversation (sortable by student, character, status,
progress, turns, real attempts and dates) and shows each transcript. A teacher's preview of the room can talk to the
characters too; previews are not recorded.

## Privacy

Conversations are stored per VR room attempt and are exported and deleted with the attempt (mod_vrroom's privacy
provider asks this plugin). What a student says is sent to the site's AI provider through Moodle's AI subsystem;
recordings for speech recognition go to the speech server (or the browser's recognition service) and are not stored.

## Licence

GNU GPL v3 or later. © 2026 Adam Jenkins.
