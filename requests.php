<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();

$user = current_user();
$role = $user['role'] ?? '';
$userId = (int)($user['id'] ?? 0);

$approvalPermissionStmt = $pdo->prepare("SELECT can_final_approve FROM users WHERE id=?");
$approvalPermissionStmt->execute([$userId]);
$canFinalApprove = (int)$approvalPermissionStmt->fetchColumn() === 1;
if (!in_array($role, ['manager', 'training_manager', 'hr', 'admin', 'super_admin', 'approver'], true) && !$canFinalApprove) {
    http_response_code(403);
    exit('You are not authorized to view requests.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $kind = (string)($_POST['request_kind'] ?? 'resource');
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $reason = trim((string)($_POST['reason'] ?? ''));

    if ($id < 1 || !in_array($action, ['approve', 'reject'], true) || $reason === '') {
        http_response_code(400);
        exit('Please select a valid decision and enter remarks/reason.');
    }

    if ($kind === 'movement') {
        if (!in_array($role, ['manager', 'training_manager'], true)) {
            http_response_code(403);
            exit('Only the assigned source Manager or Training Manager can make the first-stage decision.');
        }

        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare("
                SELECT *
                FROM movement_requests
                WHERE id = ? AND approval_stage IN ('pending_manager','pending_training')
                FOR UPDATE
            ");
            $q->execute([$id]);
            $movement = $q->fetch(PDO::FETCH_ASSOC);

            if (!$movement) {
                throw new RuntimeException('Movement request is no longer pending.');
            }
            $sourceManagerRole = '';
            if (!empty($movement['source_manager_id'])) {
                $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id=?");
                $roleStmt->execute([(int)$movement['source_manager_id']]);
                $sourceManagerRole = (string)($roleStmt->fetchColumn() ?: '');
            }
            // Training Manager initiated transfers are reviewed by the destination Manager.
            $assignedManagerId = $sourceManagerRole === 'training_manager'
                ? (int)($movement['target_manager_id'] ?? 0)
                : (int)($movement['source_manager_id'] ?? 0);
            $isAssignedManager = $movement['approval_stage'] === 'pending_manager'
                && $role === 'manager'
                && $assignedManagerId === $userId;
            $isAssignedTrainingManager = $movement['approval_stage'] === 'pending_training'
                && $role === 'training_manager'
                && (int)($movement['target_training_manager_id'] ?? 0) === $userId;
            if (!$isAssignedManager && !$isAssignedTrainingManager) {
                throw new RuntimeException('This request is not assigned to your account.');
            }

            // Approval advances to Final Approval. Rejection closes the request.
            $nextStage = $action === 'approve' ? 'pending_final' : 'rejected';
            if ($movement['approval_stage'] === 'pending_training') {
                $up = $pdo->prepare("
                    UPDATE movement_requests
                    SET training_decision = ?,
                        training_decision_by = ?,
                        training_reason = ?,
                        training_decision_at = NOW(),
                        manager_decision = ?,
                        manager_decision_by = ?,
                        manager_reason = ?,
                        manager_decision_at = NOW(),
                        approval_stage = ?
                    WHERE id = ? AND approval_stage = 'pending_training'
                ");
                $up->execute([$action, $userId, $reason, $action, $userId, $reason, $nextStage, $id]);
            } else {
                $up = $pdo->prepare("
                    UPDATE movement_requests
                    SET manager_decision = ?,
                        manager_decision_by = ?,
                        manager_reason = ?,
                        manager_decision_at = NOW(),
                        approval_stage = ?
                    WHERE id = ? AND approval_stage = 'pending_manager'
                ");
                $up->execute([$action, $userId, $reason, $nextStage, $id]);
            }

            $pdo->commit();

            app_mail(
                $pdo,
                $config,
                'movement_manager_decision',
                $action === 'approve'
                    ? "Movement request {$movement['request_code']} sent for final approval"
                    : "Movement request {$movement['request_code']} rejected at first stage",
                "First-stage decision: {$action}\nReviewer: {$user['name']}\nRemarks: {$reason}\n" .
                ($action === 'approve' ? "The request is now awaiting final approval." : "The request is closed and will not reach final approval.")
            );
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(400);
            exit(e($e->getMessage()));
        }

        redirect('requests.php');
    }

    // Existing resource-request workflow remains separate.
    $s = $pdo->prepare("SELECT * FROM resource_requests WHERE id = ?");
    $s->execute([$id]);
    $r = $s->fetch(PDO::FETCH_ASSOC);

    if (!$r) {
        http_response_code(404);
        exit('Resource request not found.');
    }

    if (
        $r['request_type'] === 'new_hire' &&
        in_array($role, ['hr', 'admin', 'super_admin'], true) &&
        $r['status'] === 'pending_hr'
    ) {
        // HR must allocate employees through hr_resource_allocation.php.
        // Direct approval is intentionally disabled to prevent an unfilled request
        // from being marked approved.
        if ($action !== 'reject') {
            http_response_code(400);
            exit('Please use Allocate Resources to assign Training, Bench or New Joining employees.');
        }

        $st = 'rejected';
        $pdo->prepare("
            UPDATE resource_requests
            SET status = ?, decision_by = ?, decision_reason = ?
            WHERE id = ?
        ")->execute([$st, $userId, $reason, $id]);

    } elseif (
        $r['request_type'] === 'existing_employee' &&
        (int)$r['current_manager_id'] === $userId &&
        $r['status'] === 'pending_current_manager'
    ) {
        $st = $action === 'approve' ? 'pending_final' : 'rejected';
        $pdo->prepare("
            UPDATE resource_requests
            SET status = ?, decision_by = ?, decision_reason = ?
            WHERE id = ?
        ")->execute([$st, $userId, $reason, $id]);

    } elseif (
        $r['status'] === 'pending_final' &&
        (in_array($role, ['approver', 'admin', 'super_admin'], true) || $canFinalApprove)
    ) {
        $st = $action === 'approve' ? 'approved' : 'rejected';
        $pdo->prepare("
            UPDATE resource_requests
            SET status = ?, decision_by = ?, decision_reason = ?
            WHERE id = ?
        ")->execute([$st, $userId, $reason, $id]);

        if ($st === 'approved') {
            $items = $pdo->prepare("SELECT employee_id FROM resource_request_items WHERE request_id = ?");
            $items->execute([$id]);

            foreach ($items as $it) {
                $employeeId = (int)$it['employee_id'];
                $q = $pdo->prepare("SELECT * FROM employees WHERE id = ?");
                $q->execute([$employeeId]);
                $oldEmployee = $q->fetch(PDO::FETCH_ASSOC);
                if (!$oldEmployee) {
                    continue;
                }

                $pdo->prepare("
                    UPDATE employees
                    SET manager_id = ?,
                        department = COALESCE(NULLIF(?, ''), department),
                        process_name = COALESCE(NULLIF(?, ''), process_name),
                        process_code = COALESCE(NULLIF(?, ''), process_code),
                        employee_role = COALESCE(NULLIF(?, ''), employee_role),
                        designation = COALESCE(NULLIF(?, ''), designation),
                        last_movement_date = CURDATE()
                    WHERE id = ?
                ")->execute([
                    $r['requested_by'],
                    $r['department'] ?? '',
                    $r['process_name'] ?? '',
                    $r['process_code'] ?? '',
                    $r['resource_role'] ?? '',
                    $r['designation'] ?? '',
                    $employeeId
                ]);

                $q = $pdo->prepare("SELECT * FROM employees WHERE id = ?");
                $q->execute([$employeeId]);
                $newEmployee = $q->fetch(PDO::FETCH_ASSOC);

                $pdo->prepare("
                    INSERT INTO employee_movements
                    (employee_id, movement_type, reason, movement_date, old_data, new_data, changed_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $employeeId,
                    'resource_request_transfer',
                    'Approved resource request ' . $r['request_code'],
                    date('Y-m-d'),
                    json_encode($oldEmployee),
                    json_encode($newEmployee),
                    $userId
                ]);

                audit($pdo, $userId, 'resource_request_employee_allocated', $employeeId, $oldEmployee, $newEmployee);
            }
        }
    } else {
        http_response_code(403);
        exit('Not authorized for this request stage.');
    }

    app_mail(
        $pdo,
        $config,
        'resource_request_decision',
        "Resource request {$r['request_code']} updated",
        "Request {$r['request_code']} status: {$st}. Remarks: {$reason}"
    );
    redirect('requests.php');
}

// Resource requests: managers see their own submissions and requests awaiting their decision.
// HR/Admin/Approver/Super Admin see company-wide resource requests.
$resourceSql = "
    SELECT r.*,
           requester.name AS requester_name,
           requester.role AS requester_role,
           cm.name AS current_manager_name,
           du.name AS decision_user_name,
           (SELECT COUNT(*) FROM resource_request_items ri WHERE ri.request_id = r.id) AS employee_count
    FROM resource_requests r
    INNER JOIN users requester ON requester.id = r.requested_by
    LEFT JOIN users cm ON cm.id = r.current_manager_id
    LEFT JOIN users du ON du.id = r.decision_by
    WHERE 1 = 1
";
if ($role === 'manager' && !$canFinalApprove) {
    $resourceSql .= " AND (r.requested_by = {$userId} OR r.current_manager_id = {$userId})";
} elseif ($role === 'training_manager') {
    // Training Managers see only the resource requests they submitted.
    // New-hire resource requests are routed to HR, not to Training Managers for approval.
    $resourceSql .= " AND r.requested_by = {$userId}";
}
$resourceSql .= " ORDER BY r.created_at DESC";
$resourceRows = $pdo->query($resourceSql)->fetchAll(PDO::FETCH_ASSOC);

// Employee movement requests: the selected source Manager / Training Manager receives first-stage approval.
// The requester can also see the request they submitted. The old/current manager is
// shown for context but is not the person asked to approve this transfer.
$movementSql = "
    SELECT m.*,
           e.name AS employee_name,
           e.emp_code,
           requester.name AS requester_name,
           cm.name AS current_manager_name,
           tm.name AS target_manager_name,
           sm.name AS source_manager_name, sm.role AS source_manager_role,
           md.name AS manager_decision_name,
           fd.name AS final_decision_name
    FROM movement_requests m
    LEFT JOIN employees e ON e.id = m.employee_id
    LEFT JOIN users requester ON requester.id = m.requested_by
    LEFT JOIN users cm ON cm.id = m.current_manager_id
    LEFT JOIN users tm ON tm.id = m.target_manager_id
    LEFT JOIN users sm ON sm.id = m.source_manager_id
    LEFT JOIN users md ON md.id = m.manager_decision_by
    LEFT JOIN users fd ON fd.id = m.final_decision_by
    WHERE 1 = 1
";
if ($role === 'manager' && !$canFinalApprove) {
    $movementSql .= " AND (
        m.requested_by = {$userId}
        OR m.source_manager_id = {$userId}
        OR (m.approval_stage='pending_manager' AND m.target_manager_id={$userId}
            AND EXISTS (SELECT 1 FROM users src WHERE src.id=m.source_manager_id AND src.role='training_manager'))
    )";
} elseif ($role === 'training_manager') {
    $movementSql .= " AND (
        m.requested_by = {$userId}
        OR m.target_training_manager_id = {$userId}
        OR m.source_manager_id = {$userId}
    )";
}
$movementSql .= " ORDER BY m.created_at DESC";
$movementRows = $pdo->query($movementSql)->fetchAll(PDO::FETCH_ASSOC);

layout_header('My / Incoming Requests');
?>
<div class="content-card mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">Employee Movement Requests</h5>
            <small class="text-muted">
                Assigned source Managers / Training Managers receive requests when a first-stage decision is required. Both approval and rejection are forwarded to Final Approval with remarks.
            </small>
        </div>
        <span class="badge bg-primary"><?= count($movementRows) ?> Requests</span>
    </div>
    <div class="table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th>Request</th>
                    <th>Employee</th>
                    <th>Requested By</th>
                    <th>Current Manager</th>
                    <th>Source / First Approver</th>
                    <th>Requested Changes</th>
                    <th>Status</th>
                    <th>Manager Decision / Remarks</th>
                    <th>Decision</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$movementRows): ?>
                <tr><td colspan="9" class="text-center text-muted">No employee movement requests found.</td></tr>
            <?php else: ?>
                <?php foreach ($movementRows as $m): ?>
                    <?php
                    $movementDetails = [];
                    foreach ([
                        'new_department' => 'Department',
                        'new_process_name' => 'Process',
                        'new_process_code' => 'Process Code',
                        'new_role' => 'Role',
                        'new_designation' => 'Designation',
                        'new_tl_name' => 'TL',
                        'new_shift_time' => 'Shift'
                    ] as $field => $label) {
                        if (isset($m[$field]) && trim((string)$m[$field]) !== '') {
                            $movementDetails[] = $label . ': ' . $m[$field];
                        }
                    }
                    $managerAssignedId = (($m['source_manager_role'] ?? '') === 'training_manager')
                        ? (int)($m['target_manager_id'] ?? 0)
                        : (int)($m['source_manager_id'] ?? 0);
                    $canDecideMovement = ($role === 'manager' && $managerAssignedId === $userId && $m['approval_stage'] === 'pending_manager')
                        || ($role === 'training_manager' && (int)($m['target_training_manager_id'] ?? 0) === $userId && $m['approval_stage'] === 'pending_training');
                    ?>
                    <tr>
                        <td><strong><?= e($m['request_code']) ?></strong></td>
                        <td><?= e(!empty($m['employee_id']) ? (($m['emp_code'] ?? '') . ' - ' . ($m['employee_name'] ?? '')) : 'New Resource (No employee selected)') ?></td>
                        <td><?= e($m['requester_name'] ?? '—') ?></td>
                        <td><?= e($m['current_manager_name'] ?? '—') ?></td>
                        <td><?= e($m['source_manager_name'] ?? $m['target_manager_name'] ?? '—') ?></td>
                        <td><?= e(implode(' | ', $movementDetails)) ?></td>
                        <td><?= e(ucwords(str_replace('_', ' ', $m['approval_stage']))) ?></td>
                        <td>
                            <?php if (!empty($m['manager_decision'])): ?>
                                <strong><?= e(ucfirst($m['manager_decision'])) ?></strong>
                                <br><small><?= e($m['manager_decision_name'] ?? '') ?>: <?= e($m['manager_reason'] ?? '') ?></small>
                            <?php else: ?>
                                <span class="text-muted">Awaiting first-stage decision</span>
                            <?php endif; ?>
                            <?php if (!empty($m['final_reason'])): ?>
                                <br><small>Final: <?= e($m['final_reason']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($canDecideMovement): ?>
                                <form method="post" class="d-flex flex-column gap-1">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="request_kind" value="movement">
                                    <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                    <input name="reason" class="form-control form-control-sm" placeholder="Mandatory remarks" required>
                                    <div class="d-flex gap-1">
                                        <button name="action" value="approve" class="btn btn-sm btn-success">Accept</button>
                                        <button name="action" value="reject" class="btn btn-sm btn-danger">Reject</button>
                                    </div>
                                </form>
                            <?php elseif (in_array($m['approval_stage'], ['pending_manager','pending_training'], true)): ?>
                                <span class="text-muted">Waiting for assigned Manager / Training Manager</span>
                            <?php elseif ($m['approval_stage'] === 'pending_final'): ?>
                                <span class="badge bg-warning text-dark">Sent to Final Approval</span>
                            <?php else: ?>
                                <span class="text-muted"><?= e(ucwords(str_replace('_', ' ', $m['approval_stage']))) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="content-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">Resource Requests</h5>
            <small class="text-muted">
                <?= in_array($role, ['admin', 'super_admin', 'approver', 'hr'], true)
                    ? 'Showing company-wide resource requests.'
                    : 'Showing requests submitted by you or awaiting your decision.' ?>
            </small>
        </div>
        <span class="badge bg-primary"><?= count($resourceRows) ?> Requests</span>
    </div>
    <div class="table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th>Request</th><th>Type</th><th>Requested By</th><th>Current Manager</th>
                    <th>Request Details</th><th>Status</th><th>Created</th><th>Decision</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$resourceRows): ?>
                <tr><td colspan="8" class="text-center text-muted">No resource requests found.</td></tr>
            <?php else: ?>
                <?php foreach ($resourceRows as $r): ?>
                    <?php
                    $details = [];
                    foreach ([
                        'department' => 'Department',
                        'process_name' => 'Process',
                        'process_code' => 'Process Code',
                        'resource_role' => 'Role',
                        'designation' => 'Designation'
                    ] as $field => $label) {
                        if (isset($r[$field]) && trim((string)$r[$field]) !== '') {
                            $details[] = $label . ': ' . $r[$field];
                        }
                    }
                    if ((int)$r['employee_count'] > 0) {
                        $details[] = 'Employees: ' . (int)$r['employee_count'];
                    }
                    $can = (
                        $r['status'] === 'pending_hr' &&
                        in_array($role, ['hr', 'admin', 'super_admin'], true)
                    ) || (
                        $r['status'] === 'pending_current_manager' &&
                        (int)$r['current_manager_id'] === $userId
                    ) || (
                        $r['status'] === 'pending_final' &&
                        in_array($role, ['approver', 'admin', 'super_admin'], true)
                    );
                    ?>
                    <tr>
                        <td><strong><?= e($r['request_code']) ?></strong></td>
                        <td><?= e(ucwords(str_replace('_', ' ', $r['request_type']))) ?></td>
                        <td><?= e($r['requester_name']) ?></td>
                        <td><?= e($r['current_manager_name'] ?? '—') ?></td>
                        <td><?= e(implode(' | ', $details)) ?></td>
                        <td><?= e(ucwords(str_replace('_', ' ', $r['status']))) ?></td>
                        <td><?= e($r['created_at']) ?></td>
                        <td>
                            <?php if ($r['request_type'] === 'new_hire' && $r['status'] === 'pending_hr' && in_array($role, ['hr', 'admin', 'super_admin'], true)): ?>
                                <div class="d-flex flex-column gap-1">
                                    <a class="btn btn-sm btn-primary" href="hr_resource_allocation.php?id=<?= (int)$r['id'] ?>">Allocate Resources</a>
                                    <form method="post" class="d-flex flex-column gap-1">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="request_kind" value="resource">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input name="reason" class="form-control form-control-sm" placeholder="Mandatory rejection remarks" required>
                                        <button name="action" value="reject" class="btn btn-sm btn-danger">Reject Request</button>
                                    </form>
                                </div>
                            <?php elseif ($can): ?>
                                <form method="post" class="d-flex flex-column flex-lg-row gap-1">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="request_kind" value="resource">
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <input name="reason" class="form-control form-control-sm" placeholder="Mandatory remarks" required>
                                    <button name="action" value="approve" class="btn btn-sm btn-success">Accept</button>
                                    <button name="action" value="reject" class="btn btn-sm btn-danger">Reject</button>
                                </form>
                            <?php elseif (!empty($r['decision_user_name'])): ?>
                                <small class="text-muted">
                                    By <?= e($r['decision_user_name']) ?>
                                    <?php if (!empty($r['decision_reason'])): ?><br><?= e($r['decision_reason']) ?><?php endif; ?>
                                </small>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php layout_footer(); ?>
