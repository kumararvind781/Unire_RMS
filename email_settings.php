<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin']);

$msg = '';
$error = '';
$event = 'movement_management_process_change';

function rms_mail_setting_row(PDO $pdo): array
{
    $row = $pdo->query("SELECT * FROM rms_mail_settings WHERE id=1")->fetch(PDO::FETCH_ASSOC);
    return $row ?: [];
}

function rms_final_cc(PDO $pdo, string $event): array
{
    $stmt = $pdo->prepare("SELECT email FROM email_recipients WHERE event_key=? AND recipient_type='cc' ORDER BY id");
    $stmt->execute([$event]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'save') {
        $enabled = isset($_POST['enabled']) ? 1 : 0;
        $host = trim((string)($_POST['host'] ?? ''));
        $port = (int)($_POST['port'] ?? 587);
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $encryption = strtolower(trim((string)($_POST['encryption'] ?? 'tls')));
        $fromEmail = trim((string)($_POST['from_email'] ?? ''));
        $fromName = trim((string)($_POST['from_name'] ?? 'Unire RMS'));
        $rawCc = trim((string)($_POST['cc_emails'] ?? ''));

        $emails = [];
        $invalid = [];
        foreach (($rawCc === '' ? [] : (preg_split('/[,;\r\n]+/', $rawCc) ?: [])) as $address) {
            $address = strtolower(trim($address));
            if ($address === '') continue;
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) $invalid[] = $address;
            else $emails[] = $address;
        }

        if ($enabled && ($host === '' || $port < 1 || $port > 65535 || $username === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL))) {
            $error = 'Please enter valid SMTP host, port, username and From Email.';
        } elseif (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $error = 'Encryption must be TLS, SSL or None.';
        } elseif ($invalid) {
            $error = 'Invalid CC email address: ' . implode(', ', $invalid);
        } else {
            try {
                $old = rms_mail_setting_row($pdo);
                $finalPassword = $password !== '' ? $password : (string)($old['password'] ?? ($config['mail']['password'] ?? ''));
                $pdo->beginTransaction();

                $save = $pdo->prepare("
                    INSERT INTO rms_mail_settings
                        (id,enabled,host,port,username,password,encryption,from_email,from_name)
                    VALUES (1,?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE
                        enabled=VALUES(enabled),host=VALUES(host),port=VALUES(port),
                        username=VALUES(username),password=VALUES(password),
                        encryption=VALUES(encryption),from_email=VALUES(from_email),
                        from_name=VALUES(from_name)
                ");
                $save->execute([$enabled, $host, $port, $username, $finalPassword, $encryption, $fromEmail, $fromName]);

                $pdo->prepare("DELETE FROM email_recipients WHERE event_key=?")->execute([$event]);
                $insert = $pdo->prepare("INSERT IGNORE INTO email_recipients (event_key,recipient_type,email) VALUES (?,'cc',?)");
                foreach (array_values(array_unique($emails)) as $address) $insert->execute([$event, $address]);

                $pdo->commit();
                $msg = 'SMTP settings and final approval CC recipients saved.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Could not save settings: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'test') {
        $testTo = trim((string)($_POST['test_email'] ?? ''));
        if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid test recipient email address.';
        } else {
            try {
                $mail = $config['mail'] ?? [];
                if (!(bool)($mail['enabled'] ?? false)) throw new RuntimeException('Email is disabled. Save and enable SMTP settings first.');
                if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) throw new RuntimeException('PHPMailer is not installed. Run composer install.');
                $m = new \PHPMailer\PHPMailer\PHPMailer(true);
                $m->isSMTP();
                $m->Host = (string)($mail['host'] ?? '');
                $m->Port = (int)($mail['port'] ?? 587);
                $m->SMTPAuth = true;
                $m->Username = (string)($mail['username'] ?? '');
                $m->Password = (string)($mail['password'] ?? '');
                $enc = strtolower((string)($mail['encryption'] ?? 'tls'));
                if ($enc === 'ssl') $m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
                elseif ($enc === 'tls') $m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                else $m->SMTPAutoTLS = false;
                $m->Timeout = 20;
                $m->CharSet = 'UTF-8';
                $from = (string)($mail['from_email'] ?? '');
                $name = (string)($mail['from_name'] ?? 'UNIRE RMS');
                if (!filter_var($from, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Invalid From Email.');
                $m->setFrom($from, $name);
                $m->addAddress($testTo);
                $m->Subject = 'UNIRE RMS - SMTP Test Email';
                $m->Body = "This is a test email from UNIRE RMS.\n\nIf you received this message, SMTP configuration is working.";
                $m->send();
                $msg = 'Test email sent to ' . $testTo . '. Check inbox and spam folder.';
            } catch (Throwable $e) {
                $error = 'SMTP test failed: ' . $e->getMessage();
            }
        }
    }
}

$row = rms_mail_setting_row($pdo);
$mail = array_merge($config['mail'] ?? [], $row);
$ccEmails = rms_final_cc($pdo, $event);
layout_header('Email Settings');
?>
<div class="content-card" style="max-width:820px">
    <h5 class="mb-2">Email Settings</h5>
    <p class="text-muted mb-3">Manage SMTP details and the CC list for the final movement approval email from one place.</p>
    <?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" id="enabled" name="enabled" value="1" <?= !empty($mail['enabled']) ? 'checked' : '' ?>>
            <label class="form-check-label fw-semibold" for="enabled">Enable email notifications</label>
        </div>
        <div class="row g-3">
            <div class="col-md-8">
                <label class="form-label">SMTP Host</label>
                <input class="form-control" name="host" value="<?= e((string)($mail['host'] ?? '')) ?>" placeholder="smtp.example.com">
            </div>
            <div class="col-md-4">
                <label class="form-label">SMTP Port</label>
                <input class="form-control" type="number" name="port" min="1" max="65535" value="<?= e((string)($mail['port'] ?? 587)) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">SMTP Username / Email</label>
                <input class="form-control" type="text" name="username" value="<?= e((string)($mail['username'] ?? '')) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">SMTP Password</label>
                <input class="form-control" type="password" name="password" autocomplete="new-password" placeholder="Leave blank to keep saved password">
                <small class="text-muted">Password is not displayed after saving.</small>
            </div>
            <div class="col-md-4">
                <label class="form-label">Encryption</label>
                <select class="form-select" name="encryption">
                    <?php foreach (['tls'=>'TLS','ssl'=>'SSL','none'=>'None'] as $value=>$label): ?>
                        <option value="<?= e($value) ?>" <?= strtolower((string)($mail['encryption'] ?? 'tls')) === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-8">
                <label class="form-label">From Email</label>
                <input class="form-control" type="email" name="from_email" value="<?= e((string)($mail['from_email'] ?? '')) ?>">
            </div>
            <div class="col-12">
                <label class="form-label">From Name</label>
                <input class="form-control" name="from_name" value="<?= e((string)($mail['from_name'] ?? 'Unire RMS')) ?>">
            </div>
            <div class="col-12">
                <label class="form-label">Final Approval Email — CC IDs</label>
                <textarea class="form-control" name="cc_emails" rows="3" placeholder="name@example.com, another@example.com"><?= e(implode("\n", $ccEmails)) ?></textarea>
                <small class="text-muted">Only these additional CC addresses are managed here. Existing final-approval To recipients are still resolved by the movement workflow.</small>
            </div>
        </div>
        <button type="submit" class="btn btn-primary mt-3">Save Settings</button>
    </form>

    <hr class="my-4">
    <h6>Send Test Email</h6>
    <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test">
        <div class="col-md-8">
            <label class="form-label" for="test_email">Test recipient</label>
            <input class="form-control" type="email" id="test_email" name="test_email" required placeholder="your-email@example.com">
        </div>
        <div class="col-md-4">
            <button type="submit" class="btn btn-outline-primary w-100">Send Test Email</button>
        </div>
    </form>
</div>
<?php layout_footer(); ?>
