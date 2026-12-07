<?php
require_once __DIR__ . '/includes/config.php';
if ((int)($_GET['piece_id'] ?? 0) <= 0 && empty($_GET['local'])) {
    redirect_to('pre-play.php');
}
define('PSM_STANDALONE_PLAY_ROUTE', true);
$_GET['mode'] = 'play';
require __DIR__ . '/piano.php';
