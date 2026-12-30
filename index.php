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

/* Process resource activity shown separately on the Dashboard.
   The table is created by Process Management; check for it so the Dashboard
   continues to work on installations where Process Management has not run yet. */
$processResourceActivityRows = [];
$processResourceActivityCount = 0;
$auditTableCheck = $pdo->query("
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'manager_process_audit_trail'
");
$hasProcessAuditTable = (int)$auditTableCheck->fetchColumn() > 0;

if ($hasProcessAuditTable) {
    $auditWhere = "a.event_type IN (
        'resource_allocation_edited',
        'resource_schedule_created',
        'resource_schedule_cancelled',
        'schedule_applied',
        'temporary_allocation_expired'
    )";
    $auditParams = [];

    // Managers only see resource changes belonging to their own Manager account.
    if (user_is_manager_scoped()) {
        $auditWhere .= " AND a.manager_id = ?";
        $auditParams[] = (int)$user['id'];
    }

    $auditCountStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM manager_process_audit_trail a
        WHERE {$auditWhere}
    ");
    $auditCountStmt->execute($auditParams);
    $processResourceActivityCount = (int)$auditCountStmt->fetchColumn();

    $auditRowsStmt = $pdo->prepare("
        SELECT a.*, actor.name AS performed_by_name,
               manager_user.name AS manager_name,
               p.process_name, p.process_code
        FROM manager_process_audit_trail a
        LEFT JOIN users actor ON actor.id = a.performed_by
        LEFT JOIN users manager_user ON manager_user.id = a.manager_id
        LEFT JOIN process_master p ON p.id = a.process_id
        WHERE {$auditWhere}
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT 250
    ");
    $auditRowsStmt->execute($auditParams);
    $processResourceActivityRows = $auditRowsStmt->fetchAll(PDO::FETCH_ASSOC);
}

/* Build a readable per-role delta such as "Maker +2, Checker -1". */
$formatResourceChange = static function ($beforeJson, $afterJson): string {
    $before = is_array($beforeJson) ? $beforeJson : json_decode((string)$beforeJson, true);
    $after = is_array($afterJson) ? $afterJson : json_decode((string)$afterJson, true);
    if (!is_array($before)) $before = [];
    if (!is_array($after)) $after = [];

    $labels = [
        'maker' => 'Maker',
        'checker' => 'Checker / Executive',
        'tl' => 'TL',
        'mr' => 'MR'
    ];
    $changes = [];
    foreach ($labels as $key => $label) {
        $old = (int)($before[$key] ?? 0);
        $new = (int)($after[$key] ?? 0);
        $delta = $new - $old;
        if ($delta !== 0) {
            $changes[] = $label . ' ' . ($delta > 0 ? '+' : '') . $delta;
        }
    }

    // Bench percentage events are not part of this Dashboard resource activity list,
    // but retain a safe fallback for any future audit event with non-role data.
    return $changes ? implode(' | ', $changes) : 'No count difference';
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

<div class="content-card mb-4 border">
    <details>
        <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
            <span>
                <strong class="h5 mb-0">Process Resource Change History</strong>
                <small class="text-muted d-block">Review Maker, Checker, TL and MR additions, reductions, removals and scheduled changes.</small>
            </span>
            <span class="badge bg-primary"><?= number_format($processResourceActivityCount) ?> Changes</span>
        </summary>
        <div class="mt-3">
            <?php if (!$hasProcessAuditTable): ?>
                <div class="alert alert-light mb-0">
                    Resource change history will appear here after the updated Process Management page has been opened once.
                </div>
            <?php elseif (!$processResourceActivityRows): ?>
                <div class="alert alert-light mb-0">No Process resource changes have been recorded yet.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Date / Time</th>
                                <th>Updated By</th>
                                <th>Manager</th>
                                <th>Process</th>
                                <th>Activity</th>
                                <th>Previous (M / C / TL / MR)</th>
                                <th>New (M / C / TL / MR)</th>
                                <th>Change</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($processResourceActivityRows as $activity):
                            $before = json_decode((string)($activity['before_data_json'] ?? ''), true);
                            $after = json_decode((string)($activity['after_data_json'] ?? ''), true);
                            if (!is_array($before)) $before = [];
                            if (!is_array($after)) $after = [];
                            $formatCounts = static function(array $values): string {
                                return (int)($values['maker'] ?? 0) . ' / ' .
                                    (int)($values['checker'] ?? 0) . ' / ' .
                                    (int)($values['tl'] ?? 0) . ' / ' .
                                    (int)($values['mr'] ?? 0);
                            };
                            $deltaText = $formatResourceChange($before, $after);
                            $isReduction = (bool)preg_match('/-\d+/', $deltaText);
                            $isAddition = (bool)preg_match('/\+\d+/', $deltaText);
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= e($activity['created_at']) ?></td>
                                <td><?= e($activity['performed_by_name'] ?? 'System') ?></td>
                                <td><?= e($activity['manager_name'] ?? '—') ?></td>
                                <td>
                                    <?= e($activity['process_name'] ?? '—') ?>
                                    <?php if (!empty($activity['process_code'])): ?>
                                        <br><small class="text-muted"><?= e($activity['process_code']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e($activity['event_title']) ?></strong>
                                    <br><small class="text-muted"><?= e(ucwords(str_replace('_', ' ', (string)$activity['event_type']))) ?></small>
                                </td>
                                <td class="text-nowrap"><?= $before ? e($formatCounts($before)) : '—' ?></td>
                                <td class="text-nowrap"><?= $after ? e($formatCounts($after)) : '—' ?></td>
                                <td>
                                    <span class="badge <?= $isReduction ? 'bg-warning text-dark' : ($isAddition ? 'bg-success' : 'bg-secondary') ?>">
                                        <?= e($deltaText) ?>
                                    </span>
                                </td>
                                <td><?= e($activity['details'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($processResourceActivityCount > count($processResourceActivityRows)): ?>
                    <small class="text-muted d-block mt-2">
                        Showing the latest <?= count($processResourceActivityRows) ?> of <?= number_format($processResourceActivityCount) ?> recorded changes.
                    </small>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </details>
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
