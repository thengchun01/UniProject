<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/ClassService.php';
require_once __DIR__.'/includes/classes/TeacherEligibility.php';
$user=current_user();
if(!$user||normalize_role($user['role']??'')!=='ADMIN')redirect_to('account.php?mode=login');
if(!is_database_connected()||!$lessonsManager)redirect_to('course-requests.php');
$db=db();$requestId=(int)($_POST['request_id']??$_GET['request_id']??0);
$csrf='course_request_schedule_token';if(empty($_SESSION[$csrf]))$_SESSION[$csrf]=bin2hex(random_bytes(32));
$error='';$matchError='';$request=null;$matches=[];$dates=[];$end='';$ready=TeacherEligibility::permissionReady($db);
$openStates=['PENDING','CONTACTED','APPROVED'];
$weekdays=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
function request_schedule_plan(array $r,string $day,string $date,string $start,$manager): array {
    $allowed=array_intersect(['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'],array_map('trim',explode(',',(string)$r['preferred_days'])));
    if(!in_array($day,$allowed,true))throw new RuntimeException('Choose one of the student’s preferred weekdays.');
    if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new RuntimeException('Choose a valid first lesson date.');
    if($date<date('Y-m-d')||(!empty($r['preferred_start_date'])&&$date<$r['preferred_start_date'])||date('l',strtotime($date))!==$day)throw new RuntimeException('Choose a date on the selected weekday, on or after the preferred start date.');
    if(!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D',$start)||strtotime($date.' '.$start)<=time())throw new RuntimeException('Choose a future lesson start time.');
    $duration=(int)preg_replace('/[^0-9]/','',(string)$r['lesson_duration']);
    if($duration<=0||$duration>480||$duration%15!==0)throw new RuntimeException('The requested lesson duration is not supported.');
    $total=(int)substr($start,0,2)*60+(int)substr($start,3,2)+$duration;
    if($total>=1440)throw new RuntimeException('The lesson would finish after midnight.');
    $end=sprintf('%02d:%02d',intdiv($total,60),$total%60);
    $dates=[];$last=date('Y-m-t',strtotime($date));
    for($cursor=$date;$cursor<=$last;$cursor=date('Y-m-d',strtotime($cursor.' +7 days'))){
        [$ok,$why]=$manager->checkSlot($cursor,$start,$end);
        if(!$ok)throw new RuntimeException($why);
        $dates[]=$cursor;
    }
    return [$dates,$end,$duration];
}
try {
    $q=$db->prepare('SELECT r.*,c.is_active,c.minimum_fee,s.username AS student_username,t.username AS teacher_username FROM course_requests r LEFT JOIN courses c ON c.course_id=r.course_id LEFT JOIN users s ON s.user_id=r.student_id LEFT JOIN users t ON t.user_id=r.assigned_teacher_id WHERE r.request_id=?');
    $q->execute([$requestId]);$request=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if(!$request)throw new RuntimeException('Course request not found.');
}catch(Throwable $e){$error=$e instanceof PDOException?'Course requests are unavailable.':$e->getMessage();}
$canSchedule=$request&&!empty($request['student_id'])&&empty($request['scheduled_lesson_id'])&&in_array($request['status'],$openStates,true)&&(int)$request['is_active']===1;
$preferredDays=$request?array_values(array_intersect($weekdays,array_map('trim',explode(',',(string)$request['preferred_days'])))):[];
$earliest=max(date('Y-m-d'),(string)($request['preferred_start_date']??date('Y-m-d')));
$start=substr((string)($request['preferred_time_start']??'15:00'),0,5);
$day=$preferredDays[0]??'Monday';$date=$earliest;
for($i=0;$i<=7;$i++){
    $candidate=date('Y-m-d',strtotime($earliest.' +'.$i.' days'));
    if(in_array(date('l',strtotime($candidate)),$preferredDays,true)&&strtotime($candidate.' '.$start)>time()){$date=$candidate;$day=date('l',strtotime($date));break;}
}
$input=$_SERVER['REQUEST_METHOD']==='POST'?$_POST:$_GET;
$day=is_string($input['preferred_day']??null)?$input['preferred_day']:$day;
$date=is_string($input['lesson_date']??null)?$input['lesson_date']:$date;
$start=is_string($input['start_time']??null)?$input['start_time']:$start;
if($_SERVER['REQUEST_METHOD']==='POST'&&$canSchedule&&$ready){
    try{
        if(!hash_equals($_SESSION[$csrf],(string)($_POST['csrf_token']??'')))throw new RuntimeException('Form session expired. Refresh and try again.');
        $teacherId=(int)($_POST['teacher_id']??0);if(!$teacherId)throw new RuntimeException('Select an eligible teacher.');
        $db->beginTransaction();
        $q=$db->prepare('SELECT * FROM course_requests WHERE request_id=? FOR UPDATE');$q->execute([$requestId]);$locked=$q->fetch(PDO::FETCH_ASSOC);
        if(!$locked||!empty($locked['scheduled_lesson_id'])||!in_array($locked['status'],$openStates,true))throw new RuntimeException('This request has already been processed or is closed.');
        [$dates,$end,$duration]=request_schedule_plan($locked,$day,$date,$start,$lessonsManager);
        $studentId=(int)$locked['student_id'];$courseId=(int)$locked['course_id'];
        if(!$studentId||$studentId===$teacherId)throw new RuntimeException('Invalid student account.');
        $ids=[$studentId,$teacherId];sort($ids,SORT_NUMERIC);
        $lock=$db->prepare('SELECT role FROM users WHERE user_id=? FOR UPDATE');
        foreach($ids as $id){$lock->execute([$id]);$actual=normalize_role((string)$lock->fetchColumn());$lock->closeCursor();if($actual!==($id===$studentId?'STUDENT':'TEACHER'))throw new RuntimeException('A participant account is no longer valid.');}
        $q=$db->prepare('SELECT course_name,minimum_fee,is_active,duration_options FROM courses WHERE course_id=? FOR UPDATE');$q->execute([$courseId]);$course=$q->fetch(PDO::FETCH_ASSOC);
        if(!$course||(int)$course['is_active']!==1)throw new RuntimeException('This course is no longer available.');
        // Reject removed duration options instead of silently booking a changed course.
        $supported=[];
        foreach(preg_split('/[,;|\/\r\n]+/',(string)$course['duration_options'])?:[] as $part){
            if(preg_match('/^\s*(\d+(?:\.\d+)?)\s*(minutes?|mins?|m|hours?|hrs?|h)?\s*$/i',$part,$m)){
                $supported[]=(int)round((float)$m[1]*(in_array(strtolower($m[2]??''),['hour','hours','hr','hrs','h'],true)?60:1));
            }
        }
        if(!in_array($duration,$supported,true))throw new RuntimeException('The requested duration is no longer offered for this course.');
        TeacherEligibility::assertAuthorized($db,$lessonsManager,$teacherId,$courseId,$dates,$start,$end);
        $created=ClassService::create($db,$lessonsManager,$dates,['teacher_id'=>$teacherId,'title'=>$course['course_name'],'start_time'=>$start,'end_time'=>$end,'status'=>'SCHEDULED','created_by'=>(int)$user['user_id']],$courseId,[$studentId=>round((float)$course['minimum_fee'],2)]);
        $q=$db->prepare("UPDATE course_requests SET assigned_teacher_id=?,scheduled_lesson_id=?,status='SCHEDULED',reviewed_by=?,reviewed_at=NOW() WHERE request_id=? AND scheduled_lesson_id IS NULL");
        $q->execute([$teacherId,$created[0],(int)$user['user_id'],$requestId]);
        if($q->rowCount()!==1)throw new RuntimeException('The request changed. Reload before approving.');
        $db->commit();flash_set('course_requests_success','Request approved and '.count($created).' lesson(s) scheduled. Monthly fee created.');
        redirect_to('course-requests.php');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Approval failed. No schedule changes were saved.':$e->getMessage();}
}
if($canSchedule&&$ready){
    try{
        [$dates,$end,$duration]=request_schedule_plan($request,$day,$date,$start,$lessonsManager);
        $matches=TeacherEligibility::matching($db,$lessonsManager,(int)$request['course_id'],(int)$request['student_id'],$dates,$start,$end);
    }catch(Throwable $e){$matchError=$e instanceof PDOException?'Teacher matching is temporarily unavailable.':$e->getMessage();$matches=[];}
}
$pageTitle='Review Course Request';include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/courses.css').'?v='.filemtime(__DIR__.'/assets/css/courses.css')) ?>">
<main class="courses-page course-match-page">
    <div class="courses-heading"><div><p class="courses-eyebrow">REQUEST REVIEW</p><h1>Approve course request</h1><p>Check teaching permissions, weekly availability and schedule clashes before creating the class.</p></div><a class="course-secondary-btn" href="<?= e(url_path('course-requests.php')) ?>">Back to requests</a></div>
    <?php if($error): ?><div class="courses-alert error"><?= e($error) ?></div><?php endif; ?>
    <?php if(!$ready): ?><div class="courses-alert error">Run <code>database/teacher_course_permissions.sql</code> to enable teacher matching.</div><?php endif; ?>
    <?php if($request): ?>
    <section class="courses-panel"><div class="courses-panel-title"><div><h2><?= e($request['course_name']) ?></h2><p>Request #<?= $requestId ?> · <?= e($request['student_username']??$request['full_name']) ?></p></div><span class="request-status-badge <?= e(strtolower($request['status'])) ?>"><?= e($request['status']) ?></span></div>
        <div class="course-request-admin-details">
            <div><small>Preferred days</small><strong><?= e($request['preferred_days']) ?></strong></div>
            <div><small>Preferred time</small><strong><?= e(substr($request['preferred_time_start'],0,5)) ?>–<?= e(substr($request['preferred_time_end'],0,5)) ?></strong></div>
            <div><small>Lesson duration</small><strong><?= e($request['lesson_duration']) ?></strong></div>
            <div><small>Monthly fee</small><strong>RM <?= number_format((float)$request['minimum_fee'],2) ?></strong></div>
        </div>
        <?php if(!empty($request['scheduled_lesson_id'])): ?><p>Already scheduled with <?= e($request['teacher_username']??'assigned teacher') ?>. <a href="<?= e(url_path('schedule.php?lesson_id='.(int)$request['scheduled_lesson_id'])) ?>">Open class</a></p>
        <?php elseif(!$canSchedule): ?><p class="course-muted">This request is closed, has no linked student account, or refers to an inactive course.</p><?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if($canSchedule&&$ready): ?>
    <section class="courses-panel">
        <div class="courses-panel-title"><div><h2>1. Confirm class schedule</h2><p>Choose a preferred day and start date. Lessons repeat weekly through the end of that month. Confirm any changed time with the student first.</p></div></div>
        <form method="get" class="course-form" id="course-match-form">
            <input type="hidden" name="request_id" value="<?= $requestId ?>">
            <label>Preferred weekday<select name="preferred_day" required><?php foreach($preferredDays as $d): ?><option value="<?= e($d) ?>" <?= $day===$d?'selected':'' ?>><?= e($d) ?></option><?php endforeach; ?></select></label>
            <label>First lesson date<input type="date" name="lesson_date" min="<?= e($earliest) ?>" value="<?= e($date) ?>" required></label>
            <label>Start time<input type="time" name="start_time" step="900" value="<?= e($start) ?>" required></label>
            <div class="course-form-actions"><button class="course-primary-btn">Check available teachers</button></div>
        </form>
        <?php if($matchError): ?><div class="courses-alert error"><?= e($matchError) ?></div><?php elseif($dates): ?><p class="teacher-match-dates"><strong><?= count($dates) ?> lessons · <?= e($start) ?>–<?= e($end) ?></strong><br><?= e(implode(' · ',array_map(static fn($d)=>date('j M Y',strtotime($d)),$dates))) ?></p><?php endif; ?>
    </section>
    <?php if($matches): $eligible=count(array_filter($matches['teachers'],static fn($t)=>$t['eligible'])); ?>
    <section class="courses-panel">
        <div class="courses-panel-title"><div><h2>2. Select eligible teacher</h2><p><?= $eligible ?> matching teacher(s) for all <?= count($dates) ?> planned lessons.</p></div><a class="course-secondary-btn" href="<?= e(url_path('teacher-availability.php')) ?>">Manage teachers</a></div>
        <?php if($matches['student_conflicts']): ?><div class="courses-alert error">The student already has a class on <?= e(implode(', ',$matches['student_conflicts'])) ?>. Choose a different schedule.</div><?php endif; ?>
        <form method="post" id="course-approve-form">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="request_id" value="<?= $requestId ?>"><input type="hidden" name="preferred_day" value="<?= e($day) ?>"><input type="hidden" name="lesson_date" value="<?= e($date) ?>"><input type="hidden" name="start_time" value="<?= e($start) ?>">
            <div class="teacher-match-table"><table class="data-table modern-table"><thead><tr><th>Teacher</th><th>Course permission</th><th>Availability</th><th>Clashes</th><th>Select</th></tr></thead><tbody>
            <?php foreach($matches['teachers'] as $t): ?><tr class="<?= $t['eligible']?'teacher-eligible':'teacher-ineligible' ?>">
                <td><strong><?= e($t['username']) ?></strong></td>
                <td><?= e($t['permission']==='APPROVED'?'Approved':($t['permission']??'Not assigned')) ?></td>
                <td><?= !$t['availability_set']?'Not set':($t['missing']?'Unavailable':'Available') ?><?php if($t['missing']&&$t['availability_set']): ?><small><?= e(implode(', ',$t['missing'])) ?></small><?php endif; ?></td>
                <td><?= $t['clashes']?'Clash':'Clear' ?><?php if($t['clashes']): ?><small><?= e(implode(', ',$t['clashes'])) ?></small><?php endif; ?></td>
                <td><label><input type="radio" name="teacher_id" value="<?= (int)$t['user_id'] ?>" <?= $t['eligible']?'required':'disabled' ?> aria-label="Select <?= e($t['username']) ?>"> <?= $t['eligible']?'Eligible':'Not eligible' ?></label></td>
            </tr><?php endforeach; ?>
            <?php if(!$matches['teachers']): ?><tr><td colspan="5">No teacher accounts available.</td></tr><?php endif; ?>
            </tbody></table></div>
            <div class="teacher-form-actions"><button class="course-primary-btn" type="submit" <?= !$eligible?'disabled':'' ?>>Approve and create class</button></div>
            <p class="course-muted">Approval rechecks all conditions and creates the schedule and monthly fee together. No partial classes are created if a check fails.</p>
        </form>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</main>
<script>
(()=>{const form=document.getElementById('course-match-form'),approval=document.getElementById('course-approve-form');if(!form)return;
const day=form.elements.preferred_day,date=form.elements.lesson_date;
day.addEventListener('change',()=>{if(!date.value)return;const d=new Date(date.value+'T12:00:00'),n=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'].indexOf(day.value);d.setDate(d.getDate()+(n-d.getDay()+7)%7);date.value=d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');});
form.addEventListener('change',()=>{if(approval){approval.querySelectorAll('button,input[type=radio]').forEach(el=>el.disabled=true);}});
})();
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
