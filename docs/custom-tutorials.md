# Custom tutorial builder

## Installation

Import database/custom_tutorials.sql after database/psm_schema.sql and the lessons migration.
The migration is additive and idempotent; no existing tutorial tables are modified.
The new tables have foreign keys to users and use the existing signed integer user IDs.
Re-import the same SQL file on an existing installation to create custom_tutorial_images
and add the optional order_index column. The catalog works in stable creation
order within each author collection before the ordering migration.

## Workflow

Open Studio > Tutorials > Custom tutorials > Create tutorial. Admins may edit
all authored tutorials; teachers may create/edit their own. Save a draft, preview
unsaved blocks, then publish. A published tutorial can be returned to draft.
Draft deletion also removes its completion records.

## Lesson ordering and parts

Main and Custom share numbered lesson cards and collection navigation.
Students see the Custom tab and gain access to its lessons and image widgets
only when every Main curriculum section is completed (100%). Guests have no
Custom access. Teachers and administrators retain authoring and preview access
regardless of progress. The server checks this prerequisite for the catalog,
lesson viewer, completion submission and protected images. Existing custom
completion records are retained if the Main curriculum later grows. Custom lessons are grouped by author. Staff can set
an order from 1–9999 in the library or builder; lower values appear first,
with 0 (automatic) after explicitly ordered lessons and creation ID breaking
ties. Drafts do not consume published lesson numbers. Direct library reorder
updates only the order metadata, not the tutorial revision or completion.
Separate authors' lessons are not prerequisites of one another, and the custom
catalog does not introduce locks between separate tutorials.

Each numbered part is a named section containing one or more ordered widgets.
Add sections with the section tabs, rename, move or delete a section, and
insert widgets into the active section. Widgets can be reordered within a
section or moved to another section. Image selections are retained when
switching sections and uploaded together when saving. The editor supports
up to 40 sections and 40 total widgets, with existing image limits unchanged.
A draft may contain empty sections, but every published section must have
content. Older flat widget lists are read as one widget per section; saving
an edited lesson writes the new JSON structure without a schema change.
The catalog's part count is the number of sections, not individual widgets.
The learner sees all widgets in one selected section. Every required guided
exercise in that section must be completed before Next part is available.
Reading and free-play widgets do not add exercise requirements. Previous parts
remain reviewable, and a saved completed tutorial can be reviewed in any order.
Unfinished progress remains in-page only. Updating published content or its
section structure creates a new revision as before.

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
  This is the only music widget in the toolbox. Choose Show music sheet and
  Enable piano independently, then Require guided practice inside the piano
  settings. The default is read-only notation. Enable piano and uncheck guided
  practice for free play, or require correct pitches and simultaneous chords
  to unlock the following tutorial section. With notation disabled, the widget
  can be used as a standalone 88-key piano; a free-play-only piano can have an
  empty composition. Starting view, key labels and target hints remain available.
  Students use mouse/touch, computer keyboard or MIDI. Notation and practice
  share one score, including durations and rests. Rests are skipped during
  pitch practice, and the exercise does not grade rhythmic timing.
  Legacy Piano blocks remain readable and are converted to the unified Music
  Sheet widget when edited and saved. Their notes and effective viewing/practice
  modes are retained. No migration is needed.
  Only required guided exercises act as checkpoints. Later sections and outline
  navigation unlock when each checkpoint is completed. A wrong pitch restarts
  the current exercise from the first note; release all held keys to begin
  a new attempt. Free play is unaffected. Earlier sections remain
  reviewable. A saved completed revision opens in review mode; unfinished progress
  is held in the current page and resets on refresh. This is browser-side learning
  progression, not a secure assessment mechanism.
- Image: JPEG, PNG or WebP, max 2 MB each, 6 images per tutorial, 6 MB of new
  uploads per save. Choose a file, add alt text and optionally a caption and
  display width. Preview works before saving. Images are stored in the database
  and served only to authorized viewers; replacement/removal is transactional.
  PHP upload_max_filesize and post_max_size must permit the chosen files.
  If a save fails, reselect new files before retrying.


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
author lesson ordering, one-part navigation, widget ordering, preview, image validation and authorization, score chords and rests,
roll drag/resize, multiple music widgets with piano enabled, MIDI and touch, completion,
revision conflict handling and both themes. Keep the built-in progression and
shop balances unchanged. The existing VexFlow and Tone.js libraries are reused.
No new frontend dependencies are required.
