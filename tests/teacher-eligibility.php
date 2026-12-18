<?php
require_once __DIR__.'/../includes/classes/TeacherEligibility.php';
require_once __DIR__.'/../includes/classes/Lessons.php';
require_once __DIR__.'/../includes/classes/ClassService.php';

$manager=new Lessons(null); // checkSlot does not use a database connection.
$now=new DateTimeImmutable('2026-12-07 08:00:00',new DateTimeZone('Asia/Kuala_Lumpur'));
function lesson(int $id,string $date,string $start,string $end): array {
    return ['lesson_id'=>$id,'title'=>'Class '.$id,'lesson_date'=>$date,'start_time'=>$start.':00','end_time'=>$end.':00'];
}
function check(bool $ok,string $message): void {
    if(!$ok)throw new RuntimeException($message);
}
$teacher=['2026-12-14'=>[lesson(1,'2026-12-14','10:00','10:30')], '2026-12-21'=>[lesson(2,'2026-12-21','11:00','11:30')]];
$student=['2026-12-28'=>[lesson(3,'2026-12-28','10:30','11:00')]];
$dates=['2026-12-07','2026-12-14','2026-12-21','2026-12-28'];
$hours=[['dow'=>1,'start'=>'09:00','end'=>'12:00']];
$details=TeacherEligibility::conflicts($teacher,$dates,'10:00','10:30');
check(array_column($details,'lesson_id')===[1],'Conflict must identify the class on the later recurring date.');
check(!TeacherEligibility::conflicts($teacher,$dates,'10:30','11:00'),'Back-to-back lessons must not clash.');
$slot=TeacherEligibility::nextSlot($manager,$hours,$teacher,$student,['Monday'],'2026-12-07','10:00',30,$now);
check($slot!==null&&$slot['start']==='11:30'&&$slot['end']==='12:00'&&$slot['lesson_count']===4&&$slot['date']==='2026-12-07'&&$slot['confirmed_hours'],'Suggestion must avoid every teacher and student clash for the entire recurrence.');

$slot=TeacherEligibility::nextSlot($manager,[],[],[],['Saturday'],'2026-12-12','18:00',30,$now);
check($slot!==null&&$slot['date']==='2026-12-19'&&$slot['start']==='09:00'&&!$slot['confirmed_hours'],'Saturday closing and unknown weekly availability must be respected.');
$slot=TeacherEligibility::nextSlot($manager,[['dow'=>2,'start'=>'09:00','end'=>'12:00']],[],[],['Monday'],'2026-12-07','10:00',30,$now);
check($slot===null,'Do not suggest a day outside the preferred weekdays or declared teaching hours.');
$slot=TeacherEligibility::nextSlot($manager,[['dow'=>1,'start'=>'09:00','end'=>'09:30']],[],[],['Monday'],'2026-12-07','10:00',60,$now);
check($slot===null,'A slot must fit the full requested duration.');
$teacher=['2026-12-28'=>[lesson(4,'2026-12-28','09:00','22:00')],'2027-01-25'=>[lesson(5,'2027-01-25','09:00','09:30')]];
$slot=TeacherEligibility::nextSlot($manager,[], $teacher,[],['Monday'],'2026-12-28','10:00',30,$now);
check($slot!==null&&$slot['date']==='2027-01-04'&&$slot['start']==='09:30'&&$slot['lesson_count']===4,'A new-month suggestion must also check that month’s later recurrences.');
// Admin scheduling prefers a time on the same date, even earlier than chosen.
$hours=[['dow'=>1,'start'=>'09:00','end'=>'10:00'],['dow'=>2,'start'=>'11:00','end'=>'12:00']];
$slot=TeacherEligibility::nextSlot($manager,$hours,[],[],['Monday','Tuesday'],'2026-12-07','10:30',30,$now,true);
check($slot!==null&&$slot['date']==='2026-12-07'&&$slot['start']==='09:30'&&$slot['confirmed_hours'],'Advisory scheduling should prefer the closest valid slot on the same date.');
$teacher=['2026-12-14'=>[lesson(6,'2026-12-14','09:00','10:00')]];
$slot=TeacherEligibility::nextSlot($manager,$hours,$teacher,[],['Monday','Tuesday'],'2026-12-07','10:30',30,$now,true);
check($slot!==null&&$slot['date']==='2026-12-08'&&$slot['start']==='11:00','Suggest another weekday when the preferred date cannot support the entire recurrence.');
$slot=TeacherEligibility::nextSlot($manager,[],['2026-12-07'=>[lesson(7,'2026-12-07','10:00','10:30')]],[],['Monday'],'2026-12-07','10:00',30,$now,true);
check($slot!==null&&$slot['start']==='10:30'&&!$slot['confirmed_hours'],'No weekly preference is not a clash; suggest a free time.');
foreach(['assertAvailable','create'] as $method){
    $params=(new ReflectionMethod(ClassService::class,$method))->getParameters();
    check(end($params)->getDefaultValue()===false,'Admin class operations must not enforce weekly availability by default.');
}
echo "12 teacher matching and scheduling checks passed.\n";
