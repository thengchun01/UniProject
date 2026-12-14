(function () {
    "use strict";

    const START_NOTE = 21;
    const END_NOTE = 108;
    const NOTE_NAMES = ["C", "C#", "D", "D#", "E", "F", "F#", "G", "G#", "A", "A#", "B"];
    const PERFECT_TIMING_WINDOW_MS = 1000;
    const IS_TOUCH = "ontouchstart" in window || navigator.maxTouchPoints > 0;
    const DEFAULT_KEY_MAP = {
        c: 60, f: 61, v: 62, g: 63, b: 64, n: 65,
        j: 66, m: 67, k: 68, ",": 69, l: 70, ".": 71
    };

    let keyWidthWhite = 40;
    let keyWidthBlack = 24;
    let synth = null;
    let audioReady = false;
    let currentKeyMap = loadKeyMap();

    function $(id) {
        return document.getElementById(id);
    }

    function show(el, visible) {
        if (el) el.hidden = !visible;
    }

    function newSessionId() {
        return window.crypto?.randomUUID?.() || Date.now().toString(36) + "-" + Math.random().toString(36).slice(2);
    }

    function syncActivityToDatabase(payload, target) {
        if (!window.PSM_CONFIG?.isLoggedIn || !window.PSM_CONFIG?.apiBase || !payload) return;
        
        // Game activity is saved together with XP by the score endpoint.
        if (payload.activity_type !== "GAME") fetch(window.PSM_CONFIG.apiBase + "/save_activity.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(payload)
        }).catch(() => {});
        
        // If it's a game, also submit to the new XP system
        if (payload.activity_type === "GAME" && payload.mode_key) {
            let gameKey = "recognition";
            if (payload.mode_key.includes("identify")) gameKey = "identify";
            
            const scorePayload = {
                ...payload,
                session_id: payload.session_id || newSessionId(),
                game_key: gameKey,
                score: payload.score || 0,
                accuracy: payload.accuracy || 0,
                duration: payload.duration_seconds || 0
            };
            
            StudioRound.saveResult(target, window.PSM_CONFIG.apiBase + "/save_game_score.php", scorePayload, data => {
                showGameXpToast(data.xp_gained, data.level_up, data.level, data.new_high_score);
                if (data.tokens_gained > 0 && window.PSMModal) PSMModal.toast('+'+data.tokens_gained+' Music Tokens','success');
            });
        }
    }

    function showGameXpToast(xp, levelUp, newLevel, newHighScore) {
        let toast = document.getElementById('gameXpToast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'gameXpToast';
            toast.className = 'xp-toast';
            document.body.appendChild(toast);
        }
        
        let html = `+${xp} XP Earned!`;
        if (newHighScore) html += `<br><span style="font-size:13px; color:#ffd700;">New High Score!</span>`;
        if (levelUp) {
            toast.classList.add('level-up');
            html += `<br><span style="font-size:20px;">Level Up! You are now Level ${newLevel}</span>`;
        } else {
            toast.classList.remove('level-up');
        }
        
        toast.innerHTML = html;
        toast.classList.add('show');
        
        setTimeout(() => toast.classList.remove('show'), 5000);
    }

    function midiName(midi) {
        return NOTE_NAMES[midi % 12] + (Math.floor(midi / 12) - 1);
    }

    function isBlackKey(midi) {
        return NOTE_NAMES[midi % 12].includes("#");
    }

    function getVexFlow() {
        return window.VexFlow || (window.Vex && window.Vex.Flow) || null;
    }

    function getMidiCtor() {
        return window.Midi || (window.TonejsMidi && window.TonejsMidi.Midi) || null;
    }

    function formatTime(seconds) {
        if (!Number.isFinite(seconds)) return "0:00";
        const min = Math.floor(seconds / 60);
        const sec = Math.floor(seconds % 60).toString().padStart(2, "0");
        return min + ":" + sec;
    }

    function vfKeyForMidi(midi) {
        const name = NOTE_NAMES[midi % 12].toLowerCase();
        let octave = Math.floor(midi / 12) - 1;
        if (octave >= 6) octave = 5;
        if (octave <= 3) octave = 4;
        return {
            key: name.replace("#", "") + "/" + octave,
            sharp: name.includes("#")
        };
    }

    function finiteNumber(value, fallback = 0) {
        const number = Number(value);
        return Number.isFinite(number) ? number : fallback;
    }

    function numericOrNull(value) {
        const number = Number(value);
        return Number.isFinite(number) ? number : null;
    }

    function getMidiTimingInfo(midi) {
        const timeSignature = midi?.header?.timeSignatures?.[0]?.timeSignature || [4, 4];
        const numerator = Math.max(1, finiteNumber(timeSignature[0], 4));
        const denominator = Math.max(1, finiteNumber(timeSignature[1], 4));
        return {
            ppq: Math.max(1, finiteNumber(midi?.header?.ppq || midi?.header?.PPQ, 480)),
            bpm: Math.max(1, finiteNumber(midi?.header?.tempos?.[0]?.bpm, 120)),
            numerator,
            denominator,
            measureBeats: numerator * (4 / denominator)
        };
    }

    function noteStartBeat(note, timing) {
        const ticks = numericOrNull(note.ticks);
        if (ticks !== null) return ticks / timing.ppq;
        return finiteNumber(note.time, 0) * timing.bpm / 60;
    }

    function noteLengthBeats(note, timing) {
        const durationTicks = numericOrNull(note.durationTicks);
        if (durationTicks !== null) return Math.max(0.25, durationTicks / timing.ppq);
        return Math.max(0.25, finiteNumber(note.duration, 0.12) * timing.bpm / 60);
    }

    function quantizeBeats(beats) {
        return Math.max(0.25, Math.round(finiteNumber(beats, 0.25) * 4) / 4);
    }

    function quantizeBeatPosition(beats) {
        return Math.max(0, Math.round(finiteNumber(beats, 0) * 4) / 4);
    }

    function durationPiecesForBeats(beats, maxBeats) {
        const pieces = [
            { beats: 4, duration: "w" },
            { beats: 2, duration: "h" },
            { beats: 1, duration: "q" },
            { beats: 0.5, duration: "8" },
            { beats: 0.25, duration: "16" }
        ];
        const limit = Math.max(0.25, maxBeats || beats);
        return pieces.find(piece => piece.beats <= beats + 0.001 && piece.beats <= limit + 0.001) || pieces[pieces.length - 1];
    }

    function buildRhythmicGroups(notes) {
        const groups = [];
        notes.slice().sort((a, b) => (a.beat ?? a.time ?? 0) - (b.beat ?? b.time ?? 0) || a.midi - b.midi).forEach((note, index) => {
            const beat = finiteNumber(note.beat, Number.isFinite(note.time) ? note.time : index);
            const last = groups[groups.length - 1];
            if (last && Math.abs(beat - last.beat) < 0.05) {
                const vf = vfKeyForMidi(note.midi);
                if (!last.keys.includes(vf.key)) {
                    last.keys.push(vf.key);
                    if (vf.sharp) last.accidentals.push(last.keys.length - 1);
                }
                last.notes.push(note);
                last.durationBeats = Math.max(last.durationBeats, quantizeBeats(note.durationBeats || 1));
                last.label = last.notes.map(item => item.name || midiName(item.midi)).join(" ");
            } else {
                const vf = vfKeyForMidi(note.midi);
                groups.push({
                    beat,
                    time: finiteNumber(note.time, beat),
                    durationBeats: quantizeBeats(note.durationBeats || 1),
                    keys: [vf.key],
                    accidentals: vf.sharp ? [0] : [],
                    notes: [note],
                    label: note.name || midiName(note.midi)
                });
            }
        });
        return groups;
    }

    function pushRhythmToken(measures, beat, durationBeats, sourceEvent, measureBeats) {
        let cursor = quantizeBeatPosition(beat);
        let remaining = quantizeBeats(durationBeats);
        let firstPiece = true;
        while (remaining > 0.001) {
            const measureIndex = Math.max(0, Math.floor(cursor / measureBeats));
            const beatInMeasure = cursor - measureIndex * measureBeats;
            const available = measureBeats - beatInMeasure;
            const piece = durationPiecesForBeats(remaining, available);
            while (measures.length <= measureIndex) measures.push([]);
            measures[measureIndex].push({
                duration: piece.duration + (sourceEvent ? "" : "r"),
                beats: piece.beats,
                rest: !sourceEvent,
                event: firstPiece ? sourceEvent : null
            });
            cursor += piece.beats;
            remaining = Math.max(0, remaining - piece.beats);
            firstPiece = false;
        }
        return cursor;
    }

    function buildRhythmicMeasures(notes, options = {}) {
        const measureBeats = options.measureBeats || 4;
        const groups = buildRhythmicGroups(notes);
        const measures = [];
        let cursor = 0;
        groups.forEach(group => {
            const startBeat = quantizeBeatPosition(group.beat);
            if (startBeat > cursor + 0.001) {
                cursor = pushRhythmToken(measures, cursor, startBeat - cursor, null, measureBeats);
            }
            cursor = pushRhythmToken(measures, Math.max(cursor, startBeat), group.durationBeats, group, measureBeats);
        });
        const minimumMeasures = options.minimumMeasures || 3;
        while (measures.length < minimumMeasures) measures.push([]);
        measures.forEach((measure, index) => {
            const total = measure.reduce((sum, token) => sum + token.beats, 0);
            if (total < measureBeats - 0.001) {
                pushRhythmToken(measures, index * measureBeats + total, measureBeats - total, null, measureBeats);
            }
        });
        return measures;
    }

    async function initAudio() {
        if (!window.Tone) return false;
        if (audioReady) {
            if (Tone.context && Tone.context.state === "suspended") {
                try { await Tone.context.resume(); } catch (e) {}
            }
            return true;
        }
        await Tone.start();
        synth = new Tone.PolySynth(Tone.Synth, {
            oscillator: { type: "amtriangle" },
            envelope: { attack: 0.01, decay: 0.1, sustain: 0.55, release: 1.2 }
        }).toDestination();
        audioReady = true;
        try { window.dispatchEvent(new Event("psm-audio-ready")); } catch (e) {}
        return true;
    }

    function loadKeyMap() {
        // Shared preset engine (single source of truth); the piano page
        // defaults to the single-hand preset until the user picks one.
        try {
            if (window.PianoCore && typeof PianoCore.getKeybindMap === "function") {
                return PianoCore.getKeybindMap("single");
            }
        } catch (e) {}
        try {
            const stored = localStorage.getItem("pianoKeyBinds");
            if (stored) return JSON.parse(stored);
        } catch (e) {}
        return { ...DEFAULT_KEY_MAP };
    }

    function saveKeyMap() {
        try { localStorage.setItem("pianoKeyBinds", JSON.stringify(currentKeyMap)); } catch (e) {}
        // Mark the write unconfirmed until a push succeeds, so a quick
        // navigation afterwards cannot lose it to the older server copy.
        try { window.PianoCore?.markKeybindsPending?.(); } catch (e) {}
    }

    function activeKeybindPreset() {
        try {
            if (window.PianoCore && typeof PianoCore.getKeybindPresetId === "function") {
                return PianoCore.getKeybindPresetId() || "single";
            }
        } catch (e) {}
        return "single";
    }

    function syncPresetRadio() {
        const active = activeKeybindPreset();
        document.querySelectorAll('input[name="kb-preset"]').forEach(radio => {
            radio.checked = radio.value === active;
        });
    }

    function pushSettingsToServer() {
        if (!window.PSM_CONFIG?.isLoggedIn || !window.PSM_CONFIG?.apiBase) return Promise.resolve(false);
        let preset = null;
        try {
            preset = window.PianoCore?.getKeybindPresetId?.() || null;
        } catch (e) {}
        const payload = { keybinds: { ...currentKeyMap }, keybindPreset: preset };
        return fetch(window.PSM_CONFIG.apiBase + "/save_settings.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ settings: payload }),
            // Survive navigation so a save followed by a quick page change
            // still reaches the server.
            keepalive: true
        }).then((response) => {
            // HTTP errors (404/500 HTML pages) must NOT count as success.
            if (!response || !response.ok) throw new Error("settings save failed");
            return response.json();
        }).then((data) => !!(data && data.success)).catch(() => false)
        .then((ok) => {
            // Refresh the in-page snapshot so later server-first reads (e.g.
            // reopening the modal) see what was just saved instead of the
            // copy rendered at page load. Playing already uses currentKeyMap.
            try {
                if (window.PSM_CONFIG) {
                    window.PSM_CONFIG.userSettings = { keybinds: { ...payload.keybinds }, keybindPreset: payload.keybindPreset };
                }
                if (ok) window.PianoCore?.clearKeybindsPending?.();
            } catch (e) {}
            return ok;
        });
    }

    function syncKeySizing() {
        keyWidthWhite = IS_TOUCH ? 44 : 40;
        keyWidthBlack = IS_TOUCH ? 26 : 24;
        document.documentElement.style.setProperty("--key-w-white", keyWidthWhite + "px");
        document.documentElement.style.setProperty("--key-w-black", keyWidthBlack + "px");
        const vh = window.innerHeight;
        const vw = window.innerWidth;
        const compact = Math.min(vh, vw) < 620;
        const pianoH = compact ? Math.max(168, Math.min(220, Math.round(vh * 0.28))) : 245;
        document.documentElement.style.setProperty("--piano-h", pianoH + "px");
    }

    function setElementText(el, value) {
        if (el) el.textContent = value;
    }

    function createPianoKeys(container, options) {
        if (!container) return;
        const start = options.start;
        const end = options.end;
        const onDown = options.onDown;
        const onUp = options.onUp;
        const showLabels = !!options.showLabels;
        const centered = !!options.centered;
        const activeTouches = new Map();
        const activeMouseNotes = new Set();

        container.innerHTML = "";
        const wrapper = document.createElement("div");
        wrapper.style.width = Array.from({ length: end - start + 1 }, (_, i) => start + i)
            .filter(n => !isBlackKey(n)).length * keyWidthWhite + "px";
        wrapper.style.margin = centered ? "0 auto" : "0";

        let whiteX = 0;
        for (let midi = start; midi <= end; midi++) {
            const key = document.createElement("div");
            const black = isBlackKey(midi);
            key.className = "key " + (black ? "key-black" : "key-white");
            key.dataset.midi = String(midi);
            key.title = midiName(midi);
            key.style.left = black ? (whiteX - keyWidthBlack / 2) + "px" : whiteX + "px";
            if (!black) whiteX += keyWidthWhite;

            if (showLabels) {
                const label = document.createElement("span");
                label.className = "key-label";
                label.textContent = midi % 12 === 0 ? midiName(midi).toUpperCase() : NOTE_NAMES[midi % 12];
                label.style.cssText = "position:absolute;left:50%;bottom:" + (black ? "10px" : "6px") + ";transform:translateX(-50%);font-size:11px;color:" + (black ? "rgba(255,255,255,.68)" : "#607080") + ";pointer-events:none";
                key.appendChild(label);
            }

            if (options.readOnly) { wrapper.appendChild(key); continue; }
            key.addEventListener("mousedown", async event => {
                if (event.button !== 0) return;
                event.preventDefault();
                await initAudio();
                activeMouseNotes.add(midi);
                onDown(midi, "mouse");
            });
            key.addEventListener("mouseenter", async event => {
                if ((event.buttons & 1) === 0) return;
                await initAudio();
                if (activeMouseNotes.has(midi)) return;
                activeMouseNotes.add(midi);
                onDown(midi, "mouse");
            });
            key.addEventListener("mouseup", event => {
                if (event.button !== 0 || !activeMouseNotes.has(midi)) return;
                activeMouseNotes.delete(midi);
                onUp(midi, "mouse");
            });
            key.addEventListener("mouseleave", () => {
                if (!activeMouseNotes.has(midi)) return;
                activeMouseNotes.delete(midi);
                onUp(midi, "mouse");
            });

            wrapper.appendChild(key);
        }

        container.appendChild(wrapper);

        if (!options.readOnly && IS_TOUCH && !container.dataset.touchBound) {
            container.dataset.touchBound = "1";
            container.addEventListener("contextmenu", event => event.preventDefault());
            container.addEventListener("touchstart", async event => {
                event.preventDefault();
                await initAudio();
                for (const touch of event.changedTouches) {
                    const key = document.elementFromPoint(touch.clientX, touch.clientY)?.closest(".key");
                    if (key && container.contains(key)) {
                        const midi = Number(key.dataset.midi);
                        activeTouches.set(touch.identifier, midi);
                        onDown(midi, "touch");
                    }
                }
            }, { passive: false });
            container.addEventListener("touchmove", event => {
                event.preventDefault();
                for (const touch of event.changedTouches) {
                    const key = document.elementFromPoint(touch.clientX, touch.clientY)?.closest(".key");
                    const previous = activeTouches.get(touch.identifier);
                    if (key && container.contains(key)) {
                        const midi = Number(key.dataset.midi);
                        if (midi !== previous) {
                            if (previous !== undefined) onUp(previous, "touch");
                            activeTouches.set(touch.identifier, midi);
                            onDown(midi, "touch");
                        }
                    } else if (previous !== undefined) {
                        onUp(previous, "touch");
                        activeTouches.delete(touch.identifier);
                    }
                }
            }, { passive: false });
            container.addEventListener("touchend", event => {
                event.preventDefault();
                for (const touch of event.changedTouches) {
                    const midi = activeTouches.get(touch.identifier);
                    if (midi !== undefined) {
                        onUp(midi, "touch");
                        activeTouches.delete(touch.identifier);
                    }
                }
            }, { passive: false });
            container.addEventListener("touchcancel", () => {
                activeTouches.forEach(midi => onUp(midi, "touch"));
                activeTouches.clear();
            }, { passive: false });
        }
    }

    function addSvgText(svg, x, y, text, className, anchor) {
        if (!svg || !text) return;
        const label = document.createElementNS("http://www.w3.org/2000/svg", "text");
        label.setAttribute("x", String(Math.round(x)));
        label.setAttribute("y", String(Math.round(y)));
        label.setAttribute("class", className);
        label.setAttribute("text-anchor", anchor || "middle");
        label.textContent = text;
        svg.appendChild(label);
    }

    function renderSimpleStaff(container, notes, sheetMap, options = {}) {
        if (!container) return;
        const VF = getVexFlow();
        container.innerHTML = "";
        if (!VF) {
            container.textContent = notes.map(n => n.name || midiName(n.midi)).join(" ");
            return;
        }

        const measureBeats = options.measureBeats || 4;
        const timeSignatureNumerator = options.timeSignatureNumerator || 4;
        const timeSignatureDenominator = options.timeSignatureDenominator || 4;
        const staveWidth = 220;
        const measures = buildRhythmicMeasures(notes.slice(0, options.limit || 800), {
            measureBeats,
            minimumMeasures: 3
        });

        const measureWidths = measures.map((measure, index) => Math.max(220, measure.length * 40 + (index === 0 ? 95 : 34)));
        const width = measureWidths.reduce((sum, w) => sum + w, 0) + 60;
        const height = options.height || 150;
        const renderer = new VF.Renderer(container, VF.Renderer.Backends.SVG);
        renderer.resize(width, height);
        const context = renderer.getContext();
        let currentX = 10;
        if (sheetMap) sheetMap.length = 0;

        measures.forEach((measure, index) => {
            const staveWidth = measureWidths[index];
            const stave = new VF.Stave(currentX, 24, staveWidth);
            if (index === 0) stave.addClef("treble").addTimeSignature(timeSignatureNumerator + "/" + timeSignatureDenominator);
            stave.setContext(context).draw();
            const tickables = [];

            measure.forEach(token => {
                try {
                    const note = new VF.StaveNote({
                        clef: "treble",
                        keys: token.rest ? ["b/4"] : token.event.keys,
                        duration: token.duration
                    });
                    if (!token.rest) token.event.accidentals.forEach(accIndex => note.addModifier(new VF.Accidental("#"), accIndex));
                    note._sourceEvent = token.event;
                    tickables.push(note);
                } catch (e) {}
            });

            if (tickables.length) {
                try {
                    const voice = new VF.Voice({ num_beats: timeSignatureNumerator, beat_value: timeSignatureDenominator }).setStrict(false);
                    voice.addTickables(tickables);
                    new VF.Formatter().joinVoices([voice]).format([voice], staveWidth - (index === 0 ? 95 : 34));
                    voice.draw(context, stave);
                    let labelSvg = null;
                    tickables.forEach(tick => {
                        if (tick._sourceEvent && sheetMap) {
                            const x = tick.getAbsoluteX();
                            sheetMap.push({ x, time: tick._sourceEvent.time, notes: tick._sourceEvent.notes });
                        }
                        if (options.showLabels && tick._sourceEvent && tick._sourceEvent.label) {
                            if (!labelSvg) labelSvg = container.querySelector("svg");
                            addSvgText(labelSvg, tick.getAbsoluteX(), height - 12, tick._sourceEvent.label, "sheet-note-label");
                        }
                    });
                } catch (e) {}
            }

            currentX += staveWidth;
        });
    }

    function paintSharedFallingNotes(canvas, notes, time, options) {
        const {keyboard,lookAhead=4,fold=false,includeNote=()=>true,getEntry=()=>undefined,isExpected=()=>true}=options;
        const fallingColors=["#8b5cf6","#6366f1","#8b5cf6","#6366f1","#a855f7","#4f46e5"];
        const gradeColors={perfect:"#16a34a",great:"#0891b2",good:"#65a30d",poor:"#d97706",miss:"#dc2626",extra:"#dc2626"};
        const field=canvas.getBoundingClientRect(),width=field.width,height=field.height;
        if(width<1||height<1)return;
        const dpr=Math.min(2,window.devicePixelRatio||1);
        if(canvas.width!==Math.round(width*dpr)||canvas.height!==Math.round(height*dpr)){
            canvas.width=Math.round(width*dpr);canvas.height=Math.round(height*dpr);
        }
        const ctx=canvas.getContext("2d");if(!ctx)return;
        ctx.setTransform(dpr,0,0,dpr,0,0);ctx.clearRect(0,0,width,height);
        const keys=new Map(),keyboardRect=keyboard?.getBoundingClientRect();
        const keyLeft=keyboardRect?Math.max(0,keyboardRect.left-field.left+44):0;
        const keyRight=keyboardRect?Math.min(width,keyboardRect.right-field.left-44):width;
        const hitY=height-3,pps=(height-12)/lookAhead;
        const dark=document.documentElement.dataset.theme==="dark";
        // Measure the actual DOM keys, including scroll, black-key widths and octave fold.
        for(const key of keyboard?.querySelectorAll(".key[data-midi]")||[]){
            const r=key.getBoundingClientRect(),x=r.left-field.left;
            if(x+r.width<=keyLeft||x>=keyRight)continue;
            keys.set(Number(key.dataset.midi),{x,w:r.width,black:key.classList.contains("key-black")});
        }
        ctx.save();ctx.beginPath();ctx.rect(keyLeft,0,Math.max(0,keyRight-keyLeft),height);ctx.clip();
        keys.forEach(k=>{if(k.black)return;ctx.fillStyle=dark?"rgba(255,255,255,.035)":"rgba(17,24,39,.025)";ctx.fillRect(k.x,0,k.w,height);ctx.strokeStyle=dark?"rgba(255,255,255,.09)":"rgba(17,24,39,.10)";ctx.beginPath();ctx.moveTo(k.x,0);ctx.lineTo(k.x,height);ctx.stroke();});
        // Notes fall toward the strike line. Duration is the length of each bar.
        {
            for(const n of notes){
                if(n.time>time+lookAhead+.1)break;
                if(n.time+n.duration<time-.04)continue;
                if(!includeNote(n))continue;
                const midi=fold?60+n.midi%12:n.midi,k=keys.get(midi);if(!k)continue;
                const entry=getEntry(n);
                const expected=time>=n.time-.25&&time<n.time+n.duration&&isExpected(entry);
                const pressed=entry?.status==="held"||entry?.result?.correct;
                const y=hitY-(n.time-time)*pps;
                const bottom=Math.min(hitY,y),top=y-Math.max(10,n.duration*pps);
                if(bottom<0||top>height)continue;
                const drawTop=Math.max(0,top),h=Math.max(2,bottom-drawTop);
                const w=Math.max(4,k.w*(k.black?.76:.69)),x=k.x+(k.w-w)/2;
                ctx.fillStyle=gradeColors[entry?.result?.grade||entry?.grade]||(expected?"#eab308":fallingColors[(n.trackIndex||0)%fallingColors.length]);
                ctx.beginPath();if(ctx.roundRect)ctx.roundRect(x,drawTop,w,h,Math.min(4,h/2,w/2));else ctx.rect(x,drawTop,w,h);ctx.fill();
                if(pressed){ctx.strokeStyle="rgba(255,255,255,.85)";ctx.lineWidth=1.5;ctx.stroke();}
                if(h>=18&&w>=19){ctx.fillStyle="#fff";ctx.font="bold 10px system-ui";ctx.textAlign="center";ctx.fillText(midiName(n.midi),x+w/2,drawTop+13,w-2);
                    if(h>=34&&w>=28&&entry?.grade)ctx.fillText(entry.grade.charAt(0).toUpperCase()+entry.grade.slice(1),x+w/2,drawTop+25,w-2);
                }
            }
        }
        ctx.strokeStyle="#eab308";ctx.lineWidth=2;ctx.beginPath();ctx.moveTo(keyLeft,hitY);ctx.lineTo(keyRight,hitY);ctx.stroke();ctx.restore();
    }

    function initPianoPage() {
        const root = $("piano-app");
        if (!root) return;

        syncKeySizing();
        const ui = {
            keyboard: $("piano-container"),
            dispNote: $("disp-note"),
            dispMode: $("disp-mode"),
            midiStatus: $("midi-status-text"),
            midiStatusDot: document.querySelector("#piano-app .status-dot"),
            btnMidi: $("btn-midi"),
            modalSession: $("modal-session"),
            historyList: $("history-list"),
            trainControls: $("train-controls"),
            songInfoPanel: $("song-info-panel"),
            songTitle: $("song-title"),
            songTrackCount: $("song-track-count"),
            songNoteCount: $("song-note-count"),
            songDuration: $("song-duration"),
            livePanel: $("play-live-panel"),
            liveScore: $("live-score"),
            liveAccuracy: $("live-accuracy"),
            liveNotes: $("live-notes"),
            liveTime: $("live-time"),
            globalMidiUpload: $("global-midi-upload"),
            midiPlayerControls: $("midi-player-controls"),
            btnPlayPause: $("btn-play-pause"),
            midiProgress: $("midi-progress"),
            midiTime: $("midi-time"),
            playhead: $("playhead"),
            sheetScrollArea: $("sheet-scroll-area"),
            sheetFollowBtn: $("sheet-follow-btn"),
            staffContainer: $("staff-container"),
            scrollZoneLeft: $("scroll-zone-left"),
            scrollZoneRight: $("scroll-zone-right"),
            trackListContainer: $("track-list-container"),
            modalMultitrack: $("modal-multitrack"),
            btnMultitrackContinue: $("btn-multitrack-continue"),
            btnMultitrackCancel: $("btn-multitrack-cancel"),
            labelMuteOthers: $("label-mute-others"),
            muteOtherTracks: $("mute-other-tracks"),
            trackBatchControls: $("track-batch-controls"),
            btnTracksEnableAll: $("btn-tracks-enable-all"),
            btnTracksDisableAll: $("btn-tracks-disable-all"),
            toggleStaffLabels: $("toggle-staff-labels"),
            historyReplayPanel: $("history-replay-panel"),
            historyReplayTitle: $("history-replay-title"),
            btnHistoryReplayBack: $("btn-history-replay-back"),
            btnHistoryReplayPlay: $("btn-history-replay-play"),
            historyReplayProgress: $("history-replay-progress"),
            historyReplayTime: $("history-replay-time"),
            historyReplaySheet: $("history-replay-sheet"),
            historyReplaySheetScroll: $("history-replay-sheet-scroll"),
            historyReplayStaff: $("history-replay-staff"),
            historyReplayPlayhead: $("history-replay-playhead"),
            historyReplayMistakes: $("history-replay-mistakes"),
            modalPlaySession: $("modal-play-session"),
            btnPlaySessionStart: $("btn-play-session-start"),
            btnPlaySessionCancel: $("btn-play-session-cancel")
        };

        const state = {
            mode: "practice",
            practiceDisplay: "sheet",
            rhythmSheetMarkers:new Map(),
            octaveFold: false,
            showLabels: $("show-labels") ? $("show-labels").checked : true,
            staffNoteLabels: ui.toggleStaffLabels ? ui.toggleStaffLabels.checked : true,
            baseOctave: 4,
            sheetFollow: true,
            lastSheetAutoScroll: 0,
            volume: 1,
            muted: false,
            displayNotes: [],
            sheetMap: [],
            customTrackLoaded: false,
            songName: "No MIDI loaded",
            songFileName: "",
            midiId: null,
            loadedTracks: [],
            playbackNotes: [],
            timeSignatureNumerator: 4,
            timeSignatureDenominator: 4,
            measureBeats: 4,
            selectedTracks: new Set(),
            trainIndex: 0,
            trainPressed: new Set(),
            trainChordStartedAt: 0,
            analysisEvents: [],
            playExpectedNotes: [],
            playExpectedIndex: 0,
            playChordPressed: new Map(),
            playPromptStartedAt: 0,
            isRecording: false,
            currentSession: null,
            activeNotes: new Map(),
            activeManualNotes: new Set(),
            physicalNoteMap: new Map(),
            sheetZoom: 1,
            playSessionActive: false,
            playSessionComplete: false,
            playSessionPromptOpen: false,
            playSessionFinishing: false,
            analysisContext: null,
            reviewSession: null
        };

        let loadGeneration=0, attemptGeneration=0, startingAttempt=false;
        const rhythm={judge:null,origin:0,frame:0,run:0,guide:null,guideIndex:0,guideNotes:[],notes:[],lastUi:0,focusKey:"",waitClock:null,pausedAt:null,tick:null};
        let practiceFlow="tempo";
        let pausedPracticeChord=null;
        try{if(localStorage.getItem("tasto-practice-flow")==="wait")practiceFlow="wait";}catch{}
        if(root.dataset.prePlay==="1")practiceFlow="tempo";
        if($("practice-flow"))$("practice-flow").checked=practiceFlow==="wait";
        const practiceLoop={enabled:false,start:0,end:0,lastOnset:Infinity};
        let timelineDrag=null;
        const playback = {
            isPlaying: false,
            currentTime: 0,
            duration: 0,
            nextIndex: 0,
            activeNotes: new Set(),
            lastFrame: 0,
            timers: new Set()
        };

        const historyReplay = {
            isPlaying: false,
            currentTime: 0,
            duration: 0,
            nextIndex: 0,
            session: null,
            activeNotes: new Set(),
            timers: new Set(),
            lastFrame: 0,
            sheetMap: []
        };

        // Alternate practice visualization. It reads the existing transport and
        // expected chord; it never scores or advances the song independently.
        const falling = {notes:[],frame:0,targetKey:null,targetTime:0,from:0,transitionAt:0,lastStatus:"",lookAhead:4};
        const fallingView=$("falling-note-view"),fallingCanvas=$("falling-note-canvas");
        const fallingColors=["#8b5cf6","#6366f1","#8b5cf6","#6366f1","#a855f7","#4f46e5"];
        const rhythmGradeColors={perfect:"#16a34a",great:"#0891b2",good:"#65a30d",poor:"#d97706",miss:"#dc2626",extra:"#dc2626"};
        const holdRows=new Map();
        const gradeColor=(entry,fallback)=>rhythmGradeColors[entry?.result?.grade||entry?.grade]||fallback;
        const gradeLabel=grade=>grade?grade.charAt(0).toUpperCase()+grade.slice(1):"";
        try {if(localStorage.getItem("tasto-practice-display")==="falling")state.practiceDisplay="falling";}catch{}
        if (root.dataset.standalonePlay === "1") state.practiceDisplay = "falling";
        function isFallingPractice(){return (isPracticeMode()||isPlayMode())&&state.customTrackLoaded&&state.practiceDisplay==="falling";}
        function applyPracticeDisplay(){
            const active=isFallingPractice();
            if($("practice-display-toolbar"))$("practice-display-toolbar").hidden=!(isPracticeMode()||isPlayMode())||!state.customTrackLoaded;
            if($("visualizer"))$("visualizer").hidden=active;
            if(fallingView)fallingView.hidden=!active;
            if (root.dataset.standalonePlay === "1" && ui.livePanel) {
                const host = active ? $("falling-note-field") : $("visualizer");
                if (host && ui.livePanel.parentElement !== host) host.prepend(ui.livePanel);
            }
            const label=ui.toggleStaffLabels?.closest("label");if(label)label.hidden=active;
            document.querySelectorAll("[data-practice-display]").forEach(b=>{
                const yes=b.dataset.practiceDisplay===state.practiceDisplay;
                b.classList.toggle("active",yes);b.setAttribute("aria-pressed",String(yes));
            });
            setElementText($("practice-display-help"),active?"Play each falling note or chord at the strike line.":"Read the score and follow the highlighted keys.");
            if(active){falling.targetKey=null;falling.notes=getVisiblePlaybackNotes();if(!falling.frame)falling.frame=requestAnimationFrame(drawFalling);}
            else{cancelAnimationFrame(falling.frame);falling.frame=0;}
            updateHoldGauges();
        }
        function setFallingStatus(text){
            if(text===falling.lastStatus)return;
            falling.lastStatus=text;setElementText($("falling-note-status"),text);
        }
        function drawFalling(now){
            falling.frame=0;
            if(!isFallingPractice()||!fallingCanvas||fallingView.hidden)return;
            falling.frame=requestAnimationFrame(drawFalling);
            const waitingToStart = isPlayMode() && !state.playSessionActive;
            const time = waitingToStart ? -3 : (rhythm.pausedAt ?? (playback.isPlaying ? rhythmTime() : playback.currentTime));
            if(waitingToStart)setFallingStatus("Ready · press Start session");
            else if(time<0)setFallingStatus("Get ready");
            else if(playback.isPlaying)setFallingStatus(rhythm.waitClock?.waiting()?waitingMessage():isPlayMode()?"Play in time · release at the end of each bar":waitForInputEnabled()?"Wait for input · hold until the bar ends":"Practise along with the timeline");
            else setFallingStatus(rhythm.pausedAt!==null?"Paused · Space / Esc to resume":practiceInputChord()?.length?"Play the highlighted keys to start or resume":falling.notes.length?(isPlayMode()?"Ready · press Start session":"Ready · press Play"):"Select at least one track.");
            paintFallingNotes(fallingCanvas, falling.notes, time, false);
        }
        function paintFallingNotes(canvas, notes, time, replay) {
            paintSharedFallingNotes(canvas,notes,time,{
                keyboard:ui.keyboard,lookAhead:falling.lookAhead,fold:state.octaveFold,
                includeNote:n=>!(isPracticeMode()&&practiceLoop.enabled&&!isInPracticeLoop(n)),
                getEntry:n=>replay?undefined:rhythm.judge?.bySource.get(n),
                isExpected:entry=>!rhythm.waitClock||rhythm.waitClock.currentGroup()?.entries.has(entry)
            });
        }

        function isPracticeMode() {
            return state.mode === "practice";
        }

        function isPlayMode() {
            return state.mode === "play";
        }

        function modeTitle(mode) {
            return mode === "practice" ? "Practice" : mode.charAt(0).toUpperCase() + mode.slice(1);
        }

        function escapeHtml(value) {
            return String(value ?? "").replace(/[&<>"']/g, char => ({
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#039;"
            }[char]));
        }

        function displaySongName(file) {
            if (!file?.name) return "Imported MIDI";
            return file.name.replace(/\.(mid|midi)$/i, "");
        }

        function cleanSongName(value) {
            const name = String(value || "").trim().replace(/\.(mid|midi)$/i, "");
            if (!name || /^untitled/i.test(name) || name === "No MIDI loaded") return "";
            return name;
        }

        function sessionSongName(session, fallback = "Imported MIDI") {
            const summary = session?.summary || {};
            return cleanSongName(session?.song_name)
                || cleanSongName(summary.song_name)
                || cleanSongName(session?.song_file_name)
                || cleanSongName(summary.song_file_name)
                || cleanSongName(session?.songFileName)
                || cleanSongName(session?.file_name)
                || cleanSongName(session?.fileName)
                || cleanSongName(fallback)
                || "Imported MIDI";
        }

        function getVisibleExpectedNotes() {
            return getVisiblePlaybackNotes().slice().sort((a, b) => a.time - b.time || a.midi - b.midi);
        }

        function renderStaff() {
            falling.notes = getVisiblePlaybackNotes();
            falling.targetKey = null;
            if (state.customTrackLoaded) {
                renderPlaybackStaff();
            } else {
                renderSimpleStaff(ui.staffContainer, state.displayNotes.map((name, index) => ({
                    name,
                    midi: nameToMidi(name),
                    time: index
                })), state.sheetMap, { limit: 64, height: 150, showLabels: state.staffNoteLabels });
            }
            applySheetZoom();
        }

        function renderPlaybackStaff() {
            if (!ui.staffContainer) return;
            const selectedTracks = getSelectedTrackIndices();
            const VF = getVexFlow();
            ui.staffContainer.innerHTML = "";
            state.sheetMap = [];
            state.rhythmSheetMarkers.clear();
            if (!selectedTracks.length) {
                if (ui.playhead) ui.playhead.hidden = true;
                return;
            }

            if (!VF) {
                ui.staffContainer.textContent = getVisiblePlaybackNotes().map(note => note.name || midiName(note.midi)).join(" ");
                return;
            }

            const rowHeight = 138;
            const staveWidth = 230;
            const firstExtra = 92;
            const measureBeats = state.measureBeats || 4;
            const trackEvents = selectedTracks.map(trackIndex => {
                const notes = state.playbackNotes.filter(note => note.trackIndex === trackIndex);
                return {
                    trackIndex,
                    name: state.loadedTracks[trackIndex]?.name || "Track " + (trackIndex + 1),
                    measures: buildRhythmicMeasures(notes, {
                        measureBeats,
                        minimumMeasures: 3
                    })
                };
            });
            const measureCount = Math.max(3, ...trackEvents.map(track => track.measures.length));
            const measureWidths = [];
            for (let i = 0; i < measureCount; i++) {
                let maxTokens = 0;
                trackEvents.forEach(track => {
                    const tokens = track.measures[i];
                    if (tokens && tokens.length > maxTokens) maxTokens = tokens.length;
                });
                measureWidths.push(Math.max(230, maxTokens * 40 + (i === 0 ? firstExtra + 12 : 20)));
            }
            const totalWidth = measureWidths.reduce((sum, w) => sum + w, 0) + 50;
            const totalHeight = trackEvents.length * rowHeight + 12;
            const renderer = new VF.Renderer(ui.staffContainer, VF.Renderer.Backends.SVG);
            renderer.resize(totalWidth, totalHeight);
            const context = renderer.getContext();
            const svg = ui.staffContainer.querySelector("svg");

            trackEvents.forEach((track, rowIndex) => {
                const rowY = rowIndex * rowHeight + 8;
                let x = 10;
                for (let measureIndex = 0; measureIndex < measureCount; measureIndex++) {
                    const measureWidth = measureWidths[measureIndex];
                    const stave = new VF.Stave(x, rowY, measureWidth);
                    if (measureIndex === 0) stave.addClef("treble").addTimeSignature(state.timeSignatureNumerator + "/" + state.timeSignatureDenominator);
                    stave.setContext(context).draw();

                    const tokens = track.measures[measureIndex] || buildRhythmicMeasures([], { measureBeats, minimumMeasures: 1 })[0];
                    const tickables = [];
                    tokens.forEach(token => {
                        try {
                            const note = new VF.StaveNote({
                                clef: "treble",
                                keys: token.rest ? ["b/4"] : token.event.keys,
                                duration: token.duration
                            });
                            if (!token.rest) token.event.accidentals.forEach(index => note.addModifier(new VF.Accidental("#"), index));
                            note._sourceEvent = token.event;
                            tickables.push(note);
                        } catch (e) {}
                    });
                    try {
                        const voice = new VF.Voice({ num_beats: state.timeSignatureNumerator, beat_value: state.timeSignatureDenominator }).setStrict(false);
                        voice.addTickables(tickables);
                        new VF.Formatter().joinVoices([voice]).format([voice], measureWidth - (measureIndex === 0 ? firstExtra + 12 : 20));
                        voice.draw(context, stave);
                        tickables.forEach(tick => {
                            if (!tick._sourceEvent) return;
                            const noteX = tick.getAbsoluteX();
                            state.sheetMap.push({ x: noteX, time: tick._sourceEvent.time, trackIndex: track.trackIndex });
                            if (state.staffNoteLabels) {
                                addSvgText(svg, noteX, rowY + rowHeight - 16, tick._sourceEvent.label, "sheet-note-label");
                            }
                            // One small feedback dot per expected note, including chords.
                            if(svg)tick._sourceEvent.notes.forEach((source,index,group)=>{
                                const marker=document.createElementNS("http://www.w3.org/2000/svg","circle");
                                marker.setAttribute("cx",String(noteX+(index-(group.length-1)/2)*7));
                                marker.setAttribute("cy",String(rowY+rowHeight-5));
                                marker.setAttribute("r","2.8");marker.setAttribute("visibility","hidden");
                                marker.setAttribute("aria-hidden","true");marker.style.pointerEvents="none";
                                svg.append(marker);state.rhythmSheetMarkers.set(source,marker);
                            });
                        });
                    } catch (e) {}
                    x += measureWidth;
                }
                addSvgText(svg, 14, rowY + rowHeight - 4, track.name, "sheet-track-label", "start");
            });

            if (!state.sheetMap.length) {
                trackEvents.forEach(track => {
                    track.measures.flat().forEach(token => {
                        if (token.event) state.sheetMap.push({ x: 0, time: token.event.time, trackIndex: track.trackIndex });
                    });
                });
            }
            state.sheetMap.sort((a, b) => a.time - b.time);
        }

        function groupNotesByTime(notes) {
            const events = [];
            notes.slice().sort((a, b) => a.time - b.time).forEach(note => {
                const last = events[events.length - 1];
                if (last && Math.abs(note.time - last.time) < 0.05) {
                    const vf = vfKeyForMidi(note.midi);
                    if (!last.keys.includes(vf.key)) {
                        last.keys.push(vf.key);
                        if (vf.sharp) last.accidentals.push(last.keys.length - 1);
                    }
                    last.notes.push(note);
                    last.label = last.notes.map(item => item.name || midiName(item.midi)).join(" ");
                } else {
                    const vf = vfKeyForMidi(note.midi);
                    events.push({
                        time: note.time,
                        keys: [vf.key],
                        accidentals: vf.sharp ? [0] : [],
                        notes: [note],
                        label: note.name || midiName(note.midi)
                    });
                }
            });
            return events;
        }

        function nameToMidi(name) {
            const match = /^([A-G]#?)(-?\d+)$/.exec(name);
            if (!match) return 60;
            return (Number(match[2]) + 1) * 12 + NOTE_NAMES.indexOf(match[1]);
        }

        function applySheetZoom() {
            if (ui.staffContainer) ui.staffContainer.style.zoom = state.sheetZoom;
            const label = $("sheet-zoom-level");
            if (label) label.textContent = Math.round(state.sheetZoom * 100) + "%";
            requestAnimationFrame(updateTransport);
        }

        function showZoomControls() {
            const controls = document.querySelector(".sheet-zoom-controls");
            if (!controls) return;
            controls.classList.add("visible");
            clearTimeout(showZoomControls.timer);
            showZoomControls.timer = setTimeout(() => controls.classList.remove("visible"), 1000);
        }

        function buildMainPiano(centerMidi, smoothCenter) {
            createPianoKeys(ui.keyboard, {
                start: state.octaveFold ? 60 : START_NOTE,
                end: state.octaveFold ? 71 : END_NOTE,
                showLabels: state.showLabels,
                centered: state.octaveFold,
                onDown: triggerNoteOn,
                onUp: triggerNoteOff
            });
            if (!state.octaveFold) {
                const target = centerMidi || 60;
                setTimeout(() => {
                    if(rhythm.waitClock?.waiting()||(!playback.isPlaying&&(pausedPracticeChord||waitForInputEnabled())&&state.customTrackLoaded)){
                        rhythm.focusKey="";refreshRhythmHints();return;
                    }
                    const key = ui.keyboard?.querySelector('.key[data-midi="' + target + '"]');
                    if (!key) return;
                    const left = Math.max(0, key.offsetLeft - ui.keyboard.clientWidth / 2);
                    if (smoothCenter) ui.keyboard.scrollTo({ left, behavior: "smooth" });
                    else ui.keyboard.scrollLeft = left;
                }, 80);
            }
            updateScrollZoneLimits();
            rhythm.focusKey="";refreshRhythmHints();
        }

        function uiMidiFor(actualMidi, source) {
            if (state.octaveFold && (source === "mouse" || source === "keyboard" || source === "touch")) {
                return 60 + actualMidi % 12;
            }
            return actualMidi;
        }

        function resolveActualMidi(midi, source) {
            if (!state.octaveFold || (source !== "mouse" && source !== "keyboard" && source !== "touch")) return midi;
            const t=rhythmTime();
            const candidates=practiceInputChord()|| (rhythm.waitClock?rhythm.waitClock.required():rhythm.judge?.entries||[]).filter(e=>rhythm.judge?.canHit(e,t)).map(e=>e.note).sort((a,b)=>Math.abs(a.time-t)-Math.abs(b.time-t));
            const match=candidates.find(note=>note.midi%12===midi%12);
            if ((isPlayMode()||isPracticeMode()) && match) return match.midi;
            return midi + (state.baseOctave - 4) * 12;
        }

        function noteMapKey(midi, source) {
            return (source || "mouse") + ":" + midi;
        }

        function triggerNoteOn(midi, source, velocity) {
            if (state.playSessionActive && rhythm.pausedAt !== null) return;
            const actualMidi = resolveActualMidi(midi, source || "mouse");
            state.physicalNoteMap.set(noteMapKey(midi, source), actualMidi);
            const velocityValue = velocity || 92;
            if (synth) {
                try { synth.triggerAttack(midiName(actualMidi), Tone.now(), Math.min(velocityValue / 127, 1)); } catch (e) {}
            }
            setElementText(ui.dispNote, midiName(actualMidi));
            // Key lights are always on.
            const litKey = ui.keyboard?.querySelector('.key[data-midi="' + uiMidiFor(actualMidi, source) + '"]');
            if (litKey) litKey.classList.add("active-key");

            if (source !== "playback" && source !== "replay") {
                if (!state.customTrackLoaded) {
                    state.displayNotes.push(midiName(actualMidi));
                    if (state.displayNotes.length > 40) state.displayNotes.shift();
                    renderStaff();
                    if (state.sheetFollow) scrollSheetToEnd(true);
                    markLastNote(actualMidi, source);
                    snapKeyboardToKey(actualMidi);
                }
                if(isPracticeMode()&&!playback.isPlaying&&practiceInputChord()?.length){
                    resumePracticeOnKey(noteMapKey(midi,source),actualMidi);
                }else if((isPracticeMode()||isPlayMode())&&playback.isPlaying&&rhythm.judge)
                    pressRhythm(noteMapKey(midi,source),actualMidi);
            }

            if (state.isRecording && playback.isPlaying && source!=="playback"&&source!=="replay"&&!state.activeNotes.has(actualMidi)) {
                state.activeNotes.set(actualMidi, {
                    started: performance.now(),
                    songStartMs: Math.max(0,rhythmTime()*1000),
                    velocity: velocityValue,
                    source: source || "mouse"
                });
            }
        }

        function appendRecordedNote(actualMidi, note, endedAt) {
            if (!state.currentSession || !note) return;
            const songTimed=Number.isFinite(note.songStartMs);
            const duration = Math.max(1,Math.round(songTimed?Math.max(0,rhythmTime()*1000)-note.songStartMs:endedAt-note.started));
            state.currentSession.events.push({
                timestamp_ms: Math.max(0,Math.round(songTimed?note.songStartMs:note.started-state.currentSession.startedAt)),
                midi: actualMidi,
                note: midiName(actualMidi),
                duration_ms: duration,
                velocity: note.velocity,
                input_method: note.source
            });
        }

        function flushRecordingNotes() {
            if (!state.currentSession) {
                state.activeNotes.clear();
                return;
            }
            const endedAt = performance.now();
            state.activeNotes.forEach((note, actualMidi) => appendRecordedNote(actualMidi, note, endedAt));
            state.activeNotes.clear();
        }

        function triggerNoteOff(midi, source) {
            const mapKey = noteMapKey(midi, source);
            const actualMidi = state.physicalNoteMap.has(mapKey) ? state.physicalNoteMap.get(mapKey) : resolveActualMidi(midi, source || "mouse");
            state.physicalNoteMap.delete(mapKey);
            if(source!=="playback"&&source!=="replay"&&rhythm.judge&&(playback.isPlaying||rhythm.pausedAt!==null))rhythm.judge.release(mapKey,rhythmTime());
            if (synth) {
                try { synth.triggerRelease(midiName(actualMidi), Tone.now()); } catch (e) {}
            }
            const key = ui.keyboard?.querySelector('.key[data-midi="' + uiMidiFor(actualMidi, source) + '"]');
            if (key) key.classList.remove("active-key");
            if(rhythm.waitClock?.waiting())refreshRhythmHints();

            if (state.isRecording && state.activeNotes.has(actualMidi)) {
                const note = state.activeNotes.get(actualMidi);
                appendRecordedNote(actualMidi, note, performance.now());
                state.activeNotes.delete(actualMidi);
            }
        }

        function releaseAllManualNotes() {
            state.activeManualNotes.forEach(midi => triggerNoteOff(midi, "keyboard"));
            state.activeManualNotes.clear();
        }

        function getSelectedTrackIndices() {
            if (!state.loadedTracks.length) return [];
            const boxes = Array.from(ui.trackListContainer?.querySelectorAll("input[type=checkbox]") || []);
            if (!boxes.length) return Array.from(state.loadedTracks.keys());
            return boxes.filter(input => input.checked).map(input => Number(input.dataset.trackIndex));
        }

        function getVisiblePlaybackNotes() {
            const selected = new Set(getSelectedTrackIndices());
            return state.playbackNotes.filter(note => selected.has(note.trackIndex));
        }

        function rebuildTrackLists() {
            if (!ui.trackListContainer) return;
            ui.trackListContainer.innerHTML = "";
            state.loadedTracks.forEach((track, index) => {
                const label = document.createElement("label");
                const checkbox = document.createElement("input");
                checkbox.type = "checkbox";
                const trackQuery = new URLSearchParams(window.location.search).get("tracks");
                const requestedTracks = trackQuery === null ? null : new Set(trackQuery.split(",").map(value => Number(value)).filter(Number.isInteger));
                checkbox.checked = requestedTracks === null || requestedTracks.has(index);
                checkbox.dataset.trackIndex = String(index);
                checkbox.addEventListener("change", () => {
                    renderStaff();
                    updateSongInfo();
                    resetTrainPosition();
                });
                label.append(checkbox, " " + track.name);
                ui.trackListContainer.appendChild(label);
            });
            const multi = state.loadedTracks.length > 1;
            show(ui.trackListContainer, multi);
            show(ui.trackBatchControls, multi);
            show(ui.labelMuteOthers, multi);
        }

        let rankingRequest=0, rankingKey="";
        async function refreshSetupRankings() {
            const panel=$("preplay-ranking"), results=$("preplay-ranking-results");
            if(!panel||!results||panel.dataset.private==="1")return;
            const tracks=getSelectedTrackIndices().slice().sort((a,b)=>a-b);
            const signature=tracks.join(","), key=String(state.midiId||"")+":"+signature;
            if(key===rankingKey)return;
            rankingKey=key;
            const request=++rankingRequest;
            const message=text=>{const p=document.createElement("p");p.className="ranking-empty";p.textContent=text;results.replaceChildren(p);};
            setElementText($("preplay-ranking-tracks"),tracks.length?"Track"+(tracks.length===1?" ":"s ")+tracks.map(n=>n+1).join(", "):"No tracks selected");
            const link=$("preplay-ranking-link");
            if(!state.midiId||!tracks.length){if(link)link.hidden=true;message("Select tracks to view rankings.");return;}
            const url=new URL(panel.dataset.api,location.href);
            url.searchParams.set("piece_id",state.midiId);url.searchParams.set("tracks",signature);
            if(link){const target=new URL(panel.dataset.rankingUrl,location.href);target.searchParams.set("game","song_rhythm");target.searchParams.set("piece_id",state.midiId);target.searchParams.set("tracks",signature);link.href=target.href;link.hidden=false;}
            message("Loading rankings…");
            try {
                const response=await fetch(url,{credentials:"same-origin"});
                const data=await response.json();
                if(request!==rankingRequest)return;
                if(!response.ok||!data.success)throw Error("Rankings unavailable");
                if(data.private){if(link)link.hidden=true;message("Private song · Personal results only.");return;}
                if(!data.rows.length){message("No ranked results yet. Be the first!");return;}
                const table=document.createElement("table");table.className="ranking-table";
                const head=table.createTHead().insertRow();
                for(const label of ["Rank","Player","Grade","Score"]){const th=document.createElement("th");th.textContent=label;head.append(th);}
                const body=table.createTBody();
                for(const player of data.rows){
                    const row=body.insertRow();if(player.mine)row.className="ranking-mine";
                    for(const [i,value] of ["#"+player.place,player.username+(player.mine?" (You)":""),player.grade,Number(player.points).toLocaleString()].entries()){
                        const cell=row.insertCell();cell.textContent=value;if(i===3)cell.className="ranking-points";
                    }
                }
                results.replaceChildren(table);
            }catch(error){if(request===rankingRequest){rankingKey="";message("Rankings unavailable.");}}
        }

        function updateSongInfo() {
            refreshSetupRankings();
            const visibleNotes = getVisibleExpectedNotes();
            // Song stats live in the top banner now; the old card stays hidden.
            show(ui.songInfoPanel, false);
            setElementText(ui.songTitle, state.songName);
            setElementText(ui.songTrackCount, String(state.loadedTracks.length));
            setElementText(ui.songNoteCount, String(visibleNotes.length));
            setElementText(ui.songDuration, formatTime(playback.duration));
            const bannerStats = $("song-banner-stats");
            if (bannerStats) {
                bannerStats.textContent = state.customTrackLoaded
                    ? state.loadedTracks.length + " tracks · " + visibleNotes.length + " notes · " + formatTime(playback.duration)
                    : "";
            }
            const banner = $("song-load-banner");
            if (banner) banner.style.display = state.customTrackLoaded ? "flex" : "none";
            setElementText($("song-load-banner-text"),state.songName);
            if($("btn-unload-song"))$("btn-unload-song").hidden=!state.customTrackLoaded;
            updateSessionControls();
        }

        async function confirmDiscardAttempt(){
            if(!state.playSessionActive&&!startingAttempt)return true;
            return window.PSMModal?await PSMModal.confirm({title:"Discard unfinished attempt?",message:"This attempt has not been completed and will not be saved to History.",confirmText:"Discard attempt",danger:true}):window.confirm("Discard this unfinished attempt?");
        }
        function clearPieceUrl(){
            const url=new URL(window.location.href);
            if(root.dataset.prePlay!=="1"&&root.dataset.standalonePlay!=="1")url.searchParams.delete("piece_id");
            if(root.dataset.standalonePlay!=="1")url.searchParams.delete("mode");
            window.history.replaceState(null,"",url);
        }
        let currentMidiFile = null;
        async function loadMidiFile(file, midiId = null, requestId = null) {
            const MidiCtor = getMidiCtor();
            if (!file || !MidiCtor) {if(file)PSMModal.toast("MIDI library unavailable. Refresh the page.","error");return;}
            if(requestId===null){if(!await confirmDiscardAttempt())return;requestId=++loadGeneration;}
            try {
                const buffer=await file.arrayBuffer();
                if(requestId!==loadGeneration)return;
                const midi = new MidiCtor(buffer);
                const timing = getMidiTimingInfo(midi);
                const tracks = midi.tracks
                    .map((track, originalIndex) => ({ track, originalIndex }))
                    .filter(item => item.track.notes && item.track.notes.length)
                    .map((item, index) => ({
                        name: item.track.instrument?.name || item.track.name || "Track " + (index + 1),
                        notes: item.track.notes,
                        program: item.track.channel===9?128:(item.track.instrument?.number || 0),
                        originalIndex: item.originalIndex
                    }));
                if (!tracks.length) throw new Error("This MIDI file contains no playable notes.");

                const finishLoad = () => {
                    if(requestId!==loadGeneration)return;
                    cancelPlaySession();
                    clearPieceUrl();
                    state.displayNotes=[];
                    stopPlayback();
                    state.customTrackLoaded = true;
                    state.songName = displaySongName(file);
                    state.songFileName = file.name || state.songName;
                    state.midiId = midiId;
                    currentMidiFile = midiId ? null : file;
                    state.sourceBpm = midi.header?.tempos?.[0]?.bpm || 120;
                    state.loadedTracks = tracks;
                    state.playbackNotes = [];
                    state.timeSignatureNumerator = timing.numerator;
                    state.timeSignatureDenominator = timing.denominator;
                    state.measureBeats = timing.measureBeats;
                    tracks.forEach((track, trackIndex) => {
                        track.notes.forEach(note => {
                            const beat = noteStartBeat(note, timing);
                            const durationBeats = noteLengthBeats(note, timing);
                            state.playbackNotes.push({
                                name: note.name,
                                midi: note.midi,
                                time: note.time,
                                beat,
                                duration: Math.max(Number(note.duration)||0.001,0.001),
                                durationBeats,
                                ticks: numericOrNull(note.ticks),
                                durationTicks: numericOrNull(note.durationTicks),
                                velocity: Math.max(20, Math.round((note.velocity || 0.7) * 127)),
                                trackIndex
                            });
                        });
                    });
                    state.playbackNotes.sort((a, b) => a.time - b.time);
                    playback.duration = state.playbackNotes.length
                        ? Math.max(...state.playbackNotes.map(note => note.time + note.duration))
                        : 0;
                    playback.currentTime = 0;
                    playback.nextIndex = 0;
                    show(ui.midiPlayerControls, true);
                    show(ui.trainControls, isPracticeMode() && state.customTrackLoaded);
                    clearLastNote();
                    rebuildTrackLists();
                    resetPracticeLoop();
                    switchTab(isPlayMode()?"play":"practice");
                    renderStaff();
                    updateSongInfo();
                    setElementText(ui.dispMode, modeTitle(state.mode));
                    setElementText(ui.midiTime, "0:00 / " + formatTime(playback.duration));
                    if (ui.midiProgress) ui.midiProgress.value = 0;
                    updateTrainSeekLock();
                    updateLivePlayStats();
                    updateSessionControls();
                };

                // Track selection is available on the loaded-song toolbar.
                finishLoad();
            }catch(error){
                if(requestId!==loadGeneration)return;
                PSMModal.toast("Could not load MIDI: "+error.message,"error");
                updateSongInfo();
            }
        }

        function waitForInputEnabled(){return isPracticeMode()&&practiceFlow==="wait";}
        function rhythmTime(){
            if(rhythm.pausedAt!==null)return rhythm.pausedAt;
            if(!playback.isPlaying)return playback.currentTime;
            return rhythm.waitClock?rhythm.waitClock.time(performance.now()):(performance.now()-rhythm.origin)/1000;
        }
        function waitingMessage(){
            const required=rhythm.waitClock?.required()||[];
            const names=[...new Set(required.map(e=>midiName(e.note.midi)))];
            return names.length?"Waiting for "+names.join(" + ")+(names.length>1?" · hold together":""):"Continue playing";
        }
        function nextPracticeChord(t){
            const end=practiceLoop.enabled?practiceLoop.end:playback.duration;
            const notes=getVisibleExpectedNotes().filter(n=>n.time>=t-.001&&n.time<end&&(!practiceLoop.enabled||isInPracticeLoop(n)));
            if(!notes.length)return [];
            return notes.filter(n=>n.time-notes[0].time<.02);
        }
        function practiceInputChord(){
            if(!isPracticeMode()||playback.isPlaying||!state.customTrackLoaded||timelineDrag)return null;
            if(pausedPracticeChord?.length)return pausedPracticeChord;
            if(!waitForInputEnabled())return null;
            const t=practiceLoop.enabled&&(playback.currentTime<practiceLoop.start||playback.currentTime>practiceLoop.lastOnset+1e-7)?practiceLoop.start:playback.currentTime>=playback.duration?0:playback.currentTime;
            return nextPracticeChord(t);
        }
        function pausePractice(){
            if(!isPracticeMode()||!playback.isPlaying)return;
            const t=Math.max(0,Math.min(playback.duration,rhythmTime()));
            // If already waiting at a chord, resume from its onset, including
            // the notes that were accepted before the manual pause.
            const group=rhythm.waitClock?.currentGroup();
            const chord=rhythm.waitClock?.waiting()&&group?[...group.entries].map(e=>e.note.source||e.note):nextPracticeChord(t);
            stopPlayback();
            playback.currentTime=t;
            pausedPracticeChord=chord.length?chord:null;
            updateSessionControls();updateTransport();refreshRhythmHints();
            judgement(pausedPracticeChord?"Paused · play "+[...new Set(chord.map(n=>midiName(n.midi)))].join(" + ")+" to resume":"Paused · press Play to resume");
        }
        function resumePracticeOnKey(key,midi){
            const chord=practiceInputChord();
            if(!chord?.length)return false;
            if(!chord.some(n=>state.octaveFold?n.midi%12===midi%12:n.midi===midi)){
                judgement("Paused · play the highlighted keys to resume","warn");return false;
            }
            // Start at the same highlighted onset, not wall-clock time. Feed
            // this very key press to the judge so it never needs a second hit.
            startRhythm(chord[0].time,false,true);
            if(playback.isPlaying&&rhythm.judge)pressRhythm(key,midi);
            return playback.isPlaying;
        }
        function pressRhythm(key,midi){
            if(!rhythm.judge)return;
            const t=rhythmTime(),clock=rhythm.waitClock;
            if (isPlayMode() && t < 0) return;
            if(!clock){rhythm.judge.press(key,midi,t);return;}
            const group=clock.currentGroup();
            if(!group||!clock.required().some(e=>rhythm.judge.canHit(e,t)&&rhythm.judge.pitch(e.note.midi)===rhythm.judge.pitch(midi))){
                judgement(clock.waiting()?waitingMessage()+" · try the highlighted keys":"Play the next highlighted note","warn");
                return;
            }
            const accepted=rhythm.judge.press(key,midi,t,group.entries);
            if(!accepted){refreshRhythmHints();return;}
            // In Follow tempo, only the resume chord acts as a wait gate.
            // The normal clock resumes after every key in that chord is hit.
            if(rhythm.resumeGate&&clock.currentGroup()!==group){
                rhythm.origin=performance.now()-t*1000;
                rhythm.waitClock=null;rhythm.resumeGate=false;
                syncGuideAudio();
            }
            // The clock discards elapsed waiting time; clearing a chord never
            // skips ahead or catches up to wall time.
            if(rhythm.waitClock?.waiting())judgement(waitingMessage());
            else judgement("Correct · follow the hold guide","good");
            refreshRhythmHints();
        }
        function judgement(text,kind="neutral",grade=null){
            const el=$("piano-judgement");if(el){if(el.textContent!==text)el.textContent=text;el.dataset.result=kind;}
            const label=$("piano-hit-grade");if(label){label.hidden=!grade;label.textContent=gradeLabel(grade);}
            if($("piano-judgement-row"))$("piano-judgement-row").dataset.result=grade||kind;
            if($("visualizer"))$("visualizer").dataset.judgement=grade||kind;
        }
        function updateHoldGauges(){
            const panel=$("sheet-hold-panel"),container=$("sheet-hold-gauges"),empty=$("sheet-hold-empty");
            if(!panel||!container||!empty)return;
            const visible=state.customTrackLoaded&&(isPracticeMode()||isPlayMode())&&!isFallingPractice();
            panel.hidden=!visible;
            const t=rhythmTime(),judge=rhythm.judge;
            const group=rhythm.waitClock?.currentGroup();
            const active=visible&&(playback.isPlaying||rhythm.pausedAt!==null)&&judge?judge.entries.filter(e=>e.status==="held"||(e.status==="pending"&&(!rhythm.waitClock||group?.entries.has(e))&&t>=e.note.time-.25&&t<e.note.time+e.note.duration)):[];
            // Chords can have different releases. Give each active pitch its own timer.
            const shown=active.slice(0,8),wanted=new Set(shown);
            for(const [entry,row] of holdRows){if(!wanted.has(entry)){row.root.remove();holdRows.delete(entry);}}
            for(const e of shown){
                const n=e.note,remaining=Math.max(0,n.time+n.duration-t);
                let row=holdRows.get(e);
                if(!row){
                    const root=document.createElement("div");root.className="sheet-hold-item";
                    const head=document.createElement("div");head.className="sheet-hold-item-head";
                    const name=document.createElement("strong");name.textContent=midiName(n.midi);
                    const time=document.createElement("span");head.append(name,time);
                    const track=document.createElement("div");track.className="sheet-hold-track";
                    const fill=document.createElement("div");fill.className="sheet-hold-fill";track.append(fill);
                    const detail=document.createElement("small");root.append(head,track,detail);container.append(root);
                    row={root,time,fill,detail};holdRows.set(e,row);
                }
                const started=t>=n.time,held=e.status==="held";
                row.time.textContent=remaining.toFixed(1)+" s";
                row.fill.style.width=Math.max(0,Math.min(1,remaining/n.duration))*100+"%";
                row.root.dataset.grade=held?e.grade:"waiting";
                row.detail.textContent=held?(remaining<=0?"Release now":gradeLabel(e.grade)+" · keep holding"):(started||rhythm.waitClock?.waiting()?"Press now":"Get ready");
            }
            empty.hidden=shown.length>0&&active.length<=8;
            empty.textContent=active.length>8?"+"+(active.length-8)+" more active notes":playback.isPlaying?"Waiting for the next notes…":"Press Play to see the note timers.";
        }
        function updateLoopUI(){
            const max=playback.duration||0,a=$("practice-loop-start"),b=$("practice-loop-end"),c=$("practice-loop");
            if(a){a.max=String(max);if(document.activeElement!==a)a.value=String(Number(practiceLoop.start.toFixed(3)));}
            if(b){b.max=String(max);if(document.activeElement!==b)b.value=String(Number(practiceLoop.end.toFixed(3)));}
            if(c)c.checked=practiceLoop.enabled;
            const region=$("piano-loop-region");
            if(region&&!timelineDrag){region.hidden=!isPracticeMode()||!practiceLoop.enabled||!max;region.style.left=(max?practiceLoop.start/max*100:0)+"%";region.style.width=(max?(practiceLoop.end-practiceLoop.start)/max*100:0)+"%";}
        }
        function isInPracticeLoop(note){
            return note.time>=practiceLoop.start-1e-7&&note.time<=practiceLoop.lastOnset+1e-7&&note.time<practiceLoop.end;
        }
        function snapPracticeRange(a,b){
            return window.TastoSnapPracticeRange(getVisibleExpectedNotes(),a,b,playback.duration);
        }
        function resetPracticeLoop(){practiceLoop.enabled=false;practiceLoop.start=0;practiceLoop.end=playback.duration;practiceLoop.lastOnset=Infinity;updateLoopUI();}
        function seekPractice(t,resume=playback.isPlaying){
            if(!isPracticeMode()||!state.customTrackLoaded)return;
            stopPlayback();clearRhythmSheetMarks();playback.currentTime=Math.max(0,Math.min(playback.duration,t));
            if(practiceLoop.enabled&&(playback.currentTime<practiceLoop.start||playback.currentTime>=practiceLoop.end))practiceLoop.enabled=false;
            updateLoopUI();updateTransport();focusSheetOnTime(playback.currentTime);refreshRhythmHints();
            judgement("Position "+formatTime(playback.currentTime)+" · ready to practise");updateSessionControls();
            if(resume)startPlayback();
        }
        function setPracticeLoop(a,b,enabled=true,range=null){
            const max=playback.duration;if(!max)return false;
            const snapped=enabled?(range||snapPracticeRange(a,b)):null;
            if(enabled&&!snapped){updateLoopUI();judgement("Select at least one playable track to create a loop.","warn");return false;}
            const resume=playback.isPlaying;stopPlayback();
            if(snapped)Object.assign(practiceLoop,snapped);
            else if(a===0&&b===max){practiceLoop.start=0;practiceLoop.end=max;practiceLoop.lastOnset=Infinity;}
            practiceLoop.enabled=enabled;
            if(enabled&&(playback.currentTime<practiceLoop.start||playback.currentTime>practiceLoop.lastOnset+1e-7))playback.currentTime=practiceLoop.start;
            updateLoopUI();updateTransport();focusSheetOnTime(playback.currentTime);updateSessionControls();refreshRhythmHints();
            if(resume)startPlayback();
            return true;
        }
        function clearRhythmSheetMarks(){
            state.rhythmSheetMarkers.forEach(marker=>marker.setAttribute("visibility","hidden"));
        }
        function refreshRhythmHints(){
            updateHoldGauges();
            const pendingKeys=new Set(),heldKeys=new Set();
            const applyHints=()=>{
                ui.keyboard?.querySelectorAll(".key[data-midi]").forEach(key=>{
                    const midi=Number(key.dataset.midi);
                    key.classList.toggle("train-hint",pendingKeys.has(midi));
                    key.classList.toggle("rhythm-held",heldKeys.has(midi)&&!pendingKeys.has(midi));
                });
            };
            if(!state.customTrackLoaded||!(isPracticeMode()||isPlayMode())){applyHints();return;}
            const t=rhythmTime(),entries=rhythm.judge?.entries||[];
            if(!isFallingPractice())for(const e of entries){
                if(e.status==="pending")continue;
                const marker=state.rhythmSheetMarkers.get(e.note.source||e.note);if(!marker)continue;
                const color=gradeColor(e,"#eab308");
                if(marker.getAttribute("fill")!==color)marker.setAttribute("fill",color);
                if(marker.getAttribute("visibility")!=="visible")marker.setAttribute("visibility","visible");
            }
            const clock=rhythm.waitClock,group=clock?.currentGroup();
            let near=entries.filter(e=>e.status==="held"||(e.status==="pending"&&(!clock||group?.entries.has(e))&&e.note.time<=t+.30&&t<e.note.time+e.note.duration));
            if(clock?.waiting()){
                // Waiting is a persistent input gate, not a timed hint.
                near=[...entries.filter(e=>e.status==="held"),...clock.required()];
            }else if(!playback.isPlaying&&isPracticeMode()&&(pausedPracticeChord||waitForInputEnabled())){
                // Use the same exact chord as the key-to-resume handler.
                near=(practiceInputChord()||[]).map(note=>({note,status:"pending"}));
            }
            near.forEach(e=>{const midi=state.octaveFold?60+e.note.midi%12:e.note.midi;(e.status==="held"?heldKeys:pendingKeys).add(midi);});
            applyHints();
            const first=near.find(e=>e.status==="pending")||near[0];
            if(first&&!state.octaveFold&&ui.keyboard){
                const r=ui.keyboard.querySelector('.key[data-midi="'+first.note.midi+'"]')?.getBoundingClientRect(),v=ui.keyboard.getBoundingClientRect(),key=String(first.note.time);
                if(r&&key!==rhythm.focusKey&&(r.left<v.left+44||r.right>v.right-44))ui.keyboard.scrollLeft+=(r.left+r.width/2)-(v.left+v.width/2);
                rhythm.focusKey=key;
            }
        }
        function startPlayback(){
            if(!isPracticeMode()||!state.customTrackLoaded||!getVisibleExpectedNotes().length)return;
            const start=pausedPracticeChord?.[0]?.time??(practiceLoop.enabled&&(playback.currentTime<practiceLoop.start||playback.currentTime>practiceLoop.lastOnset+1e-7)?practiceLoop.start:playback.currentTime>=playback.duration?0:playback.currentTime);
            startRhythm(start,false);
        }
        function clearPauseLayer() {
            root.classList.remove("round-paused");
            if (rhythm.pausedVolumes) {
                for (const [voice, level] of rhythm.pausedVolumes) voice.volume.value = level;
                rhythm.pausedVolumes = null;
            }
        }
        function countdownTick() {
            const context = window.Tone?.context?.rawContext;
            if (!context || context.state !== "running") return;
            const oscillator = context.createOscillator();
            const gain = context.createGain();
            const now = context.currentTime;
            oscillator.frequency.value = 660;
            gain.gain.setValueAtTime(0.06, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.08);
            oscillator.connect(gain);
            gain.connect(context.destination);
            oscillator.onended = () => { oscillator.disconnect(); gain.disconnect(); };
            oscillator.start(now);
            oscillator.stop(now + 0.08);
        }
        function stopPlayback(natural){
            clearPauseLayer();
            cancelResumeCountdown();
            if ($("round-countdown")) $("round-countdown").hidden = true;
            playback.isPlaying=false;rhythm.run++;cancelAnimationFrame(rhythm.frame);rhythm.frame=0;
            pausedPracticeChord=null;
            rhythm.judge=null;rhythm.waitClock=null;rhythm.resumeGate=false;rhythm.pausedAt=null;rhythm.tick=null;rhythm.notes=[];rhythm.guideNotes=[];rhythm.guideIndex=0;rhythm.focusKey="";
            updateHoldGauges();
            try{rhythm.guide?.releaseAll();}catch{}
            playback.timers.forEach(timer=>clearTimeout(timer));playback.timers.clear();playback.activeNotes.clear();
            ui.keyboard?.querySelectorAll(".train-hint,.rhythm-held").forEach(k=>k.classList.remove("train-hint","rhythm-held"));
            if(ui.btnPlayPause&&isPracticeMode())ui.btnPlayPause.textContent="Play";
        }
        function releaseAllSoundingNotes(){
            playback.activeNotes.forEach(midi=>triggerNoteOff(midi,"playback"));playback.activeNotes.clear();
            try{rhythm.guide?.releaseAll();}catch{}
        }
        function pauseScoredPlay(){
            if(!isPlayMode()||!state.playSessionActive||!playback.isPlaying)return;
            const t=rhythmTime();
            rhythm.pausedAt=t;
            root.classList.add("round-paused");
            synth?.releaseAll();
            rhythm.pausedVolumes = [synth, rhythm.guide].filter(Boolean).map(voice => {
                const level = voice.volume.value;
                voice.volume.value = -Infinity;
                return [voice, level];
            });
            playback.currentTime=Math.max(0,Math.min(playback.duration,t));
            playback.isPlaying=false;cancelAnimationFrame(rhythm.frame);rhythm.frame=0;
            try{rhythm.guide?.releaseAll();}catch{}
            updateSessionControls();updateTransport();refreshRhythmHints();updateLivePlayStats();
            judgement("Paused · press Space, Esc or Resume to continue");
            if (root.dataset.standalonePlay === "1") window.StudioRound?.pause({resume:resumeScoredPlay,restart:()=>{cancelPlaySession();beginPlaySession();},exit:()=>{cancelPlaySession();location.href=root.dataset.gameMenuUrl||"game.php";}});
        }
        let resumeFrame = 0;
        function cancelResumeCountdown() {
            cancelAnimationFrame(resumeFrame);
            resumeFrame = 0;
            if ($("round-countdown")) $("round-countdown").hidden = true;
        }
        function resumeScoredPlay(){
            if (resumeFrame) { cancelResumeCountdown(); return; }
            if (rhythm.pausedAt === null || !state.playSessionActive) return;
            if (root.dataset.standalonePlay === "1") window.StudioRound?.focusPiano(root);
            const deadline = performance.now() + 3000;
            const display = $("round-countdown");
            function count() {
                const seconds = Math.ceil((deadline - performance.now()) / 1000);
                if (seconds <= 0) {
                    cancelResumeCountdown();
                    continueScoredPlay();
                    return;
                }
                if (display) {
                    if (display.hidden || display.textContent !== String(seconds)) countdownTick();
                    display.hidden = false;
                    display.textContent = String(seconds);
                }
                resumeFrame = requestAnimationFrame(count);
            }
            count();
        }
        function continueScoredPlay(){
            clearPauseLayer();
            if(!isPlayMode()||!state.playSessionActive||rhythm.pausedAt===null||!rhythm.tick)return;
            const t=rhythm.pausedAt,now=performance.now();
            rhythm.origin=now-t*1000;
            if(state.currentSession)state.currentSession.startedAt=rhythm.origin;
            rhythm.pausedAt=null;playback.isPlaying=true;rhythm.lastUi=-Infinity;
            syncGuideAudio();
            updateSessionControls();judgement(t<0?"Get ready · "+Math.ceil(-t):"Resumed · match timing and release");
            rhythm.frame=requestAnimationFrame(rhythm.tick);
        }
        function guideAudioEnabled(){return !!$("practice-guide")?.checked&&!waitForInputEnabled();}
        // Audio and the rhythm judge deliberately use separate note lists.
        // The track checkboxes choose the notes to practise, not what can be heard.
        function buildGuideNotes(allNotes,selected,start,end,selectedRange=null){
            return allNotes.filter(n=>n.time<end&&n.time+n.duration>start&&
                (!selectedRange||!selected.has(n.trackIndex)||selectedRange(n)))
                .map(n=>{
                    const time=Math.max(start,n.time);
                    return {...n,time,duration:Math.min(end,n.time+n.duration)-time};
                }).filter(n=>n.duration>0).sort((a,b)=>a.time-b.time);
        }
        function guideNoteAudible(note){
            return !ui.muteOtherTracks?.checked||getSelectedTrackIndices().includes(note.trackIndex);
        }
        function soundGuideNote(n,t){
            if(!guideAudioEnabled()||!rhythm.guide||!guideNoteAudible(n))return;
            const remaining=n.time+n.duration-t;
            if(remaining<=0)return;
            try{rhythm.guide.triggerAttackRelease(midiName(n.midi),Math.max(.001,remaining),Tone.now(),Math.min(.75,(n.velocity||80)/127));}catch{}
        }
        function syncGuideAudio(){
            try{rhythm.guide?.releaseAll();}catch{}
            if(!playback.isPlaying||!guideAudioEnabled()||rhythm.waitClock)return;
            ensureGuideAudio();
            const t=rhythmTime();
            // Restart only the audible sustains at the current position.
            // Advancing the audio cursor prevents replaying earlier onsets.
            rhythm.guideIndex=0;
            const sounding=new Map();
            while(rhythm.guideIndex<rhythm.guideNotes.length&&rhythm.guideNotes[rhythm.guideIndex].time<=t){
                const n=rhythm.guideNotes[rhythm.guideIndex++];
                if(!guideNoteAudible(n)||n.time+n.duration<=t)continue;
                const previous=sounding.get(n.midi);
                if(!previous||previous.time+previous.duration<n.time+n.duration)sounding.set(n.midi,n);
            }
            sounding.forEach(n=>soundGuideNote(n,t));
        }
        function ensureGuideAudio(){
            if(guideAudioEnabled()&&window.Tone&&!rhythm.guide){
                try{rhythm.guide=new Tone.PolySynth(Tone.Synth,{volume:-13,oscillator:{type:"triangle"}}).toDestination();}catch{}
            }
        }
        function showNotePoints(result, note) {
            const fallingMode = isFallingPractice();
            const field = fallingMode ? fallingCanvas : ui.sheetScrollArea;
            if (!field) return;
            const bounds = field.getBoundingClientRect();
            const midi = result.expectedMidi;
            const key = ui.keyboard?.querySelector('.key[data-midi="' + (state.octaveFold ? 60 + midi % 12 : midi) + '"]');
            const keyBounds = key?.getBoundingClientRect();
            let x = fallingMode && keyBounds ? keyBounds.left + keyBounds.width / 2 : bounds.left + bounds.width / 2;
            let y = bounds.bottom - 12;
            const marker = !fallingMode && note && state.rhythmSheetMarkers.get(note.source || note);
            const matrix = marker && marker.getScreenCTM();
            if (matrix) {
                const point = new DOMPoint(marker.cx.baseVal.value, marker.cy.baseVal.value).matrixTransform(matrix);
                x = point.x;
                y = point.y;
            }
            const points = result.extra ? -20 : window.TastoGradePoints[result.grade] || 0;
            const badge = document.createElement("span");
            badge.className = "note-points";
            badge.dataset.positive = String(points > 0);
            badge.textContent = gradeLabel(result.grade) + " " + (points > 0 ? "+" : "") + points;
            badge.style.left = Math.min(bounds.right - 42, Math.max(bounds.left + 42, x)) + "px";
            badge.style.top = Math.max(bounds.top + 24, Math.min(bounds.bottom, y)) + "px";
            document.body.append(badge);
            setTimeout(() => badge.remove(), 750);
        }
        function startRhythm(start,scored,resumeOnInput=false){
            stopPlayback();clearRhythmSheetMarks();
            if(/^(BUTTON|INPUT|SELECT)$/.test(document.activeElement?.tagName||""))document.activeElement.blur();
            const end=!scored&&practiceLoop.enabled?practiceLoop.end:playback.duration;
            const notes=getVisibleExpectedNotes().filter(n=>n.time>=start-.001&&n.time<end&&(scored||!practiceLoop.enabled||isInPracticeLoop(n))).map(n=>({...n,source:n,duration:Math.min(n.duration,Math.max(.001,end-n.time))}));
            if(scored&&!notes.length){cancelPlaySession();return;}
            if(!notes.length){judgement("No notes start in this range. Choose a larger section.","warn");updateSessionControls();return;}
            rhythm.notes=notes;rhythm.guideIndex=0;rhythm.lastUi=-Infinity;rhythm.focusKey="";
            rhythm.guideNotes=buildGuideNotes(state.playbackNotes,new Set(getSelectedTrackIndices()),start,end,
                !scored&&practiceLoop.enabled?isInPracticeLoop:null);
            rhythm.judge=new window.TastoRhythmJudge(notes,state.octaveFold,(result,note)=>{
                if(scored&&state.playSessionActive){showNotePoints(result,note);state.analysisEvents.push(result);state.playExpectedIndex=rhythm.judge.settled;}
            },judgement);
            const now=performance.now();
            rhythm.origin=now+((scored?3:0)-start)*1000;
            rhythm.resumeGate=!scored&&resumeOnInput&&!waitForInputEnabled();
            rhythm.waitClock=!scored&&(waitForInputEnabled()||rhythm.resumeGate)?new window.TastoWaitForInputClock(rhythm.judge.entries,start,now):null;
            if(scored&&state.currentSession)state.currentSession.startedAt=rhythm.origin;
            playback.currentTime=start;playback.isPlaying=true;
            ensureGuideAudio();
            const run=++rhythm.run;
            updateSessionControls();updateTransport();judgement(scored?"Get ready · 3":rhythm.waitClock?"Step-by-step · play the highlighted notes":"Play along · match timing and release");
            function timestampForUI(){return performance.now();}
            function tick(){
                if(run!==rhythm.run||!playback.isPlaying||!rhythm.judge)return;
                const t=rhythmTime();playback.currentTime=Math.max(0,Math.min(playback.duration,t));
                const countdown = $("round-countdown");
                if (countdown && scored) {
                    countdown.hidden = t >= 0 || isFallingPractice();
                    if (t < 0 && countdown.textContent !== String(Math.ceil(-t))) {
                        countdownTick();
                        countdown.textContent = String(Math.ceil(-t));
                    }
                }
                if(t<-.25)judgement("Get ready · "+Math.ceil(-t));
                if(rhythm.waitClock?.waiting()){
                    const group=rhythm.waitClock.currentGroup();
                    const chord=group&&[...group.entries][0]?.chord;
                    const message=chord?.attempts.size?"Hold the chord together · "+chord.attempts.size+" / "+chord.required.size+" keys":waitingMessage();
                    if($("piano-judgement")?.textContent!==message)judgement(message,chord?.attempts.size?"warn":"neutral");
                }
                rhythm.judge.advance(t);
                while(rhythm.guideIndex<rhythm.guideNotes.length&&rhythm.guideNotes[rhythm.guideIndex].time<=t){
                    const n=rhythm.guideNotes[rhythm.guideIndex++];
                    if(!rhythm.waitClock&&t-n.time<.25)soundGuideNote(n,t);
                }
                if(timestampForUI()-rhythm.lastUi>=50){rhythm.lastUi=timestampForUI();updateTransport();refreshRhythmHints();if(scored)updateLivePlayStats();}
                if(t>=end+(scored?.25:0)){
                    rhythm.judge.finish(t);
                    if(scored){state.playExpectedIndex=rhythm.judge.settled;finishPlaySession();}
                    else{
                        refreshRhythmHints();
                        const loop=practiceLoop.enabled;stopPlayback();playback.currentTime=loop?practiceLoop.start:end;updateTransport();focusSheetOnTime(playback.currentTime);
                        if(loop&&isPracticeMode())startPlayback();else{judgement("Practice complete · replay or choose another section","good");updateSessionControls();}
                    }
                    return;
                }
                rhythm.frame=requestAnimationFrame(tick);
            }
            rhythm.tick=tick;rhythm.frame=requestAnimationFrame(tick);
        }

        function updateTransport() {
            if (ui.midiProgress) {
                ui.midiProgress.value = String(playback.duration>0?(playback.currentTime/playback.duration)*100:0);
            }
            setElementText(ui.midiTime, formatTime(playback.currentTime) + " / " + formatTime(playback.duration));
            updatePlayhead();
        }

        function updateTrainSeekLock() {
            if (!ui.midiProgress) return;
            ui.midiProgress.disabled = !isPracticeMode();
            ui.midiProgress.title = isPlayMode() ? "Progress is locked during play sessions" : "";
        }

        function updatePlayhead() {
            if(isFallingPractice())return;
            if (!ui.playhead) return;
            if(!state.customTrackLoaded||!state.sheetMap.length){ui.playhead.hidden=true;return;}
            let closest = state.sheetMap[0];
            for (const item of state.sheetMap) {
                if (item.time <= playback.currentTime) closest = item;
                else break;
            }
            const containerLeft = ui.staffContainer ? ui.staffContainer.offsetLeft : 0;
            const x = containerLeft + closest.x * state.sheetZoom;
            ui.playhead.hidden = false;
            ui.playhead.style.left = Math.max(0, x - 2) + "px";
            if (ui.sheetScrollArea && (x < ui.sheetScrollArea.scrollLeft || x > ui.sheetScrollArea.scrollLeft + ui.sheetScrollArea.clientWidth * 0.72)) {
                ui.sheetScrollArea.scrollTo({ left: Math.max(0, x - ui.sheetScrollArea.clientWidth * 0.35), behavior: "smooth" });
            }
        }

        function scrollSheetToStart() {
            if (!ui.sheetScrollArea) return;
            if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) ui.sheetScrollArea.scrollLeft = 0;
            else ui.sheetScrollArea.scrollTo({ left: 0, behavior: "smooth" });
        }

        function focusSheetOnTime(time) {
            if(isFallingPractice())return;
            if (!ui.sheetScrollArea || !state.sheetMap.length) return;
            let closest = state.sheetMap[0];
            for (const item of state.sheetMap) {
                if (item.time <= time) closest = item;
                else break;
            }
            const containerLeft = ui.staffContainer ? ui.staffContainer.offsetLeft : 0;
            const x = containerLeft + closest.x * state.sheetZoom;
            const viewLeft = ui.sheetScrollArea.scrollLeft;
            const viewWidth = ui.sheetScrollArea.clientWidth;
            if (x < viewLeft + 40 || x > viewLeft + viewWidth - 80) {
                const left = Math.max(0, x - viewWidth * 0.35);
                if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) ui.sheetScrollArea.scrollLeft = left;
                else ui.sheetScrollArea.scrollTo({ left, behavior: "smooth" });
            }
        }

        function syncPracticeIndexToTime() {
            if (!isPracticeMode()) return;
            const notes = getTrainNotes();
            if (!notes.length) {
                state.trainIndex = 0;
                state.trainPressed.clear();
                return;
            }
            const nextIndex = notes.findIndex(note => note.time >= playback.currentTime - 0.04);
            const resolvedIndex = nextIndex < 0 ? notes.length : nextIndex;
            if (resolvedIndex !== state.trainIndex) {
                state.trainIndex = resolvedIndex;
                state.trainPressed.clear();
            }
        }

        function resetTrainPosition(){
            if(isPracticeMode()&&playback.isPlaying)stopPlayback();
            if(isPracticeMode()&&practiceLoop.enabled){
                const range=snapPracticeRange(practiceLoop.start,practiceLoop.end);
                if(range){Object.assign(practiceLoop,range);if(playback.currentTime<range.start||playback.currentTime>range.lastOnset)playback.currentTime=range.start;}
                else resetPracticeLoop();
            }
            state.trainIndex=0;state.trainPressed.clear();refreshRhythmHints();updateSessionControls();updateTransport();
        }

        function retryPracticeSession() {
            stopPlayback();
            releaseAllManualNotes();
            resetTrainPosition();
            playback.currentTime = 0;
            playback.nextIndex = 0;
            state.playExpectedIndex = 0;
            state.playChordPressed.clear();
            state.trainChordStartedAt = 0;
            if (ui.midiProgress) ui.midiProgress.value = 0;
            scrollSheetToStart();
            updateTransport();
            updateLivePlayStats();
            // snapToNote:false like every other reset path — snapping here
            // would re-dirty currentTime to the first chord and repaint the
            // bar/sheet off zero.
            if (!isPracticeMode()) switchTab("practice");
            else highlightNextTrainNote({ snapToNote: false });
        }

        function getTrainNotes() {
            return getVisiblePlaybackNotes();
        }

        function getCurrentTrainChord() {
            const notes = getTrainNotes();
            if (!notes.length || state.trainIndex >= notes.length) return [];
            const first = notes[state.trainIndex];
            return notes.filter(note => Math.abs(note.time - first.time) < 0.05);
        }

        function rewindPracticeToStart() {
            if (!isPracticeMode()) return;
            playback.currentTime = 0;
            playback.nextIndex = 0;
            state.trainIndex = 0;
            state.trainPressed.clear();
            updateTransport();
            setElementText(ui.dispMode, "Practice");
            highlightNextTrainNote({ snapToNote: false });
        }

        function highlightNextTrainNote(){refreshRhythmHints();}
        function highlightPlayExpectedNote(){refreshRhythmHints();}

        function getCurrentPlayChord() {
            const notes = state.playExpectedNotes;
            if (!notes.length || state.playExpectedIndex >= notes.length) return [];
            const first = notes[state.playExpectedIndex];
            const chord = [];
            for (let index = state.playExpectedIndex; index < notes.length; index++) {
                if (Math.abs(notes[index].time - first.time) >= 0.05) break;
                chord.push(notes[index]);
            }
            return chord;
        }

        function playNoteKey(noteOrMidi) {
            const midi = typeof noteOrMidi === "number" ? noteOrMidi : noteOrMidi.midi;
            return state.octaveFold ? midi % 12 : midi;
        }

        function advancePlaySessionChord(chord) {
            if (!chord.length) return;
            const time = chord[0].time;
            while (
                state.playExpectedIndex < state.playExpectedNotes.length
                && Math.abs(state.playExpectedNotes[state.playExpectedIndex].time - time) < 0.05
            ) {
                state.playExpectedIndex++;
            }
            state.playChordPressed.clear();
        }

        function movePlaySessionToExpectedNote() {
            if (!state.playSessionActive) return;
            const chord = getCurrentPlayChord();
            if (!chord.length) {
                scheduleFinishPlaySession();
                return;
            }
            if (playback.isPlaying || playback.timers.size) stopPlayback();
            playback.currentTime = chord[0].time || 0;
            playback.nextIndex = state.playbackNotes.findIndex(note => note.time >= playback.currentTime);
            if (playback.nextIndex < 0) playback.nextIndex = state.playbackNotes.length;
            state.playChordPressed.clear();
            state.playPromptStartedAt = performance.now();
            setElementText(ui.dispMode, "Play Session");
            updateTransport();
            updateLivePlayStats();
            highlightPlayExpectedNote();
        }

        function scheduleFinishPlaySession() {
            if (state.playSessionFinishing||!state.playSessionActive)return;
            state.playSessionFinishing=true;
            const session=state.currentSession;
            setTimeout(()=>{if(state.currentSession===session&&state.playSessionActive)finishPlaySession();},0);
        }

        function handlePracticeAttempt(actualMidi) {
            if (!isPracticeMode() || !state.customTrackLoaded) return;
            const chord = getCurrentTrainChord();
            if (!chord.length) return;
            const exact = chord.find(note => note.midi === actualMidi);
            const pitchMatch = chord.find(note => note.midi % 12 === actualMidi % 12);
            const expected = exact || pitchMatch || chord[0];
            const correct = !!(exact || (state.octaveFold && pitchMatch));
            if (correct) {
                // Chords must be played as one gesture: notes arriving later
                // than the simultaneity window restart the chord instead of
                // letting sequential clicks bypass it.
                const now = performance.now();
                if (state.trainPressed.size === 0) {
                    state.trainChordStartedAt = now;
                } else if (now - state.trainChordStartedAt > 1000) {
                    state.trainPressed.clear();
                    state.trainChordStartedAt = now;
                }
                state.trainPressed.add(state.octaveFold ? expected.midi % 12 : expected.midi);
            }
            const needed = new Set(chord.map(note => state.octaveFold ? note.midi % 12 : note.midi));
            const done = correct && Array.from(needed).every(note => state.trainPressed.has(note));
            if (done) {
                const notes = getTrainNotes();
                const time = chord[0].time;
                while (state.trainIndex < notes.length && Math.abs(notes[state.trainIndex].time - time) < 0.05) state.trainIndex++;
                state.trainPressed.clear();
                setTimeout(() => highlightNextTrainNote({ snapToNote: !playback.isPlaying }), 90);
            }
        }

        function handlePlayAttempt(actualMidi) {
            if (!isPlayMode() || !state.playSessionActive || !state.customTrackLoaded || state.playSessionFinishing) return;
            const chord = getCurrentPlayChord();
            if (!chord.length) return;
            const responseSeconds = state.playPromptStartedAt
                ? Math.max(0, (performance.now() - state.playPromptStartedAt) / 1000)
                : 0;
            const actualKey = playNoteKey(actualMidi);
            const needed = new Set(chord.map(playNoteKey));
            const eventTime = (chord[0].time || 0) + responseSeconds;
            const timestampMs = state.currentSession
                ? Math.round(performance.now() - state.currentSession.startedAt)
                : Math.round(eventTime * 1000);

            if (!needed.has(actualKey)) {
                chord.forEach((expected, index) => {
                    addPlayScoreEvent(expected, index === 0 ? actualMidi : null, false, eventTime, index > 0, { timestampMs });
                });
                advancePlaySessionChord(chord);
            } else {
                if (state.playChordPressed.has(actualKey)) return;
                state.playChordPressed.set(actualKey, { midi: actualMidi, eventTime, timestampMs });
                const done = Array.from(needed).every(key => state.playChordPressed.has(key));
                if (!done) return;
                chord.forEach(expected => {
                    const pressed = state.playChordPressed.get(playNoteKey(expected));
                    addPlayScoreEvent(expected, pressed?.midi ?? expected.midi, true, pressed?.eventTime ?? eventTime, false, {
                        timestampMs: pressed?.timestampMs ?? timestampMs
                    });
                });
                advancePlaySessionChord(chord);
            }

            updateLivePlayStats();
            if (state.playExpectedIndex >= state.playExpectedNotes.length) {
                scheduleFinishPlaySession();
            } else {
                movePlaySessionToExpectedNote();
            }
        }

        function timingScoreFromDeltaMs(deltaMs) {
            const seconds = Math.abs(deltaMs || 0) / 1000;
            if (seconds <= PERFECT_TIMING_WINDOW_MS / 1000) return 100;
            if (seconds >= 5) return 0;
            return Math.round(((5 - seconds) / 4) * 100);
        }

        function addPlayScoreEvent(expected, pressedMidi, correct, eventTime, missed = false, details = {}) {
            const timingDeltaMs = Math.round((eventTime - expected.time) * 1000);
            state.analysisEvents.push({
                expectedMidi: expected.midi,
                pressedMidi,
                correct,
                missed,
                timingDeltaMs,
                timeScore: missed ? 0 : timingScoreFromDeltaMs(timingDeltaMs),
                expectedTimeMs: Math.round((expected.time || 0) * 1000),
                timestamp_ms: details.timestampMs ?? (state.currentSession
                    ? Math.round(performance.now() - state.currentSession.startedAt)
                    : Math.round(eventTime * 1000))
            });
        }

        function markOverduePlayNotes(forceAll = false) {
            if (!state.playSessionActive && !forceAll) return;
            while (state.playExpectedIndex < state.playExpectedNotes.length) {
                const expected = state.playExpectedNotes[state.playExpectedIndex];
                if (!forceAll && playback.currentTime - expected.time <= 5) break;
                addPlayScoreEvent(expected, null, false, forceAll ? expected.time + 5 : playback.currentTime, true);
                state.playExpectedIndex++;
            }
        }

        function calculatePerformance(events, expectedCount, durationMs, options={}){
            const scored=events.filter(e=>!e.extra),modern=events.some(e=>e.rhythm===true);
            const extras=modern?events.filter(e=>e.extra).length:0,denominator=(options.useExpectedTotal?Math.max(expectedCount||0,scored.length):scored.length)+extras;
            const correct=scored.filter(e=>e.correct).length,accuracy=denominator?Math.round(correct/denominator*100):0;
            const timeScore=denominator?Math.round(scored.reduce((sum,e)=>sum+(e.timeScore??timingScoreFromDeltaMs(e.timingDeltaMs)),0)/denominator):0;
            const holdScore=denominator&&modern?Math.round(scored.reduce((sum,e)=>sum+(e.holdScore||0),0)/denominator):0;
            const score=denominator?Math.round(modern?accuracy*.5+timeScore*.3+holdScore*.2:accuracy*.8+timeScore*.2):0;
            const g=window.TastoGradeSummary(events,expectedCount),graded=options.gradeScoring===true&&g.available;
            return {score:graded?g.score:score,accuracy,timeScore,holdScore:modern?holdScore:undefined,correct,total:denominator,consumed:scored.length,duration_ms:durationMs||0,...(graded?{scoring_version:g.scoring_version,grade_counts:g.grade_counts,raw_score:g.raw_score,max_score:g.max_score,earned_points:g.earned_points,extra_penalty:g.extra_penalty,rank:g.rank,max_combo:g.max_combo}:{})};
        }
        function updateSessionControls(){
            const loaded=state.customTrackLoaded,active=state.playSessionActive||startingAttempt,practice=isPracticeMode(),playing=playback.isPlaying;
            const visible=practice||isPlayMode(),hasNotes=loaded&&getVisibleExpectedNotes().length>0,canStart=hasNotes&&!startingAttempt;
            if(ui.btnPlayPause){ui.btnPlayPause.disabled=!canStart;ui.btnPlayPause.style.opacity=canStart?"1":".55";ui.btnPlayPause.textContent=playing?"Pause":practice?(pausedPracticeChord?"Resume":root.dataset.prePlay==="1"?"Preview":"Play"):active?"Resume":"Start session";}
            const restart=$("btn-transport-reset");if(restart)restart.disabled=!hasNotes||startingAttempt;
            show($("btn-cancel-attempt"),!practice&&active);show($("piano-timeline"),loaded&&visible);show($("piano-loop-tools"),practice);show($("practice-guide-label"),visible);show($("btn-start-game"),root.dataset.prePlay==="1"&&loaded);
            show($("practice-flow-label"),practice);show($("practice-flow-help"),practice);
            if($("practice-guide")){$("practice-guide").disabled=waitForInputEnabled();$("practice-guide").title=waitForInputEnabled()?"Audio is disabled in Step-by-step mode":"";}
            setElementText($("practice-flow-help"),waitForInputEnabled()?"Play the highlighted keys to start or continue. Audio is off in Step-by-step.":"Follow the original song timing. Audio is optional.");
            show($("btn-reset"),!loaded);show($("btn-unload-song"),loaded);
            setElementText($("song-session-label"),root.dataset.prePlay==="1"?"Choose tracks":practice?"Practice tracks":"Song session");
            ui.trackListContainer?.querySelectorAll("input").forEach(input=>input.disabled=active);
            [ui.btnTracksEnableAll,ui.btnTracksDisableAll,$("btn-mode-full"),$("btn-mode-fold")].forEach(b=>{if(b)b.disabled=active||playing;});
            setElementText($("piano-workspace-state"),practice?(loaded?"Song practice":"Free practice"):(active?"Rhythm session in progress":"Rhythm play"));
            setElementText($("piano-workspace-help"),practice?(loaded?(waitForInputEnabled()?"Play at your own pace. The song waits for every required note or chord; nothing is saved.":"Seek or select a loop. Play along for timing and hold feedback; nothing is saved."):"Play freely or load a song to practise."):(loaded?"Match the pitch, onset and release. Only a completed song is saved.":"Load a song or personal MIDI to start a scored rhythm session."));
            updateLoopUI();updateHoldGauges();
        }
        const formatPoints=n=>Number(n||0).toLocaleString();
        function rankTheme(rank){return /^[ABCDF]/.test(rank)?rank[0].toLowerCase():"none";}
        function updateLivePlayStats(){
            const expected=state.playExpectedNotes.length||getVisibleExpectedNotes().length;
            const stats=window.TastoGradeSummary(state.analysisEvents,expected);
            show(ui.livePanel,isPlayMode()&&state.customTrackLoaded);
            setElementText($("live-raw-score"),formatPoints(stats.raw_score));
            setElementText($("live-combo"),formatPoints(stats.combo)+"×");
        }

        function showPlaySessionPrompt() {
            if (!isPlayMode() || !state.customTrackLoaded || state.playSessionActive||startingAttempt||!getVisibleExpectedNotes().length) return;
            stopPlayback();
            state.playSessionPromptOpen = true;
            state.playSessionComplete = false;
            setElementText(ui.dispMode, "Ready to Play");
            ui.modalPlaySession?.classList.add("open");
        }

        function hidePlaySessionPrompt() {
            state.playSessionPromptOpen = false;
            ui.modalPlaySession?.classList.remove("open");
        }

        async function beginPlaySession(autoStart = false) {
            if (!state.customTrackLoaded || !isPlayMode()||state.playSessionActive||startingAttempt||!getVisibleExpectedNotes().length) return;
            const generation=++attemptGeneration;startingAttempt=true;updateSessionControls();
            hidePlaySessionPrompt();
            try{if (autoStart === true && window.Tone?.context?.state !== "running") initAudio().catch(() => {}); else await initAudio();}catch(error){if(generation===attemptGeneration){startingAttempt=false;updateSessionControls();PSMModal.toast("Audio could not start: "+error.message,"error");}return;}
            if(generation!==attemptGeneration)return;
            startingAttempt=false;
            if(!state.customTrackLoaded||!isPlayMode()||!getVisibleExpectedNotes().length){updateSessionControls();return;}
            hidePlaySessionPrompt();
            stopPlayback();
            releaseAllManualNotes();
            state.analysisEvents = [];
            state.analysisContext = null;
            state.activeNotes.clear();
            state.playExpectedNotes = getVisibleExpectedNotes();
            state.playExpectedIndex = 0;
            state.playChordPressed.clear();
            state.playPromptStartedAt = 0;
            state.playSessionActive = true;
            state.playSessionComplete = false;
            state.playSessionFinishing = false;
            state.isRecording = true;
            if (ui.btnPlayPause) {
                ui.btnPlayPause.disabled = true;
                ui.btnPlayPause.style.opacity = "0.55";
            }
            const songName = cleanSongName(state.songName) || cleanSongName(state.songFileName) || "Imported MIDI";
            state.currentSession = {
                session_id: newSessionId(),
                midi_id: state.midiId,
                ranked_tracks: getSelectedTrackIndices().slice().sort((a,b)=>a-b),
                mode: "play",
                song_name: songName,
                song_file_name: state.songFileName || songName,
                startedAt: performance.now(),
                created_at: new Date().toISOString(),
                duration_ms: 0,
                events: [],
                summary: { total_notes: 0 }
            };
            playback.currentTime = 0;
            playback.nextIndex = 0;
            updateTransport();
            updateTrainSeekLock();
            updateLivePlayStats();
            setElementText(ui.dispMode, "Play Session");
            if (root.dataset.standalonePlay === "1") window.StudioRound?.focusPiano(root);
            startRhythm(0,true);
        }

        function cancelPlaySession() {
            attemptGeneration++;startingAttempt=false;
            hidePlaySessionPrompt();
            stopPlayback();
            releaseAllManualNotes();
            state.playSessionActive = false;
            state.playSessionComplete = false;
            state.isRecording = false;
            state.currentSession = null;
            state.activeNotes.clear();
            state.analysisEvents=[];
            state.playExpectedNotes=[];
            state.playExpectedIndex = 0;
            playback.currentTime=0;playback.nextIndex=0;
            state.playChordPressed.clear();
            state.playPromptStartedAt = 0;
            state.playSessionFinishing = false;
            if (ui.btnPlayPause && isPlayMode()) {
                ui.btnPlayPause.disabled = true;
                ui.btnPlayPause.style.opacity = "0.55";
            }
            document.querySelectorAll(".train-hint").forEach(key => key.classList.remove("train-hint"));
            falling.targetKey=null;
            updateTransport();updateSessionControls();
            updateLivePlayStats();
            judgement("Attempt cancelled · ready to start again");
        }

        function finishPlaySession() {
            const session = state.currentSession;
            if(!session||!state.playSessionActive||!state.playExpectedNotes.length||state.playExpectedIndex<state.playExpectedNotes.length||state.analysisEvents.filter(e=>!e.extra).length<state.playExpectedNotes.length)return;
            state.analysisEvents.sort((a,b)=>a.timestamp_ms-b.timestamp_ms);
            // Natural completion only (sole caller is the song-end path), so
            // let sounding notes ring out instead of cutting them.
            // Flush held notes on the musical clock before clearing the transport.
            flushRecordingNotes();
            stopPlayback(true);
            releaseAllManualNotes();
            hidePlaySessionPrompt();
            state.playSessionActive = false;
            state.playSessionComplete = true;
            if (session) session.completed_song = true;
            state.playSessionFinishing = false;
            if (state.isRecording && session) {
                session.duration_ms = Math.max(1,Math.round(playback.currentTime*1000));
                session.song_name = sessionSongName(session, state.songName);
                session.song_file_name = state.songFileName || session.song_file_name || session.song_name;
                session.expected_notes = state.playExpectedNotes.length;
                session.analysis = state.analysisEvents.slice();
                session.summary = {
                    ...calculatePerformance(state.analysisEvents, state.playExpectedNotes.length, session.duration_ms, { useExpectedTotal: true, gradeScoring:true }),
                    total_notes: session.events.length,
                    expected_notes: state.playExpectedNotes.length,
                    song_name: session.song_name,
                    song_file_name: session.song_file_name
                };
                state.analysisContext = {
                    songName: session.song_name,
                    expectedCount: session.expected_notes,
                    durationMs: session.duration_ms,
                    createdAt: session.created_at,
                    savedSummary:session.summary
                };
                saveSession(session, { showModal: false });
            }
            state.isRecording = false;
            state.currentSession = null;
            state.reviewSession = session || null;
            state.playChordPressed.clear();
            state.playPromptStartedAt = 0;
            playback.currentTime = playback.duration;
            playback.nextIndex = state.playbackNotes.length;
            updateTransport();
            updateLivePlayStats();
            document.querySelectorAll(".train-hint").forEach(key => key.classList.remove("train-hint"));
            setElementText(ui.dispMode, "Play Complete");
            switchTab("analysis");
            if (session) openHistoryReplay(session);
            if (root.dataset.standalonePlay === "1") window.scrollTo({top:0,behavior:"instant"});
        }

        function buildAnalysis(){
            const events=state.analysisEvents,context=state.analysisContext||{};
            const expected=context.expectedCount||state.playExpectedNotes.length||events.filter(e=>!e.extra).length;
            const stats=window.TastoGradeSummary(events,expected),counts=stats.grade_counts,stored=context.savedSummary||{};
            const graded=stats.available&&(stats.hasGrades||stored.scoring_version==="grades-v1");
            const oldScore=stored.score??calculatePerformance(events,expected,context.durationMs||0,{useExpectedTotal:true}).score;
            const rank=window.TastoRankForScore(graded?stats.score:oldScore);
            setElementText($("an-score"),rank);
            if($("an-rank-tile"))$("an-rank-tile").dataset.rank=rankTheme(rank);
            setElementText($("an-score-caption"),graded?"Final rank":"Original rank");
            setElementText($("an-raw-score"),graded?formatPoints(stats.raw_score):"—");
            setElementText($("an-max-combo"),graded?formatPoints(stats.max_combo)+"×":"—");
            setElementText($("an-combo-caption"),graded?"Consecutive Perfect, Great and Good notes":"Combo unavailable for this older session");
            show($("an-legacy-note"),stored.scoring_version!=="grades-v1"&&events.length>0);
            setElementText($("an-legacy-note"),graded?"Recalculated from saved judgements. Original rank: "+window.TastoRankForScore(oldScore)+".":"This older session has incomplete grade records. Its original rank is preserved; raw points and combo cannot be reconstructed reliably.");
            const bar=$("an-grade-bar");if(bar)bar.replaceChildren();
            for(const grade of Object.keys(window.TastoGradePoints)){
                const count=counts[grade];
                setElementText($("an-grade-"+grade),formatPoints(count));
                if(bar&&count){const segment=document.createElement("span");segment.dataset.grade=grade;segment.style.flex=String(count);segment.title=gradeLabel(grade)+": "+count;bar.append(segment);}
            }
            if(bar&&counts.unknown){const segment=document.createElement("span");segment.dataset.grade="unknown";segment.style.flex=String(counts.unknown);segment.title="Ungraded: "+counts.unknown;bar.append(segment);}
            setElementText($("an-extra-count"),String(counts.extra));
            setElementText($("an-extra-penalty"),graded?formatPoints(stats.extra_penalty)+" pts deducted":"—");
            setElementText($("an-grade-help"),graded?"Each note receives one final judgement based on timing, hold and release. Extra notes deduct 20 points each; raw points cannot fall below zero.":counts.unknown+" notes have no recorded grade. Counts show only available judgements.");
            let advice="Keep practising to maintain your consistency.";
            if(!graded)advice="Review the replay to identify notes to practise. This older session does not have full grade information.";
            else if(counts.miss>=Math.max(1,counts.poor+counts.good))advice="Focus on the missed notes first. Practise the marked sections using Step-by-step.";
            else if(counts.poor+counts.good>0)advice="Practise the Poor and Good notes to improve your timing and key-release accuracy.";
            else if(counts.extra>0)advice="Avoid pressing additional keys that are not part of the song.";
            else if(counts.great>0)advice="Aim for more Perfect notes by matching the press and release more closely.";
            if(graded&&counts.extra>0&&!advice.includes("additional keys"))advice+=" Try to avoid extra key presses, too.";
            setElementText($("an-improvement"),advice);
            const hasData=events.length>0;
            show($("analysis-grid"),hasData);show($("analysis-empty"),!hasData);
            const meta=[],songName=cleanSongName(context.songName)||cleanSongName(state.songName);
            if(songName)meta.push(songName);
            if(context.createdAt)meta.push(new Date(context.createdAt).toLocaleString());
            setElementText($("analysis-meta"),hasData?meta.join(" · "):"Complete a song to see your results.");
        }

        // Put the settings above the playing field on narrow touch layouts.
        // Restore the original footer placement on results and on desktop.
        const gameMobileLayout = window.matchMedia('(max-width: 900px), (pointer: coarse) and (max-width: 1100px)');
        function placeGameControls() {
            if (root.dataset.standalonePlay !== "1") return;
            const controls = $("piano-controls"), keysArea = $("piano-keys-area");
            const workspace = root.querySelector(".piano-workspace");
            const main = root.querySelector(".piano-main");
            if (!controls || !keysArea || !workspace || !main) return;
            if (gameMobileLayout.matches && root.dataset.gameResult !== "1") {
                if (controls.parentElement !== workspace) workspace.insertBefore(controls, main);
            } else if (controls.parentElement !== keysArea.parentElement) {
                keysArea.after(controls);
            }
        }
        gameMobileLayout.addEventListener("change", placeGameControls);

        function switchTab(mode) {
            if(mode==="piano")mode="practice";
            if(mode==="sequencer" && root.dataset.canSequence!=="1")return;
            if (mode === "play" && state.mode === "play" && state.playSessionActive) return;
            if (mode !== "history") {
                stopHistoryReplay(true);
            }
            if ((state.playSessionActive||startingAttempt) && mode !== "play") {
                cancelPlaySession();
            } else if (mode !== "play") {
                hidePlaySessionPrompt();
            }
            stopPlayback();
            releaseAllManualNotes();
            if(state.mode!==mode&&(mode==="practice"||mode==="play")){
                playback.currentTime=0;playback.nextIndex=0;state.playExpectedNotes=[];state.analysisEvents=[];
                scrollSheetToStart();
            }
            state.mode = mode;
            if (root.dataset.standalonePlay === "1") {
                root.dataset.gameResult = (mode === "analysis" || mode === "history") ? "1" : "0";
                placeGameControls();
            }
            applyPracticeDisplay();
            const editing=mode==="sequencer";
            const workspace=root.querySelector(".piano-workspace");
            const editor=$("sequencer-panel");
            const actions=root.querySelector(".piano-actions");
            const banner=$("song-load-banner");
            if(workspace)workspace.hidden=editing;
            if(editor)editor.hidden=!editing;
            const pianoVisible=mode==="practice"||mode==="play";
            if(actions)actions.hidden=!pianoVisible && !(root.dataset.standalonePlay==="1" && mode==="analysis");
            if(banner)banner.hidden=!pianoVisible;
            window.dispatchEvent(new CustomEvent("psm:piano-mode",{detail:{mode}}));
            document.querySelectorAll("#piano-app .tab").forEach(tab => tab.classList.toggle("active", tab.dataset.mode === mode));
            document.querySelectorAll("#piano-app .view-panel").forEach(panel => panel.classList.remove("active-view"));
            if(editing){setElementText(ui.dispMode,"Sequencer");return;}
            if (mode === "analysis") {
                $("view-analysis")?.classList.add("active-view");
                buildAnalysis();
            } else if (mode === "history") {
                $("view-history")?.classList.add("active-view");
                loadHistory();
            } else {
                $("view-active")?.classList.add("active-view");
            }
            setElementText(ui.dispMode, modeTitle(mode));
            show(ui.trainControls, isPracticeMode() && state.customTrackLoaded);
            show(ui.livePanel, isPlayMode() && state.customTrackLoaded);
            updateSessionControls();
            updateTrainSeekLock();
            updateLivePlayStats();
            refreshRhythmHints();
            updateTransport();
            if(isPlayMode()&&!state.playSessionActive){falling.targetKey=null;updateTransport();}
            if(pianoVisible)judgement("Ready · "+(isPlayMode()?"start a scored session":"play freely or start practice"));
        }

        function getSessionDurationSeconds(session) {
            const eventEnd = Math.max(0, ...(session.events || []).map(event => (event.timestamp_ms || 0) + (event.duration_ms || 80)));
            const analysisEnd = Math.max(0, ...(session.analysis || []).map((event, index, list) => {
                const durationMs = session.duration_ms || eventEnd || Math.max(1, list.length * 500);
                return analysisEventTimeMs(event, index, list.length, durationMs) + 80;
            }));
            return Math.max((session.duration_ms || 0), eventEnd, analysisEnd) / 1000;
        }

        function releaseHistoryReplayNotes() {
            historyReplay.timers.forEach(timer => clearTimeout(timer));
            historyReplay.timers.clear();
            historyReplay.activeNotes.forEach(midi => triggerNoteOff(midi, "replay"));
            historyReplay.activeNotes.clear();
        }

        function drawReplayFalling() {
            const canvas = $("replay-falling");
            if (canvas && !canvas.parentElement.hidden && historyReplay.notes) {
                paintFallingNotes(canvas, historyReplay.notes, historyReplay.currentTime, true);
            }
        }
        function updateReplayView() {
            const falling = $("replay-view").value === "falling";
            show($("replay-falling").parentElement, falling);
            show(ui.historyReplaySheet, !falling && !!historyReplay.notes?.length);
            if (falling) drawReplayFalling();
            else if (historyReplay.session) renderHistoryReplaySheet(historyReplay.session);
        }
        function updateHistoryReplayTransport() {
            drawReplayFalling();
            const duration = historyReplay.duration || 0;
            if (ui.historyReplayProgress) {
                ui.historyReplayProgress.value = duration ? String((historyReplay.currentTime / duration) * 100) : "0";
            }
            setElementText(ui.historyReplayTime, formatTime(historyReplay.currentTime) + " / " + formatTime(duration));
            setElementText(ui.btnHistoryReplayPlay, historyReplay.isPlaying ? "Pause" : "Play");
            updateHistoryReplayPlayhead();
        }

        function stopHistoryReplay(hidePanel = false) {
            historyReplay.isPlaying = false;
            releaseHistoryReplayNotes();
            updateHistoryReplayTransport();
            if (hidePanel) {
                show(ui.historyReplayPanel, false);
                historyReplay.session = null;
                historyReplay.currentTime = 0;
                historyReplay.duration = 0;
                historyReplay.nextIndex = 0;
                historyReplay.sheetMap = [];
                if (ui.historyReplayStaff) ui.historyReplayStaff.innerHTML = "";
                if (ui.historyReplayMistakes) ui.historyReplayMistakes.innerHTML = "";
                show(ui.historyReplaySheet, false);
            }
        }

        function setHistoryReplayPosition(seconds) {
            releaseHistoryReplayNotes();
            historyReplay.currentTime = Math.max(0, Math.min(seconds, historyReplay.duration || 0));
            const events = historyReplay.session?.events || [];
            historyReplay.nextIndex = events.findIndex(event => (event.timestamp_ms || 0) / 1000 >= historyReplay.currentTime);
            if (historyReplay.nextIndex < 0) historyReplay.nextIndex = events.length;
            updateHistoryReplayTransport();
        }

        function analysisEventTimeMs(event, index, total, durationMs) {
            if (Number.isFinite(event.timestamp_ms)) return event.timestamp_ms;
            if (Number.isFinite(event.eventTimeMs)) return event.eventTimeMs;
            if (Number.isFinite(event.expectedTimeMs)) return event.expectedTimeMs;
            if (Number.isFinite(event.expectedTime)) return event.expectedTime * 1000;
            return total > 1 ? (index / (total - 1)) * durationMs : 0;
        }

        function getHistoryReplaySheetNotes(session) {
            const played = (session.events || [])
                .filter(event => Number.isFinite(event.midi))
                .map(event => ({
                    midi: event.midi,
                    name: event.note || midiName(event.midi),
                    time: (event.timestamp_ms || 0) / 1000,
                    duration: Math.max((event.duration_ms || 120) / 1000, 0.08)
                }))
                .sort((a, b) => a.time - b.time);
            if (played.length) return played;

            const analysis = session.analysis || [];
            const durationMs = Math.max(1, getSessionDurationSeconds(session) * 1000);
            return analysis.map((event, index) => {
                const midi = Number.isFinite(event.pressedMidi) ? event.pressedMidi : event.expectedMidi;
                if (!Number.isFinite(midi)) return null;
                return {
                    midi,
                    name: midiName(midi),
                    time: analysisEventTimeMs(event, index, analysis.length, durationMs) / 1000,
                    duration: 0.12
                };
            }).filter(Boolean);
        }

        function renderHistoryReplaySheet(session) {
            historyReplay.sheetMap = [];
            const notes = getHistoryReplaySheetNotes(session);
            show(ui.historyReplaySheet, notes.length > 0);
            if (!notes.length) {
                if (ui.historyReplayStaff) ui.historyReplayStaff.innerHTML = "";
                return;
            }
            renderSimpleStaff(ui.historyReplayStaff, notes, historyReplay.sheetMap, { height: 150, limit: 500 });
            updateHistoryReplayPlayhead();
        }

        function renderHistoryReplayMistakes(session) {
            if (!ui.historyReplayMistakes) return;
            ui.historyReplayMistakes.innerHTML = "";
            const analysis = session.analysis || [];
            const mistakes = analysis.filter(event => ["miss","poor","good","extra"].includes(window.TastoGradeOf(event))||!event.correct);
            const durationMs = Math.max(1, getSessionDurationSeconds(session) * 1000);
            const markersByTime = new Map();
            mistakes.forEach((event, mistakeIndex) => {
                const sourceIndex = analysis.indexOf(event);
                const timeMs = analysisEventTimeMs(event, sourceIndex < 0 ? mistakeIndex : sourceIndex, analysis.length, durationMs);
                const markerKey = String(Math.round(timeMs));
                const markerData = markersByTime.get(markerKey) || { timeMs, labels: [] };
                if (Number.isFinite(event.expectedMidi)) markerData.labels.push(midiName(event.expectedMidi)+" ("+gradeLabel(window.TastoGradeOf(event)||"miss")+")");
                markersByTime.set(markerKey, markerData);
            });
            markersByTime.forEach(markerData => {
                const timeMs = markerData.timeMs;
                const percent = Math.max(0, Math.min(100, (timeMs / durationMs) * 100));
                const marker = document.createElement("span");
                marker.className = "history-replay-mistake";
                marker.style.left = percent + "%";
                marker.textContent = "x";
                marker.title = "Review at " + formatTime(timeMs / 1000)
                    + (markerData.labels.length ? " - expected " + markerData.labels.join(", ") : "");
                ui.historyReplayMistakes.appendChild(marker);
            });
        }

        function updateHistoryReplayPlayhead() {
            if (!ui.historyReplayPlayhead || !historyReplay.sheetMap.length) {
                if (ui.historyReplayPlayhead) ui.historyReplayPlayhead.hidden = true;
                return;
            }
            let closest = historyReplay.sheetMap[0];
            for (const item of historyReplay.sheetMap) {
                if (item.time <= historyReplay.currentTime) closest = item;
                else break;
            }
            const x = closest.x || 0;
            ui.historyReplayPlayhead.hidden = false;
            ui.historyReplayPlayhead.style.left = Math.max(0, x - 2) + "px";
            if (ui.historyReplaySheetScroll && x > ui.historyReplaySheetScroll.scrollLeft + ui.historyReplaySheetScroll.clientWidth * 0.74) {
                ui.historyReplaySheetScroll.scrollLeft = Math.max(0, x - ui.historyReplaySheetScroll.clientWidth * 0.35);
            }
        }

        function historyReplayLoop(timestamp) {
            if (!historyReplay.isPlaying || !historyReplay.session) return;
            const delta = (timestamp - historyReplay.lastFrame) / 1000;
            historyReplay.lastFrame = timestamp;
            historyReplay.currentTime += delta;
            const events = historyReplay.session.events || [];
            while (historyReplay.nextIndex < events.length && (events[historyReplay.nextIndex].timestamp_ms || 0) / 1000 <= historyReplay.currentTime) {
                const event = events[historyReplay.nextIndex];
                triggerNoteOn(event.midi, "replay", event.velocity || 80);
                historyReplay.activeNotes.add(event.midi);
                const timer = setTimeout(() => {
                    triggerNoteOff(event.midi, "replay");
                    historyReplay.activeNotes.delete(event.midi);
                    historyReplay.timers.delete(timer);
                }, Math.max(event.duration_ms || 80, 80));
                historyReplay.timers.add(timer);
                historyReplay.nextIndex++;
            }
            if (historyReplay.currentTime >= historyReplay.duration) {
                historyReplay.currentTime = historyReplay.duration;
                historyReplay.isPlaying = false;
                releaseHistoryReplayNotes();
                updateHistoryReplayTransport();
                return;
            }
            updateHistoryReplayTransport();
            requestAnimationFrame(historyReplayLoop);
        }

        async function startHistoryReplay() {
            if (!historyReplay.session) return;
            await initAudio();
            if (historyReplay.currentTime >= historyReplay.duration) setHistoryReplayPosition(0);
            historyReplay.isPlaying = true;
            historyReplay.lastFrame = performance.now();
            updateHistoryReplayTransport();
            requestAnimationFrame(historyReplayLoop);
        }

        function openHistoryReplay(session) {
            stopHistoryReplay(false);
            historyReplay.session = session;
            historyReplay.duration = getSessionDurationSeconds(session);
            historyReplay.currentTime = 0;
            historyReplay.nextIndex = 0;
            setElementText(ui.historyReplayTitle, sessionSongName(session, "Session replay"));
            show(ui.historyReplayPanel, true);
            historyReplay.notes = getHistoryReplaySheetNotes(session).sort((a,b) => a.time-b.time);


            updateReplayView();
            renderHistoryReplayMistakes(session);
            updateHistoryReplayTransport();
        }

        function openHistoryAnalysis(session) {
            const summary = session.summary || {};
            state.analysisEvents = Array.isArray(session.analysis) ? session.analysis.slice() : [];
            state.analysisContext = {
                songName: sessionSongName(session),
                expectedCount: summary.expected_notes ?? session.expected_notes ?? state.analysisEvents.length,
                durationMs: summary.duration_ms ?? session.duration_ms ?? 0,
                createdAt: session.created_at,
                savedSummary:summary
            };
            switchTab("analysis");
        }

        // Single per-song entry point: analysis charts and replay player.
        function openHistoryReview(session) {
            if (!session) return;
            state.reviewSession = session;
            openHistoryAnalysis(session);
            openHistoryReplay(session);
        }

        function getSessions() {
            try { const saved=JSON.parse(localStorage.getItem("pianoSessionsV033") || "[]"); return Array.isArray(saved)?saved.filter(item=>item&&typeof item==="object"):[]; } catch (e) { return []; }
        }

        function syncSessionToDatabase(session) {
            if (!window.PSM_CONFIG?.isLoggedIn || !window.PSM_CONFIG?.apiBase || !session) return;
            fetch(window.PSM_CONFIG.apiBase + "/save_performance.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify(session)
            }).then(r=>r.json()).then(d=>{if(d.tokens_gained>0 && window.PSMModal) PSMModal.toast("+"+d.tokens_gained+" Music Tokens","success");}).catch(() => {});
        }

        function saveSession(session, options = {}) {
            if(session?.completed_song!==true||!session.expected_notes||!Array.isArray(session.analysis)||session.analysis.filter(e=>!e.extra).length<session.expected_notes)return;
            session.song_name = sessionSongName(session, state.songName);
            session.song_file_name = session.song_file_name || state.songFileName || session.song_name;
            session.summary = session.summary || {};
            session.summary.song_name = session.song_name;
            session.summary.song_file_name = session.song_file_name;
            const sessions = getSessions();
            sessions.unshift(session);
            try { localStorage.setItem("pianoSessionsV033", JSON.stringify(sessions.slice(0, 50))); } catch (e) {}
            setElementText($("stat-total"), String(session.summary.total_notes));
            setElementText($("stat-duration"), (session.duration_ms / 1000).toFixed(1) + "s");
            syncSessionToDatabase(session);
            if (options.showModal !== false) ui.modalSession?.classList.add("open");
            historyPage=1;
            loadHistory();
        }

        let historyPageSizeChoice="10";
        let historyPage=1;
        function historyPageWindow(total,requested){
            const historyPageSize=historyPageSizeChoice==="all"?Math.max(1,total):Number(historyPageSizeChoice);
            const pages=Math.max(1,Math.ceil(total/historyPageSize));
            const page=Math.max(1,Math.min(pages,Number.isInteger(requested)?requested:1));
            const start=(page-1)*historyPageSize;
            return {page,pages,start,end:Math.min(total,start+historyPageSize)};
        }
        function loadHistory(requested=historyPage) {
            if (!ui.historyList) return;
            const sessions = getSessions();
            const {page,pages,start,end}=historyPageWindow(sessions.length,requested);
            historyPage=page;
            const range=$("history-range");
            if(range)range.textContent=sessions.length?"Showing "+(start+1)+"–"+end+" of "+sessions.length+" sessions":"0 sessions";
            for(const suffix of ["-top",""]){
                const pager=$("history-pagination"+suffix),numbers=$("history-pages"+suffix);
                if(pager)pager.hidden=sessions.length<=5;
                const pageControlsVisible=pages>1;
                if($("history-prev"+suffix)){$("history-prev"+suffix).hidden=!pageControlsVisible;$("history-prev"+suffix).disabled=page<=1;}
                if($("history-next"+suffix)){$("history-next"+suffix).hidden=!pageControlsVisible;$("history-next"+suffix).disabled=page>=pages;}
                if(numbers)numbers.hidden=!pageControlsVisible;
                const sizeSelect=$("history-page-size"+suffix);
                if(sizeSelect)sizeSelect.value=historyPageSizeChoice;
                if(numbers){
                    numbers.replaceChildren();
                    // Keep first/last and neighboring pages visible if the cache grows.
                    let last=0;
                    for(let n=1;n<=pages;n++){
                        if(n!==1&&n!==pages&&Math.abs(n-page)>1)continue;
                        if(last&&n-last>1){const gap=document.createElement("span");gap.className="history-page-gap";gap.textContent="…";numbers.append(gap);}
                        const button=document.createElement("button");button.type="button";button.className="btn secondary history-page-number";button.textContent=String(n);
                        button.setAttribute("aria-label","Page "+n);
                        if(n===page)button.setAttribute("aria-current","page");
                        button.addEventListener("click",()=>{loadHistory(n);numbers.querySelector('[aria-current="page"]')?.focus({preventScroll:true});});
                        numbers.append(button);last=n;
                    }
                }
            }
            ui.historyList.innerHTML = "";
            ui.historyList.scrollTop=0;
            if (!sessions.length) {
                ui.historyList.innerHTML = '<p class="empty-state">No sessions saved yet.</p>';
                return;
            }
            sessions.slice(start,end).forEach(session => {
                const item = document.createElement("div");
                item.className = "session-item";
                const summary = session.summary || {};
                const songName = sessionSongName(session);
                const stats=window.TastoGradeSummary(session.analysis||[],summary.expected_notes??session.expected_notes??0);
                const graded=stats.available&&(stats.hasGrades||summary.scoring_version==="grades-v1");
                const rank=window.TastoRankForScore(graded?stats.score:summary.score);
                const rawLabel=graded?'<span>Score <b>'+formatPoints(stats.raw_score)+'</b></span><span>Max combo <b>'+formatPoints(stats.max_combo)+'×</b></span>':'<span>Original scoring</span>';
                const duration = formatTime((summary.duration_ms || session.duration_ms || 0) / 1000);
                const createdAt = session.created_at ? new Date(session.created_at).toLocaleString() : "Saved session";
                item.innerHTML = '<div><strong class="session-title">' + escapeHtml(songName) + '</strong><div class="session-metrics"><span>' + escapeHtml(createdAt) + '</span><span class="game-rank history-game-rank" data-rank="'+rankTheme(rank)+'">'+escapeHtml(rank)+'</span>' + rawLabel + '<span>Time <b>' + duration + '</b></span></div></div><div class="piano-actions"><button class="btn secondary" data-action="review" data-id="' + escapeHtml(session.session_id) + '">Review</button></div>';
                ui.historyList.appendChild(item);
            });
            ui.historyList.querySelectorAll("button").forEach(button => {
                button.addEventListener("click", () => {
                    const session = sessions.find(item => String(item.session_id) === button.dataset.id);
                    if (!session) return;
                    if (button.dataset.action === "review") openHistoryReview(session);
                });
            });
        }

        async function connectMidi() {
            if (!navigator.requestMIDIAccess) {
                setElementText(ui.midiStatus, "MIDI Not Supported");
                return;
            }

            // Delegate to the global MidiManager which handles permission & device
            // prompting across all pages.
            if (window.MidiManager) {
                await window.MidiManager.connect();
                // Update status display based on manager state
                if (window.MidiManager.isConnected()) {
                    const input = window.MidiManager.getConnectedInput();
                    setElementText(ui.midiStatus, "Connected: " + (input?.name || "Device"));
                    if (ui.midiStatusDot) ui.midiStatusDot.className = "status-dot connected";
                } else {
                    setElementText(ui.midiStatus, "No MIDI Devices");
                    if (ui.midiStatusDot) ui.midiStatusDot.className = "status-dot";
                }
                return;
            }

            // Fallback: legacy direct access (MidiManager not loaded)
            try {
                const access = await navigator.requestMIDIAccess({ sysex: false });
                if (access.inputs.size === 0) {
                    setElementText(ui.midiStatus, "No MIDI Devices");
                    if (ui.midiStatusDot) ui.midiStatusDot.className = "status-dot";
                    return;
                }
                access.inputs.forEach(input => {
                    input.onmidimessage = event => {
                        const [status, note, velocity] = event.data;
                        const command = status & 0xf0;
                        if (command === 0x90 && velocity > 0) initAudio().then(() => triggerNoteOn(note, "midi", velocity));
                        if (command === 0x80 || (command === 0x90 && velocity === 0)) triggerNoteOff(note, "midi");
                    };
                });
                const first = Array.from(access.inputs.values())[0];
                setElementText(ui.midiStatus, "Connected: " + first.name);
                if (ui.midiStatusDot) ui.midiStatusDot.className = "status-dot connected";
            } catch (e) {
                setElementText(ui.midiStatus, "MIDI Not Available");
                if (ui.midiStatusDot) ui.midiStatusDot.className = "status-dot";
            }
        }

        // Listen to globalMidiMessage so piano.php receives notes from MidiManager
        // (handles reconnect across pages without needing to re-click "Connect MIDI")
        window.addEventListener("globalMidiMessage", event => {
            if(state.mode==="sequencer")return;
            const { type, note, velocity } = event.detail;
            if (type === "noteon") {
                initAudio().then(() => triggerNoteOn(note, "midi", velocity));
            } else if (type === "noteoff") {
                triggerNoteOff(note, "midi");
            }
        });

        // Mark bound vs unregistered fields, and flag duplicate binds in red.
        function refreshBindStates() {
            const grid = $("keybinds-grid");
            if (!grid) return;
            const counts = {};
            const inputs = [...grid.querySelectorAll("input")];
            inputs.forEach(input => {
                const value = (input.value || "").toLowerCase();
                if (value) counts[value] = (counts[value] || 0) + 1;
            });
            inputs.forEach(input => {
                const value = (input.value || "").toLowerCase();
                const cell = input.closest(".kb-key");
                if (cell) {
                    cell.classList.toggle("is-bound", value !== "");
                    cell.classList.toggle("is-empty", value === "");
                    cell.classList.toggle("is-dup", value !== "" && counts[value] > 1);
                }
                if (value !== "" && counts[value] > 1) input.title = "Duplicate bind: also used by another key";
                else input.removeAttribute("title");
            });
        }

        function serializeBindGrid() {
            const grid = $("keybinds-grid");
            const entries = [];
            grid?.querySelectorAll("input").forEach(input => {
                if (input.value) entries.push(input.value.toLowerCase() + ":" + input.dataset.midi);
            });
            return JSON.stringify(entries.sort());
        }

        function openKeybindsModal() {
            const modal = $("modal-keybinds");
            const grid = $("keybinds-grid");
            if (!modal || !grid) return;
            grid.innerHTML = "";
            // The grid shows the ACTIVE preset. Built-ins are fixed, so their
            // fields render blurred read-only — only the Custom map is editable.
            const viewingCustom = activeKeybindPreset() === "custom";
            let displayMap = null;
            try {
                if (viewingCustom) {
                    displayMap = window.PianoCore?.getCustomKeybinds?.() || null;
                } else {
                    const presets = window.PianoCore?.KEYBIND_PRESETS || null;
                    if (presets && presets[activeKeybindPreset()]) displayMap = { ...presets[activeKeybindPreset()] };
                }
            } catch (e) {}
            if (!displayMap || !Object.keys(displayMap).length) displayMap = { ...currentKeyMap };
            const mappedByMidi = {};
            Object.entries(displayMap).forEach(([key, midi]) => { mappedByMidi[midi] = key; });
            const makeBindInput = (midi, editable) => {
                const input = document.createElement("input");
                input.type = "text";
                input.maxLength = 1;
                input.dataset.midi = String(midi);
                input.value = mappedByMidi[midi] || "";
                input.setAttribute("aria-label", "Computer key for " + midiName(midi).toUpperCase());
                input.disabled = !editable;
                input.addEventListener("keydown", event => {
                    if (event.key === "Tab") return;
                    event.preventDefault();
                    if (event.key === "Backspace" || event.key === "Delete") {
                        input.value = "";
                    } else if (event.key.length === 1) {
                        input.value = event.key.toLowerCase();
                    } else {
                        // Shift, Esc, F-keys, arrows etc. cannot be bound — flash it.
                        input.classList.remove("kb-invalid");
                        void input.offsetWidth;
                        input.classList.add("kb-invalid");
                        setTimeout(() => input.classList.remove("kb-invalid"), 600);
                        return;
                    }
                    refreshBindStates();
                });
                return input;
            };
            const makeKeyCell = (midi, editable) => {
                const cell = document.createElement("label");
                cell.className = "kb-key " + (isBlackKey(midi) ? "kb-black" : "kb-white");
                const note = document.createElement("span");
                note.className = "kb-note";
                note.textContent = midiName(midi).toUpperCase();
                cell.append(note, makeBindInput(midi, editable));
                return cell;
            };
            // One horizontal strip per octave, ordered low to high (partial edge octaves included)
            const octaveOf = (midi) => Math.floor(midi / 12) - 1;
            const groups = [];
            for (let midi = START_NOTE; midi <= END_NOTE; midi++) {
                const octave = octaveOf(midi);
                let group = groups.find(g => g.octave === octave);
                if (!group) {
                    group = { octave, midis: [] };
                    groups.push(group);
                }
                group.midis.push(midi);
            }
            groups.forEach(group => {
                const section = document.createElement("section");
                section.className = "kb-octave";
                const head = document.createElement("div");
                head.className = "kb-octave-head";
                const num = document.createElement("span");
                num.className = "kb-octave-num";
                num.textContent = String(group.octave);
                const range = document.createElement("span");
                range.className = "kb-octave-range";
                range.textContent = midiName(group.midis[0]).toUpperCase() + "–" + midiName(group.midis[group.midis.length - 1]).toUpperCase();
                head.append(num, range);
                const strip = document.createElement("div");
                strip.className = "kb-strip";
                const whites = group.midis.filter(midi => !isBlackKey(midi));
                whites.forEach(midi => strip.appendChild(makeKeyCell(midi, viewingCustom)));
                group.midis.filter(midi => isBlackKey(midi)).forEach(midi => {
                    const cell = makeKeyCell(midi, viewingCustom);
                    const precedingWhites = whites.filter(w => w < midi).length;
                    cell.style.left = (precedingWhites / whites.length * 100) + "%";
                    strip.appendChild(cell);
                });
                section.append(head, strip);
                grid.appendChild(section);
            });
            grid.classList.toggle("viewing-builtin", !viewingCustom);
            const saveBtn = $("btn-keybinds-save");
            if (saveBtn) {
                saveBtn.disabled = !viewingCustom;
                saveBtn.title = viewingCustom ? "" : "Switch to the Custom preset to edit keybinds";
            }
            if (!grid.dataset.bindWatch) {
                grid.dataset.bindWatch = "1";
                grid.addEventListener("input", refreshBindStates);
            }
            refreshBindStates();
            syncPresetRadio();
            grid.dataset.snapshot = serializeBindGrid();
            modal.classList.add("open");
        }

        function resetPiano() {
            loadGeneration++;
            cancelPlaySession();
            clearPieceUrl();
            stopHistoryReplay(true);
            stopPlayback();
            if (synth && synth.releaseAll) synth.releaseAll();
            state.displayNotes = [];
            state.customTrackLoaded = false;
            state.songName = "No MIDI loaded";
            state.songFileName = "";
            state.midiId = null;
            currentMidiFile = null;
            state.loadedTracks = [];
            state.playbackNotes = [];
            state.sheetMap = [];
            state.timeSignatureNumerator = 4;
            state.timeSignatureDenominator = 4;
            state.measureBeats = 4;
            playback.currentTime = 0;
            playback.duration = 0;
            playback.nextIndex = 0;
            state.analysisEvents = [];
            state.playExpectedNotes = [];
            state.playExpectedIndex = 0;
            state.playChordPressed.clear();
            state.playPromptStartedAt = 0;
            state.playSessionFinishing = false;
            state.analysisContext = null;
            state.trainIndex = 0;
            state.trainPressed.clear();
            setElementText(ui.dispNote, "--");
            setElementText(ui.dispMode, modeTitle(state.mode));
            setElementText(ui.midiTime, "0:00 / 0:00");
            if (ui.midiProgress) ui.midiProgress.value = 0;
            show(ui.midiPlayerControls, false);
            show(ui.songInfoPanel, false);
            show(ui.trainControls, isPracticeMode() && state.customTrackLoaded);
            const loadBanner = $("song-load-banner");
            if (loadBanner) loadBanner.style.display = "none";
            const bannerStats = $("song-banner-stats");
            if (bannerStats) bannerStats.textContent = "";
            show(ui.livePanel, false);
            state.sheetFollow = true;
            if (ui.sheetFollowBtn) ui.sheetFollowBtn.hidden = true;
            show($("analysis-grid"), false);
            show($("analysis-empty"), true);
            state.reviewSession = null;
            if (ui.globalMidiUpload) ui.globalMidiUpload.value = "";
            document.querySelectorAll(".active-key,.train-hint,.last-note").forEach(key => key.classList.remove("active-key", "train-hint", "last-note"));
            resetPracticeLoop();
            switchTab(isPlayMode()?"play":"practice");
            renderStaff();
            updateTransport();
            updateTrainSeekLock();
            updateLivePlayStats();
        }

        // Sheet auto-follow: track the latest drawn note until the user
        // scrolls away manually; the jump arrow restores following.
        let sheetScrollTimer = null;

        function scrollSheetToEnd(smooth) {
            if (!ui.sheetScrollArea) return;
            state.lastSheetAutoScroll = Date.now();
            const left = Math.max(0, ui.sheetScrollArea.scrollWidth - ui.sheetScrollArea.clientWidth);
            if (smooth && !window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
                ui.sheetScrollArea.scrollTo({ left, behavior: "smooth" });
            } else {
                ui.sheetScrollArea.scrollLeft = left;
            }
            state.sheetFollow = true;
            if (ui.sheetFollowBtn) ui.sheetFollowBtn.hidden = true;
        }

        function onSheetScroll() {
            if (sheetScrollTimer) clearTimeout(sheetScrollTimer);
            sheetScrollTimer = setTimeout(() => {
                if (!ui.sheetScrollArea) return;
                // Ignore scroll events fired by our own smooth animation.
                if (Date.now() - state.lastSheetAutoScroll < 500) return;
                const area = ui.sheetScrollArea;
                const atEnd = area.scrollWidth - area.scrollLeft - area.clientWidth <= 24;
                state.sheetFollow = atEnd;
                if (ui.sheetFollowBtn) ui.sheetFollowBtn.hidden = atEnd;
            }, 150);
        }

        // Free play (no song loaded): persistent latest-note highlight that
        // moves with each new press, like the song-mode hint does.
        function clearLastNote() {
            document.querySelectorAll(".key.last-note").forEach(key => key.classList.remove("last-note"));
        }

        function markLastNote(actualMidi, source) {
            clearLastNote();
            const litKey = ui.keyboard?.querySelector('.key[data-midi="' + uiMidiFor(actualMidi, source) + '"]');
            if (litKey) litKey.classList.add("last-note");
        }

        // Free play (no song loaded): keep the latest pressed key in view.
        function snapKeyboardToKey(midi) {
            if (state.octaveFold || !ui.keyboard) return;
            const key = ui.keyboard.querySelector('.key[data-midi="' + midi + '"]');
            if (!key) return;
            const viewLeft = ui.keyboard.scrollLeft;
            const viewWidth = ui.keyboard.clientWidth;
            const keyWidth = key.offsetWidth || keyWidthWhite;
            if (key.offsetLeft < viewLeft + 8 || key.offsetLeft + keyWidth > viewLeft + viewWidth - 8) {
                const left = Math.max(0, key.offsetLeft + keyWidth / 2 - viewWidth / 2);
                if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) ui.keyboard.scrollLeft = left;
                else ui.keyboard.scrollBy({ left: left - viewLeft, behavior: "smooth" });
            }
        }

        function updateScrollZoneLimits() {
            if (!ui.keyboard || !ui.scrollZoneLeft || !ui.scrollZoneRight) return;
            ui.scrollZoneLeft.classList.toggle("at-limit", ui.keyboard.scrollLeft <= 2);
            ui.scrollZoneRight.classList.toggle("at-limit", ui.keyboard.scrollLeft >= ui.keyboard.scrollWidth - ui.keyboard.clientWidth - 2);
        }

        document.querySelectorAll("#piano-app .tab[data-mode]").forEach(tab=>tab.addEventListener("click",async()=>{
            if(tab.dataset.mode===state.mode)return;
            if(!await confirmDiscardAttempt())return;
            switchTab(tab.dataset.mode);
        }));
        window.addEventListener("beforeunload",event=>{if(state.playSessionActive||startingAttempt){event.preventDefault();event.returnValue="";}});
        const libraryDialog=$("piano-library-dialog"),libraryPiece=$("piano-library-piece"),libraryFilter=$("piano-library-filter");
        const libraryOptions=Array.from(libraryPiece?.options||[]).map(o=>({value:o.value,label:o.textContent}));
        $("btn-load-library")?.addEventListener("click",()=>{if(libraryFilter)libraryFilter.value="";filterLibrary();libraryDialog?.showModal();});
        $("piano-library-close")?.addEventListener("click",()=>libraryDialog?.close());
        function filterLibrary(){
            if(!libraryPiece)return;
            const q=(libraryFilter?.value||"").trim().toLowerCase();
            libraryPiece.replaceChildren();
            libraryOptions.filter(o=>o.label.toLowerCase().includes(q)).forEach(o=>libraryPiece.add(new Option(o.label,o.value)));
            if(libraryPiece.options.length)libraryPiece.selectedIndex=0;
            if($("piano-library-load"))$("piano-library-load").disabled=!libraryPiece.options.length;
        }
        libraryFilter?.addEventListener("input",filterLibrary);
        $("piano-library-load")?.addEventListener("click",()=>{const id=Number(libraryPiece?.value||0);if(!id)return;libraryDialog?.close();loadLibraryPiece(id);});
        libraryPiece?.addEventListener("dblclick",()=>{$("piano-library-load")?.click();});
        document.querySelectorAll("[data-practice-display]").forEach(button=>button.addEventListener("click",()=>{
            state.practiceDisplay=button.dataset.practiceDisplay;
            try{if (root.dataset.standalonePlay !== "1") localStorage.setItem("tasto-practice-display",state.practiceDisplay);}catch{}
            applyPracticeDisplay();
            if(!isFallingPractice()){renderStaff();updateTransport();focusSheetOnTime(playback.currentTime);}
            button.blur();refreshRhythmHints();
        }));
        $("falling-note-speed")?.addEventListener("change",event=>{falling.lookAhead=Number(event.target.value)||4;});
        // Copy the loaded practice arrangement, or load an exported editor copy.
        // The editor never mutates the original library piece.
        if(root.dataset.canSequence==="1"){
            window.addEventListener("psm:sequencer-copy-request",()=>{
                const tracks=state.loadedTracks.map((t,i)=>({name:t.name||"Track "+(i+1),program:Number(t.program)||0,notes:state.playbackNotes.filter(n=>n.trackIndex===i).map(n=>({midi:n.midi,beat:n.beat,duration:n.durationBeats,velocity:n.velocity/127}))}));
                window.dispatchEvent(new CustomEvent("psm:sequencer-copy-response",{detail:{name:state.songName,tracks,bpm:state.sourceBpm||120}}));
            });
            window.addEventListener("psm:sequencer-practice",event=>{
                if(event.detail?.file instanceof File)loadMidiFile(event.detail.file);
            });
        }
        ui.btnMidi?.addEventListener("click", connectMidi);

        // Reflect any MIDI device already connected from a previous page visit
        if (window.MidiManager && window.MidiManager.isConnected()) {
            const input = window.MidiManager.getConnectedInput();
            setElementText(ui.midiStatus, "Connected: " + (input?.name || "Device"));
            if (ui.midiStatusDot) ui.midiStatusDot.className = "status-dot connected";
        }

        ui.globalMidiUpload?.addEventListener("change", event=>{const file=event.target.files[0];event.target.value="";if(file)loadMidiFile(file);});
        async function toggleSongTransport(){
            if(!state.customTrackLoaded||startingAttempt||timelineDrag)return;
            if(isPlayMode()){
                if(state.playSessionActive){
                    if(playback.isPlaying)pauseScoredPlay();
                    else resumeScoredPlay();
                }else if (root.dataset.standalonePlay === "1") beginPlaySession();
                else showPlaySessionPrompt();
                return;
            }
            if(!isPracticeMode())return;
            if(playback.isPlaying){pausePractice();return;}
            try{await initAudio();if(isPracticeMode()&&!playback.isPlaying)startPlayback();}catch(e){PSMModal.toast("Audio could not start: "+e.message,"error");}
        }
        ui.btnPlayPause?.addEventListener("click",()=>{ui.btnPlayPause.blur();toggleSongTransport();});
        $("btn-transport-reset")?.addEventListener("click",async()=>{
            if(!state.customTrackLoaded)return;
            if(isPracticeMode()){seekPractice(practiceLoop.enabled?practiceLoop.start:0);return;}
            if(!await confirmDiscardAttempt())return;cancelPlaySession();beginPlaySession();
        });
        $("btn-cancel-attempt")?.addEventListener("click",async()=>{if(await confirmDiscardAttempt())cancelPlaySession();});
        ui.midiProgress?.addEventListener("input",event=>{if(isPracticeMode()&&!timelineDrag)seekPractice(Number(event.target.value)/100*playback.duration);});
        const timeAtPointer=e=>{const r=ui.midiProgress.getBoundingClientRect();return Math.max(0,Math.min(1,(e.clientX-r.left)/Math.max(1,r.width)))*playback.duration;};
        ui.midiProgress?.addEventListener("pointerdown",e=>{
            if(!isPracticeMode()||!state.customTrackLoaded||e.button!==0)return;
            e.preventDefault();ui.midiProgress.focus();ui.midiProgress.setPointerCapture(e.pointerId);
            timelineDrag={start:timeAtPointer(e),x:e.clientX,resume:playback.isPlaying,moved:false};stopPlayback();
        });
        ui.midiProgress?.addEventListener("pointermove",e=>{
            if(!timelineDrag)return;if(Math.abs(e.clientX-timelineDrag.x)>5)timelineDrag.moved=true;if(!timelineDrag.moved)return;
            const range=snapPracticeRange(timelineDrag.start,timeAtPointer(e)),region=$("piano-loop-region");
            if(!range)return;
            region.hidden=false;region.style.left=range.start/playback.duration*100+"%";region.style.width=(range.end-range.start)/playback.duration*100+"%";
        });
        ui.midiProgress?.addEventListener("pointerup",e=>{
            if(!timelineDrag)return;const d=timelineDrag,t=timeAtPointer(e);timelineDrag=null;
            if(d.moved){
                const range=snapPracticeRange(d.start,t);
                if(range&&setPracticeLoop(d.start,t,true,range))seekPractice(range.start,d.resume);
                else seekPractice(t,d.resume);
            }else seekPractice(t,d.resume);
            ui.midiProgress.blur();updateSessionControls();
        });
        ui.midiProgress?.addEventListener("pointercancel",()=>{if(timelineDrag){const d=timelineDrag;timelineDrag=null;updateLoopUI();if(d.resume)startPlayback();updateSessionControls();}});
        $("practice-loop")?.addEventListener("change",e=>setPracticeLoop(practiceLoop.start,practiceLoop.end,e.target.checked,
            Number.isFinite(practiceLoop.lastOnset)?{start:practiceLoop.start,end:practiceLoop.end,lastOnset:practiceLoop.lastOnset}:null));
        $("practice-loop-start")?.addEventListener("change",e=>{const v=Number(e.target.value);e.target.blur();setPracticeLoop(v,practiceLoop.end,true);updateLoopUI();});
        $("practice-loop-end")?.addEventListener("change",e=>{const v=Number(e.target.value);e.target.blur();setPracticeLoop(practiceLoop.start,v,true);updateLoopUI();});
        $("practice-set-a")?.addEventListener("click",()=>setPracticeLoop(playback.currentTime,practiceLoop.end,true));
        $("practice-set-b")?.addEventListener("click",()=>setPracticeLoop(practiceLoop.start,playback.currentTime,true));
        $("practice-clear-loop")?.addEventListener("click",()=>setPracticeLoop(0,playback.duration,false));
        $("practice-flow")?.addEventListener("change",event=>{
            if(!isPracticeMode())return;
            const wasPlaying=playback.isPlaying,position=wasPlaying?Math.max(0,rhythmTime()):playback.currentTime;
            practiceFlow=event.target.checked?"wait":"tempo";
            try{localStorage.setItem("tasto-practice-flow",practiceFlow);}catch{}
            event.target.blur();
            if(wasPlaying)seekPractice(position,true);
            else{updateSessionControls();refreshRhythmHints();judgement(waitForInputEnabled()?"Step-by-step · play the highlighted keys to start":"Follow tempo · press Play to begin");}
        });
        $("practice-guide")?.addEventListener("change",event=>{
            event.target.blur();
            if(!guideAudioEnabled()){try{rhythm.guide?.releaseAll();}catch{}return;}
            const run=rhythm.run;
            initAudio().then(()=>{if(run===rhythm.run&&guideAudioEnabled()){ensureGuideAudio();syncGuideAudio();}}).catch(e=>PSMModal.toast("Audio could not start: "+e.message,"error"));
        });
        ui.muteOtherTracks?.addEventListener("change",event=>{
            event.target.blur();
            syncGuideAudio();
        });
        window.addEventListener("blur",()=>{
            if(playback.isPlaying&&isPracticeMode())pausePractice();
            else if(playback.isPlaying&&isPlayMode())pauseScoredPlay();
            releaseAllManualNotes();
        });
        document.addEventListener("visibilitychange",()=>{
            if(document.hidden&&startingAttempt)cancelPlaySession();
            else if(document.hidden&&playback.isPlaying){
                if(isPracticeMode())pausePractice();
                else if(isPlayMode())pauseScoredPlay();
            }
        });
        ui.btnTracksEnableAll?.addEventListener("click", () => {
            ui.trackListContainer?.querySelectorAll("input[type=checkbox]").forEach(input => input.checked = true);
            renderStaff();
            updateSongInfo();
            resetTrainPosition();
        });
        ui.btnTracksDisableAll?.addEventListener("click", () => {
            ui.trackListContainer?.querySelectorAll("input[type=checkbox]").forEach(input => input.checked = false);
            renderStaff();
            updateSongInfo();
            resetTrainPosition();
        });
        ui.btnPlaySessionStart?.addEventListener("click", beginPlaySession);
        ui.btnPlaySessionCancel?.addEventListener("click", hidePlaySessionPrompt);
        $("result-retry")?.addEventListener("click", () => location.reload());
        $("replay-view")?.addEventListener("change", updateReplayView);
        ui.btnHistoryReplayPlay?.addEventListener("click", () => {
            if (historyReplay.isPlaying) stopHistoryReplay(false);
            else startHistoryReplay();
        });
        ui.btnHistoryReplayBack?.addEventListener("click", () => stopHistoryReplay(true));
        ui.historyReplayProgress?.addEventListener("input", event => {
            const wasPlaying = historyReplay.isPlaying;
            historyReplay.isPlaying = false;
            setHistoryReplayPosition((Number(event.target.value) / 100) * (historyReplay.duration || 0));
            if (wasPlaying) startHistoryReplay();
        });
        $("btn-reset")?.addEventListener("click",async()=>{if(await confirmDiscardAttempt())resetPiano();});
        const unload=async()=>{if(await confirmDiscardAttempt())resetPiano();};
        $("btn-unload-song")?.addEventListener("click",unload);
        $("btn-discard-song")?.addEventListener("click",unload);
        $("btn-modal-close")?.addEventListener("click", () => ui.modalSession?.classList.remove("open"));
        $("btn-zoom-in")?.addEventListener("click", () => {
            state.sheetZoom = Math.min(2.5, Number((state.sheetZoom + 0.15).toFixed(2)));
            applySheetZoom();
            showZoomControls();
        });
        $("btn-zoom-out")?.addEventListener("click", () => {
            state.sheetZoom = Math.max(0.45, Number((state.sheetZoom - 0.15).toFixed(2)));
            applySheetZoom();
            showZoomControls();
        });
        ui.sheetScrollArea?.addEventListener("mouseenter", showZoomControls);
        ui.sheetScrollArea?.addEventListener("wheel", showZoomControls, { passive: true });
        ui.sheetScrollArea?.addEventListener("scroll", onSheetScroll, { passive: true });
        $("sheet-follow-btn")?.addEventListener("click", () => scrollSheetToEnd(true));
        ui.scrollZoneLeft?.addEventListener("click", () => ui.keyboard?.scrollBy({ left: -7 * keyWidthWhite, behavior: "smooth" }));
        ui.scrollZoneRight?.addEventListener("click", () => ui.keyboard?.scrollBy({ left: 7 * keyWidthWhite, behavior: "smooth" }));
        ui.keyboard?.addEventListener("scroll", updateScrollZoneLimits, { passive: true });
        $("show-labels")?.addEventListener("change", event => {
            state.showLabels = event.target.checked;
            buildMainPiano();
        });
        const volumeSlider = $("volume-slider");
        const volumeLevel = $("volume-level");
        const muteBtn = $("btn-mute");
        // Page-local volume state lives here (initPianoPage closure scope).
        function applyVolume() {
            if (!synth) return;
            const level = state.muted ? 0 : state.volume;
            try {
                synth.volume.value = level <= 0 ? -Infinity : 20 * Math.log10(Math.max(0.001, level));
            } catch (e) {}
        }
        window.addEventListener("psm-audio-ready", applyVolume);
        const renderVolumeUi = () => {
            if (volumeSlider) volumeSlider.value = String(state.muted ? 0 : Math.round(state.volume * 100));
            if (volumeLevel) volumeLevel.textContent = state.muted ? "Muted" : Math.round(state.volume * 100) + "%";
            if (muteBtn) {
                muteBtn.querySelector("use")?.setAttribute("href",state.muted ? "#psm-icon-mute" : "#psm-icon-volume");
                muteBtn.setAttribute("aria-pressed", state.muted ? "true" : "false");
                muteBtn.setAttribute("aria-label", state.muted ? "Unmute piano" : "Mute piano");
            }
        };
        volumeSlider?.addEventListener("input", () => {
            state.volume = Math.max(0, Math.min(100, Number(volumeSlider.value) || 0)) / 100;
            if (state.volume > 0) state.muted = false;
            applyVolume();
            renderVolumeUi();
        });
        muteBtn?.addEventListener("click", () => {
            state.muted = !state.muted;
            applyVolume();
            renderVolumeUi();
        });
        ui.toggleStaffLabels?.addEventListener("change", event => {
            state.staffNoteLabels = event.target.checked;
            renderStaff();
            updateTransport();
        });
        $("btn-mode-full")?.addEventListener("click", () => {
            state.octaveFold = false;
            $("btn-mode-full")?.classList.add("active");
            $("btn-mode-fold")?.classList.remove("active");
            buildMainPiano();
            if (isPracticeMode()||isPlayMode()) refreshRhythmHints();
        });
        $("btn-mode-fold")?.addEventListener("click", () => {
            state.octaveFold = true;
            $("btn-mode-fold")?.classList.add("active");
            $("btn-mode-full")?.classList.remove("active");
            buildMainPiano();
            if (isPracticeMode()||isPlayMode()) refreshRhythmHints();
        });
        $("btn-octave-down")?.addEventListener("click", () => {
            state.baseOctave = Math.max(1, state.baseOctave - 1);
            setElementText($("disp-octave"), String(state.baseOctave));
            // Center C of the selected octave; clamping pins the lowest /
            // highest octaves to the leftmost / rightmost edge.
            buildMainPiano((state.baseOctave + 1) * 12, true);
        });
        $("btn-octave-up")?.addEventListener("click", () => {
            state.baseOctave = Math.min(7, state.baseOctave + 1);
            setElementText($("disp-octave"), String(state.baseOctave));
            // Center C of the selected octave; clamping pins the lowest /
            // highest octaves to the leftmost / rightmost edge.
            buildMainPiano((state.baseOctave + 1) * 12, true);
        });
        $("btn-keybinds")?.addEventListener("click", openKeybindsModal);
        document.querySelectorAll('input[name="kb-preset"]').forEach(radio => {
            radio.addEventListener("change", () => {
                // Leaving Custom with unsaved edits discards them — confirm first.
                if (activeKeybindPreset() === "custom") {
                    const grid = $("keybinds-grid");
                    if (grid && grid.dataset.snapshot !== undefined && serializeBindGrid() !== grid.dataset.snapshot) {
                        if (!window.confirm("Switch preset without saving your Custom changes?")) {
                            syncPresetRadio();
                            return;
                        }
                    }
                }
                try { window.PianoCore?.setKeybindPresetId?.(radio.value); } catch (e) {}
                currentKeyMap = loadKeyMap();
                syncPresetRadio();
                pushSettingsToServer();
                openKeybindsModal();
            });
        });
        $("btn-keybinds-save")?.addEventListener("click", () => {
            // Built-in presets are fixed; the grid is read-only there.
            if (activeKeybindPreset() !== "custom") return;
            currentKeyMap = {};
            $("keybinds-grid")?.querySelectorAll("input").forEach(input => {
                if (input.value) currentKeyMap[input.value.toLowerCase()] = Number(input.dataset.midi);
            });
            saveKeyMap();
            // Saving means playing it: switch the active preset to Custom.
            // NOTE: no server re-read here — currentKeyMap already holds the
            // fresh grid values, and re-reading would restore the stale copy.
            try { window.PianoCore?.setKeybindPresetId?.("custom"); } catch (e) {}
            syncPresetRadio();
            pushSettingsToServer();
            $("modal-keybinds")?.classList.remove("open");
        });
        $("btn-keybinds-cancel")?.addEventListener("click", () => {
            $("modal-keybinds")?.classList.remove("open");
        });
        document.querySelector("#modal-keybinds .kb-modal-close")?.addEventListener("click", () => {
            $("modal-keybinds")?.classList.remove("open");
        });
        const resetCustomToPreset = async (presetId) => {
            const factory = window.PianoCore?.KEYBIND_PRESETS?.[presetId] || null;
            if (!factory) return;
            currentKeyMap = { ...factory };
            saveKeyMap();
            try { window.PianoCore?.setKeybindPresetId?.("custom"); } catch (e) {}
            // Await the push so the server copy matches before the grid
            // rebuilds from it; otherwise the stale copy would reappear.
            await pushSettingsToServer();
            openKeybindsModal();
        };
        $("btn-keybinds-reset")?.addEventListener("click", () => {
            const dialog = $("keybindsResetDialog");
            if (dialog && typeof dialog.showModal === "function") {
                if (!dialog.open) dialog.showModal();
            }
        });
        document.querySelectorAll("#keybindsResetDialog [data-reset-preset]").forEach(btn => {
            btn.addEventListener("click", () => {
                $("keybindsResetDialog")?.close();
                resetCustomToPreset(btn.dataset.resetPreset);
            });
        });
        document.querySelector("#keybindsResetDialog [data-reset-cancel]")?.addEventListener("click", () => {
            $("keybindsResetDialog")?.close();
        });
        $("keybindsResetDialog")?.addEventListener("click", (event) => {
            if (event.target.id === "keybindsResetDialog") event.target.close();
        });

        window.addEventListener("keydown", async event => {
            if(!(isPracticeMode()||isPlayMode())||event.repeat||event.ctrlKey||event.metaKey||event.altKey||event.defaultPrevented)return;
            if(document.querySelector("dialog[open], .modal-overlay.open")||state.playSessionPromptOpen)return;
            const focused=document.activeElement;
            const editing=focused?.isContentEditable||/^(SELECT|TEXTAREA)$/.test(focused?.tagName||"")||(focused?.tagName==="INPUT"&&!["checkbox","radio","button"].includes(focused.type));
            if(editing)return;
            if((event.code==="Space"||event.key==="Escape")&&state.customTrackLoaded){
                if(event.code==="Space"&&focused?.tagName==="INPUT")return;
                // Space starts an idle song; Esc toggles an existing transport.
                if(event.key==="Escape"&&!playback.isPlaying&&!state.playSessionActive&&!pausedPracticeChord)return;
                event.preventDefault();focused?.blur();toggleSongTransport();return;
            }
            const midi = currentKeyMap[event.key.toLowerCase()];
            if (midi === undefined || state.activeManualNotes.has(midi)) return;
            state.activeManualNotes.add(midi);
            await initAudio();
            if(state.activeManualNotes.has(midi)&&state.mode!=="sequencer")triggerNoteOn(midi, "keyboard");
        });
        window.addEventListener("keyup", event => {
            if(state.mode==="sequencer")return;
            const midi = currentKeyMap[event.key.toLowerCase()];
            if (midi === undefined||!state.activeManualNotes.has(midi)) return;
            state.activeManualNotes.delete(midi);
            triggerNoteOff(midi, "keyboard");
        });
        window.addEventListener("resize", () => {
            syncKeySizing();
            buildMainPiano();
        });

        if(root.dataset.prePlay==="1"&&$("practice-guide"))$("practice-guide").checked=true;
        for(const suffix of ["-top",""]){
            $("history-prev"+suffix)?.addEventListener("click",()=>loadHistory(historyPage-1));
            $("history-next"+suffix)?.addEventListener("click",()=>loadHistory(historyPage+1));
            $("history-page-size"+suffix)?.addEventListener("change",event=>{historyPageSizeChoice=event.target.value;loadHistory(1);});
        }
        buildMainPiano();
        renderStaff();
        loadHistory();
        const urlMode = new URLSearchParams(window.location.search).get("mode");
        const requestedMode = root.dataset.standalonePlay==="1" ? "play" : urlMode;
        const defaultMode = root.dataset.prePlay==="1" ? "practice" : root.dataset.canSequence==="1"&&!Number(root.dataset.pieceId||0)?"sequencer":"practice";
        switchTab((["piano","practice", "play", "analysis", "history"].includes(requestedMode) || (requestedMode==="sequencer"&&root.dataset.canSequence==="1")) ? requestedMode : defaultMode);

        // Shared library loader for the in-page picker and direct song links.
        async function loadLibraryPiece(pieceId){
            if(!pieceId||!await confirmDiscardAttempt())return;
            const requestId=++loadGeneration;
            const banner=$("song-load-banner"),bannerText=$("song-load-banner-text");
            if(banner){banner.hidden=false;banner.style.display="flex";}
            setElementText(bannerText,"Loading song piece…");
            try{
                const apiBase=window.PSM_CONFIG?.apiBase||"api";
                const response=await fetch(apiBase+"/get_song_piece.php?piece_id="+encodeURIComponent(pieceId));
                const data=await response.json();if(requestId!==loadGeneration)return;
                if(!response.ok||!data.success)throw Error(data.message||"Failed to load piece.");
                const label=data.song_name+" – "+data.piece_name;
                if(data.type==="midi_file"&&data.file_url){
                    const response=await fetch(data.file_url);if(!response.ok)throw Error("MIDI file not available.");
                    const blob=await response.blob();if(requestId!==loadGeneration)return;
                    await loadMidiFile(new File([blob],label+".mid",{type:"audio/midi"}),pieceId,requestId);return;
                }
                if(data.type!=="json_notes"||!Array.isArray(data.notes)||!data.notes.length)throw Error("Piece has no playable notes.");
                const BPM=120,SEC_PER_BEAT=60/BPM;
                const notes=data.notes.map(n=>{const beat=Number(n.beat??0),durationBeats=Number(n.durationBeats??1),midi=Number(n.midi??60);return {name:n.name||midiName(midi),midi,time:beat*SEC_PER_BEAT,beat,duration:durationBeats*SEC_PER_BEAT,durationBeats,ticks:null,durationTicks:null,velocity:80,trackIndex:0};}).filter(n=>Number.isFinite(n.time)&&Number.isFinite(n.duration)&&n.duration>0&&Number.isInteger(n.midi)&&n.midi>=0&&n.midi<=127).sort((a,b)=>a.time-b.time);
                if(!notes.length)throw Error("Piece has no valid notes.");
                cancelPlaySession();clearPieceUrl();state.displayNotes=[];stopPlayback();
                state.customTrackLoaded=true;state.songName=label;state.songFileName=label;state.midiId=pieceId;state.sourceBpm=BPM;
                state.loadedTracks=[{name:data.piece_name,notes:data.notes}];state.timeSignatureNumerator=4;state.timeSignatureDenominator=4;state.measureBeats=4;
                state.playbackNotes=notes;playback.duration=Math.max(...notes.map(n=>n.time+n.duration));playback.currentTime=0;playback.nextIndex=0;
                show(ui.midiPlayerControls,true);clearLastNote();rebuildTrackLists();resetPracticeLoop();switchTab(isPlayMode()?"play":"practice");renderStaff();updateSongInfo();updateTransport();updateTrainSeekLock();updateLivePlayStats();
            }catch(error){
                if(requestId!==loadGeneration)return;
                PSMModal.toast("Could not load song: "+error.message,"error");updateSongInfo();
            }
        }
        $("btn-start-game")?.addEventListener("click", () => {
            const pieceId = Number(state.midiId || root.dataset.pieceId || 0);
            const local = new URLSearchParams(location.search).get("local");
            if (!pieceId && !local) { PSMModal.alert({title:"Choose a song first",message:"Select and load a song version before starting."}); return; }
            const selected = Array.from(ui.trackListContainer?.querySelectorAll('input[data-track-index]') || [])
                .filter(input => input.checked)
                .map(input => input.dataset.trackIndex);
            if (!selected.length) { PSMModal.alert({title:"Choose at least one track",message:"Select one or more tracks to play."}); return; }
            const target = new URL(root.dataset.playUrl, window.location.href);
            target.searchParams.set("piece_id", String(pieceId));
            if (local) {
                target.searchParams.set("local", local);
                target.searchParams.set("name", currentMidiFile?.name || "Prepared song.mid");
            }
            target.searchParams.set("tracks", selected.join(","));
            const source = new URLSearchParams(location.search).get("from");
            if (source) target.searchParams.set("from", source);
            window.location.href = target.toString();
        });
        async function prepareCustomMidi(file, source) {
            const cache = await caches.open("tasto-prepared-midi");
            const key = new URL("prepared-midi-" + crypto.randomUUID(), location.href);
            await cache.put(key.href, new Response(file));
            const target = new URL(root.dataset.prePlayUrl, location.href);
            target.searchParams.set("local", key.pathname.split("/").pop());
            target.searchParams.set("name", file.name);
            target.searchParams.set("from", source);
            location.assign(target);
        }
        $("btn-open-preplay")?.addEventListener("click", async event => {
            if (state.customTrackLoaded && !state.midiId && currentMidiFile) {
                event.preventDefault();
                try {
                    await prepareCustomMidi(currentMidiFile, "piano");
                } catch { PSMModal.toast("Could not prepare this MIDI file.", "error"); }
                return;
            }
            if (!state.midiId) return;
            event.preventDefault();
            const target = new URL(root.dataset.prePlayUrl, window.location.href);
            target.searchParams.set("piece_id", String(state.midiId));
            target.searchParams.set("from", "piano");
            window.location.href = target.toString();
        });

        const pieceId=Number(root.dataset.pieceId||0);
        async function loadInitialSong() {
            const params = new URLSearchParams(location.search);
            const local = params.get("local");
            if (pieceId > 0) await loadLibraryPiece(pieceId);
            else if (/^prepared-midi-[a-f0-9-]{36}$/.test(local || "")) {
                const cache = await caches.open("tasto-prepared-midi");
                const response = await cache.match(new URL(local, location.href).href);
                if (!response) throw Error("Prepared MIDI file is unavailable.");
                await loadMidiFile(new File([await response.blob()], params.get("name") || "Prepared song.mid"));
            }
            if (root.dataset.standalonePlay === "1" && state.customTrackLoaded) await beginPlaySession(true);
            if (root.dataset.prePlay === "1" && state.customTrackLoaded &&
                window.Tone?.context?.state === "running" && await initAudio()) startPlayback();
        }
        loadInitialSong().catch(error => PSMModal.toast(error.message, "error"));
    }

    function initGamePage() {
        const root = $("game-app");
        if (!root) return;
        syncKeySizing();
        const mode = root.dataset.gameMode;
        if (!["recognition", "identify"].includes(mode)) return;
        if (!JSON.parse(root.dataset.allowedGames || "[]").includes(mode)) return;
        $("gm-" + mode)?.classList.add("active-gm");
        if (mode === "recognition") initNoteRecognitionGame();
        else initIdentifyGame();
    }

    // Both training games share a lifecycle, but never share round state or prompts.
    function initNoteRecognitionGame() { return initCardGame("recognition", "gr", true); }
    function initIdentifyGame() { return initCardGame("identify", "gi", false); }

    function initCardGame(gameKey, prefix, staffMode) {
        const section = $("gm-" + gameKey);
        if (!section) return;
        const el = suffix => $(prefix + "-" + suffix);
        const piano = staffMode ? $("gr-piano") : $("gi-piano-keys");
        const card = el("card"), total = 10, low = 60, high = 71;
        let cards = [], index = 0, solved = 0, misses = 0, cardStarted = 0, started = 0;
        let active = false, paused = false, pausedAt = 0, timer = 0, advance = 0, answered = false;
        let score, sessionId, difficulty, attempts = [], lastTick = null;
        const held = new Map();

        function releaseKeys() {
            held.clear();
            try { synth?.releaseAll(); } catch {}
            piano.querySelectorAll(".active-key").forEach(key => key.classList.remove("active-key"));
        }
        function stop() {
            active = false; paused = false; answered = false;
            clearInterval(timer); clearTimeout(advance);
            releaseKeys();
        }
        function showSettings() {
            stop(); $("game-app").dataset.gameResult="0";
            show(el("active"), false); show(el("end"), false); show(el("settings"), true);
        }
        function returnToMenu() { stop(); location.assign($("game-app").dataset.menuUrl || "game.php"); }

        function drawStaff(midi) {
            const holder = $("gr-staff-el"), VF = getVexFlow();
            holder.replaceChildren();
            if (!VF) { holder.textContent = midiName(midi); return; }
            const renderer = new VF.Renderer(holder, VF.Renderer.Backends.SVG);
            renderer.resize(220, 130);
            const context = renderer.getContext();
            const stave = new VF.Stave(10, 25, 200);
            stave.addClef("treble").setContext(context).draw();
            const pitch = vfKeyForMidi(midi);
            const note = new VF.StaveNote({clef:"treble",keys:[pitch.key],duration:"q"});
            if (pitch.sharp) note.addModifier(new VF.Accidental("#"), 0);
            const voice = new VF.Voice({num_beats:4,beat_value:4}).setStrict(false);
            voice.addTickables([note]);
            new VF.Formatter().joinVoices([voice]).format([voice], 100);
            voice.draw(context, stave);
        }
        function showCard() {
            answered = false; cardStarted = Date.now(); lastTick = null;
            card.dataset.feedback = "";
            setElementText(el("progress"), "Card " + (index + 1) + " / " + total);
            setElementText(el("hint"), "Play the matching key");
            if (staffMode) drawStaff(cards[index]);
            else setElementText(el("note-name"), midiName(cards[index]));
            updateTimer();
        }
        function updateTimer() {
            if (!active || paused || answered) return;
            const left = StudioRound.seconds(gameKey) - (Date.now() - cardStarted) / 1000;
            const seconds = Math.max(0, Math.ceil(left));
            setElementText(el("beat"), seconds + "s");
            if (lastTick !== null && seconds < lastTick && seconds > 0) StudioRound.timerTick(seconds);
            lastTick = seconds;
            if (left <= 0) {
                misses++; attempts.push({card:index+1, expected:midiName(cards[index]), timeout:true});
                score.judge(false, card, "Time up");
                card.dataset.feedback = "wrong";
                setElementText(el("hint"), "Time up — try this note again");
                cardStarted = Date.now(); lastTick = null;
            }
        }
        function nextCard() {
            if (!active || paused || !answered) return;
            if (++index >= total) finish();
            else showCard();
        }
        function noteOn(midi, source = "pointer") {
            if (!active || paused || !Number.isInteger(midi) || midi < low || midi > high || held.has(source+":"+midi)) return;
            held.set(source+":"+midi, midi);
            try { synth?.triggerAttack(midiName(midi), Tone.now(), .74); } catch {}
            piano.querySelector('.key[data-midi="'+midi+'"]')?.classList.add("active-key");
            if (answered) return;
            const hit = midi === cards[index];
            attempts.push({card:index+1, expected:midiName(cards[index]), pressed:midiName(midi), correct:hit});
            score.judge(hit, card, hit ? "Correct" : "Miss");
            card.dataset.feedback = hit ? "correct" : "wrong";
            if (!hit) { misses++; setElementText(el("hint"), "Not quite — try again"); return; }
            answered = true; solved++;
            setElementText(el("hint"), "Correct!");
            clearTimeout(advance);
            advance = setTimeout(nextCard, 280);
        }
        function noteOff(midi, source = "pointer") {
            if (!held.delete(source+":"+midi)) return;
            if ([...held.values()].includes(midi)) return;
            try { synth?.triggerRelease(midiName(midi), Tone.now()); } catch {}
            piano.querySelector('.key[data-midi="'+midi+'"]')?.classList.remove("active-key");
        }
        function begin() {
            difficulty = StudioRound.level(gameKey);
            const pool = Array.from({length:12}, (_,i)=>low+i).filter(m=>difficulty!=="easy" || !isBlackKey(m));
            cards = [];
            for (let i=0;i<total;i++) {
                const choices = pool.filter(m=>m!==cards[i-1]);
                cards.push(choices[Math.floor(Math.random()*choices.length)]);
            }
            sessionId = newSessionId(); score = StudioRound.createScore(prefix);
            index = solved = misses = 0; attempts = [];
            active = true; paused = false; started = Date.now();
            show(el("settings"), false); show(el("end"), false); show(el("active"), true);
            showCard(); StudioRound.focusPiano(el("active")); timer = setInterval(updateTimer, 200);
        }
        function start() {
            initAudio().catch(() => {});
            stop();
            $("game-app").dataset.gameResult="0";
            show(el("settings"), false); show(el("end"), false); show(el("active"), true);
            StudioRound.start(begin, () => { showSettings(); el("settings").querySelector("input:checked")?.focus(); }, el("active"));
        }
        function pause() {
            if (!active || paused) return;
            paused = true; pausedAt = Date.now();
            clearTimeout(advance); releaseKeys();
            StudioRound.pause({
                resume() {
                    const delay = Date.now()-pausedAt;
                    started += delay; cardStarted += delay; paused = false;
                    StudioRound.focusPiano(el("active"));
                    if (answered) advance = setTimeout(nextCard, 120);
                    else updateTimer();
                },
                restart: start,
                exit: returnToMenu
            });
        }
        function finish() {
            const elapsed = Math.max(1, Math.round((Date.now()-started)/1000));
            stop();
            const accuracy = Math.round(100*solved/Math.max(1,solved+misses));
            StudioRound.result(el("report"), gameKey, score.points, accuracy, score.bestCombo);
            if (staffMode) {
                setElementText($("gre-time"), formatTime(elapsed));
                setElementText($("gre-avg"), (elapsed/total).toFixed(1)+"s");
                setElementText($("gre-solved"), solved+" / "+total);
            } else {
                setElementText($("gie-time"), formatTime(elapsed));
                setElementText($("gie-score"), solved+" / "+total);
                setElementText($("gie-acc"), accuracy+"%");
            }
            show(el("active"), false); show(el("end"), true);
            $("game-app").dataset.gameResult="1";
            window.scrollTo({top:0,behavior:"instant"});
            syncActivityToDatabase({
                activity_type:"GAME", title:"Game: "+(staffMode?"Note Recognition":"Key and Note"),
                session_id:sessionId, mode_key:staffMode?"game:recognition":"game:identify:key",
                shortcut_url:staffMode?"note-recognition.php":"key-and-note.php", score:score.points, accuracy, duration_seconds:elapsed,
                summary:{game:staffMode?"Note Recognition":"Key and Note",difficulty,best_streak:score.bestCombo,
                    cards_solved:solved,total_cards:total,notes_per_card:1,mistakes:misses,
                    correct:solved,total_rounds:total,mode:staffMode?"note":"key"},
                details:{cards:cards.map(midiName),attempts}
            }, el("report"));
        }
        // Build once: shared piano touch listeners retain their original callbacks.
        createPianoKeys(piano, {start:low,end:high,centered:true,showLabels:true,onDown:noteOn,onUp:noteOff});
        StudioRound.compactKeyboard(piano);
        el("start")?.addEventListener("click", start);
        el("replay")?.addEventListener("click", start);
        el("back")?.addEventListener("click", showSettings);
        el("return")?.addEventListener("click", returnToMenu);
        el("pause")?.addEventListener("click", pause);
        document.addEventListener("psm:game-menu", showSettings);
        window.addEventListener("keydown", async event => {
            if (!active || paused || event.repeat || event.ctrlKey || event.altKey || event.metaKey || event.defaultPrevented || document.querySelector("dialog[open]")) return;
            if (event.key==="Escape" || event.code==="Space") { event.preventDefault(); pause(); return; }
            if (/^(INPUT|SELECT|TEXTAREA)$/.test(document.activeElement?.tagName || "")) return;
            const midi = currentKeyMap[event.key.toLowerCase()];
            if (midi === undefined || midi<low || midi>high) return;
            event.preventDefault();
            await initAudio();
            noteOn(midi, "keyboard");
        });
        window.addEventListener("keyup", event => {
            const midi = currentKeyMap[event.key.toLowerCase()];
            if (midi !== undefined) noteOff(midi, "keyboard");
        });
        window.addEventListener("globalMidiMessage", event => {
            const {type,note,velocity} = event.detail || {};
            if (type==="noteon" && velocity!==0) noteOn(note,"midi");
            else if (type==="noteoff" || type==="noteon") noteOff(note,"midi");
        });
        return start;
    }

    // Archived Song Rhythm results use the same instrument, staff renderer and
    // recorded MIDI format as the live piano review, without creating a session.
    function initSavedPianoReplay() {
        const panel = $("saved-piano-replay"), data = $("saved-replay-data");
        if (!panel || !data) return;
        let session;
        try { session = JSON.parse(data.textContent); } catch { return; }
        const notes = (Array.isArray(session.events) ? session.events : [])
            .filter(e => Number.isInteger(e.midi) && e.midi >= 0 && e.midi <= 127 &&
                Number.isFinite(e.timestamp_ms) && e.timestamp_ms >= 0 &&
                Number.isFinite(e.duration_ms) && e.duration_ms > 0)
            .map(e => ({midi:e.midi,name:midiName(e.midi),time:e.timestamp_ms/1000,
                duration:e.duration_ms/1000,velocity:Math.max(1,Math.min(127,Number(e.velocity)||80))}))
            .sort((a,b)=>a.time-b.time);
        if (!notes.length) return;
        const duration = notes.reduce((max,n)=>Math.max(max,n.time+n.duration),Math.max(0,Number(session.duration_ms)||0)/1000);
        const play=$("saved-replay-play"), progress=$("saved-replay-progress"), clock=$("saved-replay-time"),
            canvas=$("saved-replay-falling"), view=$("saved-replay-view"), sheet=$("saved-replay-sheet"),
            staff=$("saved-replay-staff"), scroller=$("saved-replay-sheet-scroll"),
            playhead=$("saved-replay-playhead"), status=$("saved-replay-status");
        let time=0, playing=false, starting=false, frame=0, generation=0, origin=0, next=0, renderedSheet=false;
        const active=new Map(), sheetMap=[];
        const keyboard=$("saved-replay-keyboard"), left=$("saved-replay-left"), right=$("saved-replay-right");
        syncKeySizing();
        createPianoKeys(keyboard,{start:START_NOTE,end:END_NOTE,showLabels:true,readOnly:true});
        const keys=new Map(Array.from(keyboard.querySelectorAll(".key[data-midi]"),k=>[Number(k.dataset.midi),k]));
        function centerKey(midi) {
            const key=keys.get(midi);if(!key)return;
            keyboard.scrollLeft=Math.max(0,key.offsetLeft-keyboard.clientWidth/2);
        }
        function updateScrollLimits() {
            left.classList.toggle("at-limit",keyboard.scrollLeft<=2);
            right.classList.toggle("at-limit",keyboard.scrollLeft>=keyboard.scrollWidth-keyboard.clientWidth-2);
        }
        function scrollKeyboard(direction) {
            keyboard.scrollBy({left:direction*Math.max(120,keyboard.clientWidth*.65),behavior:"smooth"});
        }
        left.addEventListener("click",()=>scrollKeyboard(-1));
        right.addEventListener("click",()=>scrollKeyboard(1));
        keyboard.addEventListener("scroll",()=>{updateScrollLimits();draw();},{passive:true});
        centerKey(notes[0].midi);
        updateScrollLimits();
        function stopSound(midi) {
            if(synth)try{synth.triggerRelease(midiName(midi),Tone.now());}catch{}
            active.delete(midi);
            keys.get(midi)?.classList.remove("active-key");
        }
        function release() { for(const midi of [...active.keys()])stopSound(midi); }
        function sound(n) {
            if(active.has(n.midi))stopSound(n.midi);
            if(synth)try{synth.triggerAttack(n.name,Tone.now(),n.velocity/127);}catch{}
            active.set(n.midi,n.time+n.duration);
            keys.get(n.midi)?.classList.add("active-key");
        }
        function resetCursor(restore=false) {
            next=0;
            while(next<notes.length && notes[next].time<time) {
                const n=notes[next++];
                if(restore && n.time+n.duration>time)sound(n);
            }
        }
        function draw() {
            if(canvas.parentElement.hidden)return;
            paintSharedFallingNotes(canvas,notes,time,{keyboard,lookAhead:4});
        }
        function update() {
            progress.value=String(duration?100*time/duration:0);
            clock.textContent=formatTime(time)+" / "+formatTime(duration);
            play.textContent=playing?"Pause":"Play";
            draw();
            if(!sheet.hidden && sheetMap.length) {
                let point=sheetMap[0];for(const n of sheetMap){if(n.time>time)break;point=n;}
                playhead.hidden=false;playhead.style.left=Math.max(0,point.x-2)+"px";
                if(point.x<scroller.scrollLeft||point.x>scroller.scrollLeft+scroller.clientWidth*.75)scroller.scrollLeft=Math.max(0,point.x-scroller.clientWidth*.3);
            }
        }
        function pause() {generation++;starting=false;play.disabled=false;playing=false;cancelAnimationFrame(frame);release();update();}
        function tick(now) {
            if(!playing)return;
            time=Math.min(duration,(now-origin)/1000);
            for(const [midi,end] of active)if(end<=time)stopSound(midi);
            while(next<notes.length && notes[next].time<=time) {
                const n=notes[next++];
                if(n.time+n.duration>time)sound(n);
            }
            update();
            if(time>=duration){pause();return;}
            frame=requestAnimationFrame(tick);
        }
        async function start() {
            if(playing||starting)return;
            const token=++generation;starting=true;play.disabled=true;
            try {
                if(!await initAudio())throw Error("Audio is unavailable.");
                if(token!==generation)return;
                if(time>=duration)time=0;
                release();resetCursor(true);playing=true;origin=performance.now()-time*1000;
                status.textContent="";tick(performance.now());
            } catch {if(token===generation)status.textContent="Could not start piano audio. Please try again.";}
            finally {if(token===generation){starting=false;play.disabled=false;update();}}
        }
        play.addEventListener("click",()=>playing?pause():start());
        progress.addEventListener("input",()=>{
            const resume=playing,position=Number(progress.value);pause();time=Math.max(0,Math.min(duration,position/100*duration));resetCursor();update();if(resume)start();
        });
        view.addEventListener("change",()=>{
            const isSheet=view.value==="sheet";canvas.parentElement.hidden=isSheet;sheet.hidden=!isSheet;
            if(isSheet&&!renderedSheet){
                renderedSheet=true;
                try{renderSimpleStaff(staff,notes,sheetMap,{height:150,limit:500});}
                catch{staff.textContent="Sheet music could not be rendered. Falling notes are still available.";}
                if(notes.length>500){const note=document.createElement("p");note.textContent="Sheet preview shows the first 500 played notes.";staff.append(note);}
            }
            update();
        });
        // Mistake markers come from the stored analysis; never turn expected
        // or missed notes into audible input.
        for(const e of Array.isArray(session.analysis)?session.analysis:[]) {
            if(!e||typeof e!=="object")continue;
            const grade=window.TastoGradeOf?.(e);
            if(!["miss","poor","good","extra"].includes(grade)&&e.correct!==false)continue;
            const ms=Number.isFinite(e.timestamp_ms)?e.timestamp_ms:Number.isFinite(e.eventTimeMs)?e.eventTimeMs:Number.isFinite(e.expectedTimeMs)?e.expectedTimeMs:Number.isFinite(e.expectedTime)?e.expectedTime*1000:null;
            if(ms===null||ms<0||ms>duration*1000)continue;
            const mark=document.createElement("span");mark.className="history-replay-mistake";mark.style.left=(ms/(duration*1000)*100)+"%";mark.textContent="x";mark.title="Review at "+formatTime(ms/1000);$("saved-replay-mistakes").append(mark);
        }
        window.addEventListener("pagehide",pause);
        document.addEventListener("visibilitychange",()=>{if(document.hidden)pause();});
        if(window.ResizeObserver){const observer=new ResizeObserver(()=>{updateScrollLimits();draw();});observer.observe(canvas.parentElement);observer.observe(keyboard);}
        requestAnimationFrame(()=>{centerKey(notes[0].midi);updateScrollLimits();draw();});
        update();
    }

    document.addEventListener("DOMContentLoaded", () => {
        initPianoPage();
        initGamePage();
        initSavedPianoReplay();
    });
})();
