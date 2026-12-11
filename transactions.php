<?php
// Transactions: per-student-per-lesson rows with totals, role-scoped.
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/monthly-commission.php';

$user = current_user();
if (!$user) {
    redirect_to('account.php?mode=login');
}
$role = normalize_role($user['role'] ?? 'GUEST');
if (!in_array($role, ['ADMIN', 'TEACHER', 'STUDENT'], true)) {
    redirect_to('account.php');
}

$txAvailable = ($lessonsManager !== null);
$loadError = $txAvailable ? null : 'Transaction tables are missing. Import database/psm_lessons.sql, then reload.';

// ---- filters (function.md §4: months multi-select replaces the time range) ----
$multiMonthMode = isset($_GET['multi_months']) && (string) $_GET['multi_months'] === '1';
$monthsRaw = $_GET['months'] ?? [];
if (!is_array($monthsRaw)) {
    $monthsRaw = [$monthsRaw];
}
$months = [];
foreach ($monthsRaw as $m) {
    $m = trim((string) $m);
    if (preg_match('/^\d{4}-\d{2}$/', $m) === 1) {
        $months[] = $m;
    }
}
$months = array_values(array_unique($months));
$curYm = date('Y-m');
$stripYear = trim($_GET['year'] ?? date('Y'));
if (preg_match('/^\d{4}$/', $stripYear) !== 1 || (int) $stripYear < 2000 || (int) $stripYear > 2100) {
    $stripYear = date('Y');
}
if ($months === []) {
    $months = [$stripYear === date('Y') ? $curYm : $stripYear . '-01']; // default: current month, else January
}
$lessonStatus = strtoupper(trim($_GET['lesson_status'] ?? ''));
$payStatus = strtoupper(trim($_GET['payment'] ?? ''));
$teacherFilter = (int) ($_GET['teacher_id'] ?? 0);
$lessonFilter = (int) ($_GET['lesson_id'] ?? 0);
$studentFilter = (int) ($_GET['student_id'] ?? 0);
$courseFilter = $role === 'ADMIN' ? (int) ($_GET['course_id'] ?? 0) : 0;
if (!in_array($lessonStatus, ['SCHEDULED', 'COMPLETED', 'CANCELLED'], true)) {
    $lessonStatus = '';
}
if (!in_array($payStatus, ['UNPAID', 'PENDING', 'PAID'], true)) {
    $payStatus = '';
}
// Keep completed payments in the student's own history. Teachers must never
// filter by a student's payment status (it would expose private information).
$commissionFilter = $role !== 'STUDENT' ? strtoupper(trim(is_string($_GET['commission'] ?? null) ? $_GET['commission'] : '')) : '';
if (!in_array($commissionFilter, ['UNPAID','PENDING','PAID','MIXED'], true)) $commissionFilter = '';
if ($role === 'STUDENT') $lessonStatus = '';
if ($role === 'TEACHER') $payStatus = '';

$rows = [];
$combos = [];
$totals = ['fee' => 0.0, 'paid' => 0.0, 'lessons' => 0, 'comm_due' => 0.0, 'comm_paid' => 0.0];
$incompleteLessons = [];
$defaultCommission = ['PERCENT', 0.0];
$teachers = [];
$students = [];
$courseOptions = [];
$studentFilterName = null;

if ($txAvailable && is_database_connected()) {
    try {
        $db = db();
        // Issue 32: keep statuses current before listing.
        $lessonsManager->autoCompletePast();
        $stmt = $db->query("SELECT user_id, username FROM users WHERE role = 'TEACHER' ORDER BY username ASC");
        $courseOptions = $db->query("SELECT course_id, course_name FROM courses ORDER BY course_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $teachers = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $stmt = $db->query("SELECT user_id, username FROM users WHERE role = 'STUDENT' ORDER BY username ASC");
        $students = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($studentFilter > 0) {
            $stmt = $db->prepare('SELECT username FROM users WHERE user_id = :id AND role = \'STUDENT\' LIMIT 1');
            $stmt->execute(['id' => $studentFilter]);
            $studentFilterName = $stmt->fetchColumn();
            if ($studentFilterName === false) {
                $studentFilterName = null;
                $studentFilter = 0;
            }
        }
        $defaultCommission = $lessonsManager->getDefaultCommission();

        $where = [];
        $params = [];
        $monthHolders = [];
        foreach ($months as $i => $m) {
            $monthHolders[] = ':month' . $i;
            $params['month' . $i] = $m;
        }
        $where[] = 'SUBSTR(l.lesson_date, 1, 7) IN (' . implode(',', $monthHolders) . ')';
        if ($role === 'TEACHER') {
            $where[] = 'l.teacher_id = :me';
            $params['me'] = (int) $user['user_id'];
        } elseif ($role === 'STUDENT') {
            // Students always see only their own rows, whatever the URL carries.
            $where[] = 'e.student_id = :me';
            $params['me'] = (int) $user['user_id'];
        } elseif ($teacherFilter > 0) {
            $where[] = 'l.teacher_id = :tfilter';
            $params['tfilter'] = $teacherFilter;
        }
        // Issue 62: filter to one student's transactions (admin/teacher scope applies above).
        if ($role !== 'STUDENT' && $studentFilter > 0) {
            $where[] = 'e.student_id = :sfilter';
            $params['sfilter'] = $studentFilter;
        }
        if ($role === 'ADMIN' && $courseFilter > 0) {
            $where[] = "(l.course_id = :course_filter OR (l.course_id IS NULL AND l.title = (SELECT course_name FROM courses WHERE course_id = :course_title_filter LIMIT 1)))";
            $params['course_filter'] = $courseFilter;
            $params['course_title_filter'] = $courseFilter;
        }
        if ($payStatus !== '') {
            // Payment now lives on monthly records: keep combos having one in this state.
            $where[] = "EXISTS (SELECT 1 FROM monthly_fees mfq WHERE mfq.student_id = e.student_id AND mfq.month = SUBSTR(l.lesson_date, 1, 7) AND COALESCE(mfq.recurrence_group, '') = COALESCE(l.recurrence_group, '') AND mfq.status = :pstatus)";
            $params['pstatus'] = $payStatus;
        }
        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $sql = "SELECT l.recurrence_group AS g, l.lesson_id, l.lesson_date, l.title, l.course_id, c.course_name, l.start_time, l.end_time,
                       l.teacher_id, l.commission_type, l.commission_value, l.commission_status, l.status AS lesson_status,
                       l.commission_proof_path, tu.username AS teacher_name,
                       e.enrollment_id, e.student_id, su.username AS student_name,
                       e.fee_amount, e.payment_status, e.proof_path,
                       mf.fee_id, mf.amount AS mamount, mf.status AS mstatus, mf.proof_path AS mproof
                FROM lesson_enrollments e
                INNER JOIN lessons l ON l.lesson_id = e.lesson_id
                INNER JOIN users su ON su.user_id = e.student_id
                LEFT JOIN users tu ON tu.user_id = l.teacher_id
                LEFT JOIN courses c ON c.course_id = l.course_id
                LEFT JOIN monthly_fees mf ON mf.student_id = e.student_id
                    AND mf.month = SUBSTR(l.lesson_date, 1, 7)
                    AND COALESCE(mf.recurrence_group, '') = COALESCE(l.recurrence_group, '')
                $whereSql ORDER BY SUBSTR(l.lesson_date, 1, 7), l.recurrence_group, su.username, l.lesson_date";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Collapse to one row per student x class x month.
        $combos = [];
        foreach ($rows as $r) {
            $g = (string) ($r['g'] ?? '');
            $m = substr((string) $r['lesson_date'], 0, 7);
            $sid = (int) $r['student_id'];
            $key = $m . '|' . ($g !== '' ? 'G' . $g : 'GEN') . '|' . $sid;
            if (!isset($combos[$key])) {
                $combos[$key] = [
                    'month' => $m, 'g' => $g, 'sid' => $sid, 'sname' => (string) $r['student_name'],
                    'lessons' => [], 'titles' => [], 'courses' => [], 'teachers' => [], 'tids' => [], 'comm' => [],
                    'fee_id' => null, 'amount' => null, 'mstatus' => null, 'mproof' => null,
                    'enrollment_id' => null, 'cproof' => null, 'proof_lesson_id' => null,
                ];
            }
            $c = &$combos[$key];
            $lid = (int) $r['lesson_id'];
            $c['lessons'][$lid] = [
                'date' => substr((string) $r['lesson_date'], 0, 10),
                'status' => (string) $r['lesson_status'],
                'cstatus' => (string) ($r['commission_status'] ?? ''),
                'cproof' => $r['commission_proof_path'],
                'proof' => $r['proof_path'],
                'start' => substr((string) $r['start_time'], 0, 5),
                'end' => substr((string) $r['end_time'], 0, 5),
            ];
            if ($c['enrollment_id'] === null) $c['enrollment_id'] = (int) $r['enrollment_id'];
            if (!empty($r['commission_proof_path']) && empty($c['cproof'])) {
                $c['cproof'] = (string) $r['commission_proof_path'];
                $c['proof_lesson_id'] = $lid;
            } elseif ($c['proof_lesson_id'] === null) {
                $c['proof_lesson_id'] = $lid;
            }
            $t = trim((string) ($r['title'] ?? ''));
            if ($t !== '') {
                $c['titles'][$t] = ($c['titles'][$t] ?? 0) + 1;
            }
            $courseName = trim((string) ($r['course_name'] ?? ''));
            if ($courseName === '' && empty($r['course_id']) && $t !== '') {
                $legacyCourseStmt = $db->prepare('SELECT course_name FROM courses WHERE course_name = :title LIMIT 1');
                $legacyCourseStmt->execute(['title' => $t]);
                $courseName = (string) ($legacyCourseStmt->fetchColumn() ?: '');
            }
            if ($courseName !== '') {
                $c['courses'][$courseName] = ($c['courses'][$courseName] ?? 0) + 1;
            }
            $tn = trim((string) ($r['teacher_name'] ?? ''));
            if ($tn !== '') {
                $c['teachers'][$tn] = ($c['teachers'][$tn] ?? 0) + 1;
                $c['tids'][$tn] = $r['teacher_id'] !== null ? (int) $r['teacher_id'] : 0;
            }
            $ck = strtoupper(trim((string) ($r['commission_type'] ?? ''))) . '|' . trim((string) ($r['commission_value'] ?? ''));
            $c['comm'][$ck] = ($c['comm'][$ck] ?? 0) + 1;
            if ($c['fee_id'] === null && $r['fee_id'] === null) $c['amount'] = max((float)($c['amount'] ?? 0),(float)$r['fee_amount']);
            if ($r['fee_id'] !== null) {
                $c['fee_id'] = (int) $r['fee_id'];
                $c['amount'] = (float) $r['mamount'];
                $c['mstatus'] = (string) $r['mstatus'];
                $c['mproof'] = $r['mproof'];
            }
            unset($c);
        }
        // Lesson-status and single-lesson drill filters apply per combo.
        foreach ($combos as $key => $c) {
            if ($lessonStatus !== '') {
                $hit = false;
                foreach ($c['lessons'] as $li) {
                    if ($li['status'] === $lessonStatus) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    unset($combos[$key]);
                    continue;
                }
            }
            if ($lessonFilter > 0 && !isset($c['lessons'][$lessonFilter])) {
                unset($combos[$key]);
            }
        }
        // Monthly records without enrollment coverage stay visible too.
        try {
            $ows = [];
            $op = [];
            $omh = [];
            foreach ($months as $i => $m) {
                $omh[] = ':omonth' . $i;
                $op['omonth' . $i] = $m;
            }
            $ows[] = 'mf.month IN (' . implode(',', $omh) . ')';
            if ($role === 'TEACHER') {
                $ows[] = "EXISTS (SELECT 1 FROM lesson_enrollments e2 INNER JOIN lessons l2 ON l2.lesson_id = e2.lesson_id WHERE e2.student_id = mf.student_id AND SUBSTR(l2.lesson_date, 1, 7) = mf.month AND l2.teacher_id = :ome)";
                $op['ome'] = (int) $user['user_id'];
            } elseif ($role === 'STUDENT') {
                $ows[] = 'mf.student_id = :ome';
                $op['ome'] = (int) $user['user_id'];
            } elseif ($studentFilter > 0) {
                $ows[] = 'mf.student_id = :osf';
                $op['osf'] = $studentFilter;
            }
            $orphanWanted = ($lessonStatus === '' && $lessonFilter <= 0);
            if ($payStatus !== '') {
                $ows[] = 'mf.status = :opstatus';
                $op['opstatus'] = $payStatus;
            }
            if ($orphanWanted) {
            $ostmt = $db->prepare(
                'SELECT mf.fee_id, mf.student_id, su.username AS student_name, mf.month,
                        mf.recurrence_group AS g, mf.amount, mf.status, mf.proof_path
                 FROM monthly_fees mf
                 INNER JOIN users su ON su.user_id = mf.student_id
                 LEFT JOIN lesson_enrollments e ON e.student_id = mf.student_id
                 LEFT JOIN lessons l ON l.lesson_id = e.lesson_id
                     AND SUBSTR(l.lesson_date, 1, 7) = mf.month
                     AND COALESCE(l.recurrence_group, \'\') = COALESCE(mf.recurrence_group, \'\')
                 WHERE ' . implode(' AND ', $ows) . '
                 GROUP BY mf.fee_id HAVING COUNT(l.lesson_id) = 0'
            );
            $ostmt->execute($op);
            foreach ($ostmt->fetchAll(PDO::FETCH_ASSOC) as $orow) {
                $og = (string) ($orow['g'] ?? '');
                $okey = $orow['month'] . '|' . ($og !== '' ? 'G' . $og : 'GEN') . '|' . (int) $orow['student_id'];
                if (isset($combos[$okey])) {
                    continue;
                }
                $combos[$okey] = [
                    'month' => (string) $orow['month'], 'g' => $og, 'sid' => (int) $orow['student_id'],
                    'sname' => (string) $orow['student_name'], 'lessons' => [], 'titles' => [], 'courses' => [],
                    'teachers' => [], 'tids' => [], 'comm' => [],
                    'fee_id' => (int) $orow['fee_id'], 'amount' => (float) $orow['amount'],
                    'mstatus' => (string) $orow['status'], 'mproof' => $orow['proof_path'],
                    'enrollment_id' => null, 'cproof' => null, 'proof_lesson_id' => null,
                ];
            }
            }
        } catch (Throwable $e) {
            // Orphan visibility is best-effort; enrollment combos already loaded.
        }

        // Calculate commission per lesson using each student's saved monthly fee,
        // regardless of whether the student's transaction is PAID or UNPAID.
        // Commission due is separate from the student's payment status.
        // Distribute the monthly amount across lessons according to each lesson fee.
        $commissionByMonthGroup = [];
        $commissionMonths = array_values(array_unique($months));
        if ($commissionMonths !== []) {
            $commissionHolders = [];
            $commissionParams = [];
            foreach ($commissionMonths as $i => $commissionMonth) {
                $commissionHolders[] = ':commission_month_' . $i;
                $commissionParams['commission_month_' . $i] = $commissionMonth;
            }
            $commissionSql = "SELECT l.lesson_id, l.lesson_date, l.recurrence_group AS g, l.teacher_id,
                                     l.commission_type, l.commission_value,
                                     e.student_id, mf.amount AS fee_amount,
                                     mf.amount AS monthly_amount, mf.status AS monthly_status
                              FROM lessons l
                              INNER JOIN lesson_enrollments e ON e.lesson_id = l.lesson_id
                              INNER JOIN monthly_fees mf ON mf.student_id = e.student_id
                                  AND mf.month = SUBSTR(l.lesson_date, 1, 7)
                                  AND COALESCE(mf.recurrence_group, '') = COALESCE(l.recurrence_group, '')
                              WHERE SUBSTR(l.lesson_date, 1, 7) IN (" . implode(',', $commissionHolders) . ")";
            if ($role === 'TEACHER') {
                $commissionSql .= ' AND l.teacher_id = :commission_teacher';
                $commissionParams['commission_teacher'] = (int) $user['user_id'];
            }
            $commissionStmt = $db->prepare($commissionSql);
            $commissionStmt->execute($commissionParams);
            $commissionRows = $commissionStmt->fetchAll(PDO::FETCH_ASSOC);

            $studentFeeTotals = [];
            $lessonCounts = [];
            $commissionLessons = [];
            foreach ($commissionRows as $commissionRow) {
                $commissionMonth = substr((string) $commissionRow['lesson_date'], 0, 7);
                $commissionGroup = (string) ($commissionRow['g'] ?? '');
                $groupKey = $commissionMonth . '|' . $commissionGroup;
                $studentKey = $groupKey . '|' . (int) $commissionRow['student_id'];
                $lessonKey = $groupKey . '|' . (int) $commissionRow['lesson_id'];
                $studentFeeTotals[$studentKey] = ($studentFeeTotals[$studentKey] ?? 0.0) + max(0.0, (float) $commissionRow['fee_amount']);
                $commissionLessons[$lessonKey] = $commissionRow;
                $lessonCounts[$groupKey][$lessonKey] = true;
            }
            $lessonPaidBases = [];
            $commissionRateSets = [];
            foreach ($commissionRows as $commissionRow) {
                $commissionMonth = substr((string) $commissionRow['lesson_date'], 0, 7);
                $commissionGroup = (string) ($commissionRow['g'] ?? '');
                $groupKey = $commissionMonth . '|' . $commissionGroup;
                $studentKey = $groupKey . '|' . (int) $commissionRow['student_id'];
                $lessonKey = $groupKey . '|' . (int) $commissionRow['lesson_id'];
                $studentBase = (float) ($studentFeeTotals[$studentKey] ?? 0.0);
                $monthlyAmount = max(0.0, (float) $commissionRow['monthly_amount']);
                $basis = $studentBase > 0
                    ? $monthlyAmount * max(0.0, (float) $commissionRow['fee_amount']) / $studentBase
                    : $monthlyAmount / max(1, count($lessonCounts[$groupKey] ?? []));
                $lessonPaidBases[$lessonKey] = ($lessonPaidBases[$lessonKey] ?? 0.0) + $basis;
            }
            $percentBasesByRate = [];
            foreach ($commissionLessons as $lessonKey => $commissionRow) {
                $paidBasis = (float) ($lessonPaidBases[$lessonKey] ?? 0.0);
                if ($paidBasis <= 0) continue;
                [$commissionType, $commissionValue] = $lessonsManager->resolveCommission(
                    $commissionRow['teacher_id'] !== null ? (int) $commissionRow['teacher_id'] : null,
                    $commissionRow['commission_type'],
                    $commissionRow['commission_value'], $paidBasis
                );
                $commissionMonth = substr((string) $commissionRow['lesson_date'], 0, 7);
                $commissionGroup = (string) ($commissionRow['g'] ?? '');
                $groupKey = $commissionMonth . '|' . $commissionGroup;
                $rateKey = $commissionType . '|' . number_format((float) $commissionValue, 2, '.', '');
                $commissionRateSets[$groupKey][$rateKey] = [$commissionType, (float) $commissionValue];
                if ($commissionType === 'PERCENT') {
                    // Sum the fee bases first, then round the percentage once per rate/month/group.
                    $percentBasesByRate[$groupKey][$rateKey] = ($percentBasesByRate[$groupKey][$rateKey] ?? 0.0) + $paidBasis;
                } else {
                    // Fixed commission is charged per lesson, so keep each lesson payout separate.
                    $commissionByMonthGroup[$groupKey] = ($commissionByMonthGroup[$groupKey] ?? 0.0)
                        + $lessonsManager->commissionPayout($commissionType, (float) $commissionValue, $paidBasis);
                }
            }
            foreach ($percentBasesByRate as $groupKey => $rates) {
                foreach ($rates as $rateKey => $totalBasis) {
                    [$commissionType, $commissionValue] = $commissionRateSets[$groupKey][$rateKey];
                    $commissionByMonthGroup[$groupKey] = ($commissionByMonthGroup[$groupKey] ?? 0.0)
                        + $lessonsManager->commissionPayout($commissionType, (float) $commissionValue, (float) $totalBasis);
                }
            }
            foreach ($combos as $comboKey => $combo) {
                $comboGroupKey = $combo['month'] . '|' . $combo['g'];
                $rates = array_values($commissionRateSets[$comboGroupKey] ?? []);
                if (count($rates) === 1) {
                    $combos[$comboKey]['rate'] = $rates[0];
                } elseif (count($rates) > 1) {
                    $combos[$comboKey]['rate_label'] = 'Mixed rates';
                }
            }
        }

        // Finalize display fields + header totals from monthly records.
        $seenFee = [];
        $seriesPaid = [];
        $seriesDue = [];
        foreach ($combos as $key => $c) {
            if (!empty($c['courses'])) {
                arsort($c['courses']);
                $combos[$key]['course_name'] = implode(', ', array_keys($c['courses']));
            } else {
                $combos[$key]['course_name'] = '';
            }
            if ($combos[$key]['course_name'] !== '') {
                $combos[$key]['dname'] = $combos[$key]['course_name'];
            } elseif (!empty($c['titles'])) {
                arsort($c['titles']);
                $combos[$key]['dname'] = (string) array_key_first($c['titles']);
            } else {
                $combos[$key]['dname'] = $c['g'] !== '' ? 'Series #' . substr($c['g'], 0, 8) : 'One-off lessons';
            }
            $combos[$key]['lesson_title'] = '';
            if (!empty($c['titles'])) {
                arsort($c['titles']);
                $candidateTitle = (string) array_key_first($c['titles']);
                if ($candidateTitle !== $combos[$key]['dname']) $combos[$key]['lesson_title'] = $candidateTitle;
            }
            $tname = 'Unassigned';
            $tid = 0;
            if (!empty($c['teachers'])) {
                arsort($c['teachers']);
                $tname = (string) array_key_first($c['teachers']);
                $tid = (int) ($c['tids'][$tname] ?? 0);
            }
            $combos[$key]['tname'] = $tname;
            $combos[$key]['tid'] = $tid;
            $ctype = '';
            $cvalue = '';
            if (!empty($c['comm'])) {
                arsort($c['comm']);
                $parts = explode('|', (string) array_key_first($c['comm']), 2);
                $ctype = $parts[0] ?? '';
                $cvalue = $parts[1] ?? '';
            }
            $combos[$key]['ctype'] = $ctype;
            $combos[$key]['cvalue'] = $cvalue;
            [$rct, $rcv] = $lessonsManager->resolveCommission($tid > 0 ? $tid : null, $ctype !== '' ? $ctype : null, $cvalue !== '' ? $cvalue : null);
            $combos[$key]['rate'] = [$rct, (float) $rcv];
            $combos[$key]['commission_type_label'] = strtoupper((string) $rct) === 'FIXED' ? 'Fixed' : 'Percentage';
            if ($c['fee_id'] !== null && !isset($seenFee[$c['fee_id']])) {
                $seenFee[$c['fee_id']] = true;
                $totals['fee'] += (float) $c['amount'];
                if ($c['mstatus'] === 'PAID') {
                    $totals['paid'] += (float) $c['amount'];
                    $seriesPaid[$c['month'] . '|' . $c['g']] = ($seriesPaid[$c['month'] . '|' . $c['g']] ?? 0.0) + (float) $c['amount'];
                }
            }
        }
        foreach ($combos as $key => $c) {
            $skey = $c['month'] . '|' . $c['g'];
            $due = (float) ($commissionByMonthGroup[$skey] ?? 0.0);
            $combos[$key]['due'] = $due;
            if (!isset($seriesDue[$skey])) {
                $seriesDue[$skey] = $due;
                $totals['comm_due'] += $due;
                $open = false;
                foreach ($combos as $c2) {
                    if ($c2['month'] . '|' . $c2['g'] !== $skey) {
                        continue;
                    }
                    foreach ($c2['lessons'] as $li) {
                        if ($li['cstatus'] !== 'PAID') {
                            $open = true;
                            break 2;
                        }
                    }
                }
                $seriesDue[$skey . '_open'] = $open;
                if (!$open) {
                    $totals['comm_paid'] += $due;
                }
            }
            $combos[$key]['series_paid'] = !($seriesDue[$skey . '_open'] ?? false);
            if (($c['mstatus'] ?? null) !== 'PAID' || ($seriesDue[$skey . '_open'] ?? false)) {
                $incompleteLessons[$key] = true;
            }
        }
        uasort($combos, function ($a, $b) {
            $c = strcmp($a['month'], $b['month']);
            if ($c !== 0) {
                return $c;
            }
            $c = strcmp($a['dname'] ?? '', $b['dname'] ?? '');
            if ($c !== 0) {
                return $c;
            }
            return strcmp($a['sname'], $b['sname']);
        });
        $totals['lessons'] = count(array_unique(array_map(function ($c) {
            return $c['month'] . '|' . $c['g'];
        }, $combos)));

    } catch (Throwable $e) {
        $loadError = 'Transaction data could not be loaded. Confirm database/psm_lessons.sql has been imported.';
        $rows = [];
    }
}

// Month strip aggregates (status colors), role-scoped like the rows.
// Incomplete = unpaid fees, paid-without-proof, or unpaid commission.
$monthStats = [];
if ($txAvailable && is_database_connected()) {
    try {
        $swhere = ['l.lesson_date >= :sy0', 'l.lesson_date <= :sy1'];
        $sparams = ['sy0' => $stripYear . '-01-01', 'sy1' => $stripYear . '-12-31'];
        if ($role === 'TEACHER') {
            $swhere[] = 'l.teacher_id = :sme';
            $sparams['sme'] = (int) $user['user_id'];
        } elseif ($role === 'STUDENT') {
            $swhere[] = 'e.student_id = :sme';
            $sparams['sme'] = (int) $user['user_id'];
        } else {
            if ($teacherFilter > 0) {
                $swhere[] = 'l.teacher_id = :stf';
                $sparams['stf'] = $teacherFilter;
            }
            if ($studentFilter > 0) {
                $swhere[] = 'e.student_id = :ssf';
                $sparams['ssf'] = $studentFilter;
            }
        }
        $stmt = db()->prepare(
            "SELECT m,SUM(unpaid) AS unpaid,SUM(paid_noproof) AS paid_noproof,SUM(comm_open) AS comm_open FROM (
             SELECT LEFT(l.lesson_date,7) AS m,e.student_id,COALESCE(l.recurrence_group,'') AS g,
                    MAX(CASE WHEN mf.status<>'PAID' THEN mf.amount ELSE 0 END) AS unpaid,
                    MAX(CASE WHEN mf.status='PAID' AND COALESCE(mf.proof_path,'')='' THEN 1 ELSE 0 END) AS paid_noproof,
                    MAX(CASE WHEN l.commission_status IS NULL OR l.commission_status<>'PAID' THEN 1 ELSE 0 END) AS comm_open
             FROM lesson_enrollments e JOIN lessons l ON l.lesson_id=e.lesson_id
             LEFT JOIN monthly_fees mf ON mf.student_id=e.student_id AND mf.month=LEFT(l.lesson_date,7) AND COALESCE(mf.recurrence_group,'')=COALESCE(l.recurrence_group,'')
             WHERE " . implode(' AND ', $swhere) . " GROUP BY m,e.student_id,g) fees GROUP BY m"
        );
        $stmt->execute($sparams);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $monthStats[(string) $mr['m']] = [
                'unpaid' => (float) $mr['unpaid'],
                'paid_noproof' => (int) $mr['paid_noproof'],
                'comm_open' => (int) $mr['comm_open'],
            ];
        }
    } catch (Throwable $e) {
        $monthStats = [];
    }
}

// Shared status control for both monthly payments and commission proofs.
function txn_proof_control(string $kind, int $id, string $state, ?string $proof, bool $canUpload, bool $canReview): void
{
    $state = in_array($state,['UNPAID','PENDING','PAID'],true) ? $state : 'UNPAID';
    $label = $state==='PAID' ? 'Completed' : ($state==='PENDING' ? 'Pending' : 'Unpaid');
    $class = $state==='PAID' ? 'is-paid' : ($state==='PENDING' ? 'is-pending' : 'is-unpaid');
    $target = $kind==='MONTHLY_FEE' ? 'data-feeid' : 'data-lesson';
    $attrs = ' data-kind="'.e($kind).'" '.$target.'="'.$id.'"';
    ?>
    <div class="txn-status-row <?= e($class) ?>">
        <?php if (!$id): ?>
            <span class="txn-status-label is-neutral">Not billed</span>
        <?php elseif ($state==='UNPAID' && $canUpload): ?>
            <button type="button" class="txn-status-label is-clickable" data-status-upload title="Upload proof" aria-label="Unpaid — upload proof">Unpaid <?= psm_icon('upload') ?></button>
            <?php if ($kind==='MONTHLY_FEE'): ?>
                <input type="file" hidden data-mproof-upload data-feeid="<?= $id ?>" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf">
            <?php else: ?>
                <input type="file" hidden data-txn-upload="COMMISSION" data-lesson="<?= $id ?>" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf">
            <?php endif; ?>
        <?php elseif ($proof && $state!=='UNPAID'): ?>
            <a class="txn-status-label is-clickable" href="<?= e(url_path('api/view_proof.php?file='.rawurlencode(basename($proof)))) ?>" target="_blank" rel="noopener" title="Open proof"><?= e($label) ?> <?= psm_icon('external') ?></a>
        <?php else: ?>
            <span class="txn-status-label"><?= e($label) ?></span>
        <?php endif; ?>
        <?php if ($id && $state==='PENDING' && $proof && $canReview): ?>
            <button type="button" class="txn-status-action is-approve" data-proof-review="APPROVE"<?= $attrs ?> title="Approve proof" aria-label="Approve proof"><?= psm_icon('check') ?></button>
        <?php endif; ?>
        <?php if ($id && $state==='PENDING' && ($canReview || $canUpload)): ?>
            <button type="button" class="txn-status-action is-cancel" data-proof-review="<?= $canReview ? 'REJECT' : 'WITHDRAW' ?>"<?= $attrs ?> title="Cancel pending proof" aria-label="Cancel pending proof"><?= psm_icon('close') ?></button>
        <?php elseif ($id && $state==='PAID' && $canReview): ?>
            <button type="button" class="txn-status-action is-cancel" data-proof-review="REVOKE"<?= $attrs ?> title="Cancel completed payment" aria-label="Cancel completed payment"><?= psm_icon('close') ?></button>
        <?php endif; ?>
    </div>
    <?php
}

function txn_qs(array $overrides): string
{
    global $months, $multiMonthMode, $stripYear, $role;
    $base = [
        'year' => $stripYear,
        'multi_months' => $multiMonthMode ? '1' : '',
        'lesson_status' => $_GET['lesson_status'] ?? '',
        'payment' => $role === 'TEACHER' ? '' : ($_GET['payment'] ?? ''),
        'commission' => $role !== 'STUDENT' ? ($_GET['commission'] ?? '') : '',
        'teacher_id' => $_GET['teacher_id'] ?? '',
        'lesson_id' => $_GET['lesson_id'] ?? '',
        'student_id' => $_GET['student_id'] ?? '',
        'course_id' => $_GET['course_id'] ?? '',
        'sort' => $_GET['sort'] ?? 'lesson_date',
        'order' => $_GET['order'] ?? 'DESC',
        'months' => $months,
    ];
    $q = array_merge($base, $overrides);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null) {
            unset($q[$k]);
        }
    }
    return http_build_query($q);
}

// Month clicks select one month by default, or toggle months in multi-select mode.
function txn_qs_months(string $toggle): string
{
    global $months, $multiMonthMode;
    if (!$multiMonthMode) {
        return txn_qs(['months' => [$toggle], 'multi_months' => '']);
    }
    $cur = is_array($months) ? $months : [];
    if (in_array($toggle, $cur, true)) {
        if (count($cur) > 1) {
            $cur = array_values(array_diff($cur, [$toggle]));
        }
    } else {
        $cur[] = $toggle;
        sort($cur);
    }
    return txn_qs(['months' => $cur, 'multi_months' => '1']);
}

include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(BASE_URL . 'assets/css/admin.css?v=' . filemtime(__DIR__ . '/assets/css/admin.css')); ?>">
<link rel="stylesheet" href="<?= e(BASE_URL . 'assets/css/transactions.css?v=' . filemtime(__DIR__ . '/assets/css/transactions.css')); ?>">

<div class="txn-wrap">
    <div class="txn-page-header">
        <div class="txn-page-title">
            <p class="eyebrow">Finance</p>
            <h1 style="margin:0;">Transactions</h1>
        </div>
        <div class="txn-months txn-months-header">
            <div class="txn-months-now">
                <a class="txn-year-nav" href="<?= e(url_path('transactions.php?' . txn_qs(['year' => (string) max(2000, (int) $stripYear - 1), 'months' => [], 'multi_months' => $multiMonthMode ? '1' : '']))) ?>" aria-label="Previous year">‹</a>
                <strong class="txn-year-label"><?= e($stripYear) ?></strong>
                <a class="txn-year-nav" href="<?= e(url_path('transactions.php?' . txn_qs(['year' => (string) min(2100, (int) $stripYear + 1), 'months' => [], 'multi_months' => $multiMonthMode ? '1' : '']))) ?>" aria-label="Next year">›</a>
                <div class="txn-month-mode" role="group" aria-label="Month selection mode">
                    <a class="txn-mode-choice<?= !$multiMonthMode ? ' is-active' : '' ?>" aria-pressed="<?= !$multiMonthMode ? 'true' : 'false' ?>" href="<?= e(url_path('transactions.php?' . txn_qs(['multi_months'=>'','months'=>[in_array($curYm,$months,true) ? $curYm : ($months[0] ?? $curYm)]]))) ?>">Single</a>
                    <a class="txn-mode-choice<?= $multiMonthMode ? ' is-active' : '' ?>" aria-pressed="<?= $multiMonthMode ? 'true' : 'false' ?>" href="<?= e(url_path('transactions.php?' . txn_qs(['multi_months'=>'1']))) ?>">Multiple</a>
                </div>
            </div>
            <div class="txn-month-controls">
                <div class="txn-month-row<?= $multiMonthMode ? ' is-multiple' : '' ?>" role="group" aria-label="<?= $multiMonthMode ? 'Select multiple months' : 'Select one month' ?>">
                    <?php foreach (range(1, 12) as $mm): ?>
                        <?php
                        $mkey = sprintf('%04d-%02d', (int) $stripYear, $mm);
                        $msel = in_array($mkey, $months, true);
                        $mst = $monthStats[$mkey] ?? null;
                        $bad = $mst !== null && ($role === 'STUDENT'
                    ? (float) $mst['unpaid'] > 0
                    : ($role === 'TEACHER'
                        ? (int) $mst['comm_open'] > 0
                        : ((float) $mst['unpaid'] > 0 || (int) $mst['paid_noproof'] > 0 || (int) $mst['comm_open'] > 0)));
                        $mcls = $mkey >= $curYm ? 'is-grey' : ($bad ? 'is-red' : 'is-green');
                        ?>
                        <?php $monthLabel = date('M', mktime(0, 0, 0, $mm, 1)); ?>
                        <a aria-label="<?= e($monthLabel . ' ' . $stripYear . ($msel ? ', selected' : ', not selected')) ?>" class="txn-month<?= $msel ? ' is-selected' : '' ?><?= $mkey === $curYm ? ' is-now' : '' ?> <?= $mcls ?>" href="<?= e(url_path('transactions.php?' . txn_qs_months($mkey))) ?>">
                            <span><?= e($monthLabel) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($multiMonthMode): ?>
                <?php
                $yearMonths = array_map(static fn($m) => sprintf('%04d-%02d', (int) $stripYear, $m), range(1, 12));
                $allYearMonthsSelected = !array_diff($yearMonths, $months);
                $selectAllMonths = array_values(array_unique(array_merge($months, $yearMonths)));
                sort($selectAllMonths);
                ?>
                <div class="txn-month-summary">
                    <?php if ($allYearMonthsSelected): ?>
                        <span class="txn-select-all is-disabled" aria-disabled="true">All selected</span>
                    <?php else: ?>
                        <a class="txn-select-all" href="<?= e(url_path('transactions.php?' . txn_qs(['months' => $selectAllMonths, 'multi_months' => '1']))) ?>" aria-label="Select all months in <?= e($stripYear) ?>">Select all</a>
                    <?php endif; ?>
                    <p class="txn-month-hint"><strong><?= count($months) ?> selected</strong> · <?= $allYearMonthsSelected && count($months) === 12 ? e('Jan–Dec ' . $stripYear) : e(implode(', ', array_map(static fn($m) => date('M Y', strtotime($m . '-01')), $months))) ?></p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($loadError): ?>
        <div class="alert error"><?= e($loadError) ?></div>
    <?php endif; ?>



    <?php
    $teacherPendingGroups = [];
    $studentDueGroups = [];
    $studentOutstandingRecords = 0;
    $studentPaidRecords = 0;
    $displayCombos = $combos;
    $monthlyCommissionCache = [];
    $renderedCommissions = [];
    foreach ($combos as $metricKey => $metricCombo) {
        $metricGroupKey = $metricCombo['month'] . '|' . $metricCombo['g'];
        if ($role === 'TEACHER' && empty($metricCombo['series_paid'])) {
            $teacherPendingGroups[$metricGroupKey] = true;
        }
        if ($role === 'STUDENT' && strtoupper((string) ($metricCombo['mstatus'] ?? 'UNPAID')) !== 'PAID') {
            if ($metricCombo['fee_id'] !== null) {
                $studentDueGroups[$metricGroupKey] = true;
                $studentOutstandingRecords++;
            }
        } elseif ($role === 'STUDENT' && $metricCombo['fee_id'] !== null) {
            $studentPaidRecords++;
        }
        if ($role !== 'STUDENT') {
            // Query the whole month even when the lesson/student filter is active.
            $anchor=(int)($metricCombo['proof_lesson_id']??0);
            if($anchor&&!isset($monthlyCommissionCache[$anchor])) {
                try {
                    $monthly=monthly_commission_state(monthly_commission_rows(db(),$anchor));
                    foreach($monthly['ids'] as $id)$monthlyCommissionCache[$id]=$monthly;
                } catch(Throwable $e) { $monthlyCommissionCache[$anchor]=['id'=>$anchor,'state'=>'MIXED','proof'=>null,'proofs'=>[]]; }
            }
            $monthly=$monthlyCommissionCache[$anchor]??['id'=>0,'state'=>'UNPAID','proof'=>null,'proofs'=>[]];
            if($commissionFilter!==''&&$monthly['state']!==$commissionFilter)unset($displayCombos[$metricKey]);
        }
    }
    ?>
    <div class="txn-totals">
        <?php if ($role === 'ADMIN'): ?>
            <div class="txn-total-card"><strong>RM <?= e(number_format($totals['paid'], 2)) ?></strong><span>of RM <?= e(number_format($totals['fee'], 2)) ?> fees received</span></div>
            <div class="txn-total-card"><strong>RM <?= e(number_format($totals['comm_paid'], 2)) ?></strong><span>of RM <?= e(number_format($totals['comm_due'], 2)) ?> commission paid</span></div>
            <div class="txn-total-card"><strong><?= (int) $totals['lessons'] ?></strong><span>Classes in filter</span></div>
            <div class="txn-total-card"><strong><?= count($incompleteLessons) ?></strong><span>Incomplete classes</span></div>
        <?php elseif ($role === 'TEACHER'): ?>
            <div class="txn-total-card"><strong>RM <?= e(number_format($totals['comm_due'], 2)) ?></strong><span>Commission for your lessons</span></div>
            <div class="txn-total-card"><strong>RM <?= e(number_format($totals['comm_paid'], 2)) ?></strong><span>Commission marked paid</span></div>
            <div class="txn-total-card"><strong><?= (int) $totals['lessons'] ?></strong><span>Your classes in filter</span></div>
            <div class="txn-total-card"><strong><?= count($teacherPendingGroups) ?></strong><span>Classes with commission pending</span></div>
        <?php else: ?>
            <div class="txn-total-card"><strong>RM <?= e(number_format(max(0, $totals['fee'] - $totals['paid']), 2)) ?></strong><span>Payment amount due</span></div>
            <div class="txn-total-card"><strong><?= $studentOutstandingRecords ?></strong><span>Outstanding payment records</span></div>
            <div class="txn-total-card"><strong><?= count($studentDueGroups) ?></strong><span>Classes with payment due</span></div>
            <div class="txn-total-card"><strong>RM <?= e(number_format($totals['paid'], 2)) ?></strong><span>Paid · <?= $studentPaidRecords ?> completed records</span></div>
        <?php endif; ?>
    </div>

    <form class="txn-filters" method="get" action="<?= e(url_path('transactions.php')); ?>">
        <?php foreach ($months as $m): ?>
            <input type="hidden" name="months[]" value="<?= e($m) ?>">
        <?php endforeach; ?>
        <?php if ($multiMonthMode): ?><input type="hidden" name="multi_months" value="1"><?php endif; ?>
        <input type="hidden" name="year" value="<?= e($stripYear) ?>">
        <?php if ($role !== 'STUDENT'): ?>
        <label>Lesson status
            <select name="lesson_status">
                <option value="">All</option>
                <option value="SCHEDULED" <?= $lessonStatus === 'SCHEDULED' ? 'selected' : '' ?>>Scheduled</option>
                <option value="COMPLETED" <?= $lessonStatus === 'COMPLETED' ? 'selected' : '' ?>>Completed</option>
                <option value="CANCELLED" <?= $lessonStatus === 'CANCELLED' ? 'selected' : '' ?>>Cancelled</option>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($role !== 'TEACHER'): ?>
        <label>Payment
            <select name="payment">
                <option value="">All</option>
                <option value="UNPAID" <?= $payStatus === 'UNPAID' ? 'selected' : '' ?>>Unpaid</option>
                <option value="PENDING" <?= $payStatus === 'PENDING' ? 'selected' : '' ?>>Pending</option>
                <option value="PAID" <?= $payStatus === 'PAID' ? 'selected' : '' ?>>Completed</option>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($role !== 'STUDENT'): ?>
        <label>Commission status
            <select name="commission">
                <option value="">All</option>
                <?php foreach(['UNPAID'=>'Unpaid','PENDING'=>'Awaiting teacher approval','PAID'=>'Completed','MIXED'=>'Review required'] as $value=>$label): ?>
                    <option value="<?= e($value) ?>" <?= $commissionFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($role === 'ADMIN'): ?>
        <label>Teacher
            <select name="teacher_id">
                <option value="">All</option>
                <?php foreach ($teachers as $t): ?>
                    <option value="<?= (int) $t['user_id'] ?>" <?= $teacherFilter === (int) $t['user_id'] ? 'selected' : '' ?>><?= e($t['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Course
            <select name="course_id">
                <option value="">All</option>
                <?php foreach ($courseOptions as $co): ?>
                    <option value="<?= (int) $co['course_id'] ?>" <?= $courseFilter === (int) $co['course_id'] ? 'selected' : '' ?>><?= e($co['course_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Student
            <select name="student_id">
                <option value="">All</option>
                <?php foreach ($students as $s): ?>
                    <option value="<?= (int) $s['user_id'] ?>" <?= $studentFilter === (int) $s['user_id'] ? 'selected' : '' ?>><?= e($s['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($lessonFilter > 0): ?>
            <label>Lesson<input type="number" name="lesson_id" value="<?= $lessonFilter ?>"></label>
        <?php endif; ?>
        <?php endif; ?>
        <button type="submit" class="primary-btn">Apply</button>
        <?php if ($lessonFilter > 0 || $studentFilter > 0 || $courseFilter > 0 || $lessonStatus !== '' || $payStatus !== '' || $commissionFilter !== '' || $teacherFilter > 0 || $months !== [$curYm]): ?>
            <a href="<?= e(url_path('transactions.php')); ?>" class="text-button">Clear</a>
        <?php endif; ?>
    </form>
    <?php if ($studentFilterName !== null): ?>
        <div class="alert success">Showing all transactions for student <strong><?= e($studentFilterName) ?></strong>. <a href="<?= e(url_path('transactions.php?' . txn_qs(['student_id' => '']))) ?>">Show all</a></div>
    <?php endif; ?>

    <div class="table-wrapper">
        <table class="data-table modern-table txn-ledger">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Class</th>
                    <th>Teacher</th>
                    <?php if ($role !== 'STUDENT'): ?>
                    <th>Commission (RM)</th>
                    <th>Commission</th>
                    <th>Student</th>
                    <?php endif; ?>
                    <th>Fee (RM)</th>
                    <?php if ($role !== 'TEACHER'): ?><th>Payment</th><?php endif; ?>
                    <?php if ($role === 'ADMIN'): ?><th>Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($displayCombos)): ?>
                    <tr><td colspan="<?= $role === 'ADMIN' ? 9 : ($role === 'STUDENT' ? 5 : 7) ?>">No transactions match this filter.</td></tr>
                <?php else: ?>
                    <?php foreach ($displayCombos as $ckey => $c): ?>
                        <?php
                        $clsLabel = $c['g'] !== '' ? '#' . substr($c['g'], 0, 8) : $c['month'];
                        $clsName = !empty($c['course_name']) ? $c['course_name'] : ($c['g'] !== '' ? ($c['dname'] ?? ('Series #' . substr($c['g'], 0, 8))) : 'One-off lessons');
                        ?>
                        <?php
                        $monthly=$monthlyCommissionCache[(int)($c['proof_lesson_id']??0)]??['id'=>0,'state'=>'UNPAID','proof'=>null,'proofs'=>[]];
                        $commissionId=(int)$monthly['id'];
                        $commissionAlreadyShown=$commissionId&&isset($renderedCommissions[$commissionId]);
                        ?>
                        <tr<?= $commissionId&&!$commissionAlreadyShown&&$role!=='STUDENT'?' id="txn-commission-'.$commissionId.'"':'' ?>>
                            <td data-label="ID"><div class="txn-cell-content"><?= $c['fee_id'] !== null ? (int) $c['fee_id'] : '—' ?></div></td>
                            <td data-label="Class"><div class="txn-cell-content"><strong><?= e($clsName) ?></strong><?php if (!empty($c['lesson_title'])): ?><br><span style="color:#64748b;font-size:12px;">Title: <?= e($c['lesson_title']) ?></span><?php endif; ?><br><span style="color:#666;font-size:12px;"><?= e($clsLabel) ?> · <?= e($c['month']) ?> · <?= count($c['lessons']) ?> lesson<?= count($c['lessons']) === 1 ? '' : 's' ?></span></div></td>
                            <td data-label="Teacher"><div class="txn-cell-content"><?= e($c['tname']) ?><?= $c['tid'] > 0 ? ' <span style="color:#666;font-size:12px;">#' . (int) $c['tid'] . '</span>' : '' ?></div></td>
                            <?php if ($role !== 'STUDENT'): ?>
                            <td data-label="Commission amount"><div class="txn-cell-content">
                                <?php if ($commissionAlreadyShown): ?>
                                    <span class="txn-status-label is-neutral">—</span>
                                <?php elseif ($role === 'ADMIN' && $c['g'] !== ''): ?>
                                    <button type="button" class="txn-commission-value"
                                        data-comm-show="<?= e($c['g']) ?>"
                                        data-commission-type="<?= e($c['ctype']) ?>"
                                        data-commission-value="<?= e($c['cvalue']) ?>"
                                        title="<?= e($c['rate_label'] ?? ($c['rate'][0] . ' ' . number_format((float) $c['rate'][1], 2))) ?>">
                                        RM <?= e(number_format((float) $c['due'], 2)) ?>
                                    </button>
                                <?php else: ?>
                                    <span class="txn-commission-value">RM <?= e(number_format((float) $c['due'], 2)) ?></span>
                                <?php endif; ?>
                                <?php if(!$commissionAlreadyShown): ?><span class="txn-commission-note <?= ($c['commission_type_label'] ?? 'Percentage') === 'Fixed' ? 'is-fixed' : 'is-percentage' ?>"><?= e($c['commission_type_label'] ?? 'Percentage') ?></span><?php endif; ?>
                            </div></td>
                            <td data-label="Commission proof"><div class="txn-cell-content">
                                <?php
                                $monthly=$monthlyCommissionCache[(int)($c['proof_lesson_id']??0)]??['id'=>0,'state'=>'UNPAID','proof'=>null,'proofs'=>[]];
                                $commissionId=(int)$monthly['id'];
                                if($commissionId && isset($renderedCommissions[$commissionId])) {
                                    echo '<small class="txn-status-label is-neutral">Included in class commission</small><br><a class="txn-commission-jump" href="#txn-commission-'.$commissionId.'">View class commission</a>';
                                } else {
                                    if($commissionId)$renderedCommissions[$commissionId]=true;
                                    if($monthly['state']==='MIXED') {
                                        echo '<span class="txn-status-label">Legacy records · Review required</span>';
                                        foreach($monthly['proofs'] as $proof) echo ' <a class="text-button" href="'.e(url_path('api/view_proof.php?file='.rawurlencode(basename($proof)))).'" target="_blank" rel="noopener">Previous proof</a>';
                                    } else {
                                        txn_proof_control('COMMISSION',$commissionId,$monthly['state'],$monthly['proof'],$role==='ADMIN',$role==='TEACHER');
                                    }
                                }
                                ?>
                            </div></td>
                            <td data-label="Student"><div class="txn-cell-content"><?= e($c['sname']) ?> <span style="color:#666;font-size:12px;">#<?= (int) $c['sid'] ?></span></div></td>
                            <?php endif; ?>
                            <td data-label="Fee"><div class="txn-cell-content">
                                <?php if ($role === 'ADMIN'): ?>
                                    <div class="txn-fee-editor">
                                        <input type="number" class="sched-fee-input" style="width:90px;" min="0" step="0.01" value="<?= e($c['amount'] !== null ? number_format((float)$c['amount'],2,'.','') : '') ?>" placeholder="0.00" aria-label="Monthly fee in RM" data-mfee-amount data-group="<?= e($c['g']) ?>" data-sid="<?= (int) $c['sid'] ?>" data-month="<?= e($c['month']) ?>">
                                        <button type="button" class="action-btn edit-btn" data-mfee-save data-group="<?= e($c['g']) ?>" data-sid="<?= (int) $c['sid'] ?>" data-month="<?= e($c['month']) ?>">Save</button>
                                    </div>
                                <?php else: ?>
                                    <?= $c['amount'] !== null ? 'RM ' . e(number_format((float)$c['amount'],2)) : '—' ?>
                                <?php endif; ?>
                            </div></td>
                            <?php if ($role!=='TEACHER'): ?><td data-label="Payment"><div class="txn-cell-content">
                                <?php
                                    txn_proof_control('MONTHLY_FEE',(int)($c['fee_id'] ?? 0),strtoupper((string)($c['mstatus'] ?? 'UNPAID')),$c['mproof'] ?? null,in_array($role,['ADMIN','STUDENT'],true),$role==='ADMIN'); ?>
                            </div></td><?php endif; ?>

                            <?php if ($role === 'ADMIN'): ?>
                            <td data-label="Actions"><div class="txn-cell-content">
                                <div class="txn-row-actions">
                                    <?php
                                    $scheduleQuery = ['month' => $c['month']];
                                    $anchor = '';
                                    if ($c['g'] !== '') {
                                        $anchor = '#schedClassRow-' . substr(hash('sha256', $c['g']), 0, 16);
                                    } elseif (!empty($c['proof_lesson_id'])) {
                                        $scheduleQuery['lesson_id'] = (int)$c['proof_lesson_id'];
                                        $anchor = '#schedEditForm';
                                    }
                                    ?>
                                    <a class="action-btn view-btn" href="<?= e(url_path('schedule.php?' . http_build_query($scheduleQuery)) . $anchor) ?>">Details</a>
                                    <?php if ($c['fee_id'] !== null): ?>
                                        <button type="button" class="action-btn delete-btn" data-mfee-del data-feeid="<?= (int) $c['fee_id'] ?>">Delete class</button>
                                    <?php elseif (!empty($c['enrollment_id']) && !empty($c['proof_lesson_id'])): ?>
                                        <button type="button" class="action-btn delete-btn" data-txn-del="<?= (int) $c['enrollment_id'] ?>" data-lesson="<?= (int) $c['proof_lesson_id'] ?>" data-group="<?= e($c['g']) ?>">Delete class</button>
                                    <?php endif; ?>
                                </div>
                            </div></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($role === 'ADMIN'): ?>
    <div class="txn-commission" style="grid-template-columns:minmax(0,1fr);">
        <div class="txn-panel">
            <h2>Commission defaults</h2>
            <p style="color:#666;font-size:13px;">This default applies to all lessons unless a custom commission is set for the lesson or series in Schedule.</p>
            <form id="txnDefaultForm">
                <select name="commission_type">
                    <option value="PERCENT" <?= $defaultCommission[0] === 'PERCENT' ? 'selected' : '' ?>>Percent %</option>
                    <option value="FIXED" <?= $defaultCommission[0] === 'FIXED' ? 'selected' : '' ?>>Fixed RM</option>
                </select>
                <input type="number" name="commission_value" min="0" step="0.01" value="<?= e(number_format((float) $defaultCommission[1], 2, '.', '')) ?>" required>
                <button type="submit" class="primary-btn">Save default</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>

    <dialog class="sched-dialog txn-comm-dialog" id="txnCommDialog" aria-labelledby="txnCommTitle">
        <div class="sched-edit-head">
            <h2 id="txnCommTitle">Edit commission</h2>
            <button type="button" class="sched-x-btn" data-txn-comm-close aria-label="Close">×</button>
        </div>
        <p class="sched-dialog-sub" id="txnCommSub"></p>
        <div class="form-field"><label>Type<select id="txnCommType">
            <option value="">Default</option>
            <option value="PERCENT">Percent %</option>
            <option value="FIXED">Fixed RM</option>
        </select></label></div>
        <div class="form-field"><label>Value<input type="number" id="txnCommValue" min="0" step="0.01" placeholder="blank = default"></label></div>
        <div class="sched-dialog-actions">
            <button type="button" class="secondary-btn" data-txn-comm-close>Cancel</button>
            <button type="button" class="primary-btn" id="txnCommSave">Save</button>
        </div>
    </dialog>

<script>
(function () {
    document.querySelectorAll('th.sortable[data-href]').forEach(function (th) {
        th.addEventListener('click', function () { window.location.href = th.getAttribute('data-href'); });
    });
    function postForm(url, fd) {
        return fetch(url, { method: 'POST', body: fd }).then(function (r) { return r.json(); });
    }
    var apiEnroll = '<?= e(url_path('api/enrollments_save.php')) ?>';
    var apiLessons = '<?= e(url_path('api/lessons_save.php')) ?>';
    var apiProofUp = '<?= e(url_path('api/proof_upload.php')) ?>';
    var apiMfee = '<?= e(url_path('api/monthly_fees_save.php')) ?>';
    var apiProofDel = '<?= e(url_path('api/proof_delete.php')) ?>';
    var apiSeries = '<?= e(url_path('api/series_save.php')) ?>';
    var apiComm = '<?= e(url_path('api/commission_save.php')) ?>';

    document.querySelectorAll('[data-txn-fee]').forEach(function (b) {
        b.addEventListener('click', function () {
            var curr = b.getAttribute('data-fee') || '0';
            PSMModal.prompt({
                title: 'Update Enrollment Fee',
                label: 'New fee amount in RM:',
                value: curr,
                type: 'number',
                confirmText: 'Save Fee'
            }).then(function (v) {
                if (v === null || v === '') return;
                var fd = new FormData(); fd.append('action', 'set_fee');
                fd.append('enrollment_id', b.getAttribute('data-txn-fee')); fd.append('fee_amount', v);
                postForm(apiEnroll, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Fee updated successfully!', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to update fee.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    document.querySelectorAll('[data-txn-pay]').forEach(function (b) {
        b.addEventListener('click', function () {
            var curr = (b.getAttribute('data-status') || 'PAID').toUpperCase();
            PSMModal.select({
                title: 'Update Payment Status',
                label: 'Choose payment status for this student:',
                current: curr,
                options: [
                    { value: 'UNPAID', label: 'UNPAID', desc: 'No payment made yet', color: 'bad' },
                    { value: 'PENDING', label: 'PENDING', desc: 'Payment awaiting verification/receipt', color: 'warn' },
                    { value: 'PAID', label: 'PAID', desc: 'Payment received and confirmed', color: 'ok' }
                ],
                confirmText: 'Update Status'
            }).then(function (v) {
                if (!v) return;
                var fd = new FormData(); fd.append('action', 'set_payment');
                fd.append('enrollment_id', b.getAttribute('data-txn-pay')); fd.append('status', v.toUpperCase());
                postForm(apiEnroll, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Payment status updated to ' + v + '!', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to update payment status.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    document.querySelectorAll('[data-txn-cstatus]').forEach(function (b) {
        b.addEventListener('click', function () {
            var curr = (b.getAttribute('data-status') || 'PAID').toUpperCase();
            PSMModal.select({
                title: 'Update Lesson Commission Status',
                label: 'Choose commission status for the whole lesson:',
                current: curr,
                options: [
                    { value: 'UNPAID', label: 'UNPAID', desc: 'Commission not yet paid to teacher', color: 'bad' },
                    { value: 'PENDING', label: 'PENDING', desc: 'Commission pending payout', color: 'warn' },
                    { value: 'PAID', label: 'PAID', desc: 'Commission paid to teacher', color: 'ok' }
                ],
                confirmText: 'Update Commission Status'
            }).then(function (v) {
                if (!v) return;
                var fd = new FormData(); fd.append('action', 'set_commission_status');
                fd.append('lesson_id', b.getAttribute('data-txn-cstatus')); fd.append('status', v.toUpperCase());
                postForm(apiEnroll, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Commission status updated to ' + v + '!', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to update commission status.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    document.querySelectorAll('[data-txn-upload]').forEach(function (input) {
        input.addEventListener('change', function () {
            if (!input.files.length) return;
            var fd = new FormData();
            fd.append('kind', input.getAttribute('data-txn-upload'));
            fd.append('lesson_id', input.getAttribute('data-lesson'));
            fd.append('enrollment_id', input.getAttribute('data-enroll') || '');
            fd.append('proof', input.files[0]);
            input.disabled = true;
            PSMModal.toast('Uploading proof file...', 'info', 2000);
            postForm(apiProofUp, fd).then(function (d) {
                if (d && d.success) {
                    PSMModal.toast('Proof file uploaded successfully!', 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    PSMModal.toast((d && d.error) || 'Upload failed.', 'error');
                    input.disabled = false;
                }
            }).catch(function (err) {
                PSMModal.toast('Upload error: ' + err.message, 'error');
                input.disabled = false;
            });
        });
    });

    document.querySelectorAll('[data-status-upload]').forEach(function (button) {
        button.addEventListener('click',function () {
            var input=button.parentElement.querySelector('input[type=file]');
            if (input && !input.disabled) { input.value=''; input.click(); }
        });
    });
    document.querySelectorAll('[data-proof-review]').forEach(function (b) {
        b.addEventListener('click',function () {
            var action=b.getAttribute('data-proof-review'), kind=b.getAttribute('data-kind');
            var approve=action==='APPROVE';
            var title=approve?'Approve proof?':action==='REVOKE'?'Cancel completed transaction?':'Cancel pending proof?';
            PSMModal.confirm({
                title:title,
                message:approve?'Confirm this proof and mark the transaction completed.':'Return this transaction to Unpaid and clear the attached proof? The class and fee records will remain unchanged.',
                danger:!approve,confirmText:approve?'Approve':'Cancel proof'
            }).then(function (yes) {
                if (!yes) return;
                var fd=new FormData();
                fd.append('action',action); fd.append('kind',kind);
                if (kind==='MONTHLY_FEE') fd.append('fee_id',b.getAttribute('data-feeid'));
                else fd.append('lesson_id',b.getAttribute('data-lesson'));
                b.disabled=true;
                postForm('<?= e(url_path('api/proof_review.php')) ?>',fd).then(function(d){
                    if (d && d.success) {
                        PSMModal.toast(approve?'Proof approved.':'Transaction returned to Unpaid.','success');
                        setTimeout(function(){window.location.reload();},350);
                    } else { PSMModal.toast((d&&d.error)||'Unable to update proof.','error'); b.disabled=false; }
                }).catch(function(err){PSMModal.toast('Network error: '+err.message,'error'); b.disabled=false;});
            });
        });
    });

    document.querySelectorAll('[data-mfee-save]').forEach(function (b) {
        b.addEventListener('click', function () {
            var tr = b.closest('tr');
            var amt = tr ? tr.querySelector('[data-mfee-amount]') : null;
            var st = tr ? tr.querySelector('[data-mfee-status]') : null;
            var fd = new FormData();
            fd.append('group', b.getAttribute('data-group') || '');
            fd.append('month', b.getAttribute('data-month') || '');
            fd.append('fees[' + b.getAttribute('data-sid') + ']', amt ? amt.value : '');
            if (st) fd.append('status[' + b.getAttribute('data-sid') + ']', st.value);
            postForm(apiMfee, fd).then(function (d) {
                if (d && d.success) {
                    PSMModal.toast('Monthly fee saved.', 'success');
                    setTimeout(function () { window.location.reload(); }, 400);
                } else {
                    PSMModal.toast((d && d.error) || 'Save failed.', 'error');
                }
            }).catch(function (err) { PSMModal.toast('Network error: ' + err.message, 'error'); });
        });
    });

    document.querySelectorAll('[data-mproof-upload]').forEach(function (input) {
        input.addEventListener('change', function () {
            if (!input.files.length) return;
            var fd = new FormData();
            fd.append('kind', 'MONTHLY_FEE');
            fd.append('fee_id', input.getAttribute('data-feeid'));
            fd.append('proof', input.files[0]);
            input.disabled = true;
            PSMModal.toast('Uploading proof file...', 'info', 2000);
            postForm(apiProofUp, fd).then(function (d) {
                if (d && d.success) {
                    PSMModal.toast('Proof file uploaded successfully!', 'success');
                    setTimeout(function () { window.location.reload(); }, 500);
                } else {
                    PSMModal.toast((d && d.error) || 'Upload failed.', 'error');
                    input.disabled = false;
                }
            }).catch(function (err) {
                PSMModal.toast('Upload error: ' + err.message, 'error');
                input.disabled = false;
            });
        });
    });

    document.querySelectorAll('[data-mproof-del]').forEach(function (b) {
        b.addEventListener('click', function () {
            PSMModal.confirm({
                title: 'Delete Proof File?',
                message: 'Delete this monthly receipt permanently? This deletion will be logged in the audit trail.',
                danger: true,
                confirmText: 'Delete Proof'
            }).then(function (yes) {
                if (!yes) return;
                var fd = new FormData();
                fd.append('kind', 'MONTHLY_FEE');
                fd.append('fee_id', b.getAttribute('data-feeid'));
                postForm(apiProofDel, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Proof file deleted.', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to delete proof.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    document.querySelectorAll('[data-mfee-del]').forEach(function (b) {
        b.addEventListener('click', function () {
            PSMModal.confirm({
                title: 'Delete Class?',
                message: 'Delete this class and its linked transaction records? For a recurring class, the entire series and all related monthly records will be deleted. For standalone classes, the student’s ungrouped sessions in this month will be deleted for all enrolled students; a student’s monthly record is removed only if no other ungrouped sessions remain that month. This cannot be undone.',
                danger: true,
                confirmText: 'Delete Class'
            }).then(function (yes) {
                if (!yes) return;
                var fd = new FormData();
                fd.append('action', 'delete');
                fd.append('fee_id', b.getAttribute('data-feeid'));
                postForm(apiMfee, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Class and linked transactions deleted.', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to delete class.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    var commGroup = '';
    document.querySelectorAll('[data-comm-show]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var dlg = document.getElementById('txnCommDialog');
            if (!dlg) return;
            commGroup = btn.getAttribute('data-comm-show') || '';
            var row = btn.closest('tr');
            var className = row ? (row.querySelector('td:nth-child(2) strong') || {}).textContent : 'Class';
            document.getElementById('txnCommSub').textContent = (className || 'Class') + ' — ' + (btn.title || 'Commission rate');
            document.getElementById('txnCommType').value = btn.getAttribute('data-commission-type') || '';
            document.getElementById('txnCommValue').value = btn.getAttribute('data-commission-value') || '';
            if (!dlg.open) dlg.showModal();
        });
    });
    document.querySelectorAll('[data-txn-comm-close]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var dlg = document.getElementById('txnCommDialog');
            if (dlg) dlg.close();
        });
    });
    var txnCommSave = document.getElementById('txnCommSave');
    if (txnCommSave) txnCommSave.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('action', 'set_commission');
        fd.append('group', commGroup);
        fd.append('commission_type', document.getElementById('txnCommType').value);
        fd.append('commission_value', document.getElementById('txnCommValue').value);
        postForm(apiSeries, fd).then(function (d) {
            if (d && d.success) {
                PSMModal.toast('Commission rate saved for the whole series.', 'success');
                setTimeout(function () { window.location.reload(); }, 400);
            } else {
                PSMModal.toast((d && d.error) || 'Failed to save rate.', 'error');
            }
        }).catch(function (err) { PSMModal.toast('Network error: ' + err.message, 'error'); });
    });

    document.querySelectorAll('[data-txn-delproof]').forEach(function (b) {
        b.addEventListener('click', function () {
            PSMModal.confirm({
                title: 'Delete Proof File?',
                message: 'Delete this proof file permanently? This deletion will be logged in the audit trail.',
                danger: true,
                confirmText: 'Delete Proof'
            }).then(function (yes) {
                if (!yes) return;
                var fd = new FormData();
                fd.append('kind', b.getAttribute('data-txn-delproof'));
                fd.append('lesson_id', b.getAttribute('data-lesson'));
                fd.append('enrollment_id', b.getAttribute('data-enroll') || '');
                postForm(apiProofDel, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Proof file deleted.', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to delete proof.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    document.querySelectorAll('[data-txn-del]').forEach(function (b) {
        b.addEventListener('click', function () {
            PSMModal.confirm({
                title: 'Delete Class?',
                message: 'Delete this class and its related enrollments, monthly fees, and attached proof files? For a recurring class, this deletes the entire series. This cannot be undone.',
                danger: true,
                confirmText: 'Delete Class'
            }).then(function (yes) {
                if (!yes) return;
                var fd = new FormData();
                var lessonId = b.getAttribute('data-lesson');
                var groupId = b.getAttribute('data-group') || '';
                fd.append('action', groupId ? 'delete_group' : 'delete');
                fd.append('lesson_id', lessonId);
                postForm(apiLessons, fd).then(function (d) {
                    if (d && d.success) {
                        PSMModal.toast('Class and linked transactions deleted.', 'success');
                        setTimeout(function () { window.location.reload(); }, 400);
                    } else {
                        PSMModal.toast((d && d.error) || 'Failed to delete class.', 'error');
                    }
                }).catch(function (err) {
                    PSMModal.toast('Network error: ' + err.message, 'error');
                });
            });
        });
    });

    var defForm = document.getElementById('txnDefaultForm');
    if (defForm) defForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var fd = new FormData(defForm); fd.append('action', 'default');
        postForm(apiComm, fd).then(function (d) {
            if (d && d.success) {
                PSMModal.toast('Default commission rate saved!', 'success');
                setTimeout(function () { window.location.reload(); }, 500);
            } else {
                PSMModal.toast((d && d.error) || 'Failed to save default rate.', 'error');
            }
        }).catch(function (err) {
            PSMModal.toast('Network error: ' + err.message, 'error');
        });
    });

})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
