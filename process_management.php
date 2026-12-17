<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin', 'hr', 'approver']);

$user = current_user();
$msg = '';
$kind = '';

$activeWhere = app_active_employee_sql('e') . "\n        AND LOWER(TRIM(COALESCE(e.status,''))) NOT IN ('resigned')\n        AND LOWER(TRIM(COALESCE(e.exit_case,''))) NOT IN ('resigned')";
$billableWhere = app_billable_employee_sql('e', 'u');
$nonBillableWhere = app_non_billable_employee_sql('e', 'u');
$managementResourceWhere = app_management_resource_sql('e', 'u');

$roleNorm = "LOWER(TRIM(COALESCE(e.employee_role,'')))";
$designationNorm = "LOWER(TRIM(COALESCE(e.designation,'')))";
$tlRoleCondition = "($roleNorm IN ('tl','team lead','team leader','handler') OR $designationNorm IN ('tl','team lead','team leader','handler'))";
$checkerRoleCondition = "(NOT ($tlRoleCondition) AND ($roleNorm IN ('checker','executive') OR $designationNorm IN ('checker','executive')))";
$makerRoleCondition = "(NOT ($tlRoleCondition) AND NOT ($checkerRoleCondition) AND $roleNorm='maker')";


// Store Approved Billable breakdown separately while retaining billable_target
// as the automatically calculated combined total for existing reports.
$targetColumns = [
    'approved_maker' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_checker' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_tl' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_mr' => 'INT UNSIGNED NOT NULL DEFAULT 0',
];
foreach ($targetColumns as $column => $definition) {
    $checkColumn = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'manager_process_resource_targets'
          AND COLUMN_NAME = ?
    ");
    $checkColumn->execute([$column]);
    if (!(int)$checkColumn->fetchColumn()) {
        $pdo->exec("ALTER TABLE manager_process_resource_targets ADD COLUMN `{$column}` {$definition}");
    }
}

// Preserve existing configured totals as Maker until the breakdown is edited.
$pdo->exec("
    UPDATE manager_process_resource_targets
    SET approved_maker = billable_target
    WHERE approved_maker = 0 AND approved_checker = 0
      AND approved_tl = 0 AND approved_mr = 0 AND billable_target > 0
");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_manager_process_targets') {
            $targets = $_POST['approved_target'] ?? [];
            if (!is_array($targets)) throw new RuntimeException('Invalid Manager / Process target data.');

            $pdo->beginTransaction();
            $valid = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN process_master p ON p.id=?
                WHERE u.id=? AND u.role='manager' AND u.is_active=1 AND p.is_active=1
            ");
            $save = $pdo->prepare("
                INSERT INTO manager_process_resource_targets
                    (manager_id,process_id,billable_target,approved_maker,approved_checker,approved_tl,approved_mr,updated_by)
                VALUES (?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                    billable_target=VALUES(billable_target),
                    approved_maker=VALUES(approved_maker),
                    approved_checker=VALUES(approved_checker),
                    approved_tl=VALUES(approved_tl),
                    approved_mr=VALUES(approved_mr),
                    updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP
            ");
            $clear = $pdo->prepare("DELETE FROM manager_process_resource_targets WHERE manager_id=? AND process_id=?");

            foreach ($targets as $managerId => $processTargets) {
                if (!is_array($processTargets) || !ctype_digit((string)$managerId)) {
                    throw new RuntimeException('Invalid Manager target data.');
                }
                foreach ($processTargets as $processId => $parts) {
                    if (!ctype_digit((string)$processId) || !is_array($parts)) {
                        throw new RuntimeException('Invalid Manager / Process approved target.');
                    }
                    $counts = [];
                    foreach (['maker','checker','tl','mr'] as $part) {
                        $value = (string)($parts[$part] ?? '0');
                        if (!ctype_digit($value)) {
                            throw new RuntimeException('Approved Maker, Checker, TL and MR counts must be zero or positive whole numbers.');
                        }
                        $counts[$part] = (int)$value;
                    }
                    $total = array_sum($counts);
                    $mid=(int)$managerId; $pid=(int)$processId;
                    $valid->execute([$pid,$mid]);
                    if (!$valid->fetchColumn()) throw new RuntimeException('A selected Manager or Process is no longer active. Refresh and try again.');
                    if ($total === 0) {
                        $clear->execute([$mid,$pid]);
                    } else {
                        $save->execute([
                            $mid, $pid, $total,
                            $counts['maker'], $counts['checker'], $counts['tl'], $counts['mr'],
                            (int)$user['id']
                        ]);
                    }
                }
            }
            $pdo->commit();
            $msg='Manager-wise and Process-wise approved Billable targets saved.';
            $kind='success';

        } elseif ($action === 'save_manager_bench') {
            $targets = $_POST['bench_percentage'] ?? [];
            if (!is_array($targets)) throw new RuntimeException('Invalid Bench percentage data.');

            $pdo->beginTransaction();
            $exists=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1");
            // Bench percentage is based on configured Approved Total, not actual Billable headcount.
            $approvedTotalStmt=$pdo->prepare("
                SELECT COALESCE(SUM(approved_maker + approved_checker + approved_tl),0)
                FROM manager_process_resource_targets
                WHERE manager_id=?
            ");
            $save=$pdo->prepare("
                INSERT INTO manager_bench_targets (manager_id,bench_target,bench_percentage,updated_by)
                VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE bench_target=VALUES(bench_target),
                    bench_percentage=VALUES(bench_percentage),
                    updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP
            ");
            foreach ($targets as $managerId=>$target) {
                if (!ctype_digit((string)$managerId) || !is_numeric((string)$target)) {
                    throw new RuntimeException('Bench percentage must be a number between 0 and 100.');
                }
                $percentage=(float)$target;
                if ($percentage < 0 || $percentage > 100 || round($percentage,2) !== $percentage) {
                    throw new RuntimeException('Bench percentage must be between 0 and 100, with up to 2 decimal places.');
                }
                $mid=(int)$managerId;
                $exists->execute([$mid]);
                if (!$exists->fetchColumn()) throw new RuntimeException('A selected Manager is no longer active. Refresh and try again.');
                $approvedTotalStmt->execute([$mid]);
                $approvedTotal=(int)$approvedTotalStmt->fetchColumn();
                $approvedBench=(int)ceil($approvedTotal*$percentage/100);
                $save->execute([$mid,$approvedBench,$percentage,(int)$user['id']]);
            }
            $pdo->commit();
            $msg='Manager-wise Bench percentages saved. Approved Bench counts are calculated automatically from the Manager-wise Approved Total.';
            $kind='success';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg=$e instanceof RuntimeException ? $e->getMessage() : 'Could not save targets. '.$e->getMessage();
        $kind='danger';
    }
}

$managers=$pdo->query("SELECT id,name FROM users WHERE role='manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$processes=$pdo->query("SELECT id,process_name,process_code FROM process_master WHERE is_active=1 ORDER BY process_name")->fetchAll(PDO::FETCH_ASSOC);

$targetMap=[];
foreach ($pdo->query("
    SELECT manager_id,process_id,billable_target,
           approved_maker,approved_checker,approved_tl,approved_mr
    FROM manager_process_resource_targets
")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $targetMap[(int)$r['manager_id']][(int)$r['process_id']] = [
        'total' => (int)$r['billable_target'],
        'maker' => (int)$r['approved_maker'],
        'checker' => (int)$r['approved_checker'],
        'tl' => (int)$r['approved_tl'],
        'mr' => (int)$r['approved_mr'],
    ];
}
$benchRows=$pdo->query("
    SELECT u.id,u.name,COALESCE(t.bench_percentage,0.00) AS bench_percentage
    FROM users u LEFT JOIN manager_bench_targets t ON t.manager_id=u.id
    WHERE u.role='manager' AND u.is_active=1 ORDER BY u.name
")->fetchAll(PDO::FETCH_ASSOC);

$benchApprovedTotalStmt=$pdo->query("
    SELECT t.manager_id,COALESCE(SUM(t.approved_maker + t.approved_checker + t.approved_tl),0) AS approved_total
    FROM manager_process_resource_targets t
    JOIN users u ON u.id=t.manager_id AND u.role='manager' AND u.is_active=1
    GROUP BY t.manager_id
");
$benchApprovedTotalMap=[];
foreach ($benchApprovedTotalStmt->fetchAll(PDO::FETCH_ASSOC) as $approvedRow) {
    $benchApprovedTotalMap[(int)$approvedRow['manager_id']]=(int)$approvedRow['approved_total'];
}
foreach ($benchRows as &$benchRow) {
    $approvedTotal=$benchApprovedTotalMap[(int)$benchRow['id']] ?? 0;
    $percentage=(float)$benchRow['bench_percentage'];
    $benchRow['approved_total']=$approvedTotal;
    $benchRow['approved_bench_count']=(int)ceil($approvedTotal*$percentage/100);
}
unset($benchRow);

/* Actual Bench = every active Non-Billable resource under a normal Manager. */
$actualBenchStmt = $pdo->query("
    SELECT e.manager_id, COUNT(DISTINCT e.id) AS actual_bench_count
    FROM employees e
    INNER JOIN users u ON u.id=e.manager_id AND u.role='manager' AND u.is_active=1
    WHERE $activeWhere
      AND $nonBillableWhere
    GROUP BY e.manager_id
");
$actualBenchMap = [];
foreach ($actualBenchStmt->fetchAll(PDO::FETCH_ASSOC) as $benchActualRow) {
    $actualBenchMap[(int)$benchActualRow['manager_id']] = (int)$benchActualRow['actual_bench_count'];
}
foreach ($benchRows as &$benchRow) {
    $benchRow['actual_bench_count'] = $actualBenchMap[(int)$benchRow['id']] ?? 0;
    $benchRow['bench_difference'] = $benchRow['actual_bench_count'] - $benchRow['approved_bench_count'];
}
unset($benchRow);

/* Actual counts use the same active, Billable and Non-Billable rules as Dashboard. */
$actualRowsStmt=$pdo->prepare("
    SELECT e.manager_id,p.id AS process_id,
        COUNT(DISTINCT CASE WHEN $billableWhere THEN e.id END) AS actual_billable,
        /* Same exclusive classification as index.php:
           Team Lead first, then Checker / Executive, then Maker. */
        COUNT(DISTINCT CASE WHEN $billableWhere AND $makerRoleCondition THEN e.id END) AS actual_maker,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $checkerRoleCondition THEN e.id END) AS actual_checker,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $tlRoleCondition THEN e.id END) AS actual_tl,
        COUNT(DISTINCT CASE WHEN $managementResourceWhere THEN e.id END) AS actual_management_resource,
        COUNT(DISTINCT CASE WHEN $nonBillableWhere THEN e.id END) AS actual_non_billable
    FROM employees e
    JOIN users u ON u.id=e.manager_id
    JOIN process_master p ON ((e.process_code IS NOT NULL AND TRIM(e.process_code)<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
            OR ((e.process_code IS NULL OR TRIM(e.process_code)='') AND LOWER(TRIM(e.process_name))=LOWER(TRIM(p.process_name))))
    WHERE $activeWhere AND p.is_active=1
      AND (? = '' OR e.tl_name = ?)
    GROUP BY e.manager_id,p.id
");
$actualRowsStmt->execute([trim((string)($_GET['tl_name']??'')),trim((string)($_GET['tl_name']??''))]);
$actualRows=$actualRowsStmt->fetchAll(PDO::FETCH_ASSOC);
$actualMap=[];
foreach ($actualRows as $r) {
    $actualMap[(int)$r['manager_id']][(int)$r['process_id']]=[
        'billable'=>(int)$r['actual_billable'],
        'maker'=>(int)$r['actual_maker'],
        'checker'=>(int)$r['actual_checker'],
        'tl'=>(int)$r['actual_tl'],
        'non_billable'=>(int)$r['actual_non_billable'],
        'management_resource'=>(int)($r['actual_management_resource'] ?? 0)
    ];
}

$filterManager=isset($_GET['manager_id']) && ctype_digit((string)$_GET['manager_id']) ? (int)$_GET['manager_id'] : 0;
$filterProcess=isset($_GET['process_id']) && ctype_digit((string)$_GET['process_id']) ? (int)$_GET['process_id'] : 0;
$filterTl=trim((string)($_GET['tl_name']??''));
if ($filterManager > 0) {
    $tlStmt=$pdo->prepare("SELECT DISTINCT tl_name FROM employees WHERE manager_id=? AND tl_name IS NOT NULL AND TRIM(tl_name)<>'' ORDER BY tl_name");
    $tlStmt->execute([$filterManager]);
    $tlOptions=$tlStmt->fetchAll(PDO::FETCH_COLUMN);
} else {
    $tlOptions=$pdo->query("SELECT DISTINCT tl_name FROM employees WHERE tl_name IS NOT NULL AND TRIM(tl_name)<>'' ORDER BY tl_name")->fetchAll(PDO::FETCH_COLUMN);
}
$chartRows=[];
foreach ($managers as $m) {
    $b=0; $nb=0;
    foreach ($processes as $p) {
        $a=$actualMap[(int)$m['id']][(int)$p['id']] ?? ['billable'=>0,'maker'=>0,'checker'=>0,'tl'=>0,'non_billable'=>0,'management_resource'=>0];
        $b+=$a['billable']; $nb+=$a['non_billable'];
    }
    $chartRows[]=['name'=>$m['name'],'billable'=>$b,'non_billable'=>$nb];
}

layout_header('Process Management');
?>
<style>
.pm-chart-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}
.pm-chart-card{border:1px solid #e5e7eb;border-radius:12px;padding:14px;background:#fff}
.pm-pie{width:118px;height:118px;border-radius:50%;margin:10px auto;background:conic-gradient(#198754 0deg var(--billable-angle),#f0ad4e var(--billable-angle) 360deg);position:relative}
.pm-pie:after{content:"";position:absolute;inset:25px;background:#fff;border-radius:50%}
.pm-legend{display:flex;justify-content:center;gap:12px;flex-wrap:wrap;font-size:12px}
.pm-dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:4px}
.pm-filter{max-width:230px}
.pm-process-table tbody tr.pm-process-row:nth-of-type(odd)>td{background-color:#f4f7fc!important}
.pm-process-table tbody tr.pm-process-row:nth-of-type(even)>td{background-color:#fff!important}
.pm-process-table tbody tr.pm-process-row td{font-weight:600}
.pm-process-table tbody tr.pm-process-row td:first-child,
.pm-process-table tbody tr.pm-process-row td:nth-child(2){font-weight:700}
</style>
<?php if ($msg): ?><div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="content-card mb-4">
    <h5 class="section-heading">Manager-wise Resource Distribution</h5>
    <p class="small text-muted">Each pie chart shows actual Billable and Non-Billable headcount for that Manager across all Processes.</p>
    <div class="pm-chart-grid">
        <?php foreach ($chartRows as $c):
            $sum=$c['billable']+$c['non_billable'];
            $angle=$sum>0 ? round($c['billable']/$sum*360,2) : 0;
        ?>
        <div class="pm-chart-card">
            <strong class="d-block text-center"><?= e($c['name']) ?></strong>
            <div class="pm-pie" style="--billable-angle:<?= $angle ?>deg"></div>
            <div class="text-center fw-semibold"><?= $sum ?> Employees</div>
            <div class="pm-legend mt-2">
                <span><i class="pm-dot" style="background:#198754"></i>Billable <?= $c['billable'] ?></span>
                <span><i class="pm-dot" style="background:#f0ad4e"></i>Non-Billable <?= $c['non_billable'] ?></span>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (!$chartRows): ?><p class="text-muted">No active Managers found.</p><?php endif; ?>
    </div>
</div>

<div class="content-card mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="section-heading mb-1">Manager / Process Resource Details</h5>
            <p class="small text-muted mb-0">Management enters Approved Maker, Checker / Executive, TL and MR counts separately for each Manager and Process. Approved Total is calculated automatically. Non-Billable has no fixed Process target.</p>
        </div>
        <form method="get" action="process_management.php" class="d-flex flex-wrap gap-2">
            <select name="manager_id" class="form-select form-select-sm pm-filter" onchange="this.form.submit()">
                <option value="0">All Managers</option>
                <?php foreach ($managers as $m): ?><option value="<?= (int)$m['id'] ?>" <?= $filterManager===(int)$m['id']?'selected':'' ?>><?= e($m['name']) ?></option><?php endforeach; ?>
            </select>
            <select name="tl_name" class="form-select form-select-sm pm-filter"><option value="">All TLs</option><?php foreach($tlOptions as $tl): ?><option value="<?= e($tl) ?>" <?= $filterTl===$tl?'selected':'' ?>><?= e($tl) ?></option><?php endforeach; ?></select>
            <select name="process_id" class="form-select form-select-sm pm-filter">
                <option value="0">All Processes</option>
                <?php foreach ($processes as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $filterProcess===(int)$p['id']?'selected':'' ?>><?= e($p['process_name']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-outline-primary">Filter</button>
            <a class="btn btn-sm btn-outline-secondary" href="process_management.php">Reset</a>
        </form>
    </div>

    <form method="post" action="process_management.php?<?= e(http_build_query(['manager_id'=>$filterManager,'tl_name'=>$filterTl,'process_id'=>$filterProcess])) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_manager_process_targets">
        <div class="table-responsive">
            <table class="table table-hover table-sm align-middle table-sortable pm-process-table">
                <thead><tr><th>Manager</th><th>Process</th><th>Approved Breakdown</th><th>Approved Total</th><th>Actual Maker</th><th>Actual Checker / Executive</th><th>Actual TL</th><th>Actual MR</th><th>Actual Non-Billable</th><th>Difference</th></tr></thead>
                <tbody>
                <?php foreach ($managers as $m): if ($filterManager && $filterManager!==(int)$m['id']) continue; ?>
                    <?php foreach ($processes as $p): if ($filterProcess && $filterProcess!==(int)$p['id']) continue;
                        $mid=(int)$m['id']; $pid=(int)$p['id'];
                        $isConfigured=array_key_exists($pid, $targetMap[$mid] ?? []);
                        $approvedParts=$targetMap[$mid][$pid] ?? ['total'=>0,'maker'=>0,'checker'=>0,'tl'=>0,'mr'=>0];
                        $approved=$approvedParts['total'];
                        $actual=$actualMap[$mid][$pid] ?? ['billable'=>0,'maker'=>0,'checker'=>0,'tl'=>0,'non_billable'=>0,'management_resource'=>0];
                        $actualForComparison=$actual['billable']+$actual['management_resource'];
                        $delta=$actualForComparison-$approved;

                        // Match must validate each resource category, not just the grand total.
                        // Example: Approved 1 Maker + 1 Checker is NOT a match for 2 Makers.
                        $makerDelta=(int)$actual['maker']-(int)$approvedParts['maker'];
                        $checkerDelta=(int)$actual['checker']-(int)$approvedParts['checker'];
                        $tlDelta=(int)$actual['tl']-(int)$approvedParts['tl'];
                        $mrDelta=(int)$actual['management_resource']-(int)$approvedParts['mr'];
                        $breakdownMatches=($makerDelta===0 && $checkerDelta===0 && $tlDelta===0 && $mrDelta===0);
                        $breakdownIssues=[];
                        foreach ([
                            'Maker'=>$makerDelta,
                            'Checker / Executive'=>$checkerDelta,
                            'TL'=>$tlDelta,
                            'MR'=>$mrDelta
                        ] as $bucketLabel=>$bucketDelta) {
                            if ($bucketDelta !== 0) {
                                $breakdownIssues[]=$bucketLabel.' '.($bucketDelta>0?'+':'').$bucketDelta;
                            }
                        }
                        if (!$isConfigured && $actual['billable']===0 && $actual['non_billable']===0 && $actual['management_resource']===0) continue;
                    ?>
                    <tr class="pm-process-row">
                        <td><strong><?= e($m['name']) ?></strong></td>
                        <td><strong><?= e($p['process_name']) ?></strong><br><small class="text-muted"><?= e($p['process_code']) ?></small></td>
                        <td style="min-width:310px">
                            <div class="row g-1">
                                <?php foreach (['maker'=>'Maker','checker'=>'Checker / Executive','tl'=>'TL','mr'=>'MR'] as $partKey=>$partLabel): ?>
                                    <div class="col-6">
                                        <label class="form-label small mb-1"><?= $partLabel ?></label>
                                        <input class="form-control form-control-sm js-approved-part"
                                               type="number" min="0" step="1"
                                               name="approved_target[<?= $mid ?>][<?= $pid ?>][<?= $partKey ?>]"
                                               value="<?= (int)$approvedParts[$partKey] ?>" required>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </td>
                        <td><strong class="js-approved-total"><?= $approved ?></strong></td>
                        <td><?= (int)$actual['maker'] ?></td>
                        <td><?= (int)$actual['checker'] ?></td>
                        <td><?= (int)$actual['tl'] ?></td>
                        <td><?= (int)$actual['management_resource'] ?></td>
                        <td><?= (int)$actual['non_billable'] ?></td>
                        <td>
                            <?php if (!$isConfigured): ?>
                                <span class="badge bg-secondary">Not Set</span>
                            <?php elseif ($breakdownMatches): ?>
                                <span class="badge bg-success">Match</span>
                            <?php else: ?>
                                <span class="badge bg-danger">Mismatch</span>
                                <div class="small text-danger mt-1"><?= e(implode(' | ', $breakdownIssues)) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <?php if (!$managers || !$processes): ?><tr><td colspan="10" class="text-center text-muted">Active Managers and Processes are required.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($managers && $processes): ?><button class="btn btn-primary">Save Billable Targets</button><?php endif; ?>
    </form>
</div>

<div class="content-card">
    <h5 class="section-heading">Manager-wise Approved Bench Count</h5>
    <p class="small text-muted">Approved Bench count is calculated from the Manager's configured Approved Maker + Checker + TL total across all Processes; MR is excluded from the Bench calculation. Actual Bench counts active Non-Billable employees only; MR employees are excluded.</p>
    <form method="post" action="process_management.php?<?= e(http_build_query(['manager_id'=>$filterManager,'tl_name'=>$filterTl,'process_id'=>$filterProcess])) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_manager_bench">
        <div class="table-responsive">
            <table class="table table-hover align-middle table-sortable">
                <thead><tr><th>Manager</th><th>Approved Total (Excl. MR)</th><th style="width:180px">Approved Bench %</th><th>Approved Bench</th><th>Actual Bench (Non-Billable)</th><th>Difference</th></tr></thead>
                <tbody>
                <?php foreach ($benchRows as $m): ?>
                    <tr>
                        <td><?= e($m['name']) ?></td>
                        <td><?= (int)$m['approved_total'] ?></td>
                        <td><div class="input-group"><input class="form-control js-bench-percent" type="number" min="0" max="100" step="0.01" name="bench_percentage[<?= (int)$m['id'] ?>]" value="<?= e(number_format((float)$m['bench_percentage'],2,'.','')) ?>" data-approved-total="<?= (int)$m['approved_total'] ?>" required><span class="input-group-text">%</span></div></td>
                        <td><strong class="js-bench-count"><?= (int)$m['approved_bench_count'] ?></strong></td>
                        <td><strong><?= (int)$m['actual_bench_count'] ?></strong></td>
                        <td>
                            <?php if ((int)$m['bench_difference'] > 0): ?>
                                <strong class="text-danger"><?= (int)$m['bench_difference'] ?> Excess</strong>
                            <?php elseif ((int)$m['bench_difference'] < 0): ?>
                                <strong class="text-warning"><?= abs((int)$m['bench_difference']) ?> Short</strong>
                            <?php else: ?>
                                <strong class="text-success">Match</strong>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$benchRows): ?><tr><td colspan="6" class="text-center text-muted">No active Managers found.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($benchRows): ?><button class="btn btn-primary">Save Bench Percentages</button><?php endif; ?>
    </form>
</div>
<script>
document.querySelectorAll('.js-approved-part').forEach(function(input){
    input.addEventListener('input', function(){
        const row = input.closest('tr');
        if (!row) return;
        let total = 0;
        row.querySelectorAll('.js-approved-part').forEach(function(part){
            total += Math.max(0, parseInt(part.value || '0', 10) || 0);
        });
        const output = row.querySelector('.js-approved-total');
        if (output) output.textContent = String(total);
    });
});

document.querySelectorAll('.js-bench-percent').forEach(function(input){
    input.addEventListener('input', function(){
        const approvedTotal=Number(input.dataset.approvedTotal||0);
        const percent=Math.max(0,Math.min(100,Number(input.value||0)));
        const count=Math.ceil(approvedTotal*percent/100);
        const output=input.closest('tr').querySelector('.js-bench-count');
        if(output) output.textContent=String(count);
    });
});
</script>
<?php layout_footer(); ?>
