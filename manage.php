<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/monthly-commission.php';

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
$nextClass = null;
$nextLive = false;
$nextTarget = 0;
$now = date('Y-m-d H:i:s');
$dashboardError = null;
$money = static fn($amount) => 'RM ' . number_format((float) $amount, 2);

// Deep links include every month represented in the actionable count.
function manage_tx_link(string $field,string $status,array $months): string {
    $months=array_values(array_unique(array_filter($months,static fn($m)=>is_string($m)&&preg_match('/^[0-9]{4}-[0-9]{2}$/D',$m))));
    rsort($months);
    if(!$months)$months=[date('Y-m')];
    return 'transactions.php?'.http_build_query([$field=>$status,'year'=>substr($months[0],0,4),'months'=>$months,'multi_months'=>count($months)>1?'1':'']);
}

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
            // Show the live lesson first, otherwise the earliest future start,
            // independent of the currently selected timetable month.
            $nextWhere=["l.status='SCHEDULED'","TIMESTAMP(l.lesson_date,l.end_time)>?"];
            $nextParams=[$now];
            if($role==='TEACHER'){$nextWhere[]='l.teacher_id=?';$nextParams[]=(int)$user['user_id'];}
            elseif($role==='STUDENT'){$nextWhere[]='EXISTS (SELECT 1 FROM lesson_enrollments own WHERE own.lesson_id=l.lesson_id AND own.student_id=?)';$nextParams[]=(int)$user['user_id'];}
            $q=$db->prepare("SELECT l.lesson_id,l.title,c.course_name,l.lesson_date,l.start_time,l.end_time,u.username AS teacher_name,
                (SELECT COUNT(*) FROM lesson_enrollments e WHERE e.lesson_id=l.lesson_id) AS students
                FROM lessons l LEFT JOIN courses c ON c.course_id=l.course_id LEFT JOIN users u ON u.user_id=l.teacher_id
                WHERE ".implode(' AND ',$nextWhere)."
                ORDER BY CASE WHEN TIMESTAMP(l.lesson_date,l.start_time)<=? THEN 0 ELSE 1 END,
                CASE WHEN TIMESTAMP(l.lesson_date,l.start_time)<=? THEN TIMESTAMP(l.lesson_date,l.end_time) ELSE TIMESTAMP(l.lesson_date,l.start_time) END,l.lesson_id LIMIT 1");
            $q->execute(array_merge($nextParams,[$now,$now]));
            $nextClass=$q->fetch(PDO::FETCH_ASSOC)?:null;
            if($nextClass){
                $nextLive=strtotime($nextClass['lesson_date'].' '.$nextClass['start_time'])<=time();
                $nextTarget=(int)strtotime($nextClass['lesson_date'].' '.$nextClass[$nextLive?'end_time':'start_time']);
            }

        }

        if ($role === 'ADMIN') {
            $feeGroups=['PENDING'=>['count'=>0,'months'=>[],'amount'=>0.0],'UNPAID'=>['count'=>0,'months'=>[],'amount'=>0.0]];
            foreach($db->query("SELECT month,status,COUNT(*) AS records,SUM(amount) AS amount FROM monthly_fees WHERE status IN ('UNPAID','PENDING') GROUP BY month,status")->fetchAll(PDO::FETCH_ASSOC) as $r){
                $state=$r['status'];$feeGroups[$state]['count']+=(int)$r['records'];$feeGroups[$state]['amount']+=(float)$r['amount'];$feeGroups[$state]['months'][]=$r['month'];
            }
            $commissionGroups=[];
            $q=$db->query("SELECT l.lesson_id,l.teacher_id,l.recurrence_group,LEFT(l.lesson_date,7) AS month,l.commission_status,l.commission_proof_path,l.commission_type,l.commission_value,
                EXISTS(SELECT 1 FROM lesson_enrollments e WHERE e.lesson_id=l.lesson_id) AS billed
                FROM lessons l WHERE l.teacher_id IS NOT NULL ORDER BY l.lesson_id");
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
                $key=$r['month'].'|'.(int)$r['teacher_id'].'|'.($r['recurrence_group']?'G'.$r['recurrence_group']:'L'.$r['lesson_id']);
                $commissionGroups[$key][]=$r;
            }
            // Allocate the monthly fee once across the lessons it covers, as on Transactions.
            $bases=[];$feeRows=[];
            $q=$db->query("SELECT l.lesson_id,mf.fee_id,mf.amount FROM lessons l
                JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
                JOIN monthly_fees mf ON mf.student_id=e.student_id AND mf.month=LEFT(l.lesson_date,7)
                AND COALESCE(mf.recurrence_group,'')=COALESCE(l.recurrence_group,'')");
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
                $feeRows[(int)$r['fee_id']]['amount']=(float)$r['amount'];
                $feeRows[(int)$r['fee_id']]['lessons'][(int)$r['lesson_id']]=true;
            }
            foreach($feeRows as $fee){
                $part=max(0,$fee['amount'])/max(1,count($fee['lessons']));
                foreach($fee['lessons'] as $lessonId=>$unused)$bases[$lessonId]=($bases[$lessonId]??0)+$part;
            }
            $comm=['UNPAID'=>['count'=>0,'months'=>[],'amount'=>0.0],'PENDING'=>['count'=>0,'months'=>[],'amount'=>0.0],'MIXED'=>['count'=>0,'months'=>[],'amount'=>0.0]];
            foreach($commissionGroups as $group){
                if(!array_filter($group,static fn($r)=>!empty($r['billed'])))continue;
                $state=monthly_commission_state($group)['state'];
                if(!isset($comm[$state]))continue;
                $amount=0.0;$percentBases=[];
                foreach($group as $lesson){
                    $basis=$bases[(int)$lesson['lesson_id']]??0.0;
                    if($basis<=0)continue;
                    [$type,$value]=$lessonsManager->resolveCommission((int)$lesson['teacher_id'],$lesson['commission_type'],$lesson['commission_value'],$basis);
                    if($type==='PERCENT'){
                        $rate=number_format((float)$value,2,'.','');
                        $percentBases[$rate]=($percentBases[$rate]??0)+$basis;
                    }else $amount+=$lessonsManager->commissionPayout($type,(float)$value,$basis);
                }
                foreach($percentBases as $rate=>$basis)$amount+=$lessonsManager->commissionPayout('PERCENT',(float)$rate,$basis);
                $comm[$state]['count']++;$comm[$state]['months'][]=$group[0]['month'];$comm[$state]['amount']+=$amount;
            }
            $stats=[
                ['label'=>'Unpaid student fees','value'=>$money($feeGroups['UNPAID']['amount']),'hint'=>$feeGroups['UNPAID']['count'].' unpaid monthly fee records','icon'=>'wallet','href'=>manage_tx_link('payment','UNPAID',$feeGroups['UNPAID']['months']),'section'=>'Student fees'],
                ['label'=>'Fee approvals','value'=>$feeGroups['PENDING']['count'],'hint'=>$money($feeGroups['PENDING']['amount']).' awaiting your review','icon'=>'check','href'=>manage_tx_link('payment','PENDING',$feeGroups['PENDING']['months']),'section'=>'Student fees'],
                ['label'=>'Unpaid teacher commissions','value'=>$money($comm['UNPAID']['amount']),'hint'=>$comm['UNPAID']['count'].' unpaid monthly commissions','icon'=>'wallet','href'=>manage_tx_link('commission','UNPAID',$comm['UNPAID']['months']),'section'=>'Teacher commissions'],
                ['label'=>'Commission approvals','value'=>$comm['PENDING']['count'],'hint'=>$money($comm['PENDING']['amount']).' awaiting teacher approval','icon'=>'clock','href'=>manage_tx_link('commission','PENDING',$comm['PENDING']['months']),'section'=>'Teacher commissions'],
            ];
            if($comm['MIXED']['count'])$stats[]=['label'=>'Commission review required','value'=>$comm['MIXED']['count'],'hint'=>'Conflicting legacy records','section'=>'Teacher commissions','icon'=>'history','href'=>manage_tx_link('commission','MIXED',$comm['MIXED']['months'])];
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
            $stmt=$db->prepare("SELECT month,status,COUNT(*) AS records,COALESCE(SUM(amount),0) AS amount FROM monthly_fees WHERE student_id=? AND status IN ('UNPAID','PENDING') GROUP BY month,status");
            $stmt->execute([$id]);
            $fees=['UNPAID'=>['count'=>0,'amount'=>0.0,'months'=>[]],'PENDING'=>['count'=>0,'amount'=>0.0,'months'=>[]]];
            foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $r){
                $state=$r['status'];$fees[$state]['count']+=(int)$r['records'];$fees[$state]['amount']+=(float)$r['amount'];$fees[$state]['months'][]=$r['month'];
            }
            $stats=[
                ['label'=>'Registered classes','value'=>count($registered),'hint'=>'Current and future class registrations','icon'=>'book','href'=>'schedule.php'],
                ['label'=>'Unpaid fees','value'=>$money($fees['UNPAID']['amount']),'hint'=>$fees['UNPAID']['count'].' payment records need proof','icon'=>'wallet','href'=>manage_tx_link('payment','UNPAID',$fees['UNPAID']['months'])],
                ['label'=>'Awaiting approval','value'=>$fees['PENDING']['count'],'hint'=>$money($fees['PENDING']['amount']).' submitted for review','icon'=>'clock','href'=>manage_tx_link('payment','PENDING',$fees['PENDING']['months'])],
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

    <?php $statGroups=$role==='ADMIN'?['Student fees'=>array_values(array_filter($stats,static fn($s)=>($s['section']??'')==='Student fees')),'Teacher commissions'=>array_values(array_filter($stats,static fn($s)=>($s['section']??'')==='Teacher commissions'))]:[''=>$stats]; ?>
    <div class="<?= $role==='ADMIN'?'manage-finance-groups':'' ?>">
    <?php foreach($statGroups as $section=>$group): if(!$group)continue; ?>
    <section class="manage-stat-section">
    <?php if($section!==''): ?><h2 class="manage-finance-title"><?= e($section) ?></h2><?php endif; ?>
    <div class="workspace-stat-grid manage-stat-grid" data-count="<?= count($group) ?>">
        <?php foreach ($group as $stat): ?>
            <?php $actionable=!empty($stat['href']); ?>
            <?php if($actionable): ?><a class="workspace-stat-card manage-action-card" href="<?= e(url_path($stat['href'])) ?>"><?php else: ?><article class="workspace-stat-card"><?php endif; ?>
                <span class="manage-stat-label"><?= e($stat['label']) ?><?php if(!empty($stat['icon'])): ?> <?= psm_icon($stat['icon']) ?><?php endif; ?></span>
                <strong><?= e($stat['value']) ?></strong>
                <small><?= e($stat['hint']) ?></small>
                <?php if($actionable): ?><span class="manage-action-link">View <?= psm_icon('external') ?></span><?php endif; ?>
            <?php if($actionable): ?></a><?php else: ?></article><?php endif; ?>
        <?php endforeach; ?>
    </div>
    </section>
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

        <div class="manage-side-stack">
        <section class="workspace-panel manage-next-class">
            <div class="workspace-panel-heading">
                <div><p class="eyebrow"><?= $nextLive?'HAPPENING NOW':'COMING UP NEXT' ?></p><h2><?= $nextLive?'Current class':'Next class' ?></h2></div>
                <?= psm_icon('calendar') ?>
            </div>
            <?php if($nextClass): ?>
                <div class="manage-next-body">
                    <span class="workspace-date"><strong><?= e(date('d',strtotime($nextClass['lesson_date']))) ?></strong><small><?= e(date('M',strtotime($nextClass['lesson_date']))) ?></small></span>
                    <div class="workspace-list-main"><strong><?= e($nextClass['course_name']?:($nextClass['title']?:'Piano class')) ?></strong>
                        <small><?= e(date('D, j M Y',strtotime($nextClass['lesson_date']))) ?> · <?= e(date('g:i A',strtotime($nextClass['start_time']))) ?>–<?= e(date('g:i A',strtotime($nextClass['end_time']))) ?></small>
                        <?php if($role!=='TEACHER'): ?><small>Teacher: <?= e($nextClass['teacher_name']?:'Unassigned') ?></small><?php endif; ?>
                        <?php if($role!=='STUDENT'): ?><small><?= (int)$nextClass['students'] ?> enrolled student(s)</small><?php endif; ?>
                    </div>
                </div>
                <div class="manage-next-footer">
                    <div class="manage-countdown" data-target="<?= $nextTarget ?>" data-live="<?= $nextLive?'1':'0' ?>"><small><?= $nextLive?'Time remaining':'Starts in' ?></small><strong>Calculating…</strong></div>
                    <a class="btn secondary" href="<?= e(url_path('schedule.php?'.http_build_query(['month'=>substr($nextClass['lesson_date'],0,7),'week'=>$nextClass['lesson_date'],'lesson_id'=>(int)$nextClass['lesson_id']]))) ?>">Open class <?= psm_icon('external') ?></a>
                </div>
            <?php else: ?><div class="workspace-empty"><strong>No upcoming class</strong><p>Your next scheduled class will appear here.</p></div><?php endif; ?>
        </section>
        <section class="workspace-panel">
            <div class="workspace-panel-heading"><div><p class="eyebrow">QUICK ACCESS</p><h2>Management tools</h2></div></div>
            <div class="workspace-shortcuts">
                <a href="<?= e(url_path('schedule.php')) ?>"><span><?= psm_icon('calendar') ?></span><strong>Schedule</strong><small>Classes and timetable</small></a>
                <a href="<?= e(url_path('transactions.php')) ?>"><span><?= psm_icon('wallet') ?></span><strong>Transactions</strong><small>Fees and commissions</small></a>
                <?php if ($role === 'ADMIN'): ?>
                    <a href="<?= e(url_path('course-requests.php')) ?>"><span><?= psm_icon('book') ?></span><strong>Course requests</strong><small>Review student requests</small></a>
                    <a href="<?= e(url_path('teacher-availability.php')) ?>"><span><?= psm_icon('users') ?></span><strong>Teacher availability</strong><small>Teaching permissions and hours</small></a>
                    <a href="<?= e(url_path('courses.php')) ?>"><span><?= psm_icon('music') ?></span><strong>Courses</strong><small>Course presets and fees</small></a>
                    <a href="<?= e(url_path('admin/users.php')) ?>"><span><?= psm_icon('users') ?></span><strong>Users</strong><small>Accounts and permissions</small></a>
                <?php elseif ($role === 'TEACHER'): ?>
                    <a href="<?= e(url_path('teacher-availability.php')) ?>"><span><?= psm_icon('calendar') ?></span><strong>My availability</strong><small>Weekly hours and courses I teach</small></a>
                <?php endif; ?>
                <a href="<?= e(url_path('account.php')) ?>"><span><?= psm_icon('user') ?></span><strong>My account</strong><small>Profile and activity</small></a>
            </div>
        </section>
        </div>
    </div>
</section>
<script>
(() => {
    const clock=document.querySelector('.manage-countdown');
    if(!clock)return;
    const value=clock.querySelector('strong'), target=Number(clock.dataset.target)*1000;
    let interval;
    const tick=()=>{
        const remaining=Math.max(0,Math.ceil((target-Date.now())/1000));
        const d=Math.floor(remaining/86400),h=Math.floor(remaining%86400/3600),m=Math.floor(remaining%3600/60),s=remaining%60;
        value.textContent=remaining===0?(clock.dataset.live==='1'?'Class ended':'Starting now'):(d?d+'d ':'')+[h,m,s].map(n=>String(n).padStart(2,'0')).join(':');
        if(!remaining&&interval)clearInterval(interval);
    };
    interval=setInterval(tick,1000);tick();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
