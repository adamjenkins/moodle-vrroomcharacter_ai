# Changes

## [Unreleased]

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

## 0.1.1 (beta)

Needs Moodle 5.3 and VR room (`mod_vrroom`) 0.2.9 (2026122402) or later.

- **The microphone works with Ollama.** Browsers record WebM or MP4, and Ollama refused the WebM; the page now sends WAV, which speech
  servers read.
- When the microphone does not work, the student is told why in a few words, and can type.
- A recording ends soon after the last word also where the room is drawn slowly. Before, it could go on to its limit of 15 seconds.
- When one line of the student's has done all that was left, the character asks if there is anything else, and the talk ends
  with the next line. Before, they said one short sentence and the student did not know that anybody waited for them.
- A student's question is less often passed over. Of 54 questions from real talks, 4 got no answer before, and none in the same
  test now. And a wrong guess with a question mark ("Two pounds?") gets no yes, also when the AI takes it for a question.
- Who asks what a word means ("Sorry, what does loose mean?") is told what it means.
- The transcript says in words that a student asked to hear a line again or did not understand; it showed
  `[[strategy_not-understood]]`.
- The goals report and the transcript count the hints a character says when the student presses *Hint* too. Before, they counted
  only the hints on the screen.

Known limits:

- The AI may still tick a goal for a wrong guess ("Two pounds?" for two pounds twenty). The character then says the
  right price in their next line, where the author has written it there.
- When a student's question is itself what a goal asks for, the character may only say a word or two and go on to the next line.
