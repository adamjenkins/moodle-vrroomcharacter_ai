# Changes

## 0.1.3 (beta)

Needs Moodle 5.3 and VR room (`mod_vrroom`) 0.2.9 (2026122402) or later, as before. No database change. For talking without hands,
VR room 0.2.11.

- **Noise no longer becomes the student's line.** With a speech server, the microphone passes on only what has the tone of a voice.
  Once the student has spoken, it must also be about as loud as they usually are, so somebody further away is left out.
- The sound after the last word is no longer sent.
- When the student sits further away or has another microphone, they press the button and speak; if nothing is heard, the next try
  is measured anew.

Known limits:

- The AI may still tick a goal for a wrong guess ("Two pounds?" for two pounds twenty). The character then says the
  right price in their next line, where the author has written it there.
- When a student's question is itself what a goal asks for, the character may only say a word or two and go on to the next line.
- The first time they speak their loudness is not known yet: another voice in the room can be taken for theirs. So can one just as
  loud, or loud music. A whisper is not heard.
