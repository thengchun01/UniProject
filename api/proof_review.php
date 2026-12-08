<?php
// Review uploaded transaction proof. Payment proofs are reviewed by ADMIN;
// commission proofs are reviewed by the assigned TEACHER.
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/monthly-commission.php';

header('Content-Type: application/json; charset=utf-8');

function proof_review_error(string $message, int $status = 400): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

$user = current_user();
if (!$user) {
    proof_review_error('Login required.', 401);
}
$role = normalize_role($user['role'] ?? 'GUEST');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    proof_review_error('POST request required.', 405);
}
if ($lessonsManager === null || !is_database_connected()) {
    proof_review_error('Transaction module or database is unavailable.', 500);
}

$action = strtoupper(trim((string) ($_POST['action'] ?? '')));
$kind = strtoupper(trim((string) ($_POST['kind'] ?? '')));
$feeId = (int) ($_POST['fee_id'] ?? 0);
$lessonId = (int) ($_POST['lesson_id'] ?? 0);
if (!in_array($action,['APPROVE','REJECT','WITHDRAW','REVOKE'],true)) proof_review_error('Invalid proof action.');

$db=db();
try {
    $db->beginTransaction();
    if ($kind==='MONTHLY_FEE' && $feeId>0) {
        $q=$db->prepare('SELECT student_id,proof_path,status FROM monthly_fees WHERE fee_id=? FOR UPDATE');
        $q->execute([$feeId]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Monthly transaction not found.');
        $reviewer=$role==='ADMIN';
        $uploader=$role==='ADMIN' || ($role==='STUDENT' && (int)$row['student_id']===(int)$user['user_id']);
        $state=$row['status']; $path=$row['proof_path'];
        $sql=$action==='APPROVE' ? "UPDATE monthly_fees SET status='PAID' WHERE fee_id=?" : "UPDATE monthly_fees SET status='UNPAID',proof_path=NULL WHERE fee_id=?";
        $id=$feeId;
    } elseif ($kind==='COMMISSION' && $lessonId>0) {
        $group=monthly_commission_state(monthly_commission_rows($db,$lessonId,true));
        if (!$group['ids']) throw new RuntimeException('Lesson not found.');
        $reviewer=$role==='TEACHER' && $group['teacher_id']===(int)$user['user_id'];
        $uploader=$role==='ADMIN';
        $state=$group['state']; $path=$group['proof'];
        if($state==='MIXED') throw new RuntimeException('Legacy mixed commission records require reconciliation before a new monthly payout.');
        $holders=implode(',',array_fill(0,count($group['ids']),'?'));
        $sql=$action==='APPROVE' ? "UPDATE lessons SET commission_status='PAID' WHERE lesson_id IN ($holders)" : "UPDATE lessons SET commission_status='UNPAID',commission_proof_path=NULL WHERE lesson_id IN ($holders)";
        $id=$group['id'];

    } else throw new RuntimeException('Invalid proof target.');
    if ($action==='WITHDRAW' ? !$uploader : !$reviewer) {
        $db->rollBack();
        proof_review_error('You do not have permission for this proof action.',403);
    }
    $expected=$action==='REVOKE' ? 'PAID' : 'PENDING';
    if ($state!==$expected) throw new RuntimeException('The transaction status has changed. Refresh and try again.');
    if ($action==='APPROVE' && empty($path)) throw new RuntimeException('No proof awaiting approval.');
    $q=$db->prepare($sql); $q->execute($kind==='COMMISSION'?$group['ids']:[$id]);
    if (!empty($path)) {
        $logAction=in_array($action,['APPROVE','REJECT'],true) ? $action : 'DELETE';
        $lessonsManager->logProof($kind==='MONTHLY_FEE'?'FEE':'COMMISSION',$kind==='COMMISSION'?$lessonId:null,null,$path,$logAction,(int)$user['user_id']);
    }
    $db->commit();
    if ($action!=='APPROVE' && !empty($path) && !commission_proof_referenced($db,$path)) {
        $proofDir=realpath(__DIR__.'/../uploads/proofs');
        $full=realpath(__DIR__.'/../'.$path);
        if ($proofDir!==false && $full!==false && strpos($full,$proofDir.DIRECTORY_SEPARATOR)===0 && is_file($full)) @unlink($full);
    }
    echo json_encode(['success'=>true,'data'=>['action'=>$action,'kind'=>$kind]]);
} catch (RuntimeException $e) {
    if ($db->inTransaction()) $db->rollBack();
    proof_review_error($e instanceof PDOException ? 'Unable to update proof.' : $e->getMessage());
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    proof_review_error('Unable to update proof.',500);
}
