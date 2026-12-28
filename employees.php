<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

$user = current_user();
$role = strtolower(trim((string) ($user['role'] ?? '')));

$userId = (int) ($user['id'] ?? 0);

// Keep employee.manager_id synchronized with the reporting Manager configured
// for the employee's TL in tl_master before Manager filters and listing queries.
$pdo->exec("
    UPDATE employees e
    INNER JOIN tl_master t
        ON LOWER(TRIM(COALESCE(e.tl_name,''))) = LOWER(TRIM(t.tl_name))
    SET e.manager_id = t.manager_id,
        e.tl_name = t.tl_name
    WHERE t.manager_id IS NOT NULL
      AND (e.manager_id <> t.manager_id OR e.manager_id IS NULL OR e.tl_name <> t.tl_name)
");

/**
 * Employee page eligibility delegates to the shared rule in functions.php.
 * Training Checkers are treated as High; Maker employees use DOJ/latest movement date.
 */
function employee_page_movement_eligibility(
    ?string $doj,
    ?string $lastMovement,
    string $employeeRole = '',
    string $status = ''
): string {
    return movement_eligibility($doj, $lastMovement, $employeeRole, $status);
}

$effectiveBillingSql = app_effective_billing_type_sql('e', 'u');
$sql = "SELECT e.*,u.name AS manager_name,{$effectiveBillingSql} AS effective_billing_type FROM employees e LEFT JOIN users u ON u.id=e.manager_id WHERE 1=1";
// All Employees directory: do not restrict records by employee_role.
// Changing an employee's role must not hide the employee from this page.

$args = [];
// Keep the full employee directory visible, including Bench, Training,
// Notice Period and historical statuses. Only Working employees participate
// in eligibility calculations and eligibility counts.
// Managers retain their normal team scope.
if (user_is_manager_only()) {
    $sql .= " AND e.manager_id=?";
    $args[] = $userId;
}
// Managers and Training Managers may view employees across all teams.
// Editing remains restricted below to the employee's own team.
$filterManager = (int)($_GET['manager_id'] ?? 0);
$filterTl = trim((string)($_GET['tl_name'] ?? ''));
$filterProcess = trim((string)($_GET['process_name'] ?? ''));
$filterBilling = trim((string)($_GET['billing_type'] ?? ''));
$filterEmployeeRole = trim((string)($_GET['employee_role'] ?? ''));
$filterEligibility = trim((string)($_GET['eligibility'] ?? ''));
if (!in_array($filterEligibility, ['', 'High', 'Medium', 'Low'], true)) $filterEligibility = '';
$sort = (string)($_GET['sort'] ?? 'manager_name');
$dir = strtoupper((string)($_GET['dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
$sortMap = ['name'=>'e.name','emp_code'=>'e.emp_code','doj'=>'e.doj','manager_name'=>'u.name','tl_name'=>'e.tl_name','designation'=>'e.designation','employee_role'=>'e.employee_role','department'=>'e.department','process_name'=>'e.process_name','status'=>'e.status','billing_type'=>'effective_billing_type'];
if (!isset($sortMap[$sort])) $sort='manager_name';
if ($filterManager > 0) { $sql .= " AND e.manager_id=?"; $args[]=$filterManager; }
if ($filterTl !== '') { $sql .= " AND e.tl_name=?"; $args[]=$filterTl; }
if ($filterProcess !== '') { $sql .= " AND e.process_name=?"; $args[]=$filterProcess; }
if ($filterEmployeeRole !== '') { $sql .= " AND e.employee_role=?"; $args[]=$filterEmployeeRole; }
if (!empty($_GET['q'])) {
    $term = '%' . trim((string)$_GET['q']) . '%';
    $sql .= " AND (e.name LIKE ? OR e.emp_code LIKE ? OR e.process_name LIKE ? OR e.process_code LIKE ? OR e.tl_name LIKE ? OR u.name LIKE ?)";
    array_push($args,$term,$term,$term,$term,$term,$term);
}
if (!empty($_GET['status'])) { $sql .= " AND e.status=?"; $args[]=(string)$_GET['status']; }
if ($filterBilling !== '') { $sql .= " AND {$effectiveBillingSql}=?"; $args[]=$filterBilling; }
// Notice Period employees always appear first. A Manager / Training Manager
// sees their own Notice Period employees at the very top, followed by other
// Notice Period employees (where visible), then the remaining directory.
$sql .= " ORDER BY
            CASE
                WHEN LOWER(TRIM(COALESCE(e.status,'')))='notice period'
                     AND e.manager_id={$userId} THEN 0
                WHEN LOWER(TRIM(COALESCE(e.status,'')))='notice period' THEN 1
                ELSE 2
            END ASC,
            {$sortMap[$sort]} {$dir},e.name ASC";
$s = $pdo->prepare($sql);
$s->execute($args);
$rows = $s->fetchAll(PDO::FETCH_ASSOC);

// Resigned and Notice Period employees remain visible in the directory,
// but must not appear in eligibility filters or eligibility results.
if ($filterEligibility !== '') {
    $rows = array_values(array_filter($rows, static function (array $row) use ($filterEligibility): bool {
        if (in_array(strtolower(trim((string)($row['status'] ?? ''))), ['resigned', 'notice period'], true)) {
            return false;
        }
        return employee_page_movement_eligibility(
            $row['doj'] ?? null,
            $row['last_movement_date'] ?? null,
            (string)($row['employee_role'] ?? ''),
            (string)($row['status'] ?? '')
        ) === $filterEligibility;
    }));
}

$eligibilityCounts = ['High' => 0, 'Medium' => 0, 'Low' => 0];
foreach ($rows as $eligibilityRow) {
    // Resigned and Notice Period employees remain visible but are excluded
    // from eligibility cards and counts. Other statuses follow role rules.
    if (in_array(strtolower(trim((string)($eligibilityRow['status'] ?? ''))), ['resigned', 'notice period'], true)) {
        continue;
    }
    $eligibility = employee_page_movement_eligibility(
        $eligibilityRow['doj'] ?? null,
        $eligibilityRow['last_movement_date'] ?? null,
        (string)($eligibilityRow['employee_role'] ?? ''),
        (string)($eligibilityRow['status'] ?? '')
    );
    // Non-Maker roles have no eligibility (empty string); do not use
    // that value as an array key. Count only the three supported levels.
    if (isset($eligibilityCounts[$eligibility])) {
        $eligibilityCounts[$eligibility]++;
    }
}

// Data used by the quick Move popup. Source employee/Manager/TL/Process are prefilled;
// the user only chooses the movement reason and destination team details.
$quickTls = $pdo->query("SELECT id,tl_name,manager_id FROM tl_master WHERE is_active=1 ORDER BY tl_name")->fetchAll(PDO::FETCH_ASSOC);
$quickProcesses = $pdo->query("SELECT p.id,p.process_name,p.process_code,m.tl_id FROM process_master p JOIN tl_process_mapping m ON m.process_id=p.id WHERE p.is_active=1 ORDER BY p.process_name")->fetchAll(PDO::FETCH_ASSOC);
$quickTrainingManagers = $pdo->query("SELECT id,name FROM users WHERE role='training_manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$quickTrainingManagerIds = array_map('intval', array_column($quickTrainingManagers, 'id'));
$quickManagers = $pdo->query("SELECT id,name FROM users WHERE role='manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$quickFloors = $pdo->query("SELECT id,floor_code FROM floor_master WHERE is_active=1 ORDER BY floor_code")->fetchAll(PDO::FETCH_ASSOC);
$quickBlocks = $pdo->query("SELECT id,floor_id,block_code FROM floor_blocks WHERE is_active=1 ORDER BY block_code")->fetchAll(PDO::FETCH_ASSOC);

$filterManagers = $pdo->query("SELECT id,name FROM users WHERE role IN ('manager','training_manager') AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$filterEmployeeRoles = $pdo->query("SELECT DISTINCT employee_role FROM employees WHERE employee_role IS NOT NULL AND TRIM(employee_role)<>'' ORDER BY employee_role")->fetchAll(PDO::FETCH_COLUMN);

// TL and Process filters must come from the master mapping, not from employees.
// This ensures newly created TLs / newly mapped Processes appear immediately,
// even before the first employee is assigned to them.
$tlSql = "
    SELECT DISTINCT t.tl_name
    FROM tl_master t
    WHERE t.is_active=1
      AND t.tl_name IS NOT NULL AND TRIM(t.tl_name)<>''
";
$tlArgs = [];
if ($filterManager > 0) {
    $tlSql .= " AND t.manager_id=?";
    $tlArgs[] = $filterManager;
}
$tlSql .= " ORDER BY t.tl_name";
$tlStmt = $pdo->prepare($tlSql);
$tlStmt->execute($tlArgs);
$filterTls = $tlStmt->fetchAll(PDO::FETCH_COLUMN);

$prSql = "
    SELECT DISTINCT p.process_name
    FROM process_master p
    INNER JOIN tl_process_mapping m ON m.process_id=p.id
    INNER JOIN tl_master t ON t.id=m.tl_id
    WHERE p.is_active=1 AND t.is_active=1
      AND t.manager_id IS NOT NULL
";
$prArgs = [];
if ($filterManager > 0) {
    $prSql .= " AND t.manager_id=?";
    $prArgs[] = $filterManager;
}
if ($filterTl !== '') {
    $prSql .= " AND LOWER(TRIM(t.tl_name))=LOWER(TRIM(?))";
    $prArgs[] = $filterTl;
}
$prSql .= " ORDER BY p.process_name";
$prStmt = $pdo->prepare($prSql);
$prStmt->execute($prArgs);
$filterProcesses = $prStmt->fetchAll(PDO::FETCH_COLUMN);

$canMove = user_has_any_role(['manager', 'training_manager', 'admin', 'super_admin', 'approver', 'hr']);
$canEditAny = user_has_any_role(['admin', 'super_admin', 'hr']);

layout_header('All Employees');
?>
<style>
    .eligibility-summary {
        border: 1px solid #e8e5eb;
        border-radius: 14px;
        background: #fff;
        padding: 18px;
        margin-bottom: 18px;
    }
    .eligibility-count-card {
        border: 1px solid #ece9ef;
        border-radius: 10px;
        padding: 13px 15px;
        height: 100%;
        background: #fff;
    }
    .eligibility-count-card .count {
        font-size: 28px;
        line-height: 1.2;
        font-weight: 800;
    }
    .eligibility-count-card .category {
        font-size: 13px;
        font-weight: 800;
        letter-spacing: .04em;
    }
    .eligibility-conditions {
        background: #faf9fb;
        border-radius: 9px;
        padding: 12px 15px;
        font-size: 13px;
    }
    .eligibility-conditions li { margin-bottom: 5px; }
    .eligibility-conditions li:last-child { margin-bottom: 0; }
    /* Notice Period is highlighted for every viewer; Resigned history remains HR/Admin-only. */
    .employee-notice-period-row > td { background-color: #f8d7da !important; color: #842029; font-weight: 600; }
    .employee-notice-period-row:hover > td { background-color: #f1bfc4 !important; }
    /* Resigned history is highlighted for Admin, HR and Super Admin only. */
    .employee-resigned-row > td { background-color: #fde8e8 !important; }
    .employee-resigned-row:hover > td { background-color: #fbd5d5 !important; }
</style>

<div class="eligibility-summary">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="mb-1">Employee Movement Eligibility</h5>
            <small class="text-muted">Counts update according to the employees currently displayed and selected filters.</small>
        </div>
        <span class="badge bg-light text-dark border"><?= count($rows) ?> Employees</span>
    </div>

    <div class="row g-2 mb-3">
        <div class="col-md-4">
            <div class="eligibility-count-card">
                <div class="category text-success">HIGH</div>
                <div class="count text-success"><?= (int)$eligibilityCounts['High'] ?></div>
                <small class="text-muted">More than 18 months, or Checker in Training</small>
            </div>
        </div>
        <div class="col-md-4">
            <div class="eligibility-count-card">
                <div class="category text-warning">MEDIUM</div>
                <div class="count text-warning"><?= (int)$eligibilityCounts['Medium'] ?></div>
                <small class="text-muted">12 to 18 months</small>
            </div>
        </div>
        <div class="col-md-4">
            <div class="eligibility-count-card">
                <div class="category text-danger">LOW</div>
                <div class="count text-danger"><?= (int)$eligibilityCounts['Low'] ?></div>
                <small class="text-muted">Less than 12 months</small>
            </div>
        </div>
    </div>

    <div class="eligibility-conditions">
        <strong class="d-block mb-2">How is eligibility calculated?</strong>
        <ul class="mb-0 ps-3">
            <li><strong>Low:</strong> Less than 12 months have passed since the latest of DOJ / movement date.</li>
            <li><strong>Medium:</strong> 12 to 18 months have passed since the latest of DOJ / movement date.</li>
            <li><strong>High:</strong> More than 18 months have passed since the latest of DOJ / movement date.</li>
            <li><strong>Checker in Training:</strong> Always shown as High.</li>
            <li><strong>No movement history:</strong> DOJ is used as the starting date.</li>
            <li><strong>New joiners:</strong> They remain Low until completing 6 months from DOJ.</li>
            <li><strong>Movement visibility:</strong> Makers with no movement in the last 6 months remain included; their eligibility is calculated from the latest DOJ / movement date.</li>
        </ul>
    </div>
</div>

<div class="content-card">
    <form class="row g-2 mb-3" method="get">
        <div class="col-lg-3"><input class="form-control" name="q" placeholder="Search" value="<?= e($_GET['q'] ?? '') ?>"></div>
        <div class="col-lg-2"><select class="form-select" name="manager_id"><option value="">All Managers</option><?php foreach($filterManagers as $fm): ?><option value="<?= (int)$fm['id'] ?>" <?= $filterManager===(int)$fm['id']?'selected':'' ?>><?= e($fm['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-2"><select class="form-select" name="tl_name"><option value="">All TLs</option><?php foreach($filterTls as $ft): ?><option value="<?= e($ft) ?>" <?= $filterTl===$ft?'selected':'' ?>><?= e($ft) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-2"><select class="form-select" name="process_name"><option value="">All Processes</option><?php foreach($filterProcesses as $fp): ?><option value="<?= e($fp) ?>" <?= $filterProcess===$fp?'selected':'' ?>><?= e($fp) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-2"><select class="form-select" name="employee_role"><option value="">All Roles</option><?php foreach($filterEmployeeRoles as $fr): ?><option value="<?= e($fr) ?>" <?= $filterEmployeeRole===$fr?'selected':'' ?>><?= e($fr) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-1"><select class="form-select" name="status"><option value="">All Status</option><?php foreach (['Notice Period','Training','Working','Bench','Resigned','Left','Absconding','Long Leave','Asked to Leave','Terminated'] as $x): ?><option value="<?= e($x) ?>" <?= ($_GET['status'] ?? '') === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-1"><select class="form-select" name="billing_type"><option value="">All Billing</option><?php foreach(['Billable','Non-Billable','Management Resource'] as $bt): ?><option value="<?= e($bt) ?>" <?= $filterBilling===$bt?'selected':'' ?>><?= e($bt) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-1"><select class="form-select" name="eligibility"><option value="">Eligibility</option><?php foreach(['High','Medium','Low'] as $level): ?><option value="<?= e($level) ?>" <?= $filterEligibility===$level?'selected':'' ?>><?= e($level) ?></option><?php endforeach; ?></select></div>
        <div class="col-12 d-flex justify-content-end gap-2">
            <button class="btn btn-primary" type="submit">Search</button>
            <a class="btn btn-outline-secondary" href="employees.php">Clear</a>
        </div>
    </form>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle table-sortable">
            <thead>
                <tr>
                    <th>Name / Code</th>
                    <th>DOJ</th>
                    <th>Manager</th>
                    <th>TL</th>
                    <th>Designation</th>
                    <th>Role</th>
                    <th>Department</th>
                    <th>Process / Code</th>
                    <th>Status</th>
                    <th>Billing Type</th>
                    <th>Eligibility</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r):
                    $normalizedEmployeeStatus = strtolower(trim((string)($r['status'] ?? '')));
                    $isNoticePeriodRecord = $normalizedEmployeeStatus === 'notice period';
                    $isResignedRecord = $normalizedEmployeeStatus === 'resigned'
                        || strtolower(trim((string)($r['exit_case'] ?? ''))) === 'resigned';
                    $showResignedHighlight = $isResignedRecord && user_has_any_role(['admin', 'hr', 'super_admin']);
                    $employeeRowClass = $isNoticePeriodRecord
                        ? 'employee-notice-period-row'
                        : ($showResignedHighlight ? 'employee-resigned-row' : '');
                    $isOwnTeam = (int) ($r['manager_id'] ?? 0) === $userId;
                    $canEdit = $canEditAny || (user_has_any_role(['manager', 'training_manager']) && $isOwnTeam);
                    $viewData = [
                        'Employee Code' => $r['emp_code'] ?? '',
                        'Name' => $r['name'] ?? '',
                        'Date of Joining' => $r['doj'] ?? '',
                        'Billing Type' => $r['effective_billing_type'] ?? $r['billing_type'] ?? '',
                        'Manager' => $r['manager_name'] ?? '',
                        'TL' => $r['tl_name'] ?? '',
                        'Designation' => $r['designation'] ?? '',
                        'Department' => $r['department'] ?? '',
                        'Role' => $r['employee_role'] ?? '',
                        'Process' => $r['process_name'] ?? '',
                        'Process Code' => $r['process_code'] ?? '',
                        'Status' => $r['status'] ?? '',
                        'System Expertise' => $r['system_expertise'] ?? '',
                        'Destinations' => $r['destinations'] ?? '',
                        'Shift' => $r['shift_time'] ?? '',
                        'Working Days' => $r['working_days'] ?? '',
                        'Week Offs' => $r['week_offs'] ?? '',
                        'Seat Number' => $r['seat_number'] ?? '',
                        'Last Movement' => $r['last_movement_date'] ?? ''
                    ];
                    ?>
                    <tr<?= $employeeRowClass !== '' ? ' class="' . e($employeeRowClass) . '"' : '' ?>>
                        <td><strong><?= e($r['name']) ?></strong><br><small
                                class="text-muted"><?= e($r['emp_code']) ?></small></td>
                        <td><?= e($r['doj'] ?? '') ?></td>
                        <td><?= e($r['manager_name'] ?? '—') ?></td>
                        <td><?= e($r['tl_name'] ?? '—') ?></td>
                        <td><?= e($r['designation'] ?? '') ?></td>
                        <td><?= e($r['employee_role'] ?? '—') ?></td>
                        <td><?= e($r['department'] ?? '') ?></td>
                        <td><?= e($r['process_name'] ?? '') ?><br><small><?= e($r['process_code'] ?? '') ?></small></td>
                        <td><?= e($r['status'] ?? '') ?></td>
                        <td><?= e($r['effective_billing_type'] ?? $r['billing_type'] ?? '—') ?></td>
                        <td><?php
                            // Resigned and Notice Period employees stay visible,
                            // but their eligibility cell is intentionally blank.
                            $excludedEligibilityStatus = in_array(
                                strtolower(trim((string)($r['status'] ?? ''))),
                                ['resigned', 'notice period'],
                                true
                            );
                            $rowEligibility = !$excludedEligibilityStatus
                                ? employee_page_movement_eligibility(
                                    $r['doj'] ?? null,
                                    $r['last_movement_date'] ?? null,
                                    (string)($r['employee_role'] ?? ''),
                                    (string)($r['status'] ?? '')
                                )
                                : '';
                            echo e($rowEligibility);
                        ?></td>
                        <td class="text-nowrap">
                            <button type="button" class="btn btn-sm btn-outline-primary js-view-employee"
                                data-details="<?= e(json_encode($viewData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">View</button>
                            <?php if ($canEdit): ?><a class="btn btn-sm btn-outline-secondary"
                                    href="employee_form.php?id=<?= (int) $r['id'] ?>&amp;return_to=<?= rawurlencode($_SERVER['REQUEST_URI'] ?? 'employees.php') ?>">Edit</a><?php endif; ?>
                            <?php if ($canMove && !in_array((string) $r['status'], ['Left', 'Resigned', 'Absconding', 'Long Leave', 'Asked to Leave', 'Terminated'], true) && (string)($r['exit_case'] ?? 'Active') === 'Active'):
                                $sourceTlStmt = $pdo->prepare("SELECT id FROM tl_master WHERE manager_id=? AND tl_name=? AND is_active=1 LIMIT 1");
                                $sourceTlStmt->execute([(int) $r['manager_id'], (string) $r['tl_name']]);
                                $quickSourceTlId = (int) ($sourceTlStmt->fetchColumn() ?: 0);
                                $quickSourceProcessId = 0;
                                $isTrainingManagerSource = in_array((int) $r['manager_id'], $quickTrainingManagerIds, true);
                                // Training Manager ownership is identified by manager + TL.
                                // Employees may already show an operational process in their profile;
                                // the movement endpoint expects source_process_id=0 for this source type.
                                if ($quickSourceTlId && !$isTrainingManagerSource && strcasecmp((string) ($r['process_name'] ?? ''), 'Training') !== 0) {
                                    $sourceProcessStmt = $pdo->prepare("SELECT p.id FROM process_master p JOIN tl_process_mapping m ON m.process_id=p.id WHERE m.tl_id=? AND p.process_name=? AND p.is_active=1 LIMIT 1");
                                    $sourceProcessStmt->execute([$quickSourceTlId, (string) $r['process_name']]);
                                    $quickSourceProcessId = (int) ($sourceProcessStmt->fetchColumn() ?: 0);
                                }
                                $moveData = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'emp_code' => (string) $r['emp_code'], 'manager_id' => (int) $r['manager_id'], 'manager_name' => (string) ($r['manager_name'] ?? ''), 'tl_name' => (string) ($r['tl_name'] ?? ''), 'source_tl_id' => $quickSourceTlId, 'source_process_id' => $quickSourceProcessId, 'process_name' => (string) ($r['process_name'] ?? ''), 'employee_role' => (string) ($r['employee_role'] ?? ''), 'status' => (string) ($r['status'] ?? ''), 'training_source' => $isTrainingManagerSource];
                                ?><button type="button" class="btn btn-sm btn-primary js-quick-move"
                                    data-employee="<?= e(json_encode($moveData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">Move</button><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <small class="muted"><?= count($rows) ?> records</small>
</div>

<div class="modal fade" id="employeeDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Employee Details</h5><button type="button" class="btn-close"
                    data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3" id="employeeDetailsBody"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary"
                    data-bs-dismiss="modal">Close</button></div>
        </div>
    </div>
</div>
<div class="modal fade" id="quickMoveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Move Employee</h5><button type="button" class="btn-close"
                    data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="quickMoveForm">
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="employee_id" id="qmEmployeeId">
                    <input type="hidden" name="request_manager_id" id="qmRequestManager"
                        value="<?= user_has_any_role(['manager', 'training_manager']) ? $userId : '' ?>">
                    <input type="hidden" name="source_manager_id" id="qmSourceManager">
                    <input type="hidden" name="source_tl_id" id="qmSourceTl">
                    <input type="hidden" name="source_process_id" id="qmSourceProcess">
                    <input type="hidden" name="resource_role" id="qmResourceRole">
                    <div class="alert alert-light border"><strong id="qmEmployeeName"></strong>
                        <div class="small text-muted" id="qmEmployeeCurrent"></div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label">Movement Reason</label><select
                                class="form-select" name="movement_reason" id="qmReason" required>
                                <option value="">Select Reason</option>
                                <option>Replacement</option>
                                <option>Bench</option>
                                <option>Downsize</option>
                                <option>Suspension</option>
                                <option>Move to Training</option>
                            </select></div>
                        <div class="col-md-6"><label class="form-label">Move Date</label><input class="form-control"
                                type="date" name="movement_date" value="<?= e(date('Y-m-d')) ?>" required></div>
                        <div class="col-12 qm-training-remark" style="display:none"><label class="form-label">Remark <span class="text-danger">*</span></label><textarea class="form-control" name="movement_remark" id="qmMovementRemark" rows="3" maxlength="2000" placeholder="Enter reason for moving this employee to Training"></textarea><small class="text-muted">Mandatory for Move to Training.</small></div>
                        <div class="col-md-6 qm-dest-operational" style="display:none"><label
                                class="form-label">Destination TL</label><select class="form-select" name="target_tl_id"
                                id="qmTargetTl">
                                <option value="">Select TL</option>
                            </select></div>
                        <div class="col-md-6 qm-dest-operational" style="display:none"><label
                                class="form-label">Destination Process</label><select class="form-select"
                                name="target_process_id" id="qmTargetProcess">
                                <option value="">Select Process</option>
                            </select></div>
                        <div class="col-md-6 qm-dest-training" style="display:none"><label class="form-label">Training
                                Manager</label><select class="form-select" name="target_training_manager_id"
                                id="qmTrainingManager">
                                <option value="">Select Training Manager</option>
                                <?php foreach ($quickTrainingManagers as $tm): ?>
                                    <option value="<?= (int) $tm['id'] ?>"><?= e($tm['name']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-6 qm-dest-training" style="display:none"><label class="form-label">Training
                                TL</label><select class="form-select" name="target_training_tl_id" id="qmTrainingTl">
                                <option value="">Select Training TL</option>
                            </select></div>
                        <div class="col-md-6 qm-dest-manager" style="display:none"><label class="form-label">Destination
                                Manager</label><select class="form-select" name="target_manager_id"
                                id="qmDestinationManager">
                                <option value="">Select Manager</option><?php foreach ($quickManagers as $m): ?>
                                    <option value="<?= (int) $m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-6 qm-dest-manager" style="display:none"><label class="form-label">Destination
                                TL</label><select class="form-select" name="target_tl_id" id="qmDestinationTl">
                                <option value="">Select TL</option>
                            </select></div>
                        <div class="col-md-6 qm-dest-manager" style="display:none"><label class="form-label">Destination
                                Process</label><select class="form-select" name="target_process_id"
                                id="qmDestinationProcess">
                                <option value="">Select Process</option>
                            </select></div>
                        <div class="col-12 qm-replacement-extra" style="display:none">
                            <hr>
                            <h6>Replacement Allocation Details</h6>
                            <div class="row g-3">
                                <div class="col-md-4"><label class="form-label">Shift Time</label><select
                                        class="form-select" name="shift_time">
                                        <option value="">Select Shift</option>
                                        <option>09:30 AM - 06:30 PM</option>
                                        <option>10:00 AM - 07:00 PM</option>
                                        <option>10:30 AM - 07:30 PM</option>
                                        <option>11:00 AM - 08:00 PM</option>
                                    </select></div>
                                <div class="col-md-4"><label class="form-label">Working Days</label><select
                                        class="form-select" name="working_days">
                                        <option value="5">5 Days (Mon-Fri)</option>
                                        <option value="6">6 Days (Mon-Sat)</option>
                                    </select>
                                    <input type="hidden" name="working_day_list[]" value="Monday">
                                    <input type="hidden" name="working_day_list[]" value="Tuesday">
                                    <input type="hidden" name="working_day_list[]" value="Wednesday">
                                    <input type="hidden" name="working_day_list[]" value="Thursday">
                                    <input type="hidden" name="working_day_list[]" value="Friday">
                                    <input type="hidden" name="working_day_list[]" value="Saturday">
                                </div>
                                <div class="col-md-4"><label class="form-label">Floor</label><select class="form-select"
                                        name="floor_id" id="qmFloor">
                                        <option value="">Select Floor</option><?php foreach ($quickFloors as $f): ?>
                                            <option value="<?= (int) $f['id'] ?>"><?= e($f['floor_code']) ?></option>
                                        <?php endforeach; ?>
                                    </select></div>
                                <div class="col-md-4"><label class="form-label">Block</label><select class="form-select"
                                        name="block_id" id="qmBlock">
                                        <option value="">Select Block</option><?php foreach ($quickBlocks as $b): ?>
                                            <option value="<?= (int) $b['id'] ?>" data-floor="<?= (int) $b['floor_id'] ?>">
                                                <?= e($b['block_code']) ?></option><?php endforeach; ?>
                                    </select></div>
                            </div>
                        </div>
                    </div>
                    <div id="quickMoveMessage" class="mt-3" aria-live="polite"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary"
                        data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"
                        id="quickMoveSubmit">Send Request</button></div>
            </form>
        </div>
    </div>
</div>
<script>
    const quickMoveData = { tls: <?= json_encode($quickTls, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, processes: <?= json_encode($quickProcesses, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, role: <?= json_encode($role, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, userId: <?= $userId ?> };
    document.querySelectorAll('.js-view-employee').forEach(button => {
        button.addEventListener('click', () => {
            let details = {};
            try { details = JSON.parse(button.dataset.details || '{}'); } catch (e) { }
            const body = document.getElementById('employeeDetailsBody');
            body.replaceChildren();
            Object.entries(details).forEach(([label, value]) => {
                const col = document.createElement('div'); col.className = 'col-md-6';
                const title = document.createElement('small'); title.className = 'text-muted d-block'; title.textContent = label;
                const content = document.createElement('strong'); content.className = 'd-block'; content.textContent = value || '—';
                col.append(title, content); body.appendChild(col);
            });
            const modalEl = document.getElementById('employeeDetailsModal');
            if (window.bootstrap && bootstrap.Modal) bootstrap.Modal.getOrCreateInstance(modalEl).show();
            else { alert('Popup could not open: Bootstrap JavaScript is not loaded. Please check includes/layout footer.'); }
        });
    });

    document.querySelectorAll('.js-quick-move').forEach(button => {
        button.addEventListener('click', () => {
            const e = JSON.parse(button.dataset.employee || '{}'); const form = document.getElementById('quickMoveForm'); form.reset(); document.getElementById('quickMoveSubmit').textContent = 'Send Request'; document.getElementById('quickMoveSubmit').disabled = false;
            document.getElementById('qmEmployeeId').value = e.id;
            // Manager/Training Manager requests are submitted under the logged-in account.
            // Admin/HR/Super Admin must use the destination Manager selected in this modal,
            // not the employee's source Manager.
            document.getElementById('qmRequestManager').value =
                (quickMoveData.role === 'manager' || quickMoveData.role === 'training_manager')
                    ? quickMoveData.userId : '';
            document.getElementById('qmSourceManager').value = e.manager_id;
            document.getElementById('qmSourceTl').value = e.source_tl_id; document.getElementById('qmSourceProcess').value = e.source_process_id;
            document.getElementById('qmResourceRole').value = e.employee_role;
            document.getElementById('qmEmployeeName').textContent = e.emp_code + ' - ' + e.name;
            document.getElementById('qmEmployeeCurrent').textContent = [e.manager_name, e.tl_name, e.process_name, e.employee_role, e.status].filter(Boolean).join(' / ');
            document.getElementById('quickMoveMessage').innerHTML = '';
            const reason = document.getElementById('qmReason');
            function toggle() {
                const r = reason.value, down = ['Downsize', 'Suspension'].includes(r), moveToTraining = r === 'Move to Training', replacement = ['Replacement', 'Bench'].includes(r);
                const managerSelectRequired = quickMoveData.role !== 'manager';
                const trainingRemark = document.getElementById('qmMovementRemark');
                const trainingRemarkWrap = document.querySelector('.qm-training-remark');
                trainingRemarkWrap.style.display = moveToTraining ? 'block' : 'none';
                trainingRemark.required = moveToTraining;
                if (!moveToTraining) trainingRemark.value = '';
                document.querySelectorAll('.qm-dest-operational').forEach(x => x.style.display = (!down && !managerSelectRequired ? 'block' : 'none'));
                // For Downsize/Suspension, the destination depends on the employee's source team:
                // operational employee -> Training Manager; Training Manager employee -> operational Manager.
                document.querySelectorAll('.qm-dest-training').forEach(x => x.style.display = ((down && !e.training_source) || (moveToTraining && !e.training_source) ? 'block' : 'none'));
                document.querySelectorAll('.qm-dest-manager').forEach(x => x.style.display = (!moveToTraining && ((!down && managerSelectRequired) || (down && e.training_source)) ? 'block' : 'none'));
                // Bench and Replacement both require allocation details.
                document.querySelectorAll('.qm-replacement-extra').forEach(x => x.style.display = replacement ? 'block' : 'none');
                const allocationHeading = document.querySelector('#quickMoveModal .qm-replacement-extra h6');
                if (allocationHeading) {
                    allocationHeading.textContent = r === 'Bench' ? 'Bench Allocation Details' : 'Replacement Allocation Details';
                }
                const useDestinationManager = !moveToTraining && ((!down && managerSelectRequired) || (down && e.training_source));
                const useRequesterTl = !down && !moveToTraining && !managerSelectRequired;

                // Only controls in the visible destination branch may be required/enabled.
                // Hidden required controls otherwise block the browser before AJAX is called.
                document.getElementById('qmTargetTl').required = useRequesterTl;
                document.getElementById('qmTargetProcess').required = useRequesterTl;
                document.getElementById('qmDestinationManager').required = useDestinationManager;
                document.getElementById('qmDestinationTl').required = useDestinationManager;
                document.getElementById('qmDestinationProcess').required = useDestinationManager;
                document.getElementById('qmTrainingManager').required = (down || moveToTraining) && !e.training_source;
                document.getElementById('qmTrainingTl').required = (down || moveToTraining) && !e.training_source;

                // Disable hidden duplicate destination controls so FormData sends one target_tl_id/process_id.
                document.getElementById('qmTargetTl').disabled = !useRequesterTl;
                document.getElementById('qmTargetProcess').disabled = !useRequesterTl;
                document.getElementById('qmTrainingManager').disabled = !((down || moveToTraining) && !e.training_source);
                document.getElementById('qmTrainingTl').disabled = !((down || moveToTraining) && !e.training_source);
                document.getElementById('qmDestinationManager').disabled = !useDestinationManager;
                document.getElementById('qmDestinationTl').disabled = !useDestinationManager;
                document.getElementById('qmDestinationProcess').disabled = !useDestinationManager;
            }
            // Replacement / Bench destination belongs to the logged-in/requesting Manager,
            // not the employee's source Manager. Show only that requester's TLs.
            const targetTl = document.getElementById('qmTargetTl');
            const targetProcess = document.getElementById('qmTargetProcess');
            const destinationTl = document.getElementById('qmDestinationTl');
            const destinationProcess = document.getElementById('qmDestinationProcess');
            const destinationManagerId = quickMoveData.role === 'manager' ? quickMoveData.userId : 0;
            const requesterTls = destinationManagerId
                ? quickMoveData.tls.filter(t => Number(t.manager_id) === Number(destinationManagerId))
                : [];
            qmSet(targetTl, requesterTls, 'TL');
            document.getElementById('qmDestinationManager').value = '';
            document.getElementById('qmDestinationTl').innerHTML = '<option value="">Select TL</option>';
            document.getElementById('qmDestinationProcess').innerHTML = '<option value="">Select Process</option>';

            // Keep the employee's current TL only if it also belongs to the requester.
            const matchingCurrentTl = requesterTls.find(t => Number(t.id) === Number(e.source_tl_id));
            if (matchingCurrentTl) {
                targetTl.value = String(matchingCurrentTl.id);
                qmFillProcesses(matchingCurrentTl.id, 'qmTargetProcess');
                const matchingProcess = quickMoveData.processes.find(p =>
                    Number(p.tl_id) === Number(matchingCurrentTl.id) &&
                    Number(p.id) === Number(e.source_process_id)
                );
                if (matchingProcess) targetProcess.value = String(matchingProcess.id);
            } else {
                targetProcess.innerHTML = '<option value="">Select Process</option>';
            }

            // Training Manager's own Downsize / Suspension destination is operational;
            // keep the destination manager/TL/process selectable, without source values.
            destinationTl.innerHTML = '<option value="">Select TL</option>';
            destinationProcess.innerHTML = '<option value="">Select Process</option>';

            reason.onchange = toggle; toggle();
            if (window.bootstrap && bootstrap.Modal) bootstrap.Modal.getOrCreateInstance(document.getElementById('quickMoveModal')).show();
            else { alert('Move popup could not open: Bootstrap JavaScript is not loaded.'); }
        });
    });
    const qmSet = (el, items, label) => { el.innerHTML = '<option value="">Select ' + label + '</option>'; items.forEach(x => el.add(new Option(x[label === 'Process' ? 'process_name' : 'tl_name'], x.id))); };
    function qmFillProcesses(tlId, selectId) { qmSet(document.getElementById(selectId), quickMoveData.processes.filter(p => Number(p.tl_id) === Number(tlId)), 'Process'); }
    document.getElementById('qmTargetTl').addEventListener('change', e => qmFillProcesses(e.target.value, 'qmTargetProcess'));
    document.getElementById('qmDestinationManager').addEventListener('change', e => {
        qmSet(document.getElementById('qmDestinationTl'), quickMoveData.tls.filter(t => Number(t.manager_id) === Number(e.target.value)), 'TL');
        // Keep the hidden requester context aligned with the selected destination manager.
        if (quickMoveData.role !== 'manager' && quickMoveData.role !== 'training_manager') {
            document.getElementById('qmRequestManager').value = e.target.value || '';
        }
    });
    document.getElementById('qmDestinationTl').addEventListener('change', e => qmFillProcesses(e.target.value, 'qmDestinationProcess'));
    document.getElementById('qmTrainingManager').addEventListener('change', e => qmSet(document.getElementById('qmTrainingTl'), quickMoveData.tls.filter(t => Number(t.manager_id) === Number(e.target.value)), 'Training TL'));
    document.getElementById('qmFloor').addEventListener('change', e => { const block = document.getElementById('qmBlock');[...block.options].forEach(o => { if (o.value) o.hidden = o.dataset.floor !== e.target.value; }); block.value = ''; });
    document.getElementById('quickMoveForm').addEventListener('submit', async e => {
        e.preventDefault(); const form = e.currentTarget, btn = document.getElementById('quickMoveSubmit'), msg = document.getElementById('quickMoveMessage');
        // Last-second synchronization prevents a stale/blank request_manager_id from
        // being sent when Admin/HR changes the destination Manager before submission.
        if (quickMoveData.role !== 'manager' && quickMoveData.role !== 'training_manager') {
            const selectedDestinationManager = document.getElementById('qmDestinationManager').value;
            if (selectedDestinationManager) {
                document.getElementById('qmRequestManager').value = selectedDestinationManager;
            }
        }
        btn.disabled = true; msg.innerHTML = '<div class="alert alert-info">Submitting request...</div>';
        try {
            const response = await fetch('movement.php?quick=1', { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const responseText = await response.text();
            let data;
            try { data = JSON.parse(responseText); }
            catch (_) { throw new Error('Server did not return JSON (HTTP ' + response.status + '). Check movement.php for a PHP error or incorrect response.'); }
            if (!response.ok || !data.ok) throw new Error(data.message || ('Request could not be submitted (HTTP ' + response.status + ').'));
            msg.innerHTML = '<div class="alert alert-success">' + data.message + '</div>'; btn.textContent = 'Submitted';
            setTimeout(() => { if (window.bootstrap) bootstrap.Modal.getOrCreateInstance(document.getElementById('quickMoveModal')).hide(); }, 1400);
        } catch (err) { msg.innerHTML = '<div class="alert alert-danger"></div>'; msg.firstChild.textContent = err.message; }
        finally { btn.disabled = false; }
    });

</script>
<?php layout_footer(); ?>