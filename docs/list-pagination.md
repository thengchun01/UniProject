# Shared list pagination

The shared assets/js/list-pagination.js component covers the 18 registered
collection rules across Manage and Studio. Each paginated collection
offers 5, 10 and All items per page. Existing compact-list defaults are retained:
primary tables and song libraries use 10; Manage course and tutorial grids use
9; busy/secondary lists use 5. Discover Courses shows every active course without pagination.

The Discover Home (index.php), Manage Overview (manage.php), and Studio
Overview (studio.php), and Discover Courses (discover-courses.php) do not load the shared paginator. Their existing
overview collections are displayed in full, without page-size or navigation
controls. Deliberately limited previews, such as the four most recent Studio
sessions, retain their original query limits. Dedicated course, schedule,
transaction, history and other record pages keep their pagination.

Controls are rendered above and below each paginated collection with synchronized page and size state. The selector remains visible when a collection has more than five matching
records, even if the current 10 or All selection fits on one page. Numbered
navigation is hidden when the selected size produces only one page. Collections
with five or fewer matching records do not show pagination controls.

The original search, filter and sort implementations remain authoritative.
Pagination marks off-page records with data-psm-page-hidden rather than changing
their hidden attributes, removing records, reordering them or disabling inputs.
When matching rows change, the page resets to the first result. Direct row
navigation uses window.PSMPagination.reveal(element) to open its page; schedule
timetable links and shared commission links use this mechanism.

Additional independent record collections may opt in with data-psm-paginate="10",
data-psm-item="..." (direct child selector), and data-psm-label="...". Call
window.PSMPagination.scan() after introducing a new container dynamically.
The component deliberately does not paginate timetables, calendar rows,
form editing grids, required lesson widgets, notation, keyboards, or instrument
and other select options. Do not apply it to tables containing rowspans across
records or lists whose existing code counts visible nodes via computed display.

Separate server-side pagers for account activity, Game History and full Rankings
also offer 5, 10 and All. Piano local Session History offers the same choices,
but All is bounded by its existing 50-session local cache. The Song Rhythm
ranking picker displays its first 50 matching shared versions and can be searched
to find other versions. The shared client-side component changes presentation;
it does not add database LIMIT/OFFSET to client-paginated collections.

Verification: check each role, filtering, sorting, selection dialogs, long class
lists, direct schedule links, commission links, purchases and both themes on a
live installation. No database migration is required.

The shared desktop pagination bars reserve equal-width left and right columns around the page-size selector. The selector stays centered even if there is only one page and the navigation controls are hidden. Narrow-screen bars stack their sections centrally.
