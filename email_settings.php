<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin']);

$msg = '';
$error = '';

$events = [
    'new_hire_request' => 'New Team Member Request → HR',
    'existing_resource_request' => 'Existing Resource Request',
    'cross_manager_movement' => 'Movement Request Submitted → Assigned Reviewer',
    'movement_manager_decision' => 'Manager / Training Manager Decision',
    'movement_final_decision' => 'Final Approver Decision → Both Managers',
    'movement_management_process_change' => 'Final Movement Completed → Managers + Management CC',
    'resource_request_decision' => 'Resource Request Decision / Allocation',
    'hr_process_change_final_approval' => 'HR Alert → Final Process Change Approval'
];

$automaticRecipients = [
    'new_hire_request' => 'Active HR users are added automatically to To. Add other recipients in To or CC if required.',
    'cross_manager_movement' => 'The assigned first-stage Manager / Training Manager is added automatically to To. If no first-stage Manager is required, active Final Approvers are added automatically.',
    'movement_manager_decision' => 'Both movement Managers are added automatically to To. Active Final Approvers are added automatically to CC.',
    'movement_final_decision' => 'Both movement Managers are added automatically to To after approve or reject.',
    'movement_management_process_change' => 'After final approval, both movement Managers are added automatically to To. Add any additional management members in CC.',
    'resource_request_decision' => 'The requesting Manager is added automatically to To. Final Approvers are copied when the request moves to final review.',
    'hr_process_change_final_approval' => 'Active HR users are added automatically to To. Add other recipients in To or CC if required.',
    'existing_resource_request' => 'Additional recipients only; workflow participants are notified automatically where applicable.'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $event = (string)($_POST['event_key'] ?? '');

    if (!array_key_exists($event, $events)) {
        $error = 'Invalid email event selected.';
    } else {
        // Validate every entered address before deleting/replacing saved recipients.
        $parsed = [];
        $invalid = [];
        foreach (['to' => 'to_emails', 'cc' => 'cc_emails'] as $type => $field) {
            $raw = trim((string)($_POST[$field] ?? ''));
            $addresses = $raw === '' ? [] : (preg_split('/[,;\r\n]+/', $raw) ?: []);
            $parsed[$type] = [];
            foreach ($addresses as $address) {
                $address = trim($address);
                if ($address === '') continue;
                if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    $invalid[] = $address;
                    continue;
                }
                $parsed[$type][] = strtolower($address);
            }
            $parsed[$type] = array_values(array_unique($parsed[$type]));
        }

        if ($invalid) {
            $error = 'Please correct these invalid email address(es): ' . implode(', ', $invalid);
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM email_recipients WHERE event_key = ?")->execute([$event]);

                foreach ($parsed as $type => $emails) {
                    foreach ($emails as $email) {
                        $insert = $pdo->prepare("
                            INSERT IGNORE INTO email_recipients (event_key, recipient_type, email)
                            VALUES (?, ?, ?)
                        ");
                        $insert->execute([$event, $type, $email]);
                    }
                }

                $pdo->commit();
                $msg = 'Email recipients saved successfully. To and CC are both optional; automatic workflow recipients are added by RMS where applicable.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Could not save recipients. ' . $e->getMessage();
            }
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
@media(max-width:600px){.email-event-card{padding:14px}.email-save-row .btn{width:100%}}
</style>

<div class="content-card">
    <p class="email-settings-intro">
        Configure additional recipients for each notification. Enter multiple email addresses separated by commas, semicolons or new lines.
        To and CC are optional. Movement participant emails are added automatically from the relevant users.email records.
        Leave CC empty if you do not need additional recipients; notifications will still be sent to their automatic To recipients.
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
        $to = $cc = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $recipient) {
            if ($recipient['recipient_type'] === 'to') {
                $to[] = $recipient['email'];
            } elseif ($recipient['recipient_type'] === 'cc') {
                $cc[] = $recipient['email'];
            }
        }
        ?>
        <form method="post" class="email-event-card">
            <?= csrf_field() ?>
            <input type="hidden" name="event_key" value="<?= e($key) ?>">
            <h6 class="email-event-title"><?= e($label) ?></h6>

            <label class="email-field-label" for="to_<?= e($key) ?>">Additional To <span class="text-muted fw-normal">(Optional)</span></label>
            <textarea id="to_<?= e($key) ?>" class="form-control email-recipient-input"
                name="to_emails" rows="2"
                placeholder="name@example.com, another@example.com"><?= e(implode("\n", $to)) ?></textarea>
            <div class="email-field-help">These addresses are added to automatic workflow recipients when the event has them.</div>

            <label class="email-field-label" for="cc_<?= e($key) ?>">CC <span class="text-muted fw-normal">(Optional)</span></label>
            <textarea id="cc_<?= e($key) ?>" class="form-control email-recipient-input"
                name="cc_emails" rows="2"
                placeholder="Leave blank if not required"><?= e(implode("\n", $cc)) ?></textarea>
            <div class="email-field-help"><?= e($automaticRecipients[$key] ?? 'Additional recipients only.') ?></div>

            <div class="email-save-row">
                <button type="submit" class="btn btn-primary btn-sm">Save recipients</button>
            </div>
        </form>
    <?php endforeach; ?>
</div>
<?php layout_footer(); ?>
