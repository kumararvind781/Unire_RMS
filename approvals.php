<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

// Final Approval is available to Super Admin, Admin, Approver, and Managers
// explicitly granted the can_final_approve permission.
roles(['super_admin', 'admin', 'approver', 'manager']);

$approvalUser = current_user();

// A plain Manager must have the final-approval flag. A Manager who also has
// the Approver role is already recognized centrally by user_has_role().
if (user_has_role('manager') && !user_has_role('approver')) {
    http_response_code(403);
    exit('Access denied. Final approval permission is not enabled for your account.');
}

/**
 * Final approver decision for a cross-manager movement.
 * The target manager's approve/reject decision and reason remain visible
 * for the approver. Final approval applies the new manager and requested
 * employee details in one transaction.
 */
function finalize_movement(PDO $pdo, array $r, int $actor, string $decision, string $reason): void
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
        return;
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
        'cross_manager_transfer',
        $r['movement_reason'] . ' | Manager decision: ' .
            ($r['manager_decision'] ?? 'not recorded') . ' | Manager remarks: ' .
            ($r['manager_reason'] ?? '') . ' | Training Manager decision: ' .
            ($r['training_decision'] ?? 'not recorded') . ' | Training Manager remarks: ' .
            ($r['training_reason'] ?? '') . ' | Final remarks: ' . $reason,
        $r['movement_date'],
        json_encode($old, JSON_UNESCAPED_UNICODE),
        json_encode($new, JSON_UNESCAPED_UNICODE),
        $actor
    ]);

    audit($pdo, $actor, 'cross_manager_transfer_approved', (int)$r['employee_id'], $old, $new);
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

    $notifyMovements = [];
    $pdo->beginTransaction();
    try {
        foreach ($ids as $id) {
            $q = $pdo->prepare("
                SELECT *
                FROM movement_requests
                WHERE id = ? AND approval_stage = 'pending_final'
                FOR UPDATE
            ");
            $q->execute([$id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);

            if (!$r) {
                continue;
            }

            finalize_movement($pdo, $r, (int)current_user()['id'], $decision, $reason);
            $notifyMovements[] = $r;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(400);
        exit(e($e->getMessage()));
    }

    // Send Bitrix24 notifications only after the database transaction succeeds.
    // app_bitrix_notify() isolates delivery errors so the RMS approval and email remain unaffected.
    if ($notifyMovements) {
        $detailStmt = $pdo->prepare("
            SELECT m.*,
                   e.name AS employee_name,
                   e.emp_code,
                   cm.name AS current_manager,
                   tm.name AS target_manager
            FROM movement_requests m
            INNER JOIN employees e ON e.id = m.employee_id
            LEFT JOIN users cm ON cm.id = m.current_manager_id
            LEFT JOIN users tm ON tm.id = m.target_manager_id
            WHERE m.id = ?
            LIMIT 1
        ");

        foreach ($notifyMovements as $movementRow) {
            $detailStmt->execute([(int)$movementRow['id']]);
            $detail = $detailStmt->fetch(PDO::FETCH_ASSOC);
            if (!$detail) {
                continue;
            }

            $summary = "Request Code: " . ($detail['request_code'] ?? '-') . "\n"
                . "Employee: " . ($detail['employee_name'] ?? '-') . " (" . ($detail['emp_code'] ?? '-') . ")\n"
                . "From Manager: " . ($detail['current_manager'] ?? '-') . "\n"
                . "To Manager: " . ($detail['target_manager'] ?? '-') . "\n"
                . "Previous Process: " . ($detail['process_name'] ?? '-') . "\n"
                . "Requested Process: " . ($detail['new_process_name'] ?? '-') . "\n"
                . "Movement Reason: " . ($detail['movement_reason'] ?? '-') . "\n"
                . "Final Approver: " . (current_user()['name'] ?? '-') . "\n"
                . "Final remarks: " . $reason;

            app_bitrix_notify(
                $pdo,
                'final_decision',
                'Movement ' . strtoupper($decision) . ' - ' . ($detail['request_code'] ?? ''),
                $summary,
                array_values(array_unique(array_filter([
                    (int)($detail['current_manager_id'] ?? 0),
                    (int)($detail['target_manager_id'] ?? 0)
                ])))
            );
        }
    }

    app_mail(
        $pdo,
        $config,
        'movement_final_decision',
        "Movement request(s) {$decision}",
        "The selected final movement decision was: {$decision}.\nFinal approver: " .
            current_user()['name'] . "\nRemarks: {$reason}"
    );

    redirect('approvals.php');
}

$rows = $pdo->query("
    SELECT m.*,
           e.name AS employee_name,
           e.emp_code,
           u.name AS requester,
           cm.name AS current_manager,
           tm.name AS target_manager,
           md.name AS manager_decided_by
    FROM movement_requests m
    INNER JOIN employees e ON e.id = m.employee_id
    LEFT JOIN users u ON u.id = m.requested_by
    LEFT JOIN users cm ON cm.id = m.current_manager_id
    LEFT JOIN users tm ON tm.id = m.target_manager_id
    LEFT JOIN users md ON md.id = m.manager_decision_by
    WHERE m.approval_stage = 'pending_final'
    ORDER BY m.created_at ASC
")->fetchAll(PDO::FETCH_ASSOC);

layout_header('Final Approval');
?>
<div class="content-card">
    <div class="mb-3">
        <h5 class="mb-1">Pending Final Employee Movement Approvals</h5>
        <small class="text-muted">Review the target manager's decision and remarks before making the final decision. A final approval transfers the employee to the target manager.</small>
    </div>

    <?php if (!$rows): ?>
        <div class="alert alert-light mb-0">No pending final approvals.</div>
    <?php else: ?>
        <hr>
        <h6>Final Decision</h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle">
                <thead>
                    <tr><th>Request</th><th>Employee</th><th>Request Manager</th><th>Current / Source Manager</th><th>Target Manager</th><th>First-stage Decision / Remarks</th><th>Final Decision / Remarks</th></tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?= e($r['request_code']) ?></td>
                        <td><?= e(($r['emp_code'] ?? '') . ' - ' . ($r['employee_name'] ?? '')) ?></td>
                        <td><?= e($r['requester'] ?? '—') ?></td>
                        <td><?= e($r['current_manager'] ?? '—') ?></td>
                        <td><?= e($r['target_manager'] ?? '—') ?></td>
                        <td><?php if (!empty($r['training_decision'])): ?>
                                Training Manager — <?= e(ucfirst($r['training_decision'])) ?>: <?= e($r['training_reason'] ?? '—') ?>
                            <?php else: ?>
                                Manager — <?= e(ucfirst($r['manager_decision'] ?? '—')) ?>: <?= e($r['manager_reason'] ?? '—') ?>
                            <?php endif; ?></td>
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
