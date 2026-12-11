<?php
// Copy class schedules from one month to another without copying billing,
// transaction, payment-status, or proof records.
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/classes/ClassService.php';
require_once __DIR__ . '/../includes/classes/TeacherEligibility.php';

header('Content-Type: application/json; charset=utf-8');

function copy_classes_error(string $message, int $status = 400): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

$user = current_user();
if (!$user || normalize_role($user['role'] ?? '') !== 'ADMIN') {
    copy_classes_error('ADMIN access required.', 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    copy_classes_error('POST request required.', 405);
}
if ($lessonsManager === null || !is_database_connected()) {
    copy_classes_error('The schedule database is not available.', 500);
}

$sourceMonth = trim((string) ($_POST['source_month'] ?? ''));
$targetMonth = trim((string) ($_POST['target_month'] ?? ''));
$validMonth = static function (string $value): bool {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $value, $m)) {
        return false;
    }
    $year = (int) $m[1];
    $month = (int) $m[2];
    return $year >= 2000 && $year <= 2100 && $month >= 1 && $month <= 12;
};
if (!$validMonth($sourceMonth) || !$validMonth($targetMonth)) {
    copy_classes_error('Choose valid source and destination months.');
}
if ($sourceMonth === $targetMonth) {
    copy_classes_error('The source and destination months must be different.');
}

$db = db();
$sourceStart = $sourceMonth . '-01';
$sourceEnd = date('Y-m-t', strtotime($sourceStart));
$targetStart = $targetMonth . '-01';
$targetEnd = date('Y-m-t', strtotime($targetStart));

try {
    // Copy only grouped classes (the class table represents recurrence groups).
    $stmt = $db->prepare(
        "SELECT l.* FROM lessons l
         WHERE l.recurrence_group IS NOT NULL AND l.recurrence_group <> ''
           AND l.lesson_date BETWEEN :from_date AND :to_date
           AND l.status <> 'CANCELLED'
         ORDER BY l.recurrence_group, l.lesson_date, l.start_time"
    );
    $stmt->execute(['from_date' => $sourceStart, 'to_date' => $sourceEnd]);
    $sourceLessons = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if ($sourceLessons === []) {
        copy_classes_error('No recurring classes were found in the source month.');
    }

    $groups = [];
    foreach ($sourceLessons as $lesson) {
        $group = (string) $lesson['recurrence_group'];
        $weekday = (int) date('N', strtotime((string) $lesson['lesson_date']));
        $start = substr((string) $lesson['start_time'], 0, 5);
        $end = substr((string) $lesson['end_time'], 0, 5);
        $patternKey = $weekday . '|' . $start . '|' . $end;
        if (!isset($groups[$group])) {
            $groups[$group] = ['patterns' => [], 'students' => []];
        }
        if (!isset($groups[$group]['patterns'][$patternKey])) {
            $groups[$group]['patterns'][$patternKey] = [
                'weekday' => $weekday,
                'start_time' => $start,
                'end_time' => $end,
                'teacher_id' => $lesson['teacher_id'] !== null ? (int) $lesson['teacher_id'] : null,
                'title' => $lesson['title'],
                'course_id' => isset($lesson['course_id']) && $lesson['course_id'] !== null ? (int) $lesson['course_id'] : null,
                'commission_type' => $lesson['commission_type'] ?? null,
                'commission_value' => $lesson['commission_value'] ?? null,
                'created_by' => (int) $user['user_id'],
            ];
        }
    }

    // Collect the class roster and its fee amounts from the source month.
    $rosterStmt = $db->prepare(
        "SELECT l.recurrence_group, e.student_id, COALESCE(MAX(mf.amount),MAX(e.fee_amount)) AS fee_amount
         FROM lessons l
         INNER JOIN lesson_enrollments e ON e.lesson_id = l.lesson_id
         LEFT JOIN monthly_fees mf ON mf.student_id=e.student_id AND mf.month=LEFT(l.lesson_date,7) AND mf.recurrence_group=l.recurrence_group
         WHERE l.recurrence_group = :group_id
           AND l.lesson_date BETWEEN :from_date AND :to_date
           AND l.status <> 'CANCELLED'
         GROUP BY l.recurrence_group, e.student_id"
    );
    foreach (array_keys($groups) as $group) {
        $rosterStmt->execute([
            'group_id' => $group,
            'from_date' => $sourceStart,
            'to_date' => $sourceEnd,
        ]);
        foreach ($rosterStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $student) {
            $groups[$group]['students'][(int) $student['student_id']] = round((float) $student['fee_amount'], 2);
        }
    }

    // Exact slots match first; remaining occurrences are matched within their
    // calendar week when the source weekday/time has changed. Never delete
    // unmatched target lessons or rewrite completed/cancelled history.
    $existingStmt = $db->prepare('SELECT * FROM lessons WHERE recurrence_group=? AND lesson_date BETWEEN ? AND ? ORDER BY lesson_date,start_time,lesson_id FOR UPDATE');
    $enrollStmt = $db->prepare('SELECT * FROM lesson_enrollments WHERE lesson_id=? FOR UPDATE');
    $billingStmt = $db->prepare('SELECT student_id,amount,status,proof_path FROM monthly_fees WHERE recurrence_group=? AND month=? FOR UPDATE');
    $updateStmt = $db->prepare('UPDATE lessons SET lesson_date=?,start_time=?,end_time=?,teacher_id=?,title=?,course_id=?,commission_type=?,commission_value=? WHERE lesson_id=?');
    $removeStmt = $db->prepare('DELETE FROM lesson_enrollments WHERE lesson_id=? AND student_id=?');
    $rosterLink = $db->prepare('INSERT INTO course_students (course_id,student_id) VALUES (?,?) ON DUPLICATE KEY UPDATE student_id=VALUES(student_id)');
    $courseMinimum = $db->prepare('SELECT minimum_fee FROM courses WHERE course_id=?');
    $created = $updated = $unchanged = $protected = $conflicts = $retained = 0;
    $issues = [];
    $availabilityWarnings = [];
    $availabilityWarningCount = 0;
    $db->beginTransaction();
    foreach ($groups as $groupId => $groupData) {
        $existingStmt->execute([$groupId,$targetStart,$targetEnd]);
        $existing = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
        $billingStmt->execute([$groupId,$targetMonth]);
        $billing = [];
        foreach ($billingStmt->fetchAll(PDO::FETCH_ASSOC) as $bill) $billing[(int)$bill['student_id']] = $bill;
        $desired = [];
        for ($day=1;$day<=(int)date('t',strtotime($targetStart));$day++) {
            $date=sprintf('%s-%02d',$targetMonth,$day);
            foreach ($groupData['patterns'] as $pattern) {
                if ($pattern['weekday']===(int)date('N',strtotime($date))) $desired[]=$pattern+['lesson_date'=>$date];
            }
        }
        $matches=[]; $used=[];
        foreach ($desired as $i=>$pattern) {
            foreach ($existing as $j=>$row) {
                if (isset($used[$j])) continue;
                if ($row['lesson_date']===$pattern['lesson_date'] && substr($row['start_time'],0,5)===$pattern['start_time'] && substr($row['end_time'],0,5)===$pattern['end_time']) {
                    $matches[$i]=$j; $used[$j]=true; break;
                }
            }
        }
        // Only pair an unambiguous changed occurrence within the same week.
        // If several unmatched lessons share a week, leave them untouched.
        foreach ($desired as $i=>$pattern) {
            if (isset($matches[$i])) continue;
            $week=date('o-W',strtotime($pattern['lesson_date']));
            $candidates=[]; $pending=0;
            foreach ($desired as $k=>$other) if (!isset($matches[$k]) && date('o-W',strtotime($other['lesson_date']))===$week) $pending++;
            foreach ($existing as $j=>$row) if (!isset($used[$j]) && date('o-W',strtotime($row['lesson_date']))===$week) $candidates[]=$j;
            if (count($candidates)===1 && $pending===1) { $matches[$i]=$candidates[0]; $used[$candidates[0]]=true; }
        }
        $retained+=count($existing)-count($used);
        foreach ($desired as $i=>$pattern) {
            $date=$pattern['lesson_date'];
            $row=isset($matches[$i]) ? $existing[$matches[$i]] : null;
            $old=[];
            if ($row) {
                $enrollStmt->execute([$row['lesson_id']]);
                foreach ($enrollStmt->fetchAll(PDO::FETCH_ASSOC) as $en) $old[(int)$en['student_id']]=$en;
            }
            $fees=[];
            $minimum=0.0;
            if ($pattern['course_id']!==null) {
                $courseMinimum->execute([$pattern['course_id']]);
                $minimum=(float)$courseMinimum->fetchColumn();
            }
            foreach ($groupData['students'] as $sid=>$fee) $fees[$sid]=(float)($billing[$sid]['amount'] ?? max($minimum,$fee));
            $changed=!$row;
            if ($row) {
                foreach (['lesson_date','start_time','end_time','teacher_id','title','course_id','commission_type','commission_value'] as $field) {
                    $left=$row[$field]; $right=$pattern[$field];
                    if (in_array($field,['start_time','end_time'],true)) $left=substr($left,0,5);
                    if ($field==='commission_value' && $left!==null && $right!==null) { $left=(float)$left; $right=(float)$right; }
                    if (($left===null)!==($right===null) || (string)$left!==(string)$right) $changed=true;
                }
                if (count($old)!==count($fees)) $changed=true;
                foreach ($fees as $sid=>$fee) if (!isset($old[$sid]) || abs((float)$old[$sid]['fee_amount']-$fee)>0.005) $changed=true;
                if (!$changed) { $unchanged++; continue; }
                $locked=$row['status']!=='SCHEDULED' || strtotime($row['lesson_date'].' '.$row['start_time'])<=time()
                    || $row['commission_status']!=='UNPAID' || !empty($row['commission_proof_path']);
                foreach ($old as $sid=>$en) {
                    if ($en['payment_status']!=='UNPAID' || !empty($en['proof_path'])) $locked=true;
                    // Removing a billed student would orphan their transaction.
                    if (!isset($fees[$sid]) && isset($billing[$sid])) $locked=true;
                }
                foreach ($billing as $bill) if ($bill['status']!=='UNPAID' || !empty($bill['proof_path'])) $locked=true;
                if ($locked) { $protected++; $issues[]=$date.': existing lesson or payment history protected.'; continue; }
            } else {
                // Do not add a second occurrence when matching is ambiguous.
                $ambiguous=false;
                foreach ($existing as $j=>$other) if (!isset($used[$j]) && date('o-W',strtotime($other['lesson_date']))===date('o-W',strtotime($date))) $ambiguous=true;
                if ($ambiguous) { $protected++; $issues[]=$date.': ambiguous existing class; review manually.'; continue; }
            }
            try {
                // An admin copying schedules may override declared weekly hours.
                // Actual teacher/student overlaps and academy hours remain mandatory.
                ClassService::assertAvailable($db,$lessonsManager,$date,$pattern['start_time'],$pattern['end_time'],$pattern['teacher_id'],array_keys($fees),$row ? [(int)$row['lesson_id']] : [], enforceWeeklyAvailability: false);
            } catch (ClassConflictException $e) {
                $conflicts++; $issues[]=$e->getMessage(); continue;
            }
            if ($row) {
                $lessonId=(int)$row['lesson_id'];
                $updateStmt->execute([$date,$pattern['start_time'],$pattern['end_time'],$pattern['teacher_id'],$pattern['title'],$pattern['course_id'],$pattern['commission_type'],$pattern['commission_value'],$lessonId]);
                foreach ($old as $sid=>$en) if (!isset($fees[$sid])) $removeStmt->execute([$lessonId,$sid]);
                $updated++;
            } else {
                $lessonId=$lessonsManager->createLesson($pattern+['status'=>'SCHEDULED','recurrence_group'=>$groupId]);
                if ($pattern['course_id']!==null) {
                    $q=$db->prepare('UPDATE lessons SET course_id=? WHERE lesson_id=?');
                    $q->execute([$pattern['course_id'],$lessonId]);
                }
                $created++;
            }
            foreach ($fees as $sid=>$fee) {
                $lessonsManager->addEnrollment($lessonId,(int)$sid,$fee);
                if ($pattern['course_id']!==null) $rosterLink->execute([$pattern['course_id'],$sid]);
            }
            // Count warnings only for successfully created/updated occurrences.
            // An empty availability remains unrestricted, as in the old copy rules.
            if ($pattern['teacher_id'] !== null) {
                $availability = $lessonsManager->getTeacherAvailability($pattern['teacher_id']);
                if ($availability !== [] && !TeacherEligibility::covers($availability,$date,$pattern['start_time'],$pattern['end_time'])) {
                    $availabilityWarningCount++;
                    $availabilityWarnings[] = $date . ' · ' . ($pattern['title'] ?: 'Class') . ' · '
                        . $pattern['start_time'] . '–' . $pattern['end_time'] . ' · Teacher #' . $pattern['teacher_id'];
                }
            }
        }
    }
    $db->commit();
    echo json_encode(['success'=>true,'data'=>[
        'created'=>$created,'updated'=>$updated,'unchanged'=>$unchanged,
        'protected'=>$protected,'conflicts'=>$conflicts,'retained'=>$retained,
        'availability_warning_count'=>$availabilityWarningCount,
        'availability_warnings'=>array_slice($availabilityWarnings,0,10),
        'skipped'=>$unchanged+$protected+$conflicts,'issues'=>array_slice(array_values(array_unique($issues)),0,10)
    ]]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(500);
    copy_classes_error('Unable to copy class schedules.');
}
