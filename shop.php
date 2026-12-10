<?php
require_once __DIR__.'/includes/config.php';
if (!current_user()) redirect_to('account.php');
$studio = StudioProgress::snapshot();
$open = $studio['ready'] && $studio['gates']['song']['allowed'];
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/shop.css') . '?v=' . filemtime(__DIR__.'/assets/css/shop.css')) ?>">
<section class="data-section studio-shop">
<header class="studio-page-hero"><div class="studio-hero-main"><div class="studio-hero-copy"><p class="eyebrow">Music Tokens</p><h1 class="section-title"><?= psm_icon($open?'shop':'lock') ?> Studio Shop</h1><p class="studio-hero-meta"><?= (int)$studio['tokens'] ?> Music Tokens available</p></div><div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path('game-history.php')) ?>"><?= psm_icon('history') ?> Game History</a></div></div></header>
<?php if (!$open): ?>
<p>Complete <?= e(StudioProgress::gateLabel($studio['gates']['song'])) ?> and the preceding lessons to open the shop. <a href="<?= e(url_path('tutorial.php')) ?>">Open tutorials</a></p>
<?php else: ?>
<p>Earn <?= StudioProgress::RHYTHM_REWARD ?> tokens for a saved Song Rhythm run with at least 60% accuracy,
or <?= StudioProgress::MINI_GAME_REWARD ?> for a scoring mini-game lasting at least 10 seconds.
Each newly completed tutorial part earns <?= StudioProgress::SECTION_REWARD ?> tokens.</p>
<div class="shop-upgrades">
<?php foreach (['midi_slot'=>'My Songs','project_slot'=>'Sequencer projects'] as $type=>$label):
    $limit = StudioProgress::slots(db(),StudioProgress::uid(),$type); ?>
<article class="shop-upgrade"><h2><?= psm_icon($type==='midi_slot'?'music':'piano') ?> <?= e($label) ?></h2>
<?php if ($type==='midi_slot'):
    $usage=db()->prepare('SELECT COUNT(*) FROM midi_file WHERE user_id=? AND song_id IS NULL AND JSON_EXISTS(notes,"$.personal_midi")');
    $usage->execute([StudioProgress::uid()]); ?>
<p><?= (int)$usage->fetchColumn() ?> of <?= $limit ?> slots used.</p>
<?php else: ?><p id="project-slot-usage"><?= $limit ?> total slots.</p><p>Projects are saved in this browser.</p><?php endif; ?>
<p>Expand to <?= $limit+1 ?> slots.</p>
<button class="btn primary" data-type="<?= e($type) ?>" data-key="<?= $limit+1 ?>" <?= $studio['tokens'] < StudioProgress::SLOT_COST ? 'disabled' : '' ?>>Add a slot · <?= StudioProgress::SLOT_COST ?> tokens</button></article>
<?php endforeach; ?></div>
<?php $starterId = (int)(StudioProgress::starterSong(db())['song_id'] ?? 0);
$songQuery = db()->prepare("SELECT s.song_id,s.song_name FROM song s
    WHERE EXISTS (SELECT 1 FROM midi_file m WHERE m.song_id=s.song_id
        AND (COALESCE(m.file_path,'')<>'' OR COALESCE(m.notes,'')<>''))
    ORDER BY (s.song_id=?) DESC,s.song_name,s.song_id");
$songQuery->execute([$starterId]);
$songs = $songQuery->fetchAll(PDO::FETCH_ASSOC); ?>
<section class="shop-catalog" aria-labelledby="shop-library-title">
    <header class="shop-catalog-head">
        <h2 id="shop-library-title">Song library</h2>
        <span><?= count($songs) ?> <?= count($songs) === 1 ? 'song' : 'songs' ?></span>
    </header>
    <?php if ($songs): ?>
    <ul class="shop-tracks">
        <?php foreach ($songs as $song):
            $owned = StudioProgress::songAllowed(db(), StudioProgress::uid(), (int)$song['song_id']);
            $shortfall = max(0, StudioProgress::SONG_COST - $studio['tokens']); ?>
        <li class="shop-track<?= $owned?' is-owned':' is-locked' ?>">
            <span class="shop-track-icon" aria-hidden="true"><?= psm_icon($owned?'music':'lock') ?></span>
            <div class="shop-track-info">
                <strong><?= e($song['song_name']) ?></strong>
                <?php if (!$owned): ?><small><?= StudioProgress::SONG_COST ?> Music Tokens<?= $shortfall ? ' · Need '.$shortfall.' more' : '' ?> · Locked</small><?php endif; ?>
            </div>
            <?php if ($owned): ?>
                <span class="shop-owned"><?= psm_icon('check') ?> <?= (int)$song['song_id'] === $starterId ? 'Chapter reward' : 'Unlocked' ?></span>
            <?php else: ?>
                <button type="button" class="shop-unlock" data-type="song" data-key="<?= (int)$song['song_id'] ?>"
                    aria-label="Unlock <?= e($song['song_name']) ?> for <?= StudioProgress::SONG_COST ?> Music Tokens"
                    <?= $shortfall ? 'disabled' : '' ?>>Unlock</button>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php else: ?><p class="shop-empty">There are no songs in the shop yet.</p><?php endif; ?>
</section>
<p role="status" id="purchase-status"></p>
<script>
try {
    const projects=JSON.parse(localStorage.getItem('tasto-sequencer-v1:<?= (int)StudioProgress::uid() ?>:projects') || '[]');
    if(Array.isArray(projects)) document.getElementById('project-slot-usage').textContent=projects.length+' of <?= (int)$limit ?> slots used in this browser.';
} catch {}
document.querySelectorAll('button[data-type][data-key]').forEach(button => button.addEventListener('click', async () => {
    const cost = button.dataset.type === 'song' ? <?= StudioProgress::SONG_COST ?> : <?= StudioProgress::SLOT_COST ?>;
    if (!await PSMModal.confirm({title:'Confirm purchase',message:'Spend '+cost+' Music Tokens on this permanent unlock?',confirmText:'Purchase'})) return;
    button.disabled = true;
    try {
        const response = await fetch(<?= json_encode(url_path('api/studio_unlock.php')) ?>, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(button.dataset)});
        const result = await response.json();
        if (!result.success) throw Error(result.message);
        location.reload();
    } catch (error) {
        document.getElementById('purchase-status').textContent = error.message;
        button.disabled = false;
    }
}));
</script>
<?php endif; ?></section>
<?php include __DIR__.'/includes/footer.php'; ?>
