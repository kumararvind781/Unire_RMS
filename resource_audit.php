<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin', 'hr', 'approver', 'manager']);

$user = current_user();
$role = (string)($user['role'] ?? '');
$params = [];
$where = app_active_employee_sql('e');
$billableWhere = app_billable_employee_sql('e', 'u');
$nonBillableWhere = app_non_billable_employee_sql('e', 'u');
$managementResourceWhere = app_management_resource_sql('e', 'u');
$effectiveBillingSql = app_effective_billing_type_sql('e', 'u');
$effectiveBillingConflictSql = app_effective_billing_type_sql('e', 'manager');
if (user_is_manager_only()) {
    $where .= ' AND e.manager_id=?';
    $params[] = (int)$user['id'];
}

// Match each employee to exactly one TL Master row by normalized TL name.
// The aggregate prevents duplicate audit rows if old data contains duplicate TL names.
$conflictSql = "
    SELECT
        e.id,e.emp_code,e.name,e.manager_id,e.tl_name,e.process_name,e.process_code,
        e.status,{$effectiveBillingConflictSql} AS billing_type,
        manager.name AS employee_manager,
        tl.tl_name AS master_tl,
        tl_manager.name AS master_manager,
        p.process_name AS master_process,
        CASE
            WHEN p.id IS NULL THEN 'Process is missing from Process Master'
            WHEN COALESCE(e.process_code,'')<>'' AND LOWER(TRIM(COALESCE(e.process_name,'')))<>LOWER(TRIM(p.process_name)) THEN 'Employee Process Name does not match Process Code'
            WHEN COALESCE(e.tl_name,'')='' AND tl.id IS NULL THEN 'Direct Manager report (no TL)'
            WHEN tl.id IS NULL THEN 'TL name is missing from TL Master'
            WHEN COALESCE(tl_by_employee_name.duplicate_count,tl_by_assignment_name.duplicate_count) > 1 THEN 'Duplicate TL name exists in TL Master'
            WHEN tl.manager_id <> e.manager_id THEN 'Employee Manager differs from TL reporting Manager'
            WHEN mapping.id IS NULL THEN 'This TL is not assigned to this Process in Master'
            WHEN LOWER(TRIM(e.name))=LOWER(TRIM(tl.tl_name)) THEN 'TL resource record (counted under its own Process)'
            ELSE 'OK'
        END AS audit_result
    FROM employees e
    LEFT JOIN users manager ON manager.id=e.manager_id
    LEFT JOIN process_master p
      ON ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
          OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
    LEFT JOIN (
        SELECT LOWER(TRIM(tl_name)) AS tl_key, MIN(id) AS id, COUNT(*) AS duplicate_count
        FROM tl_master WHERE is_active=1 GROUP BY LOWER(TRIM(tl_name))
    ) tl_by_employee_name ON tl_by_employee_name.tl_key=LOWER(TRIM(e.name))
    LEFT JOIN (
        SELECT LOWER(TRIM(tl_name)) AS tl_key, MIN(id) AS id, COUNT(*) AS duplicate_count
        FROM tl_master WHERE is_active=1 GROUP BY LOWER(TRIM(tl_name))
    ) tl_by_assignment_name ON tl_by_assignment_name.tl_key=LOWER(TRIM(COALESCE(e.tl_name,'')))
    LEFT JOIN tl_master tl ON tl.id=COALESCE(tl_by_employee_name.id,tl_by_assignment_name.id)
    LEFT JOIN users tl_manager ON tl_manager.id=tl.manager_id
    LEFT JOIN tl_process_mapping mapping ON mapping.tl_id=tl.id AND mapping.process_id=p.id
    WHERE $where
    ORDER BY audit_result,e.manager_id,e.process_name,e.name
";
$conflictStmt = $pdo->prepare($conflictSql);
$conflictStmt->execute($params);
$conflictRows = $conflictStmt->fetchAll(PDO::FETCH_ASSOC);

$countSql = "
    SELECT u.id AS manager_id,u.name AS manager_name,p.id AS process_id,
           p.process_name,p.process_code,
           COUNT(DISTINCT e.id) AS total_resources,
           COUNT(DISTINCT CASE WHEN $billableWhere THEN e.id END) AS billable,
           COUNT(DISTINCT CASE WHEN $nonBillableWhere THEN e.id END) AS non_billable,
           COUNT(DISTINCT CASE WHEN $managementResourceWhere THEN e.id END) AS management_resource,
           GROUP_CONCAT(DISTINCT CASE WHEN mapping.id IS NOT NULL THEN tl.tl_name END ORDER BY tl.tl_name SEPARATOR ', ') AS assigned_tls
    FROM employees e
    JOIN users u ON u.id=e.manager_id
    JOIN process_master p
      ON ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
          OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(p.process_name))))
    LEFT JOIN tl_master tl ON tl.manager_id=u.id AND tl.is_active=1
    LEFT JOIN tl_process_mapping mapping ON mapping.tl_id=tl.id AND mapping.process_id=p.id
    WHERE $where AND p.is_active=1
    GROUP BY u.id,u.name,p.id,p.process_name,p.process_code
    ORDER BY u.name,p.process_name
";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$countRows = $countStmt->fetchAll(PDO::FETCH_ASSOC);

$mappingSql = "
    SELECT u.name AS manager_name,tl.tl_name,p.process_name,p.process_code
    FROM tl_process_mapping m
    JOIN tl_master tl ON tl.id=m.tl_id
    LEFT JOIN users u ON u.id=tl.manager_id
    JOIN process_master p ON p.id=m.process_id
    WHERE tl.is_active=1 AND p.is_active=1
";
$mappingParams = [];
if (user_is_manager_only()) {
    $mappingSql .= ' AND tl.manager_id=?';
    $mappingParams[] = (int)$user['id'];
}
$mappingSql .= ' ORDER BY u.name,tl.tl_name,p.process_name';
$mappingStmt = $pdo->prepare($mappingSql);
$mappingStmt->execute($mappingParams);
$mappingRows = $mappingStmt->fetchAll(PDO::FETCH_ASSOC);

$issueCount = 0;
foreach ($conflictRows as $r) {
    if (!in_array($r['audit_result'], ['OK','Direct Manager report (no TL)','TL resource record (counted under its own Process)'], true)) {
        $issueCount++;
    }
}

layout_header('Resource Data Audit');
?>
<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="content-card"><div class="muted">Active employee records reviewed</div><div class="stat"><?= number_format(count($conflictRows)) ?></div></div></div>
    <div class="col-md-4"><div class="content-card"><div class="muted">Ownership / mapping issues</div><div class="stat text-danger"><?= number_format($issueCount) ?></div></div></div>
    <div class="col-md-4"><div class="content-card"><div class="muted">Manager / Process groups</div><div class="stat"><?= number_format(count($countRows)) ?></div></div></div>
</div>
<div class="content-card mb-3">
    <h5 class="section-heading">Manager-wise Process Resource Counts</h5>
    <p class="small text-muted">Each employee record is counted once in its own Manager + Process. Multiple TL mappings do not multiply employee counts. TL resource records are counted in the Process stored on their own employee record.</p>
    <div class="table-responsive"><table class="table table-sm table-hover align-middle">
        <thead><tr><th>Manager</th><th>Process</th><th>Process Code</th><th>Assigned TLs</th><th>Total</th><th>Billable</th><th>Non-Billable</th><th>Management Resource</th></tr></thead>
        <tbody><?php foreach ($countRows as $r): ?><tr>
            <td><?= e($r['manager_name']) ?></td><td><?= e($r['process_name']) ?></td><td><?= e($r['process_code']) ?></td>
            <td><?= e($r['assigned_tls'] ?: 'Direct Manager reporting') ?></td>
            <td><?= (int)$r['total_resources'] ?></td><td><?= (int)$r['billable'] ?></td><td><?= (int)$r['non_billable'] ?></td><td><?= (int)$r['management_resource'] ?></td>
        </tr><?php endforeach; ?><?php if (!$countRows): ?><tr><td colspan="8" class="text-muted">No active Manager / Process records found.</td></tr><?php endif; ?></tbody>
    </table></div>
</div>
<div class="content-card mb-3">
    <h5 class="section-heading">Employee vs Master Ownership Check</h5>
    <p class="small text-muted">Direct Manager reporting and TL resource records are shown as valid categories. Other results need review; this page is read-only.</p>
    <div class="table-responsive"><table class="table table-sm table-hover align-middle">
        <thead><tr><th>EMP Code</th><th>Employee</th><th>Employee Manager</th><th>Employee TL</th><th>Process</th><th>Master TL</th><th>Master Manager</th><th>Audit Result</th></tr></thead>
        <tbody><?php foreach ($conflictRows as $r):
            $isIssue = !in_array($r['audit_result'], ['OK','Direct Manager report (no TL)','TL resource record (counted under its own Process)'], true);
        ?><tr>
            <td><?= e($r['emp_code']) ?></td><td><?= e($r['name']) ?></td><td><?= e($r['employee_manager'] ?? '—') ?></td>
            <td><?= e($r['tl_name'] ?: 'Direct') ?></td><td><?= e($r['process_name'] ?? '—') ?> <small class="text-muted"><?= e($r['process_code'] ?? '') ?></small></td>
            <td><?= e($r['master_tl'] ?? '—') ?></td><td><?= e($r['master_manager'] ?? '—') ?></td>
            <td class="<?= $isIssue ? 'text-danger fw-semibold' : 'text-success' ?>"><?= e($r['audit_result']) ?></td>
        </tr><?php endforeach; ?><?php if (!$conflictRows): ?><tr><td colspan="8" class="text-muted">No active employee records found.</td></tr><?php endif; ?></tbody>
    </table></div>
</div>
<div class="content-card">
    <details>
        <summary style="cursor:pointer"><strong>Manager – TL – Process Master Mapping</strong> <span class="badge bg-info text-dark"><?= count($mappingRows) ?> mappings</span></summary>
        <div class="table-responsive mt-3"><table class="table table-sm table-hover"><thead><tr><th>Manager</th><th>TL</th><th>Process</th><th>Code</th></tr></thead><tbody>
        <?php foreach ($mappingRows as $r): ?><tr><td><?= e($r['manager_name'] ?? '—') ?></td><td><?= e($r['tl_name']) ?></td><td><?= e($r['process_name']) ?></td><td><?= e($r['process_code']) ?></td></tr><?php endforeach; ?>
        <?php if (!$mappingRows): ?><tr><td colspan="4" class="text-muted">No mappings found.</td></tr><?php endif; ?>
        </tbody></table></div>
    </details>
</div>
<?php layout_footer(); ?>
