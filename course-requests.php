<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/TeacherEligibility.php';
$user=current_user();
if(!$user||normalize_role($user['role']??'')!=='ADMIN')redirect_to('account.php?mode=login');
$db=db();$error='';$message=flash_get('course_requests_success');
$csrf='course_requests_admin_token';if(empty($_SESSION[$csrf]))$_SESSION[$csrf]=bin2hex(random_bytes(32));
$filters=['open'=>'Awaiting review','scheduled'=>'Scheduled','closed'=>'Closed / rejected','all'=>'All'];
$filter=is_string($_GET['status']??null)?$_GET['status']:'open';if(!isset($filters[$filter]))$filter='open';
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!hash_equals($_SESSION[$csrf],(string)($_POST['csrf_token']??'')))throw new RuntimeException('Form session expired. Refresh and try again.');
        $id=(int)($_POST['request_id']??0);$action=$_POST['action']??'';
        $note=trim((string)($_POST['admin_note']??''));
        if(mb_strlen($note)>3000)throw new RuntimeException('Admin note is too long.');
        $db->beginTransaction();
        $q=$db->prepare('SELECT status,scheduled_lesson_id FROM course_requests WHERE request_id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new RuntimeException('Request not found.');
        $status=$row['status'];
        if($action!=='note'){
            if(!empty($row['scheduled_lesson_id'])||$status==='SCHEDULED')throw new RuntimeException('Manage an existing class through Schedule.');
            $allowed=['contact'=>'CONTACTED','reject'=>'REJECTED','close'=>'CLOSED','reopen'=>'PENDING'];
            if(!isset($allowed[$action]))throw new RuntimeException('Invalid review action.');
            if($action==='reopen'&&!in_array($status,['REJECTED','CLOSED'],true))throw new RuntimeException('Only closed requests may be reopened.');
            if($action!=='reopen'&&!in_array($status,['PENDING','CONTACTED','APPROVED'],true))throw new RuntimeException('Reopen this request first.');
            $status=$allowed[$action];
        }
        $q=$db->prepare('UPDATE course_requests SET status=?,admin_note=?,reviewed_by=?,reviewed_at=NOW() WHERE request_id=?');
        $q->execute([$status,$note?:null,(int)$user['user_id'],$id]);$db->commit();
        flash_set('course_requests_success','Request updated.');redirect_to('course-requests.php?status='.$filter);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Unable to update request.':$e->getMessage();}
}
$requests=[];$counts=array_fill_keys(array_keys($filters),0);$tableReady=true;$permissionsReady=TeacherEligibility::permissionReady($db);
try{
    $rows=$db->query("SELECT r.*,u.username AS teacher_username,l.lesson_date AS scheduled_date,c.is_active AS course_active FROM course_requests r LEFT JOIN users u ON u.user_id=r.assigned_teacher_id LEFT JOIN lessons l ON l.lesson_id=r.scheduled_lesson_id LEFT JOIN courses c ON c.course_id=r.course_id ORDER BY r.created_at DESC,r.request_id DESC")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r){
        $group=!empty($r['scheduled_lesson_id'])||$r['status']==='SCHEDULED'?'scheduled':(in_array($r['status'],['REJECTED','CLOSED'],true)?'closed':'open');
        $counts[$group]++;$counts['all']++;
        if($filter==='all'||$filter===$group)$requests[]=$r;
    }
}catch(Throwable $e){$tableReady=false;}
$pageTitle='Course Requests';include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/courses.css').'?v='.filemtime(__DIR__.'/assets/css/courses.css')) ?>">
<section class="courses-page course-requests-page">
    <div class="courses-heading"><div><p class="courses-eyebrow">STUDENT ENROLMENT</p><h1>Course requests</h1><p>Review student preferences, find qualified and available teachers, and approve requests into the timetable.</p></div><a class="course-secondary-btn" href="<?= e(url_path('teacher-availability.php')) ?>">Teacher availability</a></div>
    <?php if($message): ?><div class="courses-alert success"><?= e($message) ?></div><?php endif; ?>
    <?php if($error): ?><div class="courses-alert error"><?= e($error) ?></div><?php endif; ?>
    <?php if(!$permissionsReady): ?><div class="courses-alert error">Run <code>database/teacher_course_permissions.sql</code> before approving course requests.</div><?php endif; ?>
    <nav class="courses-tabs" aria-label="Request status"><?php foreach($filters as $key=>$label): ?><a class="<?= $filter===$key?'active':'' ?>" href="<?= e(url_path('course-requests.php?status='.$key)) ?>"><?= e($label) ?> <span><?= $counts[$key] ?></span></a><?php endforeach; ?></nav>
    <?php if(!$tableReady): ?><div class="courses-alert error">Course requests are unavailable. Verify database/course_requests.sql is installed.</div>
    <?php elseif(!$requests): ?><div class="course-request-empty"><strong>No requests in this view</strong><p>Requests from the Discover course catalogue appear here.</p></div>
    <?php else: ?><div class="course-request-admin-list">
        <?php foreach($requests as $r): $scheduled=!empty($r['scheduled_lesson_id'])||$r['status']==='SCHEDULED';$open=!$scheduled&&in_array($r['status'],['PENDING','CONTACTED','APPROVED'],true); ?>
        <article class="course-request-admin-card">
            <div class="course-request-admin-top"><div><span class="request-reference">REQUEST #<?= (int)$r['request_id'] ?> · <?= e(date('d M Y, g:i a',strtotime($r['created_at']))) ?></span><h3><?= e($r['full_name']) ?></h3><p><?= e($r['course_name']) ?></p></div><span class="request-status-badge <?= e(strtolower($r['status'])) ?>"><?= e($scheduled?'Scheduled':ucfirst(strtolower($r['status']))) ?></span></div>
            <div class="course-request-admin-details">
                <div><small>Contact</small><a href="mailto:<?= e($r['email']) ?>"><?= e($r['email']) ?></a><a href="tel:<?= e($r['phone']) ?>"><?= e($r['phone']) ?></a></div>
                <div><small>Student age</small><strong><?= e($r['student_age']?:'Not provided') ?></strong></div>
                <div><small>Preferred days</small><strong><?= e($r['preferred_days']) ?></strong></div>
                <div><small>Lesson duration</small><strong><?= e($r['lesson_duration']?:'Not specified') ?></strong></div>
                <div><small>Preferred time</small><strong><?= e(substr($r['preferred_time_start'],0,5)) ?>–<?= e(substr($r['preferred_time_end'],0,5)) ?></strong></div>
                <div><small>Preferred start</small><strong><?= e($r['preferred_start_date']?:'Flexible') ?></strong></div>
            </div>
            <?php if($r['notes']): ?><div class="course-request-admin-note"><small>Student message</small><p><?= nl2br(e($r['notes'])) ?></p></div><?php endif; ?>
            <?php if($scheduled): ?><div class="teacher-form-actions"><span class="course-request-scheduled">Teacher: <?= e($r['teacher_username']??'Unassigned') ?></span><?php if($r['scheduled_lesson_id']): ?><a class="course-secondary-btn" href="<?= e(url_path('schedule.php?'.http_build_query(['lesson_id'=>(int)$r['scheduled_lesson_id'],'month'=>substr((string)$r['scheduled_date'],0,7),'week'=>$r['scheduled_date']]))) ?>">Open scheduled class</a><?php endif; ?></div>
            <?php elseif($open&&$r['student_id']&&(int)$r['course_active']===1&&$permissionsReady): ?><div class="teacher-form-actions"><a class="course-primary-btn" href="<?= e(url_path('course-request-schedule.php?request_id='.(int)$r['request_id'])) ?>">Review and find teacher</a></div>
            <?php elseif($open): ?><p class="course-muted">Cannot schedule until this request has a linked student, active course and installed permission migration.</p><?php endif; ?>
            <details class="request-followup"><summary>Admin notes and follow-up</summary>
            <form method="post"><input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
                <label class="request-field">Admin note<textarea name="admin_note" rows="2" maxlength="3000"><?= e($r['admin_note']??'') ?></textarea></label>
                <div class="teacher-form-actions"><button class="course-secondary-btn" name="action" value="note">Save note</button>
                <?php if($open): ?><button class="course-secondary-btn" name="action" value="contact">Mark contacted</button><button class="course-secondary-btn" name="action" value="reject">Reject request</button><button class="course-secondary-btn" name="action" value="close">Close request</button>
                <?php elseif(!$scheduled): ?><button class="course-secondary-btn" name="action" value="reopen">Reopen request</button><?php endif; ?></div>
            </form></details>
        </article>
        <?php endforeach; ?>
    </div><?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
