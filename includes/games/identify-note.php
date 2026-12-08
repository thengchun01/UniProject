<section id="gm-identify" class="gm-section">


    <div id="gi-settings" class="game-settings-panel">
        <?php $roundKey='identify'; include __DIR__.'/difficulty.php'; ?>
        <button class="btn primary game-start-btn" id="gi-start" type="button">Start</button>
    </div>

    <div id="gi-active" class="game-active-area" hidden>
        <div class="round-hud" aria-label="Live score">
            <span>Score <b id="gi-points">0</b></span>
            <span>Combo <b id="gi-combo">0×</b></span>
            <small id="gi-beat"></small>
        </div>

        <div class="mini-note-card" id="gi-card">
            <div class="mini-card-meta"><span id="gi-progress">Card 1 / 10</span><button class="btn secondary mini-pause-btn" id="gi-pause" type="button">Pause</button></div>
            <p class="mini-card-instruction">Find this note on the piano</p>
            <div class="mini-note-name" id="gi-note-name"></div>
            <p id="gi-hint" class="mini-card-hint" aria-live="polite"></p>
        </div>
        <div class="mini-piano-wrap">
            <div class="piano-container" id="gi-piano-keys"></div>
        </div>
    </div>
    </div>

    <div id="gi-end" class="game-end-screen" hidden>
        <div class="game-end-card">
            <h3>Round Complete</h3>
            <div class="round-report" id="gi-report"></div>
            <div class="game-end-stats">
                <div class="game-end-stat"><span class="game-end-val" id="gie-time">--</span><span class="game-end-lbl">Time</span></div>
                <div class="game-end-stat"><span class="game-end-val" id="gie-score">--</span><span class="game-end-lbl">Correct</span></div>
                <div class="game-end-stat"><span class="game-end-val" id="gie-acc">--</span><span class="game-end-lbl">Accuracy</span></div>
            </div>
            <div class="game-end-actions">
                <button class="btn secondary" id="gi-return" type="button">Return to Games</button>
                <button class="btn secondary" id="gi-back" type="button">Choose difficulty</button>
                <button class="btn primary" id="gi-replay" type="button">Play Again</button>
            </div>
        </div>
    </div>
</section>
