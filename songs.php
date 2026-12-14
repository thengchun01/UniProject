<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__.'/includes/studio-lock.php';

// Flatten all songs+pieces into a single list for easy search/sort
$songList = [];
$dbError = null;

if (is_database_connected()) {
    try {
        $db = db();
        $stmt = $db->query("
            SELECT m.midi_id, m.file_name AS piece_name, m.difficulty, m.notes, m.file_path,
                   s.song_id, s.song_name, u.username AS uploader
            FROM midi_file m
            LEFT JOIN song s ON s.song_id = m.song_id
            LEFT JOIN users u ON u.user_id = m.user_id
            WHERE s.song_id IS NOT NULL
            ORDER BY s.song_id ASC, m.midi_id ASC
        ");
        $songList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$user = current_user();
$role = normalize_role($user['role'] ?? 'GUEST');
$studio=StudioProgress::snapshot();
$rhythmSelect = ($_GET['mode'] ?? '') === 'rhythm';
if ($rhythmSelect && (!$studio['ready'] || empty($studio['gates']['game']['allowed']))) redirect_to('game.php');
$songGate=$studio['gates']['song'];$songBlocked=!$studio['ready']||!$songGate['allowed'];
$canUpload = !$rhythmSelect && in_array($role, ['ADMIN', 'TEACHER'], true);
$canDelete = !$rhythmSelect && $role === 'ADMIN';
$libraryBlocked = $songBlocked && !$canDelete;
if ($canDelete) { if (empty($_SESSION['song_delete_csrf'])) $_SESSION['song_delete_csrf'] = bin2hex(random_bytes(32)); }
$songOptions = [];
if ($canUpload && is_database_connected()) {
    try {
        $songOptions = db()->query('SELECT song_id, song_name FROM song ORDER BY song_name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $songOptions = [];
    }
}

$bests = [];
if ($user && is_database_connected()) {
    $bestQuery = db()->prepare('SELECT m.song_id,
        JSON_VALUE(a.attribute, "$.summary_json.raw_score") AS points,
        JSON_VALUE(a.attribute, "$.summary_json.rank") AS grade
        FROM user_activity_log a JOIN performance_session ps
          ON ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute, "$.related_session_id")
        JOIN midi_file m ON m.midi_id=ps.midi_id
        WHERE a.user_id=? AND a.activity_type="PIANO_PLAY" AND m.song_id IS NOT NULL
        ORDER BY CAST(points AS UNSIGNED) DESC, a.created_at DESC');
    $bestQuery->execute([$user['user_id']]);
    while ($row = $bestQuery->fetch(PDO::FETCH_ASSOC)) {
        if ($row['points'] !== null) $bests[$row['song_id']] ??= [(int)$row['points'], $row['grade'] ?? '—'];
    }
}
// Encode for JS
$starterId = $songList ? (int)(StudioProgress::starterSong(db())['song_id'] ?? 0) : 0;
$songListJson = json_encode(array_map(function($row) use ($studio, $bests, $starterId) {
    return [
        'starter' => (int)$row['song_id'] === $starterId,
        'best' => $bests[$row['song_id']] ?? null,
        'midi_id'    => (int)$row['midi_id'],
        'song_id'=>(int)$row['song_id'],
        'unlocked'=>$studio['ready'] && StudioProgress::songAllowed(db(),StudioProgress::uid(),(int)$row['song_id']),
        'song_name'  => $row['song_name'],
        'piece_name' => $row['piece_name'],
        'difficulty' => $row['difficulty'] ?? 'Beginner',
        'uploader'   => $row['uploader'] ?? null,
        'has_data'   => !empty($row['notes']) || !empty($row['file_path']),
    ];
}, $songList), JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);

include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/songs.css').'?v='.filemtime(__DIR__.'/assets/css/songs.css')) ?>">

<section class="songs-page" id="songs-page">

    <!-- ── Hero ──────────────────────────────────────── -->
    <header class="songs-hero studio-page-hero<?= $libraryBlocked?' studio-hero-gated':'' ?>">
        <?php if($libraryBlocked): ?><div class="studio-hero-cover"><?= studio_gate_overlay($songGate,'Songs locked') ?></div><?php endif; ?>
        <div class="studio-hero-main">
            <div class="studio-hero-copy">
                <p class="eyebrow"><?= $rhythmSelect?'Song Rhythm · Step 1 of 2':'Practice Library' ?></p>
                <h1 class="section-title"><?= $rhythmSelect?'Choose a song':'Song Collection' ?></h1>
                <p class="studio-hero-meta"><?= $studio['tokens'] ?> Music Tokens · <?= $songBlocked?'Unlock after '.e(StudioProgress::gateLabel($songGate)):'Song library available' ?></p>
                <?php if(!$studio['ready']): ?><p class="studio-hero-meta">Run database/studio_progression.sql first.</p><?php endif; ?>
            </div>
            <div class="studio-hero-actions">
                <?php if ($rhythmSelect): ?>
                <a href="<?= e(url_path('game.php')) ?>" class="btn secondary">Back to Games</a>
                <?php else: ?>
                <a href="<?= BASE_URL ?>piano.php" class="btn primary">Open Piano Studio</a>
                <?php endif; ?>
            </div>
        </div>
    </header>
    <?php if ($rhythmSelect): ?>
        <nav class="songs-source-tabs" aria-label="Choose song source">
            <a class="active" aria-current="page" href="<?= e(url_path('songs.php?mode=rhythm')) ?>">Song Collection</a>
            <a href="<?= e(url_path('my-songs.php?mode=rhythm')) ?>">My Songs</a>
        </nav>
        <p class="songs-selection-hint">Choose a song and version to preview its arrangement before starting the game.</p>
    <?php endif; ?>

        <?php if ($canUpload): ?>
        <!-- ── Teacher upload: pieces appear here for every student ── -->
        <section class="songs-upload" aria-label="Upload a library piece">
            <h2>Share a piece with all students</h2>
            <p class="songs-upload-hint">Upload a MIDI file — it appears in this library for every student instantly.</p>
            <form id="midi-upload-form" enctype="multipart/form-data">
                <label>Title
                    <input type="text" name="title" maxlength="200" required placeholder="e.g. Für Elise">
                </label>
                <label>MIDI file
                    <input type="file" name="midi" accept=".mid,.midi" required>
                </label>
                <label>Difficulty
                    <select name="difficulty" required>
                        <option value="">Choose…</option>
                        <option>Beginner</option>
                        <option>Intermediate</option>
                        <option>Advanced</option>
                    </select>
                </label>
                <label>Group under an existing song (optional)
                    <select name="song_id">
                        <option value="">Create song using the title</option>
                        <?php foreach ($songOptions as $s): ?>
                            <option value="<?= (int) $s['song_id'] ?>"><?= e($s['song_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <button type="submit" class="primary-btn">Upload piece</button>
            </form>
        </section>
        <?php endif; ?>

    <?php if ($dbError): ?>
        <div class="songs-alert songs-alert--error">
            <strong>Database error:</strong> <?= e($dbError) ?><br>
            <small>Make sure <code>psm_schema.sql</code> is imported and the database is connected.</small>
        </div>
    <?php elseif (empty($songList)): ?>
        <div class="songs-empty">
            <div class="songs-empty-icon"><?= psm_icon('music') ?></div>
            <h2>No songs yet</h2>
            <p><?= $canUpload?'Upload a MIDI piece above to add a song to the library.':'No public songs are currently available.' ?></p>
        </div>
    <?php else: ?>

        <!-- ── Toolbar ────────────────────────────────── -->
        <div class="songs-toolbar">
            <div class="songs-search-wrap">
                <span class="songs-search-icon"><?= psm_icon('search') ?></span>
                <input type="text" id="songs-search" class="songs-search" placeholder="Search songs or pieces…" autocomplete="off">
                <button class="songs-search-clear" id="songs-search-clear" title="Clear" hidden>✕</button>
            </div>

            <div class="songs-filters">
                <select id="songs-sort" class="songs-select">
                    <option value="default">Sort: Default</option>
                    <option value="name-asc">Name A → Z</option>
                    <option value="name-desc">Name Z → A</option>
                    <option value="diff-asc">Difficulty ↑</option>
                    <option value="diff-desc">Difficulty ↓</option>
                </select>

                <select id="songs-filter-diff" class="songs-select">
                    <option value="">All Difficulties</option>
                    <option value="Beginner">Beginner</option>
                    <option value="Intermediate">Intermediate</option>
                    <option value="Advanced">Advanced</option>
                </select>
            </div>

            <span class="songs-count" id="songs-count"><?= count($songList) ?> pieces</span>
        </div>

        <!-- ── List ───────────────────────────────────── -->
        <div class="studio-gated-region<?= $libraryBlocked?' is-gated':'' ?>">
        <?php if($libraryBlocked): ?><?= studio_gate_overlay($songGate,'Song library locked') ?><?php endif; ?>
        <div class="songs-list" id="songs-list" <?= $libraryBlocked?'inert':'' ?>>
            <div class="songs-list-header">
                <span class="col-song">Song</span>
                <span class="col-diff">Difficulty</span>
                <span class="col-action"></span>
            </div>
            <div id="songs-list-body">
                <!-- Rows injected by JS -->
            </div>
            <div class="songs-no-results" id="songs-no-results" hidden>
                <p>No songs match your search.</p>
            </div>
        </div>
        </div>

    <?php endif; ?>
</section>

<!-- ── Variance picker: choose a version, then play ── -->
<div class="songs-picker-overlay" id="songs-picker" hidden>
    <div class="songs-picker" role="dialog" aria-modal="true" aria-labelledby="songs-picker-title">
        <div class="songs-picker-head">
            <div>
                <p class="eyebrow">Choose version</p>
                <h2 id="songs-picker-title">Song</h2>
            </div>
            <button type="button" class="songs-picker-close" id="songs-picker-close" aria-label="Close">×</button>
        </div>
        <div class="songs-picker-summary">
            <p class="songs-picker-sub" id="songs-picker-sub"></p>
            <?php if ($canDelete): ?><button type="button" class="song-delete-btn" id="songs-delete-all">Delete song</button><?php endif; ?>
        </div>
        <div id="songs-picker-access" class="songs-picker-access" hidden></div>
        <div class="songs-piece-cards" id="songs-piece-cards"></div>
    </div>
</div>

<script>
(function () {
    const BASE_URL = <?= json_encode(BASE_URL) ?>;
    const DIFF_ORDER = { 'Beginner': 1, 'Intermediate': 2, 'Advanced': 3 };
    const DIFF_COLOR = { 'Beginner': '#4caf50', 'Intermediate': '#ff9800', 'Advanced': '#f44336' };
    const ALL_SONGS  = <?= $songListJson ?>;
    const RHYTHM_SELECT = <?= $rhythmSelect?'true':'false' ?>;
    const CAN_DELETE = <?= $canDelete?'true':'false' ?>;
    const DELETE_CSRF = <?= json_encode($canDelete?$_SESSION['song_delete_csrf']:'') ?>;
    async function deletePublic(scope,id,name,button) {
        if(!CAN_DELETE||button.disabled)return;
        const message=scope==='song'
            ? 'Permanently delete this public song and all its versions? Existing users lose access to this song and its public rankings. Past activity results and token ledger records remain; tokens are not refunded.'
            : 'Permanently delete this version? Its public rankings will be removed. If it is the final version, the song will also be removed. Past activity results remain; tokens are not refunded.';
        if(!await PSMModal.confirm({title:'Delete '+name+'?',message,danger:true}))return;
        button.disabled=true;
        try{
            const response=await fetch(BASE_URL+'api/midi_delete.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({scope,id,csrf:DELETE_CSRF})});
            const result=await response.json();
            if(!response.ok||!result.success)throw Error(result.message||'Unable to delete song.');
            if(result.warning)await PSMModal.alert(result.warning);
            location.reload();
        }catch(error){PSMModal.alert(error.message);button.disabled=false;}
    }

    let filtered = [...ALL_SONGS];
    let sortVal = 'default';

    const searchEl    = document.getElementById('songs-search');
    const clearBtn    = document.getElementById('songs-search-clear');
    const sortEl      = document.getElementById('songs-sort');
    const filterDiff  = document.getElementById('songs-filter-diff');
    const listBody    = document.getElementById('songs-list-body');
    const noResults   = document.getElementById('songs-no-results');
    const countEl     = document.getElementById('songs-count');

    // ── Teacher upload ───────────────────────────────
    const upForm = document.getElementById('midi-upload-form');
    if (upForm) {
        const fileInput = upForm.querySelector('input[type="file"]');
        if (fileInput) fileInput.addEventListener('change', () => {
            const title = upForm.elements.title;
            if (fileInput.files[0] && (!title.value || title.value === title.dataset.suggested)) {
                title.value = fileInput.files[0].name.replace(/\.(mid|midi)$/i, '').slice(0, 200);
                title.dataset.suggested = title.value;
            }
        });
        upForm.addEventListener('submit', (e) => {
            e.preventDefault();
            const btn = upForm.querySelector('button[type="submit"]');
            btn.disabled = true;
            const oldText = btn.textContent;
            btn.textContent = 'Uploading…';
            fetch(BASE_URL + 'api/midi_upload.php', { method: 'POST', body: new FormData(upForm) })
                .then((r) => r.json())
                .then((out) => {
                    if (!out.success) throw new Error(out.error || 'Upload failed.');
                    PSMModal.alert('Piece shared — every student can now play it from the library.').then(() => window.location.reload());
                })
                .catch((err) => PSMModal.alert(err.message || 'Upload failed.'))
                .finally(() => { btn.disabled = false; btn.textContent = oldText; });
        });
    }

    if (!listBody) return; // DB error / empty state

    function applyFilters() {
        const query = (searchEl?.value || '').toLowerCase().trim();
        sortVal = sortEl?.value || 'default';
        const diff = filterDiff?.value || '';

        filtered = ALL_SONGS.filter(row => {
            const matchText = !query ||
                (row.song_name || '').toLowerCase().includes(query) ||
                row.piece_name.toLowerCase().includes(query) ||
                (row.difficulty || '').toLowerCase().includes(query);
            const matchDiff = !diff || row.difficulty === diff;
            return matchText && matchDiff;
        });

        renderList();
    }

    function renderList() {
        listBody.innerHTML = '';
        // Collapse variances: one row per song, difficulties combined.
        const bySong = [];
        const seen = {};
        filtered.forEach(row => {
            const name = row.song_name || 'Untitled Song';
            const id = row.song_id;
            if (!seen[id]) { seen[id] = { id, name, pieces: [], diffs: [] }; bySong.push(seen[id]); }
            seen[id].pieces.push(row);
            if (row.difficulty && seen[id].diffs.indexOf(row.difficulty) === -1) seen[id].diffs.push(row.difficulty);
        });
        const rank = d => DIFF_ORDER[d] || 9;
        if (sortVal === 'default') bySong.sort((a,b) => Number(b.pieces[0].starter) - Number(a.pieces[0].starter));
        if (sortVal === 'name-asc')  bySong.sort((a, b) => a.name.localeCompare(b.name));
        if (sortVal === 'name-desc') bySong.sort((a, b) => b.name.localeCompare(a.name));
        if (sortVal === 'diff-asc')  bySong.sort((a, b) => Math.min(...a.diffs.map(rank)) - Math.min(...b.diffs.map(rank)));
        if (sortVal === 'diff-desc') bySong.sort((a, b) => Math.max(...b.diffs.map(rank)) - Math.max(...a.diffs.map(rank)));
        if (bySong.length === 0) {
            noResults.hidden = false;
            countEl.textContent = '0 songs';
            return;
        }
        noResults.hidden = true;
        countEl.textContent = bySong.length + ' song' + (bySong.length !== 1 ? 's' : '');

        bySong.forEach(song => {
            const playable = song.pieces.some(p => p.has_data);
            const unlocked=song.pieces[0].unlocked;
            const progressionLocked=<?= $libraryBlocked?'true':'false' ?>;
            const tr = document.createElement('div');
            tr.className = 'songs-row'+(progressionLocked?' studio-locked':(!CAN_DELETE&&!unlocked&&playable?' studio-token-locked':''));
            if(progressionLocked){
                tr.dataset.studioLock='';
                tr.dataset.lockTitle='Songs locked';
                tr.dataset.lockMessage=<?= json_encode((StudioProgress::uid()?'':'Log in or create an account to save progress. ').studio_gate_message($songGate),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
                tr.dataset.lockUrl=<?= json_encode(url_path(StudioProgress::uid()?'tutorial.php':'account.php?mode=login')) ?>;
                tr.dataset.lockAction=<?= json_encode(StudioProgress::uid()?'Continue tutorials':'Log in') ?>;
            }
            tr.innerHTML = `
                <span class="col-song">${escHtml(song.name)}${song.pieces[0].starter ? '<small style="display:block">Chapter reward · Starter song</small>' : ''}${song.pieces.length > 1 ? `<span class="songs-var-marker" title="${song.pieces.length} versions — select to choose">*</span>` : ''}<small style="display:block">${song.pieces[0].best ? 'Personal best · ' + Number(song.pieces[0].best[0]).toLocaleString() + ' pts · ' + escHtml(song.pieces[0].best[1]) : 'No ranked play yet'}</small></span>
                <span class="col-diff">${song.diffs.map(d => {
                    const c = DIFF_COLOR[d] || '#888';
                    return `<span class="diff-badge" style="color:${c};border-color:${c};">${escHtml(d)}</span>`;
                }).join('')}</span>
                <span class="col-action">
                    ${CAN_DELETE
                        ? '<button type="button" class="btn-play-row">Select</button>'
                        : progressionLocked
                        ? `<button type="button" class="btn-play-row studio-lock-label" aria-label="Locked — view requirements"><?= psm_icon('lock') ?> Locked</button>`
                        : playable
                        ? `<button type="button" class="btn-play-row" title="Select or unlock song">${unlocked ? "Select" : `Unlock · <?= StudioProgress::SONG_COST ?> tokens`}</button>`
                        : `<span class="btn-play-row disabled">No Data</span>`}
                </span>
            `;

            // A single Select button opens the same version picker for admins.
            // Management permission never grants playback permission.
            if (CAN_DELETE || (playable && !progressionLocked)) {
                tr.addEventListener('click', async () => {
                    if(CAN_DELETE || unlocked) openPicker(song.id,song.name,tr.querySelector('.btn-play-row'));
                    else await unlockSong(song.id,song.name);
                });
                tr.style.cursor = 'pointer';
            }

            listBody.appendChild(tr);
        });
    }

    async function unlockSong(id,name) {
        if(<?= $songBlocked?'true':'false' ?>){PSMModal.alert({title:'Songs locked',message:<?= json_encode(studio_gate_message($songGate),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>});return;}
        if(!await PSMModal.confirm({title:'Unlock '+name+'?',message:'Spend <?= StudioProgress::SONG_COST ?> Music Tokens to permanently unlock all versions. Current balance: <?= (int)$studio['tokens'] ?> tokens.',confirmText:'Unlock'}))return;
        try {const r=await fetch(BASE_URL+'api/studio_unlock.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({type:'song',key:String(id)})});const d=await r.json();if(!d.success)throw Error(d.message);location.reload();}catch(e){PSMModal.toast(e.message,'error');}
    }
    function escHtml(str) {
        return String(str)
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;');
    }

    // ── Version picker popup ─────────────────────────
    const picker     = document.getElementById('songs-picker');
    const pickerTitle = document.getElementById('songs-picker-title');
    const pickerSub  = document.getElementById('songs-picker-sub');
    const pickerCards = document.getElementById('songs-piece-cards');
    const pickerClose = document.getElementById('songs-picker-close');
    const pickerDeleteAll = document.getElementById('songs-delete-all');
    const pickerAccess = document.getElementById('songs-picker-access');
    let pickerOpener = null;

    function openPicker(songId, songName, opener) {
        if (!picker) return;
        const pieces = ALL_SONGS.filter(r => r.song_id === songId && (r.has_data || CAN_DELETE));
        if (!pieces.length) return;
        if (RHYTHM_SELECT && pieces.length === 1) {
            location.href = BASE_URL + 'pre-play.php?piece_id=' + pieces[0].midi_id + '&from=game';
            return;
        }
        pickerOpener = opener || null;
        pickerTitle.textContent = songName;
        const unlocked=pieces[0].unlocked;
        pickerSub.textContent = pieces.length + ' version' + (pieces.length === 1 ? '' : 's') + (CAN_DELETE?' — choose a version or manage the song':' — pick one to play');
        if(pickerDeleteAll){
            pickerDeleteAll.disabled=false;
            pickerDeleteAll.setAttribute('aria-label','Delete '+songName+' and all versions');
            pickerDeleteAll.onclick=()=>deletePublic('song',songId,songName,pickerDeleteAll);
        }
        if(pickerAccess){
            pickerAccess.replaceChildren();
            pickerAccess.hidden=!(CAN_DELETE&&!unlocked);
            if(!pickerAccess.hidden){
                const blocked=<?= $songBlocked?'true':'false' ?>;
                pickerAccess.textContent=blocked?'Playback is locked until the required tutorials are completed. You can still manage this song.':'Unlock this song to practise or play it. ';
                if(!blocked&&pieces.some(p=>p.has_data)){
                    const unlock=document.createElement('button');
                    unlock.type='button';unlock.className='btn-play-row';unlock.textContent='Unlock song';
                    unlock.addEventListener('click',()=>unlockSong(songId,songName));
                    pickerAccess.append(unlock);
                }
            }
        }
        pickerCards.innerHTML = '';
        pieces.forEach(p => {
            const color = DIFF_COLOR[p.difficulty] || '#888';
            const card = document.createElement('div');
            card.className = 'songs-piece-card';
            card.innerHTML =
                '<h3>' + escHtml(p.piece_name) + '</h3>' +
                '<span class="diff-badge" style="color:' + color + ';border-color:' + color + ';">' + escHtml(p.difficulty || 'Beginner') + '</span>' +
                (p.uploader
                    ? '<p class="songs-piece-meta">Shared by ' + escHtml(p.uploader) + '</p>'
                    : '<p class="songs-piece-meta">Built-in piece</p>');
            const a = document.createElement('a');
            a.className = 'btn-play-row';
            a.href = BASE_URL + 'pre-play.php?piece_id=' + p.midi_id + '&from=' + (RHYTHM_SELECT ? 'game' : 'songs');
            a.innerHTML = RHYTHM_SELECT ? 'Preview' : `<?= psm_icon('play') ?> Play`;
            const practice = document.createElement('a');
            practice.className = 'btn-play-row songs-practice-link';
            practice.href = BASE_URL + 'piano.php?piece_id=' + p.midi_id + '&mode=practice';
            practice.innerHTML = `<?= psm_icon('book') ?> Practice`;
            const actions=document.createElement('div');actions.className='songs-piece-actions';
            if (p.has_data && p.unlocked) {
                if (!RHYTHM_SELECT) actions.append(practice);
                actions.append(a);
            } else if (!p.has_data) {
                const note=document.createElement('span');note.className='songs-piece-meta';note.textContent='No playable data';
                actions.append(note);
            }
            if(CAN_DELETE){
                const remove=document.createElement('button');
                remove.type='button';remove.className='song-delete-btn';remove.textContent='Delete';
                remove.setAttribute('aria-label','Delete version '+p.piece_name);remove.title='Delete version';
                remove.addEventListener('click',()=>deletePublic('version',p.midi_id,p.piece_name,remove));
                actions.append(remove);
            }
            card.appendChild(actions);
            pickerCards.appendChild(card);
        });
        picker.hidden = false;
        document.body.style.overflow = 'hidden';
        if (pickerClose) pickerClose.focus();
    }

    function closePicker() {
        if (!picker || picker.hidden) return;
        picker.hidden = true;
        document.body.style.overflow = '';
        if (pickerOpener && pickerOpener.focus) pickerOpener.focus();
    }

    if (pickerClose) pickerClose.addEventListener('click', closePicker);
    if (picker) picker.addEventListener('click', e => { if (e.target === picker) closePicker(); });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && picker && !picker.hidden) closePicker();
    });

    // ── Event listeners ───────────────────────────────
    searchEl?.addEventListener('input', () => {
        clearBtn.hidden = !searchEl.value;
        applyFilters();
    });
    clearBtn?.addEventListener('click', () => {
        searchEl.value = '';
        clearBtn.hidden = true;
        applyFilters();
    });
    sortEl?.addEventListener('change', applyFilters);
    filterDiff?.addEventListener('change', applyFilters);

    // Initial render
    applyFilters();
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
