<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();
$approvalUser = current_user();
$approvalRole = $approvalUser['role'] ?? '';
$approvalPermissionStmt = $pdo->prepare("SELECT can_final_approve FROM users WHERE id=?");
$approvalPermissionStmt->execute([(int)($approvalUser['id'] ?? 0)]);
$approvalFlag = (int)$approvalPermissionStmt->fetchColumn();
if (!in_array($approvalRole, ['super_admin', 'admin', 'approver'], true) && $approvalFlag !== 1) {
    http_response_code(403);
    exit('You are not authorized to access final approvals.');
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

    // "New" is a new resource requirement; there is no existing employee row to update.
    if (empty($r['employee_id'])) {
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

    // Keep Billing Type aligned with the current employee-status rules.
    if (in_array((string)($r['new_status'] ?? ''), ['Bench','Training'], true)) {
        $set[] = "billing_type = 'Non-Billable'";
    } elseif (($r['new_status'] ?? '') === 'Working' && ($old['billing_type'] ?? '') !== 'Management Resource') {
        $set[] = "billing_type = 'Billable'";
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
            ($r['manager_decision'] ?? 'not recorded') . ' | Manager remarks: ' .
            ($r['manager_reason'] ?? '') . ' | Final remarks: ' . $reason,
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
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(400);
        exit(e($e->getMessage()));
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
    LEFT JOIN employees e ON e.id = m.employee_id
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
                                <strong><?= e(ucfirst($r['manager_decision'] ?? 'Not recorded')) ?></strong>
                                <br><small class="text-muted"><?= e($r['manager_decided_by'] ?? '') ?></small>
                            </td>
                            <td><?= e($r['manager_reason'] ?? '—') ?></td>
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
                        <td><?= e(ucfirst($r['manager_decision'] ?? '—')) ?>: <?= e($r['manager_reason'] ?? '—') ?></td>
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
