<?php
require_once __DIR__ . '/includes/config.php';

$user = current_user();
if (!$user) {
    redirect_to('account.php?mode=login');
}
$role = normalize_role($user['role'] ?? 'GUEST');
if (!in_array($role, ['ADMIN', 'TEACHER', 'STUDENT'], true)) {
    redirect_to('account.php');
}

$db = is_database_connected() ? db() : null;
$stats = [];
$registered = [];
$dashboardError = null;
$money = static fn($amount) => 'RM ' . number_format((float) $amount, 2);

if ($db) {
    try {
        if ($lessonsManager) {
            $lessonsManager->autoCompletePast();
            $where=["l.lesson_date>=?","l.status<>'CANCELLED'"];
            $params=[date('Y-m-01')];
            if($role==='TEACHER'){$where[]='l.teacher_id=?';$params[]=(int)$user['user_id'];}
            elseif($role==='STUDENT'){$where[]='EXISTS (SELECT 1 FROM lesson_enrollments own WHERE own.lesson_id=l.lesson_id AND own.student_id=?)';$params[]=(int)$user['user_id'];}
            $q=$db->prepare("SELECT l.lesson_id,l.recurrence_group,l.course_id,l.title,c.course_name,l.teacher_id,u.username AS teacher_name,
                l.lesson_date,l.start_time,l.end_time,(SELECT COUNT(*) FROM lesson_enrollments e WHERE e.lesson_id=l.lesson_id) AS students
                FROM lessons l LEFT JOIN courses c ON c.course_id=l.course_id LEFT JOIN users u ON u.user_id=l.teacher_id
                WHERE ".implode(' AND ',$where)." ORDER BY l.lesson_date DESC,l.lesson_id DESC");
            $q->execute($params);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $lesson){
                $key=($lesson['recurrence_group']?'G'.$lesson['recurrence_group']:'L'.$lesson['lesson_id']).'|'.(int)$lesson['teacher_id'];
                // Use the earliest current/future occurrence of each class for the schedule link.
                $registered[$key]=$lesson;
            }
            uasort($registered,static fn($a,$b)=>strcasecmp($a['course_name']?:$a['title'],$b['course_name']?:$b['title']));

        }

        if ($role === 'ADMIN') {
            $stats = [
                ['label' => 'Total users', 'value' => (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'hint' => 'All registered accounts'],
                ['label' => 'Active courses', 'value' => (int) $db->query('SELECT COUNT(*) FROM courses WHERE is_active = 1')->fetchColumn(), 'hint' => 'Available course presets'],
                ['label' => 'Today’s classes', 'value' => (int) $db->query("SELECT COUNT(*) FROM lessons WHERE lesson_date = CURDATE() AND status = 'SCHEDULED'")->fetchColumn(), 'hint' => 'Scheduled for today'],
            ];
            $pending = $db->query("SELECT COUNT(*) FROM monthly_fees WHERE UPPER(status) = 'PENDING'")->fetchColumn();
            $stats[] = ['label' => 'Pending fee proofs', 'value' => (int) $pending, 'hint' => 'Monthly payments awaiting review'];
        } elseif ($role === 'TEACHER') {
            $id = (int) $user['user_id'];
            $stmt = $db->prepare("SELECT COUNT(DISTINCT e.student_id) FROM lesson_enrollments e INNER JOIN lessons l ON l.lesson_id=e.lesson_id WHERE l.teacher_id=?");
            $stmt->execute([$id]);
            $students = (int) $stmt->fetchColumn();

            $commissionTotal = 0.0;
            $commissionPendingGroups = [];
            if ($lessonsManager) {
                $stmt = $db->prepare("SELECT l.lesson_id,l.lesson_date,l.recurrence_group,l.commission_type,l.commission_value,l.commission_status,COALESCE(SUM(e.fee_amount),0) AS fees FROM lessons l LEFT JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE l.teacher_id=? GROUP BY l.lesson_id,l.commission_type,l.commission_value,l.commission_status");
                $stmt->execute([$id]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    [$type, $value] = $lessonsManager->resolveCommission($id, $row['commission_type'] ?? null, $row['commission_value'] ?? null);
                    $commissionTotal += $lessonsManager->commissionPayout($type, (float) $value, (float) $row['fees']);
                    if (strtoupper((string) ($row['commission_status'] ?? '')) !== 'PAID') $commissionPendingGroups[substr($row['lesson_date'],0,7).'|'.($row['recurrence_group']?'G'.$row['recurrence_group']:'L'.$row['lesson_id'])]=true;
                }
            }
            $stats = [
                ['label' => 'My students', 'value' => $students, 'hint' => 'Students across your classes'],
                ['label' => 'Assigned classes', 'value' => count($registered), 'hint' => 'Current and future class registrations'],
                ['label' => 'Commission earned', 'value' => $money($commissionTotal), 'hint' => 'Calculated from your lessons'],
                ['label' => 'Commission awaiting payment', 'value' => count($commissionPendingGroups), 'hint' => 'Monthly class commissions not completed'],
            ];
        } else {
            $id = (int) $user['user_id'];
            $stmt = $db->prepare("SELECT COUNT(DISTINCT CASE WHEN c.course_id IS NOT NULL THEN CONCAT('C', c.course_id) ELSE CONCAT('T', l.title) END) FROM lesson_enrollments e INNER JOIN lessons l ON l.lesson_id=e.lesson_id LEFT JOIN courses c ON c.course_id=l.course_id WHERE e.student_id=?");
            $stmt->execute([$id]);
            $enrolled = (int) $stmt->fetchColumn();
            $stmt = $db->prepare("SELECT COUNT(*),COALESCE(SUM(amount),0) FROM monthly_fees WHERE student_id=? AND UPPER(status)<>'PAID'");
            $stmt->execute([$id]);
            [$feeCount, $feeTotal] = $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
            $stats = [
                ['label' => 'Enrolled courses', 'value' => $enrolled, 'hint' => 'Courses linked to your classes'],
                ['label' => 'Registered classes', 'value' => count($registered), 'hint' => 'Current and future class registrations'],
                ['label' => 'Outstanding fees', 'value' => $money($feeTotal), 'hint' => (int) $feeCount . ' monthly fee record(s) unpaid or pending'],
            ];
        }
    } catch (Throwable $e) {
        $dashboardError = 'Some dashboard information could not be loaded. Check that the latest PSM database migrations are installed.';
    }
}

$pageTitle = 'Manage';
include __DIR__ . '/includes/header.php';
?>
<section class="workspace-page">
    <div class="workspace-heading">
        <div>
            <p class="eyebrow">MANAGE WORKSPACE</p>
            <h1>Good day, <?= e($user['username'] ?? 'there') ?>.</h1>
            <p>Your <?= e(strtolower($role)) ?> overview, important numbers and registered classes in one place.</p>
        </div>
        <a class="btn primary-btn" href="<?= e(url_path('schedule.php')) ?>">Open schedule</a>
    </div>

    <?php if ($dashboardError): ?><div class="alert error"><?= e($dashboardError) ?></div><?php endif; ?>

    <div class="workspace-stat-grid">
        <?php foreach ($stats as $stat): ?>
            <article class="workspace-stat-card">
                <span><?= e($stat['label']) ?></span>
                <strong><?= e($stat['value']) ?></strong>
                <small><?= e($stat['hint']) ?></small>
            </article>
        <?php endforeach; ?>
    </div>

    <div class="workspace-content-grid">
        <section class="workspace-panel">
            <div class="workspace-panel-heading">
                <div><p class="eyebrow">CLASS REGISTRATIONS</p><h2><?= $role==='TEACHER'?'Classes I teach':($role==='STUDENT'?'My registered classes':'Registered classes') ?></h2></div>
                <a class="text-button secondary" href="<?= e(url_path('schedule.php')) ?>">View all</a>
            </div>
            <?php if (!$registered): ?>
                <div class="workspace-empty"><strong>No registered classes</strong><p>Current and future class registrations will appear here.</p></div>
            <?php else: ?>
                <div class="workspace-list">
                    <?php foreach ($registered as $lesson): ?>
                        <a class="workspace-list-item" href="<?= e(url_path('schedule.php?month='.substr($lesson['lesson_date'],0,7))) ?>">
                            <span class="workspace-date"><?= psm_icon('book') ?></span>
                            <span class="workspace-list-main">
                                <strong><?= e($lesson['course_name']?:($lesson['title']?:'Piano class')) ?></strong>
                                <small><?= e(date('l',strtotime($lesson['lesson_date']))) ?> · <?= e(substr((string)$lesson['start_time'],0,5)) ?>–<?= e(substr((string)$lesson['end_time'],0,5)) ?></small>
                                <small><?= $role==='TEACHER'?((int)$lesson['students'].' enrolled student(s)'):('Teacher: '.e($lesson['teacher_name']?:'Unassigned')) ?><?= $lesson['recurrence_group']?' · Recurring':' · One-off' ?></small>
                            </span>
                            <span class="workspace-list-arrow">›</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="workspace-panel">
            <div class="workspace-panel-heading"><div><p class="eyebrow">QUICK ACCESS</p><h2>Management tools</h2></div></div>
            <div class="workspace-shortcuts">
                <a href="<?= e(url_path('schedule.php')) ?>"><span><?= psm_icon('calendar') ?></span><strong>Schedule</strong><small>Classes and timetable</small></a>
                <a href="<?= e(url_path('transactions.php')) ?>"><span><?= psm_icon('wallet') ?></span><strong>Transactions</strong><small>Fees and commissions</small></a>
                <?php if ($role === 'ADMIN'): ?>
                    <a href="<?= e(url_path('courses.php')) ?>"><span><?= psm_icon('music') ?></span><strong>Courses</strong><small>Course presets and fees</small></a>
                    <a href="<?= e(url_path('admin/users.php')) ?>"><span><?= psm_icon('users') ?></span><strong>Users</strong><small>Accounts and permissions</small></a>
                <?php endif; ?>
                <a href="<?= e(url_path('account.php')) ?>"><span><?= psm_icon('user') ?></span><strong>My account</strong><small>Profile and activity</small></a>
            </div>
        </section>
    </div>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>
