<?php
// Read-only counterpart of the end-of-session result layouts. Never starts a
// round, calls a save endpoint, changes personal bests or awards tokens.
$key = $activity['game_key'];
$names = ['song_rhythm'=>'Song Rhythm','recognition'=>'Note Recognition','identify'=>'Key and Note','car_race'=>'Car Race'];
$name = $names[$key];
$own = $ownerId === (int)$viewer['user_id'];
$fmt = static function($v, string $suffix=''): string {
    $n = activity_number($v);
    return $n === null ? '—' : number_format((float)$n,0).$suffix;
};
$seconds = activity_number($activity['duration_seconds']);
$timeLabel = $seconds === null ? '—' : intdiv((int)$seconds,60).':'.str_pad((string)((int)$seconds%60),2,'0',STR_PAD_LEFT);
$combo = activity_number($summary['max_combo'] ?? $summary['best_streak'] ?? null);
$accuracy = $activity['accuracy'];
$accLabel = $accuracy === null ? '—' : $fmt($accuracy,'%');
$difficulty = studio_game_difficulty($summary['difficulty'] ?? null);
$rank = studio_game_grade($accuracy);
$solved = activity_number($summary['cards_solved'] ?? $summary['correct'] ?? null);
$total = activity_number($summary['total_cards'] ?? $summary['total_rounds'] ?? null);
$solvedLabel = $solved === null ? '—' : $fmt($solved).($total === null ? '' : ' / '.$fmt($total));
$avg = $seconds !== null && $total !== null && $total > 0 ? number_format($seconds/$total,1).'s' : '—';
$replay = $activity['shortcut_url'];
?>
<?php if ($key==='car_race'): ?><link rel="stylesheet" href="<?= e(url_path('assets/css/car-race.css').'?v='.filemtime(__DIR__.'/../../assets/css/car-race.css')) ?>"><?php endif; ?>
<section class="studio-history-page saved-game-result">
    <header class="studio-page-hero">
        <div class="studio-hero-main">
            <div class="studio-hero-copy">
                <p class="eyebrow">Saved result</p>
                <h1 class="section-title"><?= e($name) ?></h1>
                <p class="studio-hero-meta"><?= e($activity['created_at']) ?><?= $difficulty?' · '.e(ucfirst($difficulty)):'' ?></p>
            </div>
            <div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path($backRoute)) ?>"><?= e($backLabel) ?></a></div>
        </div>
    </header>
    <?php if ($key === 'song_rhythm'):
        $storedRank = $summary['rank'] ?? null;
        $rank = is_string($storedRank) && preg_match('/^(?:[A-D][+-]?|F)$/D',$storedRank) ? $storedRank : studio_game_grade($activity['normalized_score']);
        $counts = activity_array($summary['grade_counts'] ?? null);
        $labels = ['perfect'=>'Perfect','great'=>'Great','good'=>'Good','poor'=>'Poor','miss'=>'Miss'];
        $hasCounts = false;
        foreach ($labels as $grade=>$label) if (activity_number($counts[$grade] ?? null)!==null) $hasCounts=true;
        $raw = activity_number($summary['raw_score'] ?? null);
        $penalty = activity_number($summary['extra_penalty'] ?? null);
        $extra = activity_number($counts['extra'] ?? null);
        $miss = activity_number($counts['miss'] ?? null);
        $poor = activity_number($counts['poor'] ?? null);
        $good = activity_number($counts['good'] ?? null);
        $great = activity_number($counts['great'] ?? null);
        $advice = 'Keep practising to maintain your consistency.';
        if (!$hasCounts || $miss===null || $poor===null || $good===null || $great===null) $advice='Detailed judgements were not saved for this session.';
        elseif ($miss>=max(1,$poor+$good)) $advice='Focus on the missed notes first. Practise the marked sections using Step-by-step.';
        elseif ($poor+$good>0) $advice='Practise the Poor and Good notes to improve your timing and key-release accuracy.';
        elseif ($extra>0) $advice='Avoid pressing additional keys that are not part of the song.';
        elseif ($great>0) $advice='Aim for more Perfect notes by matching the press and release more closely.';
        if ($hasCounts && $extra>0 && strpos($advice,'additional keys')===false) $advice.=' Try to avoid extra key presses, too.';
    ?>
    <div class="analysis-header">
        <h2>Performance Results</h2>
        <p><?= e(activity_display_value($summary['song'] ?? $activity['title'])) ?></p>
    </div>
    <div class="analysis-grid">
        <div class="result-game-header">
            <div class="result-rank-tile" data-rank="<?= e(preg_match('/^[ABCDF]/',$rank)?strtolower($rank[0]):'none') ?>">
                <small><?= $hasCounts?'Final rank':'Recorded rank' ?></small><strong class="game-rank"><?= e($rank) ?></strong>
            </div>
            <div class="result-game-metrics">
                <div class="result-game-metric"><small>Score</small><strong><?= e($fmt($raw)) ?></strong></div>
                <div class="result-game-metric"><small>Max combo</small><strong><?= e($fmt($combo,'×')) ?></strong></div>
                <p class="result-combo-caption">Consecutive Perfect, Great and Good notes</p>
            </div>
        </div>
        <?php if (!$hasCounts || $raw===null): ?><p class="results-legacy-note">This session has incomplete saved scoring data. Missing values are shown as a dash rather than reconstructed.</p><?php endif; ?>
        <div class="analysis-chart-card result-judgements">
            <h3>Judgements</h3>
            <div class="result-distribution" aria-label="Distribution of note judgements">
                <?php foreach ($labels+['unknown'=>'Ungraded'] as $grade=>$label): $count=activity_number($counts[$grade] ?? null); if (!$count) continue; ?>
                    <span data-grade="<?= e($grade) ?>" style="flex:<?= (int)$count ?>" title="<?= e($label.': '.$count) ?>"></span>
                <?php endforeach; ?>
            </div>
            <div class="result-game-judgements">
                <?php foreach ($labels as $grade=>$label): ?><div class="result-game-judgement" data-grade="<?= e($grade) ?>"><small><?= e($label) ?></small><strong><?= e($fmt($counts[$grade] ?? null)) ?></strong></div><?php endforeach; ?>
            </div>
            <div class="result-extra-row"><span>Extra notes <b><?= e($fmt($extra)) ?></b></span><span><?= e($fmt($penalty,' pts deducted')) ?></span></div>
            <details class="result-scoring-details"><summary>How scoring works</summary>
                <p class="analysis-tip">Perfect 100 · Great 80 · Good 60 · Poor 30 · Miss 0. Extra notes deduct 20 points each.</p>
                <p class="analysis-tip">Ranks use the percentage of possible points earned: A+ 95–100, A 90–94, A− 85–89, B+ 80–84, B 75–79, B− 70–74, C+ 65–69, C 60–64, C− 55–59, D+ 50–54, D 45–49, D− 40–44, F below 40.</p>
            </details>
        </div>
        <div class="analysis-chart-card result-improvement"><h3>What to improve</h3><p><?= e($advice) ?></p></div>
    </div>
    <?php elseif ($key==='car_race'): ?>
        <div class="race-overlay saved-race-overlay">
            <div class="overlay-icon"><?= psm_icon('car') ?></div>
            <h2 class="overlay-title">Race Over</h2>
            <div class="overlay-result">
                <?php include __DIR__.'/saved-round-report.php'; ?>
                <div class="result-row"><?= psm_icon('car') ?> Distance: <strong><?= e($fmt($summary['distance_m'] ?? $activity['score'],' m')) ?></strong></div>
                <div class="result-row"><?= psm_icon('check') ?> Correct: <strong><?= e($fmt($summary['correct'] ?? null)) ?></strong></div>
                <div class="result-row"><?= psm_icon('close') ?> Wrong: <strong><?= e($fmt($summary['wrong'] ?? null)) ?></strong></div>
                <div class="result-row"><?= psm_icon('target') ?> Accuracy: <strong><?= e($accLabel) ?></strong></div>
            </div>
            <?php if ($own && $replay): ?><a class="btn-race-restart" href="<?= e(url_path($replay)) ?>">Play Again</a><?php endif; ?>
        </div>
    <?php else: ?>
        <div class="game-end-screen">
            <div class="game-end-card">
                <h3><?= $key==='recognition'?'Session Complete':'Round Complete' ?></h3>
                <?php include __DIR__.'/saved-round-report.php'; ?>
                <div class="game-end-stats">
                    <?php $stats = $key==='recognition' ? ['Total Time'=>$timeLabel,'Avg/Card'=>$avg,'Cards Solved'=>$solvedLabel] : ['Time'=>$timeLabel,'Correct'=>$solvedLabel,'Accuracy'=>$accLabel]; ?>
                    <?php foreach ($stats as $label=>$value): ?><div class="game-end-stat"><span class="game-end-val"><?= e($value) ?></span><span class="game-end-lbl"><?= e($label) ?></span></div><?php endforeach; ?>
                </div>
                <div class="game-end-actions">
                    <a class="btn secondary" href="<?= e(url_path($backRoute)) ?>"><?= e($backLabel) ?></a>
                    <?php if ($own && $replay): ?><a class="btn primary" href="<?= e(url_path($replay)) ?>">Play Again</a><?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($key==='song_rhythm'): ?>
    <div class="game-end-actions saved-result-actions">
        <a class="btn secondary" href="<?= e(url_path($backRoute)) ?>"><?= e($backLabel) ?></a>
        <?php if ($own): ?><a class="btn primary" href="<?= e(url_path('songs.php?mode=rhythm')) ?>">Play a song</a><?php endif; ?>
    </div>
    <?php endif; ?>
    <p class="history-note saved-result-note">Recorded session · Missing information is shown as —. Viewing this result does not award additional XP or Music Tokens.</p>
    <?php if ($details || $summary): ?>
    <details class="analysis-chart-card saved-result-details">
        <summary>Recorded session data</summary>
        <table class="data-table compact-table"><tbody>
        <?php foreach ($summary as $label=>$value): ?><tr><th><?= e(ucwords(str_replace('_',' ',$label))) ?></th><td><?= e(activity_display_value($value)) ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <?php foreach (['attempts'=>'Answers','mistakes'=>'Mistakes','analysis'=>'Piano analysis events','events'=>'Recorded events'] as $field=>$label): $items=activity_array($details[$field] ?? null); if (!$items) continue; ?>
            <h3><?= e($label) ?></h3>
            <table class="data-table compact-table"><thead><tr><th>#</th><th>Recorded data</th></tr></thead><tbody data-psm-paginate="10" data-psm-item="tr" data-psm-label="<?= e($label) ?>">
            <?php foreach (array_slice(array_values($items),0,50) as $i=>$item): ?><tr><td><?= $i+1 ?></td><td><?= e(activity_display_value($item)) ?></td></tr><?php endforeach; ?>
            </tbody></table>
            <?php if(count($items)>50): ?><p class="history-note">Showing the first 50 recorded entries.</p><?php endif; ?>
        <?php endforeach; ?>
    </details>
    <?php endif; ?>
</section>
