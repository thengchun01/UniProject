<?php
require_once __DIR__ . '/includes/config.php';
$user = current_user();
if (!$user || normalize_role($user['role'] ?? '') !== 'ADMIN') redirect_to('account.php?mode=login');
if (!is_database_connected()) redirect_to('index.php');
$db = db();
$message = '';
$error = '';
$activeTab = (($_POST['tab'] ?? $_GET['tab'] ?? 'courses') === 'requests') ? 'requests' : 'courses';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));
    try {
        if ($action === 'request_assign_teacher') {
            $requestId = (int) ($_POST['request_id'] ?? 0);
            $teacherId = (int) ($_POST['teacher_id'] ?? 0);
            if ($requestId <= 0 || $teacherId <= 0) throw new RuntimeException('Choose a request and a teacher.');
            $teacherCheck = $db->prepare("SELECT COUNT(*) FROM users WHERE user_id=? AND role='TEACHER'");
            $teacherCheck->execute([$teacherId]);
            if ((int) $teacherCheck->fetchColumn() !== 1) throw new RuntimeException('The selected teacher account is not valid.');
            $requestCheck = $db->prepare('SELECT scheduled_lesson_id FROM course_requests WHERE request_id=?');
            $requestCheck->execute([$requestId]);
            $requestRow = $requestCheck->fetch(PDO::FETCH_ASSOC);
            if (!$requestRow) throw new RuntimeException('Course request not found.');
            if (!empty($requestRow['scheduled_lesson_id'])) throw new RuntimeException('This request has already been added to the schedule.');
            $db->prepare("UPDATE course_requests SET assigned_teacher_id=?, status='CONTACTED', reviewed_by=?, reviewed_at=NOW() WHERE request_id=?")
                ->execute([$teacherId, (int) $user['user_id'], $requestId]);
            $message = 'Teacher assigned to the course request.';
        } elseif ($action === 'request_update') {
            $requestId = (int) ($_POST['request_id'] ?? 0);
            $status = strtoupper(trim((string) ($_POST['status'] ?? 'PENDING')));
            $adminNote = trim((string) ($_POST['admin_note'] ?? ''));
            $allowedStatuses = ['PENDING', 'CONTACTED', 'APPROVED', 'REJECTED', 'CLOSED', 'SCHEDULED'];
            if ($requestId <= 0 || !in_array($status, $allowedStatuses, true)) throw new RuntimeException('Invalid course request update.');
            if (mb_strlen($adminNote) > 3000) throw new RuntimeException('Admin note is too long.');
            $stmt = $db->prepare("UPDATE course_requests SET status=?, admin_note=?, reviewed_by=?, reviewed_at=NOW() WHERE request_id=?");
            $stmt->execute([$status, $adminNote ?: null, (int) $user['user_id'], $requestId]);
            $message = 'Course request updated.';
        } elseif ($action === 'create' || $action === 'update') {
            $courseId = (int)($_POST['course_id'] ?? 0);
            $name = trim((string)($_POST['course_name'] ?? ''));
            $mode = trim((string)($_POST['class_mode'] ?? 'Individual'));
            $age = trim((string)($_POST['age_range'] ?? ''));
            $durationValues = $_POST['duration_options'] ?? [];
            if (!is_array($durationValues)) $durationValues = [$durationValues];
            $durationValues = array_values(array_unique(array_filter(array_map(static function ($value) {
                $value = trim((string) $value);
                return preg_match('/^\\d{1,3}$/', $value) ? (int) $value : 0;
            }, $durationValues), static fn($value) => $value >= 15 && $value <= 480 && $value % 15 === 0)));
            sort($durationValues);
            $duration = implode(', ', $durationValues);
            $feeRaw = trim((string)($_POST['minimum_fee'] ?? '0'));
            $description = trim((string)($_POST['description'] ?? ''));
            if ($name === '' || mb_strlen($name) > 120) throw new RuntimeException('Enter a course name (maximum 120 characters).');
            if (!$durationValues) throw new RuntimeException('Add at least one valid lesson duration (15–480 minutes, in 15-minute increments).');
            if (!is_numeric($feeRaw) || (float)$feeRaw < 0) throw new RuntimeException('Minimum monthly fee must be zero or more.');
            if ($action === 'create') {
                $stmt = $db->prepare('INSERT INTO courses (course_name,class_mode,age_range,duration_options,minimum_fee,description) VALUES (:n,:m,:a,:d,:f,:x)');
                $stmt->execute(['n'=>$name,'m'=>$mode,'a'=>$age ?: null,'d'=>$duration ?: null,'f'=>round((float)$feeRaw,2),'x'=>$description ?: null]);
            } else {
                if ($courseId <= 0) throw new RuntimeException('Invalid course.');
                $stmt = $db->prepare('UPDATE courses SET course_name=:n,class_mode=:m,age_range=:a,duration_options=:d,minimum_fee=:f,description=:x WHERE course_id=:id');
                $stmt->execute(['n'=>$name,'m'=>$mode,'a'=>$age ?: null,'d'=>$duration ?: null,'f'=>round((float)$feeRaw,2),'x'=>$description ?: null,'id'=>$courseId]);
            }
            $message = $action === 'create' ? 'Course created.' : 'Course updated.';
        } elseif ($action === 'toggle') {
            $id = (int)($_POST['course_id'] ?? 0);
            $db->prepare('UPDATE courses SET is_active = IF(is_active=1,0,1) WHERE course_id=?')->execute([$id]);
            $message = 'Course status updated.';
        } else throw new RuntimeException('Unknown action.');
    } catch (Throwable $e) {
        $error = $e instanceof PDOException && (string)$e->getCode() === '23000'
            ? 'A course with that name already exists.'
            : ($e instanceof RuntimeException ? $e->getMessage() : 'Unable to save this change. Please check that the course request database migration has been installed.');
    }
}

$courses = $db->query(
    "SELECT c.*,
        (SELECT COUNT(DISTINCT su.user_id)
         FROM users su
         WHERE su.role='STUDENT'
           AND (
             EXISTS (SELECT 1 FROM course_students cs WHERE cs.course_id=c.course_id AND cs.student_id=su.user_id)
             OR EXISTS (
               SELECT 1 FROM lesson_enrollments e
               INNER JOIN lessons l ON l.lesson_id=e.lesson_id
               WHERE e.student_id=su.user_id
                 AND l.status <> 'CANCELLED'
                 AND (l.course_id=c.course_id OR (l.course_id IS NULL AND l.title=c.course_name))
             )
           )) AS enrolled_count
     FROM courses c ORDER BY c.is_active DESC, c.course_name"
)->fetchAll(PDO::FETCH_ASSOC);


$courseRequests = [];
$requestTableReady = true;
try {
    $courseRequests = $db->query("SELECT * FROM course_requests ORDER BY FIELD(status,'PENDING','CONTACTED','SCHEDULED','APPROVED','REJECTED','CLOSED'), created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $requestTableReady = false;
}
$pendingRequestCount = count(array_filter($courseRequests, static fn($request) => strtoupper((string) $request['status']) === 'PENDING'));

$requestTeachers = $db->query("SELECT user_id, username FROM users WHERE role='TEACHER' ORDER BY username ASC")->fetchAll(PDO::FETCH_ASSOC);

$teacherMap = [];
if ($courses) {
    $ids = array_map(static fn($c)=>(int)$c['course_id'], $courses);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare(
        "SELECT c.course_id, u.user_id, u.username, MAX(l.lesson_date) AS last_taught
         FROM courses c
         INNER JOIN lessons l ON (l.course_id=c.course_id OR (l.course_id IS NULL AND l.title=c.course_name))
         INNER JOIN users u ON u.user_id=l.teacher_id
         WHERE c.course_id IN ($ph) AND l.status <> 'CANCELLED'
         GROUP BY c.course_id, u.user_id, u.username
         ORDER BY c.course_id ASC, last_taught DESC, u.username ASC"
    );
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $teacher) $teacherMap[(int)$teacher['course_id']][] = $teacher;
}
function course_duration_values($value): array {
    // Also recognizes the older slash-separated format when editing existing courses.
    $parts = preg_split('/[,;|\\/\\r\\n]+/', (string) $value);
    $durations = [];
    foreach ($parts ?: [] as $part) {
        if (preg_match('/^\\s*(\\d{1,3})\\s*(?:minutes?|mins?|m)?\\s*$/i', $part, $match)) {
            $minutes = (int) $match[1];
            if ($minutes >= 1 && $minutes <= 480 && !in_array($minutes, $durations, true)) {
                $durations[] = $minutes;
            }
        }
    }
    sort($durations);
    return $durations;
}
function course_min_duration($value): int {
    $durations = course_duration_values($value);
    return $durations[0] ?? 0;
}
function course_duration_inputs($value): array {
    $durations = course_duration_values($value);
    return $durations ?: [''];
}
$pageTitle = 'Courses';
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/courses.css')) ?>">
<section class="courses-page">
    <div class="courses-heading">
        <div><p class="courses-eyebrow">COURSE MANAGEMENT</p><h1>Courses</h1><p>Manage course presets, monthly minimum fees and lesson durations. Enrolment counts and recent teaching history are shown on each course card.</p></div>
        <span class="courses-count"><?= count(array_filter($courses, static fn($c)=>(int)$c['is_active']===1)) ?> active courses</span>
    </div>
    <?php if ($message !== ''): ?><div class="courses-alert success"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="courses-alert error"><?= e($error) ?></div><?php endif; ?>


    <nav class="courses-tabs" aria-label="Course management sections">
        <a href="<?= e(url_path('courses.php?tab=requests')) ?>" class="<?= $activeTab === 'requests' ? 'active' : '' ?>">
            Course requests <span><?= $pendingRequestCount ?></span>
        </a>
        <a href="<?= e(url_path('courses.php?tab=courses')) ?>" class="<?= $activeTab === 'courses' ? 'active' : '' ?>">All courses</a>
    </nav>
    <?php if ($activeTab === 'requests'): ?>
        <section class="course-requests-admin">
            <div class="courses-list-heading">
                <div><h2>Enquiry inbox</h2><p>Review preferred course schedules and contact prospective students.</p></div>
                <span><?= count($courseRequests) ?> total requests</span>
            </div>
            <?php if (!$requestTableReady): ?>
                <div class="courses-alert error">The course request table has not been created yet. Run <code>database/course_requests.sql</code> in phpMyAdmin first.</div>
            <?php elseif (!$courseRequests): ?>
                <div class="course-request-empty"><strong>No course requests yet</strong><p>New enquiries submitted from the public course catalogue will appear here.</p></div>
            <?php else: ?>
                <div class="course-request-admin-list">
                    <?php foreach ($courseRequests as $request): ?>
                        <?php $requestStatus = strtoupper((string) $request['status']); ?>
                        <article class="course-request-admin-card">
                            <div class="course-request-admin-top">
                                <div><span class="request-reference">REQUEST #<?= (int) $request['request_id'] ?> · <?= e(date('d M Y, g:i a', strtotime($request['created_at']))) ?></span><h3><?= e($request['full_name']) ?></h3><p><?= e($request['course_name']) ?></p></div>
                                <span class="request-status-badge <?= e(strtolower($requestStatus)) ?>"><?= e($requestStatus) ?></span>
                            </div>
                            <div class="course-request-admin-details">
                                <div><small>Contact</small><a href="mailto:<?= e($request['email']) ?>"><?= e($request['email']) ?></a><a href="tel:<?= e($request['phone']) ?>"><?= e($request['phone']) ?></a></div>
                                <div><small>Student age</small><strong><?= e($request['student_age'] ?: 'Not provided') ?></strong></div>
                                <div><small>Preferred days</small><strong><?= e($request['preferred_days']) ?></strong></div>
                                <div><small>Lesson duration</small><strong><?= e($request['lesson_duration'] ?: 'Not specified') ?></strong></div>
                                <div><small>Preferred class time</small><strong><?= e(date('g:i a', strtotime($request['preferred_time_start']))) ?> – <?= e(date('g:i a', strtotime($request['preferred_time_end']))) ?></strong></div>
                                <div><small>Preferred start</small><strong><?= !empty($request['preferred_start_date']) ? e(date('d M Y', strtotime($request['preferred_start_date']))) : 'Flexible' ?></strong></div>
                            </div>
                            <?php if (!empty($request['notes'])): ?><div class="course-request-admin-note"><small>Message from applicant</small><p><?= nl2br(e($request['notes'])) ?></p></div><?php endif; ?>
                            <div class="course-request-review-form">
                                <form method="post" class="course-request-teacher-form">
                                    <input type="hidden" name="action" value="request_assign_teacher">
                                    <input type="hidden" name="tab" value="requests">
                                    <input type="hidden" name="request_id" value="<?= (int) $request['request_id'] ?>">
                                    <label>Assign teacher
                                        <select name="teacher_id" required <?= !empty($request['scheduled_lesson_id']) ? 'disabled' : '' ?>>
                                            <option value="">Choose a teacher</option>
                                            <?php foreach ($requestTeachers as $teacherOption): ?>
                                                <option value="<?= (int) $teacherOption['user_id'] ?>" <?= (int)($request['assigned_teacher_id'] ?? 0) === (int)$teacherOption['user_id'] ? 'selected' : '' ?>><?= e($teacherOption['username']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <?php if (empty($request['scheduled_lesson_id'])): ?><button type="submit" class="course-primary-btn">Save teacher</button><?php endif; ?>
                                </form>
                                <?php if (!$requestTeachers): ?>
                                    <p class="course-request-next-step">No teacher accounts are available yet. <a href="<?= e(url_path('admin/users.php')) ?>">Create a teacher account in User Management</a>, then return here.</p>
                                <?php endif; ?>
                                <?php if (!empty($request['scheduled_lesson_id'])): ?>
                                    <span class="course-request-scheduled">Already added to schedule · Lesson #<?= (int)$request['scheduled_lesson_id'] ?></span>
                                <?php elseif (!empty($request['assigned_teacher_id']) && !empty($request['student_id'])): ?>
                                    <a class="course-primary-btn" href="<?= e(url_path('course-request-schedule.php?request_id='.(int)$request['request_id'])) ?>">＋ Add to Schedule</a>
                                <?php else: ?>
                                    <?php if (empty($request['student_id'])): ?><p class="course-request-next-step">This older request is not linked to a student account. Ask the student to sign up and submit a new request.</p><?php else: ?><p class="course-request-next-step">Assign a teacher before adding this request to the schedule.</p><?php endif; ?>
                                <?php endif; ?>
                                <form method="post" class="request-admin-note-form">
                                    <input type="hidden" name="action" value="request_update">
                                    <input type="hidden" name="tab" value="requests">
                                    <input type="hidden" name="request_id" value="<?= (int) $request['request_id'] ?>">
                                    <input type="hidden" name="status" value="<?= e($requestStatus) ?>">
                                    <label class="request-admin-note-field">Admin note / follow-up<textarea name="admin_note" rows="2" maxlength="3000" placeholder="Record contact attempts or agreed details"><?= e($request['admin_note'] ?? '') ?></textarea></label>
                                    <button type="submit" class="course-secondary-btn">Save note</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php else: ?>
    <section class="courses-panel">
        <div class="courses-panel-title"><div><h2>Create a course</h2><p>Add each available lesson duration in its own field.</p></div></div>
        <form method="post" class="course-form">
            <input type="hidden" name="action" value="create">
            <label>Course name<input name="course_name" maxlength="120" required placeholder="e.g. Drums"></label>
            <label>Class format<select name="class_mode"><option>Individual</option><option>Individual / small group</option><option>Small group</option></select></label>
            <label>Minimum monthly fee (RM)<input type="number" name="minimum_fee" min="0" step="0.01" value="0.00" required></label>
            <label>Recommended age<input name="age_range" maxlength="40" placeholder="e.g. 7+"></label>
            <div class="course-duration-field">
                <span>Available lesson durations (minutes)</span>
                <div class="course-duration-inputs">
                    <input type="number" name="duration_options[]" min="15" max="480" step="15" placeholder="e.g. 30" required>
                </div>
                <button type="button" class="course-add-duration">＋ Add another duration</button>
            </div>
            <label class="course-description">Description / learning focus<textarea name="description" rows="2" placeholder="Course overview and learning goals"></textarea></label>
            <div class="course-form-actions"><button type="submit" class="course-primary-btn">＋ Create course</button></div>
        </form>
    </section>

    <div class="courses-list-heading">
        <div><h2>Course catalogue</h2><p>Sort by course name, minimum duration or current enrolment.</p></div>
        <div class="course-sort-controls"><label for="courseSort">Sort by</label><select id="courseSort"><option value="name">Course name</option><option value="duration">Minimum duration</option><option value="students">Enrolled students</option></select><button type="button" id="courseSortDirection" class="course-secondary-btn" aria-label="Toggle sort direction">A–Z ↑</button><span><?= count($courses) ?> total</span></div>
    </div>

    <div class="course-cards" id="courseCards">
    <?php foreach ($courses as $course):
        $cid=(int)$course['course_id'];
        $courseDurations=course_duration_values($course['duration_options'] ?? '');
        $minDuration=$courseDurations[0] ?? 0;
        $recentTeachers=$teacherMap[$cid] ?? [];
    ?>
        <details class="course-card" data-name="<?= e(mb_strtolower($course['course_name'])) ?>" data-duration="<?= $minDuration ?>" data-students="<?= (int)$course['enrolled_count'] ?>" data-course-id="<?= $cid ?>">
            <summary>
                <span class="course-card-name"><?= e($course['course_name']) ?></span>
                <span class="course-card-meta"><?= e($course['class_mode']) ?> · Minimum RM <?= number_format((float)$course['minimum_fee'],2) ?>/month · Available durations: <?= $courseDurations ? e(implode(', ', $courseDurations)).' min' : 'Not set' ?></span>
                <span class="course-enrollment-count" title="Currently enrolled students"><strong><?= (int)$course['enrolled_count'] ?></strong><small>students</small></span>
                <span class="course-status <?= (int)$course['is_active']===1?'active':'inactive' ?>"><?= (int)$course['is_active']===1?'Active':'Inactive' ?></span>
            </summary>
            <div class="course-card-body">
                <?php if (!empty($course['description'])): ?><p class="course-card-description"><?= e($course['description']) ?></p><?php endif; ?>
                <div class="course-card-info">
                    <div><span class="course-info-label">Recommended age</span><strong><?= e($course['age_range'] ?: 'Not specified') ?></strong></div>
                    <div><span class="course-info-label">Available lesson durations</span><strong><?= $courseDurations ? e(implode(' · ', array_map(static fn($minutes) => $minutes.' min', $courseDurations))) : 'Not set' ?></strong></div>
                    <div><span class="course-info-label">Enrolled students</span><a class="course-schedule-link" href="<?= e(url_path('schedule.php?course_id='.$cid)) ?>"><?= (int)$course['enrolled_count'] ?> student<?= (int)$course['enrolled_count']===1?'':'s' ?> · View schedule ↗</a></div>
                    <div><span class="course-info-label">Recently taught by</span>
                        <?php if ($recentTeachers): ?><div class="course-teacher-list">
                            <?php foreach (array_slice($recentTeachers,0,3) as $teacher): $teacherMonth=!empty($teacher['last_taught'])?date('Y-m',strtotime($teacher['last_taught'])):date('Y-m'); ?>
                                <a href="<?= e(url_path('schedule.php?course_id='.$cid.'&teacher_id='.(int)$teacher['user_id'].'&month='.$teacherMonth)) ?>"><?= e($teacher['username']) ?><small><?= e(date('d M Y',strtotime($teacher['last_taught']))) ?></small></a>
                            <?php endforeach; ?>
                            <?php if (count($recentTeachers)>3): ?><span class="course-more-teachers">+<?= count($recentTeachers)-3 ?> more</span><?php endif; ?>
                        </div><?php else: ?><span class="course-muted">No lessons recorded yet</span><?php endif; ?>
                    </div>
                </div>
                <form method="post" class="course-edit-form">
                    <input type="hidden" name="action" value="update"><input type="hidden" name="course_id" value="<?= $cid ?>">
                    <div class="course-form">
                        <label>Course name<input name="course_name" maxlength="120" required value="<?= e($course['course_name']) ?>"></label>
                        <label>Class format<select name="class_mode"><?php foreach (['Individual','Individual / small group','Small group'] as $m): ?><option <?= $course['class_mode']===$m?'selected':'' ?>><?= e($m) ?></option><?php endforeach; ?></select></label>
                        <label>Minimum monthly fee (RM)<input type="number" name="minimum_fee" min="0" step="0.01" required value="<?= e(number_format((float)$course['minimum_fee'],2,'.','')) ?>"></label>
                        <label>Recommended age<input name="age_range" maxlength="40" value="<?= e($course['age_range']??'') ?>"></label>
                        <div class="course-duration-field">
                            <span>Available lesson durations (minutes)</span>
                            <div class="course-duration-inputs">
                                <?php foreach (course_duration_inputs($course['duration_options'] ?? '') as $durationInput): ?>
                                    <input type="number" name="duration_options[]" min="15" max="480" step="15" placeholder="e.g. 30" required value="<?= e((string) $durationInput) ?>">
                                <?php endforeach; ?>
                            </div>
                            <button type="button" class="course-add-duration">＋ Add another duration</button>
                        </div>
                        <label class="course-description">Description / learning focus<textarea name="description" rows="2"><?= e($course['description']??'') ?></textarea></label>
                    </div>
                    <div class="course-edit-actions"><button type="submit" class="course-primary-btn">Save course</button></div>
                </form>
                <form method="post" class="course-toggle-form"><input type="hidden" name="action" value="toggle"><input type="hidden" name="course_id" value="<?= $cid ?>"><button class="course-secondary-btn" type="submit"><?= (int)$course['is_active']===1?'Deactivate course':'Reactivate course' ?></button></form>
            </div>
        </details>
    <?php endforeach; ?>
    </div>
</section>
<script>
(function () {
    document.querySelectorAll('.course-duration-field').forEach(function (field) {
        var list = field.querySelector('.course-duration-inputs');
        var addButton = field.querySelector('.course-add-duration');
        if (!list || !addButton) return;
        addButton.addEventListener('click', function () {
            var input = document.createElement('input');
            input.type = 'number';
            input.name = 'duration_options[]';
            input.min = '15';
            input.max = '480';
            input.step = '15';
            input.placeholder = 'e.g. 45';
            input.required = true;
            list.appendChild(input);
            input.focus();
        });
        list.addEventListener('input', function (event) {
            if (event.target.matches('input') && event.target.value.trim() !== '') {
                event.target.setCustomValidity('');
            }
        });
    });

    var cards = document.getElementById('courseCards');
    var sort = document.getElementById('courseSort');
    var direction = document.getElementById('courseSortDirection');
    if (!cards || !sort || !direction) return;
    var descending = false;
    function renderSort() {
        var key = sort.value;
        var list = Array.from(cards.querySelectorAll('.course-card'));
        list.sort(function (a, b) {
            var av = a.getAttribute('data-' + key) || '';
            var bv = b.getAttribute('data-' + key) || '';
            var cmp = key === 'name' ? av.localeCompare(bv) : Number(av) - Number(bv);
            return descending ? -cmp : cmp;
        });
        list.forEach(function (card) { cards.appendChild(card); });
        direction.textContent = key === 'name' ? (descending ? 'Z–A ↓' : 'A–Z ↑') : (descending ? 'High–low ↓' : 'Low–high ↑');
    }
    sort.addEventListener('change', renderSort);
    direction.addEventListener('click', function () { descending = !descending; renderSort(); });
    renderSort();
})();
</script>
    <?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
