<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$securityConfigFile = __DIR__ . '/config/reset_security.php';
if (!is_file($securityConfigFile)) {
    http_response_code(503);
    exit('Password recovery is not configured. Ask the server administrator to create config/reset_security.php.');
}
$securityConfig = require $securityConfigFile;
$securityQuestion = trim((string)($securityConfig['question'] ?? ''));
$securityAnswer = (string)($securityConfig['answer'] ?? '');
if ($securityQuestion === '' || $securityAnswer === '' || $securityAnswer === 'CHANGE_THIS_RECOVERY_CODE') {
    http_response_code(503);
    exit('Password recovery is not configured. Set a private recovery code in config/reset_security.php.');
}

$maxAttempts = 5;
$lockSeconds = 15 * 60;
$_SESSION['rms_reset_attempts'] = (int)($_SESSION['rms_reset_attempts'] ?? 0);
$_SESSION['rms_reset_locked_until'] = (int)($_SESSION['rms_reset_locked_until'] ?? 0);
$locked = time() < $_SESSION['rms_reset_locked_until'];
$verified = !empty($_SESSION['rms_super_admin_reset_verified']);
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($locked) {
        $error = 'Too many incorrect attempts. Try again after 15 minutes.';
    } elseif ($action === 'verify_code' && !$verified) {
        $submitted = trim((string)($_POST['security_answer'] ?? ''));
        if (hash_equals($securityAnswer, $submitted)) {
            session_regenerate_id(true);
            $_SESSION['rms_super_admin_reset_verified'] = true;
            $_SESSION['rms_reset_attempts'] = 0;
            $_SESSION['rms_reset_locked_until'] = 0;
            redirect('reset_password.php');
        }
        $_SESSION['rms_reset_attempts']++;
        if ($_SESSION['rms_reset_attempts'] >= $maxAttempts) {
            $_SESSION['rms_reset_locked_until'] = time() + $lockSeconds;
            $locked = true;
            $error = 'Too many incorrect attempts. Try again after 15 minutes.';
        } else {
            $error = 'Incorrect security code. Attempts remaining: ' . ($maxAttempts - $_SESSION['rms_reset_attempts']);
        }
    } elseif ($action === 'change_password' && $verified) {
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');
        if (strlen($newPassword) < 12) {
            $error = 'Password must be at least 12 characters.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'Passwords do not match.';
        } else {
            $adminQuery = $pdo->query("SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1");
            $adminRows = $adminQuery->fetchAll(PDO::FETCH_COLUMN);
            if (count($adminRows) === 1) {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'super_admin' AND is_active = 1");
                $stmt->execute([$hash, (int)$adminRows[0]]);
                if ($stmt->rowCount() === 1) {
                    unset($_SESSION['rms_super_admin_reset_verified'], $_SESSION['rms_reset_attempts'], $_SESSION['rms_reset_locked_until'], $_SESSION['user']);
                    session_regenerate_id(true);
                    $_SESSION['rms_reset_success'] = 'Super Admin password updated successfully. Please log in with your new password.';
                    redirect('login.php?reset=success');
                }
            }
            $error = 'Password was not changed. Ensure exactly one active Super Admin account exists.';
        }
    } else {
        $error = 'Invalid reset request. Please start again.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset Super Admin Password | UNIRE RMS</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body{background:#f5f6fb;font-family:Arial,sans-serif;min-height:100vh;display:grid;place-items:center;padding:24px}
.reset-card{width:100%;max-width:470px;background:#fff;border:1px solid #e8e8ef;border-radius:18px;padding:32px;box-shadow:0 12px 36px #20204012}
h1{font-size:25px;font-weight:750;color:#29243b;margin-bottom:8px}.muted{color:#6c6878;font-size:14px}
.form-control{padding:12px;border-radius:9px}.btn-primary{background:#a52683;border-color:#a52683;padding:12px;font-weight:700}.btn-primary:hover{background:#861c69;border-color:#861c69}
</style>
</head>
<body>
<div class="reset-card">
 <div class="mb-3 text-uppercase fw-bold" style="letter-spacing:2px;color:#a52683">UNIRE RMS</div>
 <h1>Reset Super Admin Password</h1>
 <p class="muted mb-4">Use the manually configured recovery code to reset the Super Admin account only.</p>
 <?php if ($error !== ''): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
 <?php if ($locked): ?>
  <div class="alert alert-warning">Recovery is temporarily locked. Please try again after 15 minutes.</div>
 <?php elseif (!$verified): ?>
  <form method="post" autocomplete="off">
   <?= csrf_field() ?><input type="hidden" name="action" value="verify_code">
   <label class="form-label fw-semibold" for="security_answer"><?= e($securityQuestion) ?></label>
   <input class="form-control" id="security_answer" name="security_answer" type="password" required autocomplete="off" autofocus>
   <button class="btn btn-primary w-100 mt-4" type="submit">Verify Security Code</button>
  </form>
 <?php else: ?>
  <form method="post" autocomplete="off">
   <?= csrf_field() ?><input type="hidden" name="action" value="change_password">
   <label class="form-label fw-semibold" for="new_password">New Password</label>
   <input class="form-control" id="new_password" name="new_password" type="password" minlength="12" required autocomplete="new-password">
   <label class="form-label fw-semibold mt-3" for="confirm_password">Confirm New Password</label>
   <input class="form-control" id="confirm_password" name="confirm_password" type="password" minlength="12" required autocomplete="new-password">
   <button class="btn btn-primary w-100 mt-4" type="submit">Update Super Admin Password</button>
  </form>
 <?php endif; ?>
 <a class="d-block text-center mt-4 muted" href="login.php">Back to Login</a>
</div>
</body></html>
