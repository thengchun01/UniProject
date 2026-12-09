# Custom tutorial builder

## Installation

Import database/custom_tutorials.sql after database/psm_schema.sql and the lessons migration.
The migration is additive and idempotent; no existing tutorial tables are modified.
The new tables have foreign keys to users and use the existing signed integer user IDs.

## Workflow

Open Studio > Tutorials > Custom tutorials > Create tutorial. Admins may edit
all authored tutorials; teachers may create/edit their own. Save a draft, preview
unsaved blocks, then publish. A published tutorial can be returned to draft.
Draft deletion also removes its completion records.

- Text: a title and plain text paragraphs (HTML is not interpreted).
- Music sheet: treble or bass clef, up to 64 notes or rests, simple sequential
  notation. Use the pitch, octave and duration selectors or type C4/q D#4/8 E4/h R/q.
  Supported durations are w (whole), h (half), q (quarter), 8 (eighth), 16 (sixteenth).
  Notation is grouped into bars of up to four beats. No chord, tie, beam,
  multi-staff or imported score editing in this version.
- Piano: free play if the sequence is blank; otherwise play each specified
  note in order. Example C4 D4 E4 G4. The starting octave, key labels and
  target hints are configurable. The range expands to contain expected notes.
  Open one piano widget at a time; use mouse/touch, focused computer keyboard
  with the user's key mapping, or connected MIDI. The exercise checks pitch order
  only, not rhythm, note length or chord simultaneity.

Admins create lessons for all signed-in learners. Teacher-authored lessons are
visible to students with non-cancelled classes assigned to that author from the
start of the current month onward. Teachers cannot edit another author's lessons.
Guests cannot view authored tutorials. Staff preview does not record completion.

Student completion is recorded separately from the built-in curriculum. Browser-side
piano exercises must be completed to enable the Mark complete button, but this is
not server-verified assessment or a ranked score. No XP, tokens, or built-in unlocks
are awarded. A changed lesson revision invalidates the previous completion status.

## Verification checklist

On a disposable database, import the migration and create a teacher, assigned
student, unrelated student and admin. Verify draft privacy, direct-link access,
publish/unpublish, teacher ownership, all-learner admin lessons, invalid notation,
widget ordering, preview, multiple piano widgets, MIDI and touch, completion,
revision conflict handling and both themes. Keep the built-in progression and
shop balances unchanged. The existing VexFlow and Tone.js libraries are reused.
No new frontend dependencies are required.
