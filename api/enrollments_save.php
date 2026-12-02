<?php
// Admin-only enrollment + status updates.
// POST: action=add|set_fee|set_payment|remove|set_commission_status
// JSON shape: {success, data|error}.

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/classes/ClassFee.php';
require_once __DIR__ . '/../includes/classes/ClassService.php';

header('Content-Type: application/json; charset=utf-8');

function enroll_error(string $message, int $status = 400): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

$user = current_user();
if (!$user || $user['role'] !== 'ADMIN') {
    enroll_error('ADMIN access required.', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    enroll_error('POST request required.', 405);
}
if ($lessonsManager === null) {
    enroll_error('Lessons module is not available. Import database/psm_lessons.sql first.', 500);
}


// A monthly class charge is not multiplied by the number of occurrences.
function sync_monthly_fee_amount(PDO $db, int $lessonId, ?int $studentId = null, ?float $amount = null): void
{
    $q = $db->prepare("SELECT SUBSTR(lesson_date,1,7) AS month,COALESCE(recurrence_group,'') AS grp FROM lessons WHERE lesson_id=?");
    $q->execute([$lessonId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    $q = $db->prepare('SELECT student_id FROM lesson_enrollments WHERE lesson_id=?');
    $q->execute([$lessonId]);
    $ids = $studentId === null ? $q->fetchAll(PDO::FETCH_COLUMN) : [$studentId];
    foreach ($ids as $sid) {
        $q = $db->prepare("SELECT COUNT(*) FROM lesson_enrollments e JOIN lessons l ON l.lesson_id=e.lesson_id WHERE e.student_id=? AND SUBSTR(l.lesson_date,1,7)=? AND COALESCE(l.recurrence_group,'')=?");
        $q->execute([$sid,$row['month'],$row['grp']]);
        if (!(int)$q->fetchColumn()) {
            $q = $db->prepare("DELETE FROM monthly_fees WHERE student_id=? AND month=? AND COALESCE(recurrence_group,'')=? AND status='UNPAID' AND COALESCE(proof_path,'')=''");
            $q->execute([$sid,$row['month'],$row['grp']]);
        } elseif ($amount !== null) {
            ClassFee::save($db,(int)$sid,$row['month'],$row['grp'],$amount);
        }
    }
}

$action = trim($_POST['action'] ?? '');
$db = db();

try {
    if ($action === 'set_commission_status') {
        $lessonId = (int) ($_POST['lesson_id'] ?? 0);
        $status = strtoupper(trim($_POST['status'] ?? ''));
        if ($lessonId <= 0 || !in_array($status, ['UNPAID', 'PENDING', 'PAID'], true)) {
            enroll_error('Invalid lesson or status.');
        }
        if ($status === 'PAID') {
            enroll_error('Commission can be marked PAID only when the assigned teacher approves its proof.');
        }
        $stmt = $db->prepare('UPDATE lessons SET commission_status = :st WHERE lesson_id = :id');
        $stmt->execute(['st' => $status, 'id' => $lessonId]);
        echo json_encode(['success' => true, 'data' => ['lesson_id' => $lessonId, 'status' => $status]]);
        exit;
    }

    if ($action === 'add') {
        $lessonId = (int) ($_POST['lesson_id'] ?? 0);
        $studentId = (int) ($_POST['student_id'] ?? 0);
        $fee = $_POST['fee_amount'] ?? 0;
        if ($lessonId <= 0 || $studentId <= 0) {
            enroll_error('Lesson and student are required.');
        }
        if (!is_numeric($fee) || (float) $fee < 0) {
            enroll_error('Fee must be 0 or more.');
        }
        $stmt = $db->prepare('SELECT role FROM users WHERE user_id = :id LIMIT 1');
        $stmt->execute(['id' => $studentId]);
        $role = $stmt->fetchColumn();
        if ($role === false || normalize_role((string) $role) !== 'STUDENT') {
            enroll_error('Choose a valid student.');
        }
        if ($lessonsManager->getLesson($lessonId) === null) {
            enroll_error('Lesson not found.');
        }
        $db->beginTransaction();
        $lesson = $lessonsManager->getLesson($lessonId);
        if ($lesson['status'] !== 'CANCELLED') ClassService::assertAvailable($db,$lessonsManager,$lesson['lesson_date'],substr($lesson['start_time'],0,5),substr($lesson['end_time'],0,5),$lesson['teacher_id'] === null ? null : (int)$lesson['teacher_id'],[$studentId],[$lessonId]);
        $lessonsManager->addEnrollment($lessonId,$studentId,round((float)$fee,2));
        if ($lesson['course_id'] !== null) {
            $q = $db->prepare('INSERT INTO course_students (course_id,student_id) VALUES (?,?) ON DUPLICATE KEY UPDATE student_id=VALUES(student_id)');
            $q->execute([$lesson['course_id'],$studentId]);
        }
        $existingAmount=ClassFee::existing($db,$studentId,substr($lesson['lesson_date'],0,7),(string)($lesson['recurrence_group'] ?? ''));
        sync_monthly_fee_amount($db,$lessonId,$studentId,$existingAmount ?? round((float)$fee,2));
        $db->commit();
        echo json_encode(['success' => true, 'data' => ['lesson_id' => $lessonId, 'student_id' => $studentId]]);
        exit;
    }

    if ($action === 'set_fee') {
        $enrollmentId = (int) ($_POST['enrollment_id'] ?? 0);
        $fee = $_POST['fee_amount'] ?? null;
        if ($enrollmentId <= 0 || !is_numeric($fee) || (float) $fee < 0) {
            enroll_error('Invalid enrollment or fee.');
        }
        $lookup = $db->prepare('SELECT lesson_id, student_id FROM lesson_enrollments WHERE enrollment_id = :id LIMIT 1');
        $lookup->execute(['id' => $enrollmentId]);
        $enrollment = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$enrollment) enroll_error('Enrollment not found.');
        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE lesson_enrollments SET fee_amount = :fee WHERE enrollment_id = :id');
        $stmt->execute(['fee' => round((float) $fee, 2), 'id' => $enrollmentId]);
        sync_monthly_fee_amount($db,(int)$enrollment['lesson_id'],(int)$enrollment['student_id'],round((float)$fee,2));
        $db->commit();
        echo json_encode(['success' => true, 'data' => ['enrollment_id' => $enrollmentId]]);
        exit;
    }

    // Issue 60: set one fee for every enrolled student of a lesson (series row edit).
    if ($action === 'set_lesson_fees') {
        $lessonId = (int) ($_POST['lesson_id'] ?? 0);
        $fee = $_POST['fee_amount'] ?? null;
        if ($lessonId <= 0 || !is_numeric($fee) || (float) $fee < 0) {
            enroll_error('Invalid lesson or fee.');
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM lesson_enrollments WHERE lesson_id = :id');
        $stmt->execute(['id' => $lessonId]);
        if ((int) $stmt->fetchColumn() === 0) {
            enroll_error('This lesson has no enrolled students.');
        }
        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE lesson_enrollments SET fee_amount = :fee WHERE lesson_id = :id');
        $stmt->execute(['fee' => round((float) $fee, 2), 'id' => $lessonId]);
        sync_monthly_fee_amount($db,$lessonId,null,round((float)$fee,2));
        $db->commit();
        echo json_encode(['success' => true, 'data' => ['lesson_id' => $lessonId]]);
        exit;
    }

    if ($action === 'set_payment') {
        $enrollmentId = (int) ($_POST['enrollment_id'] ?? 0);
        $status = strtoupper(trim($_POST['status'] ?? ''));
        if ($enrollmentId <= 0 || !in_array($status, ['UNPAID', 'PENDING', 'PAID'], true)) {
            enroll_error('Invalid enrollment or status.');
        }
        $stmt = $db->prepare('UPDATE lesson_enrollments SET payment_status = :st WHERE enrollment_id = :id');
        $stmt->execute(['st' => $status, 'id' => $enrollmentId]);
        echo json_encode(['success' => true, 'data' => ['enrollment_id' => $enrollmentId, 'status' => $status]]);
        exit;
    }

    if ($action === 'remove') {
        $enrollmentId = (int) ($_POST['enrollment_id'] ?? 0);
        if ($enrollmentId <= 0) {
            enroll_error('Invalid enrollment.');
        }
        // Delete physical fee proof file scoped to uploads/proofs (log row keeps the path).
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT e.*,l.lesson_date,l.recurrence_group FROM lesson_enrollments e JOIN lessons l ON l.lesson_id=e.lesson_id WHERE e.enrollment_id=? FOR UPDATE');
        $stmt->execute([$enrollmentId]);
        $enrollment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$enrollment) throw new ClassConflictException('Enrollment not found.');
        $q = $db->prepare("SELECT fee_id FROM monthly_fees WHERE student_id=? AND month=? AND COALESCE(recurrence_group,'')=? AND (status <> 'UNPAID' OR COALESCE(proof_path,'') <> '') LIMIT 1 FOR UPDATE");
        $q->execute([$enrollment['student_id'],substr($enrollment['lesson_date'],0,7),$enrollment['recurrence_group'] ?? '']);
        if ($q->fetchColumn() || $enrollment['payment_status'] !== 'UNPAID' || !empty($enrollment['proof_path'])) throw new ClassConflictException('Resolve payment history before removing this enrollment.');
        $path = $enrollment['proof_path'];
        $stmt = $db->prepare('DELETE FROM lesson_enrollments WHERE enrollment_id = :id');
        $stmt->execute(['id' => $enrollmentId]);
        sync_monthly_fee_amount($db,(int)$enrollment['lesson_id'],(int)$enrollment['student_id']);
        $db->commit();
        if (is_string($path) && $path !== '') {
            $proofDir = realpath(__DIR__ . '/../uploads/proofs');
            $full = realpath(__DIR__ . '/../' . $path);
            if ($proofDir !== false && $full !== false && strpos($full, $proofDir) === 0 && is_file($full)) {
                @unlink($full);
            }
        }
        echo json_encode(['success' => true, 'data' => ['removed' => $enrollmentId]]);
        exit;
    }

    enroll_error('Unknown action.');
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    enroll_error(($e instanceof ClassConflictException || $e instanceof DomainException) ? $e->getMessage() : 'Unable to update enrollment.', ($e instanceof ClassConflictException || $e instanceof DomainException) ? 400 : 500);
}
