<?php
require_once __DIR__ . '/includes/password_reset.php';
psm_reset_headers();
if (is_logged_in()) redirect_to('account.php');
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!psm_reset_check_csrf()) {
        $error = 'Please refresh the page and try again.';
    } else {
        try {
            psm_reset_request(trim((string) ($_POST['email'] ?? '')));
        } catch (Throwable $e) {
            error_log('[PSM reset] email request failed: ' . $e->getMessage());
        }
        flash_set('success', 'If that email belongs to an activated account, a password reset link will be sent. Check your inbox and spam folder.');
        redirect_to('forgot_password.php');
    }
}
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/account.css')); ?>">
<div class="account-page-content">
    <?php if ($message = flash_get('success')): ?><div class="alert success"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
    <div class="account-auth-layout">
        <section class="account-auth-intro"><p class="eyebrow">Account recovery</p><h1>Get back to your music.</h1><p>Request a secure link to choose a new password.</p><div class="auth-benefits"><span>30-minute expiry</span><span>Single-use reset link</span></div></section>
        <div class="account-auth-form"><div class="account-auth-card"><section class="auth-panel">
            <h2>Forgot password?</h2><p class="auth-panel-copy">Enter the email address of your activated Tasto account.</p>
            <form class="form-panel compact" method="post" action="<?= e(url_path('forgot_password.php')) ?>">
                <input type="hidden" name="csrf" value="<?= e(psm_reset_csrf()) ?>">
                <label>Email<input name="email" type="email" maxlength="150" autocomplete="email" required></label>
                <button type="submit">Send reset link</button>
            </form>
            <p class="auth-panel-links"><a href="<?= e(url_path('account.php?mode=login')) ?>">Back to login</a></p>
            <p class="auth-panel-links">Not activated yet? <a href="<?= e(url_path('verify_email.php')) ?>">Resend activation email</a></p>
        </section></div></div>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
