<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin']);

$msg = '';
$error = '';

$events = [
    'new_hire_request' => 'New hiring request (existing HR workflow)',
    'existing_resource_request' => 'Existing resource request',
    'cross_manager_movement' => 'Manager A → Manager B: New movement request',
    'movement_manager_decision' => 'Manager B decision + notify Manager A and Final Approver',
    'movement_final_decision' => 'Final decision: notify Manager A and Manager B',
    'movement_management_process_change' => 'Final approval: Management process-change circulation',
    'resource_request_decision' => 'Resource request decision'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $event = (string)($_POST['event_key'] ?? '');

    if (!array_key_exists($event, $events)) {
        $error = 'Invalid email event selected.';
    } else {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM email_recipients WHERE event_key = ?")->execute([$event]);

            // To is required only if the event needs configured recipients.
            // CC and BCC are optional; leaving either blank is valid.
            foreach ([
                'to' => 'to_emails',
                'cc' => 'cc_emails',
                'bcc' => 'bcc_emails'
            ] as $type => $field) {
                $raw = trim((string)($_POST[$field] ?? ''));
                if ($raw === '') {
                    continue;
                }

                $emails = preg_split('/[,;\r\n]+/', $raw) ?: [];
                foreach ($emails as $email) {
                    $email = trim($email);
                    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $insert = $pdo->prepare("
                            INSERT IGNORE INTO email_recipients (event_key, recipient_type, email)
                            VALUES (?, ?, ?)
                        ");
                        $insert->execute([$event, $type, $email]);
                    }
                }
            }

            $pdo->commit();
            $msg = 'Email recipients saved successfully.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Could not save recipients. Check that email_recipients.recipient_type supports to, cc and bcc. Details: ' . $e->getMessage();
        }
    }
}

layout_header('Email Notification Settings');
?>
<style>
.email-settings-intro{color:#64748b;margin-bottom:1.25rem}
.email-event-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:20px;margin-bottom:16px;box-shadow:0 2px 8px rgba(15,23,42,.035)}
.email-event-title{font-size:15px;font-weight:700;color:#1e293b;margin:0 0 16px}
.email-field-label{display:block;font-size:13px;font-weight:600;color:#334155;margin:12px 0 6px}
.email-field-help{font-size:12px;color:#64748b;margin-top:5px}
.email-recipient-input{min-height:66px;resize:vertical}
.email-save-row{display:flex;justify-content:flex-end;margin-top:14px}
.email-bcc-note{font-size:12px;color:#64748b;margin-top:4px}
@media(max-width:600px){.email-event-card{padding:14px}.email-save-row .btn{width:100%}}
</style>

<div class="content-card">
    <p class="email-settings-intro">
        Configure additional recipients for each notification. Enter multiple email addresses separated by commas, semicolons or new lines.
        CC and BCC are optional. Leave them blank if they are not required.
        Personal emails for movement participants are added automatically from users.email.
        Existing HR notification events remain separate and unchanged.
    </p>

    <?php if ($msg): ?>
        <div class="alert alert-success"><?= e($msg) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <?php foreach ($events as $key => $label): ?>
        <?php
        $stmt = $pdo->prepare("
            SELECT recipient_type, email
            FROM email_recipients
            WHERE event_key = ?
            ORDER BY id ASC
        ");
        $stmt->execute([$key]);
        $to = $cc = $bcc = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $recipient) {
            if ($recipient['recipient_type'] === 'to') {
                $to[] = $recipient['email'];
            } elseif ($recipient['recipient_type'] === 'cc') {
                $cc[] = $recipient['email'];
            } elseif ($recipient['recipient_type'] === 'bcc') {
                $bcc[] = $recipient['email'];
            }
        }
        ?>
        <form method="post" class="email-event-card">
            <?= csrf_field() ?>
            <input type="hidden" name="event_key" value="<?= e($key) ?>">
            <h6 class="email-event-title"><?= e($label) ?></h6>

            <label class="email-field-label" for="to_<?= e($key) ?>">To</label>
            <textarea id="to_<?= e($key) ?>" class="form-control email-recipient-input"
                name="to_emails" rows="2"
                placeholder="name@example.com, another@example.com"><?= e(implode("\n", $to)) ?></textarea>

            <label class="email-field-label" for="cc_<?= e($key) ?>">CC <span class="text-muted fw-normal">(Optional)</span></label>
            <textarea id="cc_<?= e($key) ?>" class="form-control email-recipient-input"
                name="cc_emails" rows="2"
                placeholder="Leave blank if not required"><?= e(implode("\n", $cc)) ?></textarea>

            <label class="email-field-label" for="bcc_<?= e($key) ?>">BCC <span class="text-muted fw-normal">(Optional)</span></label>
            <textarea id="bcc_<?= e($key) ?>" class="form-control email-recipient-input"
                name="bcc_emails" rows="2"
                placeholder="Leave blank if not required"><?= e(implode("\n", $bcc)) ?></textarea>
            <div class="email-bcc-note">BCC recipients receive the email without being visible to other recipients.</div>

            <div class="email-save-row">
                <button type="submit" class="btn btn-primary btn-sm">Save recipients</button>
            </div>
        </form>
    <?php endforeach; ?>
</div>
<?php layout_footer(); ?>
