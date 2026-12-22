<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
roles(['hr', 'admin', 'super_admin']);

$user = current_user();
$reasons = [
    'Behavior Issue', 'Performance Issue', 'Self Marriage', 'Higher Studies',
    'Career Growth', 'Health Issues', 'Family Responsibilities', 'Excess Workload',
    'Shift Timing/Weekoff', 'Dissatisfaction over Policies',
    'Concerns Involving TL/Manager', 'Concerns Involving Team Member',
    'Lack of Recognition', 'Reported bullying or harassment',
    'Employee preferred not to disclose'
];
$subcategories = ['Normal Resigned', 'Long Leave', 'Absconding', 'Terminated', 'Asked to Leave'];
$msg = '';
$kind = 'success';

// Per-HR-user acknowledgement: each HR account has its own acknowledgement row.
$pdo->exec("CREATE TABLE IF NOT EXISTS hr_process_change_notifications (
    movement_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    employee_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_hr_process_change_employee (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS hr_process_change_acknowledgements (
    movement_id BIGINT UNSIGNED NOT NULL,
    hr_user_id INT UNSIGNED NOT NULL,
    acknowledged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (movement_id, hr_user_id),
    KEY idx_hr_process_ack_user (hr_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Active Training Managers and their active TLs are used by the HR rehire form.
$trainingManagers = $pdo->query("SELECT id,name FROM users WHERE role='training_manager' AND is_active=1 ORDER BY name")
    ->fetchAll(PDO::FETCH_ASSOC);
$trainingTls = $pdo->query("SELECT id,tl_name,manager_id FROM tl_master WHERE is_active=1 ORDER BY tl_name")
    ->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $action = trim((string)($_POST['action'] ?? 'left'));
        $employeeId = (int)($_POST['employee_id'] ?? 0);
        if ($employeeId < 1) throw new RuntimeException('Invalid employee selected.');

        $pdo->beginTransaction();
        $find = $pdo->prepare("SELECT id,emp_code,name,status,doj,left_date,manager_id,tl_name,process_name,process_code,billing_type,account_status,exit_case,rehire_allowed FROM employees WHERE id=? FOR UPDATE");
        $find->execute([$employeeId]);
        $employee = $find->fetch(PDO::FETCH_ASSOC);
        if (!$employee) throw new RuntimeException('Employee not found.');

        if ($action === 'left') {
            $category = trim((string)($_POST['category'] ?? ''));
            $subcategory = trim((string)($_POST['subcategory'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));
            $notes = trim((string)($_POST['notes'] ?? ''));
            $leftDate = trim((string)($_POST['left_date'] ?? ''));
            $rehireAllowed = isset($_POST['do_not_rehire']) ? 0 : 1;

            if ($employee['status'] !== 'Resigned') {
                throw new RuntimeException('Only employees marked Resigned can be moved to the Left register.');
            }
            if ($category !== 'Left') throw new RuntimeException('Select the employee exit category.');
            if (!in_array($subcategory, $subcategories, true)) throw new RuntimeException('Select a valid exit subcategory.');
            if (!in_array($reason, $reasons, true)) throw new RuntimeException('Please select an exit reason.');
            $dateObj = DateTime::createFromFormat('Y-m-d', $leftDate);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $leftDate) throw new RuntimeException('Please select a valid Left Date.');

            $update = $pdo->prepare("UPDATE employees SET status='Left', exit_subcategory=?, exit_case='Non-active', account_status='Left', left_date=?, rehire_allowed=? WHERE id=?");
            $update->execute([$subcategory, $leftDate, $rehireAllowed, $employeeId]);

            $history = $pdo->prepare("INSERT INTO employee_exit_history (employee_id,old_status,new_status,subcategory,reason,notes,changed_by) VALUES (?,?,'Left',?,?,?,?)");
            $history->execute([$employeeId, (string)$employee['status'], $subcategory, $reason, ($notes !== '' ? $notes : null), (int)$user['id']]);
            audit($pdo, (int)$user['id'], 'employee_exit_status_updated', $employeeId,
                ['status' => $employee['status'], 'left_date' => $employee['left_date']],
                ['category' => 'Left', 'subcategory' => $subcategory, 'status' => 'Left', 'left_date' => $leftDate, 'rehire_allowed' => $rehireAllowed, 'reason' => $reason, 'notes' => $notes]);
            $pdo->commit();
            $msg = $rehireAllowed
                ? 'Employee moved to Left register. Rehire is available in the historical register.'
                : 'Employee moved to Left register and marked Not to Rehire. Rehire is disabled.';
        } elseif ($action === 'ack_process_change') {
            $movementId = (int)($_POST['movement_id'] ?? 0);
            if ($movementId < 1) throw new RuntimeException('Invalid process-change notification.');
            $exists = $pdo->prepare("SELECT movement_id FROM hr_process_change_notifications WHERE movement_id=?");
            $exists->execute([$movementId]);
            if (!$exists->fetchColumn()) throw new RuntimeException('This process-change notification is no longer available.');
            $ack = $pdo->prepare("INSERT IGNORE INTO hr_process_change_acknowledgements (movement_id,hr_user_id) VALUES (?,?)");
            $ack->execute([$movementId, (int)$user['id']]);
            $pdo->commit();
            $msg = 'Employee process change marked as updated.';
            if (
                !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
            ) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'message' => $msg,
                    'movement_id' => $movementId,
                    'acknowledged_at' => date('Y-m-d H:i:s'),
                ]);
                exit;
            }
        } elseif ($action === 'rehire_training') {
            if ($employee['status'] !== 'Left' || ($employee['account_status'] ?? '') !== 'Left') {
                throw new RuntimeException('Only employees in the Left register can be rehired.');
            }
            if ((int)($employee['rehire_allowed'] ?? 1) !== 1) {
                throw new RuntimeException('This employee is marked Not to Rehire. HR cannot reactivate this record.');
            }
            $joiningDate = trim((string)($_POST['joining_date'] ?? ''));
            $trainingManagerId = (int)($_POST['training_manager_id'] ?? 0);
            $trainingTlId = (int)($_POST['training_tl_id'] ?? 0);
            $notes = trim((string)($_POST['rehire_notes'] ?? ''));
            $dateObj = DateTime::createFromFormat('Y-m-d', $joiningDate);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $joiningDate) throw new RuntimeException('Please select a valid new Joining Date.');

            $managerCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='training_manager' AND is_active=1");
            $managerCheck->execute([$trainingManagerId]);
            if (!$managerCheck->fetchColumn()) throw new RuntimeException('Select an active Training Manager.');

            $tlCheck = $pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $tlCheck->execute([$trainingTlId, $trainingManagerId]);
            $trainingTlName = (string)($tlCheck->fetchColumn() ?: '');
            if ($trainingTlName === '') throw new RuntimeException('Select a Training TL belonging to the selected Training Manager.');

            $trainingProcess = $pdo->query("SELECT process_name,process_code FROM process_master WHERE is_active=1 AND LOWER(TRIM(process_name))='training' ORDER BY id LIMIT 1")
                ->fetch(PDO::FETCH_ASSOC);
            if (!$trainingProcess) throw new RuntimeException('Active Training process was not found in Process Management. Please activate the Training process first.');

            // Re-activate the same employee record; employee code and prior exit history remain intact.
            $update = $pdo->prepare("UPDATE employees SET doj=?,manager_id=?,tl_name=?,process_name=?,process_code=?,status='Training',billing_type='Non-Billable',account_status='Working',left_date=NULL,exit_subcategory=NULL,exit_case='Active',last_movement_date=? WHERE id=?");
            $update->execute([$joiningDate, $trainingManagerId, $trainingTlName, $trainingProcess['process_name'], $trainingProcess['process_code'], $joiningDate, $employeeId]);

            $historyNotes = 'Rehired into Training. New joining date: ' . $joiningDate . '; Training Manager ID: ' . $trainingManagerId . '; Training TL: ' . $trainingTlName;
            if ($notes !== '') $historyNotes .= '; Notes: ' . $notes;
            $history = $pdo->prepare("INSERT INTO employee_exit_history (employee_id,old_status,new_status,subcategory,reason,notes,changed_by) VALUES (?,?,'Training','Training','Rehire',?,?)");
            $history->execute([$employeeId, (string)$employee['status'], $historyNotes, (int)$user['id']]);
            audit($pdo, (int)$user['id'], 'employee_rehired_to_training', $employeeId,
                ['status' => $employee['status'], 'manager_id' => $employee['manager_id'], 'doj' => $employee['doj']],
                ['status' => 'Training', 'account_status' => 'Working', 'manager_id' => $trainingManagerId, 'tl_name' => $trainingTlName, 'process_name' => $trainingProcess['process_name'], 'doj' => $joiningDate]);
            $pdo->commit();
            $msg = 'Employee rehired successfully and assigned to the selected Training Manager and Training TL.';
        } else {
            throw new RuntimeException('Invalid HR action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Unable to update employee status. ' . $e->getMessage();
        $kind = 'danger';
        if (
            !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
            strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
        ) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => $msg]);
            exit;
        }
    }
}

// A resignation nomination is queued for HR independently of account_status/exit_case values.
$pendingRows = $pdo->query(" 
    SELECT e.id,e.emp_code,e.name,e.status,e.doj,e.manager_id,e.process_name,e.tl_name,
           u.name AS manager_name
    FROM employees e LEFT JOIN users u ON u.id=e.manager_id
    WHERE e.status='Resigned'
    ORDER BY e.updated_at DESC,e.name
")->fetchAll(PDO::FETCH_ASSOC);

$leftRows = $pdo->query(" 
    SELECT e.id,e.emp_code,e.name,e.status,e.account_status,e.rehire_allowed,e.exit_subcategory,e.doj,e.left_date,e.manager_id,
           e.process_name,e.tl_name,u.name AS manager_name,
           h.reason AS latest_reason,h.notes AS latest_notes,h.changed_at AS latest_changed_at,
           actor.name AS changed_by_name
    FROM employees e
    LEFT JOIN users u ON u.id=e.manager_id
    LEFT JOIN employee_exit_history h ON h.id=(SELECT MAX(h2.id) FROM employee_exit_history h2 WHERE h2.employee_id=e.id AND h2.new_status='Left')
    LEFT JOIN users actor ON actor.id=h.changed_by
    WHERE EXISTS (SELECT 1 FROM employee_exit_history hx WHERE hx.employee_id=e.id AND hx.new_status='Left')
    ORDER BY h.changed_at DESC,e.name
")->fetchAll(PDO::FETCH_ASSOC);

// Complete Keka acknowledgement history across all HR users.
$kekaAcknowledgementHistory = $pdo->query("
    SELECT a.movement_id,a.acknowledged_at,
           e.emp_code,e.name AS employee_name,
           u.name AS acknowledged_by,u.email AS acknowledged_by_email
    FROM hr_process_change_acknowledgements a
    INNER JOIN hr_process_change_notifications n ON n.movement_id=a.movement_id
    LEFT JOIN employees e ON e.id=n.employee_id
    LEFT JOIN users u ON u.id=a.hr_user_id
    ORDER BY a.acknowledged_at DESC,a.movement_id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$processChangeRows = $pdo->prepare("
    SELECT n.movement_id,n.employee_id,n.created_at,em.movement_date,em.reason,em.old_data,em.new_data,
           e.name,e.emp_code,mr.final_decision_at,approver.name AS final_approver_name
    FROM hr_process_change_notifications n
    INNER JOIN employee_movements em ON em.id=n.movement_id
    INNER JOIN employees e ON e.id=n.employee_id
    LEFT JOIN movement_requests mr ON mr.id=em.movement_request_id
    LEFT JOIN users approver ON approver.id=mr.final_decision_by
    LEFT JOIN hr_process_change_acknowledgements a
      ON a.movement_id=n.movement_id AND a.hr_user_id=?
    WHERE a.movement_id IS NULL
    ORDER BY COALESCE(mr.final_decision_at,n.created_at) DESC,n.movement_id DESC
");
$processChangeRows->execute([(int)$user['id']]);
$processChangeRows = $processChangeRows->fetchAll(PDO::FETCH_ASSOC);
foreach ($processChangeRows as &$notification) {
    $notification['old_snapshot'] = json_decode((string)$notification['old_data'], true) ?: [];
    $notification['new_snapshot'] = json_decode((string)$notification['new_data'], true) ?: [];
}
unset($notification);

layout_header('Exit & Leave Management');
?>
<div class="content-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div><h5 class="section-heading mb-1">Employee Exit & Leave Management</h5>
        <p class="text-muted small mb-0">Manager resignation nominations are reviewed by HR. Completed exits remain in the Left register, where HR can rehire an employee into Training.</p></div>
        <span class="badge bg-secondary"><?= count($pendingRows) ?> Pending HR Records</span>
    </div>
    <?php if ($msg !== ''): ?><div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div><?php endif; ?>

    <h6 class="mb-2">Pending Resigned Employees</h6>
    <div class="table-responsive mb-4"><table class="table table-hover align-middle">
        <thead><tr><th>Employee</th><th>Manager / Process</th><th>Current Status</th><th>HR Classification</th></tr></thead>
        <tbody>
        <?php if (!$pendingRows): ?><tr><td colspan="4" class="text-center text-muted py-4">No resigned employees are waiting for HR action.</td></tr>
        <?php else: foreach ($pendingRows as $r): ?><tr>
            <td><strong><?= e($r['name']) ?></strong><br><small class="text-muted"><?= e($r['emp_code']) ?></small></td>
            <td><?= e($r['manager_name'] ?? '—') ?><br><small class="text-muted"><?= e($r['process_name'] ?? '—') ?><?= !empty($r['tl_name']) ? ' / ' . e($r['tl_name']) : '' ?></small></td>
            <td><span class="badge bg-warning text-dark">Resigned</span></td>
            <td style="min-width:330px"><form method="post" class="row g-2"><?= csrf_field() ?>
                <input type="hidden" name="action" value="left"><input type="hidden" name="employee_id" value="<?= (int)$r['id'] ?>">
                <div class="col-12"><label class="form-label small mb-1">Category</label><select class="form-select form-select-sm js-category" name="category" required><option value="">Select Category</option><option value="Left">Left</option></select></div>
                <div class="col-12 js-subcategory-wrap" style="display:none"><label class="form-label small mb-1">Subcategory</label><select class="form-select form-select-sm js-subcategory" name="subcategory"><option value="">Select Subcategory</option><?php foreach ($subcategories as $sc): ?><option value="<?= e($sc) ?>"><?= e($sc) ?></option><?php endforeach; ?></select></div>
                <div class="col-12 js-reason-wrap" style="display:none"><label class="form-label small mb-1">Reason</label><select class="form-select form-select-sm js-reason" name="reason"><option value="">Select Reason</option><?php foreach ($reasons as $reasonOption): ?><option value="<?= e($reasonOption) ?>"><?= e($reasonOption) ?></option><?php endforeach; ?></select></div>
                <div class="col-12 js-date-wrap" style="display:none"><label class="form-label small mb-1">Left Date</label><input class="form-control form-control-sm" type="date" name="left_date" value="<?= e(date('Y-m-d')) ?>"></div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" value="1" name="do_not_rehire" id="noRehire<?= (int)$r['id'] ?>"><label class="form-check-label small" for="noRehire<?= (int)$r['id'] ?>">Not to Rehire (permanent restriction)</label></div></div>
                <div class="col-12"><textarea class="form-control form-control-sm" name="notes" rows="2" placeholder="Additional notes (optional)"></textarea></div>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Move this employee to the Left register?');">Save HR Update</button></div>
            </form></td>
        </tr><?php endforeach; endif; ?>
        </tbody></table></div>

    <div class="d-flex justify-content-between align-items-center mb-2"><h6 class="mb-0">Left Employees – Historical Register</h6><span class="badge bg-secondary"><?= count($leftRows) ?> Records</span></div>
    <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Employee</th><th>Previous Manager / Process</th><th>Category</th><th>Subcategory</th><th>Left Date</th><th>Reason</th><th>Notes</th><th>Rehire Eligibility</th><th>Current Status</th><th>Action</th></tr></thead>
        <tbody><?php if (!$leftRows): ?><tr><td colspan="10" class="text-center text-muted py-4">No completed Left records found.</td></tr>
        <?php else: foreach ($leftRows as $r): ?><tr>
            <td><strong><?= e($r['name']) ?></strong><br><small class="text-muted"><?= e($r['emp_code']) ?></small></td>
            <td><?= e($r['manager_name'] ?? '—') ?><br><small class="text-muted"><?= e($r['process_name'] ?? '—') ?></small></td>
            <td>Left</td><td><?= e($r['exit_subcategory'] ?? '—') ?></td><td><?= e($r['left_date'] ?? '—') ?></td>
            <td><?= e($r['latest_reason'] ?? '—') ?></td><td><?= e($r['latest_notes'] ?? '—') ?></td>
            <td><?php if ((int)($r['rehire_allowed'] ?? 1) === 1): ?><span class="badge bg-success">Rehire Allowed</span><?php else: ?><span class="badge bg-danger">Not to Rehire</span><?php endif; ?></td>
            <td><span class="badge <?= $r['status']==='Left' ? 'bg-secondary' : 'bg-success' ?>"><?= e($r['status']) ?></span></td>
            <td class="text-nowrap"><?php if ($r['status']==='Left' && ($r['account_status'] ?? '')==='Left' && (int)($r['rehire_allowed'] ?? 1) === 1): ?><button type="button" class="btn btn-sm btn-outline-primary js-rehire" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-code="<?= e($r['emp_code']) ?>">Rehire</button><?php elseif ((int)($r['rehire_allowed'] ?? 1) !== 1): ?><span class="text-danger small fw-semibold">Not to Rehire</span><?php else: ?><span class="text-muted small">Already active</span><?php endif; ?></td>
        </tr><?php endforeach; endif; ?></tbody>
    </table></div>
</div>

<div class="content-card mt-4" id="kekaAcknowledgementHistory">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
      <h5 class="section-heading mb-1">Keka Acknowledgement History</h5>
      <p class="text-muted small mb-0">Shows which HR user acknowledged each approved process change and when.</p>
    </div>
    <span class="badge bg-secondary" id="kekaHistoryCount"><?= count($kekaAcknowledgementHistory) ?> Records</span>
  </div>
  <div class="row g-2 mb-3">
    <div class="col-md-6">
      <input type="search" class="form-control" id="kekaHistorySearch" placeholder="Search employee, code, movement ID, HR name or email">
    </div>
    <div class="col-md-4">
      <select class="form-select" id="kekaHistoryHrFilter">
        <option value="">All HR Users</option>
        <?php
          $historyHrUsers = [];
          foreach ($kekaAcknowledgementHistory as $historyRow) {
              $hrKey = (string)($historyRow['acknowledged_by_email'] ?? $historyRow['acknowledged_by'] ?? '');
              if ($hrKey !== '') $historyHrUsers[$hrKey] = (string)($historyRow['acknowledged_by'] ?? 'Unknown HR') . (!empty($historyRow['acknowledged_by_email']) ? ' (' . $historyRow['acknowledged_by_email'] . ')' : '');
          }
          asort($historyHrUsers, SORT_NATURAL | SORT_FLAG_CASE);
          foreach ($historyHrUsers as $hrValue => $hrLabel):
        ?>
          <option value="<?= e($hrValue) ?>"><?= e($hrLabel) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle" id="kekaHistoryTable">
      <thead><tr><th>Employee</th><th>Employee Code</th><th>Movement ID</th><th>Acknowledged By</th><th>HR Email</th><th>Acknowledged At</th></tr></thead>
      <tbody>
      <?php if (!$kekaAcknowledgementHistory): ?>
        <tr class="js-keka-history-empty"><td colspan="6" class="text-center text-muted py-4">No Keka acknowledgements recorded yet.</td></tr>
      <?php else: foreach ($kekaAcknowledgementHistory as $historyRow): ?>
        <tr data-hr-filter="<?= e((string)($historyRow['acknowledged_by_email'] ?? $historyRow['acknowledged_by'] ?? '')) ?>">
          <td><?= e($historyRow['employee_name'] ?? 'Employee record unavailable') ?></td>
          <td><?= e($historyRow['emp_code'] ?? '—') ?></td>
          <td><?= (int)$historyRow['movement_id'] ?></td>
          <td><?= e($historyRow['acknowledged_by'] ?? 'Unknown HR user') ?></td>
          <td><?= e($historyRow['acknowledged_by_email'] ?? '—') ?></td>
          <td><?= e($historyRow['acknowledged_at']) ?></td>
        </tr>
      <?php endforeach; endif; ?>
      <tr id="kekaHistoryNoMatch" style="display:none"><td colspan="6" class="text-center text-muted py-4">No matching acknowledgement records found.</td></tr>
      </tbody>
    </table>
  </div>
</div>

<?php if ($processChangeRows): ?>
<div class="modal fade" id="hrProcessChangeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header">
      <h5 class="modal-title">Recently Approved Process Changes <span class="badge bg-info text-dark" id="hrProcessChangeCount"><?= count($processChangeRows) ?></span></h5>
      <button type="button" class="btn-close js-close-process-change" data-bs-dismiss="modal" aria-label="Close for now"></button>
    </div>
    <div class="modal-body">
      <p class="small text-muted">These employees have been moved to a different process after Final Approval. Click Update after HR has updated the employee details in Keka. Each HR user acknowledges these items separately.</p>
      <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Employee</th><th>Old Process</th><th>New Process</th><th>Final Approved</th><th>Approved By</th><th>Action</th></tr></thead><tbody>
        <?php foreach ($processChangeRows as $n):
          $oldSnap=$n['old_snapshot']; $newSnap=$n['new_snapshot']; ?>
          <tr data-movement-id="<?= (int)$n['movement_id'] ?>">
            <td><strong><?= e($n['name']) ?></strong><br><small class="text-muted"><?= e($n['emp_code']) ?></small></td>
            <td><?= e(($oldSnap['process_name'] ?? '—') . (!empty($oldSnap['process_code']) ? ' / '.$oldSnap['process_code'] : '')) ?></td>
            <td><strong><?= e(($newSnap['process_name'] ?? '—') . (!empty($newSnap['process_code']) ? ' / '.$newSnap['process_code'] : '')) ?></strong></td>
            <td><?= e($n['final_decision_at'] ?? $n['movement_date'] ?? '—') ?></td>
            <td><?= e($n['final_approver_name'] ?? '—') ?></td>
            <td><form method="post" class="m-0 js-ack-process-change"><?= csrf_field() ?>
              <input type="hidden" name="action" value="ack_process_change">
              <input type="hidden" name="movement_id" value="<?= (int)$n['movement_id'] ?>">
              <button type="submit" class="btn btn-sm btn-success">Mark Updated in Keka</button>
              <div class="small text-danger mt-1 js-ack-error" aria-live="polite"></div>
            </form></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </div>
    <div class="modal-footer"><small class="text-muted me-auto">The popup closes automatically when all listed employees are acknowledged.</small><button type="button" class="btn btn-outline-secondary js-close-process-change" data-bs-dismiss="modal">Close for now</button></div>
  </div></div>
</div>
<?php endif; ?>

<div class="modal fade" id="rehireTrainingModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title">Rehire Employee – Training</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <form method="post" id="rehireTrainingForm">
      <div class="modal-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="rehire_training"><input type="hidden" name="employee_id" id="rehireEmployeeId">
        <div class="alert alert-light border"><strong id="rehireEmployeeLabel"></strong><div class="small text-muted">This reactivates the existing employee record. Previous exit history is retained.</div></div>
        <div class="row g-3">
          <div class="col-md-4"><label class="form-label">New Joining Date</label><input class="form-control" type="date" name="joining_date" value="<?= e(date('Y-m-d')) ?>" required></div>
          <div class="col-md-4"><label class="form-label">Training Manager</label><select class="form-select" name="training_manager_id" id="rehireTrainingManager" required><option value="">Select Training Manager</option><?php foreach($trainingManagers as $tm): ?><option value="<?= (int)$tm['id'] ?>"><?= e($tm['name']) ?></option><?php endforeach; ?></select></div>
          <div class="col-md-4"><label class="form-label">Training TL</label><select class="form-select" name="training_tl_id" id="rehireTrainingTl" required><option value="">Select Training TL</option></select></div>
          <div class="col-12"><label class="form-label">Notes (optional)</label><textarea class="form-control" name="rehire_notes" rows="2" placeholder="Rehire notes"></textarea></div>
        </div>
        <div class="alert alert-info mt-3 mb-0 small">After saving: Status = Training, Billing = Non-Billable, Account = Working, and the employee is assigned to the selected Training Manager and TL.</div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" onclick="return confirm('Rehire this employee into Training?');">Confirm Rehire</button></div>
    </form>
  </div></div>
</div>
<script>
let processChangeModalEl = document.getElementById('hrProcessChangeModal');

function cleanupProcessChangeModal() {
    const modalEl = document.getElementById('hrProcessChangeModal');
    if (!modalEl) return;
    modalEl.classList.remove('show');
    modalEl.style.display = 'none';
    modalEl.setAttribute('aria-hidden', 'true');
    modalEl.removeAttribute('aria-modal');
    document.body.classList.remove('modal-open');
    document.querySelectorAll('.modal-backdrop').forEach(backdrop => backdrop.remove());
}

function showProcessChangeModal() {
    processChangeModalEl = document.getElementById('hrProcessChangeModal');
    if (!processChangeModalEl) return;
    if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(processChangeModalEl).show();
    } else {
        processChangeModalEl.classList.add('show');
        processChangeModalEl.style.display = 'block';
        processChangeModalEl.removeAttribute('aria-hidden');
        processChangeModalEl.setAttribute('aria-modal', 'true');
        document.body.classList.add('modal-open');
        if (!document.getElementById('hrProcessChangeFallbackBackdrop')) {
            const backdrop = document.createElement('div');
            backdrop.id = 'hrProcessChangeFallbackBackdrop';
            backdrop.className = 'modal-backdrop fade show';
            document.body.appendChild(backdrop);
        }
    }
}

// Open only once. The old DOMContentLoaded + window.load calls could reopen
// the popup after a user had already closed it.
document.addEventListener('DOMContentLoaded', showProcessChangeModal, { once: true });

// Close for now hides the popup only; it does not acknowledge or delete anything.
document.addEventListener('click', event => {
    const button = event.target.closest('.js-close-process-change');
    if (!button) return;
    const modalEl = document.getElementById('hrProcessChangeModal');
    if (!modalEl) return;
    if (window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
    } else {
        cleanupProcessChangeModal();
    }
});

document.getElementById('hrProcessChangeModal')?.addEventListener('hidden.bs.modal', cleanupProcessChangeModal);

// Check for final approvals while HR keeps this page open.
// Only the notification modal is refreshed; the rest of the page and unsaved form data stay intact.
let processNotificationCheckRunning = false;
async function checkForNewProcessApprovals() {
    if (processNotificationCheckRunning || document.hidden) return;
    processNotificationCheckRunning = true;
    try {
        const response = await fetch(window.location.href, {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (!response.ok) return;

        const html = await response.text();
        const parsed = new DOMParser().parseFromString(html, 'text/html');
        const incomingModal = parsed.getElementById('hrProcessChangeModal');
        if (!incomingModal) return;

        const currentModal = document.getElementById('hrProcessChangeModal');
        const currentIds = new Set(
            Array.from(currentModal?.querySelectorAll('[data-movement-id]') || [])
                .map(node => node.getAttribute('data-movement-id'))
        );
        const incomingIds = Array.from(
            incomingModal.querySelectorAll('[data-movement-id]')
        ).map(node => node.getAttribute('data-movement-id'));
        const hasNewNotification = incomingIds.some(id => !currentIds.has(id));

        if (hasNewNotification) {
            const replaceAndShow = function () {
                const activeModal = document.getElementById('hrProcessChangeModal');
                const freshModal = document.importNode(incomingModal, true);

                if (activeModal) activeModal.replaceWith(freshModal);
                else document.body.appendChild(freshModal);

                processChangeModalEl = document.getElementById('hrProcessChangeModal');
                showProcessChangeModal();
            };

            if (currentModal && window.bootstrap && window.bootstrap.Modal) {
                const instance = window.bootstrap.Modal.getInstance(currentModal);
                if (instance && currentModal.classList.contains('show')) {
                    currentModal.addEventListener('hidden.bs.modal', replaceAndShow, { once: true });
                    instance.hide();
                } else {
                    replaceAndShow();
                }
            } else {
                replaceAndShow();
            }
        }
    } catch (error) {
        // Silent retry on the next interval; do not interrupt HR's work.
    } finally {
        processNotificationCheckRunning = false;
    }
}
window.setInterval(checkForNewProcessApprovals, 15000);
// Acknowledge one process-change item without reloading the entire HR page.
document.querySelectorAll('.js-ack-process-change').forEach(form => {
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        const errorBox = form.querySelector('.js-ack-error');
        const row = form.closest('tr');
        if (!button || !row) return;

        button.disabled = true;
        button.textContent = 'Saving...';
        errorBox.textContent = '';

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const result = await response.json();
            if (!response.ok || !result.ok) {
                throw new Error(result.message || 'Unable to save acknowledgement.');
            }

            row.remove();

            const tbody = document.querySelector('#hrProcessChangeModal tbody');
            const remainingRows = tbody ? tbody.querySelectorAll('tr[data-movement-id]').length : 0;
            const countBadge = document.getElementById('hrProcessChangeCount');
            if (countBadge) countBadge.textContent = String(remainingRows);

            if (remainingRows === 0) {
                const modalEl = document.getElementById('hrProcessChangeModal');
                if (modalEl && window.bootstrap && window.bootstrap.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                } else if (modalEl) {
                    modalEl.remove();
                    document.querySelectorAll('.modal-backdrop').forEach(backdrop => backdrop.remove());
                    document.body.classList.remove('modal-open');
                }
            }
        } catch (error) {
            button.disabled = false;
            button.textContent = 'Mark Updated in Keka';
            errorBox.textContent = error.message || 'Unable to save acknowledgement.';
        }
    });
});

// Client-side search and HR-user filter for the acknowledgement audit table.
const kekaHistorySearch = document.getElementById('kekaHistorySearch');
const kekaHistoryHrFilter = document.getElementById('kekaHistoryHrFilter');
function filterKekaAcknowledgementHistory() {
    const query = (kekaHistorySearch?.value || '').trim().toLowerCase();
    const hrFilter = (kekaHistoryHrFilter?.value || '').toLowerCase();
    const rows = Array.from(document.querySelectorAll('#kekaHistoryTable tbody tr[data-hr-filter]'));
    let visible = 0;
    rows.forEach(row => {
        const matchesText = !query || row.textContent.toLowerCase().includes(query);
        const matchesHr = !hrFilter || (row.dataset.hrFilter || '').toLowerCase() === hrFilter;
        const show = matchesText && matchesHr;
        row.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    const noMatch = document.getElementById('kekaHistoryNoMatch');
    if (noMatch) noMatch.style.display = visible === 0 ? '' : 'none';
}
kekaHistorySearch?.addEventListener('input', filterKekaAcknowledgementHistory);
kekaHistoryHrFilter?.addEventListener('change', filterKekaAcknowledgementHistory);

const rehireTls = <?= json_encode($trainingTls, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
document.querySelectorAll('.js-category').forEach(function(category){
    const form=category.closest('form'), subWrap=form.querySelector('.js-subcategory-wrap'), reasonWrap=form.querySelector('.js-reason-wrap'), dateWrap=form.querySelector('.js-date-wrap');
    const sub=form.querySelector('.js-subcategory'), reason=form.querySelector('.js-reason'), date=form.querySelector('[name="left_date"]');
    function sync(){const show=category.value==='Left'; subWrap.style.display=show?'':'none'; reasonWrap.style.display=show?'':'none'; dateWrap.style.display=show?'':'none'; sub.required=show; reason.required=show; date.required=show; if(!show){sub.value='';reason.value='';}}
    category.addEventListener('change',sync); sync();
});
const rehireManager=document.getElementById('rehireTrainingManager');
const rehireTl=document.getElementById('rehireTrainingTl');
function fillRehireTls(){
    const managerId=Number(rehireManager.value); rehireTl.innerHTML='<option value="">Select Training TL</option>';
    rehireTls.filter(t=>Number(t.manager_id)===managerId).forEach(t=>rehireTl.add(new Option(t.tl_name,t.id)));
}
rehireManager.addEventListener('change',fillRehireTls);
document.querySelectorAll('.js-rehire').forEach(btn=>btn.addEventListener('click',()=>{
    document.getElementById('rehireEmployeeId').value=btn.dataset.id;
    document.getElementById('rehireEmployeeLabel').textContent=btn.dataset.code+' – '+btn.dataset.name;
    document.getElementById('rehireTrainingForm').reset();
    document.getElementById('rehireEmployeeId').value=btn.dataset.id;
    fillRehireTls();
    if(window.bootstrap&&bootstrap.Modal) bootstrap.Modal.getOrCreateInstance(document.getElementById('rehireTrainingModal')).show();
    else alert('Rehire popup could not open because Bootstrap JavaScript is not loaded.');
}));
</script>
<?php layout_footer(); ?>
