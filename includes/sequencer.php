<section id="sequencer-panel" class="seq-panel" data-project-limit="<?= StudioProgress::slots(db(),StudioProgress::uid(),'project_slot') ?>" data-user-id="<?= (int)StudioProgress::uid() ?>" hidden aria-label="MIDI sequencer">
    <div class="seq-heading">
        <div><p class="eyebrow">Composition</p><h2>Piano roll</h2><p class="seq-muted">Compose with colour-coded instruments and export your own MIDI.</p></div>
        <div class="seq-actions">
            <button type="button" class="btn secondary" id="seq-new">New</button>
            <label class="btn secondary" for="seq-import">Import MIDI</label><input type="file" id="seq-import" accept=".mid,.midi,audio/midi" hidden>
            <button type="button" class="btn secondary" id="seq-copy">Copy loaded song</button>
            <button type="button" class="btn primary" id="seq-export"><?= psm_icon('upload') ?> Export MIDI</button>
        </div>
    </div>
    <div class="seq-project">
        <label>Project name <input id="seq-name" type="text" maxlength="80" value="Untitled"></label>
        <button type="button" class="btn secondary" id="seq-save">Save project</button>
        <label>Saved projects <select id="seq-saved"><option value="">Choose project</option></select></label>
        <button type="button" class="btn secondary" id="seq-open">Open</button>
        <button type="button" class="btn secondary danger" id="seq-delete-project">Delete</button>
        <span id="seq-save-status" class="seq-muted" role="status">Saved on this browser only</span>
    </div>
    <div class="seq-toolbar">
        <div class="seq-actions">
            <button type="button" class="btn primary" id="seq-play"><?= psm_icon('play') ?> Play</button>
            <button type="button" class="btn secondary" id="seq-stop">Stop</button>
            <label class="seq-check"><input id="seq-loop" type="checkbox" checked> Loop</label>
            <span id="seq-position" class="seq-time" aria-live="off">1.1</span>
            <label>Volume <input type="range" id="seq-volume" min="0" max="100" value="85" aria-label="Sequencer volume"></label>
        </div>
        <label>BPM <input type="number" id="seq-bpm" min="30" max="300" value="120"></label>
        <label>Snap <select id="seq-snap"><option value="0.25">1/16</option><option value="0.5">1/8</option><option value="1">1/4</option><option value="2">1/2</option><option value="0.3333333333333333">Triplet</option></select></label>
        <label>Length <select id="seq-length"><option value="0.25">1/16</option><option value="0.5">1/8</option><option value="1" selected>1/4</option><option value="2">1/2</option><option value="4">Whole</option></select></label>
        <label>Bars <input type="number" id="seq-bars" min="1" max="256" value="8"></label>
        <label>Zoom <select id="seq-zoom" title="Ctrl + plus/minus to zoom; Ctrl + 0 to reset"><option value="16">25%</option><option value="24">38%</option><option value="32">50%</option><option value="40">63%</option><option value="48">75%</option><option value="64" selected>100%</option><option value="80">125%</option><option value="100">156%</option><option value="128">200%</option><option value="160">250%</option><option value="200">313%</option></select></label>
        <div class="seq-actions">
            <button type="button" class="btn secondary" id="seq-undo">Undo</button><button type="button" class="btn secondary" id="seq-redo">Redo</button>
            <button type="button" class="btn secondary" id="seq-quantize">Quantize instrument</button>
        </div>
    </div>
    <div class="seq-trackbar">
        <label><span id="seq-instrument-swatch" class="seq-instrument-swatch" aria-hidden="true"></span> Instrument <select id="seq-program"></select></label>
        <label class="seq-check"><input id="seq-mute" type="checkbox"> Mute instrument</label>
        <div id="seq-instrument-palette" class="seq-instrument-palette" aria-label="Instruments in this arrangement"></div>
    </div>
    <div class="seq-roll" id="seq-roll" tabindex="0" aria-label="Piano roll note grid. Use the note controls below for keyboard editing.">
        <div class="seq-grid" id="seq-grid">
            <div class="seq-corner">Pitch</div><div class="seq-ruler" id="seq-ruler"></div>
            <div class="seq-keys" id="seq-keys"></div><div class="seq-lanes" id="seq-lanes"><div id="seq-notes"></div><div id="seq-playhead" class="seq-playhead"></div></div>
        </div>
    </div>
    <p class="seq-muted seq-instructions">Left-click to draw or select a note. Right-click to delete. Drag to move or resize at the right edge. Ctrl + plus/minus to zoom; Ctrl + 0 to reset. Choose an instrument to draw in its colour. All visible notes can be edited directly.</p>
    <div class="seq-inspector">
        <label>Note <select id="seq-selected"><option value="">Select a note</option></select></label>
        <label>Pitch <input type="number" id="seq-pitch" min="0" max="127" value="60"></label>
        <label>Beat <input type="number" id="seq-beat" min="0" max="1023.75" step="0.01" value="0"></label>
        <label>Duration <input type="number" id="seq-duration" min="0.03125" max="1024" step="0.01" value="1"></label>
        <label>Velocity <input type="number" id="seq-velocity" min="1" max="127" value="90"></label>
        <button type="button" class="btn secondary" id="seq-add-note">Add note</button>
        <button type="button" class="btn secondary" id="seq-apply-note">Apply</button>
        <button type="button" class="btn secondary danger" id="seq-delete-note">Delete note</button>
        <button type="button" class="btn primary" id="seq-practice">Load into Piano</button>
    </div>
    <p class="seq-muted" id="seq-status" role="status">4/4 grid · Synthesized instrument previews · MIDI export preserves instrument programs.</p>
</section>
