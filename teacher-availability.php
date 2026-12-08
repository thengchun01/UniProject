<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/TeacherEligibility.php';
$user=current_user();$role=normalize_role($user['role']??'GUEST');
if(!$user||!in_array($role,['ADMIN','TEACHER'],true))redirect_to('account.php?mode=login');
$db=db();$admin=$role==='ADMIN';$uid=(int)$user['user_id'];
$teachers=$admin?$db->query("SELECT user_id,username,email FROM users WHERE role='TEACHER' ORDER BY username,user_id")->fetchAll(PDO::FETCH_ASSOC):[$user];
$teacherIds=array_map('intval',array_column($teachers,'user_id'));
$teacherId=$admin?(int)($_GET['teacher_id']??$teacherIds[0]??0):$uid;
if(!in_array($teacherId,$teacherIds,true))$teacherId=$teacherIds[0]??0;
$ready=TeacherEligibility::permissionReady($db);
$csrf='teacher_availability_token';if(empty($_SESSION[$csrf]))$_SESSION[$csrf]=bin2hex(random_bytes(32));
$error='';$message=flash_get('teacher_availability_success');
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!hash_equals($_SESSION[$csrf],(string)($_POST['csrf_token']??'')))throw new RuntimeException('Form session expired. Refresh and try again.');
        $target=$admin?(int)($_POST['teacher_id']??0):$uid;
        if(!in_array($target,$teacherIds,true))throw new RuntimeException('Invalid teacher.');
        $teacherId=$target;$action=$_POST['action']??'';
        $db->beginTransaction();
        $q=$db->prepare("SELECT user_id FROM users WHERE user_id=? AND role='TEACHER' FOR UPDATE");
        $q->execute([$target]);if(!$q->fetchColumn())throw new RuntimeException('Teacher account is no longer valid.');
        if($action==='availability'){
            if(!$lessonsManager)throw new RuntimeException('Scheduling module unavailable.');
            $slots=[];
            $days=$_POST['dow']??[];$starts=$_POST['start']??[];$ends=$_POST['end']??[];
            if(!is_array($days)||!is_array($starts)||!is_array($ends)||count($days)!==count($starts)||count($days)!==count($ends))throw new RuntimeException('Invalid availability form.');
            foreach($days as $i=>$day)$slots[]=['dow'=>$day,'start'=>$starts[$i]??'','end'=>$ends[$i]??''];
            $slots=TeacherEligibility::normalizeAvailability($slots,$lessonsManager);
            $q=$db->prepare('SELECT settings_json FROM user_settings WHERE user_id=? FOR UPDATE');$q->execute([$target]);
            $doc=json_decode((string)$q->fetchColumn(),true);if(!is_array($doc))$doc=[];
            $doc['availability']=$slots;
            $q=$db->prepare('INSERT INTO user_settings(user_id,settings_json) VALUES (?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)');
            $q->execute([$target,json_encode($doc,JSON_THROW_ON_ERROR)]);$message='Weekly availability saved.';
        }else{
            if(!$ready)throw new RuntimeException('Run database/teacher_course_permissions.sql first.');
            $cid=(int)($_POST['course_id']??0);
            $q=$db->prepare('SELECT is_active FROM courses WHERE course_id=? FOR UPDATE');$q->execute([$cid]);$active=$q->fetchColumn();
            if($active===false)throw new RuntimeException('Course no longer exists.');
            $q=$db->prepare('SELECT status FROM course_teachers WHERE teacher_id=? AND course_id=? FOR UPDATE');$q->execute([$target,$cid]);$previous=$q->fetchColumn();
            if(!$admin){
                if($action!=='request'||(int)$active!==1||in_array($previous,['PENDING','APPROVED'],true))throw new RuntimeException('This course cannot be requested.');
                $q=$db->prepare("INSERT INTO course_teachers(course_id,teacher_id,status,requested_at) VALUES (?,?,'PENDING',NOW()) ON DUPLICATE KEY UPDATE status='PENDING',requested_at=NOW(),reviewed_by=NULL,reviewed_at=NULL");
                $q->execute([$cid,$target]);$message='Teaching course request submitted for admin review.';
            }else{
                $states=['assign'=>'APPROVED','approve'=>'APPROVED','reject'=>'REJECTED','revoke'=>'REVOKED'];
                if(!isset($states[$action]))throw new RuntimeException('Invalid permission action.');
                if(in_array($action,['assign','approve'],true)&&(int)$active!==1)throw new RuntimeException('Activate the course before authorizing it.');
                if(in_array($action,['approve','reject'],true)&&$previous!=='PENDING')throw new RuntimeException('This request is no longer pending.');
                if($action==='revoke'&&$previous!=='APPROVED')throw new RuntimeException('This course is not currently approved.');
                $q=$db->prepare('INSERT INTO course_teachers(course_id,teacher_id,status,reviewed_by,reviewed_at) VALUES (?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE status=VALUES(status),reviewed_by=VALUES(reviewed_by),reviewed_at=NOW()');
                $q->execute([$cid,$target,$states[$action],$uid]);$message='Teaching course permission updated.';
            }
        }
        $db->commit();flash_set('teacher_availability_success',$message);
        redirect_to('teacher-availability.php'.($admin?'?teacher_id='.$target:''));
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Unable to save the change.':$e->getMessage();}
}
$availability=$teacherId&&$lessonsManager?$lessonsManager->getTeacherAvailability($teacherId):[];
$permissions=[];$pending=[];
if($ready){
    $q=$db->prepare('SELECT c.course_id,c.course_name,c.is_active,ct.status,ct.requested_at FROM courses c LEFT JOIN course_teachers ct ON ct.course_id=c.course_id AND ct.teacher_id=? WHERE c.is_active=1 OR ct.status IS NOT NULL ORDER BY c.course_name');
    $q->execute([$teacherId]);$permissions=$q->fetchAll(PDO::FETCH_ASSOC);
    if($admin)$pending=$db->query("SELECT ct.teacher_id,ct.course_id,u.username,c.course_name FROM course_teachers ct JOIN users u ON u.user_id=ct.teacher_id AND u.role='TEACHER' JOIN courses c ON c.course_id=ct.course_id WHERE ct.status='PENDING' ORDER BY ct.requested_at,u.username")->fetchAll(PDO::FETCH_ASSOC);
}
$days=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday'];
$pageTitle=$admin?'Teacher Availability':'My Availability';include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/courses.css').'?v='.filemtime(__DIR__.'/assets/css/courses.css')) ?>">
<section class="courses-page teacher-availability-page">
    <div class="courses-heading"><div><p class="courses-eyebrow">TEACHING MANAGEMENT</p><h1><?= $admin?'Teacher availability':'My availability' ?></h1><p>Manage weekly working hours and approved teaching courses. New course requests require both a matching availability window and approved course permission.</p></div></div>
    <?php if($error): ?><div class="courses-alert error"><?= e($error) ?></div><?php endif; ?>
    <?php if($message): ?><div class="courses-alert success"><?= e($message) ?></div><?php endif; ?>
    <?php if(!$ready): ?><div class="courses-alert error">Run <code>database/teacher_course_permissions.sql</code> in phpMyAdmin to enable teaching course approval.</div><?php endif; ?>
    <?php if($admin&&$pending): ?>
    <section class="courses-panel"><div class="courses-panel-title"><div><h2>Teaching course requests</h2><p><?= count($pending) ?> awaiting approval</p></div></div>
        <div class="teacher-permission-list">
        <?php foreach($pending as $r): ?><form method="post" class="teacher-permission-row">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="teacher_id" value="<?= (int)$r['teacher_id'] ?>"><input type="hidden" name="course_id" value="<?= (int)$r['course_id'] ?>">
            <div><strong><?= e($r['username']) ?></strong><small><?= e($r['course_name']) ?></small></div>
            <a class="course-secondary-btn" href="<?= e(url_path('teacher-availability.php?teacher_id='.(int)$r['teacher_id'])) ?>">View teacher</a>
            <button class="course-primary-btn" name="action" value="approve">Approve</button><button class="course-secondary-btn" name="action" value="reject">Reject</button>
        </form><?php endforeach; ?></div>
    </section>
    <?php endif; ?>
    <?php if($admin): ?><section class="courses-panel"><form method="get" class="teacher-selector"><label class="request-field">Teacher<select name="teacher_id" onchange="this.form.submit()"><?php foreach($teachers as $t): ?><option value="<?= (int)$t['user_id'] ?>" <?= $teacherId===(int)$t['user_id']?'selected':'' ?>><?= e($t['username']) ?></option><?php endforeach; ?></select></label><button class="course-secondary-btn" type="submit">View teacher</button></form></section><?php endif; ?>
    <?php if(!$teacherId): ?><div class="courses-alert">No teacher accounts. Create one in Users first.</div><?php else: ?>
    <div class="teacher-management-grid">
        <section class="courses-panel"><div class="courses-panel-title"><div><h2>Weekly availability</h2><p>Monday–Friday 9am–10pm; Saturday 9am–6:30pm. Sunday closed.</p></div></div>
            <form method="post" id="teacher-availability-form"><input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="teacher_id" value="<?= $teacherId ?>"><input type="hidden" name="action" value="availability">
                <div class="teacher-week-summary"><?php foreach($days as $n=>$name): $windows=array_filter($availability,static fn($slot)=>(int)($slot['dow']??0)===$n); ?><div><strong><?= e(substr($name,0,3)) ?></strong><small><?= $windows?e(implode(', ',array_map(static fn($s)=>substr((string)$s['start'],0,5).'–'.substr((string)$s['end'],0,5),$windows))):'Unavailable' ?></small></div><?php endforeach; ?><div class="is-closed"><strong>Sun</strong><small>Closed</small></div></div>
                <div class="teacher-availability-rows" id="teacher-availability-rows">
                <?php foreach($availability as $slot): ?><div class="teacher-availability-row"><label>Day<select name="dow[]"><?php foreach($days as $n=>$name): ?><option value="<?= $n ?>" <?= (int)($slot['dow']??0)===$n?'selected':'' ?>><?= e($name) ?></option><?php endforeach; ?></select></label><label>From<input type="time" name="start[]" step="900" value="<?= e(substr((string)($slot['start']??''),0,5)) ?>" required></label><label>To<input type="time" name="end[]" step="900" value="<?= e(substr((string)($slot['end']??''),0,5)) ?>" required></label><button type="button" class="course-secondary-btn" data-remove-availability aria-label="Remove period">×</button></div><?php endforeach; ?>
                </div>
                <template id="teacher-availability-template"><div class="teacher-availability-row"><label>Day<select name="dow[]"><?php foreach($days as $n=>$name): ?><option value="<?= $n ?>"><?= e($name) ?></option><?php endforeach; ?></select></label><label>From<input type="time" name="start[]" step="900" value="09:00" required></label><label>To<input type="time" name="end[]" step="900" value="12:00" required></label><button type="button" class="course-secondary-btn" data-remove-availability aria-label="Remove period">×</button></div></template>
                <div class="teacher-form-actions"><button type="button" class="course-secondary-btn" id="teacher-add-period">＋ Add period</button><button class="course-primary-btn" type="submit">Save availability</button></div>
                <p class="course-muted">An empty availability list means no confirmed availability for new course requests. Changes do not cancel existing classes.</p>
            </form>
        </section>
        <section class="courses-panel"><div class="courses-panel-title"><div><h2><?= $admin?'Courses this teacher can teach':'Courses I can teach' ?></h2><p><?= $admin?'Assign courses directly or review teaching requests.':'Request permission to teach a course. Only approved courses can receive new student requests.' ?></p></div></div>
        <?php if($ready): ?><div class="teacher-permission-list">
            <?php foreach($permissions as $c): $state=$c['status']??'NOT ASSIGNED'; ?><form method="post" class="teacher-permission-row">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="teacher_id" value="<?= $teacherId ?>"><input type="hidden" name="course_id" value="<?= (int)$c['course_id'] ?>">
                <div><strong><?= e($c['course_name']) ?></strong><small><?= (int)$c['is_active']===1?'Active course':'Inactive course' ?></small></div>
                <span class="request-status-badge <?= e(strtolower(str_replace(' ','-',$state))) ?>"><?= e(ucwords(strtolower($state))) ?></span>
                <?php if($admin): ?>
                    <?php if($state==='PENDING'): ?><button class="course-primary-btn" name="action" value="approve" <?= (int)$c['is_active']!==1?'disabled':'' ?>>Approve</button><button class="course-secondary-btn" name="action" value="reject">Reject</button>
                    <?php elseif($state==='APPROVED'): ?><button class="course-secondary-btn" name="action" value="revoke">Revoke</button>
                    <?php elseif((int)$c['is_active']===1): ?><button class="course-primary-btn" name="action" value="assign">Assign</button><?php endif; ?>
                <?php elseif((int)$c['is_active']===1&&!in_array($state,['APPROVED','PENDING'],true)): ?><button class="course-secondary-btn" name="action" value="request">Request</button><?php endif; ?>
            </form><?php endforeach; ?>
            <?php if(!$permissions): ?><p class="course-muted">No courses available.</p><?php endif; ?>
        </div><?php endif; ?>
        </section>
    </div>
    <?php endif; ?>
</section>
<script>
(()=>{const rows=document.getElementById('teacher-availability-rows'),template=document.getElementById('teacher-availability-template');if(!rows||!template)return;
document.getElementById('teacher-add-period').addEventListener('click',()=>{if(rows.children.length<42)rows.append(template.content.cloneNode(true));});
rows.addEventListener('click',event=>{const button=event.target.closest('[data-remove-availability]');if(button)button.closest('.teacher-availability-row').remove();});
})();
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
