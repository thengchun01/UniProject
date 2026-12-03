<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__.'/includes/studio-lock.php';

$user = current_user();
$role = $user ? normalize_role($user['role'] ?? 'GUEST') : 'GUEST';
$userId = (int) ($user['user_id'] ?? 0);
$studioStats = ['completed' => 0, 'total' => 0, 'sessions' => 0, 'accuracy' => 0, 'recent' => []];
$studioError = null;

if ($user && is_database_connected()) {
    try {
        $db = db();
        $studioStats['total'] = (int) $db->query('SELECT COUNT(*) FROM tutorial_section')->fetchColumn();
        $stmt = $db->prepare('SELECT COUNT(*) FROM user_progress WHERE user_id=? AND is_completed=1');
        $stmt->execute([$userId]);
        $studioStats['completed'] = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('SELECT COUNT(*) AS sessions,COALESCE(ROUND(AVG(accuracy),1),0) AS accuracy FROM performance_session WHERE user_id=?');
        $stmt->execute([$userId]);
        $performance = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $studioStats['sessions'] = (int) ($performance['sessions'] ?? 0);
        $studioStats['accuracy'] = (float) ($performance['accuracy'] ?? 0);

        $stmt = $db->prepare('SELECT datetime,accuracy,averageSpeed FROM performance_session WHERE user_id=? ORDER BY datetime DESC,session_id DESC LIMIT 4');
        $stmt->execute([$userId]);
        $studioStats['recent'] = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $studioError = 'Your learning statistics are not available yet. You can still open the learning tools below.';
    }
}
$studio=StudioProgress::snapshot();
$progressPercent = $studioStats['total'] > 0 ? min(100, (int) round($studioStats['completed'] / $studioStats['total'] * 100)) : 0;
$xp = (int) ($user['experience'] ?? 0);
$level = max(1, (int) ($user['level'] ?? 1));
$xpStart = ($level - 1) * ($level - 1) * 100;
$xpNext = $level * $level * 100;
$xpPercent = $user ? min(100, max(0, (int) round(($xp - $xpStart) / max(1, $xpNext - $xpStart) * 100))) : 0;

$pageTitle = 'Studio';
include __DIR__ . '/includes/header.php';
?>
<section class="workspace-page studio-dashboard">
    <div class="workspace-heading">
        <div>
            <p class="eyebrow">STUDIO WORKSPACE</p>
            <h1><?= $user ? 'Keep making progress' : 'Your piano learning studio' ?></h1>
            <p>Learn the fundamentals, practise songs, play the piano and build confidence through games.</p>
        </div>
        <a class="btn primary-btn" href="<?= e(url_path('tutorial.php')) ?>">Continue learning</a>
    </div>

    <?php if ($studioError): ?><div class="alert error"><?= e($studioError) ?></div><?php endif; ?>

    <?php if ($user): ?>
        <section class="workspace-progress-panel">
            <p><strong><?= $studio['tokens'] ?> Music Tokens</strong> · <?= $studio['percent'] ?>% tutorials completed</p>
            <p>Milestones: Songs 40% · Games 70% · MIDI import 100%</p>
            <?php if(!$studio['ready']): ?><p>Import database/studio_progression.sql to enable rewards.</p><?php endif; ?>
            <div class="workspace-progress-top">
                <div><p class="eyebrow">YOUR JOURNEY</p><h2>Level <?= $level ?> <span>· <?= number_format($xp) ?> XP</span></h2></div>
                <span class="workspace-progress-percent"><?= $xpPercent ?>%</span>
            </div>
            <div class="workspace-progress-track"><span style="width:<?= $xpPercent ?>%"></span></div>
            <small><?= number_format(max(0, $xpNext - $xp)) ?> XP to reach level <?= $level + 1 ?></small>
        </section>

        <div class="workspace-stat-grid studio-stat-grid">
            <article class="workspace-stat-card"><span>Tutorial sections</span><strong><?= $studioStats['completed'] ?> / <?= $studioStats['total'] ?></strong><small><?= $progressPercent ?>% completed</small></article>
            <article class="workspace-stat-card"><span>Piano sessions</span><strong><?= $studioStats['sessions'] ?></strong><small>Saved practice sessions</small></article>
            <article class="workspace-stat-card"><span>Average accuracy</span><strong><?= number_format($studioStats['accuracy'], 1) ?>%</strong><small>Across recorded sessions</small></article>
        </div>
    <?php else: ?>
        <section class="workspace-progress-panel guest-studio-panel">
            <p class="eyebrow">START YOUR JOURNEY</p>
            <h2>Learn at your own pace, one note at a time.</h2>
            <p>Create a free account to save your progress, earn XP and review your piano practice history.</p>
            <div class="workspace-actions">
                <a class="btn primary-btn" href="<?= e(url_path('account.php?mode=register')) ?>">Create account</a>
                <a class="text-button secondary" href="<?= e(url_path('account.php?mode=login')) ?>">Log in</a>
            </div>
        </section>
    <?php endif; ?>

    <div class="workspace-content-grid studio-content-grid">
        <section class="workspace-panel">
            <div class="workspace-panel-heading"><div><p class="eyebrow">PICK UP WHERE YOU LEFT OFF</p><h2>Learning tools</h2></div></div>
            <div class="workspace-shortcuts studio-shortcuts">
                <a href="<?= e(url_path('tutorial.php')) ?>"><span><?= psm_icon('book') ?></span><strong>Tutorials</strong><small>Build your piano foundations step by step</small></a>
                <a href="<?= e(url_path('songs.php')) ?>" class="<?= $studio['percent']<40?'studio-locked':'' ?>" <?= $studio['percent']<40?studio_lock_attrs('Songs locked',studio_milestone_message(40,$studio['percent'])):'' ?>><span><?= psm_icon('music') ?></span><strong>Songs</strong><small><?= $studio['percent']<40?'Requires 40% tutorial completion':'Explore songs and practise pieces' ?></small><?php if($studio['percent']<40): ?><span class="studio-lock-label"><?= psm_icon('lock') ?> Locked</span><?php endif; ?></a>
                <a href="<?= e(url_path('piano.php')) ?>"><span><?= psm_icon('piano') ?></span><strong>Virtual piano</strong><small>Play notes and analyse your sessions</small></a>
                <a href="<?= e(url_path('game.php')) ?>" class="<?= $studio['percent']<70?'studio-locked':'' ?>" <?= $studio['percent']<70?studio_lock_attrs('Games locked',studio_milestone_message(70,$studio['percent'])):'' ?>><span><?= psm_icon('game') ?></span><strong>Games</strong><small><?= $studio['percent']<70?'Requires 70% tutorial completion':'Train note recognition and key knowledge' ?></small><?php if($studio['percent']<70): ?><span class="studio-lock-label"><?= psm_icon('lock') ?> Locked</span><?php endif; ?></a>
            </div>
        </section>

        <?php if ($user): ?>
        <section class="workspace-panel">
            <div class="workspace-panel-heading"><div><p class="eyebrow">PRACTICE HISTORY</p><h2>Recent piano sessions</h2></div><a class="text-button secondary" href="<?= e(url_path('piano.php')) ?>">Open piano</a></div>
            <?php if (!$studioStats['recent']): ?>
                <div class="workspace-empty"><strong>Your first session is waiting</strong><p>Start practising on the virtual piano and your saved sessions will appear here.</p></div>
            <?php else: ?>
                <div class="workspace-list">
                    <?php foreach ($studioStats['recent'] as $session): ?>
                        <div class="workspace-list-item">
                            <span class="workspace-session-icon"><?= psm_icon('piano') ?></span>
                            <span class="workspace-list-main"><strong><?= e(date('d M Y · H:i', strtotime($session['datetime']))) ?></strong><small><?= number_format((float) $session['accuracy'], 1) ?>% accuracy · <?= e($session['averageSpeed']) ?> notes/sec</small></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php else: ?>
        <section class="workspace-panel studio-preview-panel">
            <p class="eyebrow">A LITTLE PRACTICE GOES A LONG WAY</p>
            <h2>Explore, practise and improve.</h2>
            <p>You can preview the learning areas now. Sign in to keep your achievements and learning history together.</p>
        </section>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
