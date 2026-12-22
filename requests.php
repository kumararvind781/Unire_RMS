<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
require_login();

$user = current_user();
$role = $user['role'] ?? '';
$userId = (int)($user['id'] ?? 0);
$canFinalApproveStmt = $pdo->prepare("SELECT can_final_approve FROM users WHERE id = ?");
$canFinalApproveStmt->execute([$userId]);
$canFinalApprove = (int)$canFinalApproveStmt->fetchColumn() === 1;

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
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare("
                SELECT *
                FROM movement_requests
                WHERE id = ? AND approval_stage IN ('pending_manager', 'pending_training')
                FOR UPDATE
            ");
            $q->execute([$id]);
            $movement = $q->fetch(PDO::FETCH_ASSOC);

            if (!$movement) {
                throw new RuntimeException('Movement request is no longer pending.');
            }

            $stage = (string)$movement['approval_stage'];

            if ($stage === 'pending_training') {
                // Operations -> Training: the selected Training Manager decides.
                if (!user_has_role('training_manager')) {
                    throw new RuntimeException('Only the assigned Training Manager can decide this request.');
                }

                $expectedApproverId = (int)($movement['target_training_manager_id'] ?? 0);
                if ($expectedApproverId < 1) {
                    $expectedApproverId = (int)($movement['target_manager_id'] ?? 0);
                }
                if ($expectedApproverId !== $userId) {
                    throw new RuntimeException('This request is not assigned to you as Training Manager.');
                }

                $up = $pdo->prepare("
                    UPDATE movement_requests
                    SET training_decision = ?,
                        training_decision_by = ?,
                        training_reason = ?,
                        training_decision_at = NOW(),
                        approval_stage = ?
                    WHERE id = ? AND approval_stage = 'pending_training'
                ");
                $nextStage = 'pending_final';
                $up->execute([$action, $userId, $reason, $nextStage, $id]);
                $decisionRoleLabel = 'Training Manager';
            } else {
                // pending_manager:
                // Training -> Operations: destination Manager decides.
                // Operations -> another Manager's team: source Manager decides.
                if (!user_has_role('manager')) {
                    throw new RuntimeException('Only the assigned Manager can decide this request.');
                }

                $sourceManagerId = (int)($movement['source_manager_id'] ?? 0);
                if ($sourceManagerId < 1) {
                    $sourceManagerId = (int)($movement['current_manager_id'] ?? 0);
                }

                $sourceRoleStmt = $pdo->prepare("SELECT role FROM users WHERE id = ? AND is_active = 1");
                $sourceRoleStmt->execute([$sourceManagerId]);
                $sourceManagerRole = (string)($sourceRoleStmt->fetchColumn() ?: '');

                $expectedApproverId = ($sourceManagerRole === 'training_manager')
                    ? (int)($movement['target_manager_id'] ?? 0)
                    : $sourceManagerId;

                if ($expectedApproverId !== $userId) {
                    throw new RuntimeException('This request is not assigned to you as Manager.');
                }

                $up = $pdo->prepare("
                    UPDATE movement_requests
                    SET manager_decision = ?,
                        manager_decision_by = ?,
                        manager_reason = ?,
                        manager_decision_at = NOW(),
                        approval_stage = ?
                    WHERE id = ? AND approval_stage = 'pending_manager'
                ");
                $nextStage = 'pending_final';
                $up->execute([$action, $userId, $reason, $nextStage, $id]);
                $decisionRoleLabel = 'Manager';
            }

            if ($up->rowCount() !== 1) {
                throw new RuntimeException('The movement request was already updated. Refresh and try again.');
            }

            $pdo->commit();

            $detailStmt = $pdo->prepare("
                SELECT m.*, e.name AS employee_name, e.emp_code,
                       cm.name AS current_manager, tm.name AS target_manager,
                       e.process_name AS old_process_name
                FROM movement_requests m
                LEFT JOIN employees e ON e.id = m.employee_id
                LEFT JOIN users cm ON cm.id = m.current_manager_id
                LEFT JOIN users tm ON tm.id = m.target_manager_id
                WHERE m.id = ?
            ");
            $detailStmt->execute([$id]);
            $mailMovement = $detailStmt->fetch(PDO::FETCH_ASSOC) ?: $movement;
            $mailBody = app_movement_email_summary($mailMovement)
                . "{$decisionRoleLabel} Decision: " . strtoupper($action) . "\n"
                . "Decision By: {$user['name']}\nRemarks: {$reason}\n"
                . ($action === 'approve'
                    ? "Status: Sent to Final Approver for final decision.\n"
                    : "Status: Rejected at first-stage review.\n");

            // Both managers are informed about the first-stage decision by email.
            $managerEmails = app_movement_manager_emails($pdo, $mailMovement);
            // Both first-stage outcomes proceed to Final Approver.
            $finalApproverEmails = app_movement_final_approver_emails($pdo);

            app_mail(
                $pdo,
                $config,
                'movement_manager_decision',
                "Movement request {$movement['request_code']} - " . strtoupper($action) . " by {$decisionRoleLabel}",
                $mailBody . "\nPlease sign in to UNIRE RMS to review the request.",
                $managerEmails,
                $finalApproverEmails
            );

            // Both first-stage Approve and Reject now go to Final Approval.
            // Notify Final Approvers and the involved managers with the recorded first-stage decision.
            try {
                $bitrixSummary = $mailBody;
                $notifyIds = array_values(array_unique(array_filter(array_merge(
                    function_exists('app_final_approver_ids') ? app_final_approver_ids($pdo) : [],
                    [
                        (int)($mailMovement['current_manager_id'] ?? 0),
                        (int)($mailMovement['target_manager_id'] ?? 0),
                        (int)($mailMovement['target_training_manager_id'] ?? 0)
                    ]
                ))));
                if ($notifyIds) {
                    app_bitrix_notify(
                        $pdo,
                        'new_movement',
                        "Movement awaiting Final Approval - " . ($mailMovement['request_code'] ?? ''),
                        $bitrixSummary,
                        $notifyIds
                    );
                }
            } catch (Throwable $bitrixError) {
                error_log('UNIRE RMS first-stage movement Bitrix24 notification failed: ' . $bitrixError->getMessage());
            }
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
        user_has_any_role(['hr', 'admin', 'super_admin']) &&
        $r['status'] === 'pending_hr'
    ) {
        // HR must allocate employees through hr_resource_allocation.php.
        // Direct approval is intentionally disabled to prevent an unfilled request
        // from being marked approved.
        if ($action !== 'reject') {
            http_response_code(400);
            exit('Please use Allocate Resources to assign Pool, Bench or New Joining employees.');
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
        (user_has_any_role(['approver', 'admin', 'super_admin']) || $canFinalApprove)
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

    // Notify the request owner/manager automatically. CC Final Approvers when
    // a first-stage manager decision sends the resource request to final review.
    $resourceManagerEmails = app_user_emails($pdo, [
        (int)($r['requested_by'] ?? 0),
        (int)($r['current_manager_id'] ?? 0)
    ]);
    $resourceFinalCc = (($r['status'] ?? '') === 'pending_current_manager' && $st === 'pending_final')
        ? app_movement_final_approver_emails($pdo)
        : [];

    app_mail(
        $pdo,
        $config,
        'resource_request_decision',
        "Resource request {$r['request_code']} updated",
        "Request {$r['request_code']} status: {$st}.\nDecision By: " . (string)($user['name'] ?? '') . "\nRemarks: {$reason}",
        $resourceManagerEmails,
        $resourceFinalCc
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
if (user_has_role('manager')) {
    $resourceSql .= " AND (r.requested_by = {$userId} OR r.current_manager_id = {$userId})";
}
$resourceSql .= " ORDER BY r.created_at DESC";
$resourceRows = $pdo->query($resourceSql)->fetchAll(PDO::FETCH_ASSOC);

// Employee movement requests: show only requests assigned to this user's first-stage approval,
// plus previously decided requests for that same approver.
$movementSql = "
    SELECT m.*,
           e.name AS employee_name,
           e.emp_code,
           requester.name AS requester_name,
           cm.name AS current_manager_name,
           tm.name AS target_manager_name,
           md.name AS manager_decision_name,
           td.name AS training_decision_name,
           fd.name AS final_decision_name,
           COALESCE(NULLIF(m.source_manager_id, 0), m.current_manager_id) AS routing_source_manager_id,
           (
               SELECT source_user.role
               FROM users source_user
               WHERE source_user.id = COALESCE(NULLIF(m.source_manager_id, 0), m.current_manager_id)
               LIMIT 1
           ) AS routing_source_manager_role
    FROM movement_requests m
    INNER JOIN employees e ON e.id = m.employee_id
    LEFT JOIN users requester ON requester.id = m.requested_by
    LEFT JOIN users cm ON cm.id = m.current_manager_id
    LEFT JOIN users tm ON tm.id = m.target_manager_id
    LEFT JOIN users md ON md.id = m.manager_decision_by
    LEFT JOIN users td ON td.id = m.training_decision_by
    LEFT JOIN users fd ON fd.id = m.final_decision_by
    ORDER BY m.created_at DESC
";
$movementRows = $pdo->query($movementSql)->fetchAll(PDO::FETCH_ASSOC);

if (user_has_role('manager')) {
    $movementRows = array_values(array_filter(
        $movementRows,
        static function (array $movement) use ($userId): bool {
            if (($movement['approval_stage'] ?? '') === 'pending_manager') {
                $sourceId = (int)($movement['routing_source_manager_id'] ?? 0);
                $sourceRole = (string)($movement['routing_source_manager_role'] ?? '');
                $approverId = ($sourceRole === 'training_manager')
                    ? (int)($movement['target_manager_id'] ?? 0)
                    : $sourceId;
                return $approverId === $userId;
            }
            return (int)($movement['manager_decision_by'] ?? 0) === $userId;
        }
    ));
} elseif (user_has_role('training_manager')) {
    $movementRows = array_values(array_filter(
        $movementRows,
        static function (array $movement) use ($userId): bool {
            if (($movement['approval_stage'] ?? '') === 'pending_training') {
                $approverId = (int)($movement['target_training_manager_id'] ?? 0);
                if ($approverId < 1) {
                    $approverId = (int)($movement['target_manager_id'] ?? 0);
                }
                return $approverId === $userId;
            }
            return (int)($movement['training_decision_by'] ?? 0) === $userId;
        }
    ));
}

layout_header('My / Incoming Requests');
?>
<div class="content-card mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">Employee Movement Requests</h5>
            <small class="text-muted">
                Operational cross-manager requests go to the source Manager. Operations-to-Training requests go to the selected Training Manager; Training-to-Operations requests go to the destination Manager. Decisions then go to Final Approval.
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
                    <th>Target Manager</th>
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
                    $sourceId = (int)($m['routing_source_manager_id'] ?? 0);
                    $sourceRole = (string)($m['routing_source_manager_role'] ?? '');
                    $managerApproverId = ($sourceRole === 'training_manager')
                        ? (int)($m['target_manager_id'] ?? 0)
                        : $sourceId;
                    $trainingApproverId = (int)($m['target_training_manager_id'] ?? 0);
                    if ($trainingApproverId < 1) {
                        $trainingApproverId = (int)($m['target_manager_id'] ?? 0);
                    }
                    $canDecideManager = user_has_role('manager')
                        && $managerApproverId === $userId
                        && ($m['approval_stage'] ?? '') === 'pending_manager';
                    $canDecideTraining = user_has_role('training_manager')
                        && $trainingApproverId === $userId
                        && ($m['approval_stage'] ?? '') === 'pending_training';
                    $canDecideMovement = $canDecideManager || $canDecideTraining;
                    ?>
                    <tr>
                        <td><strong><?= e($m['request_code']) ?></strong></td>
                        <td><?= e(($m['emp_code'] ?? '') . ' - ' . ($m['employee_name'] ?? '')) ?></td>
                        <td><?= e($m['requester_name'] ?? '—') ?></td>
                        <td><?= e($m['current_manager_name'] ?? '—') ?></td>
                        <td><?= e($m['target_manager_name'] ?? '—') ?></td>
                        <td><?= e(implode(' | ', $movementDetails)) ?></td>
                        <td><?= e(ucwords(str_replace('_', ' ', $m['approval_stage']))) ?></td>
                        <td>
                            <?php if (!empty($m['training_decision'])): ?>
                                <strong>Training: <?= e(ucfirst($m['training_decision'])) ?></strong>
                                <br><small><?= e($m['training_decision_name'] ?? '') ?>: <?= e($m['training_reason'] ?? '') ?></small>
                            <?php elseif (!empty($m['manager_decision'])): ?>
                                <strong><?= e(ucfirst($m['manager_decision'])) ?></strong>
                                <br><small><?= e($m['manager_decision_name'] ?? '') ?>: <?= e($m['manager_reason'] ?? '') ?></small>
                            <?php elseif (($m['approval_stage'] ?? '') === 'pending_training'): ?>
                                <span class="text-muted">Awaiting Training Manager</span>
                            <?php else: ?>
                                <span class="text-muted">Awaiting assigned Manager</span>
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
                            <?php elseif ($m['approval_stage'] === 'pending_training'): ?>
                                <span class="text-muted">Waiting for assigned Training Manager</span>
                            <?php elseif ($m['approval_stage'] === 'pending_manager'): ?>
                                <span class="text-muted">Waiting for assigned Manager</span>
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
                <?= user_has_any_role(['admin', 'super_admin', 'approver', 'hr'])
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
                        user_has_any_role(['hr', 'admin', 'super_admin'])
                    ) || (
                        $r['status'] === 'pending_current_manager' &&
                        (int)$r['current_manager_id'] === $userId
                    ) || (
                        $r['status'] === 'pending_final' &&
                        user_has_any_role(['approver', 'admin', 'super_admin'])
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
                            <?php if ($r['request_type'] === 'new_hire' && $r['status'] === 'pending_hr' && user_has_any_role(['hr', 'admin', 'super_admin'])): ?>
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
