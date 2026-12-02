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
$subcategories = ['Long Leave', 'Absconding', 'Terminated', 'Asked to Leave'];
$msg = '';
$kind = 'success';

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
        $find = $pdo->prepare("SELECT id,emp_code,name,status,doj,left_date,manager_id,tl_name,process_name,process_code,billing_type,account_status,exit_case FROM employees WHERE id=? FOR UPDATE");
        $find->execute([$employeeId]);
        $employee = $find->fetch(PDO::FETCH_ASSOC);
        if (!$employee) throw new RuntimeException('Employee not found.');

        if ($action === 'left') {
            $category = trim((string)($_POST['category'] ?? ''));
            $subcategory = trim((string)($_POST['subcategory'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));
            $notes = trim((string)($_POST['notes'] ?? ''));
            $leftDate = trim((string)($_POST['left_date'] ?? ''));

            if ($employee['status'] !== 'Resigned') {
                throw new RuntimeException('Only employees marked Resigned can be moved to the Left register.');
            }
            if ($category !== 'Left') throw new RuntimeException('Select the employee exit category.');
            if (!in_array($subcategory, $subcategories, true)) throw new RuntimeException('Select a valid exit subcategory.');
            if (!in_array($reason, $reasons, true)) throw new RuntimeException('Please select an exit reason.');
            $dateObj = DateTime::createFromFormat('Y-m-d', $leftDate);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $leftDate) throw new RuntimeException('Please select a valid Left Date.');

            $update = $pdo->prepare("UPDATE employees SET status='Left', exit_subcategory=?, exit_case='Non-active', account_status='Left', left_date=? WHERE id=?");
            $update->execute([$subcategory, $leftDate, $employeeId]);

            $history = $pdo->prepare("INSERT INTO employee_exit_history (employee_id,old_status,new_status,subcategory,reason,notes,changed_by) VALUES (?,?,'Left',?,?,?,?)");
            $history->execute([$employeeId, (string)$employee['status'], $subcategory, $reason, ($notes !== '' ? $notes : null), (int)$user['id']]);
            audit($pdo, (int)$user['id'], 'employee_exit_status_updated', $employeeId,
                ['status' => $employee['status'], 'left_date' => $employee['left_date']],
                ['category' => 'Left', 'subcategory' => $subcategory, 'status' => 'Left', 'left_date' => $leftDate, 'reason' => $reason, 'notes' => $notes]);
            $pdo->commit();
            $msg = 'Employee moved to Left register successfully. Rehire option is now available in the historical register.';
        } elseif ($action === 'rehire_training') {
            if ($employee['status'] !== 'Left' || ($employee['account_status'] ?? '') !== 'Left') {
                throw new RuntimeException('Only employees in the Left register can be rehired.');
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
    SELECT e.id,e.emp_code,e.name,e.status,e.account_status,e.exit_subcategory,e.doj,e.left_date,e.manager_id,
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
                <div class="col-12"><textarea class="form-control form-control-sm" name="notes" rows="2" placeholder="Additional notes (optional)"></textarea></div>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Move this employee to the Left register?');">Save HR Update</button></div>
            </form></td>
        </tr><?php endforeach; endif; ?>
        </tbody></table></div>

    <div class="d-flex justify-content-between align-items-center mb-2"><h6 class="mb-0">Left Employees – Historical Register</h6><span class="badge bg-secondary"><?= count($leftRows) ?> Records</span></div>
    <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Employee</th><th>Previous Manager / Process</th><th>Category</th><th>Subcategory</th><th>Left Date</th><th>Reason</th><th>Notes</th><th>Current Status</th><th>Action</th></tr></thead>
        <tbody><?php if (!$leftRows): ?><tr><td colspan="9" class="text-center text-muted py-4">No completed Left records found.</td></tr>
        <?php else: foreach ($leftRows as $r): ?><tr>
            <td><strong><?= e($r['name']) ?></strong><br><small class="text-muted"><?= e($r['emp_code']) ?></small></td>
            <td><?= e($r['manager_name'] ?? '—') ?><br><small class="text-muted"><?= e($r['process_name'] ?? '—') ?></small></td>
            <td>Left</td><td><?= e($r['exit_subcategory'] ?? '—') ?></td><td><?= e($r['left_date'] ?? '—') ?></td>
            <td><?= e($r['latest_reason'] ?? '—') ?></td><td><?= e($r['latest_notes'] ?? '—') ?></td>
            <td><span class="badge <?= $r['status']==='Left' ? 'bg-secondary' : 'bg-success' ?>"><?= e($r['status']) ?></span></td>
            <td class="text-nowrap"><?php if ($r['status']==='Left' && ($r['account_status'] ?? '')==='Left'): ?><button type="button" class="btn btn-sm btn-outline-primary js-rehire" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-code="<?= e($r['emp_code']) ?>">Rehire</button><?php else: ?><span class="text-muted small">Already active</span><?php endif; ?></td>
        </tr><?php endforeach; endif; ?></tbody>
    </table></div>
</div>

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
