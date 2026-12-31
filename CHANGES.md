# Changes

## Unreleased

Two new columns in the table of the lines said.

- **Lost words.** A story can take a word from a student: while they hold a thing of the room, a character does not hear that word
  from them, typed or spoken, and they have to say it another way. The word goes up in a puff of smoke, the character is puzzled, and
  goals go by what it heard. Write the words in the character's *Lost words*. Words for help and for stopping are always heard. The
  transcript shows teachers what was said, with the lost words struck through.
- **A character that missed a word asks for it.** It says back what it heard and asks for the rest. A character with goals keeps your
  next lead line for its next turn, and does not lose it.
- **Characters with points** give the last point only when the whole goal is reached. They ended talks after three friendly turns.
  No such talk ends on a line that was only half heard: the next whole line can earn the last point.
- **Characters no longer say the name of their mood** ("Surprised.") or read their goal aloud.
- Who asks about the very thing a character has brought up ("Who is he?") gets the answer. Before, they often heard only "Hmm,
  indeed." and the next line. A short question about a person or a thing should no longer be taken for being lost. Two questions at
  once are more often both answered, and a character knows what they like.
- **No answer tells the amount that a goal still wants to hear from the student** ("How many a day?").
- **A character who speaks two languages has a voice for each** (Ollama). A line written in Japanese, Chinese, Korean, Greek, Arabic or
  Hebrew is read by the same person's voice for that language. Before, an English voice read Japanese as Chinese.
- **A woman keeps a woman's voice, and a man a man's.** Now and then the speech model says a line in the wrong one. Such a line is now
  made again. Voices already kept stay as they are; a room's are made anew when its lines change.
- **A character no longer says only "…"** when the AI leaves its reply empty: your next line stands for it, or the script.

## 0.1.4 (beta)

Needs Moodle 5.3 and VR room (`mod_vrroom`) 0.2.9 (2026122402) or later, as before. No database change. For talking in a VR headset,
VR room 0.2.12.

- **Talk by voice in a VR headset.** The AI policy, the notice about the microphone and the browser's permission are asked for before
  the headset goes on. What is said about the microphone during a talk is shown in the room.
- **Fixed: a teacher's preview.** The character answered nothing after its first line.

Known limits:

- Talking in a headset was tried with a simulated headset, not yet with a real one.
- The AI may still tick a goal for a wrong guess ("Two pounds?" for two pounds twenty). The character then says the
  right price in their next line, where the author has written it there.
- When a student's question is itself what a goal asks for, the character may only say a word or two and go on to the next line.
- The first time they speak their loudness is not known yet: another voice in the room can be taken for theirs. So can one just as
  loud, or loud music. A whisper is not heard.
