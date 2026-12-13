<?php
// Only data from the already-authorized activity row reaches the player.
$replayEvents = [];
foreach (activity_array($details['events'] ?? null) as $event) {
    if (!is_array($event)) continue;
    $midi = $event['midi'] ?? null;
    $start = activity_number($event['timestamp_ms'] ?? null);
    $length = activity_number($event['duration_ms'] ?? null);
    if (!is_numeric($midi) || (float)$midi !== (float)(int)$midi || $midi < 0 || $midi > 127 || $start === null || $length === null || $length <= 0) continue;
    $velocity = activity_number($event['velocity'] ?? null);
    $replayEvents[] = ['midi'=>(int)$midi,'timestamp_ms'=>(float)$start,'duration_ms'=>(float)$length,'velocity'=>$velocity===null?80:max(1,min(127,(float)$velocity))];
}
$replayAnalysis = [];
foreach (activity_array($details['analysis'] ?? null) as $event) {
    if (is_array($event)) $replayAnalysis[] = $event;
}
$replayPayload = ['events'=>$replayEvents,'analysis'=>$replayAnalysis,'duration_ms'=>activity_number($summary['duration_ms'] ?? null) ?? (($seconds ?? 0)*1000)];
?>
<section class="history-replay-panel saved-piano-replay" id="saved-piano-replay" aria-label="Recorded piano performance">
    <div class="history-replay-head">
        <div><div class="stat-label">Replay</div><strong>Session replay</strong></div>
    </div>
    <?php if (!$replayEvents): ?>
        <p class="history-note">No recorded piano input is available for this session.</p>
    <?php else: ?>
        <div class="transport">
            <button id="saved-replay-play" class="round-btn" type="button">Play</button>
            <div class="transport-range history-replay-range">
                <div class="history-replay-mistakes" id="saved-replay-mistakes" aria-hidden="true"></div>
                <input type="range" id="saved-replay-progress" min="0" max="100" value="0" step="0.1" aria-label="Replay position">
                <span id="saved-replay-time">0:00 / 0:00</span>
            </div>
        </div>
        <label>Replay view <select id="saved-replay-view"><option value="falling">Falling notes</option><option value="sheet">Sheet music</option></select></label>
        <div class="falling-note-field replay-note-field"><canvas id="saved-replay-falling" aria-label="Recorded falling notes"></canvas></div>
        <div class="history-replay-sheet" id="saved-replay-sheet" hidden>
            <div class="history-replay-sheet-scroll" id="saved-replay-sheet-scroll">
                <div class="playhead history-replay-playhead" id="saved-replay-playhead" hidden></div>
                <div id="saved-replay-staff"></div>
            </div>
        </div>
        <div class="piano-wrapper saved-replay-piano">
            <div class="piano-keys-area">
                <button class="scroll-zone scroll-zone-left" id="saved-replay-left" type="button" aria-label="Scroll piano left">&lt;</button>
                <div class="piano-container" id="saved-replay-keyboard" aria-label="Recorded piano keys"></div>
                <button class="scroll-zone scroll-zone-right" id="saved-replay-right" type="button" aria-label="Scroll piano right">&gt;</button>
            </div>
        </div>
        <p class="history-note">Hear the notes you actually played, including wrong and extra notes. The sheet view shows the recorded input as approximate notation.</p>
        <p id="saved-replay-status" role="status" aria-live="polite"></p>
        <script type="application/json" id="saved-replay-data"><?= json_encode($replayPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?></script>
    <?php endif; ?>
</section>
