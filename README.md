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
course, or with this plugin disabled or uninstalled, the character runs its script exactly as before.

## Requirements

- Moodle 5.3 (`$plugin->requires` 5.3.0, `$plugin->supported = [503, 503]`), with an AI provider that offers
  *Generate text* (*Site administration > General > AI*), for example Ollama.
- `mod_vrroom` version 2026122100 or later (the `vrroomcharacter` sub-plugin type, the brain base class and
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
| Speech server URL | `speechurl` | empty (no server) |
| API key | `speechapikey` | empty |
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
| Progress to reach the goal (`steps`) | 1–20. |
| "That's enough" after turns (`effort`) | 0–50; 0 = off. |
| "That's enough" counts as the goal (`effortcounts`) | Also records the goal ending on the kind close. |
| Voice (`voice`) | The speech server's voice name. |
| Opening line (`opening`) | Optional; else the scripted dialogue's first line, else a greeting by the AI. |

The persona and the goal never reach the browser: the student would read the answer key.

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
