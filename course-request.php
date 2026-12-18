<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/classes/StudentRequestSchedule.php';

$user = current_user();
$isStudent = $user && normalize_role($user['role'] ?? '') === 'STUDENT';
$dbReady = is_database_connected();
$courses = [];
$selectedCourse = null;
$error = '';
$success = flash_get('course_request_success');
$old = $_POST;

if ($dbReady) {
    try {
        $courses = db()->query(
            "SELECT course_id, course_name, duration_options
             FROM courses WHERE is_active = 1 ORDER BY course_name"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $error = 'The course list is temporarily unavailable.';
    }
}

$courseId = (int) ($_GET['course_id'] ?? $_POST['course_id'] ?? 0);
foreach ($courses as $course) {
    if ((int) $course['course_id'] === $courseId) {
        $selectedCourse = $course;
        break;
    }
}

function course_request_duration_options(?string $value): array {
    $parts = preg_split('/[,;|\\/\\r\\n]+/', (string) $value);
    $options = [];
    foreach ($parts ?: [] as $part) {
        $label = trim($part);
        if ($label === '') continue;

        if (!preg_match('/^(\\d+(?:\\.\\d+)?)\\s*(minutes?|mins?|m|hours?|hrs?|h)?$/i', $label, $match)) {
            continue;
        }

        $amount = (float) $match[1];
        $unit = strtolower($match[2] ?? '');
        $minutes = (int) round(in_array($unit, ['hour', 'hours', 'hr', 'hrs', 'h'], true) ? $amount * 60 : $amount);
        if ($minutes <= 0 || $minutes > 480 || $minutes % 15 !== 0) continue;

        $display = $minutes . ' min';
        if (!in_array($minutes, array_column($options, 'minutes'), true)) {
            $options[] = ['label' => $display, 'minutes' => $minutes];
        }
    }
    return $options;
}

// Live preview uses the signed-in student's identity, never a supplied student ID.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['check_schedule'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if (!$isStudent) {
            http_response_code(403);
            echo json_encode(['error'=>'Please sign in with your student account.']);
            exit;
        }
        if (!$dbReady || $error !== '' || !$lessonsManager) throw new LogicException('Scheduling unavailable.');
        if (!$selectedCourse) throw new InvalidArgumentException('Please choose an available course.');
        $duration = (int)($_GET['lesson_duration'] ?? 0);
        if (!in_array($duration, array_column(course_request_duration_options($selectedCourse['duration_options'] ?? ''),'minutes'),true)) {
            throw new InvalidArgumentException('Choose an offered lesson duration.');
        }
        $days = $_GET['preferred_days'] ?? [];
        if (!is_array($days) || array_filter($days, static fn($d)=>!is_string($d))) throw new InvalidArgumentException('Choose valid preferred days.');
        $start = is_string($_GET['preferred_time_start'] ?? null) ? $_GET['preferred_time_start'] : '';
        $date = is_string($_GET['preferred_start_date'] ?? null) ? $_GET['preferred_start_date'] : '';
        $conflicts = StudentRequestSchedule::check(db(), $lessonsManager, (int)$user['user_id'], $days, $date, $start, $duration);
        echo json_encode(['conflicts'=>$conflicts], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        echo json_encode(['error'=>$e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(503);
        echo json_encode(['error'=>'Schedule check is temporarily unavailable.']);
    }
    exit;
}

if (empty($_SESSION['course_request_token'])) {
    $_SESSION['course_request_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $dbReady && $error === '') {
    if (!$isStudent) redirect_to('account.php?mode=login');
    $requestDb = null;
    try {
        if (!hash_equals((string) $_SESSION['course_request_token'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Your form session expired. Please refresh the page and try again.');
        }
        if (trim((string) ($_POST['website'] ?? '')) !== '') {
            throw new RuntimeException('Unable to submit this request.');
        }

        $courseId = (int) ($_POST['course_id'] ?? 0);
        $stmt = db()->prepare('SELECT course_id, course_name, duration_options FROM courses WHERE course_id=? AND is_active=1');
        $stmt->execute([$courseId]);
        $selectedCourse = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$selectedCourse) {
            throw new RuntimeException('Please choose an available course.');
        }

        $studentId = (int) ($user['user_id'] ?? 0);
        $name = trim((string) ($user['username'] ?? ''));
        $email = trim((string) ($user['email'] ?? ''));
        if ($studentId <= 0 || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Please make sure your student account has a valid email address before submitting a course request.');
        }
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $age = trim((string) ($_POST['student_age'] ?? ''));
        $days = $_POST['preferred_days'] ?? [];
        $timeStart = trim((string) ($_POST['preferred_time_start'] ?? ''));
        $duration = (int) ($_POST['lesson_duration'] ?? 0);
        $startDate = trim((string) ($_POST['preferred_start_date'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));

        if ($name === '' || mb_strlen($name) > 120) throw new RuntimeException('Please enter your name (maximum 120 characters).');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) throw new RuntimeException('Please enter a valid email address.');
        if ($phone === '' || mb_strlen($phone) > 40) throw new RuntimeException('Please enter a contact number.');
        if (!is_array($days)) $days = [];
        $allowedDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
        if (in_array('Sunday',$days,true)) throw new RuntimeException('Sunday is closed. Please choose Monday to Saturday.');
        $days = array_values(array_unique(array_intersect($allowedDays, array_filter($days,'is_string'))));
        if (!$days) throw new RuntimeException('Please select at least one preferred day.');
        $availableDurations = course_request_duration_options($selectedCourse['duration_options'] ?? '');
        $validDuration = false;
        foreach ($availableDurations as $option) {
            if ($option['minutes'] === $duration) {
                $validDuration = true;
                break;
            }
        }
        if (!$validDuration) {
            throw new RuntimeException('Please choose one of the available lesson durations for this course.');
        }
        if (!preg_match('/^([01]\\d|2[0-3]):[0-5]\\d$/', $timeStart)) {
            throw new RuntimeException('Please choose a valid class start time.');
        }
        [$startHour, $startMinute] = array_map('intval', explode(':', $timeStart));
        $endTotalMinutes = ($startHour * 60) + $startMinute + $duration;
        if ($endTotalMinutes >= 24 * 60) {
            throw new RuntimeException('This lesson would finish after midnight. Please choose an earlier start time.');
        }
        $timeEnd = sprintf('%02d:%02d', intdiv($endTotalMinutes, 60), $endTotalMinutes % 60);
        if ($lessonsManager === null) throw new RuntimeException('The scheduling service is temporarily unavailable.');
        $durationLabel = $duration . ' min';
        if ($startDate !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !checkdate((int)substr($startDate,5,2),(int)substr($startDate,8,2),(int)substr($startDate,0,4)) || $startDate < date('Y-m-d'))) {
            throw new RuntimeException('Please choose a start date from today onwards.');
        }
        if (mb_strlen($age) > 30 || mb_strlen($notes) > 3000) {
            throw new RuntimeException('One of your answers is too long. Please shorten it and try again.');
        }

        // Repeat the preview against the latest timetable before accepting a request.
        $conflicts = StudentRequestSchedule::check(db(), $lessonsManager, $studentId, $days, $startDate, $timeStart, $duration);
        if ($conflicts) throw new RuntimeException('Your preferred schedule overlaps an existing class: ' . implode('; ', $conflicts) . '. Please change the time or deselect conflicting days.');

        // The catalogue may have changed since the student selected this course.
        // Hold its row lock until the new request exists, so deletion cannot race it.
        $requestDb = db();
        $requestDb->beginTransaction();
        $lockedCourse = $requestDb->prepare('SELECT course_id, course_name, duration_options FROM courses WHERE course_id=? AND is_active=1 FOR UPDATE');
        $lockedCourse->execute([$courseId]);
        $selectedCourse = $lockedCourse->fetch(PDO::FETCH_ASSOC);
        if (!$selectedCourse || !in_array($duration, array_column(course_request_duration_options($selectedCourse['duration_options'] ?? ''),'minutes'), true)) {
            throw new RuntimeException('The course or its available durations have changed. Refresh the page and choose again.');
        }

        $insert = $requestDb->prepare(
            "INSERT INTO course_requests
             (student_id, course_id, course_name, full_name, email, phone, student_age, lesson_duration,
              preferred_days, preferred_time_start, preferred_time_end, preferred_start_date, notes)
             VALUES
             (:student_id, :course_id, :course_name, :full_name, :email, :phone, :student_age, :lesson_duration,
              :preferred_days, :time_start, :time_end, :start_date, :notes)"
        );
        $insert->execute([
            'student_id' => $studentId,
            'course_id' => (int) $selectedCourse['course_id'],
            'course_name' => $selectedCourse['course_name'],
            'full_name' => $name,
            'email' => $email,
            'phone' => $phone,
            'student_age' => $age ?: null,
            'lesson_duration' => $durationLabel,
            'preferred_days' => implode(', ', $days),
            'time_start' => $timeStart . ':00',
            'time_end' => $timeEnd . ':00',
            'start_date' => $startDate ?: null,
            'notes' => $notes ?: null,
        ]);

        $requestDb->commit();
        $_SESSION['course_request_token'] = bin2hex(random_bytes(32));
        flash_set('course_request_success', 'Your course request has been submitted. Our team will contact you to discuss the available schedule.');
        redirect_to('course-request.php');
    } catch (Throwable $e) {
        if ($requestDb && $requestDb->inTransaction()) $requestDb->rollBack();
        $error = ($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException)))
            ? $e->getMessage()
            : 'We could not save your request. Please check that the course request database migration has been installed.';
    }
}

$pageTitle = 'Course Request';
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/courses.css') . '?v=' . filemtime(__DIR__ . '/assets/css/courses.css')) ?>">
<main class="course-request-page">
    <div class="course-request-heading">
        <p class="courses-eyebrow">TAKE THE NEXT STEP</p>
        <h1>Find a lesson time that works for you.</h1>
        <p>Tell us a little about the student and your preferred schedule. Our team will review your request and contact you to confirm availability.</p>
    </div>

    <?php if ($success): ?><div class="courses-alert success"><?= e($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="courses-alert error"><?= e($error) ?></div><?php endif; ?>
    <?php if (!$dbReady): ?>
        <div class="courses-alert error">The course request form is temporarily unavailable because the database is not connected.</div>
    <?php elseif (!$courses): ?>
        <div class="courses-alert">There are no active courses available for requests at the moment.</div>
    <?php elseif (!$isStudent): ?>
        <div class="courses-alert">
            <strong>A student account is required.</strong>
            <p>Please sign up or log in with your student account before submitting a course request. Your request will be linked to your account automatically.</p>
            <div class="course-request-auth-actions">
                <a class="course-primary-btn" href="<?= e(url_path('account.php?mode=register&request_course=' . (int)$courseId)) ?>">Sign up</a>
                <a class="course-secondary-btn" href="<?= e(url_path('account.php?mode=login&request_course=' . (int)$courseId)) ?>">Log in</a>
            </div>
        </div>
    <?php else: ?>
    <form method="post" class="course-request-form">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['course_request_token']) ?>">
        <div class="course-request-honeypot" aria-hidden="true"><label>Leave this field empty<input name="website" tabindex="-1" autocomplete="off"></label></div>

        <section class="course-request-section">
            <div class="course-request-section-title"><span>01</span><div><h2>Course and student</h2><p>Choose the course you are interested in.</p></div></div>
            <div class="course-request-fields">
                <label class="request-field">Course
                    <select name="course_id" id="requestCourse" required>
                        <option value="">Select a course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) $course['course_id'] ?>" <?= $courseId === (int) $course['course_id'] ? 'selected' : '' ?>><?= e($course['course_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="request-field"><span>Student account</span><strong><?= e($user['username']) ?></strong><small><?= e($user['email'] ?? '') ?></small></div>
                <label class="request-field">Student's age (optional)<input name="student_age" maxlength="30" value="<?= e($old['student_age'] ?? '') ?>" placeholder="e.g. 12"></label>
                <label class="request-field">Lesson duration
                    <select name="lesson_duration" id="requestDuration" required>
                        <option value="">Select a duration</option>
                        <?php foreach (course_request_duration_options($selectedCourse['duration_options'] ?? '') as $durationOption): ?>
                            <option value="<?= (int) $durationOption['minutes'] ?>" <?= (int)($old['lesson_duration'] ?? 0) === $durationOption['minutes'] ? 'selected' : '' ?>><?= e($durationOption['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
        </section>

        <section class="course-request-section">
            <div class="course-request-section-title"><span>02</span><div><h2>Preferred schedule</h2><p>Select all days that could work for you. We check your registered classes for each selected weekday during its first lesson month.</p></div></div>
            <div class="request-day-grid">
                <?php foreach (['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'] as $day): ?>
                    <label<?= $day==='Sunday'?' class="is-closed" title="Sunday — closed"':'' ?>><input type="checkbox" name="preferred_days[]" value="<?= $day ?>" <?= $day==='Sunday'?'disabled':(in_array($day,(array)($old['preferred_days']??[]),true)?'checked':'') ?>><span><?= substr($day,0,3) ?><?php if($day==='Sunday'): ?><small>Closed</small><?php endif; ?></span></label>
                <?php endforeach; ?>
            </div>
            <div class="course-request-fields schedule-fields">
                <label class="request-field">Preferred class start time<input type="time" id="requestStartTime" name="preferred_time_start" step="900" required value="<?= e($old['preferred_time_start'] ?? '15:00') ?>"></label>
                <div class="request-field"><span>Calculated class end time</span><output id="requestEndTime" class="request-time-preview">Select a lesson duration and start time</output></div>
                <label class="request-field">Preferred start date<input type="date" id="requestStartDate" name="preferred_start_date" min="<?= date('Y-m-d') ?>" value="<?= e($old['preferred_start_date'] ?? date('Y-m-d')) ?>"></label>
            </div>
            <div id="requestScheduleStatus" class="courses-alert" role="status" aria-live="polite" hidden></div>
        </section>

        <section class="course-request-section">
            <div class="course-request-section-title"><span>03</span><div><h2>Contact details</h2><p>How can we reach you about this request?</p></div></div>
            <div class="course-request-fields">
                <label class="request-field">Phone number<input type="tel" name="phone" maxlength="40" required value="<?= e($old['phone'] ?? '') ?>" placeholder="+60 12-345 6789"></label>
                <label class="request-field request-notes">Additional information (optional)<textarea name="notes" rows="3" maxlength="3000" placeholder="Previous experience, special requests, or anything else we should know"><?= e($old['notes'] ?? '') ?></textarea></label>
            </div>
        </section>

        <div class="course-request-submit">
            <p>Submitting this form is a request only. Your class is not confirmed until our team contacts you.</p>
            <button type="submit" id="requestSubmit" class="course-primary-btn">Submit course request</button>
        </div>
    </form>
    <?php endif; ?>
</main>

<script>
(function () {
    var courses = <?= json_encode(array_map(static fn($course) => [
        'id' => (int) $course['course_id'],
        'durations' => course_request_duration_options($course['duration_options'] ?? ''),
    ], $courses), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    var courseSelect = document.getElementById('requestCourse');
    var durationSelect = document.getElementById('requestDuration');
    var startInput = document.getElementById('requestStartTime');
    var endOutput = document.getElementById('requestEndTime');

    function updateEndTime() {
        if (!durationSelect || !startInput || !endOutput) return;
        var minutes = Number(durationSelect.value);
        var match = /^(\d{2}):(\d{2})$/.exec(startInput.value);
        if (!minutes || !match) {
            endOutput.textContent = 'Select a lesson duration and start time';
            return;
        }
        var total = (Number(match[1]) * 60) + Number(match[2]) + minutes;
        if (total >= 1440) {
            endOutput.textContent = 'End time would be after midnight';
            return;
        }
        var hour = Math.floor(total / 60);
        var minute = total % 60;
        var date = new Date(2000, 0, 1, hour, minute);
        endOutput.textContent = date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    function updateDurations() {
        if (!courseSelect || !durationSelect) return;
        var course = courses.find(function (item) { return item.id === Number(courseSelect.value); });
        var previous = durationSelect.value;
        durationSelect.innerHTML = '<option value="">Select a duration</option>';
        (course ? course.durations : []).forEach(function (item) {
            var option = document.createElement('option');
            option.value = item.minutes;
            option.textContent = item.label;
            durationSelect.appendChild(option);
        });
        if (course && course.durations.some(function (item) { return String(item.minutes) === previous; })) {
            durationSelect.value = previous;
        }
        updateEndTime();
    }

    var scheduleStatus = document.getElementById('requestScheduleStatus');
    var dateInput = document.getElementById('requestStartDate');
    var submit = document.getElementById('requestSubmit');
    var dayInputs = Array.from(document.querySelectorAll('input[name="preferred_days[]"]'));
    var timer, active, revision = 0;

    function showSchedule(message, kind, block) {
        scheduleStatus.hidden = !message;
        scheduleStatus.className = 'courses-alert' + (kind ? ' ' + kind : '');
        scheduleStatus.textContent = message;
        submit.disabled = block;
    }

    function queueScheduleCheck() {
        if (!scheduleStatus || !submit || !courseSelect || !durationSelect || !startInput || !dateInput) return;
        clearTimeout(timer);
        if (active) active.abort();
        var id = ++revision;
        var days = dayInputs.filter(function (input) { return input.checked && !input.disabled; });
        if (!courseSelect.value || !durationSelect.value || !startInput.value || !days.length) {
            showSchedule('Choose a course, lesson duration, time and preferred day to check your schedule.', '', false);
            return;
        }
        showSchedule('Checking your registered classes…', '', true);
        timer = setTimeout(async function () {
            active = new AbortController();
            var url = new URL(window.location.href);
            url.search = '';
            url.searchParams.set('check_schedule','1');
            url.searchParams.set('course_id',courseSelect.value);
            url.searchParams.set('lesson_duration',durationSelect.value);
            url.searchParams.set('preferred_time_start',startInput.value);
            url.searchParams.set('preferred_start_date',dateInput.value);
            days.forEach(function (day) { url.searchParams.append('preferred_days[]',day.value); });
            try {
                var response = await fetch(url, {signal: active.signal, cache:'no-store', credentials:'same-origin'});
                var result = await response.json();
                if (id !== revision) return;
                if (response.status === 422) {
                    showSchedule(result.error || 'Choose a valid lesson schedule.', 'error', true);
                } else if (!response.ok || !Array.isArray(result.conflicts)) {
                    throw new Error('Preview unavailable');
                } else if (result.conflicts.length) {
                    showSchedule('Schedule conflict: ' + result.conflicts.join('; ') + '. Change the time or deselect the conflicting day.', 'error', true);
                } else {
                    showSchedule('No clashes with your registered classes in the initial lesson month(s). Teacher availability is confirmed separately.', 'success', false);
                }
            } catch (error) {
                if (id !== revision || error.name === 'AbortError') return;
                // A failed preview is not a successful check: the server still
                // validates the current schedule before accepting the form.
                showSchedule('Live schedule check unavailable. Your timetable will be checked when you submit.', '', false);
            }
        }, 180);
    }

    if (courseSelect) courseSelect.addEventListener('change', updateDurations);
    if (durationSelect) durationSelect.addEventListener('change', updateEndTime);
    if (startInput) startInput.addEventListener('input', updateEndTime);
    [courseSelect,durationSelect,dateInput].concat(dayInputs).forEach(function (input) { if (input) input.addEventListener('change', queueScheduleCheck); });
    if (startInput) startInput.addEventListener('input', queueScheduleCheck);
    updateEndTime();
    queueScheduleCheck();
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
