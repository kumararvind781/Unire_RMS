<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin', 'hr', 'approver', 'manager', 'training_manager']);

$user = current_user();
$message = '';
$messageType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            throw new RuntimeException('Please complete all password fields.');
        }
        if (strlen($newPassword) < 12) {
            throw new RuntimeException('New password must be at least 12 characters.');
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            throw new RuntimeException('New password and confirmation do not match.');
        }
        if (hash_equals($currentPassword, $newPassword)) {
            throw new RuntimeException('New password must be different from your current password.');
        }

        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND is_active=1 LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $hash = (string)($stmt->fetchColumn() ?: '');
        if ($hash === '' || !password_verify($currentPassword, $hash)) {
            throw new RuntimeException('Current password is incorrect.');
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $update = $pdo->prepare('UPDATE users SET password_hash=? WHERE id=? AND is_active=1');
        $update->execute([$newHash, (int)$user['id']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Password was not changed. Please try again.');
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $message = 'Your password has been changed successfully.';
        $messageType = 'success';
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    } catch (Throwable $e) {
        error_log('[UNIRE RMS change_password.php] ' . $e->getMessage());
        $message = 'Unable to change your password. Please contact the administrator.';
        $messageType = 'danger';
    }
}

layout_header('Change My Password');
?>
<div class="content-card">
    <h5 class="mb-1">Change My Password</h5>
    <p class="text-muted small">Change your own login password securely. Your current password is required.</p>
    <?php if ($message !== ''): ?>
        <div class="alert alert-<?= e($messageType) ?>"><?= e($message) ?></div>
    <?php endif; ?>
    <form method="post" class="row g-3" autocomplete="off">
        <?= csrf_field() ?>
        <div class="col-md-6">
            <label class="form-label">Current Password</label>
            <input class="form-control" type="password" name="current_password" autocomplete="current-password" required>
        </div>
        <div class="col-md-6">
            <label class="form-label">New Password (minimum 12 characters)</label>
            <input class="form-control" type="password" name="new_password" minlength="12" autocomplete="new-password" required>
        </div>
        <div class="col-md-6">
            <label class="form-label">Confirm New Password</label>
            <input class="form-control" type="password" name="confirm_password" minlength="12" autocomplete="new-password" required>
        </div>
        <div class="col-12">
            <button class="btn btn-primary" type="submit">Update My Password</button>
        </div>
    </form>
</div>
<?php layout_footer(); ?>
