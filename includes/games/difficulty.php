<?php
require_once __DIR__.'/../game-results.php';
$records=[];
if (StudioProgress::uid() && is_database_connected()) {
    $bestQuery=db()->prepare('SELECT JSON_VALUE(attribute,"$.summary_json.difficulty") AS difficulty, MAX(CAST(JSON_VALUE(attribute,"$.score") AS SIGNED)) AS points, MAX(CAST(JSON_VALUE(attribute,"$.accuracy") AS DECIMAL(6,2))) AS accuracy FROM user_activity_log WHERE user_id=? AND activity_type="GAME" AND JSON_VALID(attribute) AND JSON_VALUE(attribute,"$.game_key")=? GROUP BY difficulty');
    $bestQuery->execute([StudioProgress::uid(),$roundKey]);
    foreach($bestQuery->fetchAll(PDO::FETCH_ASSOC) as $record) {
        if(studio_game_difficulty($record['difficulty']))$records[$record['difficulty']]=$record;
    }
}
?>
<fieldset class="round-preset" id="<?= e($roundKey) ?>-preset">
    <legend>Choose difficulty</legend>
    <div class="round-difficulty-grid">
        <?php foreach(['easy'=>['Easy',8,1],'medium'=>['Medium',5,2],'hard'=>['Hard',3,3]] as $key=>[$label,$seconds,$bars]):
            $record=$records[$key]??[];
        ?>
        <label class="round-difficulty-card" data-level="<?= e($key) ?>" data-points="<?= e($record['points']??'') ?>" data-accuracy="<?= e($record['accuracy']??'') ?>">
            <input type="radio" name="<?= e($roundKey) ?>-difficulty" value="<?= e($key) ?>" <?= $key==='easy'?'checked':'' ?>>
            <span class="difficulty-title"><span><?= e($label) ?></span><span class="difficulty-bars" aria-hidden="true"><?php for($i=1;$i<=3;$i++): ?><i class="<?= $i<=$bars?'filled':'' ?>"></i><?php endfor; ?></span></span>
            <span class="difficulty-time"><?= psm_icon('clock') ?> <?= $seconds ?> sec / note</span>
            <span class="difficulty-record"><span class="difficulty-grade round-grade"><?= e(studio_game_grade($record['accuracy']??null)) ?></span><span><small>Best score</small><strong class="difficulty-best-score"><?= isset($record['points'])?number_format((int)$record['points']):'—' ?></strong><small>Best grade</small></span></span>
        </label>
        <?php endforeach; ?>
    </div>
    <small class="round-record" aria-live="polite"></small>
</fieldset>
