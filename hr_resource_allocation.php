<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';
roles(['hr', 'admin', 'super_admin']);

$user = current_user();
$userId = (int)$user['id'];
$requestId = (int)($_GET['id'] ?? $_POST['request_id'] ?? 0);
if ($requestId < 1) {
    http_response_code(400);
    exit('Invalid resource request.');
}

$msg = '';
$kind = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $selectedIds = array_values(array_unique(array_filter(
        array_map('intval', (array)($_POST['employee_ids'] ?? [])),
        static fn(int $id): bool => $id > 0
    )));
    $remarks = trim((string)($_POST['remarks'] ?? ''));

    if (!$selectedIds) {
        $msg = 'Please select at least one employee to allocate.';
        $kind = 'danger';
    } else {
        try {
            $pdo->beginTransaction();

            $rq = $pdo->prepare("
                SELECT r.*, u.name AS requester_name, u.role AS requester_role
                FROM resource_requests r
                INNER JOIN users u ON u.id = r.requested_by
                WHERE r.id = ? AND r.request_type = 'new_hire'
                FOR UPDATE
            ");
            $rq->execute([$requestId]);
            $request = $rq->fetch(PDO::FETCH_ASSOC);

            if (!$request || $request['status'] !== 'pending_hr') {
                throw new RuntimeException('This request is not awaiting HR allocation.');
            }

            $countQ = $pdo->prepare("
                SELECT COUNT(*) FROM resource_request_items
                WHERE request_id = ? AND item_status = 'allocated'
            ");
            $countQ->execute([$requestId]);
            $alreadyAllocated = (int)$countQ->fetchColumn();
            $remaining = (int)$request['quantity'] - $alreadyAllocated;

            if ($remaining < 1) {
                throw new RuntimeException('This resource request is already fully allocated.');
            }
            if (count($selectedIds) > $remaining) {
                throw new RuntimeException("Only {$remaining} resource(s) are still required.");
            }

            $employeeQ = $pdo->prepare("
                SELECT * FROM employees
                WHERE id = ?
                  AND status IN ('Training', 'Bench', 'New Joining')
                  AND exit_case = 'Active'
                FOR UPDATE
            ");

            $updateEmployee = $pdo->prepare("
                UPDATE employees
                SET manager_id = ?,
                    process_name = COALESCE(NULLIF(?, ''), process_name),
                    process_code = COALESCE(NULLIF(?, ''), process_code),
                    employee_role = COALESCE(NULLIF(?, ''), employee_role),
                    shift_time = COALESCE(NULLIF(?, ''), shift_time),
                    working_days = COALESCE(NULLIF(?, ''), working_days),
                    week_offs = COALESCE(NULLIF(?, ''), week_offs),
                    destinations = COALESCE(NULLIF(?, ''), destinations),
                    status = 'Working',
                    billing_type = ?,
                    last_movement_date = CURDATE()
                WHERE id = ?
            ");

            foreach ($selectedIds as $employeeId) {
                $employeeQ->execute([$employeeId]);
                $oldEmployee = $employeeQ->fetch(PDO::FETCH_ASSOC);

                if (!$oldEmployee) {
                    throw new RuntimeException(
                        "Employee ID {$employeeId} is no longer available. Refresh the page and try again."
                    );
                }

                // Allocate to the requesting Manager or Training Manager.
                // Training Manager resources remain Non-Billable even with Working status.
                $targetManagerId = (int)($request['current_manager_id'] ?? 0);
                if ($targetManagerId < 1) {
                    $targetManagerId = in_array($request['requester_role'], ['manager', 'training_manager'], true)
                        ? (int)$request['requested_by']
                        : (int)($oldEmployee['manager_id'] ?? 0);
                }

                $targetRoleStmt = $pdo->prepare("SELECT role FROM users WHERE id=? AND is_active=1");
                $targetRoleStmt->execute([$targetManagerId]);
                $targetManagerRole = (string)($targetRoleStmt->fetchColumn() ?: '');
                $allocatedEmployeeRole = trim((string)($request['resource_role'] ?? ''));
                if ($allocatedEmployeeRole === '') {
                    $allocatedEmployeeRole = (string)($oldEmployee['employee_role'] ?? '');
                }
                $isManagementRole = in_array(strtolower(trim($allocatedEmployeeRole)), ['mr', 'management resource'], true);
                $targetBillingType = $targetManagerRole === 'training_manager'
                    ? 'Non-Billable'
                    : ($isManagementRole ? 'Management Resource' : 'Billable');

                $updateEmployee->execute([
                    $targetManagerId ?: null,
                    $request['process_name'] ?? '',
                    $request['process_code'] ?? '',
                    $request['resource_role'] ?? '',
                    $request['shift_time'] ?? '',
                    $request['working_days'] ?? '',
                    $request['week_offs'] ?? '',
                    $request['destination'] ?? '',
                    $targetBillingType,
                    $employeeId
                ]);

                $newQ = $pdo->prepare("SELECT * FROM employees WHERE id = ?");
                $newQ->execute([$employeeId]);
                $newEmployee = $newQ->fetch(PDO::FETCH_ASSOC);

                $pdo->prepare("
                    INSERT INTO resource_request_items
                        (request_id, employee_id, item_status)
                    VALUES (?, ?, 'allocated')
                ")->execute([$requestId, $employeeId]);

                $pdo->prepare("
                    INSERT INTO employee_movements
                        (employee_id, movement_type, reason, movement_date,
                         old_data, new_data, changed_by)
                    VALUES (?, 'hr_resource_allocation', ?, CURDATE(), ?, ?, ?)
                ")->execute([
                    $employeeId,
                    'Allocated against resource request ' . $request['request_code'],
                    json_encode($oldEmployee, JSON_UNESCAPED_UNICODE),
                    json_encode($newEmployee, JSON_UNESCAPED_UNICODE),
                    $userId
                ]);

                audit(
                    $pdo,
                    $userId,
                    'hr_resource_allocated',
                    $employeeId,
                    $oldEmployee,
                    $newEmployee
                );
            }

            $countQ->execute([$requestId]);
            $totalAllocated = (int)$countQ->fetchColumn();
            $newStatus = $totalAllocated >= (int)$request['quantity']
                ? 'approved'
                : 'pending_hr';

            $summary = "Allocated {$totalAllocated} of {$request['quantity']} requested resources.";
            if ($remarks !== '') {
                $summary .= ' HR remarks: ' . $remarks;
            }

            $pdo->prepare("
                UPDATE resource_requests
                SET status = ?,
                    decision_by = ?,
                    decision_reason = ?
                WHERE id = ?
            ")->execute([$newStatus, $userId, $summary, $requestId]);

            $pdo->commit();

            $requestManagerEmails = app_user_emails($pdo, [
                (int)($request['requested_by'] ?? 0),
                (int)($request['current_manager_id'] ?? 0)
            ]);
            app_mail(
                $pdo,
                $config,
                'resource_request_decision',
                "Resource request {$request['request_code']} allocation updated",
                $summary,
                $requestManagerEmails
            );

            redirect('hr_resource_allocation.php?id=' . $requestId . '&saved=1');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $msg = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Unable to allocate resources: ' . $e->getMessage();
            $kind = 'danger';
        }
    }
}

if (isset($_GET['saved'])) {
    $msg = 'Resource allocation saved successfully.';
    $kind = 'success';
}

$q = $pdo->prepare("
    SELECT r.*, u.name AS requester_name, u.role AS requester_role
    FROM resource_requests r
    INNER JOIN users u ON u.id = r.requested_by
    WHERE r.id = ? AND r.request_type = 'new_hire'
");
$q->execute([$requestId]);
$request = $q->fetch(PDO::FETCH_ASSOC);

if (!$request) {
    http_response_code(404);
    exit('New resource request not found.');
}

$q = $pdo->prepare("
    SELECT COUNT(*) FROM resource_request_items
    WHERE request_id = ? AND item_status = 'allocated'
");
$q->execute([$requestId]);
$allocatedCount = (int)$q->fetchColumn();
$remaining = max(0, (int)$request['quantity'] - $allocatedCount);

$availableEmployees = $pdo->query("
    SELECT e.id, e.emp_code, e.name, e.status, e.designation, e.department,
           e.process_name, e.process_code, e.employee_role, e.manager_id,
           u.name AS manager_name, e.doj
    FROM employees e
    LEFT JOIN users u ON u.id = e.manager_id
    WHERE e.status IN ('Training', 'Bench', 'New Joining')
      AND e.exit_case = 'Active'
    ORDER BY FIELD(e.status, 'Training', 'Bench', 'New Joining'), e.name
")->fetchAll(PDO::FETCH_ASSOC);

$assignedQ = $pdo->prepare("
    SELECT e.emp_code, e.name, e.status, ri.created_at
    FROM resource_request_items ri
    INNER JOIN employees e ON e.id = ri.employee_id
    WHERE ri.request_id = ? AND ri.item_status = 'allocated'
    ORDER BY ri.created_at
");
$assignedQ->execute([$requestId]);
$assignedEmployees = $assignedQ->fetchAll(PDO::FETCH_ASSOC);

layout_header('HR Resource Allocation');
?>
<div class="mb-3">
    <a href="requests.php" class="text-decoration-none">&larr; Back to My / Incoming Requests</a>
</div>

<?php if ($msg !== ''): ?>
    <div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div>
<?php endif; ?>

<div class="content-card mb-4">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
            <h5 class="mb-1">Resource Allocation</h5>
            <div class="text-muted">Request: <strong><?= e($request['request_code']) ?></strong></div>
        </div>
        <span class="badge bg-primary"><?= e(ucwords(str_replace('_', ' ', $request['status']))) ?></span>
    </div>
    <hr>
    <div class="row g-3">
        <div class="col-md-3"><small class="text-muted">Requested By</small><div><strong><?= e($request['requester_name']) ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Process</small><div><strong><?= e($request['process_name'] ?: '—') ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Process Code</small><div><strong><?= e($request['process_code'] ?: '—') ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Resource Role</small><div><strong><?= e($request['resource_role'] ?: '—') ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Required</small><div><strong><?= (int)$request['quantity'] ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Already Allocated</small><div><strong><?= $allocatedCount ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Remaining</small><div><strong><?= $remaining ?></strong></div></div>
        <div class="col-md-3"><small class="text-muted">Required From</small><div><strong><?= e($request['required_from'] ?: '—') ?></strong></div></div>
        <div class="col-12"><small class="text-muted">Business Reason</small><div><?= nl2br(e($request['reason'])) ?></div></div>
    </div>
</div>

<?php if ($assignedEmployees): ?>
<div class="content-card mb-4">
    <h6>Already Allocated Employees</h6>
    <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle mb-0">
            <thead><tr><th>Employee Code</th><th>Name</th><th>Current Status</th><th>Allocated On</th></tr></thead>
            <tbody>
            <?php foreach ($assignedEmployees as $employee): ?>
                <tr>
                    <td><?= e($employee['emp_code']) ?></td>
                    <td><?= e($employee['name']) ?></td>
                    <td><?= e($employee['status']) ?></td>
                    <td><?= e($employee['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php if ($remaining > 0 && $request['status'] === 'pending_hr'): ?>
<div class="content-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h6 class="mb-1">Available Resources</h6>
            <small class="text-muted">Select up to <?= $remaining ?> employee(s) from Training, Bench or New Joining.</small>
        </div>
        <select id="statusFilter" class="form-select" style="max-width:220px">
            <option value="">All Categories</option>
            <option value="Training">Training</option>
            <option value="Bench">Bench</option>
            <option value="New Joining">New Joining</option>
        </select>
    </div>

    <?php if (!$availableEmployees): ?>
        <div class="alert alert-warning mb-0">
            No available Training, Bench or New Joining employees. Keep this request pending until a resource becomes available or a new joiner is added to RMS.
        </div>
    <?php else: ?>
    <form method="post" id="allocationForm">
        <?= csrf_field() ?>
        <input type="hidden" name="request_id" value="<?= $requestId ?>">
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle">
                <thead>
                    <tr><th>Select</th><th>Employee</th><th>Category</th><th>Designation</th><th>Department</th><th>Current Process</th><th>Current Manager</th></tr>
                </thead>
                <tbody>
                <?php foreach ($availableEmployees as $employee): ?>
                    <tr data-category="<?= e($employee['status']) ?>">
                        <td><input class="form-check-input employee-check" type="checkbox" name="employee_ids[]" value="<?= (int)$employee['id'] ?>"></td>
                        <td><strong><?= e($employee['name']) ?></strong><br><small><?= e($employee['emp_code']) ?></small></td>
                        <td><span class="badge bg-secondary"><?= e($employee['status']) ?></span></td>
                        <td><?= e($employee['designation'] ?: '—') ?></td>
                        <td><?= e($employee['department'] ?: '—') ?></td>
                        <td><?= e(trim(($employee['process_name'] ?? '') . ' ' . ($employee['process_code'] ?? '')) ?: '—') ?></td>
                        <td><?= e($employee['manager_name'] ?: 'Unassigned') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="row g-2 align-items-end">
            <div class="col-md-8">
                <label class="form-label">HR Remarks (optional)</label>
                <input class="form-control" name="remarks" placeholder="Enter allocation remarks">
            </div>
            <div class="col-md-4">
                <button class="btn btn-primary w-100" id="allocateBtn">Allocate Selected Employees</button>
            </div>
        </div>
        <small class="text-muted d-block mt-2" id="selectionCount">0 selected</small>
    </form>
    <?php endif; ?>
<?php else: ?>
    <div class="content-card">
        <div class="alert alert-success mb-0">This request has been fully allocated or is no longer pending HR allocation.</div>
    </div>
<?php endif; ?>

<script>
(() => {
    const filter = document.getElementById('statusFilter');
    const rows = document.querySelectorAll('tbody tr[data-category]');
    const checks = document.querySelectorAll('.employee-check');
    const count = document.getElementById('selectionCount');
    const button = document.getElementById('allocateBtn');
    const limit = <?= (int)$remaining ?>;

    if (filter) {
        filter.addEventListener('change', () => {
            rows.forEach(row => {
                row.hidden = !!filter.value && row.dataset.category !== filter.value;
                if (row.hidden) {
                    const checkbox = row.querySelector('input[type="checkbox"]');
                    if (checkbox) checkbox.checked = false;
                }
            });
            updateCount();
        });
    }

    function updateCount() {
        const selected = [...checks].filter(x => x.checked).length;
        if (count) count.textContent = selected + ' selected (maximum ' + limit + ')';
        if (button) button.disabled = selected < 1 || selected > limit;
    }

    checks.forEach(check => check.addEventListener('change', () => {
        const selected = [...checks].filter(x => x.checked);
        if (selected.length > limit) check.checked = false;
        updateCount();
    }));

    updateCount();
})();
</script>
<?php layout_footer(); ?>
