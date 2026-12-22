<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
roles(['manager', 'training_manager', 'admin', 'super_admin', 'approver', 'hr']);

// Store the mandatory explanation for the dedicated Other – Move to Training reason.
$remarkColumnCheck = $pdo->prepare("
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'movement_requests'
      AND COLUMN_NAME = 'movement_remark'
");
$remarkColumnCheck->execute();
if (!(int) $remarkColumnCheck->fetchColumn()) {
    $pdo->exec("ALTER TABLE movement_requests ADD COLUMN movement_remark TEXT NULL AFTER movement_reason");
}

$user = current_user();
$uid = (int) $user['id'];
$role = (string) $user['role'];
$isManager = user_has_role('manager');
$isTrainingManager = user_has_role('training_manager');

$managers = $pdo->query("SELECT id,name FROM users WHERE role='manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$trainingManagers = $pdo->query("SELECT id,name FROM users WHERE role='training_manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$tls = $pdo->query("SELECT id,tl_name,manager_id FROM tl_master WHERE is_active=1 ORDER BY tl_name")->fetchAll(PDO::FETCH_ASSOC);
$processes = $pdo->query("SELECT p.id,p.process_name,p.process_code,m.tl_id,t.manager_id FROM process_master p JOIN tl_process_mapping m ON m.process_id=p.id JOIN tl_master t ON t.id=m.tl_id WHERE p.is_active=1 AND t.is_active=1 ORDER BY p.process_name")->fetchAll(PDO::FETCH_ASSOC);
$employees = $pdo->query("SELECT id,emp_code,name,manager_id,doj,process_name,process_code,employee_role,status,designation,department,system_expertise,destinations,shift_time,working_days,week_offs,tl_name FROM employees WHERE COALESCE(exit_case,'Active')='Active' AND status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$prefillEmployeeId = (int) ($_GET['employee_id'] ?? 0);
$quickMode = (string) ($_GET['quick'] ?? '') === '1';
$submittedCode = null;
$shifts = ['09:30 AM - 06:30 PM', '10:00 AM - 07:00 PM', '10:30 AM - 07:30 PM', '11:00 AM - 08:00 PM'];
$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

$msg = '';
$kind = '';

// Movement history filters (1, 2, 3 or 6 months).
$historyMonths = (int) ($_GET['history_months'] ?? 1);
if (!in_array($historyMonths, [1, 2, 3, 6], true))
    $historyMonths = 1;
$historySearch = trim((string) ($_GET['history_q'] ?? ''));

// Managers and Training Managers see only movements connected to their own account.
// Admin, Super Admin and Approver can review the complete movement history.
$historyScopeSql = '';
$historyScopeArgs = [];
if ($isManager || $isTrainingManager) {
    $historyScopeSql = " AND (
        mr.requested_by = ? OR mr.current_manager_id = ? OR mr.target_manager_id = ?
        OR mr.source_manager_id = ? OR mr.target_training_manager_id = ?
    )";
    $historyScopeArgs = [$uid, $uid, $uid, $uid, $uid];
}

$historyWhere = " WHERE mr.movement_date >= DATE_SUB(CURDATE(), INTERVAL {$historyMonths} MONTH) " . $historyScopeSql;
$historyArgs = $historyScopeArgs;
if ($historySearch !== '') {
    $historyWhere .= " AND (
        e.name LIKE ? OR e.emp_code LIKE ? OR mr.request_code LIKE ?
        OR mr.movement_reason LIKE ? OR mr.movement_remark LIKE ? OR mr.new_process_name LIKE ?
        OR req.name LIKE ? OR src.name LIKE ? OR dst.name LIKE ?
    )";
    $term = '%' . $historySearch . '%';
    array_push($historyArgs, $term, $term, $term, $term, $term, $term, $term, $term, $term);
}

$historySql = "
    SELECT mr.id, mr.request_code, mr.movement_date, mr.movement_reason, mr.movement_remark,
           mr.approval_stage, mr.new_process_name, mr.new_tl_name, mr.new_status,
           e.name AS employee_name, e.emp_code,
           req.name AS requested_by_name,
           src.name AS source_manager_name,
           dst.name AS target_manager_name
    FROM movement_requests mr
    LEFT JOIN employees e ON e.id = mr.employee_id
    LEFT JOIN users req ON req.id = mr.requested_by
    LEFT JOIN users src ON src.id = mr.source_manager_id
    LEFT JOIN users dst ON dst.id = mr.target_manager_id
    {$historyWhere}
    ORDER BY mr.movement_date DESC, mr.id DESC
    LIMIT 250
";
$historyStmt = $pdo->prepare($historySql);
$historyStmt->execute($historyArgs);

$movementHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

// Export the currently filtered movement-history rows as CSV.
if (($_GET['export_history'] ?? '') === 'csv') {
    $safeCell = static function ($value): string {
        $value = (string) ($value ?? '');
        // Prevent spreadsheet formula execution when opening exported CSV files.
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
            $value = "'" . $value;
        }
        return $value;
    };

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="movement_history_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Date', 'Employee', 'Employee Code', 'Request Code', 'Reason', 'Remark', 'From Manager', 'Requested By', 'To Manager', 'New Process', 'New TL', 'New Status', 'Approval Status']);
    foreach ($movementHistory as $row) {
        fputcsv($output, array_map($safeCell, [
            $row['movement_date'] ?? '',
            $row['employee_name'] ?? '',
            $row['emp_code'] ?? '',
            $row['request_code'] ?? '',
            $row['movement_reason'] ?? '',
            $row['movement_remark'] ?? '',
            $row['source_manager_name'] ?? '',
            $row['requested_by_name'] ?? '',
            $row['target_manager_name'] ?? '',
            $row['new_process_name'] ?? '',
            $row['new_tl_name'] ?? '',
            $row['new_status'] ?? '',
            ucwords(str_replace('_', ' ', (string) ($row['approval_stage'] ?? ''))),
        ]));
    }
    fclose($output);
    exit;
}

// Top 3 employees with the highest number of approved movements across all time.
$topMovementSql = "
    SELECT mr.employee_id, e.name AS employee_name, e.emp_code,
           COUNT(*) AS movement_count
    FROM movement_requests mr
    LEFT JOIN employees e ON e.id = mr.employee_id
    WHERE mr.approval_stage = 'approved'
      AND mr.employee_id IS NOT NULL
      {$historyScopeSql}
    GROUP BY mr.employee_id, e.name, e.emp_code
    ORDER BY movement_count DESC, employee_name ASC
    LIMIT 3
";
$topMovementStmt = $pdo->prepare($topMovementSql);
$topMovementStmt->execute($historyScopeArgs);
$topMovementEmployees = $topMovementStmt->fetchAll(PDO::FETCH_ASSOC);


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $reason = trim((string) ($_POST['movement_reason'] ?? ''));
        if (!in_array($reason, ['Replacement', 'Bench', 'Downsize', 'Suspension', 'Other – Move to Training', 'Move to Training'], true))
            throw new RuntimeException('Select a valid movement reason.');
        $movementRemark = trim((string) ($_POST['movement_remark'] ?? ''));
        if (in_array($reason, ['Other – Move to Training', 'Move to Training'], true) && $movementRemark === '') {
            throw new RuntimeException('Please enter a remark for ' . $reason . '.');
        }
        $movementRemark = in_array($reason, ['Other – Move to Training', 'Move to Training'], true) ? $movementRemark : null;
        $moveDate = trim((string) ($_POST['movement_date'] ?? ''));
        if (!$moveDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $moveDate))
            throw new RuntimeException('Select a valid movement date.');

        // Quick Move from Employees page: Admin / HR / Super Admin select the
        // destination Manager in the modal. Use that selected Manager as the
        // request context when the legacy hidden request_manager_id is blank.
        $postedRequestManagerId = (int) ($_POST['request_manager_id'] ?? 0);
        if ($quickMode && !$postedRequestManagerId) {
            $postedRequestManagerId = $reason === 'Move to Training'
                ? (int) ($_POST['source_manager_id'] ?? 0)
                : (int) ($_POST['target_manager_id'] ?? 0);
        }
        $requestManagerId = ($isManager || $isTrainingManager) ? $uid : $postedRequestManagerId;
        $requestRole = ($isManager || $isTrainingManager) ? $role : 'manager';
        $q = $pdo->prepare("SELECT id FROM users WHERE id=? AND role=? AND is_active=1");
        $q->execute([$requestManagerId, $requestRole]);
        if (!$q->fetchColumn())
            throw new RuntimeException('Select a valid requesting Manager / Training Manager.');

        // For Manager logins, Downsize / Suspension is restricted server-side to their own team.
        $isDownsizeSuspension = in_array($reason, ['Downsize', 'Suspension', 'Other – Move to Training', 'Move to Training'], true);
        $sourceManagerId = (($isManager || $isTrainingManager) && $isDownsizeSuspension)
            ? $uid
            : (int) ($_POST['source_manager_id'] ?? 0);
        $sourceRole = '';
        $q = $pdo->prepare("SELECT role FROM users WHERE id=? AND is_active=1 AND role IN ('manager','training_manager')");
        $q->execute([$sourceManagerId]);
        $sourceRole = (string) ($q->fetchColumn() ?: '');
        $sourceTlId = (int) ($_POST['source_tl_id'] ?? 0);
        $sourceProcessId = (int) ($_POST['source_process_id'] ?? 0);
        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $resourceRoleRaw = trim((string) ($_POST['resource_role'] ?? ''));
        $roleCategory = static function (string $value): string {
            $value = strtolower(trim(preg_replace('/\\s+/', ' ', $value)));
            if (in_array($value, ['maker'], true)) return 'Maker';
            if (in_array($value, ['checker', 'executive', 'checker / executive', 'checker/executive'], true)) return 'Checker';
            if (in_array($value, ['tl', 'team lead', 'team leader', 'handler'], true)) return 'TL';
            return 'Other';
        };
        $resourceRoleCategory = $roleCategory($resourceRoleRaw);
        // Quick Move sends the employee's saved role; map Executive to Checker and
        // treat TL/Handler and other non-maker/checker roles as All for movement validation.
        $resourceRole = in_array($resourceRoleCategory, ['Maker', 'Checker'], true)
            ? $resourceRoleCategory
            : 'All';
        $isReplacement = in_array($reason, ['Replacement', 'Bench'], true);
        // New resources are registered through the separate Add New Resource page.
        if ($employeeId < 1)
            throw new RuntimeException('Select an existing employee. New resources must be registered through Add New Resource.');
        $q = $pdo->prepare("SELECT * FROM employees WHERE id=? AND COALESCE(exit_case,'Active')='Active' AND status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')");
        $q->execute([$employeeId]);
        $employee = $q->fetch(PDO::FETCH_ASSOC);
        if (!$employee)
            throw new RuntimeException('Selected employee is not available.');

        // Prevent duplicate movement requests for the same employee while any
        // earlier movement is awaiting approval, regardless of which Manager
        // submitted it or whether it is a cross-manager / training movement.
        $pendingMovementCheck = $pdo->prepare("
            SELECT mr.request_code, mr.approval_stage, requester.name AS requested_by_name
            FROM movement_requests mr
            LEFT JOIN users requester ON requester.id = mr.requested_by
            WHERE mr.employee_id = ?
              AND LOWER(TRIM(COALESCE(mr.approval_stage, ''))) IN
                  ('pending_manager', 'pending_training', 'pending_final')
            ORDER BY mr.id DESC
            LIMIT 1
        ");
        $pendingMovementCheck->execute([$employeeId]);
        $existingPendingMovement = $pendingMovementCheck->fetch(PDO::FETCH_ASSOC);
        if ($existingPendingMovement) {
            $pendingStage = ucwords(str_replace('_', ' ', (string)$existingPendingMovement['approval_stage']));
            throw new RuntimeException(
                'A movement request for this employee is already pending (' .
                (string)$existingPendingMovement['request_code'] . ', ' . $pendingStage .
                '). Please wait until it is approved or rejected before submitting another request.'
            );
        }

        $sourceTlName = '';
        $sourceProcessName = '';
        $targetTlName = '';
        $targetManagerId = $requestManagerId;
        $targetTrainingManagerId = null;
        $targetTlId = 0;
        $newProcessName = null;
        $newProcessCode = null;
        $newRole = $employee['employee_role'] ?? $resourceRole ?: null;
        $newStatus = $employee['status'] ?? null;
        $newShift = $employee['shift_time'] ?? null;
        $workingDays = $employee['working_days'] ?? null;
        $weekOffs = $employee['week_offs'] ?? null;
        $floorId = null;
        $blockId = null;
        $stage = 'pending_final';

        if ($isReplacement) {
            if (!$sourceManagerId || !$sourceRole)
                throw new RuntimeException('Select Movement From Manager / Training Manager.');
            $q = $pdo->prepare("SELECT id,tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $q->execute([$sourceTlId, $sourceManagerId]);
            $srcTl = $q->fetch(PDO::FETCH_ASSOC);
            if (!$srcTl)
                throw new RuntimeException('Select a valid source TL.');
            $sourceTlName = (string) $srcTl['tl_name'];
            if ($sourceRole === 'training_manager') {
                $sourceProcessName = 'Training';
                if ($sourceProcessId !== 0)
                    throw new RuntimeException('Training source process is selected automatically.');
            } else {
                $q = $pdo->prepare("SELECT p.process_name FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$sourceProcessId, $sourceTlId]);
                $sourceProcessName = (string) ($q->fetchColumn() ?: '');
                if (!$sourceProcessName)
                    throw new RuntimeException('Select a valid source Process.');
            }
            if ((int) $employee['manager_id'] !== $sourceManagerId || strcasecmp((string) $employee['tl_name'], $sourceTlName) !== 0)
                throw new RuntimeException('Employee does not belong to the selected source Manager and TL.');
            if ($sourceRole === 'manager' && $resourceRole !== 'All' && strcasecmp((string) $employee['process_name'], $sourceProcessName) !== 0)
                throw new RuntimeException('Employee does not belong to the selected source Process.');
            // Training Manager employees may already have an operational process/status.
            // Their source ownership is validated above using manager_id and TL name,
            // so do not incorrectly require process_name/status to equal "Training".

            if ($reason === 'Replacement' && !in_array($resourceRole, ['Maker', 'Checker', 'All'], true))
                throw new RuntimeException('Select Maker, Checker or All under Resource Required.');
            if ($reason === 'Bench' && !in_array($resourceRole, ['Maker', 'Checker', 'All'], true))
                throw new RuntimeException('Select Maker, Checker or All for Bench.');

            // Resource Required filters by the employee's actual Maker / Checker role only.
            // DOJ / movement eligibility is for dashboard filtering and must not block movement.
            if ($employee && in_array($resourceRole, ['Maker', 'Checker'], true)) {
                $actualEmployeeCategory = $roleCategory((string) ($employee['employee_role'] ?? ''));
                if ($actualEmployeeCategory !== $resourceRole) {
                    throw new RuntimeException('Selected employee does not match the required ' . $resourceRole . ' role.');
                }
            }

            // Quick Move destination: Managers stay within their own team.
            // HR/Admin/Super Admin/Approver/Training Manager select Manager -> TL -> Process.
            $targetManagerId = ($quickMode && !$isManager) ? (int) ($_POST['target_manager_id'] ?? 0) : $requestManagerId;
            $q = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1");
            $q->execute([$targetManagerId]);
            if (!$q->fetchColumn())
                throw new RuntimeException('Select a valid destination Manager.');
            $targetTlId = (int) ($_POST['target_tl_id'] ?? 0);
            $q = $pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $q->execute([$targetTlId, $targetManagerId]);
            $targetTlName = (string) ($q->fetchColumn() ?: '');
            if (!$targetTlName)
                throw new RuntimeException('Select a destination TL under the selected Manager.');
            $targetProcessId = (int) ($_POST['target_process_id'] ?? 0);
            $q = $pdo->prepare("SELECT p.process_name,p.process_code FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
            $q->execute([$targetProcessId, $targetTlId]);
            $dest = $q->fetch(PDO::FETCH_ASSOC);
            if (!$dest)
                throw new RuntimeException('Select a valid destination Process.');
            $newProcessName = $dest['process_name'];
            $newProcessCode = $dest['process_code'];
            // For All, preserve the selected employee's actual Maker / Checker role.
            $newRole = $employee['employee_role'] ?? $resourceRole;
            $newStatus = $reason === 'Bench' ? 'Bench' : ($employee['status'] ?? 'New Joining');

            if (in_array($reason, ['Replacement', 'Bench'], true)) {
                $newShift = trim((string) ($_POST['shift_time'] ?? ''));
                if ($newShift === 'Custom Shift') {
                    $a = (string) ($_POST['custom_start'] ?? '');
                    $b = (string) ($_POST['custom_end'] ?? '');
                    if (!$a || !$b)
                        throw new RuntimeException('Enter custom shift start and end.');
                    $newShift = date('h:i A', strtotime($a)) . ' - ' . date('h:i A', strtotime($b));
                }
                if (!in_array($newShift, $shifts, true) && !preg_match('/^\d{2}:\d{2} [AP]M - \d{2}:\d{2} [AP]M$/', $newShift))
                    throw new RuntimeException('Select a valid shift.');
                $mode = (string) ($_POST['working_days'] ?? '5');
                $work = $mode === '5' ? ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] : array_values(array_intersect($days, (array) ($_POST['working_day_list'] ?? [])));
                if (!in_array($mode, ['5', '6'], true) || count($work) !== (int) $mode)
                    throw new RuntimeException('Select exactly 5 or 6 working days.');
                $workingDays = implode(', ', $work);
                $weekOffs = implode(', ', array_diff($days, $work));
                $floorId = (int) ($_POST['floor_id'] ?? 0);
                $blockId = (int) ($_POST['block_id'] ?? 0);
                $q = $pdo->prepare("SELECT COUNT(*) FROM floor_blocks WHERE id=? AND floor_id=? AND is_active=1");
                $q->execute([$blockId, $floorId]);
                if (!$floorId || !(int) $q->fetchColumn())
                    throw new RuntimeException('Select a valid Floor and Block.');
            }

            if ($sourceRole === 'training_manager') {
                // Training Manager -> Operations: the selected destination Manager
                // must review first, for Replacement and Bench as well as other moves.
                $targetTrainingManagerId = null;
                $stage = 'pending_manager';
            } elseif ($sourceManagerId !== $requestManagerId) {
                $stage = 'pending_manager';
            } else {
                $stage = 'pending_final';
            }

        } else {
            // Downsize / Suspension: current team's employee moves to a selected destination team.
            if (!$employee)
                throw new RuntimeException('Select the employee to move.');
            $q = $pdo->prepare("SELECT role FROM users WHERE id=? AND is_active=1");
            $q->execute([$sourceManagerId]);
            $sourceRole = (string) ($q->fetchColumn() ?: '');
            if (!in_array($sourceRole, ['manager', 'training_manager'], true))
                throw new RuntimeException('Select a valid current Manager / Training Manager.');
            if ((int) $employee['manager_id'] !== $sourceManagerId)
                throw new RuntimeException('Employee is not part of the selected current team.');
            $q = $pdo->prepare("SELECT id,tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
            $q->execute([$sourceTlId, $sourceManagerId]);
            $srcTl = $q->fetch(PDO::FETCH_ASSOC);
            if (!$srcTl || strcasecmp((string) $employee['tl_name'], (string) $srcTl['tl_name']) !== 0)
                throw new RuntimeException('Select the employee current TL.');
            $sourceTlName = (string) $srcTl['tl_name'];

            if ($reason === 'Move to Training') {
                // Move an existing operational employee into a selected Training Manager / TL.
                if ($sourceRole !== 'manager') {
                    throw new RuntimeException('Move to Training is available only for employees currently under an operational Manager.');
                }
                if (!$sourceProcessId) {
                    throw new RuntimeException('Select the employee current Process.');
                }
                $q = $pdo->prepare("SELECT p.process_name FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$sourceProcessId, $sourceTlId]);
                $sourceProcessName = (string) ($q->fetchColumn() ?: '');
                if (!$sourceProcessName || strcasecmp($sourceProcessName, (string) $employee['process_name']) !== 0) {
                    throw new RuntimeException('Select the employee current Process.');
                }
                $targetTrainingManagerId = (int) ($_POST['target_training_manager_id'] ?? 0);
                $q = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='training_manager' AND is_active=1");
                $q->execute([$targetTrainingManagerId]);
                if (!$q->fetchColumn()) {
                    throw new RuntimeException('Select a valid Training Manager.');
                }
                $targetTlId = (int) ($_POST['target_training_tl_id'] ?? 0);
                $q = $pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
                $q->execute([$targetTlId, $targetTrainingManagerId]);
                $targetTlName = (string) ($q->fetchColumn() ?: '');
                if (!$targetTlName) {
                    throw new RuntimeException('Select a Training TL under the selected Training Manager.');
                }
                $targetManagerId = $targetTrainingManagerId;
                $newProcessName = 'Training';
                $newProcessCode = null;
                $newStatus = 'Training';
                $newRole = $employee['employee_role'];
                $newShift = $employee['shift_time'];
                $workingDays = $employee['working_days'];
                $weekOffs = $employee['week_offs'];
                // Training Manager reviews first, followed by Final Approver.
                $stage = 'pending_training';
            } elseif ($sourceRole === 'training_manager') {
                // Training Manager source membership is determined by manager_id and TL,
                // not by process_name/status. Employees can have operational process names
                // and Working status while still reporting to the Training Manager.
                $sourceProcessId = 0;
                $sourceProcessName = 'Training';
                $targetManagerId = (int) ($_POST['target_manager_id'] ?? 0);
                $q = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1");
                $q->execute([$targetManagerId]);
                if (!$q->fetchColumn())
                    throw new RuntimeException('Select a destination Manager.');
                $targetTlId = (int) ($_POST['target_tl_id'] ?? 0);
                $q = $pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
                $q->execute([$targetTlId, $targetManagerId]);
                $targetTlName = (string) ($q->fetchColumn() ?: '');
                if (!$targetTlName)
                    throw new RuntimeException('Select a destination TL under the selected Manager.');
                $targetProcessId = (int) ($_POST['target_process_id'] ?? 0);
                $q = $pdo->prepare("SELECT p.process_name,p.process_code FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$targetProcessId, $targetTlId]);
                $dest = $q->fetch(PDO::FETCH_ASSOC);
                if (!$dest)
                    throw new RuntimeException('Select a destination Process under the selected TL.');
                $newProcessName = $dest['process_name'];
                $newProcessCode = $dest['process_code'];
                $newStatus = 'Working';
                $targetTrainingManagerId = null;
                // Employee has completed Training and is entering an operational process.
                // The destination Manager reviews first, then Final Approver.
                $stage = 'pending_manager';
            } else {
                // Operational Manager can downsize / suspend only their own team and send it to Training.
                if ((int) $employee['manager_id'] !== $uid && $isManager)
                    throw new RuntimeException('You can only move employees from your own team.');
                $q = $pdo->prepare("SELECT p.process_name FROM process_master p JOIN tl_process_mapping x ON x.process_id=p.id WHERE p.id=? AND x.tl_id=? AND p.is_active=1");
                $q->execute([$sourceProcessId, $sourceTlId]);
                $sourceProcessName = (string) ($q->fetchColumn() ?: '');
                if (!$sourceProcessName || strcasecmp($sourceProcessName, (string) $employee['process_name']) !== 0)
                    throw new RuntimeException('Select the employee current Process.');

                $targetTrainingManagerId = (int) ($_POST['target_training_manager_id'] ?? 0);
                $q = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='training_manager' AND is_active=1");
                $q->execute([$targetTrainingManagerId]);
                if (!$q->fetchColumn())
                    throw new RuntimeException('Select a Training Manager.');
                $targetTlId = (int) ($_POST['target_training_tl_id'] ?? 0);
                $q = $pdo->prepare("SELECT tl_name FROM tl_master WHERE id=? AND manager_id=? AND is_active=1");
                $q->execute([$targetTlId, $targetTrainingManagerId]);
                $targetTlName = (string) ($q->fetchColumn() ?: '');
                if (!$targetTlName)
                    throw new RuntimeException('Select a Training TL under the Training Manager.');
                $targetManagerId = $targetTrainingManagerId;
                $newProcessName = 'Training';
                $newProcessCode = null;
                $newStatus = 'Training';
                // Existing workflow: Training Manager first, then Final Approver.
                $stage = 'pending_training';
            }
            $newStatus = $newStatus ?: 'Training';
            $newRole = $employee['employee_role'];
            $newShift = $employee['shift_time'];
            $workingDays = $employee['working_days'];
            $weekOffs = $employee['week_offs'];
        }

        $newDesignation = $employee['designation'] ?? null;
        $newDepartment = $employee['department'] ?? null;
        $newSystem = $employee['system_expertise'] ?? null;
        $newDestinations = $employee['destinations'] ?? null;
        $newSeat = $employee['seat_number'] ?? null;
        $codePrefix = 'MV-' . date('ymd') . '-';
        $code = null;
        // Use a shorter 4-character suffix and retry if that code already exists.
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidateCode = $codePrefix . strtoupper(bin2hex(random_bytes(2)));
            $checkCode = $pdo->prepare('SELECT 1 FROM movement_requests WHERE request_code = ? LIMIT 1');
            $checkCode->execute([$candidateCode]);
            if (!$checkCode->fetchColumn()) {
                $code = $candidateCode;
                break;
            }
        }
        if ($code === null) {
            throw new RuntimeException('Could not generate a unique movement request code. Please try again.');
        }
        $columns = ['request_code', 'employee_id', 'requested_by', 'current_manager_id', 'target_manager_id', 'movement_reason', 'movement_remark', 'movement_date', 'new_designation', 'new_department', 'new_role', 'new_process_name', 'new_process_code', 'new_system_expertise', 'new_destinations', 'new_status', 'new_seat_number', 'new_tl_name', 'new_shift_time', 'new_working_days', 'new_week_offs', 'new_floor_id', 'new_block_id', 'approval_stage', 'target_training_manager_id', 'source_manager_id', 'source_process_id', 'resource_role', 'target_tl_id', 'source_tl_id'];
        $values = [$code, $employeeId ?: null, $uid, $employee['manager_id'] ?? $sourceManagerId, $targetManagerId, $reason, $movementRemark, $moveDate, $newDesignation, $newDepartment, $newRole, $newProcessName, $newProcessCode, $newSystem, $newDestinations, $newStatus, $newSeat, $targetTlName, $newShift, $workingDays, $weekOffs, $floorId, $blockId, $stage, $targetTrainingManagerId, $sourceManagerId ?: null, $sourceProcessId ?: null, $resourceRole ?: null, $targetTlId ?: null, $sourceTlId ?: null];
        $pdo->prepare('INSERT INTO movement_requests (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')')->execute($values);

        try {
            // Notify the first-stage reviewer automatically; configured To/CC are additional recipients.
            $movementId = (int)$pdo->lastInsertId();
            $mailStmt = $pdo->prepare("
                SELECT m.*, e.name AS employee_name, e.emp_code,
                       cm.name AS current_manager, tm.name AS target_manager,
                       e.process_name AS old_process_name
                FROM movement_requests m
                LEFT JOIN employees e ON e.id=m.employee_id
                LEFT JOIN users cm ON cm.id=m.current_manager_id
                LEFT JOIN users tm ON tm.id=m.target_manager_id
                WHERE m.id=?
            ");
            $mailStmt->execute([$movementId]);
            $mailMovement = $mailStmt->fetch(PDO::FETCH_ASSOC) ?: [
                'request_code' => $code,
                'movement_reason' => $reason,
                'current_manager' => '',
                'target_manager' => ''
            ];
    
            $reviewerIds = [];
            if ($stage === 'pending_manager') {
                $reviewerIds[] = ($sourceRole === 'training_manager')
                    ? $targetManagerId
                    : ($sourceManagerId ?: (int)($employee['manager_id'] ?? 0));
            } elseif ($stage === 'pending_training') {
                $reviewerIds[] = (int)($targetTrainingManagerId ?? $targetManagerId);
            }
    
            $reviewerEmails = $reviewerIds
                ? app_user_emails($pdo, $reviewerIds)
                : app_movement_final_approver_emails($pdo);
    
            app_mail(
                $pdo,
                $config,
                'cross_manager_movement',
                "New movement request {$code} - Awaiting review",
                app_movement_email_summary($mailMovement) .
                    "Submitted By: " . (string)($user['name'] ?? '') . "\n" .
                    "Current Approval Stage: " . ucwords(str_replace('_', ' ', $stage)) . "\n" .
                    "Please sign in to UNIRE RMS to review this request.",
                $reviewerEmails
            );
        } catch (Throwable $mailError) {
            error_log('UNIRE RMS movement submission email failed: ' . $mailError->getMessage());
        }
        // Bitrix24 delivery is independent from email and cannot block the movement request.
        try {
            $bitrixRecipients = $reviewerIds ?: array_merge([$targetManagerId, $sourceManagerId], app_final_approver_ids($pdo));
            app_bitrix_notify($pdo, 'new_movement', "New movement request {$code}", app_movement_email_summary($mailMovement) .
                "Submitted By: " . (string)($user['name'] ?? '') . "\nApproval Stage: " . ucwords(str_replace('_', ' ', $stage)), $bitrixRecipients);
        } catch (Throwable $bitrixError) {
            error_log('UNIRE RMS movement submission Bitrix24 failed: ' . $bitrixError->getMessage());
        }
        $submittedCode = $code;
        $msg = "Movement request $code submitted successfully.";
        $kind = 'success';
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $kind = 'danger';
    }

    if ($quickMode) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $kind === 'success', 'message' => $msg, 'request_code' => $submittedCode], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

layout_header('Employee Movement');
?>
<?php if ($msg): ?>
    <div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="content-card mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="mb-1">Top 3 Employees – Most Movements</h5><small class="text-muted">Based on all approved
                movements (overall).</small>
        </div>
        <span class="badge bg-light text-dark border">Overall</span>
    </div>
    <div class="row g-3">
        <?php if ($topMovementEmployees):
            foreach ($topMovementEmployees as $rank => $topEmployee): ?>
                <div class="col-md-4">
                    <div class="border rounded-3 p-3 h-100 d-flex justify-content-between align-items-center">
                        <div>
                            <div class="small text-muted">#<?= $rank + 1 ?></div>
                            <strong><?= e($topEmployee['employee_name'] ?: 'Employee record unavailable') ?></strong>
                            <div class="small text-muted"><?= e($topEmployee['emp_code'] ?: '—') ?></div>
                        </div>
                        <div class="text-end"><strong class="fs-4"><?= (int) $topEmployee['movement_count'] ?></strong>
                            <div class="small text-muted">Movements</div>
                        </div>
                    </div>
                </div>
            <?php endforeach; else: ?>
            <div class="col-12">
                <div class="text-muted small">No approved movements found in this period.</div>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="content-card">
    <h5 class="mb-3">Employee Movement</h5>
    <p class="small text-muted mb-3">Managers can request employees from a Training Manager into their process. Training
        Managers can request movement of Training team members to an operational Manager / Process; the destination
        Manager reviews first.</p>
    <form method="post" id="movementForm" class="row g-3"><?= csrf_field() ?>
        <div class="col-md-4"><label class="form-label">Movement Reason</label><select class="form-select"
                name="movement_reason" id="reason" required>
                <option value="">Select Reason</option>
                <option>Replacement</option>
                <option>Bench</option>
                <option>Downsize</option>
                <option>Suspension</option>
                <option>Other – Move to Training</option>
                <option>Move to Training</option>
            </select></div>
        <div class="col-md-8" id="movementRemarkWrap" style="display:none">
            <label class="form-label" for="movementRemark">Remark <span class="text-danger">*</span></label>
            <textarea class="form-control" name="movement_remark" id="movementRemark" rows="2" maxlength="2000" placeholder="Enter reason for moving this employee to Training"></textarea>
            <small class="text-muted">Mandatory for Move to Training and Other – Move to Training.</small>
        </div>
        <div class="col-md-4" id="requestManagerWrap"><label class="form-label">Requesting Manager</label>
            <select class="form-select" name="request_manager_id" id="requestManager" <?= ($isManager || $isTrainingManager) ? 'disabled' : '' ?> required>
                <option value="">Select Manager</option><?php foreach ($managers as $m): ?>
                    <option value="<?= (int) $m['id'] ?>" <?= $isManager && $uid === (int) $m['id'] ? 'selected' : '' ?>>
                        <?= e($m['name']) ?></option><?php endforeach; ?><?php if ($isTrainingManager): ?>
                    <option value="<?= $uid ?>" selected><?= e((string) $user['name']) ?> (Training Manager)</option>
                <?php endif; ?>
            </select>
            <?php if ($isManager || $isTrainingManager): ?><input type="hidden" name="request_manager_id"
                    value="<?= $uid ?>"><?php endif; ?>
        </div>
        <div class="col-md-4"><label class="form-label">Move Date</label><input class="form-control" type="date"
                name="movement_date" value="<?= e(date('Y-m-d')) ?>" required></div>

        <div class="col-12">
            <hr class="my-1">
            <h6 class="mb-0" id="sourceHeading">Movement From</h6>
        </div>
        <div class="col-md-4" id="sourceManagerWrap"><label class="form-label" id="sourceManagerLabel">Move From
                Manager</label><select class="form-select" name="source_manager_id" id="sourceManager">
                <option value="">Select Manager</option><?php foreach ($managers as $m): ?>
                    <option value="<?= (int) $m['id'] ?>" data-role="manager"><?= e($m['name']) ?> (Manager)</option>
                <?php endforeach; ?><?php foreach ($trainingManagers as $t): ?>
                    <option value="<?= (int) $t['id'] ?>" data-role="training_manager"><?= e($t['name']) ?> (Training
                        Manager)</option><?php endforeach; ?>
            </select></div>
        <div class="col-md-4" id="sourceTlWrap" style="display:none"><label class="form-label">TL Name</label><select
                class="form-select" name="source_tl_id" id="sourceTl">
                <option value="">Select TL</option>
            </select></div>
        <div class="col-md-4" id="sourceProcessWrap" style="display:none"><label class="form-label">Process
                Name</label><select class="form-select" name="source_process_id" id="sourceProcess">
                <option value="">Select Process</option>
            </select></div>
        <div class="col-md-4" id="resourceRoleWrap" style="display:none"><label class="form-label">Resource
                Required</label><select class="form-select" name="resource_role" id="resourceRole">
                <option value="">Select</option>
                <option>Maker</option>
                <option>Checker</option>
                <option>All</option>
            </select><small class="text-muted" id="resourceRoleHint">Maker: all Maker employees · Checker: all Checker employees · All: every available employee</small></div>
        <div class="col-md-4" id="employeeWrap" style="display:none"><label class="form-label">Available
                Employee</label><select class="form-select" name="employee_id" id="employee">
                <option value="">Select Employee</option>
            </select></div>

        <div class="col-12" id="destinationHeading" style="display:none">
            <hr class="my-1">
            <h6 class="mb-0">Destination / Requested Team</h6>
        </div>
        <div class="col-md-4" id="targetManagerWrap" style="display:none"><label class="form-label">Destination
                Manager</label><select class="form-select" name="target_manager_id" id="targetManager">
                <option value="">Select Manager</option><?php foreach ($managers as $m): ?>
                    <option value="<?= (int) $m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="col-md-4" id="targetTlWrap" style="display:none"><label class="form-label">Destination
                TL</label><select class="form-select" name="target_tl_id" id="targetTl">
                <option value="">Select TL</option>
            </select></div>
        <div class="col-md-4" id="targetProcessWrap" style="display:none"><label class="form-label">Destination
                Process</label><select class="form-select" name="target_process_id" id="targetProcess">
                <option value="">Select Process</option>
            </select></div>
        <div class="col-md-4" id="trainingManagerWrap" style="display:none"><label class="form-label">Training
                Manager</label><select class="form-select" name="target_training_manager_id" id="trainingManager">
                <option value="">Select Training Manager</option><?php foreach ($trainingManagers as $t): ?>
                    <option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="col-md-4" id="trainingTlWrap" style="display:none"><label class="form-label">Training
                TL</label><select class="form-select" name="target_training_tl_id" id="trainingTl">
                <option value="">Select Training TL</option>
            </select></div>

        <div class="col-12" id="replacementExtras" style="display:none">
            <hr class="my-1">
            <h6>Replacement Allocation Details</h6>
            <div class="row g-3">
                <div class="col-md-4"><label class="form-label">Shift Time</label><select class="form-select"
                        name="shift_time" id="shift">
                        <option value="">Select Shift</option><?php foreach ($shifts as $s): ?>
                            <option><?= e($s) ?></option><?php endforeach; ?>
                        <option>Custom Shift</option>
                    </select></div>
                <div class="col-md-4" id="customShiftWrap" style="display:none"><label class="form-label">Custom
                        Shift</label>
                    <div class="d-flex gap-2"><input class="form-control" type="time" name="custom_start"><input
                            class="form-control" type="time" name="custom_end"></div>
                </div>
                <div class="col-md-4"><label class="form-label">Working Days</label><select class="form-select"
                        name="working_days" id="workingDays">
                        <option value="5">5 Days (Mon-Fri)</option>
                        <option value="6">6 Days (Select)</option>
                    </select></div>
                <div class="col-12" id="sixDaysWrap" style="display:none"><label class="form-label">Select 6 working
                        days</label>
                    <div class="d-flex flex-wrap gap-3"><?php foreach ($days as $d): ?><label><input type="checkbox"
                                    name="working_day_list[]" value="<?= e($d) ?>"> <?= e($d) ?></label><?php endforeach; ?>
                    </div>
                </div>
                <div class="col-md-4"><label class="form-label">Floor</label><select class="form-select" name="floor_id"
                        id="floor">
                        <option value="">Select Floor</option>
                        <?php foreach ($pdo->query("SELECT id,floor_code FROM floor_master WHERE is_active=1 ORDER BY floor_code") as $f): ?>
                            <option value="<?= (int) $f['id'] ?>"><?= e($f['floor_code']) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-md-4"><label class="form-label">Block</label><select class="form-select" name="block_id"
                        id="block">
                        <option value="">Select Block</option>
                        <?php foreach ($pdo->query("SELECT id,floor_id,block_code FROM floor_blocks WHERE is_active=1 ORDER BY block_code") as $b): ?>
                            <option value="<?= (int) $b['id'] ?>" data-floor="<?= (int) $b['floor_id'] ?>">
                                <?= e($b['block_code']) ?></option><?php endforeach; ?>
                    </select></div>
            </div>
        </div>

        <div class="col-12" id="employeePreview" style="display:none">
            <div class="alert alert-light border mb-0"><strong id="previewName"></strong>
                <div class="row mt-2">
                    <div class="col-md-3"><small>Experience</small>
                        <div id="previewExperience">—</div>
                    </div>
                    <div class="col-md-3"><small>Systems</small>
                        <div id="previewSystems">—</div>
                    </div>
                    <div class="col-md-3"><small>Destinations</small>
                        <div id="previewDestinations">—</div>
                    </div>
                    <div class="col-md-3"><small>Current Process / TL / Role / Status</small>
                        <div id="previewCurrent">—</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12"><button class="btn btn-primary px-4" type="submit">Send Movement Request</button></div>
    </form>
</div>

<div class="content-card mt-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="mb-1">Movement History</h5><small class="text-muted">Search employee, employee code, request
                code, reason, process or manager.</small>
        </div>
        <span class="badge bg-light text-dark border"><?= count($movementHistory) ?> records (maximum 250)</span>
    </div>
    <form method="get" class="row g-2 align-items-end mb-3">
        <?php if ($prefillEmployeeId): ?><input type="hidden" name="employee_id"
                value="<?= $prefillEmployeeId ?>"><?php endif; ?>
        <div class="col-lg-6">
            <label class="form-label">Search History</label>
            <input class="form-control" type="search" name="history_q" value="<?= e($historySearch) ?>"
                placeholder="Employee name / code / request / process / manager">
        </div>
        <div class="col-lg-3">
            <label class="form-label">History Period</label>
            <select class="form-select" name="history_months">
                <?php foreach ([1, 2, 3, 6] as $months): ?>
                    <option value="<?= $months ?>" <?= $historyMonths === $months ? 'selected' : '' ?>>Last <?= $months ?>
                        Month<?= $months === 1 ? '' : 's' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-lg-3 d-flex gap-2">
            <button class="btn btn-primary flex-fill" type="submit">Search</button>
            <button class="btn btn-success" type="submit" name="export_history" value="csv">Export CSV</button>
            <a class="btn btn-outline-secondary"
                href="movement.php<?= $prefillEmployeeId ? '?employee_id=' . $prefillEmployeeId : '' ?>">Clear</a>
        </div>
    </form>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Employee</th>
                    <th>Request Code</th>
                    <th>Reason</th>
                    <th>Remark</th>
                    <th>From Manager</th>
                    <th>Requested By</th>
                    <th>To Manager</th>
                    <th>New Process / TL</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($movementHistory as $historyRow): ?>
                    <tr>
                        <td class="text-nowrap"><?= e($historyRow['movement_date'] ?? '') ?></td>
                        <td><strong><?= e($historyRow['employee_name'] ?: 'Employee record unavailable') ?></strong><br><small
                                class="text-muted"><?= e($historyRow['emp_code'] ?: '—') ?></small></td>
                        <td><?= e($historyRow['request_code']) ?></td>
                        <td><?= e($historyRow['movement_reason']) ?></td>
                        <td><?= e($historyRow['movement_remark'] ?: '—') ?></td>
                        <td><?= e($historyRow['source_manager_name'] ?: '—') ?></td>
                        <td><?= e($historyRow['requested_by_name'] ?: '—') ?></td>
                        <td><?= e($historyRow['target_manager_name'] ?: '—') ?></td>
                        <td><?= e($historyRow['new_process_name'] ?: '—') ?><br><small
                                class="text-muted"><?= e($historyRow['new_tl_name'] ?: '') ?></small></td>
                        <?php
                            $stage = strtolower((string) ($historyRow['approval_stage'] ?? ''));
                            $stageBadgeClass = match ($stage) {
                                'approved' => 'bg-success',
                                'rejected' => 'bg-danger',
                                'pending_final' => 'bg-warning text-dark',
                                'pending_manager' => 'bg-primary',
                                'pending_training' => 'bg-info text-dark',
                                default => 'bg-secondary',
                            };
                            $stageLabel = ucwords(str_replace('_', ' ', $stage ?: 'unknown'));
                        ?>
                        <td><span class="badge <?= e($stageBadgeClass) ?>"><?= e($stageLabel) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$movementHistory): ?>
                    <tr>
                        <td colspan="10" class="text-center text-muted py-4">No movement history found for this
                            period/search.</td>
                    </tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
    (() => {
        const tls = <?= json_encode($tls, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const processes = <?= json_encode($processes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const employees = <?= json_encode($employees, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const $ = id => document.getElementById(id);
        const reason = $('reason'), manager = $('requestManager'), sourceManager = $('sourceManager'), targetManager = $('targetManager'), sourceTl = $('sourceTl'), sourceProcess = $('sourceProcess'), resourceRole = $('resourceRole'), employee = $('employee');
        const setOptions = (el, items, placeholder, labelKey = 'tl_name', valueKey = 'id') => { el.innerHTML = ''; let first = new Option(placeholder, ''); el.add(first); items.forEach(x => el.add(new Option(x[labelKey], x[valueKey]))); };
        const selectedSourceRole = () => sourceManager.selectedOptions[0]?.dataset.role || '';
        const isMoveToTraining = () => ['Downsize', 'Suspension', 'Other – Move to Training', 'Move to Training'].includes(reason.value);
        const isReplacementBench = () => ['Replacement', 'Bench'].includes(reason.value);
        function fillSource() {
            const mid = Number(sourceManager.value), role = selectedSourceRole();
            const list = tls.filter(t => Number(t.manager_id) === mid);
            setOptions(sourceTl, list, 'Select TL');
            if (role === 'training_manager') { sourceProcess.innerHTML = '<option value="0">Training (automatic)</option>'; sourceProcess.value = '0'; $('sourceProcessWrap').style.display = 'none'; }
            else { setOptions(sourceProcess, [], 'Select Process', 'process_name'); $('sourceProcessWrap').style.display = mid ? 'block' : 'none'; }
            sourceTl.dispatchEvent(new Event('change'));
        }
        function fillSourceProcess() {
            const tlid = Number(sourceTl.value);
            if (selectedSourceRole() === 'training_manager') { sourceProcess.value = '0'; }
            else setOptions(sourceProcess, processes.filter(p => Number(p.tl_id) === tlid), 'Select Process', 'process_name');
            fillEmployees();
        }
        function fillTarget() {
            const trainingInitiated = <?= $isTrainingManager ? 'true' : 'false' ?> && isMoveToTraining();
            const mid = trainingInitiated ? Number(targetManager.value) : Number(manager.value);
            setOptions($('targetTl'), tls.filter(t => Number(t.manager_id) === mid), 'Select TL');
            fillTargetProcess();
        }
        function fillTargetProcess() {
            const tlid = Number($('targetTl').value);
            setOptions($('targetProcess'), processes.filter(p => Number(p.tl_id) === tlid), 'Select Process', 'process_name');
        }
        function fillTraining() {
            const mid = Number($('trainingManager').value);
            setOptions($('trainingTl'), tls.filter(t => Number(t.manager_id) === mid), 'Select Training TL');
        }
        function fillEmployees() {
            const r = reason.value, role = selectedSourceRole(), mid = Number(sourceManager.value), tl = tls.find(t => Number(t.id) === Number(sourceTl.value));
            let list = employees.filter(e => Number(e.manager_id) === mid && tl && String(e.tl_name || '').toLowerCase() === String(tl.tl_name).toLowerCase());
            if (role === 'manager' && sourceProcess.value && resourceRole.value !== 'All') { const p = processes.find(x => Number(x.id) === Number(sourceProcess.value)); list = list.filter(e => p && String(e.process_name || '').toLowerCase() === p.process_name.toLowerCase()); }
            // For Training Managers, manager_id + selected TL already identify the source team.
            // Do not filter by process_name/status: assigned employees may be Working in an
            // operational process and must still be available for movement.
            if (role === 'manager' && !sourceProcess.value) list = [];

            // Maker / Checker selection filters only by actual employee role.
            // DOJ and movement eligibility are dashboard filters, not movement restrictions.
            const selectedResource = resourceRole.value;
            if (['Replacement', 'Bench'].includes(r) && selectedResource === 'Maker') {
                list = list.filter(e => String(e.employee_role || '').toLowerCase() === 'maker');
            } else if (['Replacement', 'Bench'].includes(r) && selectedResource === 'Checker') {
                list = list.filter(e => String(e.employee_role || '').toLowerCase() === 'checker');
            }
            // All keeps every available employee under the selected Manager / TL.
            setOptions(employee, list.map(e => ({ id: e.id, label: `${e.emp_code} - ${e.name} | ${e.employee_role || ''} | DOJ: ${e.doj || 'Not set'} | ${e.status || ''}` })), 'Select Employee', 'label');
            $('employeeWrap').style.display = tl ? 'block' : 'none';
            employee.required = true;
            $('employeePreview').style.display = 'none';
        }
        function updateUI() {
            const r = reason.value, down = isMoveToTraining(), rb = isReplacementBench();
            const isOtherTraining = ['Other – Move to Training', 'Move to Training'].includes(r);
            $('movementRemarkWrap').style.display = isOtherTraining ? 'block' : 'none';
            $('movementRemark').required = isOtherTraining;
            if (!isOtherTraining) $('movementRemark').value = '';
            $('sourceHeading').textContent = down ? 'Current Employee Details' : 'Move From';
            $('sourceManagerLabel').textContent = down ? 'Current Manager' : 'Move From Manager';
            $('sourceManager').innerHTML = '<option value="">Select Manager</option>';
            let ms = <?= json_encode($managers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
            const loggedInIsManager = <?= $isManager ? 'true' : 'false' ?>;
            const loggedInIsTrainingManager = <?= $isTrainingManager ? 'true' : 'false' ?>;
            const loggedInManagerId = <?= $uid ?>;
            const trainingManagers = <?= json_encode($trainingManagers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
            if (down && loggedInIsManager) ms = ms.filter(m => Number(m.id) === loggedInManagerId);
            if (down && loggedInIsTrainingManager) {
                const ownTraining = trainingManagers.filter(t => Number(t.id) === loggedInManagerId);
                ownTraining.forEach(t => { let o = new Option(t.name + ' (Training Manager)', t.id); o.dataset.role = 'training_manager'; sourceManager.add(o); });
            } else {
                ms.forEach(m => sourceManager.add(new Option(m.name + ' (Manager)', m.id, false, false)));
                if (rb) trainingManagers.forEach(t => { let o = new Option(t.name + ' (Training Manager)', t.id); o.dataset.role = 'training_manager'; sourceManager.add(o); });
            }
            [...sourceManager.options].forEach(o => { if (o.value && !o.dataset.role) o.dataset.role = 'manager'; });
            if (<?= ($isManager || $isTrainingManager) ? 'true' : 'false' ?>) sourceManager.value = String(<?= $uid ?>);
            $('sourceTlWrap').style.display = (down || rb) ? 'block' : 'none';
            $('sourceProcessWrap').style.display = (down || rb) ? 'block' : 'none';
            $('resourceRoleWrap').style.display = rb ? 'block' : 'none';
            $('destinationHeading').style.display = rb || down ? 'block' : 'none';
            const trainingInitiated = <?= $isTrainingManager ? 'true' : 'false' ?> && down;
            $('targetManagerWrap').style.display = trainingInitiated ? 'block' : 'none';
            $('targetTlWrap').style.display = (rb || trainingInitiated) ? 'block' : 'none'; $('targetProcessWrap').style.display = (rb || trainingInitiated) ? 'block' : 'none';
            $('trainingManagerWrap').style.display = (down && !trainingInitiated) ? 'block' : 'none'; $('trainingTlWrap').style.display = (down && !trainingInitiated) ? 'block' : 'none';
            // Both Replacement and Bench require shift, working days, floor and block details.
            $('replacementExtras').style.display = rb ? 'block' : 'none';
            const allocationHeading = $('replacementExtras').querySelector('h6');
            if (allocationHeading) {
                allocationHeading.textContent = r === 'Bench' ? 'Bench Allocation Details' : 'Replacement Allocation Details';
            }
            $('requestManagerWrap').style.display = down ? 'block' : 'block';
            if (down && <?= $isTrainingManager ? 'true' : 'false' ?>) $('sourceProcessWrap').style.display = 'none';
            fillSource(); fillTarget(); fillTraining(); fillEmployees();
        }
        sourceManager.addEventListener('change', fillSource);
        manager.addEventListener('change', fillTarget);
        targetManager.addEventListener('change', fillTarget);
        sourceTl.addEventListener('change', fillSourceProcess);
        sourceProcess.addEventListener('change', fillEmployees);
        const prefillEmployeeId = <?= $prefillEmployeeId ?>;
        let movementPrefillApplied = false;
        function applyMovementPrefill() {
            if (!prefillEmployeeId || movementPrefillApplied || !reason.value) return;
            const emp = employees.find(x => Number(x.id) === prefillEmployeeId);
            if (!emp) return;
            const sourceOption = [...sourceManager.options].find(o => Number(o.value) === Number(emp.manager_id));
            if (!sourceOption) return;
            sourceManager.value = String(emp.manager_id);
            fillSource();
            const tl = tls.find(x => Number(x.manager_id) === Number(emp.manager_id) && String(x.tl_name || '').toLowerCase() === String(emp.tl_name || '').toLowerCase());
            if (!tl) return;
            sourceTl.value = String(tl.id);
            fillSourceProcess();
            if (selectedSourceRole() === 'manager') {
                const proc = processes.find(x => Number(x.tl_id) === Number(tl.id) && String(x.process_name || '').toLowerCase() === String(emp.process_name || '').toLowerCase());
                if (proc) { sourceProcess.value = String(proc.id); fillEmployees(); }
            }
            if (['Maker', 'Checker'].includes(String(emp.employee_role || ''))) { resourceRole.value = emp.employee_role; }
            fillEmployees();
            employee.value = String(emp.id);
            employee.dispatchEvent(new Event('change'));
            movementPrefillApplied = true;
        }
        reason.addEventListener('change', () => { updateUI(); applyMovementPrefill(); });
        resourceRole.addEventListener('change', fillEmployees);
        $('targetTl').addEventListener('change', fillTargetProcess);
        $('trainingManager').addEventListener('change', fillTraining);
        $('shift').addEventListener('change', () => $('customShiftWrap').style.display = $('shift').value === 'Custom Shift' ? 'block' : 'none');
        $('workingDays').addEventListener('change', () => $('sixDaysWrap').style.display = $('workingDays').value === '6' ? 'block' : 'none');
        $('floor').addEventListener('change', () => { [...$('block').options].forEach(o => { if (o.value) o.hidden = o.dataset.floor !== $('floor').value; }); $('block').value = ''; });
        employee.addEventListener('change', () => {
            const e = employees.find(x => Number(x.id) === Number(employee.value)); if (!e) { $('employeePreview').style.display = 'none'; return; }
            let exp = '—'; if (e.doj) { const d = new Date(e.doj + 'T00:00:00'), n = new Date(); let m = Math.max(0, (n.getFullYear() - d.getFullYear()) * 12 + n.getMonth() - d.getMonth() - (n.getDate() < d.getDate() ? 1 : 0)); exp = Math.floor(m / 12) + ' years ' + m % 12 + ' months'; }
            $('previewName').textContent = e.emp_code + ' - ' + e.name; $('previewExperience').textContent = exp; $('previewSystems').textContent = e.system_expertise || '—'; $('previewDestinations').textContent = e.destinations || '—'; $('previewCurrent').textContent = [e.process_name, e.tl_name, e.employee_role, e.status].filter(Boolean).join(' / ') || '—'; $('employeePreview').style.display = 'block';
        });
        updateUI();
        applyMovementPrefill();
    })();
</script>
<?php layout_footer(); ?>