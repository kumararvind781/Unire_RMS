<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();


$user = current_user();

// Ensure the approved role breakdown columns exist before dashboard summaries use them.
$dashboardTargetColumns = [
    'approved_maker' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_checker' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_tl' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_mr' => 'INT UNSIGNED NOT NULL DEFAULT 0',
];
foreach ($dashboardTargetColumns as $column => $definition) {
    $columnCheck = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'manager_process_resource_targets'
          AND COLUMN_NAME = ?
    ");
    $columnCheck->execute([$column]);
    if (!(int)$columnCheck->fetchColumn()) {
        $pdo->exec("ALTER TABLE manager_process_resource_targets ADD COLUMN `{$column}` {$definition}");
    }
}


/*
 * Dashboard rules:
 * - Normal Manager: Working + Billable = Billable; Bench = Non-Billable.
 * - Training Manager: all active employees are Non-Billable.
 * - Manager owns all TLs assigned through tl_master.manager_id.
 * - Each TL can be linked to multiple Processes; each Process can be linked to multiple TLs.
 * - Process counts are Manager + Process counts from employee records, counted once per employee.
 * - Bench targets are approved separately for each normal Manager.
 */
$activeWhere = app_active_employee_sql('e');
$activeEmpWhere = app_active_employee_sql('emp');
$billableWhere = app_billable_employee_sql('e', 'u');
$nonBillableWhere = app_non_billable_employee_sql('e', 'u');
$managementResourceWhere = app_management_resource_sql('e', 'u');
$effectiveBillingSql = app_effective_billing_type_sql('e', 'u');

$roleNorm = "LOWER(TRIM(COALESCE(e.employee_role,'')))";
$designationNorm = "LOWER(TRIM(COALESCE(e.designation,'')))";
$tlRoleCondition = "($roleNorm IN ('tl','team lead','team leader','handler') OR $designationNorm IN ('tl','team lead','team leader','handler'))";
$checkerRoleCondition = "(NOT ($tlRoleCondition) AND ($roleNorm IN ('checker','executive') OR $designationNorm IN ('checker','executive')))";
$makerRoleCondition = "(NOT ($tlRoleCondition) AND NOT ($checkerRoleCondition) AND $roleNorm='maker')";


$total = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE $activeWhere")->fetchColumn();

$billable = (int)$pdo->query("
    SELECT COUNT(*) FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    WHERE $activeWhere
      AND $billableWhere
")->fetchColumn();

$nonBillable = (int)$pdo->query("
    SELECT COUNT(*) FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    WHERE $activeWhere
      AND $nonBillableWhere
")->fetchColumn();

$resigned = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE e.status='Resigned'")->fetchColumn();
$left = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE e.status='Left'")->fetchColumn();
$managementResource = (int)$pdo->query("SELECT COUNT(*) FROM employees e LEFT JOIN users u ON u.id=e.manager_id WHERE $activeWhere AND $managementResourceWhere")->fetchColumn();

$managerSql = "
    SELECT u.id,u.name,u.role,
        COUNT(CASE WHEN e.id IS NOT NULL AND $activeWhere THEN e.id END) AS total,
        COUNT(CASE WHEN u.role='manager' AND $activeWhere AND $billableWhere THEN e.id END) AS billable,
        COUNT(CASE WHEN $activeWhere AND $nonBillableWhere THEN e.id END) AS non_billable,
        COUNT(CASE WHEN $activeWhere AND $managementResourceWhere THEN e.id END) AS management_resource,
        COUNT(CASE WHEN u.role='manager' AND $activeWhere AND $nonBillableWhere AND NOT ($managementResourceWhere) THEN e.id END) AS actual_bench,
        COALESCE(bt.bench_percentage,0) AS bench_percentage,
        COALESCE(apt.approved_total,0) AS approved_total
    FROM users u
    LEFT JOIN employees e ON e.manager_id=u.id
    LEFT JOIN manager_bench_targets bt ON bt.manager_id=u.id
    LEFT JOIN (
        SELECT manager_id, SUM(approved_maker + approved_checker + approved_tl) AS approved_total
        FROM manager_process_resource_targets
        GROUP BY manager_id
    ) apt ON apt.manager_id=u.id
    WHERE u.role IN ('manager','training_manager') AND u.is_active=1
    GROUP BY u.id,u.name,u.role,bt.bench_percentage,apt.approved_total
    ORDER BY CASE WHEN u.role='manager' THEN 0 ELSE 1 END,u.name
";
$managerParams = [];
if (user_is_manager_scoped()) {
    $managerSql = str_replace(
        "WHERE u.role IN ('manager','training_manager') AND u.is_active=1",
        "WHERE u.role IN ('manager','training_manager') AND u.is_active=1 AND u.id=?",
        $managerSql
    );
    $managerParams[] = (int)$user['id'];
}
$managerStmt = $pdo->prepare($managerSql);
$managerStmt->execute($managerParams);
$managers = $managerStmt->fetchAll(PDO::FETCH_ASSOC);

// Match process_management.php: Approved Bench is based on approved Maker + Checker + TL.
// Management Resources (MR) are excluded; use CEIL for fractional headcount.
foreach ($managers as &$managerRow) {
    $managerRow['bench_target'] = (int)ceil(
        (int)$managerRow['approved_total'] * (float)$managerRow['bench_percentage'] / 100
    );
}
unset($managerRow);

$trainingSql = "
    SELECT e.id,e.emp_code,e.name,e.status,e.employee_role,e.process_name,e.tl_name,
           {$effectiveBillingSql} AS billing_type,u.name AS manager_name
    FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    WHERE $activeWhere
      AND (
           LOWER(TRIM(COALESCE(e.status,'')))='training'
           OR LOWER(TRIM(COALESCE(e.process_name,'')))='training'
           OR LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('trainee','training')
           OR u.role='training_manager'
      )";
$trainingParams = [];
if (user_is_training_manager_only()) {
    $trainingSql .= " AND e.manager_id=?";
    $trainingParams[] = (int)$user['id'];
} elseif (!user_has_any_role(['hr','admin','super_admin','approver'])) {
    $trainingSql .= " AND 1=0";
}
$trainingSql .= " ORDER BY manager_name,e.tl_name,e.name";
$trainingStmt = $pdo->prepare($trainingSql);
$trainingStmt->execute($trainingParams);
$trainingMembers = $trainingStmt->fetchAll(PDO::FETCH_ASSOC);

$processSql = "
    SELECT
        p.id,
        p.process_name,
        p.process_code,
        u.id AS manager_id,
        u.name AS manager_name,
        COALESCE(NULLIF(GROUP_CONCAT(DISTINCT tl.tl_name ORDER BY tl.tl_name SEPARATOR ', '),''),'Direct Manager') AS tl_name,
        COALESCE(target.billable_target,0) AS expected_billable,
        COALESCE(target.approved_maker,0) AS expected_maker,
        COALESCE(target.approved_checker,0) AS expected_checker,
        COALESCE(target.approved_tl,0) AS expected_tl,
        COALESCE(target.approved_mr,0) AS expected_mr,
        CASE WHEN target.manager_id IS NULL THEN 0 ELSE 1 END AS target_configured,
        COUNT(DISTINCT CASE WHEN $billableWhere THEN e.id END) AS actual_billable,
        COUNT(DISTINCT CASE WHEN $nonBillableWhere THEN e.id END) AS actual_non_billable,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $makerRoleCondition THEN e.id END) AS actual_maker,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $checkerRoleCondition THEN e.id END) AS actual_checker,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $tlRoleCondition THEN e.id END) AS actual_tl,
        COUNT(DISTINCT CASE WHEN $managementResourceWhere THEN e.id END) AS actual_management_resource
    FROM users u
    INNER JOIN (
        SELECT DISTINCT tm.manager_id, mapping.process_id
        FROM tl_master tm
        INNER JOIN tl_process_mapping mapping ON mapping.tl_id=tm.id
        WHERE tm.is_active=1 AND tm.manager_id IS NOT NULL
        UNION
        SELECT DISTINCT emp.manager_id, pm_scope.id AS process_id
        FROM employees emp
        INNER JOIN process_master pm_scope
            ON ((COALESCE(emp.process_code,'')<>'' AND TRIM(emp.process_code)=TRIM(pm_scope.process_code))
                OR (COALESCE(emp.process_code,'')='' AND LOWER(TRIM(COALESCE(emp.process_name,'')))=LOWER(TRIM(pm_scope.process_name))))
        WHERE emp.manager_id IS NOT NULL
          AND $activeEmpWhere
    ) scope ON scope.manager_id=u.id
    INNER JOIN process_master p ON p.id=scope.process_id AND p.is_active=1
    LEFT JOIN (
        SELECT DISTINCT tm.manager_id, mapping.process_id, tm.tl_name
        FROM tl_master tm
        INNER JOIN tl_process_mapping mapping ON mapping.tl_id=tm.id
        WHERE tm.is_active=1 AND tm.manager_id IS NOT NULL
    ) tl ON tl.manager_id=u.id AND tl.process_id=p.id
    LEFT JOIN manager_process_resource_targets target
        ON target.manager_id=u.id AND target.process_id=p.id
    LEFT JOIN employees e
        ON e.manager_id=u.id
       AND ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
            OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
       AND $activeWhere
    WHERE u.role IN ('manager','training_manager') AND u.is_active=1
";
$processParams = [];
if (user_is_manager_scoped()) {
    $processSql .= " AND u.id=?";
    $processParams[] = (int)$user['id'];
}
$processSql .= "
    GROUP BY p.id,p.process_name,p.process_code,u.id,u.name,target.manager_id,target.billable_target,
        target.approved_maker,target.approved_checker,target.approved_tl,target.approved_mr
    ORDER BY p.process_name,u.name
";
$processStmt = $pdo->prepare($processSql);
$processStmt->execute($processParams);
$processRows = $processStmt->fetchAll(PDO::FETCH_ASSOC);

/* Manager + Process comparison: Manager sees own mismatch only;
   Admin / HR / Approver / Super Admin see all Managers. */
$mpSql = "
    SELECT u.id AS manager_id,u.name AS manager_name,p.id AS process_id,p.process_name,
           COALESCE(target.billable_target,0) AS expected_billable,
           COALESCE(target.approved_maker,0) AS expected_maker,
           COALESCE(target.approved_checker,0) AS expected_checker,
           COALESCE(target.approved_tl,0) AS expected_tl,
           COALESCE(target.approved_mr,0) AS expected_mr,
           CASE WHEN target.manager_id IS NULL THEN 0 ELSE 1 END AS target_configured,
           COUNT(DISTINCT CASE WHEN $billableWhere THEN e.id END) AS actual_billable,
           COUNT(DISTINCT CASE WHEN $billableWhere AND $makerRoleCondition THEN e.id END) AS actual_maker,
           COUNT(DISTINCT CASE WHEN $billableWhere AND $checkerRoleCondition THEN e.id END) AS actual_checker,
           COUNT(DISTINCT CASE WHEN $billableWhere AND $tlRoleCondition THEN e.id END) AS actual_tl,
           COUNT(DISTINCT CASE WHEN $managementResourceWhere THEN e.id END) AS actual_mr
    FROM users u
    INNER JOIN (
        SELECT DISTINCT tm.manager_id, mapping.process_id
        FROM tl_master tm
        INNER JOIN tl_process_mapping mapping ON mapping.tl_id=tm.id
        WHERE tm.is_active=1 AND tm.manager_id IS NOT NULL
        UNION
        SELECT DISTINCT emp.manager_id, pm_scope.id AS process_id
        FROM employees emp
        INNER JOIN process_master pm_scope
            ON ((COALESCE(emp.process_code,'')<>'' AND TRIM(emp.process_code)=TRIM(pm_scope.process_code))
                OR (COALESCE(emp.process_code,'')='' AND LOWER(TRIM(COALESCE(emp.process_name,'')))=LOWER(TRIM(pm_scope.process_name))))
        WHERE emp.manager_id IS NOT NULL
          AND $activeEmpWhere
    ) scope ON scope.manager_id=u.id
    INNER JOIN process_master p ON p.id=scope.process_id AND p.is_active=1
    LEFT JOIN manager_process_resource_targets target
        ON target.manager_id=u.id AND target.process_id=p.id
    LEFT JOIN employees e
       ON e.manager_id=u.id
       AND ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
            OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
       AND $activeWhere
    WHERE u.role='manager' AND u.is_active=1
";
$mpParams=[];
if (user_is_manager_only()) {
    $mpSql .= " AND u.id=?";
    $mpParams[]=(int)$user['id'];
}
$mpSql .= " GROUP BY u.id,u.name,p.id,p.process_name,target.manager_id,target.billable_target,
    target.approved_maker,target.approved_checker,target.approved_tl,target.approved_mr ORDER BY u.name,p.process_name";
$mpStmt=$pdo->prepare($mpSql);
$mpStmt->execute($mpParams);
$managerProcessRows=$mpStmt->fetchAll(PDO::FETCH_ASSOC);

$processMismatches=[];
foreach ($managerProcessRows as $p) {
    $totalActual=(int)$p['actual_billable']+(int)$p['actual_mr'];
    $totalDelta=$totalActual-(int)$p['expected_billable'];
    $makerDelta=(int)$p['actual_maker']-(int)$p['expected_maker'];
    $checkerDelta=(int)$p['actual_checker']-(int)$p['expected_checker'];
    $tlDelta=(int)$p['actual_tl']-(int)$p['expected_tl'];
    $mrDelta=(int)$p['actual_mr']-(int)$p['expected_mr'];
    $breakdownMismatch=($makerDelta!==0 || $checkerDelta!==0 || $tlDelta!==0 || $mrDelta!==0);

    if ((int)$p['target_configured'] === 1 && ($totalDelta!==0 || $breakdownMismatch)) {
        $details=[];
        foreach (['Maker'=>$makerDelta,'Checker / Executive'=>$checkerDelta,'TL'=>$tlDelta,'MR'=>$mrDelta] as $label=>$difference) {
            if ($difference!==0) $details[]=$label.' '.($difference>0?'+':'').$difference;
        }
        $processMismatches[]=[
            'label'=>$p['manager_name'].' — '.$p['process_name'],
            'expected'=>(int)$p['expected_billable'],
            'actual'=>$totalActual,
            'delta'=>$totalDelta,
            'breakdown_issue'=>implode(' | ',$details),
            'expected_breakdown'=>sprintf('%dM + %dC + %dTL + %dMR',(int)$p['expected_maker'],(int)$p['expected_checker'],(int)$p['expected_tl'],(int)$p['expected_mr']),
            'actual_breakdown'=>sprintf('%dM + %dC + %dTL + %dMR',(int)$p['actual_maker'],(int)$p['actual_checker'],(int)$p['actual_tl'],(int)$p['actual_mr']),
            'type'=>'Process'
        ];
    }
}

$managerMismatches=[];
foreach ($managers as $m) {
    if ($m['role']==='manager' &&
        (!user_is_manager_only() || (int)$m['id']===(int)$user['id']) &&
        (int)$m['actual_bench'] !== (int)$m['bench_target']) {
        $managerMismatches[]=[
            'label'=>$m['name'],
            'expected'=>(int)$m['bench_target'],
            'actual'=>(int)$m['actual_bench'],
            'delta'=>(int)$m['actual_bench']-(int)$m['bench_target'],
            'type'=>'Manager Bench'
        ];
    }
}

$allMismatches=array_merge($managerMismatches,$processMismatches);

/* Future scheduled process resource changes for the Dashboard.
   Show only pending schedules whose effective date is strictly after today.
   Once the effective date arrives, the plan is no longer an upcoming item;
   its application and audit trail remain managed by Process Management. */
$dashboardResourceSchedules = [];
$scheduleTableCheck = $pdo->query("\n    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES\n    WHERE TABLE_SCHEMA = DATABASE()\n      AND TABLE_NAME = 'manager_process_resource_schedules'\n");
$hasResourceScheduleTable = (int)$scheduleTableCheck->fetchColumn() > 0;
if ($hasResourceScheduleTable) {
    $scheduleWhere = "s.status = 'pending'\n        AND s.effective_from > CURDATE()";
    $scheduleParams = [];
    if (user_is_manager_scoped()) {
        $scheduleWhere .= " AND s.manager_id = ?";
        $scheduleParams[] = (int)$user['id'];
    }
    $scheduleStmt = $pdo->prepare("\n        SELECT s.id, s.previous_counts_json, s.planned_counts_json,\n               s.effective_from, s.effective_until, s.status, s.remarks,\n               u.name AS manager_name, p.process_name, p.process_code\n        FROM manager_process_resource_schedules s\n        LEFT JOIN users u ON u.id = s.manager_id\n        LEFT JOIN process_master p ON p.id = s.process_id\n        WHERE {$scheduleWhere}\n        ORDER BY s.effective_from ASC, u.name, p.process_name\n    ");
    $scheduleStmt->execute($scheduleParams);
    $dashboardResourceSchedules = $scheduleStmt->fetchAll(PDO::FETCH_ASSOC);
}
$dashboardResourceDeltas = static function (array $before, array $after): array {
    $labels = ['maker'=>'Maker', 'checker'=>'Checker / Executive', 'tl'=>'TL', 'mr'=>'MR'];
    $items = [];
    foreach ($labels as $key => $label) {
        $delta = (int)($after[$key] ?? 0) - (int)($before[$key] ?? 0);
        if ($delta !== 0) $items[] = ['label'=>$label, 'delta'=>$delta];
    }
    return $items;
};

$maxManager = 1;
foreach ($managers as $m) $maxManager = max($maxManager, (int)$m['billable'] + (int)$m['non_billable']);
$maxProcess = 1;
foreach ($processRows as $p) $maxProcess = max($maxProcess, (int)$p['actual_billable'] + (int)($p['actual_management_resource'] ?? 0) + (int)$p['actual_non_billable']);

layout_header('Dashboard');

require __DIR__ . '/includes/hr_process_change_notification.php';
?>
<div class="row g-3 mb-4">
    <?php
    $dashboardCards = [
        'Total Active Employees'=>$total,
        'Billable'=>$billable,
        'Non-Billable'=>$nonBillable,
        'Management Resource'=>$managementResource,
        'Resource Mismatches'=>count($allMismatches)
    ];
    if (user_has_any_role(['hr','admin','super_admin','training_manager'])) {
        $dashboardCards['Training'] = count($trainingMembers);
        $dashboardCards['Resigned'] = $resigned;
        $dashboardCards['Left'] = $left;
    }
    foreach ($dashboardCards as $k=>$v): ?>
        <div class="col-md-4 col-xl-2"><div class="card p-3"><div class="muted"><?= e($k) ?></div><div class="stat"><?= number_format((int)$v) ?></div></div></div>
    <?php endforeach; ?>
</div>

<div class="content-card mb-4 border border-danger">
    <details>
        <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
            <span>
                <strong class="h5 text-danger mb-0">Resource Count Mismatch — Action Required</strong>
                <small class="text-muted d-block">Expand to review approved vs actual resource counts.</small>
            </span>
            <span class="badge <?= $allMismatches ? 'bg-danger' : 'bg-success' ?>">
                <?= count($allMismatches) ?> Mismatches
            </span>
        </summary>
        <div class="mt-3">
            <p class="small text-muted mb-2">Billable target is compared Manager-wise and Process-wise. Non-Billable process usage is recorded separately without a fixed process target.</p>
            <?php if ($allMismatches): ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Type</th><th>Process / Manager</th><th>Approved</th><th>Actual</th><th>Difference</th></tr></thead>
                        <tbody>
                        <?php foreach ($allMismatches as $x): ?>
                            <tr class="<?= $x['type']==='Manager Bench' ? 'mismatch-bench-row' : 'mismatch-process-row' ?>">
                                <td><?= e($x['type']) ?></td>
                                <td><strong><?= e($x['label']) ?></strong></td>
                                <td class="mismatch-count-cell"><strong><?= (int)$x['expected'] ?></strong><?php if (!empty($x['expected_breakdown'])): ?><small class="mismatch-detail">(<?= e($x['expected_breakdown']) ?>)</small><?php endif; ?></td>
                                <td class="mismatch-count-cell"><strong><?= (int)$x['actual'] ?></strong><?php if (!empty($x['actual_breakdown'])): ?><small class="mismatch-detail">(<?= e($x['actual_breakdown']) ?>)</small><?php endif; ?></td>
                                <td class="<?= ($x['delta'] ?? 0) > 0 ? 'text-danger' : 'text-warning' ?>">
                                    <?= ($x['delta'] ?? 0) > 0 ? '+' : '' ?><?= (int)($x['delta'] ?? 0) ?>
                                    <?= ($x['delta'] ?? 0) > 0 ? '(Excess)' : (($x['delta'] ?? 0) < 0 ? '(Short)' : '') ?>
                                    <?php if (!empty($x['breakdown_issue'])): ?><small class="d-block text-danger"><?= e($x['breakdown_issue']) ?></small><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="alert alert-success mb-0">All configured Manager / Process Billable and Manager Bench counts are matching.</div>
            <?php endif; ?>
        </div>
    </details>
</div>

<div class="content-card mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="mb-0">Upcoming / Current Process Resource Changes</h5>
            <small class="text-muted">See which Manager / Process resource counts will increase or decrease, and whether the change is temporary or permanent.</small>
        </div>
        <span class="badge bg-primary"><?= number_format(count($dashboardResourceSchedules)) ?> Changes</span>
    </div>
    <?php if (!$hasResourceScheduleTable): ?>
        <div class="alert alert-light mb-0">No resource schedule is available yet. Open Process Management once to initialize scheduling.</div>
    <?php elseif (!$dashboardResourceSchedules): ?>
        <div class="alert alert-light mb-0">No upcoming or active process resource changes.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead><tr>
                    <th>Manager</th><th>Process</th><th>Change</th><th>Type</th>
                    <th>New Counts (M / C / TL / MR)</th><th>Effective From</th><th>Effective Until</th><th>Status</th>
                </tr></thead>
                <tbody>
                <?php foreach ($dashboardResourceSchedules as $schedule):
                    $beforeCounts = json_decode((string)($schedule['previous_counts_json'] ?? ''), true);
                    $afterCounts = json_decode((string)($schedule['planned_counts_json'] ?? ''), true);
                    if (!is_array($beforeCounts)) $beforeCounts = [];
                    if (!is_array($afterCounts)) $afterCounts = [];
                    $deltas = $dashboardResourceDeltas($beforeCounts, $afterCounts);
                    $isTemporary = !empty($schedule['effective_until']);
                    $isUpcoming = (string)$schedule['status'] === 'pending';
                ?>
                    <tr>
                        <td><?= e($schedule['manager_name'] ?? '—') ?></td>
                        <td><?= e($schedule['process_name'] ?? '—') ?><?php if (!empty($schedule['process_code'])): ?><br><small class="text-muted"><?= e($schedule['process_code']) ?></small><?php endif; ?></td>
                        <td>
                            <?php if (!$deltas): ?><span class="text-muted">No count change</span>
                            <?php else: foreach ($deltas as $delta): ?>
                                <span class="badge <?= $delta['delta'] > 0 ? 'bg-success' : 'bg-warning text-dark' ?> me-1 mb-1"><?= e($delta['label']) ?> <?= $delta['delta'] > 0 ? '+' : '' ?><?= (int)$delta['delta'] ?></span>
                            <?php endforeach; endif; ?>
                        </td>
                        <td><span class="badge <?= $isTemporary ? 'bg-info text-dark' : 'bg-secondary' ?>"><?= $isTemporary ? 'Temporary' : 'Permanent' ?></span></td>
                        <td class="text-nowrap"><?= (int)($afterCounts['maker'] ?? 0) ?> / <?= (int)($afterCounts['checker'] ?? 0) ?> / <?= (int)($afterCounts['tl'] ?? 0) ?> / <?= (int)($afterCounts['mr'] ?? 0) ?></td>
                        <td class="text-nowrap"><?= e($schedule['effective_from']) ?></td>
                        <td class="text-nowrap"><?= $isTemporary ? e($schedule['effective_until']) : '—' ?></td>
                        <td><span class="badge <?= $isUpcoming ? 'bg-primary' : 'bg-success' ?>"><?= $isUpcoming ? 'Upcoming' : 'Active' ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="content-card mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0">Manager-wise Headcount</h5>
        <a class="btn btn-sm btn-outline-primary" href="employees.php">View All Employees</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle table-sortable">
            <thead><tr><th>Manager / Training Manager</th><th>Employees</th><th>Billable</th><th>Non-Billable</th><th>Management Resource</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($managers as $m): ?>
                <tr>
                    <td><?= e($m['name']) ?> <small class="text-muted">(<?= e(ucwords(str_replace('_',' ',$m['role']))) ?>)</small></td>
                    <td><?= number_format((int)$m['total']) ?></td>
                    <td><?= number_format((int)$m['billable']) ?></td>
                    <td><?= number_format((int)$m['non_billable']) ?></td>
                    <td><?= number_format((int)$m['management_resource']) ?></td>
                    <td><a href="employees.php?manager_id=<?= (int)$m['id'] ?>">View team</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<style>
.mismatch-bench-row>td{background-color:#fff7df!important}
.mismatch-process-row>td{background-color:#f2f6ff!important}
.mismatch-bench-row td,.mismatch-process-row td{font-weight:700}
.mismatch-count-cell{white-space:nowrap}.mismatch-detail{display:inline;font-size:11px;font-weight:600;color:#687080;margin-left:5px;white-space:nowrap}
.manager-pie-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:18px}
.manager-pie-card{border:1px solid #ece7ef;border-radius:14px;background:#fff;padding:18px 14px}
.manager-pie{width:154px;height:154px;margin:14px auto;border-radius:50%;position:relative;background:conic-gradient(#19a974 0deg var(--billable-angle),#f4b400 var(--billable-angle) 360deg);box-shadow:0 3px 12px rgba(20,20,40,.08)}
.manager-pie:after{content:"";position:absolute;inset:38px;background:#fff;border-radius:50%}
.manager-pie-center{position:absolute;inset:0;z-index:1;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;line-height:1.2}
.manager-pie-center strong{font-size:23px;color:#20243a}
.manager-pie-center small{font-size:11px;color:#687080}
.manager-pie-legend{display:flex;justify-content:center;flex-wrap:wrap;gap:12px;font-size:12px}
.manager-pie-dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:5px}
</style>
<div class="content-card mb-4">
    <h5 class="section-heading">Manager-wise Resource Chart</h5>
    <p class="small text-muted mb-3">Billable vs Non-Billable employee distribution.</p>
    <div class="manager-pie-grid">
        <?php foreach ($managers as $m):
            $b=(int)$m['billable'];
            $nb=(int)$m['non_billable'];
            $sum=$b+$nb;
            $billableAngle=$sum>0 ? round(($b/$sum)*360,2) : 0;
            $billablePct=$sum>0 ? round(($b/$sum)*100) : 0;
            $nonBillablePct=$sum>0 ? 100-$billablePct : 0;
        ?>
        <div class="manager-pie-card">
            <strong class="d-block text-center"><?= e($m['name']) ?></strong>
            <div class="manager-pie" style="--billable-angle:<?= $billableAngle ?>deg">
                <div class="manager-pie-center"><strong><?= $sum ?></strong><small>Total Employees</small></div>
            </div>
            <div class="manager-pie-legend">
                <span><i class="manager-pie-dot" style="background:#19a974"></i>Billable: <?= $b ?> (<?= $billablePct ?>%)</span>
                <span><i class="manager-pie-dot" style="background:#f4b400"></i>Non-Billable: <?= $nb ?> (<?= $nonBillablePct ?>%)</span>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (!$managers): ?><div class="text-muted">No team data available.</div><?php endif; ?>
    </div>
</div>

<div class="content-card mb-4">
    <details>
        <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
            <span><strong class="h5 mb-0">Process-wise Resource Chart & Approved Count</strong><small class="text-muted d-block">Click to view approved and actual process-wise resource counts.</small></span>
            <span class="badge bg-info text-dark"><?= count($processRows) ?> Processes</span>
        </summary>
        <div class="mt-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div class="small text-muted">Search by Manager name, Process name or Process code.</div>
        <div style="min-width:260px;max-width:420px;width:100%">
            <input type="search" id="processDashboardSearch" class="form-control form-control-sm"
                   placeholder="Search Manager / Process..." autocomplete="off">
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle table-sortable" id="processDashboardTable">
            <thead><tr><th>Manager</th><th>Process</th><th>TL Name</th><th>Approved Total</th><th>Actual Total</th><th>Actual Non-Billable</th><th>Match</th></tr></thead>
            <tbody>
            <?php foreach ($processRows as $p): ?>
                <?php
                    $pb=(int)$p['actual_billable'];
                    $pmr=(int)($p['actual_management_resource'] ?? 0);
                    $actualTotal=$pb+$pmr;
                    $pnb=(int)$p['actual_non_billable'];
                    $pbw=round(($actualTotal/$maxProcess)*100,2); $pnbw=round(($pnb/$maxProcess)*100,2);
                    $approvedBreakdown=sprintf('%dM + %dC + %dTL + %dMR',(int)$p['expected_maker'],(int)$p['expected_checker'],(int)$p['expected_tl'],(int)$p['expected_mr']);
                    $actualBreakdown=sprintf('%dM + %dC + %dTL + %dMR',(int)$p['actual_maker'],(int)$p['actual_checker'],(int)$p['actual_tl'],$pmr);
                    $match=(
                        (int)$p['target_configured'] > 0
                        && $actualTotal===(int)$p['expected_billable']
                        && (int)$p['actual_maker']===(int)$p['expected_maker']
                        && (int)$p['actual_checker']===(int)$p['expected_checker']
                        && (int)$p['actual_tl']===(int)$p['expected_tl']
                        && $pmr===(int)$p['expected_mr']
                    );
                ?>
                <tr class="process-dashboard-data-row"
                    data-process-search="<?= e(mb_strtolower(($p['manager_name'] ?? '').' '.$p['process_name'].' '.$p['process_code'])) ?>">
                    <td><?= e($p['manager_name'] ?? '—') ?></td>
                    <td><strong><?= e($p['process_name']) ?></strong><br><small class="text-muted"><?= e($p['process_code']) ?></small></td>
                    <td><?= e($p['tl_name']) ?></td>
                    <td>
                        <?php if ((int)$p['target_configured'] > 0): ?>
                            <strong><?= (int)$p['expected_billable'] ?></strong><br><small class="text-muted">(<?= e($approvedBreakdown) ?>)</small>
                        <?php else: ?><span class="text-muted">Not Set</span><?php endif; ?>
                    </td>
                    <td><strong><?= $actualTotal ?></strong><br><small class="text-muted">(<?= e($actualBreakdown) ?>)</small></td>
                    <td><?= $pnb ?></td>
                    <td>
                        <?php if ((int)$p['target_configured'] === 0): ?>
                            <span class="badge bg-secondary">Not Set</span>
                        <?php elseif ($match): ?>
                            <span class="badge bg-success">Match</span>
                        <?php else: ?>
                            <span class="badge bg-danger">Mismatch</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr class="process-dashboard-progress-row"><td colspan="7">
                    <div class="progress" style="height:14px">
                        <div class="progress-bar bg-success" style="width:<?= $pbw ?>%"></div>
                        <div class="progress-bar bg-warning" style="width:<?= $pnbw ?>%"></div>
                    </div>
                </td></tr>
            <?php endforeach; ?>
            <?php if (!$processRows): ?><tr><td colspan="7" class="text-muted text-center">No process / TL records found for this dashboard.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <small class="text-muted">Green = Billable; Yellow = Non-Billable.</small>
        </div>
    </details>
</div>

<?php if (user_has_any_role(['hr','admin','super_admin','training_manager'])): ?>
<div class="content-card">
    <details>
        <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
            <span><strong class="h5 mb-0">Training</strong><small class="text-muted d-block">Click to view Training members.</small></span>
            <span class="badge bg-info text-dark"><?= count($trainingMembers) ?> Members</span>
        </summary>
        <div class="mt-3">
            <?php if (!$trainingMembers): ?>
                <div class="alert alert-light mb-0">No employees are currently listed in Training.</div>
            <?php else: ?>
                <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Employee</th><th>Manager</th><th>TL</th><th>Process</th><th>Role</th><th>Billing Type</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody><?php foreach ($trainingMembers as $p): ?>
                        <tr>
                            <td><strong><?= e($p['name']) ?></strong><br><small class="text-muted"><?= e($p['emp_code']) ?></small></td>
                            <td><?= e($p['manager_name'] ?? '—') ?></td>
                            <td><?= e($p['tl_name'] ?? '—') ?></td>
                            <td><?= e($p['process_name'] ?? '—') ?></td>
                            <td><?= e($p['employee_role'] ?? '—') ?></td>
                            <td><?= e($p['billing_type'] ?? '—') ?></td>
                            <td><?= e($p['status'] ?? '—') ?></td>
                            <td><a href="employees.php?q=<?= rawurlencode((string)$p['emp_code']) ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </details>
</div>
<?php endif; ?>
<script>
(function () {
    const input = document.getElementById('processDashboardSearch');
    const table = document.getElementById('processDashboardTable');
    if (!input || !table) return;

    const dataRows = Array.from(table.querySelectorAll('tbody tr.process-dashboard-data-row'));
    input.addEventListener('input', function () {
        const query = input.value.trim().toLocaleLowerCase();
        let visible = 0;

        dataRows.forEach(function (row) {
            const haystack = (row.dataset.processSearch || '').toLocaleLowerCase();
            const show = query === '' || haystack.includes(query);
            row.hidden = !show;

            const progressRow = row.nextElementSibling;
            if (progressRow && progressRow.classList.contains('process-dashboard-progress-row')) {
                progressRow.hidden = !show;
            }
            if (show) visible++;
        });

        let emptyRow = table.querySelector('tbody tr.process-dashboard-empty-row');
        if (!emptyRow) {
            emptyRow = document.createElement('tr');
            emptyRow.className = 'process-dashboard-empty-row';
            emptyRow.innerHTML = '<td colspan="7" class="text-center text-muted py-3">No matching Manager or Process found.</td>';
            table.querySelector('tbody').appendChild(emptyRow);
        }
        emptyRow.hidden = visible !== 0;
    });
})();
</script>
<?php layout_footer(); ?>
