<?php
require __DIR__ . '/includes/bootstrap.php';
$user = current_user();
$userRole = (string)($user['role'] ?? '');
$userId = (int)($user['id'] ?? 0);

// A Manager/Training Manager who also has Approver access receives company-wide
// visibility. Only users without the Approver role remain requester-scoped.
roles(['manager', 'training_manager', 'admin', 'super_admin', 'approver', 'hr']);
$isOwnRequestsOnly =
    (user_has_role('manager') || user_has_role('training_manager'))
    && !user_has_role('approver')
    && !user_has_role('admin')
    && !user_has_role('super_admin')
    && !user_has_role('hr');

/*
 * All Requests combines BOTH request sources:
 * 1) resource_requests       - New hire / existing employee resource requests
 * 2) movement_requests       - Employee movement requests
 *
 * The previous version only queried resource_requests, so movement requests
 * submitted from movement.php did not appear here.
 */

/* Resource requests */
$resourceSql = "
    SELECT
        r.id,
        r.request_code,
        r.request_type,
        r.status AS request_status,
        r.created_at AS request_date,
        requester.name AS requested_by_name,
        requester.role AS requested_by_role,
        current_manager.name AS current_manager_name,
        decision_user.name AS decision_by_name,
        r.decision_reason AS remarks,
        r.department,
        r.process_name,
        r.process_code,
        r.resource_role,
        r.designation,
        (
            SELECT COUNT(*)
            FROM resource_request_items ri
            WHERE ri.request_id = r.id
        ) AS employee_count,
        'Resource Request' AS source_type
    FROM resource_requests r
    LEFT JOIN users requester ON requester.id = r.requested_by
    LEFT JOIN users current_manager ON current_manager.id = r.current_manager_id
    LEFT JOIN users decision_user ON decision_user.id = r.decision_by
";
$resourceParams = [];
if ($isOwnRequestsOnly) {
    // Managers and Training Managers see only resource requests they personally submitted.
    $resourceSql .= " WHERE r.requested_by = ?";
    $resourceParams = [$userId];
}
$resourceSql .= " ORDER BY r.created_at DESC, r.id DESC";
$resourceStmt = $pdo->prepare($resourceSql);
$resourceStmt->execute($resourceParams);
$resourceRows = $resourceStmt->fetchAll(PDO::FETCH_ASSOC);

/* Employee movement requests */
$movementSql = "
    SELECT
        mr.id,
        mr.request_code,
        'Employee Movement' AS request_type,
        mr.approval_stage AS request_status,
        mr.movement_date AS request_date,
        requester.name AS requested_by_name,
        requester.role AS requested_by_role,
        current_manager.name AS current_manager_name,
        NULL AS decision_by_name,
        mr.movement_remark AS remarks,
        mr.new_department AS department,
        mr.new_process_name AS process_name,
        mr.new_process_code AS process_code,
        mr.new_role AS resource_role,
        mr.new_designation AS designation,
        1 AS employee_count,
        'Employee Movement' AS source_type,
        emp.emp_code AS employee_code,
        emp.name AS employee_name,
        target_manager.name AS target_manager_name,
        mr.movement_reason
    FROM movement_requests mr
    LEFT JOIN users requester ON requester.id = mr.requested_by
    LEFT JOIN users current_manager ON current_manager.id = mr.current_manager_id
    LEFT JOIN users target_manager ON target_manager.id = mr.target_manager_id
    LEFT JOIN employees emp ON emp.id = mr.employee_id
";
$movementParams = [];
if ($isOwnRequestsOnly) {
    // Managers and Training Managers see only movement requests they personally submitted,
    // not requests submitted by another user for the same employee.
    $movementSql .= " WHERE mr.requested_by = ?";
    $movementParams = [$userId];
}
$movementSql .= " ORDER BY mr.movement_date DESC, mr.id DESC";
$movementStmt = $pdo->prepare($movementSql);
$movementStmt->execute($movementParams);
$movementRows = $movementStmt->fetchAll(PDO::FETCH_ASSOC);

/* Normalize both sources for one combined register. */
$allRows = [];

foreach ($resourceRows as $r) {
    $r['employee_code'] = '';
    $r['employee_name'] = '';
    $r['target_manager_name'] = '';
    $r['movement_reason'] = '';
    $allRows[] = $r;
}

foreach ($movementRows as $r) {
    $allRows[] = $r;
}

/* Newest first. Resource requests use created_at; movement requests use movement_date. */
usort($allRows, static function (array $a, array $b): int {
    return strcmp((string)($b['request_date'] ?? ''), (string)($a['request_date'] ?? ''));
});

layout_header('All Requests');
?>
<div class="content-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1"><?= $isOwnRequestsOnly ? 'My Submitted Requests' : 'Company-wide All Requests' ?></h5>
            <small class="text-muted">
                <?= $isOwnRequestsOnly ? 'Shows only resource and employee movement requests submitted by you.' : 'Includes resource requests and employee movement requests submitted across the company.' ?>
            </small>
        </div>
        <span class="badge bg-primary"><?= number_format(count($allRows)) ?> Requests</span>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>Request Type</th>
                    <th>Requested By</th>
                    <th>Employee</th>
                    <th>Current Manager</th>
                    <th>Target Manager</th>
                    <th>Request Details</th>
                    <th>Status</th>
                    <th>Request Date</th>
                    <th>Remarks / Reason</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$allRows): ?>
                <tr>
                    <td colspan="10" class="text-center text-muted py-4">
                        No resource or movement requests found.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($allRows as $r): ?>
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

                    if (!empty($r['movement_reason'])) {
                        $details[] = 'Movement: ' . $r['movement_reason'];
                    }
                    if ((int)($r['employee_count'] ?? 0) > 0 && $r['source_type'] === 'Resource Request') {
                        $details[] = 'Employees requested: ' . (int)$r['employee_count'];
                    }

                    $status = (string)($r['request_status'] ?? 'Unknown');
                    $statusClass = 'bg-secondary';
                    if (stripos($status, 'approved') !== false) {
                        $statusClass = 'bg-success';
                    } elseif (stripos($status, 'reject') !== false) {
                        $statusClass = 'bg-danger';
                    } elseif (stripos($status, 'pending') !== false) {
                        $statusClass = 'bg-warning text-dark';
                    }
                    ?>
                    <tr>
                        <td><strong><?= e((string)$r['request_code']) ?></strong></td>
                        <td>
                            <?= e((string)$r['request_type']) ?>
                            <br><small class="text-muted"><?= e((string)$r['source_type']) ?></small>
                        </td>
                        <td>
                            <?= e((string)($r['requested_by_name'] ?? 'Unknown')) ?>
                            <br><small class="text-muted">
                                <?= e(ucwords(str_replace('_', ' ', (string)($r['requested_by_role'] ?? '')))) ?>
                            </small>
                        </td>
                        <td>
                            <?php if (!empty($r['employee_name'])): ?>
                                <?= e((string)$r['employee_code']) ?> - <?= e((string)$r['employee_name']) ?>
                            <?php elseif ($r['source_type'] === 'Resource Request'): ?>
                                <?= number_format((int)($r['employee_count'] ?? 0)) ?> employee(s)
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td><?= e((string)($r['current_manager_name'] ?? '—')) ?></td>
                        <td><?= e((string)($r['target_manager_name'] ?? '—')) ?></td>
                        <td>
                            <?= $details ? e(implode(' | ', $details)) : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td>
                            <span class="badge <?= e($statusClass) ?>">
                                <?= e(ucwords(str_replace('_', ' ', $status))) ?>
                            </span>
                        </td>
                        <td><?= e((string)($r['request_date'] ?? '—')) ?></td>
                        <td>
                            <?php
                            $remarks = $r['remarks'] ?? '';
                            if ($r['source_type'] === 'Employee Movement') {
                                $reasonText = trim((string)($r['movement_reason'] ?? ''));
                                $remarkText = trim((string)($r['remarks'] ?? ''));
                                $remarks = $reasonText;
                                if ($remarkText !== '') {
                                    $remarks .= ($remarks !== '' ? ' — ' : '') . 'Remark: ' . $remarkText;
                                }
                            } else {
                                $remarks = (string)($r['remarks'] ?? '');
                            }
                            ?>
                            <?= e((string)($remarks ?: '—')) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php layout_footer(); ?>
