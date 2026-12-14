<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__.'/includes/studio-lock.php';
$requestedPieceId = (int)($_GET['piece_id'] ?? 0);
$isPrePlayRoute = defined('PSM_PREPLAY_ROUTE') && PSM_PREPLAY_ROUTE;
$isStandalonePlayRoute = defined('PSM_STANDALONE_PLAY_ROUTE') && PSM_STANDALONE_PLAY_ROUTE;
$prePlaySource = in_array($_GET['from'] ?? '', ['game','game-personal','my-songs','piano','play'], true) ? $_GET['from'] : 'songs';
$songQuery = array_intersect_key($_GET, array_flip(['piece_id', 'local', 'name', 'tracks']));
$prePlayBackUrl = url_path(match ($prePlaySource) {
    'game' => 'songs.php?mode=rhythm',
    'game-personal' => 'my-songs.php?mode=rhythm',
    'my-songs' => 'my-songs.php',
    'piano' => 'piano.php' . ($requestedPieceId ? '?piece_id=' . $requestedPieceId : ''),
    'play' => 'play.php?' . http_build_query($songQuery),
    default => 'songs.php'
});
$prePlayBackLabel = ['game'=>'Back to song list','game-personal'=>'Back to song list','my-songs'=>'Back to My Songs','piano'=>'Back to piano','play'=>'Back to play','songs'=>'Back to songs'][$prePlaySource];
if (!$isPrePlayRoute && !$isStandalonePlayRoute && ($_GET['mode'] ?? '') === 'play') {
    $query = $requestedPieceId > 0 ? '?piece_id=' . $requestedPieceId : '';
    if (!empty($_GET['tracks'])) $query .= ($query ? '&' : '?') . 'tracks=' . rawurlencode((string)$_GET['tracks']);
    redirect_to('pre-play.php' . $query);
}
if ($isPrePlayRoute) $_GET['mode'] = 'setup';
if ($isStandalonePlayRoute) $_GET['mode'] = 'play';
$studio=StudioProgress::snapshot();
$canSequence=$studio['ready'] && $studio['gates']['midi']['allowed'];
$ownedMidi = false;
if ($requestedPieceId && current_user()) {
    $owned = db()->prepare('SELECT 1 FROM midi_file WHERE midi_id=? AND user_id=? AND song_id IS NULL');
    $owned->execute([$requestedPieceId, current_user()['user_id']]);
    $ownedMidi = (bool)$owned->fetchColumn();
}
if (($isPrePlayRoute || $isStandalonePlayRoute) && empty($studio['gates']['game']['allowed'])) {
    flash_set('error','Unlock Games to play a scored round. You can still practise your songs.');
    redirect_to('my-songs.php');
}
if ($isPrePlayRoute && !$requestedPieceId && empty($_GET['local'])) {
    redirect_to($prePlaySource==='game-personal'?'my-songs.php?mode=rhythm':($prePlaySource==='my-songs'?'my-songs.php':'songs.php?mode=rhythm'));
}
if($requestedPieceId && !$ownedMidi && (!$studio['ready'] || !StudioProgress::songAllowed(db(),StudioProgress::uid(),StudioProgress::pieceSong(db(),$requestedPieceId)))){flash_set('error','Unlock this song first.');redirect_to('songs.php');}
$availablePieces=[];
if($studio['ready']&&$studio['gates']['song']['allowed']){
    try{
        $stmt=db()->prepare("SELECT m.midi_id,m.file_name,m.difficulty,s.song_name
            FROM midi_file m JOIN song s ON s.song_id=m.song_id
            LEFT JOIN studio_unlocks u ON u.user_id=? AND u.item_type='song' AND u.item_key=CAST(s.song_id AS CHAR)
            WHERE (m.file_path IS NOT NULL AND m.file_path<>'' OR m.notes IS NOT NULL AND m.notes<>'')
            AND (?=1 OR u.user_id IS NOT NULL OR s.song_id=?)
            ORDER BY s.song_name,m.file_name,m.midi_id");
        $stmt->execute([StudioProgress::uid(),StudioProgress::adminPreview(StudioProgress::uid())?1:0,(int)(StudioProgress::starterSong(db())['song_id'] ?? 0)]);
        $availablePieces=$stmt->fetchAll(PDO::FETCH_ASSOC);
    }catch(Throwable $e){$availablePieces=[];}
}
?>
<?php include 'includes/header.php'; ?>

<link rel="stylesheet" href="<?= e(url_path('assets/css/sequencer.css').'?v='.filemtime(__DIR__.'/assets/css/sequencer.css')) ?>">
<section class="piano-page" id="piano-app" data-piece-id="<?= $requestedPieceId ?>" data-can-sequence="<?= $canSequence?'1':'0' ?>" data-pre-play="<?= $isPrePlayRoute?'1':'0' ?>" data-standalone-play="<?= $isStandalonePlayRoute?'1':'0' ?>" data-pre-play-url="<?= e(url_path('pre-play.php')) ?>" data-play-url="<?= e(url_path('play.php')) ?>" data-game-menu-url="<?= e(url_path('game.php')) ?>">
    <span id="disp-mode" hidden>Practice</span>
    <span id="disp-note" hidden>--</span>

    <header class="piano-hero studio-page-hero">
        <div class="studio-hero-main">
        <div class="piano-title-block studio-hero-copy">
            <p class="eyebrow"><?= $isPrePlayRoute?'Song Setup':($isStandalonePlayRoute?'Song Rhythm':'Piano') ?></p>
            <h1 class="section-title"><?= $isPrePlayRoute?'Prepare your song':($isStandalonePlayRoute?'Song Rhythm':'Piano Practice Studio') ?></h1>
        </div>

        <div class="piano-actions studio-hero-actions">
            <?php if($isPrePlayRoute): ?>
                <a class="btn secondary" href="<?= e($prePlayBackUrl) ?>"><?= e($prePlayBackLabel) ?></a>
            <?php elseif($isStandalonePlayRoute): ?>
                <a class="btn secondary" id="btn-edit-play-setup" href="<?= e(url_path('pre-play.php?' . http_build_query($songQuery + ['from' => $prePlaySource === 'songs' ? 'songs' : $prePlaySource]))) ?>">Song setup</a>
            <?php else: ?>
                <button class="btn secondary" id="btn-load-library" type="button"><?= psm_icon('music') ?> Load song</button>
                <a class="btn primary" id="btn-open-preplay" href="<?= e(url_path('pre-play.php'.($requestedPieceId?'?piece_id='.$requestedPieceId.'&from=piano':'?from=piano'))) ?>">Prepare to play</a>
                <?php if($studio['ready'] && $studio['gates']['midi']['allowed']): ?>
                <label for="global-midi-upload" class="btn secondary">Load MIDI</label>
                <input type="file" id="global-midi-upload" accept=".mid,.midi" hidden>
                <?php else: ?><a class="btn secondary studio-locked" href="<?= e(url_path('tutorial.php')) ?>" <?= studio_lock_attrs('MIDI import locked',studio_gate_message($studio['gates']['midi'])) ?>><?= psm_icon('lock') ?> Import MIDI · All lessons</a><?php endif; ?>
                <button class="btn secondary" id="btn-reset" type="button">Clear sheet</button>
            <?php endif; ?>
            <button class="btn primary" id="btn-midi" type="button">
                <span class="status-dot"></span>
                <span id="midi-status-text">Connect MIDI</span>
            </button>
        </div>
        </div>
        <nav class="tabs studio-hero-modes" id="main-tabs" aria-label="Piano mode"<?= ($isPrePlayRoute||$isStandalonePlayRoute)?' hidden':'' ?>>
            <button class="tab active" type="button" data-mode="practice">Practice</button>
            <button class="tab" type="button" data-mode="history">History</button>
            <?php if($canSequence): ?>
                <button class="tab" type="button" data-mode="sequencer">Sequencer</button>
            <?php else: ?>
                <button class="tab studio-locked" type="button" <?= studio_gate_attrs($studio['gates']['midi'],'Sequencer locked') ?>><?= psm_icon('lock') ?> Sequencer</button>
            <?php endif; ?>
        </nav>
    </header>

    <?php if($isPrePlayRoute): ?>
    <section class="preplay-setup preplay-with-ranking" aria-labelledby="preplay-title">
        <div class="preplay-setup-main">
        <div class="preplay-picker preplay-preview">
            <div>
                <p class="eyebrow">Song Rhythm · Step 2 of 2</p>
                <h2 id="preplay-title">Preview your song</h2>
                <p>Listen to the arrangement and select the tracks you want to play. Return to the song list to choose another piece.</p>
            </div>
        </div>
        <p class="preplay-instructions" id="preplay-instructions">Use Preview to listen before starting.</p>
        <button class="btn primary preplay-start" id="btn-start-game" type="button" hidden>Start playing</button>
        </div>
        <aside class="ranking-board preplay-ranking" id="preplay-ranking" data-api="<?= e(url_path('api/song_rankings.php')) ?>" data-ranking-url="<?= e(url_path('rankings.php')) ?>" data-private="<?= $ownedMidi?'1':'0' ?>">
            <div class="ranking-board-head"><div><p class="eyebrow">Song Rhythm</p><h3><?= psm_icon('star') ?> Top 5 players</h3></div></div>
            <p class="preplay-ranking-tracks" id="preplay-ranking-tracks"></p>
            <div class="ranking-table-wrap" id="preplay-ranking-results" aria-live="polite"><p class="ranking-empty"><?= $ownedMidi?'Private song · Personal results only.':'Load the song to view rankings.' ?></p></div>
            <a class="ranking-view-all" id="preplay-ranking-link" href="<?= e(url_path('rankings.php?game=song_rhythm&piece_id='.$requestedPieceId)) ?>" <?= $ownedMidi?'hidden':'' ?>>View full rankings <?= psm_icon('external') ?></a>
        </aside>
    </section>
    <?php endif; ?>

    <!-- Song loading banner (shown when piece_id is provided) -->
    <div id="song-load-banner" style="display:none; background:linear-gradient(90deg,#7c3aed22,#7c3aed11); border-left:4px solid var(--studio-accent); padding:10px 18px; font-size:0.9rem; align-items:center; gap:10px; flex-wrap:wrap;">
        <span id="song-load-banner-text">Loading song piece…</span>
        <span id="song-banner-stats" class="song-banner-stats"></span>
        <?php if (!$isStandalonePlayRoute && !$isPrePlayRoute): ?><button class="btn secondary danger" id="btn-unload-song" type="button" style="margin-left:auto" hidden><?= psm_icon('close') ?> Unload song</button><?php endif; ?>
    </div>

    <div class="piano-workspace">
        <main class="piano-main">
            <section id="view-active" class="view-panel active-view">
                <div class="piano-workspace-status" id="piano-workspace-status">
                    <strong id="piano-workspace-state">Free practice</strong>
                    <span id="piano-workspace-help">Play freely or load a song to practise.</span>
                </div>
                <div class="score-board">
                    <div class="stat-card song-info-card" id="song-info-panel" hidden>
                        <div class="song-info-head">
                            <div class="stat-label">Song</div>
                            <?php if (!$isStandalonePlayRoute && !$isPrePlayRoute): ?><button class="discard-song-btn" id="btn-discard-song" type="button" aria-label="Discard loaded song" title="Discard loaded song">×</button><?php endif; ?>
                        </div>
                        <strong id="song-title">No MIDI loaded</strong>
                        <div class="song-info-grid">
                            <span>Tracks</span><b id="song-track-count">0</b>
                            <span>Notes</span><b id="song-note-count">0</b>
                            <span>Length</span><b id="song-duration">0:00</b>
                        </div>
                    </div>

                    <div class="stat-card track-card" id="midi-player-controls" hidden>
                        <div class="track-card-head">
                            <div class="stat-label" id="song-session-label"><?= $isPrePlayRoute?'Choose tracks':'Practice tracks' ?></div>
                            <div id="track-batch-controls" class="mini-actions" hidden>
                                <button id="btn-tracks-enable-all" class="mini-btn" type="button">All</button>
                                <button id="btn-tracks-disable-all" class="mini-btn" type="button">None</button>
                            </div>
                        </div>

                        <div id="track-list-container" class="track-list" hidden></div>

                        <div class="track-options">

                            <label id="label-mute-others" class="check-row" hidden>
                                <input type="checkbox" id="mute-other-tracks">
                                Mute unselected tracks
                            </label>
                        </div>

                    </div>

                    <div class="stat-card play-live-card" id="play-live-panel" hidden>
                        <span>Score <strong id="live-raw-score">0</strong></span>
                        <span>Combo <strong id="live-combo">0×</strong></span>
                    </div>
                </div>

                <div class="piano-timeline" id="piano-timeline" hidden>
                    <?php if ($isStandalonePlayRoute): ?><output id="round-countdown" aria-live="polite" hidden></output><?php endif; ?>
                    <div class="piano-timeline-head">
                        <div class="piano-timeline-actions">
                            <label id="practice-flow-label" class="practice-flow-label">
                                <input id="practice-flow" type="checkbox" aria-describedby="practice-flow-help"> Step-by-step
                            </label>
                            <button id="btn-play-pause" class="btn primary" type="button" title="Play / Pause (Space or Esc)"><?= $isPrePlayRoute?'Preview':'Play' ?></button>
                            <label class="check-row midi-audio-toggle" id="practice-guide-label"><input type="checkbox" id="practice-guide" aria-label="Audio"> Audio</label>
                            <span class="piano-transport-shortcut">Space / Esc</span>
                            <button id="btn-transport-reset" class="btn secondary" type="button">Restart</button>
                            <button id="btn-cancel-attempt" class="btn secondary danger" type="button" hidden>Cancel attempt</button>
                        </div>
                        <span id="midi-time">0:00 / 0:00</span>
                    </div>
                    <p id="practice-flow-help" class="practice-flow-help">Step-by-step waits for the correct notes; otherwise follow the original tempo.</p>
                    <div class="piano-timeline-track" id="piano-timeline-track">
                        <div class="piano-loop-region" id="piano-loop-region" hidden></div>
                        <input type="range" id="midi-progress" min="0" max="100" value="0" step="0.01" aria-label="Song position. Click to seek or drag to select a loop in Practice.">
                    </div>
                    <div class="piano-loop-tools" id="piano-loop-tools">
                        <label class="check-row"><input type="checkbox" id="practice-loop"> Loop section</label>
                        <label>From (s) <input id="practice-loop-start" type="number" min="0" step="any" value="0"></label>
                        <label>To (s) <input id="practice-loop-end" type="number" min="0" step="any" value="0"></label>
                        <button id="practice-set-a" class="btn secondary" type="button">Set A</button>
                        <button id="practice-set-b" class="btn secondary" type="button">Set B</button>
                        <button id="practice-clear-loop" class="btn secondary" type="button">Clear loop</button>
                        <span class="piano-loop-tip">Click to seek · drag to loop · snaps to notes</span>
                    </div>
                    <div class="piano-judgement-row" id="piano-judgement-row" data-result="neutral">
                        <strong id="piano-hit-grade" class="piano-hit-grade" hidden></strong>
                        <div class="piano-judgement" id="piano-judgement" role="status" aria-live="polite">Play along to check timing and hold duration.</div>
                    </div>
                </div>
                <div class="practice-display-toolbar" id="practice-display-toolbar">
                    <div class="practice-display-options" role="group" aria-label="Practice display">
                        <button type="button" class="practice-display-btn active" data-practice-display="sheet" aria-pressed="true"><?= psm_icon('book') ?> Sheet music</button>
                        <button type="button" class="practice-display-btn" data-practice-display="falling" aria-pressed="false"><?= psm_icon('music') ?> Falling notes</button>
                    </div>
                    <span class="practice-display-help" id="practice-display-help">Read the score and follow the highlighted keys.</span>
                </div>
                <div id="sheet-hold-panel" class="sheet-hold-panel" hidden>
                    <div class="sheet-hold-header"><strong>Hold guide</strong><span>Release when the remaining-time bar empties.</span></div>
                    <div id="sheet-hold-gauges" class="sheet-hold-gauges"></div>
                    <span id="sheet-hold-empty" class="sheet-hold-empty">Press Play to see the note timers.</span>
                </div>
                <div class="visualizer" id="visualizer">
                    <div class="sheet-zoom-controls">
                        <button class="sheet-zoom-btn" id="btn-zoom-out" type="button">-</button>
                        <span class="sheet-zoom-label" id="sheet-zoom-level">100%</span>
                        <button class="sheet-zoom-btn" id="btn-zoom-in" type="button">+</button>
                    </div>
                    <div class="sheet-scroll-area" id="sheet-scroll-area">
                        <div id="playhead" class="playhead" hidden></div>
                        <div id="staff-container"></div>
                    </div>
                    <button id="sheet-follow-btn" class="sheet-follow-btn" type="button" aria-label="Jump to latest note" title="Jump to latest note" hidden>→</button>
                </div>
                <div class="falling-note-view" id="falling-note-view" hidden>
                    <div class="falling-note-toolbar">
                        <span id="falling-note-status" role="status">Load a song to begin.</span>
                        <label>Look ahead <select id="falling-note-speed"><option value="2">2 seconds</option><option value="4" selected>4 seconds</option><option value="6">6 seconds</option></select></label>
                    </div>
                    <div class="falling-note-field" id="falling-note-field">
                        <canvas id="falling-note-canvas" aria-label="Upcoming notes aligned with the piano keys"></canvas>
                    </div>
                    <div class="falling-note-legend">
                        <span><i class="falling-note-dot"></i> Upcoming</span>
                        <span><i class="falling-note-dot is-target"></i> Play now</span>
                        <?php foreach(['perfect'=>'Perfect','great'=>'Great','good'=>'Good','poor'=>'Poor','miss'=>'Miss'] as $grade=>$label): ?>
                            <span><i class="falling-note-dot is-<?= e($grade) ?>"></i> <?= e($label) ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>

            <section id="view-analysis" class="view-panel">
                <div class="analysis-header">
                    <h2>Performance Results</h2>
                    <?php if ($isStandalonePlayRoute): ?><a class="btn secondary" href="<?= e(url_path('game.php')) ?>">Return to Games</a><button type="button" class="btn primary" id="result-retry">Play again</button><?php endif; ?>
                    <p id="analysis-meta">Complete a song to see your results.</p>
                </div>

                <div class="analysis-grid" id="analysis-grid" hidden>
                    <div class="result-game-header">
                        <div class="result-rank-tile" id="an-rank-tile" data-rank="none">
                            <small id="an-score-caption">Final rank</small>
                            <strong id="an-score" class="game-rank">—</strong>
                        </div>
                        <div class="result-game-metrics">
                            <div class="result-game-metric"><small>Score</small><strong id="an-raw-score">0</strong></div>
                            <div class="result-game-metric"><small>Max combo</small><strong id="an-max-combo">0<span>×</span></strong></div>
                            <p class="result-combo-caption" id="an-combo-caption">Consecutive Perfect, Great and Good notes</p>
                        </div>
                    </div>
                    <p class="results-legacy-note" id="an-legacy-note" hidden></p>
                    <div class="analysis-chart-card result-judgements">
                        <h3>Judgements</h3>
                        <div class="result-distribution" id="an-grade-bar" aria-label="Distribution of note judgements"></div>
                        <div class="result-game-judgements">
                            <?php foreach (['perfect'=>'Perfect','great'=>'Great','good'=>'Good','poor'=>'Poor','miss'=>'Miss'] as $grade=>$label): ?>
                                <div class="result-game-judgement" data-grade="<?= e($grade) ?>">
                                    <small><?= e($label) ?></small>
                                    <strong id="an-grade-<?= e($grade) ?>">0</strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="result-extra-row"><span>Extra notes <b id="an-extra-count">0</b></span><span id="an-extra-penalty">0 pts deducted</span></div>
                        <details class="result-scoring-details">
                            <summary>How scoring works</summary>
                            <p class="analysis-tip" id="an-grade-help">Each note receives one final judgement based on timing, hold and release.</p>
                            <p class="analysis-tip">Perfect 100 · Great 80 · Good 60 · Poor 30 · Miss 0. Extra notes deduct 20 points each.</p>
                            <p class="analysis-tip">Ranks use the percentage of possible points earned: A+ 95–100, A 90–94, A− 85–89, B+ 80–84, B 75–79, B− 70–74, C+ 65–69, C 60–64, C− 55–59, D+ 50–54, D 45–49, D− 40–44, F below 40.</p>
                        </details>
                    </div>
                    <div class="analysis-chart-card result-improvement">
                        <h3>What to improve</h3>
                        <p id="an-improvement">Finish a song to receive feedback.</p>
                        <p class="analysis-tip">Use the replay below to review marked notes, then practise those sections.</p>
                    </div>
                </div>

                <div class="history-replay-panel" id="history-replay-panel" hidden>
                    <div class="history-replay-head">
                        <div>
                            <div class="stat-label">Replay</div>
                            <strong id="history-replay-title">Session replay</strong>
                        </div>
                        <button class="mini-btn" id="btn-history-replay-back" type="button">Return</button>
                    </div>
                    <div class="transport">
                        <button id="btn-history-replay-play" class="round-btn" type="button">Play</button>
                        <div class="transport-range history-replay-range">
                            <div class="history-replay-mistakes" id="history-replay-mistakes"></div>
                            <input type="range" id="history-replay-progress" min="0" max="100" value="0" step="0.1">
                            <span id="history-replay-time">0:00 / 0:00</span>
                        </div>
                    </div>
                    <label>Replay view <select id="replay-view"><option value="falling">Falling notes</option><option value="sheet">Sheet music</option></select></label>
                    <div class="falling-note-field replay-note-field"><canvas id="replay-falling" aria-label="Recorded falling notes"></canvas></div>
                    <div class="history-replay-sheet" id="history-replay-sheet" hidden>
                        <div class="history-replay-sheet-scroll" id="history-replay-sheet-scroll">
                            <div id="history-replay-playhead" class="playhead history-replay-playhead" hidden></div>
                            <div id="history-replay-staff"></div>
                        </div>
                    </div>
                </div>

                <div id="analysis-empty" class="empty-state-block">
                    <p>No analysis data yet.</p>
                </div>
            </section>

            <section id="view-history" class="view-panel">
                <div class="piano-history-heading">
                    <h2>Session History</h2>
                    <p id="history-range" role="status" aria-live="polite"></p>
                </div>
                <nav class="piano-history-pagination psm-pagination-top" id="history-pagination-top" aria-label="Session history pages, top" hidden>
                    <label class="piano-history-page-size-top" for="history-page-size-top">Show
                        <select id="history-page-size-top" aria-label="Session history items per page">
                            <option value="5">5</option><option value="10" selected>10</option><option value="all">All</option>
                        </select>
                    </label>
                    <button type="button" class="btn secondary" id="history-prev-top" aria-label="Previous page"><?= psm_icon('chevron-left') ?><span>Previous</span></button>
                    <div class="piano-history-pages-top" id="history-pages-top"></div>
                    <button type="button" class="btn secondary" id="history-next-top" aria-label="Next page"><span>Next</span><?= psm_icon('chevron-right') ?></button>
                </nav>
                <div class="history-list" id="history-list">
                    <p class="empty-state">No sessions saved yet.</p>
                </div>
                <nav class="piano-history-pagination" id="history-pagination" aria-label="Session history pages, bottom" hidden>
                    <label class="piano-history-page-size" for="history-page-size">Show
                        <select id="history-page-size" aria-label="Session history items per page">
                            <option value="5">5</option><option value="10" selected>10</option><option value="all">All</option>
                        </select>
                    </label>
                    <button type="button" class="btn secondary" id="history-prev" aria-label="Previous page"><?= psm_icon('chevron-left') ?><span>Previous</span></button>
                    <div class="piano-history-pages" id="history-pages"></div>
                    <button type="button" class="btn secondary" id="history-next" aria-label="Next page"><span>Next</span><?= psm_icon('chevron-right') ?></button>
                </nav>
            </section>
        </main>

        <footer class="piano-wrapper">
            <div class="piano-keys-area" id="piano-keys-area">
                <button class="scroll-zone scroll-zone-left" id="scroll-zone-left" type="button" aria-label="Scroll piano left">&lt;</button>
                <div class="piano-container" id="piano-container"></div>
                <button class="scroll-zone scroll-zone-right" id="scroll-zone-right" type="button" aria-label="Scroll piano right">&gt;</button>
            </div>

            <div class="piano-controls" id="piano-controls">
                <div class="volume-controls">
                    <button class="btn secondary volume-mute-btn" id="btn-mute" type="button" aria-label="Mute piano" aria-pressed="false" title="Mute/Unmute"><?= psm_icon('volume') ?></button>
                    <input type="range" id="volume-slider" min="0" max="100" value="100" step="1" aria-label="Piano volume">
                    <span class="volume-label" id="volume-level">100%</span>
                </div>
                <button class="btn secondary" id="btn-keybinds" type="button">Key Binds</button>
                <label class="check-row"><input type="checkbox" id="show-labels" checked> Show labels</label>
                <label class="check-row"><input type="checkbox" id="toggle-staff-labels" checked> Sheet labels</label>

                <div class="mode-toggle-group" id="piano-mode-toggle">
                    <button class="mode-toggle-btn active" id="btn-mode-full" type="button" data-pmode="full">Full 88-Key</button>
                    <button class="mode-toggle-btn" id="btn-mode-fold" type="button" data-pmode="fold">Octave Fold</button>
                </div>

                <div class="octave-controls">
                    <button class="btn secondary" id="btn-octave-down" type="button">Oct -</button>
                    <span class="octave-indicator" id="disp-octave">4</span>
                    <button class="btn secondary" id="btn-octave-up" type="button">Oct +</button>
                </div>
            </div>
        </footer>
    </div>
    <?php if($canSequence): include __DIR__.'/includes/sequencer.php'; endif; ?>
</section>

<div class="modal-overlay" id="modal-session">
    <div class="modal">
        <h2 id="modal-title">Session Saved</h2>
        <div class="session-stats">
            <p>Total Notes: <strong id="stat-total">0</strong></p>
            <p>Duration: <strong id="stat-duration">0s</strong></p>
        </div>
        <div class="modal-actions">
            <button class="btn primary" id="btn-modal-close" type="button">Close</button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="modal-keybinds">
    <div class="modal modal-wide">
        <button type="button" class="kb-modal-close" aria-label="Close keyboard binds" title="Close" style="position:absolute; top:8px; right:8px; z-index:1; min-width:44px; min-height:44px; padding:0; display:flex; align-items:center; justify-content:center; background:none; border:none; border-radius:8px; font-size:24px; line-height:1; cursor:pointer; color:var(--studio-muted);"><span aria-hidden="true" style="pointer-events:none;">&times;</span></button>
        <h2>Configure Keyboard Binds</h2>
        <div class="kb-preset-row" role="radiogroup" aria-label="Keybind preset">
            <label class="kb-preset"><input type="radio" name="kb-preset" value="single"> Preset 1 · Single-hand</label>
            <label class="kb-preset"><input type="radio" name="kb-preset" value="double"> Preset 2 · Two-hand</label>
            <label class="kb-preset"><input type="radio" name="kb-preset" value="custom"> Preset 3 · Custom</label>
        </div>
        <p class="kb-hint">Preset 1 covers C4–B4 on the home row; Preset 2 spans C3–B4 across two hands. Built-in presets are fixed — switch to Custom to make your own. Click a field, press a key (Backspace clears; Tab, Shift, Esc and F-keys can't be bound), then press Save to keep changes.</p>
        <div id="keybinds-grid" class="keybinds-grid"></div>
        <div class="modal-actions">
            <button class="btn secondary modal-reset modal-reset-left" id="btn-keybinds-reset" type="button" title="Load factory binds from a preset into Custom">Load Preset</button>
            <button class="btn secondary" id="btn-keybinds-cancel" type="button">Cancel</button>
            <button class="btn primary" id="btn-keybinds-save" type="button">Save</button>
        </div>
    </div>
</div>

<dialog class="logout-confirm-dialog" id="keybindsResetDialog" aria-labelledby="keybindsResetTitle">
    <div class="logout-confirm-content">
        <p class="logout-confirm-eyebrow">KEYBINDS</p>
        <h2 id="keybindsResetTitle">Load preset into Custom?</h2>
        <p>Load factory binds from which preset? Your custom binds will be replaced.</p>
        <div class="logout-confirm-actions">
            <button class="logout-confirm-submit" type="button" data-reset-preset="single">Preset 1 · Single-hand</button>
            <button class="logout-confirm-submit" type="button" data-reset-preset="double">Preset 2 · Two-hand</button>
            <button class="logout-confirm-cancel" type="button" data-reset-cancel>Cancel</button>
        </div>
    </div>
</dialog>

<div class="modal-overlay" id="modal-multitrack">
    <div class="modal">
        <h2>Multi-track MIDI Detected</h2>
        <p>Select which tracks to display after loading.</p>
        <div class="modal-actions">
            <button class="btn secondary" id="btn-multitrack-cancel" type="button">Cancel</button>
            <button class="btn primary" id="btn-multitrack-continue" type="button">Continue</button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="modal-play-session">
    <div class="modal">
        <h2>Start Play Session?</h2>
        <p>Match each note's timing and release to earn Perfect (100), Great (80), Good (60), Poor (30) or Miss (0) points. Extra notes deduct 20 points. Finish the arrangement to save your score, rank and max combo.</p>
        <div class="modal-actions">
            <button class="btn secondary" id="btn-play-session-cancel" type="button">Not Now</button>
            <button class="btn primary" id="btn-play-session-start" type="button">Start Session</button>
        </div>
    </div>
</div>

<dialog class="piano-library-dialog" id="piano-library-dialog" aria-labelledby="piano-library-title">
    <div class="piano-library-body">
        <p class="eyebrow">SONG LIBRARY</p>
        <h2 id="piano-library-title">Load a song</h2>
        <?php if($availablePieces): ?>
            <p>Choose an unlocked song version.</p>
            <label for="piano-library-filter">Search songs</label>
            <input id="piano-library-filter" type="search" placeholder="Search by song or version" autocomplete="off">
            <label for="piano-library-piece">Song version</label>
            <select id="piano-library-piece" size="7">
                <?php foreach($availablePieces as $piece): ?>
                    <option value="<?= (int)$piece['midi_id'] ?>"><?= e($piece['song_name'].' — '.$piece['file_name'].(!empty($piece['difficulty'])?' · '.$piece['difficulty']:'')) ?></option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <p><?= !$studio['gates']['song']['allowed']?e(studio_gate_message($studio['gates']['song'])):'No unlocked song versions are available yet. Browse the collection to unlock one.' ?></p>
        <?php endif; ?>
        <div class="modal-actions">
            <button type="button" class="btn secondary" id="piano-library-close">Cancel</button>
            <a class="btn secondary" href="<?= e(url_path('songs.php')) ?>">Browse collection</a>
            <?php if($availablePieces): ?><button type="button" class="btn primary" id="piano-library-load">Load song</button><?php endif; ?>
        </div>
    </div>
</dialog>
<?php if ($isStandalonePlayRoute): ?><script src="<?= e(url_path('assets/js/studio-round.js').'?v='.filemtime(__DIR__.'/assets/js/studio-round.js')) ?>"></script><?php endif; ?>
<?php include 'includes/footer.php'; ?>
