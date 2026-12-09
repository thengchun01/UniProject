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

    public static function matching(PDO $db,$manager,int $courseId,int $studentId,array $dates,string $start,string $end): array
    {
        if (self::permissionReady($db)) {
            $q=$db->prepare("SELECT u.user_id,u.username,ct.status AS permission FROM users u LEFT JOIN course_teachers ct ON ct.teacher_id=u.user_id AND ct.course_id=? WHERE UPPER(TRIM(u.role))='TEACHER' ORDER BY u.username,u.user_id");
            $q->execute([$courseId]);
        } else {
            $q=$db->query("SELECT user_id,username,NULL AS permission FROM users WHERE UPPER(TRIM(role))='TEACHER' ORDER BY username,user_id");
        }
        $teachers=$q->fetchAll(PDO::FETCH_ASSOC);
        $teacherClash=$db->prepare("SELECT 1 FROM lessons WHERE teacher_id=? AND lesson_date=? AND status<>'CANCELLED' AND start_time<? AND end_time>? LIMIT 1");
        $studentClash=$db->prepare("SELECT 1 FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE e.student_id=? AND l.lesson_date=? AND l.status<>'CANCELLED' AND l.start_time<? AND l.end_time>? LIMIT 1");
        $studentConflicts=[];
        foreach($dates as $date){$studentClash->execute([$studentId,$date,$end,$start]);if($studentClash->fetchColumn())$studentConflicts[]=$date;}
        foreach($teachers as &$teacher){
            $id=(int)$teacher['user_id'];$availability=$manager->getTeacherAvailability($id);
            $missing=[];$clashes=[];
            foreach($dates as $date){
                if(!self::covers($availability,$date,$start,$end))$missing[]=$date;
                $teacherClash->execute([$id,$date,$end,$start]);if($teacherClash->fetchColumn())$clashes[]=$date;
            }
            $teacher['missing']=$missing;$teacher['clashes']=$clashes;$teacher['availability_set']=(bool)$availability;
            $teacher['eligible']=$teacher['permission']==='APPROVED'&&!$missing&&!$clashes&&!$studentConflicts;
        }
        unset($teacher);
        usort($teachers,static fn($a,$b)=>((int)$b['eligible']<=>(int)$a['eligible'])?:strcasecmp($a['username'],$b['username']));
        return ['teachers'=>$teachers,'student_conflicts'=>$studentConflicts];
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
