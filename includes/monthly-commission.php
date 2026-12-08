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
