<?php
require_once __DIR__ . '/includes/password_reset.php';
psm_reset_headers();
if (is_logged_in()) redirect_to('account.php');
// Remove the secret from the browser URL before loading any page assets.
if (isset($_GET['token'])) {
    $incoming = is_string($_GET['token']) ? $_GET['token'] : '';
    $_SESSION['reset_token'] = preg_match('/\A[a-f0-9]{64}\z/D', $incoming) ? $incoming : '';
    redirect_to('reset_password.php');
}
$token = (string) ($_SESSION['reset_token'] ?? '');
$error = null;
$valid = false;
try {
    $valid = psm_reset_lookup($token) !== null;
    if ($valid && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm'] ?? '');
        if (!psm_reset_check_csrf()) {
            $error = 'Please refresh the page and try again.';
        } elseif (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
            $error = 'Choose a password between 8 and 72 bytes.';
        } elseif ($password !== $confirm) {
            $error = 'Your passwords do not match.';
        } elseif (psm_reset_apply($token, $password)) {
            unset($_SESSION['reset_token'], $_SESSION['reset_csrf']);
            session_regenerate_id(true);
            flash_set('success', 'Password reset successfully. Log in with your new password.');
            redirect_to('account.php?mode=login');
        } else {
            $valid = false;
        }
    }
} catch (Throwable $e) {
    error_log('[PSM reset] password reset failed: ' . $e->getMessage());
    $error = 'Password recovery is temporarily unavailable. Please try again later.';
}
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/account.css')); ?>">
<div class="account-page-content">
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
    <div class="account-auth-layout">
        <section class="account-auth-intro"><p class="eyebrow">Account security</p><h1>A fresh start.</h1><p>Choose a new password to protect your Tasto account.</p></section>
        <div class="account-auth-form"><div class="account-auth-card"><section class="auth-panel">
            <h2>Reset your password</h2>
            <?php if ($valid): ?>
            <p class="auth-panel-copy">Enter and confirm your new password.</p>
            <form class="form-panel compact" method="post" action="<?= e(url_path('reset_password.php')) ?>">
                <input type="hidden" name="csrf" value="<?= e(psm_reset_csrf()) ?>">
                <label>New password<input name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
                <label>Confirm password<input name="confirm" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
                <button type="submit">Reset password</button>
            </form>
            <?php else: ?><p class="auth-panel-copy">This reset link is invalid, expired or already used.</p><p><a href="<?= e(url_path('forgot_password.php')) ?>">Request a new reset link</a></p><?php endif; ?>
            <p class="auth-panel-links"><a href="<?= e(url_path('account.php?mode=login')) ?>">Back to login</a></p>
        </section></div></div>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
