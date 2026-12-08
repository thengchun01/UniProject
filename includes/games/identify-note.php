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

        <div class="gi-prompt" id="gi-prompt">
            <div class="gi-prompt-label" id="gi-prompt-label">Identify this note</div>
            <div id="gi-staff-el" class="gi-staff-box" hidden></div>
            <div id="gi-piano-prompt" class="gi-piano-box" hidden>
                <div class="piano-container" id="gi-piano-keys"></div>
            </div>
        </div>

        <div class="gi-roulette-wrap">
            <div class="gi-roulette" id="gi-roulette"></div>
            <div class="gi-hint" id="gi-hint"></div>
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
                <button class="btn secondary" id="gi-back" type="button">Choose difficulty</button>
                <button class="btn primary" id="gi-replay" type="button">Play Again</button>
            </div>
        </div>
    </div>
</section>
