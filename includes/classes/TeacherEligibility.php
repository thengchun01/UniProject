<?php
// Shared matching rules for student course requests. No availability = no confirmed match.
final class TeacherEligibility
{
    public static function permissionReady(PDO $db): bool
    {
        try { $db->query('SELECT status FROM course_teachers LIMIT 0'); return true; }
        catch(Throwable $e) { return false; }
    }

    public static function normalizeAvailability(array $slots, $manager): array
    {
        if(count($slots)>42) throw new RuntimeException('At most 42 weekly availability periods are allowed.');
        $clean=[];
        foreach($slots as $slot){
            if(!is_array($slot)) throw new RuntimeException('Invalid availability period.');
            $dow=(int)($slot['dow']??0);
            $start=is_string($slot['start']??null)?$slot['start']:'';
            $end=is_string($slot['end']??null)?$slot['end']:'';
            if($dow<1||$dow>6||!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D',$start)||!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D',$end)) throw new RuntimeException('Choose a valid weekday and start/end time.');
            // Fixed reference week (Monday 2026-01-05); validates opening hours.
            [$ok,$error]=$manager->checkSlot(date('Y-m-d',strtotime('2026-01-05 +'.($dow-1).' days')),$start,$end);
            if(!$ok) throw new RuntimeException($error);
            $clean[]=['dow'=>$dow,'start'=>$start,'end'=>$end];
        }
        usort($clean,static fn($a,$b)=>($a['dow']<=>$b['dow'])?:strcmp($a['start'],$b['start']));
        // Merge adjacent/overlapping windows; a class may span two such periods.
        $merged=[];
        foreach($clean as $slot){
            $i=count($merged)-1;
            if($i>=0 && $merged[$i]['dow']===$slot['dow'] && $merged[$i]['end'] >= $slot['start']){
                $merged[$i]['end']=max($merged[$i]['end'],$slot['end']);
            }else $merged[]=$slot;
        }
        return $merged;
    }

    public static function covers(array $availability,string $date,string $start,string $end): bool
    {
        $dow=(int)date('N',strtotime($date));
        foreach($availability as $slot){
            if((int)($slot['dow']??0)===$dow && substr((string)($slot['start']??''),0,5)<=substr($start,0,5)
                && substr((string)($slot['end']??''),0,5)>=substr($end,0,5))return true;
        }
        return false;
    }

    public const NEXT_SLOT_DAYS = 28;

    // Return every overlapping, non-cancelled lesson (already filtered by the query).
    // Adjacent lessons are not a clash.
    public static function conflicts(array $lessonsByDate, array $dates, string $start, string $end): array
    {
        $conflicts=[];
        foreach($dates as $date){
            foreach($lessonsByDate[$date]??[] as $lesson){
                $lessonStart=str_pad($lesson['start_time'],8,':00');
                $lessonEnd=str_pad($lesson['end_time'],8,':00');
                if($lessonStart<($end.':00') && $lessonEnd>($start.':00')){
                    $conflicts[]=$lesson;
                }
            }
        }
        return $conflicts;
    }

    // Search on preferred weekdays only, from the chosen start through the next
    // 28 days. A suggestion must fit the whole initial monthly recurrence, not
    // just the first lesson. Admin scheduling may also try earlier times on the first date.
    // No declared hours = timetable-free, not confirmed availability.
    public static function nextSlot($manager,array $availability,array $teacherLessons,array $studentLessons,array $preferredDays,string $firstDate,string $start,int $duration,?DateTimeImmutable $now=null,bool $preferSameDate=false): ?array
    {
        if($duration<=0||$duration>($preferSameDate?780:480)||$duration%15!==0)return null;
        $now=$now??new DateTimeImmutable();
        $first=new DateTimeImmutable($firstDate,$now->getTimezone());
        $limit=$first->modify('+'.self::NEXT_SLOT_DAYS.' days');
        $startMinute=(int)substr($start,0,2)*60+(int)substr($start,3,2);
        for($day=$first;$day<=$limit;$day=$day->modify('+1 day')){
            $date=$day->format('Y-m-d');$weekday=$day->format('l');
            if(!in_array($weekday,$preferredDays,true)||$weekday==='Sunday')continue;
            $last=$day->format('Y-m-t');$dates=[];
            for($d=$day;$d->format('Y-m-d')<=$last;$d=$d->modify('+7 days'))$dates[]=$d->format('Y-m-d');
            $opening=$date===$firstDate&&!$preferSameDate?max(9*60,$startMinute+15):9*60;
            $closing=$weekday==='Saturday'?18*60+30:22*60;
            $minutes=$opening+$duration<=$closing?range($opening,$closing-$duration,15):[];
            if($preferSameDate&&$date===$firstDate){
                // Prefer the closest time on the selected weekday before changing dates.
                usort($minutes,static fn($a,$b)=>(abs($a-$startMinute)<=>abs($b-$startMinute))?:($b<=>$a));
            }
            foreach($minutes as $minute){
                $from=sprintf('%02d:%02d',intdiv($minute,60),$minute%60);
                $to=sprintf('%02d:%02d',intdiv($minute+$duration,60),($minute+$duration)%60);
                if(new DateTimeImmutable($date.' '.$from,$now->getTimezone())<=$now)continue;
                if($availability&&!self::covers($availability,$date,$from,$to))continue;
                if(self::conflicts($teacherLessons,$dates,$from,$to)||self::conflicts($studentLessons,$dates,$from,$to))continue;
                foreach($dates as $occurrence){
                    [$ok]=$manager->checkSlot($occurrence,$from,$to);
                    if(!$ok)continue 2;
                }
                return ['date'=>$date,'day'=>$weekday,'start'=>$from,'end'=>$to,'lesson_count'=>count($dates),'confirmed_hours'=>(bool)$availability];
            }
        }
        return null;
    }

    // Preview a new monthly weekly class; these results never authorize a write.
    public static function scheduleAdvice(PDO $db,$manager,int $teacherId,array $studentIds,string $first,string $start,string $end): array
    {
        [$ok,$why]=$manager->checkSlot($first,$start,$end);
        if(!$ok)throw new DomainException($why);
        $start=substr($start,0,5);$end=substr($end,0,5);
        $last=date('Y-m-t',strtotime($first.' +'.self::NEXT_SLOT_DAYS.' days'));
        $monthEnd=date('Y-m-t',strtotime($first));$dates=[];
        for($date=$first;$date<=$monthEnd;$date=date('Y-m-d',strtotime($date.' +7 days')))$dates[]=$date;
        $availability=$manager->getTeacherAvailability($teacherId);
        $q=$db->prepare("SELECT lesson_id,title,lesson_date,start_time,end_time FROM lessons WHERE teacher_id=? AND lesson_date BETWEEN ? AND ? AND status<>'CANCELLED' ORDER BY lesson_date,start_time,lesson_id");
        $q->execute([$teacherId,$first,$last]);$teacherLessons=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $lesson)$teacherLessons[$lesson['lesson_date']][]=$lesson;
        $studentLessons=[];
        if($studentIds){
            $placeholders=implode(',',array_fill(0,count($studentIds),'?'));
            $q=$db->prepare("SELECT DISTINCT l.lesson_id,l.title,l.lesson_date,l.start_time,l.end_time FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE l.lesson_date BETWEEN ? AND ? AND l.status<>'CANCELLED' AND e.student_id IN ($placeholders) ORDER BY l.lesson_date,l.start_time,l.lesson_id");
            $q->execute(array_merge([$first,$last],$studentIds));
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $lesson)$studentLessons[$lesson['lesson_date']][]=$lesson;
        }
        $outside=$availability&&!self::covers($availability,$first,$start,$end);
        $teacherConflicts=self::conflicts($teacherLessons,$dates,$start,$end);
        $studentConflicts=self::conflicts($studentLessons,$dates,$start,$end);
        $duration=((int)substr($end,0,2)-(int)substr($start,0,2))*60+(int)substr($end,3,2)-(int)substr($start,3,2);
        $days=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
        $suggestion=null;
        if($outside||$teacherConflicts||$studentConflicts){
            $suggestion=self::nextSlot($manager,$availability,$teacherLessons,$studentLessons,$days,$first,$start,$duration,null,true);
            // If preferred hours offer no option, provide a clash-free alternative when
            // possible (clearly identified as outside/unconfirmed preferred hours).
            if($suggestion===null&&$availability&&($teacherConflicts||$studentConflicts)){
                $suggestion=self::nextSlot($manager,[],$teacherLessons,$studentLessons,$days,$first,$start,$duration,null,true);
            }
        }
        return ['availability_set'=>(bool)$availability,'outside_preferred_hours'=>(bool)$outside,
            'teacher_conflicts'=>$teacherConflicts,'student_conflicts'=>$studentConflicts,'next_slot'=>$suggestion,'lesson_count'=>count($dates)];
    }

    public static function matching(PDO $db,$manager,int $courseId,int $studentId,array $dates,string $start,string $end,array $preferredDays=[]): array
    {
        $permissionReady=self::permissionReady($db);
        if ($permissionReady) {
            $q=$db->prepare("SELECT u.user_id,u.username,ct.status AS permission FROM users u LEFT JOIN course_teachers ct ON ct.teacher_id=u.user_id AND ct.course_id=? WHERE UPPER(TRIM(u.role))='TEACHER' ORDER BY u.username,u.user_id");
            $q->execute([$courseId]);
        } else {
            $q=$db->query("SELECT user_id,username,NULL AS permission FROM users WHERE UPPER(TRIM(role))='TEACHER' ORDER BY username,user_id");
        }
        $teachers=$q->fetchAll(PDO::FETCH_ASSOC);
        if(!$dates)return ['teachers'=>[],'student_conflicts'=>[],'student_conflict_details'=>[],'permission_ready'=>$permissionReady];
        $first=min($dates);
        // Include the end of the furthest suggested start month for recurrence checks.
        $last=$preferredDays?date('Y-m-t',strtotime($first.' +'.self::NEXT_SLOT_DAYS.' days')):max($dates);
        $q=$db->prepare("SELECT l.lesson_id,l.title,l.lesson_date,l.start_time,l.end_time FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE e.student_id=? AND l.lesson_date BETWEEN ? AND ? AND l.status<>'CANCELLED' ORDER BY l.lesson_date,l.start_time,l.lesson_id");
        $q->execute([$studentId,$first,$last]);$studentLessons=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $lesson)$studentLessons[$lesson['lesson_date']][]=$lesson;
        $studentDetails=self::conflicts($studentLessons,$dates,$start,$end);
        $studentConflicts=array_values(array_unique(array_column($studentDetails,'lesson_date')));
        $q=$db->prepare("SELECT lesson_id,teacher_id,title,lesson_date,start_time,end_time FROM lessons WHERE teacher_id IS NOT NULL AND lesson_date BETWEEN ? AND ? AND status<>'CANCELLED' ORDER BY lesson_date,start_time,lesson_id");
        $q->execute([$first,$last]);$teacherLessons=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $lesson)$teacherLessons[(int)$lesson['teacher_id']][$lesson['lesson_date']][]=$lesson;
        $duration=((int)substr($end,0,2)-(int)substr($start,0,2))*60+(int)substr($end,3,2)-(int)substr($start,3,2);
        foreach($teachers as &$teacher){
            $id=(int)$teacher['user_id'];$availability=$manager->getTeacherAvailability($id);
            $missing=[];$lessons=$teacherLessons[$id]??[];
            foreach($dates as $date){
                if(!self::covers($availability,$date,$start,$end))$missing[]=$date;
            }
            $details=self::conflicts($lessons,$dates,$start,$end);
            $clashes=array_values(array_unique(array_column($details,'lesson_date')));
            $teacher['missing']=$missing;$teacher['clashes']=$clashes;$teacher['clash_details']=$details;$teacher['availability_set']=(bool)$availability;
            $teacher['eligible']=$teacher['permission']==='APPROVED'&&!$missing&&!$clashes&&!$studentConflicts;
            $teacher['needs_alternative']=(bool)($clashes||$studentConflicts||($availability&&$missing));
            $teacher['next_slot']=$preferredDays&&$teacher['needs_alternative']?self::nextSlot($manager,$availability,$lessons,$studentLessons,$preferredDays,$first,$start,$duration):null;
        }
        unset($teacher);
        usort($teachers,static fn($a,$b)=>((int)$b['eligible']<=>(int)$a['eligible'])?:strcasecmp($a['username'],$b['username']));
        return ['teachers'=>$teachers,'student_conflicts'=>$studentConflicts,'student_conflict_details'=>$studentDetails,'permission_ready'=>$permissionReady];
    }

    // Caller holds transaction + user locks. Recheck authorization and coverage
    // immediately before ClassService checks clashes and creates every occurrence.
    public static function assertAuthorized(PDO $db,$manager,int $teacherId,int $courseId,array $dates,string $start,string $end): void
    {
        if(!$db->inTransaction())throw new LogicException('Authorization check requires a transaction.');
        $q=$db->prepare('SELECT status FROM course_teachers WHERE course_id=? AND teacher_id=? FOR UPDATE');
        $q->execute([$courseId,$teacherId]);
        if($q->fetchColumn()!=='APPROVED')throw new RuntimeException('The teacher is not approved to teach this course.');
        $q=$db->prepare('SELECT settings_json FROM user_settings WHERE user_id=? FOR UPDATE');
        $q->execute([$teacherId]);
        $doc=json_decode((string)$q->fetchColumn(),true);
        $availability=is_array($doc['availability']??null)?$doc['availability']:[];
        foreach($dates as $date)if(!self::covers($availability,$date,$start,$end))throw new RuntimeException('Teacher availability does not cover '.$date.'.');
    }
}
