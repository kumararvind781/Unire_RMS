<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
$approvalUser = current_user();

// HR process-change notification storage. Rejections never create a notification.
$pdo->exec("CREATE TABLE IF NOT EXISTS hr_process_change_notifications (
    movement_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    employee_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_hr_process_change_employee (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS hr_process_change_acknowledgements (
    movement_id BIGINT UNSIGNED NOT NULL,
    hr_user_id INT UNSIGNED NOT NULL,
    acknowledged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (movement_id, hr_user_id),
    KEY idx_hr_process_ack_user (hr_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$approvalRole = $approvalUser['role'] ?? '';
$approvalPermissionStmt = $pdo->prepare("SELECT can_final_approve FROM users WHERE id=?");
$approvalPermissionStmt->execute([(int)($approvalUser['id'] ?? 0)]);
$approvalFlag = (int)$approvalPermissionStmt->fetchColumn();
if (!in_array($approvalRole, ['super_admin', 'admin', 'hr', 'approver'], true) && $approvalFlag !== 1) {
    http_response_code(403);
    exit('You are not authorized to access final approvals.');
}

/**
 * Final approver decision for a cross-manager movement.
 * The target manager's approve/reject decision and reason remain visible
 * for the approver. Final approval applies the new manager and requested
 * employee details in one transaction.
 */
function finalize_movement(PDO $pdo, array $r, int $actor, string $decision, string $reason): ?array
{
    $status = $decision === 'approve' ? 'approved' : 'rejected';

    $pdo->prepare("
        UPDATE movement_requests
        SET approval_stage = ?,
            final_decision_by = ?,
            final_decision = ?,
            final_reason = ?,
            final_decision_at = NOW()
        WHERE id = ?
    ")->execute([$status, $actor, $decision, $reason, (int)$r['id']]);

    if ($status !== 'approved') {
        return null;
    }

    // "New" is a new resource requirement; there is no existing employee row to update.
    if (empty($r['employee_id'])) {
        return null;
    }

    $q = $pdo->prepare("SELECT * FROM employees WHERE id = ? FOR UPDATE");
    $q->execute([(int)$r['employee_id']]);
    $old = $q->fetch(PDO::FETCH_ASSOC);
    if (!$old) {
        throw new RuntimeException('Employee record not found; movement was not applied.');
    }

    $map = [
        'designation' => 'new_designation',
        'department' => 'new_department',
        'employee_role' => 'new_role',
        'process_name' => 'new_process_name',
        'process_code' => 'new_process_code',
        'system_expertise' => 'new_system_expertise',
        'destinations' => 'new_destinations',
        'status' => 'new_status',
        'seat_number' => 'new_seat_number',
        'tl_name' => 'new_tl_name',
        'shift_time' => 'new_shift_time',
        'working_days' => 'new_working_days',
        'week_offs' => 'new_week_offs'
    ];

    $set = [];
    $values = [];
    foreach ($map as $column => $source) {
        if (array_key_exists($source, $r) && $r[$source] !== null && $r[$source] !== '') {
            $set[] = "`{$column}` = ?";
            $values[] = $r[$source];
        }
    }

    // Keep Billing Type aligned with the destination Manager and employee's
    // existing classification. Moving a Training resource into Operations makes
    // it Billable; an intentionally Non-Billable Working resource stays Non-Billable.
    $managerRolesStmt = $pdo->prepare("SELECT id, role FROM users WHERE id IN (?, ?)");
    $managerRolesStmt->execute([
        (int)($old['manager_id'] ?? 0),
        (int)($r['target_manager_id'] ?? 0)
    ]);
    $managerRoles = [];
    foreach ($managerRolesStmt->fetchAll(PDO::FETCH_ASSOC) as $managerRoleRow) {
        $managerRoles[(int)$managerRoleRow['id']] = (string)$managerRoleRow['role'];
    }
    $oldManagerRole = $managerRoles[(int)($old['manager_id'] ?? 0)] ?? '';
    $targetManagerRole = $managerRoles[(int)($r['target_manager_id'] ?? 0)] ?? '';

    if (
        $targetManagerRole === 'training_manager'
        || in_array((string)($r['new_status'] ?? ''), ['Bench', 'Training'], true)
    ) {
        $set[] = "billing_type = 'Non-Billable'";
    } elseif (($r['new_status'] ?? '') === 'Working') {
        $newEmployeeRole = strtolower(trim((string)($r['new_role'] ?? $old['employee_role'] ?? '')));
        $oldBillingType = (string)($old['billing_type'] ?? '');
        if (in_array($newEmployeeRole, ['mr', 'management resource'], true)) {
            if ($oldBillingType !== 'Non-Billable') {
                $set[] = "billing_type = 'Management Resource'";
            }
        } elseif ($oldManagerRole === 'training_manager' || $oldBillingType === 'Management Resource') {
            $set[] = "billing_type = 'Billable'";
        } elseif (!in_array($oldBillingType, ['Billable', 'Non-Billable'], true)) {
            $set[] = "billing_type = 'Billable'";
        }
    }

    // Ownership changes from the old/current manager to the selected target manager.
    $set[] = 'manager_id = ?';
    $values[] = (int)$r['target_manager_id'];
    $set[] = 'last_movement_date = ?';
    $values[] = $r['movement_date'];
    $values[] = (int)$r['employee_id'];

    $pdo->prepare("UPDATE employees SET " . implode(', ', $set) . " WHERE id = ?")
        ->execute($values);

    $q = $pdo->prepare("SELECT * FROM employees WHERE id = ?");
    $q->execute([(int)$r['employee_id']]);
    $new = $q->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare("
        INSERT INTO employee_movements
        (employee_id, movement_request_id, movement_type, reason, movement_date, old_data, new_data, changed_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        (int)$r['employee_id'],
        (int)$r['id'],
        (string)($r['movement_reason'] ?? 'employee_movement'),
        $r['movement_reason'] . ' | First-stage decision: ' .
            (!empty($r['training_decision']) ? $r['training_decision'] : ($r['manager_decision'] ?? 'not recorded')) .
            ' | First-stage approver: ' .
            (!empty($r['training_decision']) ? ($r['training_decided_by'] ?? 'Training Manager') : ($r['manager_decided_by'] ?? 'Manager')) .
            ' | First-stage remarks: ' .
            (!empty($r['training_decision']) ? ($r['training_reason'] ?? '') : ($r['manager_reason'] ?? '')) .
            ' | Final remarks: ' . $reason,
        $r['movement_date'],
        json_encode($old, JSON_UNESCAPED_UNICODE),
        json_encode($new, JSON_UNESCAPED_UNICODE),
        $actor
    ]);

    // Notify HR only when Final Approval actually changes the employee's Process.
    $oldProcessName = strtolower(trim((string)($old['process_name'] ?? '')));
    $newProcessName = strtolower(trim((string)($new['process_name'] ?? '')));
    $oldProcessCode = strtolower(trim((string)($old['process_code'] ?? '')));
    $newProcessCode = strtolower(trim((string)($new['process_code'] ?? '')));
    $hrEmailDetails = null;
    if ($oldProcessName !== $newProcessName || $oldProcessCode !== $newProcessCode) {
        $movementId = (int)$pdo->lastInsertId();
        if ($movementId > 0) {
            $pdo->prepare("INSERT IGNORE INTO hr_process_change_notifications (movement_id,employee_id) VALUES (?,?)")
                ->execute([$movementId, (int)$r['employee_id']]);

            $managerName = static function (PDO $pdo, int $managerId): string {
                if ($managerId < 1) return '—';
                $stmt = $pdo->prepare("SELECT name FROM users WHERE id=? LIMIT 1");
                $stmt->execute([$managerId]);
                return (string)($stmt->fetchColumn() ?: '—');
            };

            $approverStmt = $pdo->prepare("SELECT name FROM users WHERE id=? LIMIT 1");
            $approverStmt->execute([$actor]);
            $approverName = (string)($approverStmt->fetchColumn() ?: '—');

            $hrEmailDetails = [
                'employee_name' => (string)($new['name'] ?? '—'),
                'employee_code' => (string)($new['emp_code'] ?? '—'),
                'old_process' => trim((string)($old['process_name'] ?? '') . ' (' . (string)($old['process_code'] ?? '') . ')'),
                'new_process' => trim((string)($new['process_name'] ?? '') . ' (' . (string)($new['process_code'] ?? '') . ')'),
                'old_manager' => $managerName($pdo, (int)($old['manager_id'] ?? 0)),
                'new_manager' => $managerName($pdo, (int)($new['manager_id'] ?? 0)),
                'approved_at' => date('Y-m-d H:i:s'),
                'approved_by' => $approverName,
                'request_code' => (string)($r['request_code'] ?? ''),
            ];
        }
    }

    audit($pdo, $actor, 'cross_manager_transfer_approved', (int)$r['employee_id'], $old, $new);
    return $hrEmailDetails;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $decision = (string)($_POST['decision'] ?? '');
    $reason = trim((string)($_POST['reason'] ?? ''));

    if (!in_array($decision, ['approve', 'reject'], true)) {
        http_response_code(400);
        exit('Invalid decision.');
    }
    if ($reason === '') {
        http_response_code(400);
        exit('Final approval/rejection remarks are mandatory.');
    }

    $ids = isset($_POST['bulk_ids'])
        ? array_values(array_unique(array_filter(array_map('intval', (array)$_POST['bulk_ids']))))
        : [(int)($_POST['id'] ?? 0)];

    $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
    if (!$ids) {
        http_response_code(400);
        exit('Select at least one movement request.');
    }

    $hrProcessChangeEmails = [];
    $processedMovementIds = [];
    $pdo->beginTransaction();
    try {
        foreach ($ids as $id) {
            $q = $pdo->prepare("
                SELECT m.*,
                       md.name AS manager_decided_by,
                       td.name AS training_decided_by
                FROM movement_requests m
                LEFT JOIN users md ON md.id = m.manager_decision_by
                LEFT JOIN users td ON td.id = m.training_decision_by
                WHERE m.id = ? AND m.approval_stage = 'pending_final'
                FOR UPDATE
            ");
            $q->execute([$id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);

            if (!$r) {
                continue;
            }

            $hrDetails = finalize_movement($pdo, $r, (int)current_user()['id'], $decision, $reason);
            $processedMovementIds[] = $id;
            if ($hrDetails !== null) {
                $hrProcessChangeEmails[] = $hrDetails;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(400);
        exit(e($e->getMessage()));
    }

    // HR email is sent only after a successful final approval that changed Process.
    // First-stage decisions and final rejections never reach this event.
    if ($hrProcessChangeEmails) {
        $sections = [];
        foreach ($hrProcessChangeEmails as $item) {
            $sections[] =
                "Employee: {$item['employee_name']} ({$item['employee_code']})\n" .
                "Request: {$item['request_code']}\n" .
                "Previous Process: {$item['old_process']}\n" .
                "New Process: {$item['new_process']}\n" .
                "Previous Manager: {$item['old_manager']}\n" .
                "New Manager: {$item['new_manager']}\n" .
                "Final Approval Date: {$item['approved_at']}\n" .
                "Approved By: {$item['approved_by']}";
        }
        app_mail(
            $pdo,
            $config,
            'hr_process_change_final_approval',
            'HR Alert: Employee Process Change Approved',
            "The following employee process change(s) were approved at final stage:\n\n" . implode("\n\n------------------------------\n\n", $sections) . "\n\nThis is an automated notification. Please do not reply.",
            app_role_emails($pdo, ['hr'])
        );
    }

    // Final decision: notify both source/current and destination/requesting Managers.
    // Additional recipients are managed through optional CC on Email Notification Settings.
    foreach ($processedMovementIds as $mailId) {
        $mailStmt = $pdo->prepare("
            SELECT m.*, e.name AS employee_name, e.emp_code,
                   cm.name AS current_manager, tm.name AS target_manager,
                   e.process_name AS current_process_name
            FROM movement_requests m
            LEFT JOIN employees e ON e.id=m.employee_id
            LEFT JOIN users cm ON cm.id=m.current_manager_id
            LEFT JOIN users tm ON tm.id=m.target_manager_id
            WHERE m.id=?
        " );
        $mailStmt->execute([$mailId]);
        $mailMovement = $mailStmt->fetch(PDO::FETCH_ASSOC);
        if (!$mailMovement) continue;

        $managerRecipients = app_movement_manager_emails($pdo, $mailMovement);

        $historyStmt = $pdo->prepare("SELECT old_data,new_data FROM employee_movements WHERE movement_request_id=? ORDER BY id DESC LIMIT 1");
        $historyStmt->execute([$mailId]);
        $history = $historyStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $oldSnapshot = json_decode((string)($history['old_data'] ?? ''), true);
        $newSnapshot = json_decode((string)($history['new_data'] ?? ''), true);
        $oldProcess = is_array($oldSnapshot) ? (string)($oldSnapshot['process_name'] ?? '') : '';
        $newProcess = is_array($newSnapshot) ? (string)($newSnapshot['process_name'] ?? ($mailMovement['new_process_name'] ?? '')) : (string)($mailMovement['new_process_name'] ?? '');
        $oldCode = is_array($oldSnapshot) ? (string)($oldSnapshot['process_code'] ?? '') : '';
        $newCode = is_array($newSnapshot) ? (string)($newSnapshot['process_code'] ?? ($mailMovement['new_process_code'] ?? '')) : (string)($mailMovement['new_process_code'] ?? '');
        $changed = strtolower(trim($oldProcess)) !== strtolower(trim($newProcess)
            ) || strtolower(trim($oldCode)) !== strtolower(trim($newCode));

        $mailMovement['old_process_name'] = $oldProcess ?: ($mailMovement['current_process_name'] ?? '-');
        $mailMovement['new_process_name'] = $newProcess ?: ($mailMovement['new_process_name'] ?? '-');
        $finalBody = app_movement_email_summary($mailMovement)
            . "Final Decision: " . strtoupper($decision) . "\nFinal Approver: " . (string)current_user()['name']
            . "\nFinal Approval Date: " . date('Y-m-d H:i:s') . "\nRemarks: {$reason}\n";
        $finalBody .= $decision === 'approve'
            ? "\nFinal approval is complete and the employee movement has been applied in UNIRE RMS.\n"
            : "\nThe movement request has been rejected. Existing employee details remain unchanged.\n";
        app_mail($pdo, $config, 'movement_final_decision',
            "Movement request {$mailMovement['request_code']} - Final " . strtoupper($decision),
            $finalBody, $managerRecipients);

        if ($decision === 'approve') {
            $processChangeText = $changed
                ? "Process changed from: {$oldProcess} ({$oldCode})\nProcess changed to: {$newProcess} ({$newCode})\n"
                : "Process remained unchanged: {$newProcess} ({$newCode})\n";

            // Final movement completion goes to both Managers plus optional
            // management CC recipients configured for this event.
            app_mail(
                $pdo,
                $config,
                'movement_management_process_change',
                "Final Movement Completed: {$mailMovement['employee_name']} ({$mailMovement['emp_code']})",
                $finalBody . $processChangeText . "This is the final movement completion notification.\n",
                $managerRecipients
            );
        }
    }

    redirect('approvals.php');
}

$rows = $pdo->query("
    SELECT m.*,
           e.name AS employee_name,
           e.emp_code,
           u.name AS requester,
           cm.name AS current_manager,
           tm.name AS target_manager,
           md.name AS manager_decided_by,
           td.name AS training_decided_by
    FROM movement_requests m
    LEFT JOIN employees e ON e.id = m.employee_id
    LEFT JOIN users u ON u.id = m.requested_by
    LEFT JOIN users cm ON cm.id = m.current_manager_id
    LEFT JOIN users tm ON tm.id = m.target_manager_id
    LEFT JOIN users md ON md.id = m.manager_decision_by
    LEFT JOIN users td ON td.id = m.training_decision_by
    WHERE m.approval_stage = 'pending_final'
    ORDER BY m.created_at ASC
")->fetchAll(PDO::FETCH_ASSOC);

layout_header('Final Approval');
?>
<div class="content-card">
    <div class="mb-3">
        <h5 class="mb-1">Pending Final Employee Movement Approvals</h5>
        <small class="text-muted">Review the assigned source Manager / Training Manager's first-stage decision and remarks before making the final decision. A final approval transfers the employee to the target manager.</small>
    </div>

    <?php if (!$rows): ?>
        <div class="alert alert-light mb-0">No pending final approvals.</div>
    <?php else: ?>
        <form method="post" class="mb-3">
            <?= csrf_field() ?>
            <div class="row g-2 align-items-end">
                <div class="col-md-6">
                    <label class="form-label">Final decision remarks (mandatory)</label>
                    <input class="form-control" name="reason" placeholder="Enter final approval/rejection reason" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Decision</label>
                    <select class="form-select" name="decision" required>
                        <option value="">Choose decision</option>
                        <option value="approve">Approve selected</option>
                        <option value="reject">Reject selected</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <button class="btn btn-primary w-100">Apply to Selected</button>
                </div>
            </div>

            <div class="table-responsive mt-3">
                <table class="table table-bordered table-hover align-middle">
                    <thead>
                        <tr>
                            <th><input type="checkbox" aria-label="Select all" onclick="document.querySelectorAll('.bulk-check').forEach(x => x.checked = this.checked)"></th>
                            <th>Request</th>
                            <th>Employee</th>
                            <th>Current Manager</th>
                            <th>Target Manager</th>
                            <th>New Process / TL</th>
                            <th>First Stage Decision</th>
                            <th>First Stage Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><input class="bulk-check" type="checkbox" name="bulk_ids[]" value="<?= (int)$r['id'] ?>"></td>
                            <td><?= e($r['request_code']) ?></td>
                            <td><?= e(!empty($r['employee_id']) ? (($r['emp_code'] ?? '') . ' - ' . ($r['employee_name'] ?? '')) : 'New Resource (No employee selected)') ?></td>
                            <td><?= e($r['current_manager'] ?? '—') ?></td>
                            <td><?= e($r['target_manager'] ?? '—') ?></td>
                            <td><?= e(($r['new_process_name'] ?? '—') . ' / ' . ($r['new_tl_name'] ?? '—')) ?></td>
                            <td>
                                <?php
                                    $isTrainingDecision = !empty($r['training_decision']);
                                    $firstStageDecision = $isTrainingDecision ? $r['training_decision'] : ($r['manager_decision'] ?? '');
                                    $firstStageApprover = $isTrainingDecision ? ($r['training_decided_by'] ?? 'Training Manager') : ($r['manager_decided_by'] ?? 'Manager');
                                    $firstStageRemarks = $isTrainingDecision ? ($r['training_reason'] ?? '') : ($r['manager_reason'] ?? '');
                                ?>
                                <strong><?= e($firstStageDecision !== '' ? ucfirst($firstStageDecision) : 'Not recorded') ?></strong>
                                <br><small class="text-muted"><?= e($firstStageApprover) ?></small>
                            </td>
                            <td><?= e($firstStageRemarks !== '' ? $firstStageRemarks : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>

        <hr>
        <h6>Individual Final Decision</h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle">
                <thead>
                    <tr><th>Request</th><th>Employee</th><th>Target Manager</th><th>First Stage Decision / Remarks</th><th>Final Decision / Remarks</th></tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?= e($r['request_code']) ?></td>
                        <td><?= e(!empty($r['employee_id']) ? (($r['emp_code'] ?? '') . ' - ' . ($r['employee_name'] ?? '')) : 'New Resource (No employee selected)') ?></td>
                        <td><?= e($r['target_manager'] ?? '—') ?></td>
                        <td>
                            <?php
                                $isTrainingDecision = !empty($r['training_decision']);
                                $firstStageDecision = $isTrainingDecision ? $r['training_decision'] : ($r['manager_decision'] ?? '');
                                $firstStageApprover = $isTrainingDecision ? ($r['training_decided_by'] ?? 'Training Manager') : ($r['manager_decided_by'] ?? 'Manager');
                                $firstStageRemarks = $isTrainingDecision ? ($r['training_reason'] ?? '') : ($r['manager_reason'] ?? '');
                            ?>
                            <strong><?= e($firstStageDecision !== '' ? ucfirst($firstStageDecision) : 'Not recorded') ?></strong>
                            <br><small class="text-muted"><?= e($firstStageApprover) ?>:</small>
                            <?= e($firstStageRemarks !== '' ? $firstStageRemarks : '—') ?>
                        </td>
                        <td>
                            <form method="post" class="d-flex flex-column flex-lg-row gap-2">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <input class="form-control form-control-sm" name="reason" placeholder="Mandatory final remarks" required>
                                <button class="btn btn-sm btn-success" name="decision" value="approve">Approve</button>
                                <button class="btn btn-sm btn-danger" name="decision" value="reject">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php layout_footer(); ?>
