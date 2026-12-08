<?php
$bestQuery = db()->prepare('SELECT MAX(CAST(JSON_VALUE(attribute,"$.score") AS SIGNED)) AS points, MAX(CAST(JSON_VALUE(attribute,"$.accuracy") AS DECIMAL(6,2))) AS accuracy FROM user_activity_log WHERE user_id=? AND activity_type="GAME" AND JSON_VALUE(attribute,"$.game_key")=?');
$bestQuery->execute([StudioProgress::uid(), $roundKey]);
$record = $bestQuery->fetch(PDO::FETCH_ASSOC);
?>
<div class="round-preset" id="<?= e($roundKey) ?>-preset" data-points="<?= e($record['points'] ?? '') ?>" data-accuracy="<?= e($record['accuracy'] ?? '') ?>">
<label>Difficulty <select aria-label="Round difficulty"><option value="easy">Easy · 8 seconds</option><option value="medium">Medium · 5 seconds</option><option value="hard">Hard · 3 seconds</option></select></label>
<small class="round-record"></small>
</div>