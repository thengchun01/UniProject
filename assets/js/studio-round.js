(() => {
    let pending = false;
    let audio;
    function tone(frequency, volume = .045, duration = .08, type = 'sine') {
        if (audio?.state !== 'running') return;
        const now = audio.currentTime, osc = audio.createOscillator(), gain = audio.createGain();
        osc.frequency.value = frequency;
        osc.type = type;
        gain.gain.setValueAtTime(volume, now);
        gain.gain.exponentialRampToValueAtTime(.001, now + duration);
        osc.connect(gain); gain.connect(audio.destination);
        osc.onended = () => { osc.disconnect(); gain.disconnect(); };
        osc.start(now); osc.stop(now + duration);
    }
    function grade(accuracy) {
        return window.TastoRankForScore ? window.TastoRankForScore(accuracy) : (accuracy >= 90 ? 'A' : accuracy >= 80 ? 'B' : accuracy >= 70 ? 'C' : accuracy >= 60 ? 'D' : 'F');
    }

    window.StudioRound = {
        compactKeyboard(container) {
            const keys = container?.firstElementChild;
            const width = parseFloat(keys?.style.width);
            if (!width) return;
            for (const key of keys.querySelectorAll('.key')) {
                const white = key.classList.contains('key-white');
                key.style.left = (100 * parseFloat(key.style.left) / width) + '%';
                key.style.width = white ? (100 / 7) + '%' : (100 * parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--key-w-black')) / width) + '%';
            }
            keys.style.width = 'min(100%, ' + width + 'px)';
            keys.style.margin = '0 auto';
        },
        closePause() {
            const dialog = document.querySelector('.studio-game-pause');
            if (dialog) { dialog.close(); dialog.remove(); }
        },
        pause({resume, restart, exit}) {
            if (document.querySelector('.studio-game-pause')) return;
            const dialog = document.createElement('dialog');
            dialog.className = 'studio-game-pause';
            dialog.setAttribute('aria-labelledby', 'studio-pause-title');
            dialog.innerHTML = '<p class="eyebrow">ROUND PAUSED</p><h2 id="studio-pause-title">Take a break</h2><p>Your score and progress are on hold.</p><div class="studio-pause-actions"></div>';
            const actions = dialog.querySelector('.studio-pause-actions');
            const finish = callback => { this.closePause(); callback(); };
            for (const [label, callback, style] of [['Resume', resume, 'primary'], ['Restart', restart, 'secondary'], ['Exit to games', exit, 'secondary danger']]) {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'btn ' + style;
                button.textContent = label;
                button.addEventListener('click', () => finish(callback));
                actions.append(button);
            }
            dialog.addEventListener('cancel', event => { event.preventDefault(); finish(resume); });
            dialog.addEventListener('keydown', event => {
                if (event.code === 'Space' && event.target.tagName !== 'BUTTON') { event.preventDefault(); finish(resume); }
            });
            document.body.append(dialog); dialog.showModal();
            actions.firstElementChild.focus();
        },
        timerTick(seconds) { tone(seconds <= 3 ? 950 : 560, .025, .045, 'triangle'); },
        focusPiano(pane) {
            if (!pane) return;
            // Align the keyboard before the timer starts; never lock scrolling.
            const keyboard = pane.matches('.piano-wrapper,.mini-piano-wrap')
                ? pane : pane.querySelector('.piano-wrapper,.mini-piano-wrap');
            const mobile = window.matchMedia('(max-width: 900px), (pointer: coarse) and (max-width: 1100px)').matches;
            const keys = mobile && keyboard ? keyboard.querySelector('.piano-keys-area,.piano-container') : null;
            const target = keys || keyboard || pane;
            if (!target.getClientRects().length) return;
            target.scrollIntoView({block:'end', inline:'nearest', behavior:'instant'});
        },
        centerPane(pane) {
            this.focusPiano(pane);
        },
        hitSound(hit) { tone(hit ? 784 : 196); },
        createScore(prefix) {
            const points = document.getElementById(prefix + '-points');
            const chain = document.getElementById(prefix + '-combo');
            let score = 0, combo = 0, best = 0;
            function draw() {
                points.textContent = score;
                chain.textContent = combo + '×';
            }
            draw();
            return {
                get points() { return score; },
                get bestCombo() { return best; },
                judge(hit, anchor, label) {
                    combo = hit ? combo + 1 : 0;
                    best = Math.max(best, combo);
                    const delta = hit ? 10 + 2 * Math.min(combo - 1, 5) : -Math.min(5, score);
                    score += delta;
                    draw();
                    StudioRound.hitSound(hit);
                    StudioRound.feedback(anchor, label + (delta > 0 ? ' +' + delta : delta < 0 ? ' −' + Math.abs(delta) : ''), hit);
                }
            };
        },
        result(target, key, score, accuracy, bestCombo) {
            this.report(key);
            const badge = document.createElement('b');
            badge.className = 'round-grade';
            badge.textContent = grade(accuracy);
            badge.setAttribute('aria-label', 'Grade ' + badge.textContent);
            const points = document.createElement('strong');
            points.textContent = score + ' pts';
            const combo = document.createElement('span');
            combo.textContent = 'Max combo ' + bestCombo + '×';
            const record = document.createElement('small');
            record.textContent = document.querySelector('#' + key + '-preset .round-record').textContent;
            target.replaceChildren(badge, points, combo, record);
        },
        saveResult(target, url, payload, onSaved) {
            const body = JSON.stringify(payload);
            const record = target.querySelector('small');
            const status = document.createElement('small');
            status.setAttribute('role', 'status');
            target.append(status);
            async function save() {
                status.textContent = 'Saving result…';
                let data;
                try {
                    const response = await fetch(url, {method:'POST', headers:{'Content-Type':'application/json'}, body});
                    data = await response.json();
                    if (!response.ok || !data.success) throw Error();
                } catch {
                    status.textContent = 'Result could not be saved. ';
                    const retry = document.createElement('button');
                    retry.type = 'button';
                    retry.className = 'btn secondary';
                    retry.textContent = 'Retry save';
                    retry.addEventListener('click', save, {once:true});
                    status.append(retry);
                    return;
                }
                const level = payload.summary.difficulty;
                const best = StudioRound.report(payload.game_key, payload.score, payload.accuracy, level);
                if (status.isConnected) {
                    record.textContent = best;
                    status.textContent = 'Result saved';
                }
                if (!data.duplicate && onSaved) onSaved(data);
            }
            save();
        },
        level(key) { return document.querySelector('#'+key+'-preset input[type=radio]:checked')?.value || 'easy'; },
        seconds(key) { return {easy:8,medium:5,hard:3}[this.level(key)]; },
        report(key, score, accuracy, level = this.level(key)) {
            const panel = document.getElementById(key+'-preset');
            const card = panel.querySelector('[data-level="'+level+'"]');
            if (!card) return '';
            if (score !== undefined) {
                card.dataset.points = card.dataset.points === '' ? score : Math.max(Number(card.dataset.points), score);
                card.dataset.accuracy = card.dataset.accuracy === '' ? accuracy : Math.max(Number(card.dataset.accuracy), accuracy);
            }
            card.querySelector('.difficulty-best-score').textContent = card.dataset.points === '' ? '—' : Number(card.dataset.points).toLocaleString();
            card.querySelector('.difficulty-grade').textContent = card.dataset.accuracy === '' ? '—' : grade(Number(card.dataset.accuracy));
            const best = card.dataset.points === '' ? 'No personal best yet' : 'Best score '+Number(card.dataset.points).toLocaleString()+' · Best grade '+grade(Number(card.dataset.accuracy));
            if (level === this.level(key)) panel.querySelector('.round-record').textContent = best;
            return best;
        },
        start(begin, cancel, pane) {
            if (pending) return;
            pending = true;
            try { audio ||= new AudioContext(); audio.resume().catch(() => {}); } catch {}
            const dialog = document.createElement('dialog');
            dialog.className = 'studio-round-count';
            dialog.setAttribute('aria-label', 'Round countdown');
            const number = document.createElement('output');
            dialog.append(number);
            this.focusPiano(pane);
            document.body.append(dialog);
            dialog.showModal();
            let seconds = 3;
            number.textContent = seconds;
            let timer;
            function finish(callback) {
                clearInterval(timer);
                pending = false;
                dialog.close();
                dialog.remove();
                callback?.();
            }
            dialog.addEventListener('cancel', event => {
                event.preventDefault();
                finish(cancel);
            });
            requestAnimationFrame(() => requestAnimationFrame(() => {
                if (!dialog.open) return;
                tone(660);
                timer = setInterval(() => {
                    seconds--;
                    if (seconds) { number.textContent = seconds; tone(660); return; }
                    tone(880);
                    finish(begin);
                }, 1000);
            }));
        },
        feedback(anchor, label, positive) {
            if (!anchor) return;
            const rect = anchor.getBoundingClientRect(), badge = document.createElement('span');
            badge.className = 'note-points'; badge.dataset.positive = String(positive);
            badge.textContent = label;
            badge.style.left = Math.max(48, Math.min(innerWidth - 48, rect.left + rect.width / 2)) + 'px';
            badge.style.top = Math.max(32, rect.top + 8) + 'px';
            document.body.append(badge); setTimeout(() => badge.remove(), 750);
        }
    };
document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('.round-preset').forEach(el => { const key=el.id.replace('-preset',''); StudioRound.report(key); el.addEventListener('change', () => StudioRound.report(key)); }));
})();