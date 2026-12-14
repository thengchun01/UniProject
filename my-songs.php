<?php
require_once __DIR__.'/includes/config.php';
$user = current_user();
if (!$user) redirect_to('account.php');
if (empty($_SESSION['song_delete_csrf'])) $_SESSION['song_delete_csrf'] = bin2hex(random_bytes(32));
$studio = StudioProgress::snapshot();
$rhythmSelect = ($_GET['mode'] ?? '') === 'rhythm';
$canPlay = $studio['ready'] && !empty($studio['gates']['game']['allowed']);
if ($rhythmSelect && !$canPlay) redirect_to('game.php');
$stmt = db()->prepare('SELECT midi_id, file_name, difficulty FROM midi_file WHERE user_id=? AND song_id IS NULL AND JSON_EXISTS(notes, "$.personal_midi") ORDER BY midi_id DESC');
$stmt->execute([$user['user_id']]);
$pieces = $stmt->fetchAll(PDO::FETCH_ASSOC);
$slots = StudioProgress::slots(db(),(int)$user['user_id'],'midi_slot');
$bests=[];
$bestQuery=db()->prepare('SELECT ps.midi_id, JSON_VALUE(a.attribute, "$.summary_json.raw_score") AS points, JSON_VALUE(a.attribute, "$.summary_json.rank") AS grade
    FROM user_activity_log a JOIN performance_session ps ON ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute, "$.related_session_id")
    JOIN midi_file m ON m.midi_id=ps.midi_id
    WHERE a.user_id=? AND a.activity_type="PIANO_PLAY" AND m.user_id=a.user_id AND m.song_id IS NULL
    ORDER BY CAST(points AS UNSIGNED) DESC, a.created_at DESC');
$bestQuery->execute([$user['user_id']]);
while ($row=$bestQuery->fetch(PDO::FETCH_ASSOC)) {
    if ($row['points'] !== null) $bests[$row['midi_id']] ??= [(int)$row['points'], $row['grade'] ?? '—'];
}
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/songs.css').'?v='.filemtime(__DIR__.'/assets/css/songs.css')) ?>">
<section class="songs-page personal-songs-page" id="personal-songs-page">
    <header class="songs-hero studio-page-hero">
        <div class="studio-hero-main">
            <div class="studio-hero-copy">
                <p class="eyebrow"><?= $rhythmSelect?'Song Rhythm · Step 1 of 2':'Practice Library' ?></p>
                <h1 class="section-title"><?= $rhythmSelect?'Choose a song':'My Songs' ?></h1>
                <p class="studio-hero-meta"><?= count($pieces) ?> / <?= $slots ?> personal MIDI slots used</p>
            </div>
            <div class="studio-hero-actions">
                <?php if ($rhythmSelect): ?>
                    <a href="<?= e(url_path('game.php')) ?>" class="btn secondary">Back to Games</a>
                <?php else: ?>
                    <a href="#personal-upload" class="btn primary"><?= psm_icon('music') ?> Upload MIDI</a>
                <?php endif; ?>
            </div>
        </div>
    </header>
    <?php if ($rhythmSelect): ?>
        <nav class="songs-source-tabs" aria-label="Choose song source">
            <a href="<?= e(url_path('songs.php?mode=rhythm')) ?>">Song Collection</a>
            <a class="active" aria-current="page" href="<?= e(url_path('my-songs.php?mode=rhythm')) ?>">My Songs</a>
        </nav>
        <p class="songs-selection-hint">Select a saved MIDI to preview it. To add a new song, visit <a href="<?= e(url_path('my-songs.php#personal-upload')) ?>">My Songs</a>.</p>
    <?php endif; ?>
    <?php if (!$rhythmSelect): ?>
        <section class="songs-upload personal-song-upload" id="personal-upload" aria-label="Upload a personal song">
            <h2>Add to My Songs</h2>
            <p class="songs-upload-hint">Your MIDI files are private to your account. Up to 2 MB per file.</p>
            <form id="personal-midi-upload-form" method="post" enctype="multipart/form-data" action="<?= e(url_path('api/midi_upload.php')) ?>">
                <input type="hidden" name="library" value="personal">
                <label>Title (optional)<input type="text" name="title" maxlength="200" placeholder="Use file name if blank"></label>
                <label>MIDI file<input type="file" name="midi" accept=".mid,.midi" required></label>
                <label>Difficulty<select name="difficulty" required><option>Beginner</option><option>Intermediate</option><option>Advanced</option></select></label>
                <button type="submit" class="primary-btn" <?= count($pieces)>=$slots?'disabled':'' ?>>Upload MIDI</button>
            </form>
            <p class="songs-selection-hint"><?= count($pieces) ?> / <?= $slots ?> slots used · <a href="<?= e(url_path('shop.php')) ?>">Studio Shop</a></p>
        </section>
    <?php endif; ?>
    <?php if (!$pieces): ?>
        <div class="songs-empty">
            <div class="songs-empty-icon"><?= psm_icon('music') ?></div>
            <h2>No personal songs yet</h2>
            <p>Upload a MIDI file to your personal library to get started.</p>
            <?php if ($rhythmSelect): ?><a class="btn primary" href="<?= e(url_path('my-songs.php#personal-upload')) ?>">Open My Songs</a><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="songs-toolbar">
            <div class="songs-search-wrap">
                <span class="songs-search-icon"><?= psm_icon('search') ?></span>
                <input type="search" id="personal-search" class="songs-search" placeholder="Search songs…" aria-label="Search personal songs">
            </div>
            <div class="songs-filters">
                <select id="personal-sort" class="songs-select" aria-label="Sort songs">
                    <option value="default">Sort: Default</option><option value="name-asc">Name A → Z</option><option value="name-desc">Name Z → A</option><option value="diff-asc">Difficulty ↑</option><option value="diff-desc">Difficulty ↓</option>
                </select>
                <select id="personal-diff" class="songs-select" aria-label="Filter by difficulty">
                    <option value="">All Difficulties</option><option>Beginner</option><option>Intermediate</option><option>Advanced</option>
                </select>
            </div>
            <span class="songs-count" id="personal-count"><?= count($pieces) ?> songs</span>
        </div>
        <div class="songs-list">
            <div class="songs-list-header"><span class="col-song">Song</span><span class="col-diff">Difficulty</span><span class="col-action"></span></div>
            <div id="personal-list">
                <?php foreach ($pieces as $piece):
                    $difficulty=$piece['difficulty']?:'Beginner';
                    $colors=['Beginner'=>'#4caf50','Intermediate'=>'#ff9800','Advanced'=>'#f44336'];
                    $best=$bests[$piece['midi_id']]??null;
                    $preview=url_path('pre-play.php?piece_id='.(int)$piece['midi_id'].'&from='.($rhythmSelect?'game-personal':'my-songs'));
                ?>
                    <div class="songs-row" data-name="<?= e($piece['file_name']) ?>" data-difficulty="<?= e($difficulty) ?>">
                        <span class="col-song"><?= e($piece['file_name']) ?><small class="personal-song-meta"><?= $best?'Personal best · '.number_format($best[0]).' pts · '.e($best[1]):'No ranked play yet' ?></small></span>
                        <span class="col-diff"><span class="diff-badge" style="color:<?= e($colors[$difficulty]??'#888') ?>"><?= e($difficulty) ?></span></span>
                        <span class="col-action personal-song-actions">
                            <?php if (!$rhythmSelect): ?><a class="btn-play-row songs-practice-link" href="<?= e(url_path('piano.php?mode=practice&piece_id='.(int)$piece['midi_id'])) ?>">Practice</a><?php endif; ?>
                            <?php if ($canPlay): ?><a class="btn-play-row" href="<?= e($preview) ?>"><?= $rhythmSelect?'Select':'Play' ?></a>
                            <?php else: ?><a class="btn-play-row" href="<?= e(url_path('tutorial.php')) ?>">Unlock Play</a><?php endif; ?>
                            <?php if (!$rhythmSelect): ?><button type="button" class="song-delete-btn" data-delete-personal="<?= (int)$piece['midi_id'] ?>" aria-label="<?= e('Delete '.$piece['file_name']) ?>">Delete</button><?php endif; ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="songs-no-results" id="personal-no-results" hidden><p>No songs match your search.</p></div>
        </div>
    <?php endif; ?>

</section>
<script>
(() => {
    const list=document.getElementById('personal-list');
    if(!list)return;
    const rows=Array.from(list.children), search=document.getElementById('personal-search'), sort=document.getElementById('personal-sort'), diff=document.getElementById('personal-diff');
    const order={Beginner:1,Intermediate:2,Advanced:3};
    function refresh(){
        const q=search.value.toLowerCase().trim(), d=diff.value, mode=sort.value;
        const sorted=rows.slice();
        if(mode.startsWith('name'))sorted.sort((a,b)=>a.dataset.name.localeCompare(b.dataset.name)*(mode==='name-asc'?1:-1));
        if(mode.startsWith('diff'))sorted.sort((a,b)=>((order[a.dataset.difficulty]||9)-(order[b.dataset.difficulty]||9))*(mode==='diff-asc'?1:-1));
        let count=0;
        sorted.forEach(row=>{
            row.hidden=!!((q&&!row.dataset.name.toLowerCase().includes(q))||(d&&row.dataset.difficulty!==d));
            if(!row.hidden)count++;
            list.append(row);
        });
        document.getElementById('personal-count').textContent=count+' song'+(count===1?'':'s');
        document.getElementById('personal-no-results').hidden=count!==0;
    }
    list.addEventListener('click',async event=>{
        const button=event.target.closest('[data-delete-personal]');
        if(!button||button.disabled)return;
        const name=button.closest('.songs-row').dataset.name;
        if(!await PSMModal.confirm({title:'Delete '+name+'?',message:'This permanently removes the uploaded MIDI and frees one personal slot. Saved performance results remain, but the song cannot be played again unless uploaded again.',danger:true}))return;
        button.disabled=true;
        try{
            const response=await fetch(<?= json_encode(url_path('api/midi_delete.php')) ?>,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({scope:'personal',id:Number(button.dataset.deletePersonal),csrf:<?= json_encode($_SESSION['song_delete_csrf']) ?>})});
            const result=await response.json();
            if(!response.ok||!result.success)throw Error(result.message||'Unable to delete song.');
            location.reload();
        }catch(error){PSMModal.alert(error.message);button.disabled=false;}
    });
    search.addEventListener('input',refresh);sort.addEventListener('change',refresh);diff.addEventListener('change',refresh);
    refresh();
})();
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
