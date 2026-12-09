<?php
// Monthly operational snapshot for the user directory and account profiles.
// Class = one recurring series (or one independent lesson), not every occurrence.
// The caller must authorize the requested user IDs before displaying this data.
require_once __DIR__.'/monthly-commission.php';

function account_summary_month($value): string {
    return is_string($value)&&preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D',$value)&&substr($value,0,4)>='1900'&&substr($value,0,4)<='2100'?$value:date('Y-m');
}
function account_month_links(string $page,string $month,string $role,int $uid): string {
    $query=$page==='transactions.php'?['year'=>substr($month,0,4),'months'=>[$month]]:['month'=>$month];
    if($role==='TEACHER')$query['teacher_id']=$uid;
    elseif($role==='STUDENT')$query['student_id']=$uid;
    return $page.'?'.http_build_query($query);
}
function account_month_snapshot(PDO $db,$manager,string $month,array $roles): array {
    $out=[];
    foreach($roles as $uid=>$role)$out[(int)$uid]=['classes'=>[],'upcoming'=>0,'total'=>0.0,'paid'=>0.0,'unpaid'=>0.0,'pending'=>0.0,'mixed'=>0.0,'records'=>0];
    if(!$out)return $out;
    $start=$month.'-01';$end=date('Y-m-d',strtotime($start.' +1 month'));
    $q=$db->prepare("SELECT l.lesson_id,l.recurrence_group,l.teacher_id,l.lesson_date,l.start_time,l.end_time,l.status,l.title,c.course_name,u.username AS teacher_name,
        l.commission_type,l.commission_value,l.commission_status,l.commission_proof_path,e.student_id,
        (SELECT COUNT(*) FROM lesson_enrollments x WHERE x.lesson_id=l.lesson_id) AS students
        FROM lessons l LEFT JOIN courses c ON c.course_id=l.course_id
        LEFT JOIN users u ON u.user_id=l.teacher_id LEFT JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
        WHERE l.lesson_date>=? AND l.lesson_date<? ORDER BY l.lesson_date,l.start_time,l.lesson_id");
    $q->execute([$start,$end]);$lessons=[];$groups=[];$seen=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $lid=(int)$r['lesson_id'];$tid=(int)$r['teacher_id'];$sid=(int)$r['student_id'];
        $g=(string)($r['recurrence_group']??'');$key=$g!==''?'G'.$g:'L'.$lid;
        if(!isset($lessons[$lid])){
            $lessons[$lid]=$r;
            if($tid&&($roles[$tid]??'')==='TEACHER')$groups[$tid][$key][$lid]=$r;
        }
        if($r['status']==='CANCELLED')continue;
        $ids=[];
        if(($roles[$tid]??'')==='TEACHER')$ids[]=$tid;
        if(($roles[$sid]??'')==='STUDENT')$ids[]=$sid;
        foreach($ids as $uid){
            if(isset($seen[$uid][$lid]))continue;
            $seen[$uid][$lid]=true;
            if($r['status']==='SCHEDULED'&&strtotime($r['lesson_date'].' '.$r['end_time'])>time())$out[$uid]['upcoming']++;
            if(!isset($out[$uid]['classes'][$key])){
                $out[$uid]['classes'][$key]=['lesson_id'=>$lid,'date'=>$r['lesson_date'],'name'=>$r['course_name']?:$r['title'],'teacher'=>$r['teacher_name']?:'Unassigned','students'=>(int)$r['students'],'slots'=>[],'occurrences'=>0];
            }
            $class=&$out[$uid]['classes'][$key];
            $slot=date('D',strtotime($r['lesson_date'])).' '.substr($r['start_time'],0,5).'–'.substr($r['end_time'],0,5);
            $class['slots'][$slot]=true;$class['occurrences']++;
            unset($class);
        }
    }
    // Student fees: monthly records only, including any outstanding proof review.
    $q=$db->prepare('SELECT student_id,status,COUNT(*) AS n,COALESCE(SUM(amount),0) AS amount FROM monthly_fees WHERE month=? GROUP BY student_id,status');
    $q->execute([$month]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $uid=(int)$r['student_id'];$state=strtolower((string)$r['status']);
        if(($roles[$uid]??'')!=='STUDENT'||!in_array($state,['paid','pending','unpaid'],true))continue;
        $amount=(float)$r['amount'];$out[$uid][$state]+=$amount;$out[$uid]['total']+=$amount;$out[$uid]['records']+=(int)$r['n'];
    }
    // Same monthly fee allocation and rate rounding used by Transactions. Allocate
    // across all covered occurrences before grouping by teacher, to avoid charging
    // the same fee twice if a class changes teacher mid-month.
    $q=$db->prepare("SELECT l.lesson_id,mf.fee_id,mf.amount FROM lessons l
        JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
        JOIN monthly_fees mf ON mf.student_id=e.student_id AND mf.month=?
          AND COALESCE(mf.recurrence_group,'')=COALESCE(l.recurrence_group,'')
        WHERE l.lesson_date>=? AND l.lesson_date<?");
    $q->execute([$month,$start,$end]);$feeRows=[];$bases=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $fid=(int)$r['fee_id'];$feeRows[$fid]['amount']=max(0,(float)$r['amount']);$feeRows[$fid]['lessons'][(int)$r['lesson_id']]=true;
    }
    foreach($feeRows as $fee){
        $part=$fee['amount']/count($fee['lessons']);
        foreach($fee['lessons'] as $lid=>$unused)$bases[$lid]=($bases[$lid]??0)+$part;
    }
    foreach($groups as $uid=>$series){
        foreach($series as $rows){
            $amount=0.0;$percent=[];$hasBasis=false;
            foreach($rows as $lid=>$r){
                $basis=$bases[$lid]??0.0;if($basis<=0)continue;
                $hasBasis=true;
                [$type,$value]=$manager->resolveCommission($uid,$r['commission_type'],$r['commission_value'],$basis);
                if($type==='PERCENT'){
                    $rate=number_format((float)$value,2,'.','');$percent[$rate]=($percent[$rate]??0.0)+$basis;
                }else $amount+=$manager->commissionPayout($type,(float)$value,$basis);
            }
            if(!$hasBasis)continue;
            foreach($percent as $rate=>$basis)$amount+=$manager->commissionPayout('PERCENT',(float)$rate,$basis);
            $state=strtolower(monthly_commission_state(array_values($rows))['state']);
            if(!in_array($state,['paid','unpaid','pending','mixed'],true))$state='mixed';
            $out[$uid][$state]+=$amount;$out[$uid]['total']+=$amount;$out[$uid]['records']++;
        }
    }
    return $out;
}
