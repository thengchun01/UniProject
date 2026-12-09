<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/TeacherEligibility.php';
$user=current_user();$role=normalize_role($user['role']??'GUEST');
if(!$user||!in_array($role,['ADMIN','TEACHER'],true))redirect_to('account.php?mode=login');
$db=db();$admin=$role==='ADMIN';$uid=(int)$user['user_id'];
$teachers=$admin?$db->query("SELECT user_id,username,email FROM users WHERE UPPER(TRIM(role))='TEACHER' ORDER BY username,user_id")->fetchAll(PDO::FETCH_ASSOC):[$user];
$teacherIds=array_map('intval',array_column($teachers,'user_id'));
$requestedTeacherId=(int)($_GET['teacher_id']??0);
$teacherId=$admin?$requestedTeacherId:($requestedTeacherId===$uid?$uid:0);
if(!in_array($teacherId,$teacherIds,true))$teacherId=0;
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
        $q=$db->prepare("SELECT user_id FROM users WHERE user_id=? AND UPPER(TRIM(role))='TEACHER' FOR UPDATE");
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
        redirect_to('teacher-availability.php?teacher_id='.$target.'#teacher-detail');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Unable to save the change.':$e->getMessage();}
}
// The roster lists accounts independently of course permissions or saved hours.
$availabilityByTeacher=[];$selectedTeacher=null;
foreach($teachers as $t){
    $tid=(int)$t['user_id'];
    $raw=$lessonsManager?$lessonsManager->getTeacherAvailability($tid):[];
    $slots=[];
    foreach($raw as $slot){
        if(!is_array($slot))continue;
        $dow=(int)($slot['dow']??0);
        $start=substr((string)($slot['start']??''),0,5);$end=substr((string)($slot['end']??''),0,5);
        if($dow<1||$dow>6||!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D',$start)||!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D',$end)||$start>=$end)continue;
        $slots[]=['dow'=>$dow,'start'=>$start,'end'=>$end];
    }
    usort($slots,static fn($a,$b)=>($a['dow']<=>$b['dow'])?:strcmp($a['start'],$b['start']));
    $availabilityByTeacher[$tid]=$slots;
    if($tid===$teacherId)$selectedTeacher=$t;
}
$availability=$availabilityByTeacher[$teacherId]??[];
$courseCounts=[];
$permissions=[];$pending=[];
if($ready){
    if($teacherId){
    $q=$db->prepare('SELECT c.course_id,c.course_name,c.is_active,ct.status,ct.requested_at FROM courses c LEFT JOIN course_teachers ct ON ct.course_id=c.course_id AND ct.teacher_id=? WHERE c.is_active=1 OR ct.status IS NOT NULL ORDER BY CASE ct.status WHEN \'APPROVED\' THEN 0 WHEN \'PENDING\' THEN 1 ELSE 2 END, c.course_name');
    $q->execute([$teacherId]);$permissions=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    $countQuery=$db->prepare("SELECT ct.teacher_id, SUM(CASE WHEN ct.status='APPROVED' AND c.is_active=1 THEN 1 ELSE 0 END) AS approved, SUM(CASE WHEN ct.status='PENDING' THEN 1 ELSE 0 END) AS pending FROM course_teachers ct JOIN courses c ON c.course_id=ct.course_id".($admin?'':' WHERE ct.teacher_id=?')." GROUP BY ct.teacher_id");
    $countQuery->execute($admin?[]:[$uid]);
    foreach($countQuery->fetchAll(PDO::FETCH_ASSOC) as $count)$courseCounts[(int)$count['teacher_id']]=$count;
    if($admin)$pending=$db->query("SELECT ct.teacher_id,ct.course_id,u.username,c.course_name FROM course_teachers ct JOIN users u ON u.user_id=ct.teacher_id AND UPPER(TRIM(u.role))='TEACHER' JOIN courses c ON c.course_id=ct.course_id WHERE ct.status='PENDING' ORDER BY ct.requested_at,u.username")->fetchAll(PDO::FETCH_ASSOC);
}
$days=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday'];
$weekdays=$days+[7=>'Sunday'];
$pageTitle=$admin?'Teacher Availability':'My Availability';include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/courses.css').'?v='.filemtime(__DIR__.'/assets/css/courses.css')) ?>">
<link rel="stylesheet" href="<?= e(url_path('assets/css/availability.css').'?v='.filemtime(__DIR__.'/assets/css/availability.css')) ?>">
<section class="courses-page teacher-availability-page">
    <div class="courses-heading"><div><p class="courses-eyebrow">TEACHING MANAGEMENT</p><h1><?= $admin?'Teacher availability':'My availability' ?></h1><p>Review weekly teaching hours and course permissions. Select a teacher to manage their availability and teaching courses.</p></div></div>
    <?php if($error&&!$selectedTeacher): ?><div class="courses-alert error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if($message&&!$selectedTeacher): ?><div class="courses-alert success" role="status"><?= e($message) ?></div><?php endif; ?>
    <?php if(!$ready): ?><div class="courses-alert error">Run <code>database/teacher_course_permissions.sql</code> in phpMyAdmin to enable teaching course approval.</div><?php endif; ?>
    <?php if($admin&&$pending): ?>
    <section class="courses-panel"><div class="courses-panel-title"><div><h2>Teaching course requests</h2><p><?= count($pending) ?> awaiting approval</p></div></div>
        <div class="teacher-permission-list">
        <?php foreach($pending as $r): ?><form method="post" class="teacher-permission-row">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="teacher_id" value="<?= (int)$r['teacher_id'] ?>"><input type="hidden" name="course_id" value="<?= (int)$r['course_id'] ?>">
            <div><strong><?= e($r['username']) ?></strong><small><?= e($r['course_name']) ?></small></div>
            <a class="course-secondary-btn" href="<?= e(url_path('teacher-availability.php?teacher_id='.(int)$r['teacher_id'].'#teacher-detail')) ?>">View teacher</a>
            <button class="course-primary-btn" name="action" value="approve">Approve</button><button class="course-secondary-btn" name="action" value="reject">Reject</button>
        </form><?php endforeach; ?></div>
    </section>
    <?php endif; ?>
    <section class="availability-roster-shell" aria-labelledby="roster-title">
        <div class="availability-roster-toolbar">
            <div><h2 id="roster-title"><?= $admin?'Weekly teacher roster':'My weekly availability' ?></h2>
                <p><?= $admin?count($teachers).' teacher account(s)':'Your teaching hours' ?> · Recurring weekly hours</p></div>
            <?php if($admin&&$teachers): ?><label class="availability-search"><span class="availability-sr-only">Search teachers</span><?= psm_icon('search') ?><input id="availability-search" type="search" placeholder="Search teachers" autocomplete="off"></label><?php endif; ?>
        </div>
        <div class="availability-legend"><span class="availability-legend-sample"></span> Available hours <span class="availability-legend-sample is-empty"></span> No hours set <span class="availability-legend-sample is-closed"></span> Closed</div>
        <?php if(!$lessonsManager): ?><div class="courses-alert error">The scheduling module is unavailable. Saved teaching hours cannot be loaded.</div><?php endif; ?>
        <?php if(!$teachers): ?>
            <div class="course-request-empty"><strong>No teacher accounts found</strong><p>Only accounts with the Teacher role appear in this roster. Teachers do not need course approval or saved availability to appear.</p><?php if($admin): ?><a class="course-secondary-btn" href="<?= e(url_path('admin/users.php')) ?>">Manage users</a><?php endif; ?></div>
        <?php else: ?>
        <div class="availability-roster" id="availability-roster">
            <?php foreach($teachers as $t): $tid=(int)$t['user_id'];$slots=$availabilityByTeacher[$tid]??[];$activeDays=count(array_unique(array_column($slots,'dow')));$counts=$courseCounts[$tid]??[]; ?>
            <a class="availability-row<?= $teacherId===$tid?' is-selected':'' ?>" href="<?= e(url_path('teacher-availability.php?teacher_id='.$tid.'#teacher-detail')) ?>" data-teacher-search="<?= e(($t['username']??'').' '.($t['email']??'')) ?>" <?= $teacherId===$tid?'aria-current="true"':'' ?>>
                <span class="availability-person">
                    <span class="availability-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$t['username'],0,2))) ?></span>
                    <span class="availability-name"><strong><?= e($t['username']) ?></strong><small><?= $activeDays?$activeDays.' / 6 days available':'No hours set' ?></small>
                    <?php if($ready): ?><small><?= (int)($counts['approved']??0) ?> approved course(s)<?= !empty($counts['pending'])?' · '.(int)$counts['pending'].' pending':'' ?></small><?php endif; ?></span>
                </span>
                <span class="availability-days">
                    <?php foreach($weekdays as $dow=>$name): $windows=array_values(array_filter($slots,static fn($slot)=>$slot['dow']===$dow)); ?>
                    <span class="availability-day<?= $dow===7?' is-closed':($windows?' has-hours':'') ?>">
                        <strong><?= e(substr($name,0,3)) ?></strong>
                        <?php if($dow===7): ?><span>Closed</span>
                        <?php elseif(!$windows): ?><span aria-label="No hours set">—</span>
                        <?php else: foreach($windows as $window): ?><span class="availability-hours"><?= e($window['start'].'–'.$window['end']) ?></span><?php endforeach; endif; ?>
                    </span>
                    <?php endforeach; ?>
                </span>
                <span class="availability-row-open"><?= psm_icon('external') ?><span class="availability-sr-only">Open teacher details</span></span>
            </a>
            <?php endforeach; ?>
        </div>
        <p class="course-request-empty" id="availability-no-matches" hidden>No teachers match your search.</p>
        <p class="course-muted">These are declared weekly working hours, not live free slots. Course requests use hours and course permissions to recommend teachers; actual timetable clashes are checked separately.</p>
        <?php endif; ?>
    </section>
    <?php if($selectedTeacher): ?>
    <dialog open class="availability-drawer" id="teacher-detail" aria-labelledby="teacher-detail-title">
        <header class="availability-drawer-head">
            <div><p class="courses-eyebrow">TEACHER DETAILS</p><h2 id="teacher-detail-title"><?= e($selectedTeacher['username']) ?></h2><?php if($admin&&!empty($selectedTeacher['email'])): ?><p class="availability-email"><?= e($selectedTeacher['email']) ?></p><?php endif; ?></div>
            <a class="course-secondary-btn availability-close" href="<?= e(url_path('teacher-availability.php')) ?>" id="availability-close" aria-label="Close teacher details"><?= psm_icon('close') ?></a>
        </header>
        <div class="availability-drawer-body">
        <?php if($error): ?><div class="courses-alert error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php if($message): ?><div class="courses-alert success" role="status"><?= e($message) ?></div><?php endif; ?>
        <section class="courses-panel"><div class="courses-panel-title"><div><h2><?= $admin?'Teaching courses':'My teaching courses' ?></h2><p><?= $admin?'Approved courses are listed first. Assign courses or review pending requests.':'Approved courses are listed first. Request teaching permission for other courses.' ?></p></div></div>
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
        </div><?php else: ?><p class="course-muted">Teaching permission data requires the existing database migration.</p><?php endif; ?>
        </section>
        <section class="courses-panel availability-edit-panel"><details<?= $error&&($_POST['action']??'')==='availability'?' open':'' ?>><summary> <?= psm_icon('calendar') ?> <span><strong>Edit weekly availability</strong><small>Mon–Fri 09:00–22:00 · Sat 09:00–18:30</small></span></summary>
            <form method="post" id="teacher-availability-form"><input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="teacher_id" value="<?= $teacherId ?>"><input type="hidden" name="action" value="availability">
                <div class="teacher-week-summary"><?php foreach($days as $n=>$name): $windows=array_filter($availability,static fn($slot)=>(int)($slot['dow']??0)===$n); ?><div><strong><?= e(substr($name,0,3)) ?></strong><small><?= $windows?e(implode(', ',array_map(static fn($s)=>substr((string)$s['start'],0,5).'–'.substr((string)$s['end'],0,5),$windows))):'Unavailable' ?></small></div><?php endforeach; ?><div class="is-closed"><strong>Sun</strong><small>Closed</small></div></div>
                <div class="teacher-availability-rows" id="teacher-availability-rows">
                <?php foreach($availability as $slot): ?><div class="teacher-availability-row"><label>Day<select name="dow[]"><?php foreach($days as $n=>$name): ?><option value="<?= $n ?>" <?= (int)($slot['dow']??0)===$n?'selected':'' ?>><?= e($name) ?></option><?php endforeach; ?></select></label><label>From<input type="time" name="start[]" step="900" value="<?= e(substr((string)($slot['start']??''),0,5)) ?>" required></label><label>To<input type="time" name="end[]" step="900" value="<?= e(substr((string)($slot['end']??''),0,5)) ?>" required></label><button type="button" class="course-secondary-btn" data-remove-availability aria-label="Remove period">×</button></div><?php endforeach; ?>
                </div>
                <template id="teacher-availability-template"><div class="teacher-availability-row"><label>Day<select name="dow[]"><?php foreach($days as $n=>$name): ?><option value="<?= $n ?>"><?= e($name) ?></option><?php endforeach; ?></select></label><label>From<input type="time" name="start[]" step="900" value="09:00" required></label><label>To<input type="time" name="end[]" step="900" value="12:00" required></label><button type="button" class="course-secondary-btn" data-remove-availability aria-label="Remove period">×</button></div></template>
                <div class="teacher-form-actions"><button type="button" class="course-secondary-btn" id="teacher-add-period">＋ Add period</button><button class="course-primary-btn" type="submit">Save availability</button></div>
                <p class="course-muted">An empty availability list means no confirmed teaching hours. Changes do not cancel existing classes.</p>
            </form>
            </details>
        </section>

        </div>
    </dialog>
    <?php endif; ?>
</section>
<script>
(()=>{
    const search=document.getElementById('availability-search'),roster=document.getElementById('availability-roster'),empty=document.getElementById('availability-no-matches');
    if(search&&roster){
        search.addEventListener('input',()=>{
            const query=search.value.trim().toLowerCase();
            let visible=0;
            roster.querySelectorAll('[data-teacher-search]').forEach(row=>{
                row.hidden=!row.dataset.teacherSearch.toLowerCase().includes(query);
                if(!row.hidden)visible++;
            });
            if(empty)empty.hidden=visible!==0;
        });
    }
    const drawer=document.getElementById('teacher-detail'),close=document.getElementById('availability-close');
    if(drawer&&typeof drawer.showModal==='function'){
        drawer.removeAttribute('open');
        drawer.showModal();
        close?.focus({preventScroll:true});
        drawer.addEventListener('close',()=>{
            const selected=document.querySelector('.availability-row.is-selected');
            if(selected){selected.classList.remove('is-selected');selected.removeAttribute('aria-current');}
            const url=new URL(location.href);url.searchParams.delete('teacher_id');url.hash='';
            history.replaceState(null,'',url);
            if(selected)selected.focus({preventScroll:true});
        });
        if(close)close.addEventListener('click',event=>{event.preventDefault();drawer.close();});
    }
    const rows=document.getElementById('teacher-availability-rows'),template=document.getElementById('teacher-availability-template');
    if(!rows||!template)return;
    const add=document.getElementById('teacher-add-period');
    add.addEventListener('click',()=>{
        if(rows.children.length>=42)return;
        rows.append(template.content.cloneNode(true));rows.lastElementChild.querySelector('select')?.focus();
    });
    rows.addEventListener('click',event=>{
        const button=event.target.closest('[data-remove-availability]');
        if(button){button.closest('.teacher-availability-row').remove();add.focus();}
    });
})();
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
