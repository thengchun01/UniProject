# Custom tutorial builder

## Installation

Import database/custom_tutorials.sql after database/psm_schema.sql and the lessons migration.
The migration is additive and idempotent; no existing tutorial tables are modified.
The new tables have foreign keys to users and use the existing signed integer user IDs.
Re-import the same SQL file on an existing installation to create custom_tutorial_images.

## Workflow

Open Studio > Tutorials > Custom tutorials > Create tutorial. Admins may edit
all authored tutorials; teachers may create/edit their own. Save a draft, preview
unsaved blocks, then publish. A published tutorial can be returned to draft.
Draft deletion also removes its completion records.

- Text: a title and plain text paragraphs (HTML is not interpreted).
- Music sheet: a visual piano roll with A0–C8 pitches, up to 64 bars and
  256 notes. Click to draw, drag to move, resize the right edge, or use the
  precise pitch/position/length controls. Right-click or select and Delete note.
  Undo is available while editing the widget. Chords share a start and duration;
  empty spaces become rests. Treble/bass notation updates automatically.
  The editor uses a sixteenth-note grid in 4/4 and supports whole, half, quarter,
  eighth and sixteenth notes. Independent overlapping voices, cross-bar ties,
  multiple staves, and MIDI import are not supported. Older text-based sheets
  remain readable and convert to a piano roll when edited.
  Enable piano inside a sheet widget to practise its existing notes and chords.
  Rests are skipped during pitch practice; chord pitches must be pressed together,
  with fresh presses for each step. Use computer keyboard, MIDI or multi-touch.
  This shares the score's data, not a copied practice sequence.
- Image: JPEG, PNG or WebP, max 2 MB each, 6 images per tutorial, 6 MB of new
  uploads per save. Choose a file, add alt text and optionally a caption and
  display width. Preview works before saving. Images are stored in the database
  and served only to authorized viewers; replacement/removal is transactional.
  PHP upload_max_filesize and post_max_size must permit the chosen files.
  If a save fails, reselect new files before retrying.
- Piano: new widgets default to unrestricted free play across all 88 pitches
  (A0–C8). Starting view only sets the initially visible octave. The author can
  try a free piano directly in the builder. Students use mouse/touch, focused
  computer keyboard with their key mapping, or a connected MIDI device.
  Add composition opens the visual sequencer. Show music sheet independently
  displays notation from the composition; Enable guided practice independently
  makes the correct notes and chords required for exercise completion. With both
  options off, the composition is author-only and students play freely.
  Disabling the composition hides both student-facing features without deleting
  notes or their selected options. Re-enabling restores them. The editor shows
  the resulting student mode. No typed note sequence is needed. Legacy saved
  piano sequences are converted to quarter-note roll events when edited;
  existing guided lessons and reference sheets retain their original mode.
  The score preserves note durations and rests, but exercises assess pitch and
  chords rather than rhythm. Only enabled guided exercises count toward custom
  completion. Every guided piano exercise (including a sheet with piano enabled)
  is a checkpoint: later widgets and outline navigation remain locked until its
  notes and chords are completed. Continue advances to the following widget.
  Earlier sections remain reviewable and replaying a passed checkpoint does not
  relock later content. A completed saved tutorial revision opens in review mode.
  Incomplete checkpoint progress is held in the current page only; refreshing
  restarts the checkpoints. This is a browser-side learning flow, not secure
  assessment or access control over the lesson payload. A nonempty roll is required to publish with either student-facing
  option enabled while composition is enabled.
  No changes to the built-in curriculum rewards or database schema.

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
widget ordering, preview, image validation and authorization, score chords and rests,
roll drag/resize, multiple piano widgets, MIDI and touch, completion,
revision conflict handling and both themes. Keep the built-in progression and
shop balances unchanged. The existing VexFlow and Tone.js libraries are reused.
No new frontend dependencies are required.
