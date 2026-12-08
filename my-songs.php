<?php
require_once __DIR__.'/includes/config.php';
$user = current_user();
if (!$user) redirect_to('account.php');
$stmt = db()->prepare('SELECT midi_id, file_name FROM midi_file WHERE user_id=? AND song_id IS NULL AND JSON_EXISTS(notes, "$.personal_midi") ORDER BY midi_id DESC');
$stmt->execute([$user['user_id']]);
$pieces = $stmt->fetchAll(PDO::FETCH_ASSOC);
include __DIR__.'/includes/header.php';
?>
<section class="data-section">
<h1>My Songs</h1>
<p>Upload a MIDI file to your personal collection.</p>
<form method="post" enctype="multipart/form-data" action="<?= e(url_path('api/midi_upload.php')) ?>">
<input type="hidden" name="library" value="personal"><input type="hidden" name="difficulty" value="Beginner">
<label>MIDI file (up to 2 MB) <input type="file" name="midi" accept=".mid,.midi" required></label>
<button class="btn primary">Upload MIDI</button>
</form>
<?php if (!$pieces): ?><p>Your uploaded songs will appear here.</p><?php endif; ?>
<ul><?php foreach ($pieces as $piece): ?><li>
<?= e($piece['file_name']) ?> · <a href="<?= e(url_path('pre-play.php?piece_id='.(int)$piece['midi_id'])) ?>">Play</a> · <a href="<?= e(url_path('piano.php?mode=practice&piece_id='.(int)$piece['midi_id'])) ?>">Practice</a>
</li><?php endforeach; ?></ul>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
