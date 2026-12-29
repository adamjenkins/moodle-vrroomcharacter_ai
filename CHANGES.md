# Changes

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
