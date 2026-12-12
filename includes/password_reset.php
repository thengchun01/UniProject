<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/verification_mail.php';
require_once __DIR__ . '/auth_email_template.php';

function psm_reset_headers(): void {
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}
function psm_reset_csrf(): string {
    if (empty($_SESSION['reset_csrf'])) $_SESSION['reset_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['reset_csrf'];
}
function psm_reset_check_csrf(): bool {
    return isset($_POST['csrf'], $_SESSION['reset_csrf']) && is_string($_POST['csrf'])
        && hash_equals($_SESSION['reset_csrf'], $_POST['csrf']);
}
function psm_reset_request(string $email): void {
    // Session throttle plus persistent per-account cooldown. Unknown, duplicate
    // and unverified addresses deliberately receive the same public response.
    if (time() - (int) ($_SESSION['reset_last_request'] ?? 0) < 30) return;
    $_SESSION['reset_last_request'] = time();
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150 || !psm_mail_is_configured()) return;
    // Never derive a recovery link from an untrusted Host header.
    if (trim((string) PSM_SITE_URL) === '') {
        error_log('[PSM reset] PSM_SITE_URL must be configured');
        return;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT user_id, username, email, email_verified_at, password_hash FROM users WHERE email = ? LIMIT 2 FOR UPDATE');
        $q->execute([$email]);
        $users = $q->fetchAll();
        if (count($users) !== 1 || empty($users[0]['email_verified_at'])) {
            $pdo->rollBack();
            return;
        }
        $user = $users[0];
        $q = $pdo->prepare('SELECT requested_at > DATE_SUB(NOW(), INTERVAL 2 MINUTE) FROM password_reset_tokens WHERE user_id = ? FOR UPDATE');
        $q->execute([$user['user_id']]);
        if ((int) $q->fetchColumn() === 1) {
            $pdo->rollBack();
            return;
        }
        $token = bin2hex(random_bytes(32));
        $q = $pdo->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, password_fingerprint, email, requested_at, expires_at)
            VALUES (?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 30 MINUTE))
            ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash), password_fingerprint=VALUES(password_fingerprint), email=VALUES(email), requested_at=VALUES(requested_at), expires_at=VALUES(expires_at)');
        $q->execute([$user['user_id'], hash('sha256', $token), hash('sha256', $user['password_hash']), $user['email']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $link = rtrim((string) PSM_SITE_URL, '/') . '/reset_password.php?token=' . rawurlencode($token);
    $intro = 'We received a request to reset the password for your Tasto account. Choose a new password using the button below.';
    $expiry = 'This link expires in 30 minutes and can only be used once.';
    $notice = 'If you did not request a password reset, ignore this email. Your password will remain unchanged.';
    psm_smtp_send($user['email'], $user['username'], 'Reset your Tasto password',
        psm_auth_email_html('Reset your password', $user['username'], $intro, 'Reset password', $link, $expiry, $notice),
        "Hi " . $user['username'] . ",\n\n" . $intro . "\n\n" . $link . "\n\n" . $expiry . "\n" . $notice);
}
function psm_reset_lookup(string $token): ?array {
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) return null;
    $q = db()->prepare('SELECT r.user_id FROM password_reset_tokens r JOIN users u ON u.user_id=r.user_id
        WHERE r.token_hash=? AND r.expires_at > NOW() AND u.email_verified_at IS NOT NULL
        AND r.email=u.email AND r.password_fingerprint=SHA2(u.password_hash,256)');
    $q->execute([hash('sha256', $token)]);
    return $q->fetch() ?: null;
}
function psm_reset_apply(string $token, string $password): bool {
    $candidate = psm_reset_lookup($token);
    if (!$candidate) return false;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT email, email_verified_at, password_hash FROM users WHERE user_id=? FOR UPDATE');
        $q->execute([$candidate['user_id']]);
        $user = $q->fetch();
        $q = $pdo->prepare('SELECT token_hash, password_fingerprint, email FROM password_reset_tokens WHERE user_id=? AND expires_at > NOW() FOR UPDATE');
        $q->execute([$candidate['user_id']]);
        $row = $q->fetch();
        if (!$user || !$row || empty($user['email_verified_at']) || $row['email'] !== $user['email']
            || !hash_equals($row['token_hash'], hash('sha256', $token))
            || !hash_equals($row['password_fingerprint'], hash('sha256', $user['password_hash']))) {
            $pdo->rollBack();
            return false;
        }
        $q = $pdo->prepare('UPDATE users SET password_hash=? WHERE user_id=?');
        $q->execute([password_hash($password, PASSWORD_DEFAULT), $candidate['user_id']]);
        $q = $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id=?');
        $q->execute([$candidate['user_id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
