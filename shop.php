<?php
require_once __DIR__.'/includes/config.php';
if (!current_user()) redirect_to('account.php');
$studio = StudioProgress::snapshot();
$open = $studio['gates']['song']['allowed'];
include __DIR__.'/includes/header.php';
?>
<section class="data-section">
<header class="studio-page-hero"><div class="studio-hero-main"><div class="studio-hero-copy"><p class="eyebrow">Music Tokens</p><h1 class="section-title"><?= psm_icon('shop') ?> Studio Shop</h1><p class="studio-hero-meta"><?= (int)$studio['tokens'] ?> Music Tokens available</p></div><div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path('game-history.php')) ?>"><?= psm_icon('history') ?> Game History</a></div></div></header>
<?php if (!$open): ?>
<p>Complete <?= e(StudioProgress::gateLabel($studio['gates']['song'])) ?> and the preceding lessons to open the shop. <a href="<?= e(url_path('tutorial.php')) ?>">Open tutorials</a></p>
<?php else: ?>
<div class="card-grid">
<?php foreach (['midi_slot'=>'My Songs','project_slot'=>'Sequencer projects'] as $type=>$label):
    $limit = StudioProgress::slots(db(),StudioProgress::uid(),$type); ?>
<article class="card"><h2><?= e($label) ?></h2>
<?php if ($type==='midi_slot'):
    $usage=db()->prepare('SELECT COUNT(*) FROM midi_file WHERE user_id=? AND song_id IS NULL AND JSON_EXISTS(notes,"$.personal_midi")');
    $usage->execute([StudioProgress::uid()]); ?>
<p><?= (int)$usage->fetchColumn() ?> of <?= $limit ?> slots used.</p>
<?php else: ?><p id="project-slot-usage"><?= $limit ?> total slots.</p><p>Projects are saved in this browser.</p><?php endif; ?>
<p>Expand to <?= $limit+1 ?> slots.</p>
<button class="btn primary" data-type="<?= e($type) ?>" data-key="<?= $limit+1 ?>" <?= $studio['tokens'] < StudioProgress::SLOT_COST ? 'disabled' : '' ?>>Add a slot · <?= StudioProgress::SLOT_COST ?> tokens</button></article>
<?php endforeach; ?></div>
<h2>Song library</h2>
<ul><?php foreach (db()->query('SELECT song_id,song_name FROM song ORDER BY song_name') as $song): ?>
<li><?= e($song['song_name']) ?> · <?php if (StudioProgress::songAllowed(db(),StudioProgress::uid(),(int)$song['song_id'])): ?>Unlocked<?php else: ?>
<button data-type="song" data-key="<?= (int)$song['song_id'] ?>" <?= $studio['tokens'] < StudioProgress::SONG_COST ? 'disabled' : '' ?>>Unlock · <?= StudioProgress::SONG_COST ?> tokens</button><?php endif; ?></li>
<?php endforeach; ?></ul>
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
