<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/activity-record.php';
require_once __DIR__ . '/includes/verification_mail.php';
require_once __DIR__ . '/includes/account-month-summary.php';

$user = current_user();
if (!$user && isset($_GET['request_course'])) {
    $_SESSION['pending_course_request'] = max(0, (int) $_GET['request_course']);
}
$authError = null;
$authMode = ($_GET['mode'] ?? '') === 'register' ? 'register' : 'login';
$loginUsername = trim($_POST['login_username'] ?? '');
$registerUsername = trim($_POST['register_username'] ?? '');
$registerEmail = trim($_POST['register_email'] ?? '');
$summary = [
    'completed_sections' => 0,
    'total_sections' => 0,
    'session_count' => 0,
    'avg_score' => 0,
    'avg_accuracy' => 0,
    'best_score' => 0,
    'avg_timing_ms' => 0,
    'midi_count' => 0,
    'activity_count' => 0,
];
$rankGroups = array_fill_keys(['A', 'B', 'C', 'D', 'F'], []);
$recentActivities = [];
$profileMonth=account_summary_month($_GET['month']??null);
$profileSnapshot=null;
$profileSummaryError=false;
$adminFeeSummary=null;
$accountError = null;

// Admins may open another user's read-only profile from User Management.
// Teachers and students are always restricted to their own account.
$requestedProfileId = (int) ($_GET['profile_id'] ?? 0);
$viewingOtherProfile = false;
if ($user && $requestedProfileId > 0) {
    if (normalize_role($user['role'] ?? '') !== 'ADMIN') {
        redirect_to('account.php');
    }
    $viewingOtherProfile = $requestedProfileId !== (int) $user['user_id'];
}
$profileUserId = $viewingOtherProfile ? $requestedProfileId : (int) ($user['user_id'] ?? 0);

if (!$user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $authAction = $_POST['auth_action'] ?? '';

    if ($authAction === 'login') {
        $authMode = 'login';
        $password = $_POST['login_password'] ?? '';

        if ($loginUsername === '' || $password === '') {
            $authError = 'Please enter both username/email and password.';
        } else {
            // Cancel registrations that were never activated before looking the
            // account up, so an expired account cannot be signed in to.
            psm_cancel_expired_registrations();

            try {
                $stmt = db()->prepare(
                'SELECT user_id, username, email, password_hash, role, classroom, classroom_status, email_verified_at
                    FROM users 
                    WHERE username = :username OR email = :email 
                    LIMIT 1'
                );

                $stmt->execute([
                    'username' => $loginUsername,
                    'email' => $loginUsername
                ]);                 
                $loginUser = $stmt->fetch();

                if ($loginUser && password_verify($password, $loginUser['password_hash'])) {
                    // An unactivated account gets no session; it goes to activation
                    // instead. Accounts without an email address are never gated,
                    // because no code could ever reach them.
                    if (empty($loginUser['email_verified_at']) && trim((string) $loginUser['email']) !== '') {
                        session_regenerate_id(true);
                        $_SESSION['pending_verify_user_id'] = (int) $loginUser['user_id'];
                        $_SESSION['pending_verify_email'] = (string) $loginUser['email'];
                        $_SESSION['pending_verify_username'] = (string) $loginUser['username'];
                        flash_set('error', 'Your account is not activated yet. Enter your activation code or request a new link.');
                        redirect_to('verify_email.php');
                    }

                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $loginUser['user_id'];
                    $_SESSION['auth_password_fingerprint'] = hash('sha256', $loginUser['password_hash']);
                    unset($_SESSION['pending_verify_user_id'], $_SESSION['pending_verify_email'], $_SESSION['pending_verify_username']);
                    $_SESSION['username'] = $loginUser['username'];
                    $_SESSION['email'] = $loginUser['email'];
                    $_SESSION['role'] = normalize_role($loginUser['role']);
                    $_SESSION['classroom'] = $loginUser['classroom'];
                    $_SESSION['classroom_status'] = $loginUser['classroom_status'];

                    db()->prepare('UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE user_id = :user_id')
                        ->execute(['user_id' => $loginUser['user_id']]);

                    $requestedCourse = $_SESSION['pending_course_request'] ?? null;
                    unset($_SESSION['pending_course_request']);
                    if ($requestedCourse !== null && $_SESSION['role'] === 'STUDENT') {
                        redirect_to('course-request.php' . ($requestedCourse ? '?course_id=' . (int)$requestedCourse : ''));
                    }
                    redirect_to('account.php');
                }

                $authError = 'Invalid username/email or password.';
                } catch (Throwable $exception) {
                    error_log('[PSM login] ' . $exception->getMessage());
                    $authError = 'Login is temporarily unavailable. Please try again.';
                }
        }
    } elseif ($authAction === 'register') {
        $authMode = 'register';
        $password = $_POST['register_password'] ?? '';

        if ($registerUsername === '' || $registerEmail === '' || $password === '') {
            $authError = 'Please fill in all registration fields.';
        } elseif (!filter_var($registerEmail, FILTER_VALIDATE_EMAIL)) {
            $authError = 'Please enter a valid email address.';
        } elseif (strlen($password) < 6) {
            $authError = 'Password must be at least 6 characters.';
        } elseif (($registrationConflict = psm_registration_conflict($registerUsername, $registerEmail)) !== null) {
            // That call also cancels accounts registered earlier but never
            // activated, so an abandoned registration cannot reserve a username
            // or email forever.
            $authError = $registrationConflict;
        } else {
            try {
                $stmt = db()->prepare(
                    'INSERT INTO users (username, email, password_hash, role, classroom_status, email_verified_at) 
                     VALUES (:username, :email, :password_hash, :role, "NONE", NULL)'
                );
                $stmt->execute([
                    'username' => $registerUsername,
                    'email' => $registerEmail,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'role' => 'STUDENT',
                ]);
                
                $newUserId = (int) db()->lastInsertId();
                if (isset($tutorialManager)) {
                    $tutorialManager->initUserProgress($newUserId);
                }

                session_regenerate_id(true);
                $_SESSION['pending_verify_user_id'] = $newUserId;
                $_SESSION['pending_verify_email'] = $registerEmail;
                $_SESSION['pending_verify_username'] = $registerUsername;
                $sendResult = send_verification_code($registerEmail, $registerUsername, $newUserId);
                if (!empty($sendResult['success'])) {
                    flash_set('success', 'Account created. Check your email for your activation link or code.');
                } else {
                    flash_set('error', 'Account created but the activation email could not be sent. Please request a new link below.');
                }
                redirect_to('verify_email.php');
            } catch (PDOException $exception) {
                $authError = $exception->getCode() === '23000'
                    ? 'Username or email already exists.'
                    : 'Registration failed. Please check the PSM database connection.';
            } catch (Throwable $exception) {
                $authError = 'Registration failed because the PSM database is not connected yet.';
            }
        }
    }
}

/* ---------------- USER DATA ---------------- */
$userInfo = null;
if ($user && is_database_connected()) {
    try {
        $db = db();

        // FULL ACCOUNT INFO
        $stmt = $db->prepare(
            'SELECT username, email, role, classroom, classroom_status, created_at, last_login
             FROM users
             WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $profileUserId]);
        $userInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$userInfo) {
            http_response_code(404);
            if ($viewingOtherProfile) {
                redirect_to('admin/users.php');
            }
            $accountError = 'Your account could not be found.';
        }
        if ($userInfo && isset($userInfo['role'])) {
            $userInfo['role'] = normalize_role($userInfo['role']);
        }

        // Fetch operational information for the authorized profile independently
        // of Studio history, so a missing learning module does not hide classes.
        try {
            if(!$lessonsManager)throw new RuntimeException('Scheduling module unavailable.');
            $profileRole=normalize_role($userInfo['role']??'');
            if(in_array($profileRole,['TEACHER','STUDENT'],true)){
                $profileSnapshot=account_month_snapshot($db,$lessonsManager,$profileMonth,[$profileUserId=>$profileRole])[$profileUserId];
            }elseif($profileRole==='ADMIN'){
                $q=$db->prepare("SELECT COALESCE(SUM(amount),0) AS total,COALESCE(SUM(CASE WHEN status='PAID' THEN amount ELSE 0 END),0) AS paid,COALESCE(SUM(CASE WHEN status='PENDING' THEN amount ELSE 0 END),0) AS pending,COALESCE(SUM(CASE WHEN status='UNPAID' THEN amount ELSE 0 END),0) AS unpaid FROM monthly_fees WHERE month=?");
                $q->execute([$profileMonth]);$adminFeeSummary=$q->fetch(PDO::FETCH_ASSOC);
            }
        }catch(Throwable $e){$profileSummaryError=true;}

        // Only refresh session fields when viewing the signed-in user's own account.
        if (!$viewingOtherProfile) {
            $_SESSION['classroom'] = $userInfo['classroom'] ?? null;
            $_SESSION['classroom_status'] = $userInfo['classroom_status'] ?? 'NONE';
        }

        $stmt = $db->query('SELECT COUNT(*) FROM tutorial_section');
        $summary['total_sections'] = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('SELECT COUNT(*) FROM user_progress WHERE user_id = :user_id AND is_completed = 1');
        $stmt->execute(['user_id' => $profileUserId]);
        $summary['completed_sections'] = (int) $stmt->fetchColumn();

        $stmt = $db->prepare(
            'SELECT
                COUNT(*) AS session_count,
                0 AS avg_score,
                COALESCE(ROUND(AVG(accuracy), 1), 0) AS avg_accuracy,
                0 AS best_score,
                COALESCE(ROUND(AVG(averageSpeed)), 0) AS avg_timing_ms
             FROM performance_session
             WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $profileUserId]);
        $performance = $stmt->fetch() ?: [];
        $summary = array_merge($summary, $performance);

        $stmt = $db->prepare('SELECT COUNT(*) FROM midi_file WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $profileUserId]);
        $summary['midi_count'] = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('SELECT COUNT(*) FROM user_activity_log WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $profileUserId]);
        $summary['activity_count'] = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('SELECT JSON_VALUE(a.attribute, "$.summary_json.rank") AS song_rank,
                JSON_VALUE(a.attribute, "$.summary_json.song") AS recorded_title,
                m.song_id, song.song_name
            FROM user_activity_log a
            LEFT JOIN performance_session ps ON ps.user_id = a.user_id
                AND ps.session_id = JSON_VALUE(a.attribute, "$.related_session_id")
            LEFT JOIN midi_file m ON m.midi_id = ps.midi_id
            LEFT JOIN song ON song.song_id = m.song_id
            WHERE a.user_id = :user_id AND a.activity_type = "PIANO_PLAY"');
        $stmt->execute(['user_id' => $profileUserId]);
        $bestSongs = [];
        $ranks = array_flip(['A+', 'A', 'A-', 'B+', 'B', 'B-', 'C+', 'C', 'C-', 'D+', 'D', 'D-', 'F']);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rank = strtoupper(trim($row['song_rank'] ?? ''));
            $title = trim($row['song_name'] ?? $row['recorded_title'] ?? '');
            if (!isset($ranks[$rank]) || $title === '') continue;
            $key = $row['song_id'] ? 'song:' . $row['song_id'] : 'file:' . strtolower($title);
            if (!isset($bestSongs[$key]) || $ranks[$rank] < $ranks[$bestSongs[$key]['rank']]) {
                $bestSongs[$key] = ['title' => $title, 'rank' => $rank];
            }
        }
        foreach ($bestSongs as $song) {
            $rankGroups[$song['rank'][0]][] = $song;
        }


        $activityAllowedPerPage = ['5', '10', 'all'];
        $activityPerPageChoice = strtolower(trim((string) ($_GET['per_page'] ?? '5')));
        if (!in_array($activityPerPageChoice, $activityAllowedPerPage, true)) {
            $activityPerPageChoice = '5';
        }
        $activityPerPage = $activityPerPageChoice === 'all'
            ? max(1, (int) $summary['activity_count'])
            : (int) $activityPerPageChoice;
        $activityPage = max(1, (int) ($_GET['activity_page'] ?? 1));
        $totalActivityPages = max(1, (int) ceil($summary['activity_count'] / $activityPerPage));
        if ($activityPage > $totalActivityPages) {
            $activityPage = $totalActivityPages;
        }
        $activityOffset = ($activityPage - 1) * $activityPerPage;

        $stmt = $db->prepare(
            'SELECT activity_id, activity_type, activity_title AS title, attribute, created_at
             FROM user_activity_log
             WHERE user_id = :user_id
             ORDER BY created_at DESC, activity_id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue('user_id', $profileUserId, PDO::PARAM_INT);
        $stmt->bindValue('limit', $activityPerPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', $activityOffset, PDO::PARAM_INT);
        $stmt->execute();
        $recentActivities = $stmt->fetchAll();

        // Parse attribute JSON for display
        foreach ($recentActivities as &$act) {
            $act = activity_record($act);
        }
        unset($act);

    } catch (Throwable $exception) {
        $accountError = 'Some account data could not be loaded. Please check the database migrations.';
    }
}

include __DIR__ . '/includes/header.php';
?>

<?php if (!$user): ?>
    <link rel="stylesheet" href="<?= e(url_path('assets/css/account.css')); ?>">
<?php endif; ?>
<?php if ($user): ?>
    <link rel="stylesheet" href="<?= e(url_path('assets/css/account_log.css')); ?>">
    <link rel="stylesheet" href="<?= e(url_path('assets/css/profile-library.css')); ?>">
    <link rel="stylesheet" href="<?= e(url_path('assets/css/user-directory.css').'?v='.filemtime(__DIR__.'/assets/css/user-directory.css')) ?>">
<?php endif; ?>

<div class="account-page-content">
    <div style="display: flex; flex-direction: row; width: 100%; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px;">
        <?php if ($user): ?>
            <h1 class="section-title"><?= $viewingOtherProfile ? 'Account Profile' : 'Account' ?></h1>
            <?php if(!$viewingOtherProfile&&normalize_role($user['role'])==='TEACHER'): ?><a class="directory-action" href="<?= e(url_path('teacher-availability.php')) ?>"><?= psm_icon('calendar') ?> My availability</a><?php endif; ?>
        <?php endif; ?>
    </div>

<?php if (!$user): ?>
    <?php if ($message = flash_get('success')): ?>
        <div class="alert success"><?php echo e($message); ?></div>
    <?php endif; ?>

    <?php if ($authError): ?>
        <div class="alert error"><?php echo e($authError); ?></div>
    <?php endif; ?>

    <div class="account-auth-layout">
        <section class="account-auth-intro">
            <p class="eyebrow">Piano learning, your way</p>
            <h1>Make every practice session count.</h1>
            <p>Keep your tutorials, songs, MIDI files, and performance progress together in one place.</p>
            <div class="auth-benefits" aria-label="Account benefits">
                <span>Track tutorial progress</span>
                <span>Review play sessions</span>
                <span>Build your MIDI library</span>
            </div>
        </section>

        <div class="account-auth-form">
            <div class="account-auth-tabs" aria-label="Account options">
                <a class="<?php echo $authMode === 'login' ? 'active' : ''; ?>" href="<?php echo e(url_path('account.php?mode=login')); ?>">Login</a>
                <a class="<?php echo $authMode === 'register' ? 'active' : ''; ?>" href="<?php echo e(url_path('account.php?mode=register')); ?>">Register</a>
            </div>

            <div class="account-auth-card">
                <?php if ($authMode === 'login'): ?>
                <section class="auth-panel" id="login-panel">
                    <h2>Welcome back</h2>
                    <p class="auth-panel-copy">Log in to continue your piano learning journey.</p>
                    <form class="form-panel compact" method="post" action="<?php echo e(url_path('account.php?mode=login')); ?>">
                        <input type="hidden" name="auth_action" value="login">

                        <label>
                            Username or Email
                            <input type="text" name="login_username" value="<?php echo e($loginUsername); ?>" autocomplete="username" required>
                        </label>

                        <label>
                            Password
                            <input type="password" name="login_password" autocomplete="current-password" required>
                        </label>

                        <p class="auth-panel-links"><a href="<?= e(url_path('forgot_password.php')); ?>">Forgot password?</a></p>
                        <button type="submit">Log In</button>
                    </form>
                    <p class="auth-panel-links"><a href="<?= e(url_path('verify_email.php')); ?>">Resend activation email</a></p>
                </section>
                <?php else: ?>

                <section class="auth-panel" id="register-panel">
                    <h2>Start learning</h2>
                    <p class="auth-panel-copy">Create an account to save your progress across sessions.</p>
                    <form class="form-panel compact" method="post" action="<?php echo e(url_path('account.php?mode=register')); ?>">
                        <input type="hidden" name="auth_action" value="register">

                        <label>
                            Username
                            <input type="text" name="register_username" value="<?php echo e($registerUsername); ?>" maxlength="100" autocomplete="username" required>
                        </label>

                        <label>
                            Email
                            <input type="email" name="register_email" value="<?php echo e($registerEmail); ?>" maxlength="100" autocomplete="email" required>
                        </label>

                        <label>
                            Password
                            <input type="password" name="register_password" minlength="6" autocomplete="new-password" required>
                        </label>

                        <button type="submit">Create Account</button>
                    </form>
                </section>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php else: ?>
    <?php if ($accountError): ?>
        <div class="alert error"><?= e($accountError) ?></div>
    <?php endif; ?>

    <?php if ($viewingOtherProfile): ?>
    <p><a class="text-button" href="<?= e(url_path('admin/users.php')) ?>">&larr; Back to User Management</a></p>
    <?php endif; ?>
    <div class="account-header">
        <div>
            <p class="eyebrow"><?= $viewingOtherProfile ? 'Account profile' : 'Signed in as' ?></p>
            <h2><?php echo e($userInfo['username'] ?? $user['username']); ?></h2>
        </div>
        <dl class="profile-facts">
            <div><dt>Email</dt><dd><?= e($userInfo['email'] ?? '—') ?></dd></div>
            <div><dt>Joined</dt><dd><?= e(substr($userInfo['created_at'] ?? '', 0, 10) ?: '—') ?></dd></div>
            <div><dt>Last login</dt><dd><?= e(substr($userInfo['last_login'] ?? '', 0, 10) ?: 'Never') ?></dd></div>
        </dl>
        <div class="role-pill"><?php echo e($userInfo['role'] ?? $user['role']); ?></div>
    </div>

    <?php $profileRole=normalize_role($userInfo['role']??'');$money=static fn($v)=>'RM '.number_format((float)$v,2); ?>
    <div class="profile-operations-heading">
        <div><p class="eyebrow">CLASSES &amp; BILLING</p><h2>Monthly overview</h2><p><?= e(date('F Y',strtotime($profileMonth.'-01'))) ?></p></div>
        <form method="get" class="directory-month"><?php if($viewingOtherProfile): ?><input type="hidden" name="profile_id" value="<?= $profileUserId ?>"><?php endif; ?><label for="profile-month">Summary month</label><input id="profile-month" type="month" name="month" value="<?= e($profileMonth) ?>" required><button class="directory-action" type="submit">Apply</button></form>
    </div>
    <?php if($profileSummaryError): ?><div class="alert error">Class and financial information could not be loaded.</div><?php endif; ?>
    <?php if($profileSnapshot!==null): $teacher=$profileRole==='TEACHER';$scheduleLink=account_month_links('schedule.php',$profileMonth,$profileRole,$profileUserId);$transactionLink=account_month_links('transactions.php',$profileMonth,$profileRole,$profileUserId); ?>
        <div class="profile-operations-grid">
            <a class="profile-operation" href="#registered-classes"><span><?= $teacher?'Assigned classes':'Registered classes' ?> <?= psm_icon('book') ?></span><strong><?= count($profileSnapshot['classes']) ?></strong><small><?= (int)$profileSnapshot['upcoming'] ?> upcoming lessons</small></a>
            <a class="profile-operation" href="<?= e(url_path($transactionLink)) ?>"><span><?= $teacher?'Commission total':'Monthly fees' ?> <?= psm_icon('wallet') ?></span><strong><?= e($money($profileSnapshot['total'])) ?></strong><small><?= e($money($profileSnapshot['paid'])) ?> completed</small></a>
            <a class="profile-operation" href="<?= e(url_path($transactionLink)) ?>"><span><?= $teacher?'Awaiting payment':'Outstanding fees' ?> <?= psm_icon('clock') ?></span><strong><?= e($money($profileSnapshot['unpaid']+$profileSnapshot['pending'])) ?></strong><small><?= e($money($profileSnapshot['pending'])) ?> pending review</small></a>
        </div>
        <?php if($teacher&&$profileSnapshot['mixed']>0): ?><p class="directory-note">Some historical commission records require proof review; their amount is included in total but not in awaiting payment.</p><?php endif; ?>
        <section class="profile-class-section" id="registered-classes">
            <div class="profile-class-heading"><div><h2><?= $teacher?'Assigned classes':'Registered classes' ?> <small><?= count($profileSnapshot['classes']) ?></small></h2><p>Non-cancelled classes in <?= e(date('F Y',strtotime($profileMonth.'-01'))) ?>. Weekly occurrences are grouped by class.</p></div><a class="directory-action" href="<?= e(url_path($scheduleLink)) ?>">Open schedule <?= psm_icon('external') ?></a></div>
            <?php if(!$profileSnapshot['classes']): ?><div class="directory-empty">No classes registered in this month.</div><?php else: ?>
            <div class="profile-class-list"><?php foreach($profileSnapshot['classes'] as $class):
                $link=$scheduleLink.'&'.http_build_query(['week'=>$class['date'],'lesson_id'=>$class['lesson_id']]); ?>
                <a class="profile-class-row" href="<?= e(url_path($link)) ?>"><span class="directory-avatar"><?= psm_icon('book') ?></span><span class="profile-class-name"><strong><?= e($class['name']) ?></strong><small><?= $teacher?(int)$class['students'].' student(s)':e($class['teacher']) ?></small></span><span class="profile-class-times"><?php foreach(array_keys($class['slots']) as $slot): ?><span><?= e($slot) ?></span><?php endforeach; ?></span><span class="profile-class-occurrences"><?= (int)$class['occurrences'] ?> lesson(s)</span><?= psm_icon('external') ?></a>
            <?php endforeach; ?></div><?php endif; ?>
        </section>
    <?php elseif($adminFeeSummary!==null): ?>
        <div class="profile-operations-grid">
            <a class="profile-operation" href="<?= e(url_path(account_month_links('schedule.php',$profileMonth,'ADMIN',$profileUserId))) ?>"><span>Schedule <?= psm_icon('calendar') ?></span><strong>Manage classes</strong><small>Open the selected month</small></a>
            <a class="profile-operation" href="<?= e(url_path(account_month_links('transactions.php',$profileMonth,'ADMIN',$profileUserId))) ?>"><span>Student fees billed <?= psm_icon('wallet') ?></span><strong><?= e($money($adminFeeSummary['total'])) ?></strong><small><?= e($money($adminFeeSummary['paid'])) ?> completed</small></a>
            <a class="profile-operation" href="<?= e(url_path(account_month_links('transactions.php',$profileMonth,'ADMIN',$profileUserId))) ?>"><span>Outstanding student fees <?= psm_icon('clock') ?></span><strong><?= e($money($adminFeeSummary['unpaid']+$adminFeeSummary['pending'])) ?></strong><small><?= e($money($adminFeeSummary['pending'])) ?> pending review</small></a>
        </div>
    <?php endif; ?>

    <section class="account-secondary" aria-label="Learning activity">
    <h2>Learning activity</h2>
    <div class="card-grid account-summary">
        <div class="card">
            <h3>Tutorial Progress</h3>
            <strong><?php echo e($summary['completed_sections']); ?> / <?php echo e($summary['total_sections']); ?></strong>
            <p><?php if ($summary['total_sections'] > 0 && $summary['completed_sections'] >= $summary['total_sections']): ?>
                <strong class="tutorial-award">★ Tutorial graduate</strong>
            <?php else: ?>Completed sections<?php endif; ?></p>
            <a href="<?= e(url_path('tutorial.php')) ?>">Open tutorials</a>
        </div>

        <div class="card">
            <h3>Performance Sessions</h3>
            <strong><?php echo e($summary['session_count']); ?></strong>
            <p>Saved play sessions</p><a href="<?= e(url_path('piano.php?mode=history')) ?>">Open piano history</a>
        </div>


        <div class="card">
            <h3>MIDI Library</h3>
            <strong><?php echo e($summary['midi_count']); ?></strong>
            <p>Uploaded MIDI files</p><a href="<?= e(url_path('my-songs.php')) ?>">Open My Songs</a>
        </div>

        <div class="card">
            <h3>Activity Log</h3>
            <strong><?php echo e($summary['activity_count']); ?></strong>
            <p>Saved games and piano rounds</p><a href="#profile-activity">View recent activity</a>
        </div>
    </div>

    <section class="data-section profile-data">
        <h2>Song achievements</h2>
        <p>Each song counts once, under its best recorded rank.</p>
        <?php foreach ($rankGroups as $letter => $songs): ?>
            <details class="achievement-rank"><summary><b><?= e($letter) ?></b> <?= count($songs) ?> <?= count($songs) === 1 ? 'song' : 'songs' ?></summary>
                <?php if ($songs): ?><ul><?php foreach ($songs as $song): ?>
                    <li><?= e($song['title']) ?> · <?= e($song['rank']) ?></li>
                <?php endforeach; ?></ul><?php else: ?><p>No songs at this rank yet.</p><?php endif; ?>
            </details>
        <?php endforeach; ?>
        <a href="<?= e(url_path('songs.php')) ?>">Choose a song</a>
    </section>

    <section class="data-section profile-data">
        <h2 id="profile-activity">Recent Activity</h2>
        <?php if (!$recentActivities): ?>
            <p class="empty-state">Game rounds and piano Play sessions will appear here after they are completed while logged in.</p>
        <?php else: ?>
            <?php if ((int) $summary['activity_count'] > 5): ?>
                <?php
                $pageStart = max(1, $activityPage - 2);
                $pageEnd = min($totalActivityPages, $activityPage + 2);
                ?>
                <nav class="pagination psm-pagination-top" aria-label="Activity pages, top">
                    <span class="pagination-count">Showing <?php echo e($summary['activity_count'] ? $activityOffset + 1 : 0); ?>–<?php echo e($activityOffset + count($recentActivities)); ?> of <?php echo e($summary['activity_count']); ?> items</span>
                    <form class="per-page-form" method="get" action="<?php echo e(url_path('account.php')); ?>">
                        <?php if ($viewingOtherProfile): ?><input type="hidden" name="profile_id" value="<?= (int) $profileUserId ?>"><?php endif; ?>
                        <label for="per-page-select-top">Show</label>
                        <select id="per-page-select-top" name="per_page" onchange="this.form.submit()">
                            <?php foreach ($activityAllowedPerPage as $perPageOption): ?>
                                <option value="<?php echo e($perPageOption); ?>" <?php echo $perPageOption === $activityPerPageChoice ? 'selected' : ''; ?>><?php echo $perPageOption === 'all' ? 'All' : e($perPageOption); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php if ($totalActivityPages > 1): ?>
                        <?php if ($activityPage > 1): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . ($activityPage - 1) . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>">&larr; Prev</a>
                        <?php endif; ?>
                        <?php if ($pageStart > 1): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=1&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>">1</a>
                            <?php if ($pageStart > 2): ?><span class="pagination-gap">…</span><?php endif; ?>
                        <?php endif; ?>
                        <?php for ($p = $pageStart; $p <= $pageEnd; $p++): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . $p . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>" class="<?php echo $p === $activityPage ? 'active' : ''; ?>" <?php echo $p === $activityPage ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                        <?php endfor; ?>
                        <?php if ($pageEnd < $totalActivityPages): ?>
                            <?php if ($pageEnd < $totalActivityPages - 1): ?><span class="pagination-gap">…</span><?php endif; ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . $totalActivityPages . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>"><?php echo $totalActivityPages; ?></a>
                        <?php endif; ?>
                        <?php if ($activityPage < $totalActivityPages): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . ($activityPage + 1) . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>">Next &rarr;</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Activity</th>
                        <th>Type</th>
                        <th>Score</th>
                        <th>Accuracy</th>
                        <th>Duration</th>
                        <th>Date</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentActivities as $activity): ?>
                        <tr>
                            <td><?php echo e($activity['title']); ?></td>
                            <td><?php echo e(str_replace('_', ' ', $activity['activity_type'])); ?></td>
                            <td><?php echo $activity['score'] !== null ? e($activity['score']) : '--'; ?></td>
                            <td><?php echo $activity['accuracy'] !== null ? e($activity['accuracy']) . '%' : '--'; ?></td>
                            <td><?php echo $activity['duration_seconds'] !== null ? e($activity['duration_seconds']) . 's' : '--'; ?></td>
                            <td><?php echo e($activity['created_at']); ?></td>
                            <td>
                                <a class="text-button small" href="<?= e(url_path('activity.php?id='.(int)$activity['activity_id'].($viewingOtherProfile?'&profile_id='.$profileUserId:''))) ?>">View</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ((int) $summary['activity_count'] > 5): ?>
                <?php
                $pageStart = max(1, $activityPage - 2);
                $pageEnd = min($totalActivityPages, $activityPage + 2);
                ?>
                <nav class="pagination" aria-label="Activity pages, bottom">
                    <span class="pagination-count">Showing <?php echo e($summary['activity_count'] ? $activityOffset + 1 : 0); ?>–<?php echo e($activityOffset + count($recentActivities)); ?> of <?php echo e($summary['activity_count']); ?> items</span>
                    <form class="per-page-form" method="get" action="<?php echo e(url_path('account.php')); ?>">
                        <?php if ($viewingOtherProfile): ?><input type="hidden" name="profile_id" value="<?= (int) $profileUserId ?>"><?php endif; ?>
                        <label for="per-page-select">Show</label>
                        <select id="per-page-select" name="per_page" onchange="this.form.submit()">
                            <?php foreach ($activityAllowedPerPage as $perPageOption): ?>
                                <option value="<?php echo e($perPageOption); ?>" <?php echo $perPageOption === $activityPerPageChoice ? 'selected' : ''; ?>><?php echo $perPageOption === 'all' ? 'All' : e($perPageOption); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php if ($totalActivityPages > 1): ?>
                        <?php if ($activityPage > 1): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . ($activityPage - 1) . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>">&larr; Prev</a>
                        <?php endif; ?>
                        <?php if ($pageStart > 1): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=1&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>">1</a>
                            <?php if ($pageStart > 2): ?><span class="pagination-gap">…</span><?php endif; ?>
                        <?php endif; ?>
                        <?php for ($p = $pageStart; $p <= $pageEnd; $p++): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . $p . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>" class="<?php echo $p === $activityPage ? 'active' : ''; ?>" <?php echo $p === $activityPage ? 'aria-current="page"' : ''; ?>><?php echo $p; ?></a>
                        <?php endfor; ?>
                        <?php if ($pageEnd < $totalActivityPages): ?>
                            <?php if ($pageEnd < $totalActivityPages - 1): ?><span class="pagination-gap">…</span><?php endif; ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . $totalActivityPages . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>"><?php echo $totalActivityPages; ?></a>
                        <?php endif; ?>
                        <?php if ($activityPage < $totalActivityPages): ?>
                            <a href="<?php echo e(url_path('account.php?activity_page=' . ($activityPage + 1) . '&per_page=' . $activityPerPageChoice . ($viewingOtherProfile ? '&profile_id=' . $profileUserId : ''))); ?>">Next &rarr;</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    </section>
    <?php if(!$viewingOtherProfile&&in_array(normalize_role($user['role']),['TEACHER','STUDENT'],true)): ?>
    <details class="profile-legacy"><summary>Legacy classroom tools</summary><p>Older classroom controls are retained for compatibility with existing learning restrictions.</p>
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <?php if (!$viewingOtherProfile): ?>

                
                <?php if ($user['role'] === 'TEACHER'): ?>
                    <?php if (empty($userInfo['classroom'])): ?>
                        <button type="button" class="primary-btn" id="createClassroomBtn" style="align-self: center;">+ Create Classroom</button>
                    <?php else: ?>
                        <div style="display: flex; gap: 10px;">
                            <span class="classroom-badge">Classroom: <?= e($userInfo['classroom']) ?></span>
                            <a href="<?= BASE_URL . "teacher/teacher_classroom.php" ?>">
                                <button type="button" class="secondary-btn">Manage Classroom</button>
                            </a>
                        </div>
                    <?php endif; ?>

                <?php endif; ?>
                
                <?php if ($user['role'] === 'STUDENT'): ?>
                    <?php if (empty($userInfo['classroom']) || $userInfo['classroom_status'] === 'NONE'): ?>
                        <button type="button" class="primary-btn" id="joinClassroomBtn">Join Classroom</button>
                    <?php elseif ($userInfo['classroom_status'] === 'PENDING'): ?>
                        <span class="classroom-badge pending">Request Pending Approval</span>
                    <?php elseif ($userInfo['classroom_status'] === 'APPROVED'): ?>
                        <div style="display: flex; gap: 10px;">
                            <span class="classroom-badge approved">Classroom: <?= e($userInfo['classroom']) ?></span>
                            <a href="<?= e(url_path('student/student_classroom.php')) ?>">
                                <button type="button" class="secondary-btn">View Classroom</button>
                            </a>
                        </div>
                    <?php elseif ($userInfo['classroom_status'] === 'REJECTED'): ?>
                        <span class="classroom-badge rejected">Request Rejected</span>
                        <button type="button" class="primary-btn" id="joinClassroomBtn">Join Different Classroom</button>
                    <?php endif; ?>

                <?php endif; ?>
                <?php endif; // hide self-service actions when an admin views another profile ?>
            </div>
    </details>
    <?php endif; ?>
<?php endif; ?>

<!-- Create Classroom Modal - Full Page Coverage -->
<div id="createClassroomModal" class="modal-overlay-full">
    <div class="modal-container">
        <div class="modal-header">
            <h2>Create Classroom</h2>
            <button type="button" class="close-btn" id="closeCreateClassroomModal">×</button>
        </div>
        <div id="classroomErrorMsg" class="error-message" style="display: none;"></div>
        <form id="createClassroomForm">
            <div class="form-group">
                <label>Classroom Name</label>
                <input type="text" name="classroom_name" required placeholder="e.g., Piano Class 2024">
            </div>
            <button type="submit" class="submit-btn">Create Classroom</button>
        </form>
    </div>
</div>

<!-- Join Classroom Modal - Full Page Coverage -->
<div id="joinClassroomModal" class="modal-overlay-full">
    <div class="modal-container">
        <div class="modal-header">
            <h2>Join Classroom</h2>
            <button type="button" class="close-btn" id="closeJoinClassroomModal">×</button>
        </div>
        <div id="joinErrorMsg" class="error-message" style="display: none;"></div>
        <form id="joinClassroomForm">
            <div class="form-group">
                <label>Teacher's Username</label>
                <input type="text" name="teacher_username" required placeholder="Enter teacher's username">
                <small style="color: #666;">Enter the username of your teacher to request joining their classroom</small>
            </div>
            <button type="submit" class="submit-btn">Request to Join</button>
        </form>
    </div>
</div>

<style>
/* ============================================ */
/* FULL PAGE MODAL COVERAGE - FIXED            */
/* ============================================ */

/* Modal Overlay - Full screen coverage */
.modal-overlay-full {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0, 0, 0, 0.85);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    display: none;
    justify-content: center;
    align-items: center;
    z-index: 999999;
}

.modal-overlay-full.show {
    display: flex;
}

.modal-container {
    width: min(450px, 90vw);
    background: #fff;
    border-radius: 16px;
    padding: 28px;
    max-height: 85vh;
    overflow-y: auto;
    position: relative;
    z-index: 1000000;
    box-shadow: 0 20px 40px rgba(0, 0, 0, 0.3);
}

.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    padding-bottom: 15px;
    border-bottom: 2px solid #000;
}

.modal-header h2 {
    margin: 0;
    font-size: 1.4rem;
}

.close-btn {
    width: 36px;
    height: 36px;
    padding: 0;
    line-height: 1;
    box-sizing: border-box;
    border: none;
    background: #f0f0f0;
    font-size: 24px;
    cursor: pointer;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s;
}

.close-btn:hover {
    background: #e0e0e0;
    transform: scale(1.05);
}

.error-message {
    background: #ffebee;
    color: #c62828;
    padding: 12px;
    border-radius: 8px;
    margin-bottom: 20px;
    display: none;
    border-left: 4px solid #c62828;
}

.form-group {
    margin-bottom: 20px;
}

.form-group label {
    display: block;
    font-weight: 600;
    margin-bottom: 8px;
    color: #000;
}

.form-group input {
    width: 100%;
    padding: 12px;
    border: 1px solid #ccc;
    border-radius: 8px;
    box-sizing: border-box;
    font-size: 14px;
}

.form-group input:focus {
    outline: none;
    border-color: #000;
    box-shadow: 0 0 0 3px rgba(0, 0, 0, 0.1);
}

.form-group small {
    display: block;
    margin-top: 5px;
    color: #666;
}

.submit-btn {
    width: 100%;
    padding: 12px;
    background: #000;
    color: #fff;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    cursor: pointer;
    transition: background 0.2s;
}

.submit-btn:hover {
    background: #333;
}

/* Prevent body scroll when modal is open */
body.modal-open {
    overflow: hidden !important;
    position: fixed !important;
    width: 100% !important;
    height: 100% !important;
}

.classroom-badge {
    display: inline-block;
    padding: 8px 16px;
    border-radius: 20px;
    font-size: 14px;
    font-weight: 600;
}

.classroom-badge.pending {
    background: #fff3e0;
    color: #e65100;
    border: 1px solid #ffb74d;
}

.classroom-badge.approved {
    background: #e8f5e9;
    color: #2e7d32;
    border: 1px solid #81c784;
}

.classroom-badge.rejected {
    background: #ffebee;
    color: #c62828;
    border: 1px solid #ef9a9a;
}

.secondary-btn {
    background: #fff;
    color: #000;
    border: 2px solid #000;
    padding: 10px 20px;
    border-radius: 8px;
    cursor: pointer;
    font-weight: 600;
    transition: all 0.2s ease;
    text-decoration: none;
    display: inline-block;
}

.secondary-btn:hover {
    background: #000;
    color: #fff;
}

.primary-btn {
    background: #000;
    color: #fff;
    border: none;
    padding: 10px 20px;
    border-radius: 8px;
    cursor: pointer;
    font-weight: 600;
}

.primary-btn:hover {
    background: #333;
}

@keyframes modalShow {
    from {
        opacity: 0;
        transform: translateY(20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.modal-container {
    animation: modalShow 0.25s ease;
}

/* Primary schedule/transaction cards sit above the secondary learning activity. */
.account-primary {
    margin-bottom: 30px;
}

.account-secondary {
    margin-top: 10px;
}

.account-secondary > h2 {
    font-size: 1.3rem;
    margin: 0 0 15px;
}
</style>

<script>
// Helper functions for modal management
function openModal(modal) {
    modal.classList.add('show');
    document.body.classList.add('modal-open');
}

function closeModal(modal) {
    modal.classList.remove('show');
    document.body.classList.remove('modal-open');
}

// Create Classroom Modal
const createModal = document.getElementById('createClassroomModal');
const joinModal = document.getElementById('joinClassroomModal');

document.getElementById('createClassroomBtn')?.addEventListener('click', () => {
    openModal(createModal);
});

document.getElementById('closeCreateClassroomModal')?.addEventListener('click', () => {
    closeModal(createModal);
});

document.getElementById('joinClassroomBtn')?.addEventListener('click', () => {
    openModal(joinModal);
});

document.getElementById('closeJoinClassroomModal')?.addEventListener('click', () => {
    closeModal(joinModal);
});

// Create Classroom Form
document.getElementById('createClassroomForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = e.target.querySelector('button[type="submit"]');
    const errorDiv = document.getElementById('classroomErrorMsg');
    
    errorDiv.style.display = 'none';
    submitBtn.textContent = 'Creating...';
    submitBtn.disabled = true;
    
    try {
        const response = await fetch('teacher/classroom_create.php', {
            method: 'POST',
            body: new FormData(e.target)
        });
        const data = await response.json();
        
        if (data.success) {
            PSMModal.toast('Classroom created successfully!', 'success');
            setTimeout(function () { window.location.reload(); }, 900);
        } else {
            errorDiv.textContent = data.message;
            errorDiv.style.display = 'block';
            submitBtn.textContent = 'Create Classroom';
            submitBtn.disabled = false;
        }
    } catch (error) {
        errorDiv.textContent = 'Network error: ' + error.message;
        errorDiv.style.display = 'block';
        submitBtn.textContent = 'Create Classroom';
        submitBtn.disabled = false;
    }
});

// Join Classroom Form
document.getElementById('joinClassroomForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = e.target.querySelector('button[type="submit"]');
    const errorDiv = document.getElementById('joinErrorMsg');
    
    errorDiv.style.display = 'none';
    submitBtn.textContent = 'Sending Request...';
    submitBtn.disabled = true;
    
    try {
        const response = await fetch('student/classroom_join.php', {
            method: 'POST',
            body: new FormData(e.target)
        });
        const data = await response.json();
        
        if (data.success) {
            PSMModal.toast(data.message, 'success');
            setTimeout(function () { window.location.reload(); }, 900);
        } else {
            errorDiv.textContent = data.message;
            errorDiv.style.display = 'block';
            submitBtn.textContent = 'Request to Join';
            submitBtn.disabled = false;
        }
    } catch (error) {
        errorDiv.textContent = 'Network error: ' + error.message;
        errorDiv.style.display = 'block';
        submitBtn.textContent = 'Request to Join';
        submitBtn.disabled = false;
    }
});

// Close modals when clicking on overlay background
createModal?.addEventListener('click', function(e) {
    if (e.target === createModal) closeModal(createModal);
});

joinModal?.addEventListener('click', function(e) {
    if (e.target === joinModal) closeModal(joinModal);
});

// Close modals with Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        if (createModal?.classList.contains('show')) closeModal(createModal);
        if (joinModal?.classList.contains('show')) closeModal(joinModal);
    }
});
</script>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
