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
$activeWhere = "e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
                AND (
                    COALESCE(e.exit_case,'Active')='Active'
                    OR (e.status='Training' AND COALESCE(e.account_status,'Working')='Working')
                )";

$total = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE $activeWhere")->fetchColumn();

$billable = (int)$pdo->query("
    SELECT COUNT(*) FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    WHERE $activeWhere
      AND e.status='Working'
      AND COALESCE(e.billing_type,'Billable')='Billable'
      AND COALESCE(u.role,'') <> 'training_manager'
")->fetchColumn();

$nonBillable = (int)$pdo->query("
    SELECT COUNT(*) FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    WHERE $activeWhere
      AND (u.role='training_manager'
           OR COALESCE(e.billing_type,'')='Non-Billable'
           OR e.status IN ('Bench','Training'))
")->fetchColumn();

$resigned = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE e.status='Resigned'")->fetchColumn();
$left = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE e.status='Left'")->fetchColumn();
$managementResource = (int)$pdo->query("SELECT COUNT(*) FROM employees e LEFT JOIN users u ON u.id=e.manager_id WHERE $activeWhere AND COALESCE(e.billing_type,'')='Management Resource' AND COALESCE(u.role,'')<>'training_manager'")->fetchColumn();

$managerSql = "
    SELECT u.id,u.name,u.role,
        COUNT(CASE WHEN e.id IS NOT NULL
            AND e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
            AND (
                COALESCE(e.exit_case,'Active')='Active'
                OR (e.status='Training' AND COALESCE(e.account_status,'Working')='Working')
            ) THEN e.id END) AS total,
        COUNT(CASE WHEN u.role='manager'
            AND e.status='Working'
            AND COALESCE(e.billing_type,'Billable')='Billable'
            AND COALESCE(e.exit_case,'Active')='Active'
            AND COALESCE(e.account_status,'Working')<>'Left' THEN e.id END) AS billable,
        COUNT(CASE WHEN e.id IS NOT NULL
            AND e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
            AND (
                COALESCE(e.exit_case,'Active')='Active'
                OR (e.status='Training' AND COALESCE(e.account_status,'Working')='Working')
            )
            AND (u.role='training_manager'
                 OR COALESCE(e.billing_type,'')='Non-Billable'
                 OR e.status IN ('Bench','Training')) THEN e.id END) AS non_billable,
        COUNT(CASE WHEN e.id IS NOT NULL AND COALESCE(e.billing_type,'')='Management Resource'
            AND e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated') AND COALESCE(e.exit_case,'Active')='Active'
            AND (u.role='training_manager' OR e.status<>'Training') THEN e.id END) AS management_resource,
        COUNT(CASE WHEN u.role='manager' AND e.id IS NOT NULL
            AND e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
            AND (COALESCE(e.exit_case,'Active')='Active'
                 OR (e.status='Training' AND COALESCE(e.account_status,'Working')='Working'))
            AND COALESCE(e.account_status,'Working')<>'Left'
            AND (COALESCE(e.billing_type,'')='Non-Billable' OR e.status IN ('Bench','Training'))
            THEN e.id END) AS actual_bench,
        COALESCE(bt.bench_percentage,0) AS bench_percentage
    FROM users u
    LEFT JOIN employees e ON e.manager_id=u.id
    LEFT JOIN manager_bench_targets bt ON bt.manager_id=u.id
    WHERE u.role IN ('manager','training_manager') AND u.is_active=1
    GROUP BY u.id,u.name,u.role,bt.bench_percentage
    ORDER BY CASE WHEN u.role='manager' THEN 0 ELSE 1 END,u.name
";
$managerParams = [];
if (in_array(($user['role'] ?? ''), ['manager','training_manager'], true)) {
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

// Calculate Approved Bench from the current Billable headcount, matching
// process_management.php. Do not compare against a stale saved bench_target.
foreach ($managers as &$managerRow) {
    $managerRow['bench_target'] = (int)round(
        (int)$managerRow['billable'] * (float)$managerRow['bench_percentage'] / 100,
        0,
        PHP_ROUND_HALF_UP
    );
}
unset($managerRow);

$trainingSql = "
    SELECT e.id,e.emp_code,e.name,e.status,e.employee_role,e.process_name,e.tl_name,
           e.billing_type,u.name AS manager_name
    FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    WHERE e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
      AND (
           LOWER(TRIM(COALESCE(e.status,'')))='training'
           OR LOWER(TRIM(COALESCE(e.process_name,'')))='training'
           OR LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('trainee','training')
           OR u.role='training_manager'
      )";
$trainingParams = [];
if (($user['role'] ?? '') === 'training_manager') {
    $trainingSql .= " AND e.manager_id=?";
    $trainingParams[] = (int)$user['id'];
} elseif (!in_array(($user['role'] ?? ''), ['hr','admin','super_admin'], true)) {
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
        COUNT(DISTINCT CASE WHEN e.status='Working'
            AND COALESCE(e.billing_type,'Billable')='Billable'
            AND u.role <> 'training_manager' THEN e.id END) AS actual_billable,
        COUNT(DISTINCT CASE WHEN e.id IS NOT NULL
            AND (u.role='training_manager'
                 OR COALESCE(e.billing_type,'')='Non-Billable'
                 OR e.status IN ('Bench','Training'))
            THEN e.id END) AS actual_non_billable,
        COUNT(DISTINCT CASE WHEN e.id IS NOT NULL AND LOWER(TRIM(COALESCE(e.employee_role,'')))='maker' THEN e.id END) AS actual_maker,
        COUNT(DISTINCT CASE WHEN e.id IS NOT NULL AND LOWER(TRIM(COALESCE(e.employee_role,'')))='checker' THEN e.id END) AS actual_checker,
        COUNT(DISTINCT CASE WHEN e.id IS NOT NULL AND LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('tl','team leader') THEN e.id END) AS actual_tl,
        COUNT(DISTINCT CASE WHEN e.id IS NOT NULL
            AND (COALESCE(e.billing_type,'')='Management Resource' OR LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('mr','management resource'))
            AND (u.role='training_manager' OR e.status<>'Training') THEN e.id END) AS actual_management_resource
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
          AND emp.status NOT IN ('Left','Resigned','Absconding')
          AND COALESCE(emp.exit_case,'Active')='Active'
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
       AND e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
       AND (
           COALESCE(e.exit_case,'Active')='Active'
           OR (e.status='Training' AND COALESCE(e.account_status,'Working')='Working')
       )
    WHERE u.role IN ('manager','training_manager') AND u.is_active=1
";
$processParams = [];
if (in_array(($user['role'] ?? ''), ['manager','training_manager'], true)) {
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
           COUNT(DISTINCT CASE WHEN e.status='Working'
               AND COALESCE(e.billing_type,'Billable')='Billable' THEN e.id END) AS actual_billable,
           COUNT(DISTINCT CASE WHEN LOWER(TRIM(COALESCE(e.employee_role,'')))='maker' THEN e.id END) AS actual_maker,
           COUNT(DISTINCT CASE WHEN LOWER(TRIM(COALESCE(e.employee_role,'')))='checker' THEN e.id END) AS actual_checker,
           COUNT(DISTINCT CASE WHEN LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('tl','team leader') THEN e.id END) AS actual_tl,
           COUNT(DISTINCT CASE WHEN COALESCE(e.billing_type,'')='Management Resource'
               OR LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('mr','management resource') THEN e.id END) AS actual_mr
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
          AND emp.status NOT IN ('Left','Resigned','Absconding')
          AND COALESCE(emp.exit_case,'Active')='Active'
    ) scope ON scope.manager_id=u.id
    INNER JOIN process_master p ON p.id=scope.process_id AND p.is_active=1
    LEFT JOIN manager_process_resource_targets target
        ON target.manager_id=u.id AND target.process_id=p.id
    LEFT JOIN employees e
       ON e.manager_id=u.id
       AND ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
            OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
       AND e.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
       AND (
           COALESCE(e.exit_case,'Active')='Active'
           OR (e.status='Training' AND COALESCE(e.account_status,'Working')='Working')
       )
    WHERE u.role='manager' AND u.is_active=1
";
$mpParams=[];
if (($user['role'] ?? '') === 'manager') {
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
    if ((int)$p['target_configured'] === 1 && (int)$p['actual_billable'] !== (int)$p['expected_billable']) {
        $processMismatches[]=[
            'label'=>$p['manager_name'].' — '.$p['process_name'],
            'expected'=>(int)$p['expected_billable'],
            'actual'=>(int)$p['actual_billable']+(int)$p['actual_mr'],
            'delta'=>(int)$p['actual_billable']+(int)$p['actual_mr']-(int)$p['expected_billable'],
            'expected_breakdown'=>sprintf('%dM + %dC + %dTL + %dMR',(int)$p['expected_maker'],(int)$p['expected_checker'],(int)$p['expected_tl'],(int)$p['expected_mr']),
            'actual_breakdown'=>sprintf('%dM + %dC + %dTL + %dMR',(int)$p['actual_maker'],(int)$p['actual_checker'],(int)$p['actual_tl'],(int)$p['actual_mr']),
            'type'=>'Process'
        ];
    }
}

$managerMismatches=[];
foreach ($managers as $m) {
    if ($m['role']==='manager' &&
        (($user['role'] ?? '')!=='manager' || (int)$m['id']===(int)$user['id']) &&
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
    if (in_array(($user['role'] ?? ''), ['hr','admin','super_admin','training_manager'], true)) {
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
                                <td class="<?= $x['delta'] > 0 ? 'text-danger' : 'text-warning' ?>">
                                    <?= $x['delta'] > 0 ? '+' : '' ?><?= (int)$x['delta'] ?>
                                    <?= $x['delta'] > 0 ? '(Excess)' : ($x['delta'] < 0 ? '(Short)' : '') ?>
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
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle table-sortable">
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
                    $match=((int)$p['target_configured'] > 0 && $actualTotal===(int)$p['expected_billable']);
                ?>
                <tr>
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
                <tr><td colspan="7">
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

<?php if (in_array(($user['role'] ?? ''), ['hr','admin','super_admin','training_manager'], true)): ?>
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
<?php layout_footer(); ?>
