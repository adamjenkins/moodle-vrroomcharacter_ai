# Changes

## 0.1.2 (beta)

Needs Moodle 5.3 and VR room (`mod_vrroom`) 0.2.9 (2026122402) or later, as before. No database change.

- **Does the speech server listen?** When it has a voice but no speech recognition model, the settings page says so at that setting,
  and what students have then: their browser's own speech recognition, or no microphone.
- **Quiet voices are heard, and silence is not sent.** The microphone now goes by how much a voice stands out from the room. When
  nobody speaks, nothing goes to the speech server; it sometimes made words of the noise.
- Who starts to speak late still has 15 seconds.
- Ready for hands-free talk, which comes with a later VR room.
- **Each talk begins when its time has come.** In a room where a character has several talks, the site itself now decides which one
  begins, not the student's browser.
- **The notice before the microphone is shown to each person**, also at a shared computer, and again when its text changes.
- An altered backup can no longer keep characters from answering.

The last three points were found in our own audit.

Known limits:

- The AI may still tick a goal for a wrong guess ("Two pounds?" for two pounds twenty). The character then says the
  right price in their next line, where the author has written it there.
- When a student's question is itself what a goal asks for, the character may only say a word or two and go on to the next line.
