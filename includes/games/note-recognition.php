<section id="gm-recognition" class="gm-section">
    <div id="gr-settings" class="game-settings-panel">
        <?php $roundKey='recognition'; include __DIR__.'/difficulty.php'; ?>
        <button class="btn primary game-start-btn" id="gr-start" type="button">Start Game</button>
    </div>

    <div id="gr-active" class="game-active-area" hidden>
        <div class="round-hud" aria-label="Live score">
            <span>Score <b id="gr-points">0</b></span>
            <span>Combo <b id="gr-combo">0×</b></span>
            <small id="gr-beat"></small>
        </div>

        <div class="mini-note-card" id="gr-card">
            <div class="mini-card-meta"><span id="gr-progress">Card 1 / 10</span><button class="btn secondary mini-pause-btn" id="gr-pause" type="button">Pause</button></div>
            <p class="mini-card-instruction">Play the note on the staff</p>
            <div id="gr-staff-el" class="mini-staff"></div>
            <p id="gr-hint" class="mini-card-hint" aria-live="polite"></p>
        </div>
        <div class="gr-piano-wrap mini-piano-wrap">
            <div class="piano-container" id="gr-piano"></div>
        </div>
    </div>

    <div id="gr-end" class="game-end-screen" hidden>
        <div class="game-end-card">
            <h3>Session Complete</h3>
            <div class="round-report" id="gr-report"></div>
            <div class="game-end-stats">
                <div class="game-end-stat"><span class="game-end-val" id="gre-time">--</span><span class="game-end-lbl">Total Time</span></div>
                <div class="game-end-stat"><span class="game-end-val" id="gre-avg">--</span><span class="game-end-lbl">Avg/Card</span></div>
                <div class="game-end-stat"><span class="game-end-val" id="gre-solved">--</span><span class="game-end-lbl">Cards Solved</span></div>
            </div>
            <div class="game-end-actions">
                <button class="btn secondary" id="gr-return" type="button">Return to Games</button>
                <button class="btn secondary" id="gr-back" type="button">Choose difficulty</button>
                <button class="btn primary" id="gr-replay" type="button">Play Again</button>
            </div>
        </div>
    </div>
</section>
