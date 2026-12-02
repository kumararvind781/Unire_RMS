<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin', 'hr', 'approver']);

$user = current_user();
$msg = '';
$kind = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_manager_process_targets') {
            $targets = $_POST['billable_target'] ?? [];
            if (!is_array($targets)) throw new RuntimeException('Invalid Manager / Process target data.');

            $pdo->beginTransaction();
            $valid = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN process_master p ON p.id=?
                WHERE u.id=? AND u.role='manager' AND u.is_active=1 AND p.is_active=1
            ");
            $save = $pdo->prepare("
                INSERT INTO manager_process_resource_targets (manager_id,process_id,billable_target,updated_by)
                VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE billable_target=VALUES(billable_target),
                    updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP
            ");
            $clear = $pdo->prepare("DELETE FROM manager_process_resource_targets WHERE manager_id=? AND process_id=?");

            foreach ($targets as $managerId => $processTargets) {
                if (!is_array($processTargets) || !ctype_digit((string)$managerId)) {
                    throw new RuntimeException('Invalid Manager target data.');
                }
                foreach ($processTargets as $processId => $target) {
                    if (!ctype_digit((string)$processId) || !ctype_digit((string)$target)) {
                        throw new RuntimeException('Billable target must be a zero or positive whole number.');
                    }
                    $mid=(int)$managerId; $pid=(int)$processId;
                    $valid->execute([$pid,$mid]);
                    if (!$valid->fetchColumn()) throw new RuntimeException('A selected Manager or Process is no longer active. Refresh and try again.');
                    if ((int)$target === 0) {
                        // Zero means no approved target configured; remove any stale target.
                        $clear->execute([$mid,$pid]);
                    } else {
                        $save->execute([$mid,$pid,(int)$target,(int)$user['id']]);
                    }
                }
            }
            $pdo->commit();
            $msg='Manager-wise and Process-wise approved Billable targets saved.';
            $kind='success';

        } elseif ($action === 'save_manager_bench') {
            $targets = $_POST['bench_target'] ?? [];
            if (!is_array($targets)) throw new RuntimeException('Invalid Bench target data.');

            $pdo->beginTransaction();
            $exists=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1");
            $save=$pdo->prepare("
                INSERT INTO manager_bench_targets (manager_id,bench_target,updated_by) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE bench_target=VALUES(bench_target),
                    updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP
            ");
            foreach ($targets as $managerId=>$target) {
                if (!ctype_digit((string)$managerId) || !ctype_digit((string)$target)) {
                    throw new RuntimeException('Bench target must be a zero or positive whole number.');
                }
                $mid=(int)$managerId;
                $exists->execute([$mid]);
                if (!$exists->fetchColumn()) throw new RuntimeException('A selected Manager is no longer active. Refresh and try again.');
                $save->execute([$mid,(int)$target,(int)$user['id']]);
            }
            $pdo->commit();
            $msg='Manager-wise approved Bench targets saved.';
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
foreach ($pdo->query("SELECT manager_id,process_id,billable_target FROM manager_process_resource_targets")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $targetMap[(int)$r['manager_id']][(int)$r['process_id']]=(int)$r['billable_target'];
}
$benchRows=$pdo->query("
    SELECT u.id,u.name,COALESCE(t.bench_target,0) AS bench_target
    FROM users u LEFT JOIN manager_bench_targets t ON t.manager_id=u.id
    WHERE u.role='manager' AND u.is_active=1 ORDER BY u.name
")->fetchAll(PDO::FETCH_ASSOC);

/* Actual counts use the same active, Billable and Non-Billable rules as Dashboard. */
$actualRowsStmt=$pdo->prepare("
    SELECT e.manager_id,p.id AS process_id,
        COUNT(DISTINCT CASE WHEN e.status='Working' AND COALESCE(e.billing_type,'Billable')='Billable'
            AND COALESCE(u.role,'')<>'training_manager' THEN e.id END) AS actual_billable,
        COUNT(DISTINCT CASE WHEN (u.role='training_manager' OR COALESCE(e.billing_type,'')='Non-Billable'
            OR e.status IN ('Bench','Training')) THEN e.id END) AS actual_non_billable,
        COUNT(DISTINCT CASE WHEN COALESCE(e.billing_type,'')='Management Resource' THEN e.id END) AS actual_management_resource
    FROM employees e
    JOIN users u ON u.id=e.manager_id
    JOIN process_master p ON ((e.process_code IS NOT NULL AND TRIM(e.process_code)<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
            OR ((e.process_code IS NULL OR TRIM(e.process_code)='') AND LOWER(TRIM(e.process_name))=LOWER(TRIM(p.process_name))))
    WHERE e.status NOT IN ('Left','Resigned','Absconding')
      AND COALESCE(e.exit_case,'Active')='Active' AND p.is_active=1
      AND (? = '' OR e.tl_name = ?)
    GROUP BY e.manager_id,p.id
");
$actualRowsStmt->execute([trim((string)($_GET['tl_name']??'')),trim((string)($_GET['tl_name']??''))]);
$actualRows=$actualRowsStmt->fetchAll(PDO::FETCH_ASSOC);
$actualMap=[];
foreach ($actualRows as $r) {
    $actualMap[(int)$r['manager_id']][(int)$r['process_id']]=[
        'billable'=>(int)$r['actual_billable'],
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
        $a=$actualMap[(int)$m['id']][(int)$p['id']] ?? ['billable'=>0,'non_billable'=>0,'management_resource'=>0];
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
            <p class="small text-muted mb-0">Management defines Billable target for each Manager and Process. Non-Billable has no fixed Process target; actual usage is recorded from employee data as decided by the Manager.</p>
        </div>
        <form method="get" class="d-flex flex-wrap gap-2">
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

    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_manager_process_targets">
        <div class="table-responsive">
            <table class="table table-hover table-sm align-middle table-sortable">
                <thead><tr><th>Manager</th><th>Process</th><th>Approved Billable</th><th>Actual Billable</th><th>Actual Non-Billable</th><th>Management Resource</th><th>Difference</th></tr></thead>
                <tbody>
                <?php foreach ($managers as $m): if ($filterManager && $filterManager!==(int)$m['id']) continue; ?>
                    <?php foreach ($processes as $p): if ($filterProcess && $filterProcess!==(int)$p['id']) continue;
                        $mid=(int)$m['id']; $pid=(int)$p['id'];
                        $isConfigured=array_key_exists($pid, $targetMap[$mid] ?? []);
                        $approved=$targetMap[$mid][$pid] ?? 0;
                        $actual=$actualMap[$mid][$pid] ?? ['billable'=>0,'non_billable'=>0,'management_resource'=>0];
                        $delta=$actual['billable']-$approved;
                        if (!$isConfigured && $actual['billable']===0 && $actual['non_billable']===0 && $actual['management_resource']===0) continue;
                    ?>
                    <tr>
                        <td><?= e($m['name']) ?></td>
                        <td><strong><?= e($p['process_name']) ?></strong><br><small class="text-muted"><?= e($p['process_code']) ?></small></td>
                        <td style="min-width:135px"><input class="form-control form-control-sm" type="number" min="0" step="1" name="billable_target[<?= $mid ?>][<?= $pid ?>]" value="<?= $approved ?>" required></td>
                        <td><?= $actual['billable'] ?></td><td><?= $actual['non_billable'] ?></td><td><?= $actual['management_resource'] ?></td>
                        <td><?php if (!$isConfigured): ?><span class="badge bg-secondary">Not Set</span><?php elseif ($delta===0): ?><span class="badge bg-success">Match</span><?php else: ?><span class="badge bg-danger"><?= $delta>0?'+':'' ?><?= $delta ?> <?= $delta<0?'Short':'Excess' ?></span><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                <?php if (!$managers || !$processes): ?><tr><td colspan="7" class="text-center text-muted">Active Managers and Processes are required.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($managers && $processes): ?><button class="btn btn-primary">Save Billable Targets</button><?php endif; ?>
    </form>
</div>

<div class="content-card">
    <h5 class="section-heading">Manager-wise Approved Bench Count</h5>
    <p class="small text-muted">Bench is tracked at Manager level. Process-wise Non-Billable counts above are actual usage and are not assigned a target.</p>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_manager_bench">
        <div class="table-responsive">
            <table class="table table-hover align-middle table-sortable">
                <thead><tr><th>Manager</th><th style="width:220px">Approved Bench Count</th></tr></thead>
                <tbody>
                <?php foreach ($benchRows as $m): ?>
                    <tr><td><?= e($m['name']) ?></td><td><input class="form-control" type="number" min="0" step="1" name="bench_target[<?= (int)$m['id'] ?>]" value="<?= (int)$m['bench_target'] ?>" required></td></tr>
                <?php endforeach; ?>
                <?php if (!$benchRows): ?><tr><td colspan="2" class="text-center text-muted">No active Managers found.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($benchRows): ?><button class="btn btn-primary">Save Bench Targets</button><?php endif; ?>
    </form>
</div>
<?php layout_footer(); ?>
