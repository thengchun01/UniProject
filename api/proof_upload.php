<?php
// Student/admin payment proof upload and admin-only commission proof upload.
// POST multipart: kind=MONTHLY_FEE|FEE|COMMISSION, target IDs, file field "proof".
// JSON shape: {success, data|error}.

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/monthly-commission.php';

header('Content-Type: application/json; charset=utf-8');

function proof_error(string $message, int $status = 400): void
{
    if(is_database_connected()&&db()->inTransaction()) db()->rollBack();
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

$user = current_user();
$role = normalize_role($user['role'] ?? 'GUEST');
if (!$user || !in_array($role, ['ADMIN', 'STUDENT'], true)) {
    proof_error('ADMIN or STUDENT access required.', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    proof_error('POST request required.', 405);
}
if ($lessonsManager === null) {
    proof_error('Lessons module is not available. Import database/psm_lessons.sql first.', 500);
}

$kind = strtoupper(trim($_POST['kind'] ?? ''));
$lessonId = (int) ($_POST['lesson_id'] ?? 0);
$enrollmentId = (int) ($_POST['enrollment_id'] ?? 0);
$feeId = (int) ($_POST['fee_id'] ?? 0);

if ($role === 'STUDENT' && !in_array($kind, ['FEE', 'MONTHLY_FEE'], true)) {
    proof_error('Students may upload payment proof only.', 403);
}
if ($kind === 'COMMISSION' && $role !== 'ADMIN') {
    proof_error('Only an admin may upload commission proof.', 403);
}
if ($kind === 'MONTHLY_FEE') {
    if ($feeId <= 0) {
        proof_error('Invalid monthly record.');
    }
} else {
    if (!in_array($kind, ['FEE', 'COMMISSION'], true) || $lessonId <= 0) {
        proof_error('Invalid proof target.');
    }
    if ($kind === 'FEE' && $enrollmentId <= 0) {
        proof_error('Enrollment is required for fee proofs.');
    }
}
if (empty($_FILES['proof']) || ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    proof_error('Choose a proof image to upload.');
}

$file = $_FILES['proof'];
if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > 5 * 1024 * 1024) {
    proof_error('Proof file must be 5MB or smaller.');
}
$ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
    proof_error('Proof must be JPG, PNG, WEBP or PDF.');
}
if (!is_uploaded_file($file['tmp_name'] ?? '')) {
    proof_error('Invalid upload.');
}
$mimeByExtension=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf'];
try {$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);}
catch(Throwable $e){proof_error('File validation is unavailable.',500);}
if($mime!==$mimeByExtension[$ext])proof_error('The proof file content does not match its extension.');
if($ext!=='pdf'&&!@getimagesize($file['tmp_name']))proof_error('The proof image is invalid.');


$proofDir = __DIR__ . '/../uploads/proofs';
if (!is_dir($proofDir) && !@mkdir($proofDir, 0755, true)) {
    proof_error('Proof storage is not available.', 500);
}

$db = db();
$dest=null;
try {
    $db->beginTransaction();
    if ($kind === 'MONTHLY_FEE') {
        $stmt = $db->prepare('SELECT fee_id, student_id, status FROM monthly_fees WHERE fee_id = :id');
        $stmt->execute(['id' => $feeId]);
        $monthlyRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$monthlyRow) {
            proof_error('Monthly record not found.');
        }
        if ($role === 'STUDENT' && (int) $monthlyRow['student_id'] !== (int) $user['user_id']) {
            proof_error('You can upload proof only for your own payment.', 403);
        }
        if ($monthlyRow['status'] !== 'UNPAID') proof_error('Only unpaid transactions accept a new proof.');
        $target = 'monthly_' . $feeId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    } elseif ($kind === 'FEE') {
        $stmt = $db->prepare('SELECT enrollment_id, student_id, payment_status FROM lesson_enrollments WHERE enrollment_id = :eid AND lesson_id = :lid');
        $stmt->execute(['eid' => $enrollmentId, 'lid' => $lessonId]);
        $enrollmentRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$enrollmentRow) {
            proof_error('Enrollment not found for this lesson.');
        }
        if ($role === 'STUDENT' && (int) $enrollmentRow['student_id'] !== (int) $user['user_id']) {
            proof_error('You can upload proof only for your own payment.', 403);
        }
        if ($enrollmentRow['payment_status'] !== 'UNPAID') proof_error('Only unpaid transactions accept a new proof.');
        $target = 'fee_' . $lessonId . '_' . $enrollmentId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    } else {
        $lesson = $lessonsManager->getLesson($lessonId);
        if ($lesson === null) {
            proof_error('Lesson not found.');
        }
        $group=monthly_commission_state(monthly_commission_rows($db,$lessonId,true));
        if ($group['state']!=='UNPAID' || !$group['teacher_id']) { $db->rollBack(); proof_error('Only unpaid monthly commissions with an assigned teacher accept a new proof.'); }
        $lessonId=$group['id'];
        $target = 'commission_' . $lessonId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    }

    $dest = $proofDir . '/' . $target;
    if (!@move_uploaded_file($file['tmp_name'], $dest)) {
        proof_error('Unable to store proof file.', 500);
    }
    $relPath = 'uploads/proofs/' . $target;

    if ($kind === 'MONTHLY_FEE') {
        // Uploaded payment proof must be reviewed before the payment is marked PAID.
        $stmt = $db->prepare("UPDATE monthly_fees SET proof_path = :path, status = 'PENDING' WHERE fee_id = :id AND status = 'UNPAID'");
        $stmt->execute(['path' => $relPath, 'id' => $feeId]);
    } elseif ($kind === 'FEE') {
        $stmt = $db->prepare(
            "UPDATE lesson_enrollments SET proof_path = :path, proof_uploaded_at = CURRENT_TIMESTAMP,
              payment_status = 'PENDING'
             WHERE enrollment_id = :eid AND payment_status = 'UNPAID'"
        );
        $stmt->execute(['path' => $relPath, 'eid' => $enrollmentId]);
    } else {
        $holders=implode(',',array_fill(0,count($group['ids']),'?'));
        $stmt=$db->prepare("UPDATE lessons SET commission_proof_path=?, commission_status='PENDING' WHERE lesson_id IN ($holders) AND COALESCE(commission_status,'UNPAID')='UNPAID'");
        $stmt->execute(array_merge([$relPath],$group['ids']));
    }

    $expectedCount=$kind==='COMMISSION'?count($group['ids']):1;
    if ($stmt->rowCount() !== $expectedCount) {
        if($db->inTransaction())$db->rollBack();
        @unlink($dest);
        proof_error('Transaction status changed. Refresh before uploading again.',409);
    }

    $lessonsManager->logProof(
        $kind === 'MONTHLY_FEE' ? 'FEE' : $kind,
        $kind === 'MONTHLY_FEE' ? null : $lessonId,
        $kind === 'FEE' ? $enrollmentId : null,
        $relPath,
        'UPLOAD',
        (int) $user['user_id']
    );

    if($db->inTransaction())$db->commit();
    echo json_encode(['success' => true, 'data' => ['path' => $relPath]]);
} catch (Throwable $e) {
    if($db->inTransaction())$db->rollBack();
    if($dest && is_file($dest)) @unlink($dest);
    proof_error('Unable to upload proof.', 500);
}
