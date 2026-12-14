<?php
// Commission payout covers one recurring class, month and assigned teacher.
// One-off lessons remain independent. Keep legacy proofs intact.
function monthly_commission_rows(PDO $db, int $lessonId, bool $lock=false): array {
    $q=$db->prepare("SELECT l.lesson_id,l.teacher_id,l.commission_status,l.commission_proof_path
        FROM lessons anchor JOIN lessons l ON l.teacher_id <=> anchor.teacher_id
        AND LEFT(l.lesson_date,7)=LEFT(anchor.lesson_date,7)
        AND ((COALESCE(anchor.recurrence_group,'')<>'' AND l.recurrence_group=anchor.recurrence_group)
             OR (COALESCE(anchor.recurrence_group,'')='' AND l.lesson_id=anchor.lesson_id))
        WHERE anchor.lesson_id=? ORDER BY l.lesson_id".($lock?' FOR UPDATE':''));
    $q->execute([$lessonId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
function monthly_commission_state(array $rows): array {
    $states=[];$proofs=[];$ids=[];$first=0;
    foreach($rows as $r) {
        $id=(int)$r['lesson_id'];$ids[]=$id;if(!$first)$first=$id;
        $state=strtoupper((string)($r['commission_status']??'UNPAID'));
        if(!in_array($state,['PAID','PENDING','UNPAID'],true))$state='UNPAID';
        $states[$state]=true;
        if(!empty($r['commission_proof_path']))$proofs[$r['commission_proof_path']]=true;
    }
    $state=count($states)===1?array_key_first($states):'MIXED';
    $proof=array_key_first($proofs);
    if(count($proofs)>1 || ($state==='UNPAID'&&$proof) || ($state==='PENDING'&&(!$proof||count(array_filter($rows,fn($r)=>!empty($r['commission_proof_path'])))!==count($rows))))$state='MIXED';
    return ['id'=>$first,'ids'=>$ids,'state'=>$state,'proof'=>$proof,'proofs'=>array_keys($proofs),'teacher_id'=>(int)($rows[0]['teacher_id']??0)];
}

// Shared proof files must survive deletion of just one lesson.
function commission_proof_referenced(PDO $db,string $path): bool {
    try {
        $q=$db->prepare('SELECT 1 FROM lessons WHERE commission_proof_path=? LIMIT 1');
        $q->execute([$path]);
        return (bool)$q->fetchColumn();
    } catch(Throwable $e) { return true; } // Fail closed: preserve evidence.
}


// Fixed RM is per billed occurrence; percentage uses the allocated monthly fee.
// Compare custom and minimum over the monthly payout, not per occurrence.
function monthly_commission_calculate(array $rows,array $default): array {
    $fees=[];$lessons=[];
    foreach($rows as $row){
        $id=(int)$row['lesson_id'];$fid=(int)$row['fee_id'];
        $lessons[$id]=$row;
        $fees[$fid]['amount']=max(0,(float)$row['monthly_amount']);
        $fees[$fid]['lessons'][$id]=true;
    }
    $bases=[];
    foreach($fees as $fee){
        $part=$fee['amount']/max(1,count($fee['lessons']));
        foreach($fee['lessons'] as $id=>$unused)$bases[$id]=($bases[$id]??0)+$part;
    }
    $groups=[];
    foreach($lessons as $id=>$row){
        $basis=$bases[$id]??0;
        if($basis<=0)continue;
        $month=substr((string)$row['lesson_date'],0,7);
        $group=(string)($row['g']??'');
        $teacher=(int)($row['teacher_id']??0);
        $key=$month.'|'.$teacher.'|'.($group!==''?'G'.$group:'L'.$id);
        $type=strtoupper(trim((string)($row['commission_type']??'')));
        $value=$row['commission_value']??null;
        if(!in_array($type,['PERCENT','FIXED'],true)||!is_numeric($value))[$type,$value]=$default;
        $value=max(0,(float)$value);
        $rateKey=$type.'|'.number_format($value,2,'.','');
        $groups[$key]['month']=$month;
        $groups[$key]['group']=$group;
        $groups[$key]['teacher']=$teacher;
        $groups[$key]['buckets'][$rateKey]['type']=$type;
        $groups[$key]['buckets'][$rateKey]['value']=$value;
        $groups[$key]['buckets'][$rateKey]['count']=($groups[$key]['buckets'][$rateKey]['count']??0)+1;
        $groups[$key]['buckets'][$rateKey]['basis']=($groups[$key]['buckets'][$rateKey]['basis']??0)+$basis;
    }
    foreach($groups as &$g){
        $g['total']=0.0;$g['rates']=[];$g['minimumApplied']=false;
        foreach($g['buckets'] as $bucket){
            $payout=static fn($type,$value)=>round(max(0,$type==='FIXED'?$value*$bucket['count']:$bucket['basis']*$value/100),2);
            $type=$bucket['type'];$value=$bucket['value'];
            $custom=$payout($type,$value);$floor=$payout($default[0],(float)$default[1]);
            if($custom<$floor){
                [$type,$value]=$default;$custom=$floor;$g['minimumApplied']=true;
            }
            $g['total']+=$custom;
            $g['rates'][$type.'|'.number_format((float)$value,2,'.','')]=[$type,(float)$value];
        }
        $g['total']=round($g['total'],2);
        unset($g['buckets']);
    }
    unset($g);
    return $groups;
}
function monthly_commission_fetch(PDO $db,array $default,array $months=[],?array $groups=null): array {
    $where=[];$params=[];
    if($months){$where[]='LEFT(l.lesson_date,7) IN ('.implode(',',array_fill(0,count($months),'?')).')';$params=array_merge($params,$months);}
    if($groups!==null){
        if(!$groups)return [];
        $where[]="COALESCE(l.recurrence_group,'') IN (".implode(',',array_fill(0,count($groups),'?')).')';$params=array_merge($params,$groups);
    }
    $q=$db->prepare("SELECT l.lesson_id,l.lesson_date,l.recurrence_group AS g,l.teacher_id,l.commission_type,l.commission_value,
        mf.fee_id,mf.amount AS monthly_amount
        FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
        JOIN monthly_fees mf ON mf.student_id=e.student_id AND mf.month=LEFT(l.lesson_date,7)
        AND COALESCE(mf.recurrence_group,'')=COALESCE(l.recurrence_group,'')"
        .($where?' WHERE '.implode(' AND ',$where):''));
    $q->execute($params);
    return monthly_commission_calculate($q->fetchAll(PDO::FETCH_ASSOC),$default);
}
function monthly_commission_summary(array $payouts,string $month,string $group,?int $teacher=null): array {
    $out=['total'=>0.0,'rates'=>[],'minimumApplied'=>false];
    foreach($payouts as $p){
        if($p['month']!==$month||$p['group']!==$group||($teacher!==null&&$p['teacher']!==$teacher))continue;
        $out['total']+=$p['total'];$out['rates']+=$p['rates'];
        $out['minimumApplied']=$out['minimumApplied']||$p['minimumApplied'];
    }
    $out['total']=round($out['total'],2);
    return $out;
}
function monthly_commission_label(array $summary,array $fallback): string {
    $types=array_unique(array_column($summary['rates'],0));
    if(count($types)>1)return 'Mixed rates';
    $type=$types?reset($types):$fallback[0];
    return ($type==='FIXED'?'Fixed':'Percentage').($summary['minimumApplied']?' (default minimum)':'');
}
