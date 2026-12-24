# Changes

## Unreleased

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

Known limit: the AI may still tick a goal for a wrong guess ("Two pounds?" for two pounds twenty). The character then says the
right price in their next line, where the author has written it there.

## 0.1.0 (beta)

First version. Needs Moodle 5.3 and VR room (`mod_vrroom`) 0.2.9 (2026122402) or later.

- **AI characters.** A room character with its AI card switched on talks freely in role through the site's AI
  (Moodle's AI subsystem, *Generate text*), steering towards its goal. Its persona and goal stay on the server.
- **Goals.** Write what the student does in the talk, one thing each ("Asks how much something costs"), and tick
  *Optional* where a talk can do without it. That is all a teacher sets. The AI reports a goal only with the student's own
  words as proof; Moodle checks the words, ticks one goal for each line, keeps the ticks, and ends the talk when every
  required goal is met, or when the character has helped with the rest and gone on. The AI never decides that. On *Hint*
  the character brings up the next goal itself; a goal without lead lines also shows a hint on the screen after two lines
  without progress.
  Characters with one goal in words work as before until you write a list.
- **Talks that lead.** For each goal you can write up to three lines with which the character brings the student to it, from
  gentle to plain. It says each once, helps after the last, and goes on, so that nobody is stuck. A student's question is
  answered before the next line comes; a line the student cut short comes again only in short, once, and not when they have
  answered it.
  A goal passed over like this is not ticked: the teacher sees "Went on without it". The talk still counts as finished.
- **Which goals are hard?** A report shows for each goal how many students meet it, after how many lines, how often its
  hint came, and how often the character went on without it; the activity page warns teachers when a goal looks hard to reach.
- **Progress, not pass or fail.** Each turn the AI judges −1, 0 or +1 and whether it was a real attempt; the server
  keeps the count and decides the ending itself: the goal, or a kind "that's enough" after a number of turns with
  progress and real attempts. The ending is recorded in the student's VR room attempt, so objectives, grades and
  completion work unchanged.
- **The scripted dialogue stays the fallback**: no AI provider, AI tools off in the course or the activity, the plugin disabled, or
  a failed call. The script's own `goal` ending counts when it stands in for the AI: after a failed call, at the turn
  limit, at one person's limit for the hour or the day, or for a student who has not accepted the AI policy. While the AI talks, only the AI's goal counts. A student
  who sends lines too fast is asked to wait a moment, and stays with the AI.
- **The list view too**: a student who uses the room's list talks with the AI character there (needs a VR room version
  that offers it).
- **Speech**: an OpenAI-style speech server for voices and speech recognition, or the browser's own speech; a consent
  notice before the microphone is first used.
- **A talk goes on where it was** when a student closes it before its end and comes back within twelve hours.
- **The language a character speaks** can be set on its card, for students who use Moodle in another language than the one
  they practise.
- **Checks understanding.** When a student seems lost, the character asks whether they understood and says it again more
  simply. Can be switched off for a character. Who says "I don't understand" is not asked back: they hear it in easier words.
- **Knows the story.** A character knows what the student has done, what they carry and whom they talked to, from the
  room's own record: "I have it" is understood. A character marked as a guide also knows what comes next: "What should I
  do now?" gets a plain answer, and the others send the student to the guide, by name when their own card names the guide.
  A guide who speaks of their own room only can also say where an open door leads (needs a VR room version that tells it).
  A talk whose task is still locked can't end before its time. Needs a VR room version with guides.
- **Says it clearly when asked.** "What do you mean?" gets an explanation, and a character whose role mumbles or holds
  something back until the student asks says it then. The last reply of a talk carries what the goal is about.
- **Asking again counts.** "Sorry, what was that?" and other communication strategies never cost progress, and are counted
  (needs a VR room version that counts them).
- **Glitch lines.** Lines you write, shown in front of some replies until the student asks to hear it again (needs a VR
  room version that shows them).
- **Female and male voices**: the site names a default voice for each, and a character's card says which it speaks with.
- **Speech from Ollama** (`lfm3-audio`): enter its address, the model and a voice, female or male. It makes WAV only; the
  plugin asks for that by itself, and has the voice speak the character's language.
- **Directions.** Asked where something is, a character answers from the room's own list of places and points at the
  right one; it says so when it doesn't know. Asking the way never counts against the student, and it
  meets a goal that asks for it. Needs a VR room version that gives the list.
- **Teachers**: a sortable list of AI conversations with each transcript; previews talk to the characters without
  recording anything.
- Backup and restore with user data, privacy export and deletion through mod_vrroom, limits per person for the minute, the hour and the day.
- **Slow AI models**: each AI call stops at a time limit under the VR room's 45 s wait, and a turn sent while the
  previous one is still waiting gets a "still thinking" answer instead of queueing behind it. The first conversation
  after accepting the AI policy waits until the acceptance is stored, instead of falling back to the script.
