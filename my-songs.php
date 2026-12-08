<?php
require_once __DIR__.'/includes/config.php';
$user = current_user();
if (!$user) redirect_to('account.php');
$stmt = db()->prepare('SELECT midi_id, file_name FROM midi_file WHERE user_id=? AND song_id IS NULL AND JSON_EXISTS(notes, "$.personal_midi") ORDER BY midi_id DESC');
$stmt->execute([$user['user_id']]);
$pieces = $stmt->fetchAll(PDO::FETCH_ASSOC);
$studio = StudioProgress::snapshot();
$slots = StudioProgress::slots(db(),(int)$user['user_id'],'midi_slot');
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/profile-library.css')) ?>">
<section class="personal-library">
<header class="library-heading">
<h1>My Songs</h1>
<span><?= count($pieces) ?> <?= count($pieces) === 1 ? "song" : "songs" ?></span></header>
<div class="library-collection">

<?php if (!$pieces): ?><p>Your uploaded songs will appear here.</p><?php endif; ?>
<ul class="library-tracks"><?php foreach ($pieces as $piece): ?><li>
<strong><?= e($piece['file_name']) ?></strong><div class="library-actions"><?php if ($studio['gates']['game']['allowed']): ?><a class="btn primary" href="<?= e(url_path('pre-play.php?piece_id='.(int)$piece['midi_id'])) ?>">Play</a><?php else: ?><a href="<?= e(url_path('tutorial.php')) ?>">Unlock Play</a><?php endif; ?> <a class="btn secondary" href="<?= e(url_path('piano.php?mode=practice&piece_id='.(int)$piece['midi_id'])) ?>">Practice</a></div>
</li><?php endforeach; ?></ul>
</div>
<form class="library-upload" method="post" enctype="multipart/form-data" action="<?= e(url_path('api/midi_upload.php')) ?>">
<input type="hidden" name="library" value="personal"><input type="hidden" name="difficulty" value="Beginner">
<h2>Add to My Songs</h2>
<label class="library-file-picker">Choose a MIDI file<input type="file" name="midi" accept=".mid,.midi" aria-describedby="personal-midi-limit" required></label>
<small id="personal-midi-limit">.mid or .midi · Up to 2 MB</small>
<small><?= count($pieces) ?> / <?= $slots ?> slots used · <a href="<?= e(url_path('shop.php')) ?>">Studio Shop</a></small>
<button class="btn primary" <?= count($pieces) >= $slots ? 'disabled' : '' ?>>Upload MIDI</button>
</form>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
