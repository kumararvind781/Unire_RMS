<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
roles(['manager','training_manager','admin','super_admin','approver']);

$user = current_user();
$uid = (int)$user['id'];
$role = (string)$user['role'];
$isManager = $role === 'manager';
$isTrainingManager = $role === 'training_manager';

$managers = $pdo->query("SELECT id,name FROM users WHERE role='manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$trainingManagers = $pdo->query("SELECT id,name FROM users WHERE role='training_manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$tls = $pdo->query("SELECT id,tl_name,manager_id FROM tl_master WHERE is_active=1 ORDER BY tl_name")->fetchAll(PDO::FETCH_ASSOC);
$processes = $pdo->query("SELECT p.id,p.process_name,p.process_code,m.tl_id,t.manager_id FROM process_master p JOIN tl_process_mapping m ON m.process_id=p.id JOIN tl_master t ON t.id=m.tl_id WHERE p.is_active=1 AND t.is_active=1 ORDER BY p.process_name")->fetchAll(PDO::FETCH_ASSOC);
$employees = $pdo->query("SELECT id,emp_code,name,manager_id,doj,process_name,process_code,employee_role,status,designation,department,system_expertise,destinations,shift_time,working_days,week_offs,tl_name FROM employees WHERE COALESCE(exit_case,'Active')='Active' AND status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$prefillEmployeeId = (int)($_GET['employee_id'] ?? 0);
$quickMode = (string)($_GET['quick'] ?? '') === '1';
$submittedCode = null;
$shifts = ['09:30 AM - 06:30 PM','10:00 AM - 07:00 PM','10:30 AM - 07:30 PM','11:00 AM - 08:00 PM'];
$days = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
$msg=''; $kind='';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $reason = trim((string)($_POST['movement_reason'] ?? ''));
        if (!in_array($reason,['Replacement','Bench','Downsize','Suspension'],true)) throw new RuntimeException('Select a valid movement reason.');
        $moveDate = trim((string)($_POST['movement_date'] ?? ''));
        if (!$moveDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$moveDate)) throw new RuntimeException('Select a valid movement date.');

        $requestManagerId = ($isManager || $isTrainingManager) ? $uid : (int)($_POST['request_manager_id'] ?? 0);
        $requestRole = ($isManager || $isTrainingManager) ? $role : 'manager';
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role=? AND is_active=1");
        $q->execute([$requestManagerId, $requestRole]);
        if (!$q->fetchColumn()) throw new RuntimeException('Select a valid requesting Manager / Training Manager.');

        // For Manager logins, Downsize / Suspension is restricted server-side to their own team.
        $isDownsizeSuspension = in_array($reason, ['Downsize', 'Suspension'], true);
        $sourceManagerId = (($isManager || $isTrainingManager) && $isDownsizeSuspension)
            ? $uid
            : (int)($_POST['source_manager_id'] ?? 0);
        $sourceRole='';
        $q=$pdo->prepare("SELECT role FROM users WHERE id=? AND is_active=1 AND role IN ('manager','training_manager')");
        $q->execute([$sourceManagerId]); $sourceRole=(string)($q->fetchColumn() ?: '');
        $sourceTlId=(int)($_POST['source_tl_id'] ?? 0);
        $sourceProcessId=(int)($_POST['source_process_id'] ?? 0);
        $employeeId=(int)($_POST['employee_id'] ?? 0);
        $resourceRole=trim((string)($_POST['resource_role'] ?? ''));
        $isReplacement=in_array($reason,['Replacement','Bench'],true);
        // New resources are registered through the separate Add New Resource page.
        if ($employeeId<1) throw new RuntimeException('Select an existing employee. New resources must be registered through Add New Resource.');
        $q=$pdo->prepare("SELECT * FROM employees WHERE id=? AND COALESCE(exit_case,'Active')='Active' AND status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')");
        $q->execute([$employeeId]); $employee=$q->fetch(PDO::FETCH_ASSOC);
        if (!$employee) throw new RuntimeException('Selected employee is not available.');

        $sourceTlName=''; $sourceProcessName=''; $targetTlName=''; $targetManagerId=$requestManagerId;
        $targetTrainingManagerId=null; $targetTlId=0; $newProcessName=null; $newProcessCode=null;
        $newRole=$employee['employee_role'] ?? $resourceRole ?: null;
        $newStatus=$employee['status'] ?? null; $newShift=$employee['shift_time'] ?? null;
        $workingDays=$employee['working_days'] ?? null; $weekOffs=$employee['week_offs'] ?? null;
        $floorId=null; $blockId=null; $stage='pending_final';

        if ($isReplacement) {
            if (!$sourceManagerId || !$sourceRole) throw new RuntimeException('Select Movement From Manager / Training Manager.');
            $q=$pdo->prepare("SELECT id,tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $q->execute([$sourceTlId,$sourceManagerId]); $srcTl=$q->fetch(PDO::FETCH_ASSOC);
            if (!$srcTl) throw new RuntimeException('Select a valid source TL.');
            $sourceTlName=(string)$srcTl['tl_name'];
            if ($sourceRole==='training_manager') {
                $sourceProcessName='Training';
                if ($sourceProcessId!==0) throw new RuntimeException('Training source process is selected automatically.');
            } else {
                $q=$pdo->prepare("SELECT p.process_name FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$sourceProcessId,$sourceTlId]); $sourceProcessName=(string)($q->fetchColumn() ?: '');
                if (!$sourceProcessName) throw new RuntimeException('Select a valid source Process.');
            }
            if ((int)$employee['manager_id']!==$sourceManagerId || strcasecmp((string)$employee['tl_name'],$sourceTlName)!==0) throw new RuntimeException('Employee does not belong to the selected source Manager and TL.');
                if ($sourceRole==='manager' && $resourceRole!=='All' && strcasecmp((string)$employee['process_name'],$sourceProcessName)!==0) throw new RuntimeException('Employee does not belong to the selected source Process.');
                if ($sourceRole==='training_manager' && strcasecmp((string)$employee['process_name'],'Training')!==0 && strcasecmp((string)$employee['status'],'Training')!==0) throw new RuntimeException('Selected employee is not in the selected Training team.');

            if ($reason==='Replacement' && !in_array($resourceRole,['Maker','Checker','All'],true)) throw new RuntimeException('Select Maker, Checker or All under Resource Required.');
            if ($reason==='Bench' && !in_array($resourceRole,['Maker','Checker','All'],true)) throw new RuntimeException('Select Maker, Checker or All for Bench.');

            // Enforce Maker / Checker eligibility on the server as well as in the dropdown.
            // Maker: joined within the last 12 months. Checker: joined more than 12 months ago.
            if ($employee && in_array($resourceRole,['Maker','Checker'],true)) {
                $employeeRole = trim((string)($employee['employee_role'] ?? ''));
                $doj = trim((string)($employee['doj'] ?? ''));
                $makerCutoff = (new DateTimeImmutable('today'))->modify('-12 months')->format('Y-m-d');
                if (strcasecmp($employeeRole,$resourceRole)!==0) {
                    throw new RuntimeException('Selected employee does not match the required '.$resourceRole.' role.');
                }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$doj)) {
                    throw new RuntimeException('Selected employee has no valid Date of Joining; choose All or update the employee record.');
                }
                if ($resourceRole==='Maker' && $doj < $makerCutoff) {
                    throw new RuntimeException('Maker selection is limited to employees who joined within the last 12 months.');
                }
                if ($resourceRole==='Checker' && $doj >= $makerCutoff) {
                    throw new RuntimeException('Checker selection is limited to employees who joined more than 12 months ago.');
                }
            }

            // Quick Move destination TL belongs to the requesting Manager,
            // even when the selected employee currently belongs to another Manager.
            $targetManagerId = $requestManagerId;
            $targetTlId=(int)($_POST['target_tl_id'] ?? 0);
            $q=$pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $q->execute([$targetTlId,$targetManagerId]); $targetTlName=(string)($q->fetchColumn() ?: '');
            if (!$targetTlName) throw new RuntimeException('Select a destination TL under the Requesting Manager.');
            $targetProcessId=(int)($_POST['target_process_id'] ?? 0);
            $q=$pdo->prepare("SELECT p.process_name,p.process_code FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
            $q->execute([$targetProcessId,$targetTlId]); $dest=$q->fetch(PDO::FETCH_ASSOC);
            if (!$dest) throw new RuntimeException('Select a valid destination Process.');
            $newProcessName=$dest['process_name']; $newProcessCode=$dest['process_code'];
            // For All, preserve the selected employee's actual Maker / Checker role.
            $newRole=$employee['employee_role'] ?? $resourceRole;
            $newStatus=$reason==='Bench' ? 'Bench' : ($employee['status'] ?? 'New Joining');

            if (in_array($reason, ['Replacement', 'Bench'], true)) {
                $newShift=trim((string)($_POST['shift_time'] ?? ''));
                if ($newShift==='Custom Shift') {
                    $a=(string)($_POST['custom_start'] ?? ''); $b=(string)($_POST['custom_end'] ?? '');
                    if (!$a || !$b) throw new RuntimeException('Enter custom shift start and end.');
                    $newShift=date('h:i A',strtotime($a)).' - '.date('h:i A',strtotime($b));
                }
                if (!in_array($newShift,$shifts,true) && !preg_match('/^\d{2}:\d{2} [AP]M - \d{2}:\d{2} [AP]M$/',$newShift)) throw new RuntimeException('Select a valid shift.');
                $mode=(string)($_POST['working_days'] ?? '5');
                $work=$mode==='5' ? ['Monday','Tuesday','Wednesday','Thursday','Friday'] : array_values(array_intersect($days,(array)($_POST['working_day_list'] ?? [])));
                if (!in_array($mode,['5','6'],true) || count($work)!==(int)$mode) throw new RuntimeException('Select exactly 5 or 6 working days.');
                $workingDays=implode(', ',$work); $weekOffs=implode(', ',array_diff($days,$work));
                $floorId=(int)($_POST['floor_id'] ?? 0); $blockId=(int)($_POST['block_id'] ?? 0);
                $q=$pdo->prepare("SELECT COUNT(*) FROM floor_blocks WHERE id=? AND floor_id=? AND is_active=1");
                $q->execute([$blockId,$floorId]); if (!$floorId || !(int)$q->fetchColumn()) throw new RuntimeException('Select a valid Floor and Block.');
            }

            if ($sourceRole==='training_manager') {
                $targetTrainingManagerId=$sourceManagerId;
                // A Training Manager must not approve their own submitted request.
                $stage = ($role === 'training_manager' && $sourceManagerId === $uid)
                    ? 'pending_final'
                    : 'pending_training';
            } elseif ($sourceManagerId!==$requestManagerId) {
                $stage='pending_manager';
            } else {
                $stage='pending_final';
            }

        } else {
            // Downsize / Suspension: current team's employee moves to a selected destination team.
            if (!$employee) throw new RuntimeException('Select the employee to move.');
            $q=$pdo->prepare("SELECT role FROM users WHERE id=? AND is_active=1");
            $q->execute([$sourceManagerId]);
            $sourceRole=(string)($q->fetchColumn() ?: '');
            if (!in_array($sourceRole, ['manager','training_manager'], true)) throw new RuntimeException('Select a valid current Manager / Training Manager.');
            if ((int)$employee['manager_id'] !== $sourceManagerId) throw new RuntimeException('Employee is not part of the selected current team.');
            $q=$pdo->prepare("SELECT id,tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $q->execute([$sourceTlId,$sourceManagerId]); $srcTl=$q->fetch(PDO::FETCH_ASSOC);
            if (!$srcTl || strcasecmp((string)$employee['tl_name'],(string)$srcTl['tl_name'])!==0) throw new RuntimeException('Select the employee current TL.');
            $sourceTlName=(string)$srcTl['tl_name'];

            if ($sourceRole === 'training_manager') {
                // Training Manager's source team is the Training team.
                if (strcasecmp((string)$employee['process_name'],'Training')!==0 && strcasecmp((string)$employee['status'],'Training')!==0) {
                    throw new RuntimeException('Selected employee is not part of the Training Manager team.');
                }
                $sourceProcessId=0;
                $sourceProcessName='Training';
                $targetManagerId=(int)($_POST['target_manager_id'] ?? 0);
                $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1");
                $q->execute([$targetManagerId]);
                if (!$q->fetchColumn()) throw new RuntimeException('Select a destination Manager.');
                $targetTlId=(int)($_POST['target_tl_id'] ?? 0);
                $q=$pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
                $q->execute([$targetTlId,$targetManagerId]); $targetTlName=(string)($q->fetchColumn() ?: '');
                if (!$targetTlName) throw new RuntimeException('Select a destination TL under the selected Manager.');
                $targetProcessId=(int)($_POST['target_process_id'] ?? 0);
                $q=$pdo->prepare("SELECT p.process_name,p.process_code FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$targetProcessId,$targetTlId]); $dest=$q->fetch(PDO::FETCH_ASSOC);
                if (!$dest) throw new RuntimeException('Select a destination Process under the selected TL.');
                $newProcessName=$dest['process_name'];
                $newProcessCode=$dest['process_code'];
                $newStatus='Working';
                $targetTrainingManagerId=null;
                // Employee has completed Training and is entering an operational process.
                // The destination Manager reviews first, then Final Approver.
                $stage='pending_manager';
            } else {
                // Operational Manager can downsize / suspend only their own team and send it to Training.
                if ((int)$employee['manager_id'] !== $uid && $isManager) throw new RuntimeException('You can only move employees from your own team.');
                $q=$pdo->prepare("SELECT p.process_name FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$sourceProcessId,$sourceTlId]); $sourceProcessName=(string)($q->fetchColumn() ?: '');
                if (!$sourceProcessName || strcasecmp($sourceProcessName,(string)$employee['process_name'])!==0) throw new RuntimeException('Select the employee current Process.');

                $targetTrainingManagerId=(int)($_POST['target_training_manager_id'] ?? 0);
                $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='training_manager' AND is_active=1");
                $q->execute([$targetTrainingManagerId]); if (!$q->fetchColumn()) throw new RuntimeException('Select a Training Manager.');
                $targetTlId=(int)($_POST['target_training_tl_id'] ?? 0);
                $q=$pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
                $q->execute([$targetTlId,$targetTrainingManagerId]); $targetTlName=(string)($q->fetchColumn() ?: '');
                if (!$targetTlName) throw new RuntimeException('Select a Training TL under the Training Manager.');
                $targetManagerId=$targetTrainingManagerId; $newProcessName='Training'; $newProcessCode=null;
                $newStatus='Training';
                // Existing workflow: Training Manager first, then Final Approver.
                $stage='pending_training';
            }
            $newStatus = $newStatus ?: 'Training';
            $newRole=$employee['employee_role']; $newShift=$employee['shift_time'];
            $workingDays=$employee['working_days']; $weekOffs=$employee['week_offs'];
        }

        $newDesignation=$employee['designation'] ?? null;
        $newDepartment=$employee['department'] ?? null;
        $newSystem=$employee['system_expertise'] ?? null;
        $newDestinations=$employee['destinations'] ?? null;
        $newSeat=$employee['seat_number'] ?? null;
        $code='MV-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
        $columns=['request_code','employee_id','requested_by','current_manager_id','target_manager_id','movement_reason','movement_date','new_designation','new_department','new_role','new_process_name','new_process_code','new_system_expertise','new_destinations','new_status','new_seat_number','new_tl_name','new_shift_time','new_working_days','new_week_offs','new_floor_id','new_block_id','approval_stage','target_training_manager_id','source_manager_id','source_process_id','resource_role','target_tl_id','source_tl_id'];
        $values=[$code,$employeeId ?: null,$uid,$employee['manager_id'] ?? $sourceManagerId,$targetManagerId,$reason,$moveDate,$newDesignation,$newDepartment,$newRole,$newProcessName,$newProcessCode,$newSystem,$newDestinations,$newStatus,$newSeat,$targetTlName,$newShift,$workingDays,$weekOffs,$floorId,$blockId,$stage,$targetTrainingManagerId,$sourceManagerId ?: null,$sourceProcessId ?: null,$resourceRole ?: null,$targetTlId ?: null,$sourceTlId ?: null];
        $pdo->prepare('INSERT INTO movement_requests ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')')->execute($values);
        $submittedCode = $code;
        $msg="Movement request $code submitted successfully."; $kind='success';
    } catch (Throwable $e) { $msg=$e->getMessage(); $kind='danger'; }

    if ($quickMode) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $kind === 'success', 'message' => $msg, 'request_code' => $submittedCode], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

layout_header('Employee Movement');
?>
<?php if ($msg): ?><div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div><?php endif; ?>
<div class="content-card">
 <h5 class="mb-3">Employee Movement</h5>\n  <p class="small text-muted mb-3">Managers can request employees from a Training Manager into their process. Training Managers can request movement of Training team members to an operational Manager / Process; the destination Manager reviews first.</p>
 <form method="post" id="movementForm" class="row g-3"><?= csrf_field() ?>
  <div class="col-md-4"><label class="form-label">Movement Reason</label><select class="form-select" name="movement_reason" id="reason" required><option value="">Select Reason</option><option>Replacement</option><option>Bench</option><option>Downsize</option><option>Suspension</option></select></div>
  <div class="col-md-4" id="requestManagerWrap"><label class="form-label">Requesting Manager</label>
   <select class="form-select" name="request_manager_id" id="requestManager" <?= ($isManager || $isTrainingManager)?'disabled':'' ?> required><option value="">Select Manager</option><?php foreach($managers as $m): ?><option value="<?= (int)$m['id'] ?>" <?= $isManager && $uid===(int)$m['id']?'selected':'' ?>><?= e($m['name']) ?></option><?php endforeach; ?><?php if($isTrainingManager): ?><option value="<?= $uid ?>" selected><?= e((string)$user['name']) ?> (Training Manager)</option><?php endif; ?></select>
   <?php if($isManager || $isTrainingManager): ?><input type="hidden" name="request_manager_id" value="<?= $uid ?>"><?php endif; ?>
  </div>
  <div class="col-md-4"><label class="form-label">Move Date</label><input class="form-control" type="date" name="movement_date" value="<?= e(date('Y-m-d')) ?>" required></div>

  <div class="col-12"><hr class="my-1"><h6 class="mb-0" id="sourceHeading">Movement From</h6></div>
  <div class="col-md-4" id="sourceManagerWrap"><label class="form-label" id="sourceManagerLabel">Move From Manager</label><select class="form-select" name="source_manager_id" id="sourceManager"><option value="">Select Manager</option><?php foreach($managers as $m): ?><option value="<?= (int)$m['id'] ?>" data-role="manager"><?= e($m['name']) ?> (Manager)</option><?php endforeach; ?><?php foreach($trainingManagers as $t): ?><option value="<?= (int)$t['id'] ?>" data-role="training_manager"><?= e($t['name']) ?> (Training Manager)</option><?php endforeach; ?></select></div>
  <div class="col-md-4" id="sourceTlWrap" style="display:none"><label class="form-label">TL Name</label><select class="form-select" name="source_tl_id" id="sourceTl"><option value="">Select TL</option></select></div>
  <div class="col-md-4" id="sourceProcessWrap" style="display:none"><label class="form-label">Process Name</label><select class="form-select" name="source_process_id" id="sourceProcess"><option value="">Select Process</option></select></div>
  <div class="col-md-4" id="resourceRoleWrap" style="display:none"><label class="form-label">Resource Required</label><select class="form-select" name="resource_role" id="resourceRole"><option value="">Select</option><option>Maker</option><option>Checker</option><option>All</option></select><small class="text-muted" id="resourceRoleHint">Maker: DOJ within 12 months · Checker: DOJ more than 12 months · All: every available employee</small></div>
  <div class="col-md-4" id="employeeWrap" style="display:none"><label class="form-label">Available Employee</label><select class="form-select" name="employee_id" id="employee"><option value="">Select Employee</option></select></div>

  <div class="col-12" id="destinationHeading" style="display:none"><hr class="my-1"><h6 class="mb-0">Destination / Requested Team</h6></div>
  <div class="col-md-4" id="targetManagerWrap" style="display:none"><label class="form-label">Destination Manager</label><select class="form-select" name="target_manager_id" id="targetManager"><option value="">Select Manager</option><?php foreach($managers as $m): ?><option value="<?= (int)$m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-4" id="targetTlWrap" style="display:none"><label class="form-label">Destination TL</label><select class="form-select" name="target_tl_id" id="targetTl"><option value="">Select TL</option></select></div>
  <div class="col-md-4" id="targetProcessWrap" style="display:none"><label class="form-label">Destination Process</label><select class="form-select" name="target_process_id" id="targetProcess"><option value="">Select Process</option></select></div>
  <div class="col-md-4" id="trainingManagerWrap" style="display:none"><label class="form-label">Training Manager</label><select class="form-select" name="target_training_manager_id" id="trainingManager"><option value="">Select Training Manager</option><?php foreach($trainingManagers as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-4" id="trainingTlWrap" style="display:none"><label class="form-label">Training TL</label><select class="form-select" name="target_training_tl_id" id="trainingTl"><option value="">Select Training TL</option></select></div>

  <div class="col-12" id="replacementExtras" style="display:none"><hr class="my-1"><h6>Replacement Allocation Details</h6><div class="row g-3">
   <div class="col-md-4"><label class="form-label">Shift Time</label><select class="form-select" name="shift_time" id="shift"><option value="">Select Shift</option><?php foreach($shifts as $s): ?><option><?= e($s) ?></option><?php endforeach; ?><option>Custom Shift</option></select></div>
   <div class="col-md-4" id="customShiftWrap" style="display:none"><label class="form-label">Custom Shift</label><div class="d-flex gap-2"><input class="form-control" type="time" name="custom_start"><input class="form-control" type="time" name="custom_end"></div></div>
   <div class="col-md-4"><label class="form-label">Working Days</label><select class="form-select" name="working_days" id="workingDays"><option value="5">5 Days (Mon-Fri)</option><option value="6">6 Days (Select)</option></select></div>
   <div class="col-12" id="sixDaysWrap" style="display:none"><label class="form-label">Select 6 working days</label><div class="d-flex flex-wrap gap-3"><?php foreach($days as $d): ?><label><input type="checkbox" name="working_day_list[]" value="<?= e($d) ?>"> <?= e($d) ?></label><?php endforeach; ?></div></div>
   <div class="col-md-4"><label class="form-label">Floor</label><select class="form-select" name="floor_id" id="floor"><option value="">Select Floor</option><?php foreach($pdo->query("SELECT id,floor_code FROM floor_master WHERE is_active=1 ORDER BY floor_code") as $f): ?><option value="<?= (int)$f['id'] ?>"><?= e($f['floor_code']) ?></option><?php endforeach; ?></select></div>
   <div class="col-md-4"><label class="form-label">Block</label><select class="form-select" name="block_id" id="block"><option value="">Select Block</option><?php foreach($pdo->query("SELECT id,floor_id,block_code FROM floor_blocks WHERE is_active=1 ORDER BY block_code") as $b): ?><option value="<?= (int)$b['id'] ?>" data-floor="<?= (int)$b['floor_id'] ?>"><?= e($b['block_code']) ?></option><?php endforeach; ?></select></div>
  </div></div>

  <div class="col-12" id="employeePreview" style="display:none"><div class="alert alert-light border mb-0"><strong id="previewName"></strong><div class="row mt-2"><div class="col-md-3"><small>Experience</small><div id="previewExperience">—</div></div><div class="col-md-3"><small>Systems</small><div id="previewSystems">—</div></div><div class="col-md-3"><small>Destinations</small><div id="previewDestinations">—</div></div><div class="col-md-3"><small>Current Process / TL / Role / Status</small><div id="previewCurrent">—</div></div></div></div></div>
  <div class="col-12"><button class="btn btn-primary px-4" type="submit">Send Movement Request</button></div>
 </form>
</div>
<script>
(() => {
 const tls=<?= json_encode($tls,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
 const processes=<?= json_encode($processes,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
 const employees=<?= json_encode($employees,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
 const $=id=>document.getElementById(id);
 const reason=$('reason'), manager=$('requestManager'), sourceManager=$('sourceManager'), targetManager=$('targetManager'), sourceTl=$('sourceTl'), sourceProcess=$('sourceProcess'), resourceRole=$('resourceRole'), employee=$('employee');
 const setOptions=(el,items,placeholder,labelKey='tl_name',valueKey='id')=>{el.innerHTML='';let first=new Option(placeholder,'');el.add(first);items.forEach(x=>el.add(new Option(x[labelKey],x[valueKey])));};
 const selectedSourceRole=()=>sourceManager.selectedOptions[0]?.dataset.role||'';
 const isMoveToTraining=()=>['Downsize','Suspension'].includes(reason.value);
 const isReplacementBench=()=>['Replacement','Bench'].includes(reason.value);
 function fillSource(){
   const mid=Number(sourceManager.value),role=selectedSourceRole();
   const list=tls.filter(t=>Number(t.manager_id)===mid);
   setOptions(sourceTl,list,'Select TL');
   if(role==='training_manager'){sourceProcess.innerHTML='<option value="0">Training (automatic)</option>';sourceProcess.value='0';$('sourceProcessWrap').style.display='none';}
   else {setOptions(sourceProcess,[],'Select Process','process_name');$('sourceProcessWrap').style.display=mid?'block':'none';}
   sourceTl.dispatchEvent(new Event('change'));
 }
 function fillSourceProcess(){
   const tlid=Number(sourceTl.value);
   if(selectedSourceRole()==='training_manager'){sourceProcess.value='0';}
   else setOptions(sourceProcess,processes.filter(p=>Number(p.tl_id)===tlid),'Select Process','process_name');
   fillEmployees();
 }
 function fillTarget(){
   const trainingInitiated = <?= $isTrainingManager ? 'true' : 'false' ?> && isMoveToTraining();
   const mid=trainingInitiated ? Number(targetManager.value) : Number(manager.value);
   setOptions($('targetTl'),tls.filter(t=>Number(t.manager_id)===mid),'Select TL');
   fillTargetProcess();
 }
 function fillTargetProcess(){
   const tlid=Number($('targetTl').value);
   setOptions($('targetProcess'),processes.filter(p=>Number(p.tl_id)===tlid),'Select Process','process_name');
 }
 function fillTraining(){
   const mid=Number($('trainingManager').value);
   setOptions($('trainingTl'),tls.filter(t=>Number(t.manager_id)===mid),'Select Training TL');
 }
 function fillEmployees(){
   const r=reason.value, role=selectedSourceRole(), mid=Number(sourceManager.value), tl=tls.find(t=>Number(t.id)===Number(sourceTl.value));
   let list=employees.filter(e=>Number(e.manager_id)===mid && tl && String(e.tl_name||'').toLowerCase()===String(tl.tl_name).toLowerCase());
   if(role==='manager' && sourceProcess.value && resourceRole.value!=='All'){const p=processes.find(x=>Number(x.id)===Number(sourceProcess.value));list=list.filter(e=>p && String(e.process_name||'').toLowerCase()===p.process_name.toLowerCase());}
   if(role==='training_manager') list=list.filter(e=>String(e.process_name||'').toLowerCase()==='training'||String(e.status||'').toLowerCase()==='training');
   if(role==='manager' && !sourceProcess.value) list=[];

   // Use the server's local-date cutoff so the 12-month boundary is consistent.
   const makerCutoff = <?= json_encode((new DateTimeImmutable('today'))->modify('-12 months')->format('Y-m-d')) ?>;
   const selectedResource = resourceRole.value;
   if(['Replacement','Bench'].includes(r) && selectedResource==='Maker') {
     list=list.filter(e=>String(e.employee_role||'').toLowerCase()==='maker' && /^\d{4}-\d{2}-\d{2}$/.test(String(e.doj||'')) && String(e.doj)>=makerCutoff);
   } else if(['Replacement','Bench'].includes(r) && selectedResource==='Checker') {
     list=list.filter(e=>String(e.employee_role||'').toLowerCase()==='checker' && /^\d{4}-\d{2}-\d{2}$/.test(String(e.doj||'')) && String(e.doj)<makerCutoff);
   }
   // All deliberately keeps every available employee under the selected Manager / TL.
   setOptions(employee,list.map(e=>({id:e.id,label:`${e.emp_code} - ${e.name} | ${e.employee_role||''} | DOJ: ${e.doj||'Not set'} | ${e.status||''}`})),'Select Employee','label');
   $('employeeWrap').style.display=tl?'block':'none';
   employee.required=true;
   $('employeePreview').style.display='none';
 }
 function updateUI(){
   const r=reason.value,down=isMoveToTraining(),rb=isReplacementBench();
   $('sourceHeading').textContent=down?'Current Employee Details':'Move From';
   $('sourceManagerLabel').textContent=down?'Current Manager':'Move From Manager';
   $('sourceManager').innerHTML='<option value="">Select Manager</option>';
   let ms=<?= json_encode($managers,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
   const loggedInIsManager = <?= $isManager ? 'true' : 'false' ?>;
   const loggedInIsTrainingManager = <?= $isTrainingManager ? 'true' : 'false' ?>;
   const loggedInManagerId = <?= $uid ?>;
   const trainingManagers = <?= json_encode($trainingManagers,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
   if (down && loggedInIsManager) ms = ms.filter(m => Number(m.id) === loggedInManagerId);
   if (down && loggedInIsTrainingManager) {
      const ownTraining = trainingManagers.filter(t => Number(t.id) === loggedInManagerId);
      ownTraining.forEach(t=>{let o=new Option(t.name+' (Training Manager)',t.id);o.dataset.role='training_manager';sourceManager.add(o);});
   } else {
      ms.forEach(m=>sourceManager.add(new Option(m.name+' (Manager)',m.id,false,false)));
      if(rb) trainingManagers.forEach(t=>{let o=new Option(t.name+' (Training Manager)',t.id);o.dataset.role='training_manager';sourceManager.add(o);});
   }
   [...sourceManager.options].forEach(o=>{if(o.value && !o.dataset.role)o.dataset.role='manager';});
   if (<?= ($isManager || $isTrainingManager) ? 'true' : 'false' ?>) sourceManager.value=String(<?= $uid ?>);
   $('sourceTlWrap').style.display=(down||rb)?'block':'none';
   $('sourceProcessWrap').style.display=(down||rb)?'block':'none';
   $('resourceRoleWrap').style.display=rb?'block':'none';
   $('destinationHeading').style.display=rb||down?'block':'none';
   const trainingInitiated = <?= $isTrainingManager ? 'true' : 'false' ?> && down;
   $('targetManagerWrap').style.display=trainingInitiated?'block':'none';
   $('targetTlWrap').style.display=(rb||trainingInitiated)?'block':'none';$('targetProcessWrap').style.display=(rb||trainingInitiated)?'block':'none';
   $('trainingManagerWrap').style.display=(down&&!trainingInitiated)?'block':'none';$('trainingTlWrap').style.display=(down&&!trainingInitiated)?'block':'none';
   $('replacementExtras').style.display=r==='Replacement'?'block':'none';
   $('requestManagerWrap').style.display=down?'block':'block';
   if(down && <?= $isTrainingManager ? 'true' : 'false' ?>) $('sourceProcessWrap').style.display='none';
   fillSource();fillTarget();fillTraining();fillEmployees();
 }
 sourceManager.addEventListener('change',fillSource);
 manager.addEventListener('change',fillTarget);
 targetManager.addEventListener('change',fillTarget);
 sourceTl.addEventListener('change',fillSourceProcess);
 sourceProcess.addEventListener('change',fillEmployees);
 const prefillEmployeeId = <?= $prefillEmployeeId ?>;
 let movementPrefillApplied = false;
 function applyMovementPrefill(){
   if(!prefillEmployeeId || movementPrefillApplied || !reason.value) return;
   const emp=employees.find(x=>Number(x.id)===prefillEmployeeId);
   if(!emp) return;
   const sourceOption=[...sourceManager.options].find(o=>Number(o.value)===Number(emp.manager_id));
   if(!sourceOption) return;
   sourceManager.value=String(emp.manager_id);
   fillSource();
   const tl=tls.find(x=>Number(x.manager_id)===Number(emp.manager_id) && String(x.tl_name||'').toLowerCase()===String(emp.tl_name||'').toLowerCase());
   if(!tl) return;
   sourceTl.value=String(tl.id);
   fillSourceProcess();
   if(selectedSourceRole()==='manager'){
     const proc=processes.find(x=>Number(x.tl_id)===Number(tl.id) && String(x.process_name||'').toLowerCase()===String(emp.process_name||'').toLowerCase());
     if(proc){sourceProcess.value=String(proc.id);fillEmployees();}
   }
   if(['Maker','Checker'].includes(String(emp.employee_role||''))){resourceRole.value=emp.employee_role;}
   fillEmployees();
   employee.value=String(emp.id);
   employee.dispatchEvent(new Event('change'));
   movementPrefillApplied=true;
 }
 reason.addEventListener('change',()=>{updateUI();applyMovementPrefill();});
 resourceRole.addEventListener('change',fillEmployees);
 $('targetTl').addEventListener('change',fillTargetProcess);
 $('trainingManager').addEventListener('change',fillTraining);
 $('shift').addEventListener('change',()=> $('customShiftWrap').style.display=$('shift').value==='Custom Shift'?'block':'none');
 $('workingDays').addEventListener('change',()=> $('sixDaysWrap').style.display=$('workingDays').value==='6'?'block':'none');
 $('floor').addEventListener('change',()=>{[...$('block').options].forEach(o=>{if(o.value)o.hidden=o.dataset.floor!==$('floor').value;});$('block').value='';});
 employee.addEventListener('change',()=>{
   const e=employees.find(x=>Number(x.id)===Number(employee.value));if(!e){$('employeePreview').style.display='none';return;}
   let exp='—';if(e.doj){const d=new Date(e.doj+'T00:00:00'),n=new Date();let m=Math.max(0,(n.getFullYear()-d.getFullYear())*12+n.getMonth()-d.getMonth()-(n.getDate()<d.getDate()?1:0));exp=Math.floor(m/12)+' years '+m%12+' months';}
   $('previewName').textContent=e.emp_code+' - '+e.name;$('previewExperience').textContent=exp;$('previewSystems').textContent=e.system_expertise||'—';$('previewDestinations').textContent=e.destinations||'—';$('previewCurrent').textContent=[e.process_name,e.tl_name,e.employee_role,e.status].filter(Boolean).join(' / ')||'—';$('employeePreview').style.display='block';
 });
 updateUI();
 applyMovementPrefill();
})();
</script>
<?php layout_footer(); ?>
