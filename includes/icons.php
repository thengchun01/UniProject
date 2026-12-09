<?php
// Local outline icon set. Decorative icons inherit the surrounding text colour.
function psm_icon(string $name): string {
    return '<svg class="psm-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="#psm-icon-'.e($name).'"></use></svg>';
}
function psm_icon_sprite(): void { ?>
<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false" width="0" height="0" class="psm-icon-sprite" style="position:absolute;overflow:hidden">
<symbol id="psm-icon-home" viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10H3z"/><path d="M9 20v-6h6v6"/></symbol>
<symbol id="psm-icon-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></symbol>
<symbol id="psm-icon-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M2 20v-2a7 7 0 0 1 14 0v2M16 5a3 3 0 0 1 0 6m2 3a6 6 0 0 1 4 6"/></symbol>
<symbol id="psm-icon-book" viewBox="0 0 24 24"><path d="M12 5v16M3 4h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5v15h-5a4 4 0 0 0-4 2 4 4 0 0 0-4-2H3z"/></symbol>
<symbol id="psm-icon-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-13 4h2m4 0h2m-8 3h2"/></symbol>
<symbol id="psm-icon-wallet" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18m-14 5h4"/></symbol>
<symbol id="psm-icon-music" viewBox="0 0 24 24"><path d="M9 18V5l11-2v13"/><ellipse cx="6" cy="18" rx="3" ry="2"/><ellipse cx="17" cy="16" rx="3" ry="2"/></symbol>
<symbol id="psm-icon-piano" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 13v7m6-7v7M7 4v9h4V4m2 0v9h4V4"/></symbol>
<symbol id="psm-icon-game" viewBox="0 0 24 24"><path d="M7 7h10c2 0 3 2 4 5l1 4c.5 3-2 4-4 2l-3-3H9l-3 3c-2 2-4.5 1-4-2l1-4c1-3 2-5 4-5zM6 11v4m-2-2h4m7-1h.01m4 2h.01"/></symbol>
<symbol id="psm-icon-logout" viewBox="0 0 24 24"><path d="M10 4H4v16h6m4-4 4-4-4-4m-5 4h9"/></symbol>
<symbol id="psm-icon-star" viewBox="0 0 24 24"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2-5.5-3-5.5 3 1-6.2L3 9.6l6.2-.9z"/></symbol>
<symbol id="psm-icon-lock" viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></symbol>
<symbol id="psm-icon-keyboard" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 9h.01M10 9h.01M14 9h.01M18 9h.01M6 13h.01M10 13h.01M14 13h.01M18 13h.01M8 16h8"/></symbol>
<symbol id="psm-icon-search" viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></symbol>
<symbol id="psm-icon-car" viewBox="0 0 24 24"><path d="m5 11 2-5h10l2 5m-16 0h18v7H3zM5 18v2m14-2v2M6 14h2m8 0h2"/></symbol>
<symbol id="psm-icon-volume" viewBox="0 0 24 24"><path d="M3 9h4l5-4v14l-5-4H3zm13-1a6 6 0 0 1 0 8m2-11a10 10 0 0 1 0 14"/></symbol>
<symbol id="psm-icon-mute" viewBox="0 0 24 24"><path d="M3 9h4l5-4v14l-5-4H3zm13 0 5 6m0-6-5 6"/></symbol>
<symbol id="psm-icon-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5"/></symbol>
<symbol id="psm-icon-moon" viewBox="0 0 24 24"><path d="M20 15A9 9 0 0 1 9 4a9 9 0 1 0 11 11z"/></symbol>
<symbol id="psm-icon-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
<symbol id="psm-icon-close" viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></symbol>
<symbol id="psm-icon-check" viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></symbol>
<symbol id="psm-icon-upload" viewBox="0 0 24 24"><path d="M12 16V3m-5 5 5-5 5 5M4 16v5h16v-5"/></symbol>
<symbol id="psm-icon-external" viewBox="0 0 24 24"><path d="M14 3h7v7m0-7-10 10M10 5H3v16h16v-7"/></symbol>
<symbol id="psm-icon-play" viewBox="0 0 24 24"><path d="m8 5 12 7-12 7z"/></symbol>
<symbol id="psm-icon-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></symbol>
<symbol id="psm-icon-target" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/></symbol>
<symbol id="psm-icon-flag" viewBox="0 0 24 24"><path d="M5 21V4c5-4 9 4 14 0v11c-5 4-9-4-14 0"/></symbol>
<symbol id="psm-icon-shop" viewBox="0 0 24 24"><path d="M4 9h16l-2-5H6L4 9zm0 0v2a2 2 0 0 0 4 0 2 2 0 0 0 4 0 2 2 0 0 0 4 0 2 2 0 0 0 4 0V9M5 13v7h14v-7M9 20v-5h6v5"/></symbol>
<symbol id="psm-icon-history" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 1 3 7M3 4v8h8m1-5v5l3 2"/></symbol>
<symbol id="psm-icon-staff" viewBox="0 0 24 24"><path d="M2 5h20M2 9h20M2 13h20M2 17h20M2 21h20M16 15V3"/><ellipse cx="13" cy="16" rx="3" ry="2" fill="currentColor" stroke="none"/></symbol>
<symbol id="psm-icon-plus" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></symbol>
<symbol id="psm-icon-arrow-left" viewBox="0 0 24 24"><path d="m12 5-7 7 7 7M5 12h14"/></symbol>
<symbol id="psm-icon-arrow-right" viewBox="0 0 24 24"><path d="m12 5 7 7-7 7M5 12h14"/></symbol>
<symbol id="psm-icon-arrow-up" viewBox="0 0 24 24"><path d="m5 12 7-7 7 7M12 5v14"/></symbol>
<symbol id="psm-icon-arrow-down" viewBox="0 0 24 24"><path d="m5 12 7 7 7-7M12 5v14"/></symbol>
<symbol id="psm-icon-chevron-left" viewBox="0 0 24 24"><path d="m15 18-6-6 6-6"/></symbol>
<symbol id="psm-icon-chevron-right" viewBox="0 0 24 24"><path d="m9 18 6-6-6-6"/></symbol>
<symbol id="psm-icon-restart" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 3-6.7L3 9m0-6v6h6"/></symbol>
<symbol id="psm-icon-image" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></symbol>
<symbol id="psm-icon-text" viewBox="0 0 24 24"><path d="M4 5h16M4 10h11M4 15h16M4 20h11"/></symbol>
<symbol id="psm-icon-trash" viewBox="0 0 24 24"><path d="M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/></symbol>
</svg>
<?php }
