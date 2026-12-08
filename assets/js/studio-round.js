(() => {
    let pending = false;
    let audio;
    function tick(last) {
        if (audio?.state !== 'running') return;
        const now = audio.currentTime, osc = audio.createOscillator(), gain = audio.createGain();
        osc.frequency.value = last ? 880 : 660;
        gain.gain.setValueAtTime(.045, now);
        gain.gain.exponentialRampToValueAtTime(.001, now + .08);
        osc.connect(gain); gain.connect(audio.destination);
        osc.onended = () => { osc.disconnect(); gain.disconnect(); };
        osc.start(now); osc.stop(now + .08);
    }
    window.StudioRound = {
        level(key) { return document.querySelector('#'+key+'-preset select').value; },
        seconds(key) { return {easy:8,medium:5,hard:3}[this.level(key)]; },
        report(key, score, accuracy) {
            const panel = document.getElementById(key+'-preset');
            const rank = n => window.TastoRankForScore ? window.TastoRankForScore(n) : (n>=90?'A':n>=80?'B':n>=70?'C':n>=60?'D':'F');
            if (score !== undefined) {
                panel.dataset.points = Math.max(Number(panel.dataset.points),score);
                panel.dataset.accuracy = Math.max(Number(panel.dataset.accuracy),accuracy);
            }
            const best = panel.dataset.points === '' ? 'No personal best yet' : 'Best score '+panel.dataset.points+' · Best grade '+rank(Number(panel.dataset.accuracy));
            panel.querySelector('.round-record').textContent = best;
            return 'Grade '+rank(accuracy)+' · Score '+score+' · '+best;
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
                tick(false);
                timer = setInterval(() => {
                    seconds--;
                    if (seconds) { number.textContent = seconds; tick(false); return; }
                    tick(true);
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