# Shared list pagination

The shared assets/js/list-pagination.js component limits the explicitly registered
record collections in Manage, Studio and Discover. Primary data tables and song
libraries show 10 rows; Manage course and tutorial card grids show 9, Discover
course cards show 6, and busy/secondary lists (schedule table, request cards,
availability, matching/selection lists, profile, shop and song-version lists)
show 5 records per page.
Controls are hidden for short or empty collections. Mobile shows the current
page and total with arrow navigation; larger screens also show numbered pages.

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

Existing server-side account activity, game history and ranking result pagers
remain separate; game history and full ranking pages now return 10 records.
Piano local history retains its existing 10-per-page and 50-session cache.
The ranking song picker still loads at most the first 50 matching versions;
use its existing search to locate other versions. Shared pagination is a display
improvement, not database LIMIT/OFFSET for the other collections.

Verification: check each role, filtering, sorting, selection dialogs, long class
lists, direct schedule links, commission links, purchases and both themes on a
live installation. No database migration is required.
