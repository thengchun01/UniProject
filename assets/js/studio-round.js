(() => {
    let pending = false;
    let audio;
    function tone(frequency) {
        if (audio?.state !== 'running') return;
        const now = audio.currentTime, osc = audio.createOscillator(), gain = audio.createGain();
        osc.frequency.value = frequency;
        gain.gain.setValueAtTime(.045, now);
        gain.gain.exponentialRampToValueAtTime(.001, now + .08);
        osc.connect(gain); gain.connect(audio.destination);
        osc.onended = () => { osc.disconnect(); gain.disconnect(); };
        osc.start(now); osc.stop(now + .08);
    }
    function grade(accuracy) {
        return window.TastoRankForScore ? window.TastoRankForScore(accuracy) : (accuracy >= 90 ? 'A' : accuracy >= 80 ? 'B' : accuracy >= 70 ? 'C' : accuracy >= 60 ? 'D' : 'F');
    }

    window.StudioRound = {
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
            this.report(key, score, accuracy);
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
        level(key) { return document.querySelector('#'+key+'-preset select').value; },
        seconds(key) { return {easy:8,medium:5,hard:3}[this.level(key)]; },
        report(key, score, accuracy) {
            const panel = document.getElementById(key+'-preset');
            if (score !== undefined) {
                panel.dataset.points = Math.max(Number(panel.dataset.points),score);
                panel.dataset.accuracy = Math.max(Number(panel.dataset.accuracy),accuracy);
            }
            const best = panel.dataset.points === '' ? 'No personal best yet' : 'Best score '+panel.dataset.points+' · Best grade '+grade(Number(panel.dataset.accuracy));
            panel.querySelector('.round-record').textContent = best;
            return 'Grade '+grade(accuracy)+' · Score '+score+' · '+best;
        },
        start(begin, chooseDifficulty) {
            if (pending) return;
            pending = true;
            try { audio ||= new AudioContext(); audio.resume().catch(() => {}); } catch {}
            const dialog = document.createElement('dialog');
            dialog.className = 'studio-round-count';
            dialog.setAttribute('aria-label', 'Round countdown');
            const number = document.createElement('output');
            const settings = document.createElement('button');
            settings.type = 'button';
            settings.className = 'btn secondary';
            settings.textContent = 'Choose difficulty';
            dialog.append(number, settings);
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
                callback();
            }
            settings.addEventListener('click', () => finish(chooseDifficulty));
            dialog.addEventListener('cancel', event => {
                event.preventDefault();
                finish(chooseDifficulty);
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
document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('.round-preset').forEach(el => StudioRound.report(el.id.replace('-preset',''))));
})();