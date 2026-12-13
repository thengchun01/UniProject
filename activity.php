<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/activity-record.php';
require_once __DIR__ . '/includes/game-results.php';

if (!is_logged_in()) {
    redirect_to('account.php');
}

$viewer = current_user();
if (!$viewer) redirect_to('account.php');
$ownerId = (int)$viewer['user_id'];
$profileId = (int)($_GET['profile_id'] ?? 0);
if ($profileId > 0 && normalize_role($viewer['role'] ?? '') === 'ADMIN') $ownerId = $profileId;
$fromHistory = ($_GET['from'] ?? '') === 'history' && $ownerId === (int)$viewer['user_id'];
$backRoute = 'account.php' . ($ownerId !== (int)$viewer['user_id'] ? '?profile_id='.$ownerId : '') . '#profile-activity';
if ($fromHistory) {
    $game = is_string($_GET['game'] ?? null) ? $_GET['game'] : '';
    if (!in_array($game,['song_rhythm','recognition','identify','car_race'],true)) $game = '';
    $backRoute = 'game-history.php?' . http_build_query(['game'=>$game,'page'=>max(1,min(10000,(int)($_GET['page'] ?? 1)))]);
}
$backLabel = $fromHistory ? 'Back to History' : 'Back to Account';
$activityId = (int) ($_GET['id'] ?? 0);
$activity = null;
$summary = [];
$details = [];
$activityError = null;

if ($activityId <= 0) {
    $activityError = 'Activity not found.';
} elseif (is_database_connected()) {
    try {
        $stmt = db()->prepare(
            'SELECT *
             FROM user_activity_log
             WHERE activity_id = :activity_id AND user_id = :user_id
             LIMIT 1'
        );
        $stmt->execute([
            'activity_id' => $activityId,
            'user_id' => $ownerId,
        ]);
        $activity = $stmt->fetch();

        if (!$activity) {
            $activityError = 'Activity not found.';
        } else {
            $activity = activity_record($activity);
            $summary = $activity['summary_json'];
            $details = $activity['detail_json'];
        }
    } catch (Throwable $exception) {
        $activityError = 'Activity data could not be loaded.';
    }
} else {
    $activityError = 'Database connection to PSM is not ready.';
}

include __DIR__ . '/includes/header.php';
?>

<?php if (!$activityError && !empty($activity['game_key'])): ?>
    <?php include __DIR__.'/includes/games/saved-result.php'; ?>
<?php else: ?>
<h1 class="section-title">Activity Detail</h1>
<div class="account-page-content">
    <?php if ($activityError): ?>
        <div class="alert error"><?php echo e($activityError); ?></div>
        <a class="text-button" href="<?php echo e(url_path($backRoute)); ?>"><?php echo e($backLabel); ?></a>
    <?php else: ?>
        <div class="account-header">
            <div>
                <p class="eyebrow"><?php echo e(str_replace('_', ' ', $activity['activity_type'])); ?></p>
                <h2><?php echo e($activity['title']); ?></h2>
            </div>
            <?php if ($activity['shortcut_url'] && $ownerId === (int)$viewer['user_id']): ?><a class="text-button" href="<?php echo e(url_path($activity['shortcut_url'])); ?>">Open Mode</a><?php endif; ?>
        </div>

        <div class="card-grid account-summary">
            <div class="card">
                <h3>Score</h3>
                <strong><?php echo $activity['score'] !== null ? e($activity['score']) : '--'; ?></strong>
            </div>
            <div class="card">
                <h3>Accuracy</h3>
                <strong><?php echo $activity['accuracy'] !== null ? e($activity['accuracy']) . '%' : '--'; ?></strong>
            </div>
            <div class="card">
                <h3>Duration</h3>
                <strong><?php echo $activity['duration_seconds'] !== null ? e($activity['duration_seconds']) . 's' : '--'; ?></strong>
            </div>
            <div class="card">
                <h3>Completed</h3>
                <strong class="activity-date"><?php echo e($activity['created_at']); ?></strong>
            </div>
        </div>

        <?php if (!$summary && !$details): ?><p class="empty-state">No additional details were recorded for this activity.</p><?php endif; ?>
        <?php if ($summary): ?>
            <section class="data-section">
                <h2>Round Summary</h2>
                <table class="data-table compact-table">
                    <tbody>
                        <?php foreach ($summary as $key => $value): ?>
                            <tr>
                                <th><?php echo e(ucwords(str_replace('_', ' ', $key))); ?></th>
                                <td><?php echo e(activity_display_value($value)); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <?php if (!empty($details['attempts']) && is_array($details['attempts'])): ?>
            <section class="data-section">
                <h2>Answers</h2>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Expected</th>
                            <th>Chosen</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody data-psm-paginate="10" data-psm-item="tr" data-psm-label="Activity details">
                        <?php foreach (array_slice($details['attempts'], 0, 50) as $index => $attempt): if (!is_array($attempt)) continue; ?>
                            <tr>
                                <td><?php echo e($index + 1); ?></td>
                                <td><?php echo e(activity_display_value($attempt['expected'] ?? null)); ?></td>
                                <td><?php echo e(activity_display_value($attempt['chosen'] ?? null)); ?></td>
                                <td><?php echo !empty($attempt['correct']) ? 'Correct' : 'Wrong'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <?php if (!empty($details['mistakes']) && is_array($details['mistakes'])): ?>
            <section class="data-section">
                <h2>Mistakes</h2>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Expected</th>
                            <th>Pressed</th>
                        </tr>
                    </thead>
                    <tbody data-psm-paginate="10" data-psm-item="tr" data-psm-label="Activity details">
                        <?php foreach (array_slice($details['mistakes'], 0, 50) as $index => $mistake): if (!is_array($mistake)) continue; ?>
                            <tr>
                                <td><?php echo e($index + 1); ?></td>
                                <td><?php echo e(activity_display_value($mistake['expected'] ?? null)); ?></td>
                                <td><?php echo e(activity_display_value($mistake['pressed'] ?? null)); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <?php if (!empty($details['analysis']) && is_array($details['analysis'])): ?>
            <section class="data-section">
                <h2>Piano Analysis Events</h2>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Expected MIDI</th>
                            <th>Pressed MIDI</th>
                            <th>Timing</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody data-psm-paginate="10" data-psm-item="tr" data-psm-label="Activity details">
                        <?php foreach (array_slice($details['analysis'], 0, 50) as $index => $event): if (!is_array($event)) continue; ?>
                            <tr>
                                <td><?php echo e($index + 1); ?></td>
                                <td><?php echo e(activity_display_value($event['expectedMidi'] ?? null)); ?></td>
                                <td><?php echo e(activity_display_value($event['pressedMidi'] ?? null)); ?></td>
                                <td><?php echo e(isset($event['timingDeltaMs']) && is_numeric($event['timingDeltaMs']) ? $event['timingDeltaMs'].'ms' : '—'); ?></td>
                                <td><?php echo !empty($event['correct']) ? 'Correct' : 'Wrong'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <p class="activity-actions">
            <a class="text-button" href="<?php echo e(url_path($backRoute)); ?>"><?php echo e($backLabel); ?></a>
            <?php if ($activity['shortcut_url'] && $ownerId === (int)$viewer['user_id']): ?><a class="text-button" href="<?php echo e(url_path($activity['shortcut_url'])); ?>">Open Mode</a><?php endif; ?>
        </p>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
