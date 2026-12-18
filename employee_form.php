<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
// Preserve the exact employee-list URL (filters, search and sorting) across Edit/Save/Cancel.
$returnTo = 'employees.php';
$returnCandidate = trim((string)($_GET['return_to'] ?? ''));
if ($returnCandidate !== '') {
    $parsedReturn = parse_url($returnCandidate);
    // Accept only a relative employees.php URL; never allow an external redirect.
    if ($parsedReturn !== false
        && empty($parsedReturn['scheme'])
        && empty($parsedReturn['host'])
        && empty($parsedReturn['user'])
        && empty($parsedReturn['pass'])
        && ltrim((string)($parsedReturn['path'] ?? ''), '/') === 'employees.php'
    ) {
        $returnTo = 'employees.php' . (!empty($parsedReturn['query']) ? '?' . $parsedReturn['query'] : '');
    }
}
$row = [];

if ($id) {
    $s = $pdo->prepare("SELECT * FROM employees WHERE id=?");
    $s->execute([$id]);
    $row = $s->fetch(PDO::FETCH_ASSOC) ?: [];
    if (!$row) {
        exit('Employee not found.');
    }
    if (in_array(current_user()['role'], ['manager','training_manager'], true) && (int)$row['manager_id'] !== (int)current_user()['id']) {
        http_response_code(403);
        exit('Access denied.');
    }
    // Once a Manager nominates an employee as Resigned, HR owns the exit workflow.
    // Prevent direct URL access from editing that employee or changing the status back.
    if (in_array((current_user()['role'] ?? ''), ['manager','training_manager'], true) && in_array((string)($row['status'] ?? ''), ['Resigned','Left','Absconding','Long Leave','Asked to Leave','Terminated'], true)) {
        http_response_code(403);
        exit('This employee has been handed over to HR for exit processing.');
    }
}

$currentRole = (string)(current_user()['role'] ?? '');
// Managers can only nominate a resignation. HR handles all leave/exit classifications.
if ($currentRole === 'manager') {
    // Managers can move legacy Bench employees to Working or nominate Resigned.
    $statuses = ['Working', 'Resigned', 'Notice Period'];
} elseif ($currentRole === 'training_manager') {
    // Training Managers can manage Training team status as well as Working / Resigned.
    $statuses = ['Working', 'Resigned', 'Training', 'Notice Period'];
} else {
    $statuses = ['Working', 'Bench', 'Training', 'Resigned', 'Notice Period'];
}
$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

$pdo->exec("
    CREATE TABLE IF NOT EXISTS designation_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        designation_name VARCHAR(150) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_designation_name (designation_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS department_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        department_name VARCHAR(150) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_department_name (department_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS employee_role_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        role_name VARCHAR(150) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_employee_role_name (role_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$defaultDesignations = [
    'Assistant Manager', 'Consultant', 'Executive', 'Process Associate',
    'Quality Associate', 'Senior Executive', 'Senior Process Associate',
    'Senior Quality Associate', 'SME', 'Team Lead'
];
$defaultEmployeeRoles = ['Checker', 'Executive', 'Handler', 'Maker'];
$defaultDepartments = ['Accounting', 'Travel Contracting', 'Travel Operations', 'Travel Reservation'];

$seedDepartment = $pdo->prepare("INSERT IGNORE INTO department_master(department_name) VALUES(?)");
foreach ($defaultDepartments as $option) $seedDepartment->execute([$option]);
// Deactivate removed legacy options so they no longer appear in new employee dropdowns.
$pdo->exec("UPDATE department_master SET is_active=0 WHERE department_name IN ('Contracting','Reservation')");
$departments = $pdo->query("SELECT department_name FROM department_master WHERE is_active=1 ORDER BY department_name")->fetchAll(PDO::FETCH_COLUMN);
if (!empty($row['department']) && !in_array($row['department'], $departments, true)) $departments[] = $row['department'];
natcasesort($departments);
$departments = array_values($departments);

$seedDesignation = $pdo->prepare("INSERT IGNORE INTO designation_master(designation_name) VALUES(?)");
foreach ($defaultDesignations as $option) $seedDesignation->execute([$option]);

$seedEmployeeRole = $pdo->prepare("INSERT IGNORE INTO employee_role_master(role_name) VALUES(?)");
foreach ($defaultEmployeeRoles as $option) $seedEmployeeRole->execute([$option]);

$pdo->exec("UPDATE designation_master SET is_active=0 WHERE designation_name IN ('PA','Sr PA','QA','Sr QA')");
$pdo->exec("UPDATE employee_role_master SET is_active=0 WHERE role_name='Trainee'");


$designations = $pdo->query("SELECT designation_name FROM designation_master WHERE is_active=1 ORDER BY designation_name")->fetchAll(PDO::FETCH_COLUMN);
$employeeRoles = $pdo->query("SELECT role_name FROM employee_role_master WHERE is_active=1 ORDER BY role_name")->fetchAll(PDO::FETCH_COLUMN);

// Keep a historical value available when editing an existing employee, without showing
// the old legacy options to everyone else.
if (!empty($row['designation']) && !in_array($row['designation'], $designations, true)) {
    $designations[] = $row['designation'];
}
if (!empty($row['employee_role']) && !in_array($row['employee_role'], $employeeRoles, true)) {
    $employeeRoles[] = $row['employee_role'];
}
natcasesort($designations);
natcasesort($employeeRoles);
$designations = array_values($designations);
$employeeRoles = array_values($employeeRoles);


$managers = $pdo->query("
    SELECT id,name,role FROM users
    WHERE role IN ('manager','training_manager') AND is_active=1
    ORDER BY name
")->fetchAll(PDO::FETCH_ASSOC);

$tls = $pdo->query("
    SELECT id,tl_name,manager_id
    FROM tl_master
    WHERE is_active=1
    ORDER BY tl_name
")->fetchAll(PDO::FETCH_ASSOC);

$processes = $pdo->query("
    SELECT id,process_name,process_code
    FROM process_master
    WHERE is_active=1
    ORDER BY process_name
")->fetchAll(PDO::FETCH_ASSOC);

/* Process links are used to show only processes assigned to the selected TL. */
$tlProcessLinks = [];
try {
    $links = $pdo->query("
        SELECT m.tl_id,p.id AS process_id,p.process_name,p.process_code
        FROM tl_process_mapping m
        INNER JOIN process_master p ON p.id=m.process_id
        WHERE p.is_active=1
        ORDER BY p.process_name
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($links as $link) {
        $tlProcessLinks[(int)$link['tl_id']][] = [
            'id' => (int)$link['process_id'],
            'name' => $link['process_name'],
            'code' => $link['process_code']
        ];
    }
} catch (Throwable $e) {
    /* If the mapping table has not yet been installed, the page remains usable
       and displays all active processes. Install tl_process_mapping.sql to enable TL filtering. */
}

$floors = $pdo->query("
    SELECT id,floor_code,floor_name
    FROM floor_master
    WHERE is_active=1
    ORDER BY floor_code
")->fetchAll(PDO::FETCH_ASSOC);

$blocks = $pdo->query("
    SELECT id,floor_id,block_code
    FROM floor_blocks
    WHERE is_active=1
    ORDER BY block_code
")->fetchAll(PDO::FETCH_ASSOC);

$selectedWorkingDays = [];
if (!empty($row['working_days'])) {
    $selectedWorkingDays = array_map('trim', explode(',', $row['working_days']));
} else {
    $selectedWorkingDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
}
$workingMode = count($selectedWorkingDays) === 6 ? '6' : '5';

// Dynamic master lists for System Expertise and Destinations Managed.
$pdo->exec("
    CREATE TABLE IF NOT EXISTS system_expertise_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        system_name VARCHAR(150) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_system_name (system_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS managed_destination_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        destination_name VARCHAR(150) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_destination_name (destination_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$defaultDestinations = [
    'UAE', 'OMAN', 'Turkey', 'Maldives', 'Mauritius', 'Sri Lanka',
    'Seychelles', 'Carribean', 'India', 'South Africa', 'Thailand', 'Jordan'
];
$seedDestination = $pdo->prepare("INSERT IGNORE INTO managed_destination_master(destination_name) VALUES(?)");
foreach ($defaultDestinations as $destination) {
    $seedDestination->execute([$destination]);
}

$systemOptions = $pdo->query("
    SELECT system_name FROM system_expertise_master WHERE is_active=1 ORDER BY system_name
")->fetchAll(PDO::FETCH_COLUMN);
$destinationOptions = $pdo->query("
    SELECT destination_name FROM managed_destination_master WHERE is_active=1 ORDER BY destination_name
")->fetchAll(PDO::FETCH_COLUMN);

// Include values already stored on employee records, so historical values remain selectable.
foreach ($pdo->query("SELECT system_expertise FROM employees WHERE system_expertise IS NOT NULL AND system_expertise<>''")->fetchAll(PDO::FETCH_COLUMN) as $stored) {
    foreach (preg_split('/[,\\n]+/', (string)$stored) ?: [] as $value) {
        $value = trim($value);
        if ($value !== '' && !in_array($value, $systemOptions, true)) $systemOptions[] = $value;
    }
}
foreach ($pdo->query("SELECT destinations FROM employees WHERE destinations IS NOT NULL AND destinations<>''")->fetchAll(PDO::FETCH_COLUMN) as $stored) {
    foreach (preg_split('/[,\\n]+/', (string)$stored) ?: [] as $value) {
        $value = trim($value);
        if ($value !== '' && !in_array($value, $destinationOptions, true)) $destinationOptions[] = $value;
    }
}
natcasesort($systemOptions);
natcasesort($destinationOptions);
$systemOptions = array_values($systemOptions);
$destinationOptions = array_values($destinationOptions);

$msg = '';
$kind = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    try {
    if (!$id) {
        roles(['super_admin', 'admin', 'hr', 'approver']);
    }

    $data = [];
    $fields = [
        'emp_code', 'name', 'doj', 'manager_id', 'tl_name', 'designation',
        'department', 'employee_role', 'process_name', 'process_code',
        'system_expertise', 'destinations', 'status', 'billing_type', 'left_date', 'seat_number',
        'floor_id', 'block_id'
    ];

    foreach ($fields as $field) {
        $value = trim((string)($_POST[$field] ?? ''));
        if (in_array($field, ['system_expertise', 'destinations'], true)) {
            $items = preg_split('/[,\n]+/', $value) ?: [];
            $items = array_values(array_unique(array_filter(array_map('trim', $items), static fn($v) => $v !== '')));
            $value = implode(', ', $items);
        }
        $data[$field] = $value === '' ? null : $value;
    }

    $shiftStart = trim((string)($_POST['shift_start'] ?? ''));
    $shiftEnd = trim((string)($_POST['shift_end'] ?? ''));
    $data['shift_time'] = ($shiftStart !== '' && $shiftEnd !== '')
        ? date('h:i A', strtotime($shiftStart)) . ' - ' . date('h:i A', strtotime($shiftEnd))
        : null;

    $mode = (string)($_POST['working_mode'] ?? '5');
    $postedDays = $_POST['working_day_list'] ?? [];

    if ($mode === '5') {
        $workingDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
    } elseif ($mode === '6' && is_array($postedDays)) {
        $workingDays = array_values(array_intersect($days, $postedDays));
        if (count($workingDays) !== 6) {
            $workingDays = [];
        }
    } else {
        $workingDays = [];
    }

    $weekOffs = array_values(array_diff($days, $workingDays));
    $data['working_days'] = $workingDays ? implode(', ', $workingDays) : null;
    $data['week_offs'] = $weekOffs ? implode(', ', $weekOffs) : null;


    if (in_array(current_user()['role'], ['manager','training_manager'], true)) {
        if (!$id) {
            http_response_code(403);
            exit('Managers cannot create new employees.');
        }
        foreach ([
            // Managers can edit operational profile fields for their own team, including
            // role, status, billing, department/designation, expertise, destinations,
            // and seat/shift details. Identity, ownership and process allocation stay locked.
            'emp_code', 'name', 'doj', 'manager_id',
            'process_name', 'process_code'
        ] as $locked) {
            $data[$locked] = $row[$locked] ?? null;
        }
    }

    $actorRole = (string)(current_user()['role'] ?? '');
    if ($actorRole === 'manager') {
        // Bench is not a selectable status. Existing Bench records can be changed to Working or Resigned.
        if (!in_array((string)($data['status'] ?? ''), ['Working', 'Resigned', 'Notice Period'], true)) {
            throw new RuntimeException('Managers can select only Working, Resigned or Notice Period. HR manages leave and final exit statuses.');
        }
    } elseif ($actorRole === 'training_manager') {
        if (!in_array((string)($data['status'] ?? ''), ['Working', 'Resigned', 'Training', 'Notice Period'], true)) {
            throw new RuntimeException('Training Managers can select Working, Resigned, Training or Notice Period.');
        }
    } elseif (!in_array((string)($data['status'] ?? ''), ['Working', 'Bench', 'Training', 'Resigned', 'Notice Period'], true)) {
        throw new RuntimeException('Please use HR Exit & Leave Management to update Long Leave, Absconding or final exit statuses.');
    }

    // Any resignation or HR-managed leave/exit state is excluded from active resource counts.
    $data['exit_case'] = in_array((string)($data['status'] ?? ''), ['Resigned', 'Long Leave', 'Left', 'Absconding', 'Asked to Leave', 'Terminated'], true)
        ? 'Non-active' : 'Active';

    $required = [
        'emp_code' => 'EMP Code',
        'name' => 'Employee Name',
        'doj' => 'Date of Joining',
        'manager_id' => 'Manager',
        'designation' => 'Designation',
        'department' => 'Department',
        'employee_role' => 'Role',
        'process_name' => 'Process Name',
        'process_code' => 'Process Code',
        'status' => 'Employee Status',
        // 'seat_number' => 'Seat Number',
        'floor_id' => 'Floor',
        'block_id' => 'Block',
        'shift_time' => 'Shift Time',
        'working_days' => 'Working Days'
    ];

    // Designations are managed centrally from Master Management.
    // Employee form can select an active designation but cannot create master values.
    if (!empty($data['designation'])) {
        $validDesignation = $pdo->prepare("SELECT 1 FROM designation_master WHERE designation_name=? AND is_active=1 LIMIT 1");
        $validDesignation->execute([$data['designation']]);
        if (!$validDesignation->fetchColumn()) {
            throw new RuntimeException('Please select an active Designation from Master Management.');
        }
    }
    // Department and Employee Role are centrally managed in Master Management.
    foreach ([
        ['table' => 'department_master', 'column' => 'department_name', 'value' => $data['department'], 'label' => 'Department'],
        ['table' => 'employee_role_master', 'column' => 'role_name', 'value' => $data['employee_role'], 'label' => 'Employee Role'],
    ] as $masterCheck) {
        $checkMaster = $pdo->prepare("SELECT 1 FROM {$masterCheck['table']} WHERE {$masterCheck['column']}=? AND is_active=1 LIMIT 1");
        $checkMaster->execute([$masterCheck['value']]);
        if (!$checkMaster->fetchColumn()) {
            throw new RuntimeException('Please select an active ' . $masterCheck['label'] . ' from Master Management.');
        }
    }

    // Save newly selected / added tags into the master lists for future use.
    $saveSystem = $pdo->prepare("INSERT IGNORE INTO system_expertise_master(system_name) VALUES(?)");
    foreach (preg_split('/[,\\n]+/', (string)($data['system_expertise'] ?? '')) ?: [] as $systemName) {
        $systemName = trim($systemName);
        if ($systemName !== '') $saveSystem->execute([$systemName]);
    }
    $saveDestination = $pdo->prepare("INSERT IGNORE INTO managed_destination_master(destination_name) VALUES(?)");
    foreach (preg_split('/[,\\n]+/', (string)($data['destinations'] ?? '')) ?: [] as $destinationName) {
        $destinationName = trim($destinationName);
        if ($destinationName !== '') $saveDestination->execute([$destinationName]);
    }

    foreach ($required as $key => $label) {
        if ($data[$key] === null || $data[$key] === '') {
            throw new RuntimeException($label . ' is mandatory.');
        }
    }

    if (!$shiftStart || !$shiftEnd || strtotime($shiftEnd) <= strtotime($shiftStart)) {
        throw new RuntimeException('Please select a valid Shift Start and Shift End time.');
    }

    $managerId = (int)$data['manager_id'];
    $tlId = (int)($_POST['tl_id'] ?? 0);
    $data['tl_name'] = null;
    $selectedTl = null;

    if ($tlId > 0) {
        $tlQuery = $pdo->prepare("SELECT id,tl_name,manager_id FROM tl_master WHERE id=? AND is_active=1");
        $tlQuery->execute([$tlId]);
        $selectedTl = $tlQuery->fetch(PDO::FETCH_ASSOC);
        if (!$selectedTl || (int)$selectedTl['manager_id'] !== $managerId) {
            throw new RuntimeException('Please select a TL who reports to the selected Manager.');
        }
        $data['tl_name'] = $selectedTl['tl_name'];
    }

    // Billing and employee category rules:
    // Bench and Training are always Non-Billable. Employees under a Training Manager
    // remain Non-Billable, even when their operational status is Working.
    $managerRoleQuery = $pdo->prepare("SELECT role FROM users WHERE id=? AND is_active=1 LIMIT 1");
    $managerRoleQuery->execute([$managerId]);
    $selectedManagerRole = (string)$managerRoleQuery->fetchColumn();
    if (!in_array($selectedManagerRole, ['manager', 'training_manager'], true)) {
        throw new RuntimeException('Please select a valid active Manager / Training Manager.');
    }

    if ($selectedManagerRole === 'training_manager') {
        if (!in_array((string)($data['status'] ?? ''), ['Working', 'Resigned', 'Training', 'Notice Period'], true)) {
            throw new RuntimeException('Employees assigned to a Training Manager must be Working, Resigned, Training or Notice Period.');
        }
        $data['billing_type'] = 'Non-Billable';
    } elseif (($data['status'] ?? '') === 'Training') {
        throw new RuntimeException('Training status can only be assigned under a Training Manager.');
    } elseif (in_array(($data['status'] ?? ''), ['Bench'], true)) {
        $data['billing_type'] = 'Non-Billable';
    } elseif (($data['status'] ?? '') === 'Working') {
        $selectedBillingType = in_array(($data['billing_type'] ?? ''), ['Billable','Non-Billable','Management Resource'], true)
            ? $data['billing_type'] : 'Billable';
        $isManagementRole = in_array(strtolower(trim((string)($data['employee_role'] ?? ''))), ['mr','management resource'], true);
        $data['billing_type'] = ($isManagementRole && $selectedBillingType !== 'Non-Billable')
            ? 'Management Resource'
            : $selectedBillingType;
    } else {
        $data['billing_type'] = 'Non-Billable';
    }

    if (($data['status'] ?? '') === 'Left') {
        if (empty($data['left_date'])) {
            throw new RuntimeException('Please select Left Date for an employee marked Left.');
        }
    } else {
        $data['left_date'] = null;
    }

    if ($mode === '6' && count($workingDays) !== 6) {
        throw new RuntimeException('For a 6-day week, select exactly six working days.');
    }

    // Process Master is global. The same Process can be used by multiple TLs
    // (and therefore multiple Managers); only the TL + Process mapping is unique.
    $processCheck = $pdo->prepare("
        SELECT id,process_name,process_code
        FROM process_master
        WHERE LOWER(TRIM(process_name))=LOWER(TRIM(?))
          AND LOWER(TRIM(process_code))=LOWER(TRIM(?))
          AND is_active=1
        ORDER BY id
        LIMIT 1
    ");
    $processCheck->execute([$data['process_name'], $data['process_code']]);
    $validProcess = $processCheck->fetch(PDO::FETCH_ASSOC);

    if (!$validProcess) {
        throw new RuntimeException('Please select a valid active Process from Process Master.');
    }

    // Master Management owns TL + Process assignments; employee save must not create them.
    if ($tlId > 0) {
        $mappingCheck = $pdo->prepare("SELECT 1 FROM tl_process_mapping WHERE tl_id=? AND process_id=? LIMIT 1");
        $mappingCheck->execute([$tlId, (int)$validProcess['id']]);
        if (!$mappingCheck->fetchColumn()) {
            throw new RuntimeException('This Process is not assigned to the selected TL. Add the TL + Process link in Master Management first.');
        }
    }

    $data['process_name'] = $validProcess['process_name'];
    $data['process_code'] = $validProcess['process_code'];

    if (in_array(current_user()['role'], ['manager','training_manager'], true)) {
        $data['manager_id'] = $row['manager_id'];
        $data['tl_name'] = $row['tl_name'];
        $data['process_name'] = $row['process_name'];
        $data['process_code'] = $row['process_code'];
    }

    if ($id) {
        $old = $row;
        $set = implode(',', array_map(static fn($field) => "$field=?", array_keys($data)));
        $values = array_values($data);
        $values[] = $id;
        $pdo->prepare("UPDATE employees SET $set WHERE id=?")->execute($values);
        audit($pdo, current_user()['id'], 'employee_profile_updated', $id, $old, $data);
        if (($old['status'] ?? '') !== 'Resigned' && ($data['status'] ?? '') === 'Resigned') {
            $exitLog = $pdo->prepare("INSERT INTO employee_exit_history (employee_id, old_status, new_status, reason, notes, changed_by) VALUES (?, ?, 'Resigned', NULL, NULL, ?)");
            $exitLog->execute([$id, (string)($old['status'] ?? ''), (int)current_user()['id']]);
        }
    } else {
        $data['created_by'] = current_user()['id'];
        $columns = array_keys($data);
        $pdo->prepare(
            "INSERT INTO employees(" . implode(',', $columns) . ")
             VALUES(" . implode(',', array_fill(0, count($columns), '?')) . ")"
        )->execute(array_values($data));
        $id = (int)$pdo->lastInsertId();
        audit($pdo, current_user()['id'], 'employee_created', $id, null, $data);
    }

    redirect($returnTo);
    } catch (Throwable $e) {
        if ($e instanceof RuntimeException) {
            $msg = $e->getMessage();
        } else {
            $msg = 'Unable to save employee. Please verify the form and database setup. ' . $e->getMessage();
        }
        $kind = 'danger';
    }
}

$selectedManagerId = (int)($row['manager_id'] ?? 0);
$selectedTlId = 0;
foreach ($tls as $tl) {
    if ((int)$tl['manager_id'] === $selectedManagerId && $tl['tl_name'] === ($row['tl_name'] ?? '')) {
        $selectedTlId = (int)$tl['id'];
        break;
    }
}

$savedShiftStart = '';
$savedShiftEnd = '';
if (!empty($row['shift_time']) && strpos((string)$row['shift_time'], ' - ') !== false) {
    [$savedStartText, $savedEndText] = explode(' - ', (string)$row['shift_time'], 2);
    $savedShiftStart = date('H:i', strtotime($savedStartText));
    $savedShiftEnd = date('H:i', strtotime($savedEndText));
}
$shiftPresets = [
    '09:30|18:30' => '09:30 AM - 06:30 PM',
    '10:00|19:00' => '10:00 AM - 07:00 PM',
    '10:30|19:30' => '10:30 AM - 07:30 PM',
    '11:00|20:00' => '11:00 AM - 08:00 PM',
];
$savedShiftKey = $savedShiftStart . '|' . $savedShiftEnd;
$isCustomShift = $savedShiftStart !== '' && !isset($shiftPresets[$savedShiftKey]);
$processHistory = [];
$changeHistory = [];
$overallExperience = '';
$currentProcessMonths = 0;
if ($id) {
    // Employee's complete edit history (actor + before/after values).
    try {
        $h = $pdo->prepare("SELECT l.*,u.name AS actor_name FROM employee_audit_logs l LEFT JOIN users u ON u.id=l.actor_id WHERE l.employee_id=? ORDER BY l.created_at DESC, l.id DESC LIMIT 100");
        $h->execute([$id]);
        $changeHistory = $h->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $changeHistory = []; }

    // Build process tenure from approved movement snapshots. Manager-only transfers
    // do not reset tenure; only a change of process closes the previous period.
    try {
        $mh = $pdo->prepare("SELECT movement_date,old_data,new_data,reason,movement_type FROM employee_movements WHERE employee_id=? ORDER BY movement_date ASC,id ASC");
        $mh->execute([$id]);
        $moves = $mh->fetchAll(PDO::FETCH_ASSOC);
        $current = [
            'process_name' => (string)($row['process_name'] ?? ''),
            'process_code' => (string)($row['process_code'] ?? ''),
            'system_expertise' => (string)($row['system_expertise'] ?? ''),
            'destinations' => (string)($row['destinations'] ?? ''),
            'start' => (string)($row['doj'] ?? date('Y-m-d'))
        ];
        // Replay snapshots in chronological order to produce each completed process stint.
        foreach ($moves as $mv) {
            $oldSnap = json_decode((string)$mv['old_data'], true) ?: [];
            $newSnap = json_decode((string)$mv['new_data'], true) ?: [];
            $oldProcess = (string)($oldSnap['process_name'] ?? '');
            $newProcess = (string)($newSnap['process_name'] ?? '');
            if ($oldProcess !== '' && $newProcess !== '' && $oldProcess !== $newProcess) {
                $start = $current['start'] ?: (string)($row['doj'] ?? $mv['movement_date']);
                $end = (string)$mv['movement_date'];
                if ($end >= $start) {
                    $processHistory[] = [
                        'process_name' => $oldProcess,
                        'process_code' => (string)($oldSnap['process_code'] ?? ''),
                        'systems' => (string)($oldSnap['system_expertise'] ?? ''),
                        'destinations' => (string)($oldSnap['destinations'] ?? ''),
                        'start' => $start, 'end' => $end,
                        'months' => max(0, ((int)date('Y', strtotime($end))-(int)date('Y', strtotime($start)))*12 + (int)date('n', strtotime($end))-(int)date('n', strtotime($start)))
                    ];
                }
                $current = [
                    'process_name' => $newProcess,
                    'process_code' => (string)($newSnap['process_code'] ?? ''),
                    'system_expertise' => (string)($newSnap['system_expertise'] ?? ''),
                    'destinations' => (string)($newSnap['destinations'] ?? ''),
                    'start' => $end
                ];
            }
        }
        $nowDate = date('Y-m-d');
        if (!empty($row['process_name'])) {
            $start = $current['start'] ?: (string)($row['doj'] ?? $nowDate);
            $months = max(0, ((int)date('Y')-(int)date('Y', strtotime($start)))*12 + (int)date('n')-(int)date('n', strtotime($start)));
            $currentProcessMonths = $months;
            $processHistory[] = [
                'process_name' => (string)$row['process_name'],
                'process_code' => (string)($row['process_code'] ?? ''),
                'systems' => (string)($row['system_expertise'] ?? ''),
                'destinations' => (string)($row['destinations'] ?? ''),
                'start' => $start, 'end' => null, 'months' => $months
            ];
        }
    } catch (Throwable $e) { $processHistory = []; }

    if (!empty($row['doj'])) {
        $from = new DateTime((string)$row['doj']);
        $to = new DateTime('today');
        $diff = $from->diff($to);
        $overallExperience = $diff->y . ' year(s), ' . $diff->m . ' month(s)';
    }
}

$displayBillingType = (string)($row['billing_type'] ?? 'Billable');
$displayManagerRole = '';
if (!empty($row['manager_id'])) {
    $displayManagerRoleStmt = $pdo->prepare("SELECT role FROM users WHERE id=? LIMIT 1");
    $displayManagerRoleStmt->execute([(int)$row['manager_id']]);
    $displayManagerRole = (string)($displayManagerRoleStmt->fetchColumn() ?: '');
}
$displayStatus = (string)($row['status'] ?? '');
$displayActive = !in_array($displayStatus, ['Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated'], true)
    && (
        (string)($row['exit_case'] ?? 'Active') === 'Active'
        || ($displayStatus === 'Training' && (string)($row['account_status'] ?? 'Working') === 'Working')
    )
    && (string)($row['account_status'] ?? 'Working') !== 'Left';
if ($displayActive) {
    if ($displayManagerRole === 'training_manager' || in_array($displayStatus, ['Bench','Training'], true) || $displayBillingType === 'Non-Billable') {
        $displayBillingType = 'Non-Billable';
    } elseif (
        $displayManagerRole !== 'training_manager'
        && ($displayBillingType === 'Management Resource'
            || in_array(strtolower(trim((string)($row['employee_role'] ?? ''))), ['mr','management resource'], true))
    ) {
        $displayBillingType = 'Management Resource';
    } elseif ($displayStatus === 'Working' && $displayBillingType === 'Billable') {
        $displayBillingType = 'Billable';
    }
}

$layoutTitle = $id ? 'Edit Employee' : 'Add New Employee';
layout_header($layoutTitle);
?>
<?php if ($msg !== ''): ?>
    <div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div>
<?php endif; ?>
<div class="content-card">
    <form method="post" class="row g-3 employee-form" autocomplete="off" id="employeeForm">
        <?= csrf_field() ?>
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

        <div class="col-12"><h5 class="section-heading">Basic Information</h5></div>

        <div class="col-md-4">
            <label class="form-label required">EMP Code</label>
            <input class="form-control" name="emp_code" value="<?= e($row['emp_code'] ?? '') ?>" required <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'readonly' : '' ?>>
        </div>
        <div class="col-md-8">
            <label class="form-label required">Employee Name</label>
            <input class="form-control" name="name" value="<?= e($row['name'] ?? '') ?>" required <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'readonly' : '' ?>>
        </div>
        <div class="col-md-4">
            <label class="form-label required">Date of Joining</label>
            <input class="form-control" type="date" name="doj" value="<?= e($row['doj'] ?? '') ?>" required <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'readonly' : '' ?>>
        </div>
        <div class="col-md-4">
            <label class="form-label required">Manager</label>
            <select class="form-select" name="manager_id" id="managerSelect" required <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'disabled' : '' ?>>
                <option value="">Select Manager</option>
                <?php foreach ($managers as $m): ?>
                    <option value="<?= (int)$m['id'] ?>" data-role="<?= e($m['role']) ?>" <?= $selectedManagerId === (int)$m['id'] ? 'selected' : '' ?>>
                        <?= e($m['name']) ?><?= ($m['role'] ?? '') === 'training_manager' ? ' (Training Manager)' : ' (Manager)' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (in_array(current_user()['role'], ['manager','training_manager'], true)): ?>
                <input type="hidden" name="manager_id" value="<?= $selectedManagerId ?>">
            <?php endif; ?>
        </div>
        <div class="col-md-4">
            <label class="form-label">TL Name <small class="text-muted">(Optional for direct Manager reporting)</small></label>
            <select class="form-select" name="tl_id" id="tlSelect" <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'disabled' : '' ?>>
                <option value="">Select TL</option>
            </select>
            <?php if (in_array(current_user()['role'], ['manager','training_manager'], true)): ?>
                <input type="hidden" name="tl_id" value="<?= $selectedTlId ?>">
            <?php endif; ?>
        </div>

        <div class="col-12"><h5 class="section-heading mt-2">Work Allocation</h5></div>

        <div class="col-md-4">
            <label class="form-label required">Designation</label>
            <div class="multi-master">
                <button type="button" class="form-control multi-master-toggle" id="designationToggle">Select Designation</button>
                <div class="multi-master-panel" id="designationPanel" hidden>
                    <input type="search" class="form-control form-control-sm mb-2" id="designationSearch" placeholder="Search designation...">
                    <div id="designationOptions"></div>
                </div>
            </div>
            <input type="hidden" name="designation" id="designationValue" value="<?= e($row['designation'] ?? '') ?>" required>
        </div>
        <div class="col-md-4">
            <label class="form-label required">Department</label>
            <div class="multi-master">
                <button type="button" class="form-control multi-master-toggle" id="departmentToggle">Select Department</button>
                <div class="multi-master-panel" id="departmentPanel" hidden>
                    <input type="search" class="form-control form-control-sm mb-2" id="departmentSearch" placeholder="Search department...">
                    <div id="departmentOptions"></div>
                </div>
            </div>
            <input type="hidden" name="department" id="departmentValue" value="<?= e($row['department'] ?? '') ?>" required>
        </div>
        <div class="col-md-4">
            <label class="form-label required">Employee Role</label>
            <div class="multi-master">
                <button type="button" class="form-control multi-master-toggle" id="employeeRoleToggle">Select Employee Role</button>
                <div class="multi-master-panel" id="employeeRolePanel" hidden>
                    <input type="search" class="form-control form-control-sm mb-2" id="employeeRoleSearch" placeholder="Search employee role...">
                    <div id="employeeRoleOptions"></div>
                </div>
            </div>
            <input type="hidden" name="employee_role" id="employeeRoleValue" value="<?= e($row['employee_role'] ?? '') ?>" required>
        </div>

        <div class="col-md-6">
            <label class="form-label required">Process Name</label>
            <select class="form-select" name="process_name" id="processSelect" required <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'disabled' : '' ?>>
                <option value="">Select Process</option>
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label required">Process Code</label>
            <input class="form-control" name="process_code" id="processCode" <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'disabled' : '' ?>
                   value="<?= e($row['process_code'] ?? '') ?>" readonly required>
        </div>
        <div class="col-md-6">
            <label class="form-label">System Expertise <span class="text-muted">(Optional · Multiple tags)</span></label>
            <div class="multi-master" data-master="systems">
                <button type="button" class="form-control multi-master-toggle" id="systemExpertiseToggle">Select System Expertise</button>
                <div class="multi-master-panel" id="systemExpertisePanel" hidden>
                    <input type="search" class="form-control form-control-sm mb-2" id="systemExpertiseSearch" placeholder="Search systems...">
                    <label class="multi-master-option"><input type="checkbox" id="systemExpertiseSelectAll"> <strong>(Select All)</strong></label>
                    <div id="systemExpertiseOptions"></div>
                    <div class="multi-master-add">
                        <input type="text" class="form-control form-control-sm" id="systemExpertiseNew" placeholder="Add new system name">
                        <button type="button" class="btn btn-sm btn-outline-primary" id="systemExpertiseAdd">+ Add</button>
                    </div>
                </div>
            </div>
            <input type="hidden" name="system_expertise" id="systemExpertiseValue" value="<?= e($row['system_expertise'] ?? '') ?>">
            <small class="text-muted">Select multiple systems or use + Add to create a new option.</small>
        </div>
        <div class="col-md-6">
            <label class="form-label">Destinations Managed <span class="text-muted">(Optional · Multiple tags)</span></label>
            <div class="multi-master" data-master="destinations">
                <button type="button" class="form-control multi-master-toggle" id="destinationsToggle">Select Destinations</button>
                <div class="multi-master-panel" id="destinationsPanel" hidden>
                    <input type="search" class="form-control form-control-sm mb-2" id="destinationsSearch" placeholder="Search destinations...">
                    <label class="multi-master-option"><input type="checkbox" id="destinationsSelectAll"> <strong>(Select All)</strong></label>
                    <div id="destinationsOptions"></div>
                    <div class="multi-master-add">
                        <input type="text" class="form-control form-control-sm" id="destinationsNew" placeholder="Add new destination name">
                        <button type="button" class="btn btn-sm btn-outline-primary" id="destinationsAdd">+ Add</button>
                    </div>
                </div>
            </div>
            <input type="hidden" name="destinations" id="destinationsValue" value="<?= e($row['destinations'] ?? '') ?>">
            <small class="text-muted">Select multiple destinations or use + Add to create a new option.</small>
        </div>

        <div class="col-12"><h5 class="section-heading mt-2">Seat & Shift Details</h5></div>

        <div class="col-md-4">
            <label class="form-label required">Floor</label>
            <select class="form-select" name="floor_id" id="floorSelect" required>
                <option value="">Select Floor</option>
                <?php foreach ($floors as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" <?= (int)($row['floor_id'] ?? 0) === (int)$f['id'] ? 'selected' : '' ?>>
                        <?= e($f['floor_code']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label required">Block</label>
            <select class="form-select" name="block_id" id="blockSelect" required>
                <option value="">Select Block</option>
                <?php foreach ($blocks as $b): ?>
                    <option value="<?= (int)$b['id'] ?>" data-floor="<?= (int)$b['floor_id'] ?>"
                        <?= (int)($row['block_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>>
                        <?= e($b['block_code']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label">Seat Number <span class="text-muted">(Optional)</span></label>
            <input class="form-control" name="seat_number" value="<?= e($row['seat_number'] ?? '') ?>">
        </div>

        <div class="col-md-4">
            <label class="form-label required">Shift Time</label>
            <select class="form-select" id="shiftPreset" required>
                <option value="">Select Shift</option>
                <?php foreach ($shiftPresets as $key => $label): ?>
                    <option value="<?= e($key) ?>" <?= $savedShiftKey === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
                <option value="custom" <?= $isCustomShift ? 'selected' : '' ?>>Custom Shift</option>
            </select>
        </div>
        <div class="col-md-4" id="customShiftStartWrap" style="<?= $isCustomShift ? '' : 'display:none;' ?>">
            <label class="form-label required">Custom Shift Start</label>
            <input class="form-control" type="time" name="shift_start" id="shiftStart" value="<?= e($savedShiftStart) ?>">
        </div>
        <div class="col-md-4" id="customShiftEndWrap" style="<?= $isCustomShift ? '' : 'display:none;' ?>">
            <label class="form-label required">Custom Shift End</label>
            <input class="form-control" type="time" name="shift_end" id="shiftEnd" value="<?= e($savedShiftEnd) ?>">
        </div>
        <input type="hidden" id="shiftStartPresetValue" value="<?= e($savedShiftStart ?: '09:30') ?>">
        <input type="hidden" id="shiftEndPresetValue" value="<?= e($savedShiftEnd ?: '18:30') ?>">
        <div class="col-md-4"><small class="text-muted">Choose a standard shift or select Custom Shift to enter a different timing. The selected time is saved to the employee record.</small></div>

        <div class="col-md-4">
            <label class="form-label required">Working Days</label>
            <select class="form-select" name="working_mode" id="workingMode" required>
                <option value="5" <?= $workingMode === '5' ? 'selected' : '' ?>>5 Days (Monday–Friday)</option>
                <option value="6" <?= $workingMode === '6' ? 'selected' : '' ?>>6 Days (Select working days)</option>
            </select>
        </div>
        <div class="col-md-8" id="sixDayOptions" style="<?= $workingMode === '6' ? '' : 'display:none;' ?>">
            <label class="form-label required d-block">Select exactly 6 working days</label>
            <div class="d-flex flex-wrap gap-3">
                <?php foreach ($days as $day): ?>
                    <label class="form-check-label">
                        <input class="form-check-input working-day-check" type="checkbox" name="working_day_list[]"
                               value="<?= e($day) ?>" <?= in_array($day, $selectedWorkingDays, true) ? 'checked' : '' ?>>
                        <?= e(substr($day, 0, 3)) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <small class="text-muted" id="workingDayHint">Select six days. The remaining day will be set as Week Off.</small>
        </div>
        <div class="col-md-4">
            <label class="form-label">Week Offs (Automatic)</label>
            <input class="form-control" id="weekOffPreview" value="<?= e($row['week_offs'] ?? 'Saturday, Sunday') ?>" readonly>
        </div>

        <div class="col-md-4">
            <label class="form-label required">Employee Status</label>
            <select class="form-select" name="status" id="employeeStatus" required>
                <?php if (($row['status'] ?? '') === 'Bench' && $currentRole === 'manager'): ?>
                    <option value="" selected disabled>Current status: Bench — select Working or Resigned</option>
                <?php else: ?>
                    <option value="">Select Employee Status</option>
                <?php endif; ?>
                <?php foreach ($statuses as $v): ?>
                    <option value="<?= e($v) ?>" <?= ($row['status'] ?? '') === $v ? 'selected' : '' ?>><?= e($v) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4" id="billingTypeWrap">
            <label class="form-label">Billing Type</label>
            <select class="form-select" name="billing_type" id="billingType" <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'disabled' : '' ?>>
                <option value="Billable" <?= $displayBillingType === 'Billable' ? 'selected' : '' ?>>Billable</option>
                <option value="Non-Billable" <?= $displayBillingType === 'Non-Billable' ? 'selected' : '' ?>>Non-Billable</option>
                <option value="Management Resource" <?= $displayBillingType === 'Management Resource' ? 'selected' : '' ?>>Management Resource</option>
            </select>
            <!-- <small class="text-muted">Manual Update</small> -->
        </div>
        <div class="col-md-4" id="leftDateWrap" style="<?= ($row['status'] ?? '') === 'Left' ? '' : 'display:none;' ?>">
            <label class="form-label required">Left Date</label>
            <input class="form-control" type="date" name="left_date" id="leftDate" <?= in_array(current_user()['role'], ['manager','training_manager'], true) ? 'disabled' : '' ?> value="<?= e($row['left_date'] ?? '') ?>">
        </div>
        <div class="col-md-4">
            <label class="form-label">Account Status (Automatic)</label>
            <input class="form-control" id="exitCasePreview"
                   value="<?= e($row['exit_case'] ?? 'Active') ?>" readonly>
            <input type="hidden" name="exit_case" id="exitCase" value="<?= e($row['exit_case'] ?? 'Active') ?>">
        </div>

        <div class="col-12 d-flex gap-2 pt-2">
            <button class="btn btn-primary px-4" type="submit">Save Employee</button>
            <a class="btn btn-light" href="<?= e($returnTo) ?>">Cancel</a>
        </div>
    </form>
</div>

<?php if ($id): ?>
<div class="content-card mt-3">
    <h5 class="section-heading">Employee Experience</h5>
    <div class="row g-3 mb-3">
        <div class="col-md-4"><div class="border rounded p-3"><small class="text-muted">Company Experience (from DOJ)</small><div class="fw-bold fs-5"><?= e($overallExperience ?: 'Not available') ?></div></div></div>
        <div class="col-md-4"><div class="border rounded p-3"><small class="text-muted">Current Process</small><div class="fw-bold fs-5"><?= e($row['process_name'] ?? '-') ?></div><small><?= (int)$currentProcessMonths ?> month(s) in this process</small></div></div>
        <div class="col-md-4"><div class="border rounded p-3"><small class="text-muted">Date of Joining</small><div class="fw-bold fs-5"><?= e($row['doj'] ?? '-') ?></div></div></div>
    </div>
    <h6 class="mt-3">Process History & Previous Experience</h6>
    <?php if (!$processHistory): ?>
        <p class="text-muted mb-0">No approved process movement history is available yet. Current process tenure is calculated from DOJ until the first recorded process change.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm table-bordered align-middle">
            <thead><tr><th>Process</th><th>Process Code</th><th>From</th><th>To</th><th>Duration</th><th>Systems Used</th><th>Destinations</th></tr></thead>
            <tbody>
            <?php foreach (array_reverse($processHistory) as $ph): ?>
                <tr>
                    <td><?= e($ph['process_name']) ?></td><td><?= e($ph['process_code']) ?></td>
                    <td><?= e($ph['start']) ?></td><td><?= e($ph['end'] ?: 'Present') ?></td>
                    <td><?= (int)$ph['months'] ?> month(s)</td>
                    <td><?= e($ph['systems'] ?: '-') ?></td><td><?= e($ph['destinations'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>

<div class="content-card mt-3">
    <h5 class="section-heading">Profile Change History</h5>
    <p class="text-muted small">Every saved employee profile update is recorded with the user, date/time, and changed values.</p>
    <?php if (!$changeHistory): ?>
        <p class="text-muted mb-0">No change history available.</p>
    <?php else: ?>
        <?php
        $auditLabels = [
            'emp_code' => 'Employee Code', 'name' => 'Employee Name', 'doj' => 'Date of Joining',
            'manager_id' => 'Manager', 'tl_name' => 'Team Leader', 'designation' => 'Designation',
            'department' => 'Department', 'employee_role' => 'Employee Role', 'process_name' => 'Process',
            'process_code' => 'Process Code', 'system_expertise' => 'Systems Known', 'destinations' => 'Destinations Managed',
            'status' => 'Employee Status', 'billing_type' => 'Billing Type', 'left_date' => 'Left Date', 'seat_number' => 'Seat Number', 'floor_id' => 'Floor',
            'block_id' => 'Block', 'shift_time' => 'Shift Timing', 'working_days' => 'Working Days',
            'week_offs' => 'Week Offs', 'exit_case' => 'Account Status', 'last_movement_date' => 'Last Movement Date',
            'updated_at' => 'Last Updated', 'created_by' => 'Created By'
        ];
        $actionLabels = [
            'employee_created' => 'Employee Created',
            'employee_profile_updated' => 'Profile Updated',
            'cross_manager_transfer_approved' => 'Manager / Process Transfer Approved',
            'employee_movement_approved' => 'Employee Movement Approved',
            'employee_movement_rejected' => 'Employee Movement Rejected'
        ];
        $managerNames = [];
        foreach ($pdo->query("SELECT id,name FROM users")->fetchAll(PDO::FETCH_ASSOC) as $u) $managerNames[(string)$u['id']] = $u['name'];
        $floorNames = [];
        try { foreach ($pdo->query("SELECT id,floor_code FROM floor_master")->fetchAll(PDO::FETCH_ASSOC) as $v) $floorNames[(string)$v['id']] = $v['floor_code']; } catch (Throwable $e) {}
        $blockNames = [];
        try { foreach ($pdo->query("SELECT id,block_code FROM floor_blocks")->fetchAll(PDO::FETCH_ASSOC) as $v) $blockNames[(string)$v['id']] = $v['block_code']; } catch (Throwable $e) {}
        $displayAuditValue = static function ($key, $value) use ($managerNames, $floorNames, $blockNames) {
            if ($value === null || $value === '') return '—';
            if (!is_scalar($value)) return '—';
            $value = (string)$value;
            if ($key === 'manager_id') return $managerNames[$value] ?? ('Unknown manager');
            if ($key === 'floor_id') return $floorNames[$value] ?? '—';
            if ($key === 'block_id') return $blockNames[$value] ?? '—';
            if ($key === 'created_by') return $managerNames[$value] ?? '—';
            return $value;
        };
        ?>
        <div class="profile-history-accordion">
            <?php foreach ($changeHistory as $log):
                $oldValues = json_decode((string)($log['old_data'] ?? ''), true) ?: [];
                $newValues = json_decode((string)($log['new_data'] ?? ''), true) ?: [];
                $changes = [];
                foreach ($newValues as $key => $newValue) {
                    if (in_array($key, ['id', 'updated_at'], true)) continue;
                    $oldValue = $oldValues[$key] ?? null;
                    if ((string)$oldValue !== (string)$newValue) $changes[] = [
                        'label' => $auditLabels[$key] ?? ucwords(str_replace('_', ' ', $key)),
                        'old' => $displayAuditValue($key, $oldValue),
                        'new' => $displayAuditValue($key, $newValue)
                    ];
                }
                $action = (string)($log['action'] ?? 'Profile Activity');
                $actionText = $actionLabels[$action] ?? ucwords(str_replace('_', ' ', $action));
                if (!$changes && $action === 'employee_created') {
                    foreach ($newValues as $key => $value) {
                        if (in_array($key, ['id', 'created_by', 'updated_at'], true) || $value === null || $value === '') continue;
                        $changes[] = ['label' => $auditLabels[$key] ?? ucwords(str_replace('_', ' ', $key)), 'old' => '—', 'new' => $displayAuditValue($key, $value)];
                    }
                }
                $historyDate = date('d M Y, h:i A', strtotime((string)$log['created_at']));
            ?>
                <details class="profile-history-item">
                    <summary>
                        <span class="history-date"><?= e($historyDate) ?></span>
                        <span class="history-actor"><strong><?= e($log['actor_name'] ?? 'System') ?></strong></span>
                        <span class="history-activity"><?= e($actionText) ?></span>
                        <span class="history-count"><?= count($changes) ?> change<?= count($changes) === 1 ? '' : 's' ?></span>
                        <span class="history-toggle">View details</span>
                    </summary>
                    <div class="history-details">
                        <?php if ($changes): ?>
                            <div class="table-responsive"><table class="table table-sm table-bordered align-middle profile-history-table mb-0">
                                <thead><tr><th>Field</th><th>Previous Details</th><th>Updated Details</th></tr></thead>
                                <tbody>
                                <?php foreach ($changes as $change): ?>
                                    <tr>
                                        <td><strong><?= e($change['label']) ?></strong></td>
                                        <td><?= e($change['old']) ?></td>
                                        <td><?= e($change['new']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                        <?php else: ?>
                            <p class="text-muted small mb-0">No field-level changes recorded.</p>
                        <?php endif; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<style>
.profile-history-table th{white-space:nowrap;background:#f7f5f8;font-size:12px;text-transform:uppercase;color:#596579}.profile-history-table td{vertical-align:top;font-size:13px}.profile-history-table{min-width:850px}
.profile-history-accordion{display:flex;flex-direction:column;gap:10px}
.profile-history-item{border:1px solid #e4e7ec;border-radius:9px;background:#fff;overflow:hidden}
.profile-history-item>summary{display:flex;align-items:center;gap:16px;flex-wrap:wrap;list-style:none;cursor:pointer;padding:14px 16px;font-size:13px}
.profile-history-item>summary::-webkit-details-marker{display:none}
.profile-history-item>summary:after{content:'+';margin-left:auto;font-size:20px;font-weight:600;color:#526078}
.profile-history-item[open]>summary:after{content:'−'}
.history-date{min-width:155px;color:#596579}.history-actor{min-width:130px}.history-activity{font-weight:600;flex:1}.history-count{color:#596579;background:#f2f4f7;border-radius:20px;padding:4px 9px;font-size:11px}.history-toggle{color:#315b9a;font-size:12px}
.history-details{padding:0 14px 14px}
@media(max-width:700px){.profile-history-item>summary{gap:8px}.history-date,.history-actor{min-width:calc(50% - 8px)}.history-activity{flex-basis:100%}}
.multi-master{position:relative}
.multi-master-choice{display:block;padding:6px 4px;font-size:14px;cursor:pointer}
.multi-master-choice input{margin-right:7px}
.multi-master{position:relative}
.multi-master-toggle{text-align:left;background:#fff;min-height:42px}
.multi-master-toggle:after{content:"▾";float:right;color:#667085}
.multi-master-panel{position:absolute;z-index:1050;top:calc(100% + 4px);left:0;right:0;background:#fff;border:1px solid #d0d5dd;border-radius:8px;padding:10px;box-shadow:0 8px 24px rgba(16,24,40,.14);max-height:300px;overflow:auto}
.multi-master-option{display:block;padding:5px 3px;font-size:14px;cursor:pointer}
.multi-master-option input{margin-right:7px}
.multi-master-add{display:flex;gap:7px;border-top:1px solid #eaecf0;padding-top:9px;margin-top:8px}
.multi-master-add input{min-width:0}
.multi-master-empty{font-size:13px;color:#667085;padding:7px 3px}
/* Red asterisk for every field marked mandatory in the employee form. */
.form-label.required::after{
    content:" *";
    color:#dc3545;
    font-weight:700;
}
</style>
<script>
(function () {
    function setupMasterDropdown(config) {
        const panel = document.getElementById(config.panel);
        const toggle = document.getElementById(config.toggle);
        const search = document.getElementById(config.search);
        const optionsWrap = document.getElementById(config.options);
        const hidden = document.getElementById(config.hidden);
        const selectAll = document.getElementById(config.selectAll);
        const newInput = document.getElementById(config.newInput);
        const addButton = document.getElementById(config.addButton);
        if (!panel || !toggle || !search || !optionsWrap || !hidden) return;

        let options = [...new Set(config.optionsList || [])].sort((a,b)=>a.localeCompare(b));
        let selected = (hidden.value || '').split(',').map(v=>v.trim()).filter(Boolean);

        const sync = () => {
            hidden.value = selected.join(', ');
            toggle.textContent = selected.length ? selected.join(', ') : config.placeholder;
            toggle.title = toggle.textContent;
            selectAll.checked = options.length > 0 && options.every(v => selected.includes(v));
        };

        const render = () => {
            const term = search.value.trim().toLowerCase();
            optionsWrap.innerHTML = '';
            const filtered = options.filter(v => v.toLowerCase().includes(term));
            if (!filtered.length) {
                const empty = document.createElement('div');
                empty.className = 'multi-master-empty';
                empty.textContent = 'No matching option. Use + Add to create it.';
                optionsWrap.appendChild(empty);
            }
            filtered.forEach(value => {
                const label = document.createElement('label');
                label.className = 'multi-master-option';
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.checked = selected.includes(value);
                checkbox.addEventListener('change', () => {
                    if (checkbox.checked) {
                        if (!selected.includes(value)) selected.push(value);
                    } else {
                        selected = selected.filter(v => v !== value);
                    }
                    sync();
                });
                label.append(checkbox, document.createTextNode(value));
                optionsWrap.appendChild(label);
            });
            sync();
        };

        const addNew = () => {
            const value = newInput.value.trim().replace(/[,\\n]+/g, ' ');
            if (!value) return;
            const existing = options.find(v => v.toLowerCase() === value.toLowerCase());
            const finalValue = existing || value;
            if (!existing) options.push(finalValue);
            if (!selected.includes(finalValue)) selected.push(finalValue);
            newInput.value = '';
            search.value = '';
            render();
        };

        toggle.addEventListener('click', () => {
            panel.hidden = !panel.hidden;
            if (!panel.hidden) search.focus();
        });
        search.addEventListener('input', render);
        selectAll.addEventListener('change', () => {
            const term = search.value.trim().toLowerCase();
            const visible = options.filter(v => v.toLowerCase().includes(term));
            if (selectAll.checked) {
                visible.forEach(v => { if (!selected.includes(v)) selected.push(v); });
            } else {
                selected = selected.filter(v => !visible.includes(v));
            }
            render();
        });
        addButton.addEventListener('click', addNew);
        newInput.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); addNew(); }
        });
        document.addEventListener('click', event => {
            if (!panel.parentElement.contains(event.target)) panel.hidden = true;
        });
        render();
    }

    function setupSingleMasterDropdown(config) {
        const panel=document.getElementById(config.panel);
        const toggle=document.getElementById(config.toggle);
        const search=document.getElementById(config.search);
        const wrap=document.getElementById(config.options);
        const hidden=document.getElementById(config.hidden);
        const newInput=config.newInput ? document.getElementById(config.newInput) : null;
        const addButton=config.addButton ? document.getElementById(config.addButton) : null;
        if (!panel || !toggle || !search || !wrap || !hidden) return;

        let options=[...new Set(config.optionsList || [])].sort((a,b)=>a.localeCompare(b));
        let selected=hidden.value || '';

        const sync=()=>{
            toggle.textContent=selected || config.placeholder;
            toggle.title=toggle.textContent;
            hidden.value=selected;
        };
        const render=()=>{
            const term=search.value.trim().toLowerCase();
            wrap.innerHTML='';
            const visible=options.filter(v=>v.toLowerCase().includes(term));
            if (!visible.length) {
                const empty=document.createElement('div');
                empty.className='multi-master-empty';
                empty.textContent=config.emptyText || 'No matching option found. Please contact an administrator to add it in Master Management.';
                wrap.appendChild(empty);
            }
            visible.forEach(value=>{
                const label=document.createElement('label');
                label.className='multi-master-choice';
                const radio=document.createElement('input');
                radio.type='radio';
                radio.name=config.radioName;
                radio.checked=(selected===value);
                radio.addEventListener('change',()=>{
                    selected=value;
                    sync();
                    panel.hidden=true;
                });
                label.append(radio,document.createTextNode(value));
                wrap.appendChild(label);
            });
            sync();
        };
        const addNew=()=>{
            const value=newInput.value.trim().replace(/[,\\n]+/g,' ');
            if (!value) return;
            const existing=options.find(v=>v.toLowerCase()===value.toLowerCase());
            selected=existing || value;
            if (!existing) options.push(selected);
            newInput.value='';
            search.value='';
            render();
            panel.hidden=true;
        };
        toggle.addEventListener('click',()=>{
            panel.hidden=!panel.hidden;
            if (!panel.hidden) search.focus();
        });
        search.addEventListener('input',render);
        if (addButton && newInput) {
            addButton.addEventListener('click',addNew);
            newInput.addEventListener('keydown',event=>{
                if (event.key==='Enter') { event.preventDefault(); addNew(); }
            });
        }
        document.addEventListener('click',event=>{
            if (!panel.parentElement.contains(event.target)) panel.hidden=true;
        });
        render();
    }

    setupSingleMasterDropdown({
        panel:'departmentPanel',toggle:'departmentToggle',search:'departmentSearch',
        options:'departmentOptions',hidden:'departmentValue',
        radioName:'departmentChoice',
        optionsList:<?= json_encode($departments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
        placeholder:'Select Department'
    });

    setupSingleMasterDropdown({
        panel:'designationPanel',toggle:'designationToggle',search:'designationSearch',
        options:'designationOptions',hidden:'designationValue',
        radioName:'designationChoice',
        optionsList:<?= json_encode($designations, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
        placeholder:'Select Designation',
        emptyText:'No designation found. Ask Admin/HR to add it in Master Management.'
    });
    setupSingleMasterDropdown({
        panel:'employeeRolePanel',toggle:'employeeRoleToggle',search:'employeeRoleSearch',
        options:'employeeRoleOptions',hidden:'employeeRoleValue',
        radioName:'employeeRoleChoice',
        optionsList:<?= json_encode($employeeRoles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
        placeholder:'Select Employee Role'
    });

    setupMasterDropdown({
        panel:'systemExpertisePanel', toggle:'systemExpertiseToggle',
        search:'systemExpertiseSearch', options:'systemExpertiseOptions',
        hidden:'systemExpertiseValue', selectAll:'systemExpertiseSelectAll',
        newInput:'systemExpertiseNew', addButton:'systemExpertiseAdd',
        optionsList:<?= json_encode($systemOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
        placeholder:'Select System Expertise'
    });
    setupMasterDropdown({
        panel:'destinationsPanel', toggle:'destinationsToggle',
        search:'destinationsSearch', options:'destinationsOptions',
        hidden:'destinationsValue', selectAll:'destinationsSelectAll',
        newInput:'destinationsNew', addButton:'destinationsAdd',
        optionsList:<?= json_encode($destinationOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
        placeholder:'Select Destinations'
    });

    const tls = <?= json_encode(array_map(static function ($t) {
        return ['id' => (int)$t['id'], 'name' => $t['tl_name'], 'manager_id' => (int)$t['manager_id']];
    }, $tls), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    const processLinks = <?= json_encode($tlProcessLinks, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const allProcesses = <?= json_encode(array_map(static function ($p) {
        return ['id' => (int)$p['id'], 'name' => $p['process_name'], 'code' => $p['process_code']];
    }, $processes), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    const managerSelect = document.getElementById('managerSelect');
    const tlSelect = document.getElementById('tlSelect');
    const processSelect = document.getElementById('processSelect');
    const processCode = document.getElementById('processCode');
    const savedTlId = <?= (int)$selectedTlId ?>;
    const savedProcessName = <?= json_encode($row['process_name'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    function refreshTls(preferredId = 0) {
        if (!managerSelect || !tlSelect) return;
        const managerId = Number(managerSelect.value || 0);
        tlSelect.innerHTML = '<option value="">Select TL</option>';
        tls.filter(t => t.manager_id === managerId).forEach(t => {
            const option = document.createElement('option');
            option.value = t.id;
            option.textContent = t.name;
            if (Number(preferredId) === t.id) option.selected = true;
            tlSelect.appendChild(option);
        });
        refreshProcesses();
    }

    function refreshProcesses() {
        if (!processSelect) return;
        const tlId = Number(tlSelect?.value || savedTlId || 0);
        // A selected TL can use only explicitly mapped Processes. No TL means
        // a direct report to the Manager, so all active Processes remain selectable.
        const available = tlId ? (processLinks[tlId] || []) : allProcesses;

        const previous = processSelect.value || savedProcessName;
        processSelect.innerHTML = '<option value="">Select Process</option>';
        available.forEach(p => {
            const option = document.createElement('option');
            option.value = p.name;
            option.textContent = p.name;
            option.dataset.code = p.code;
            if (p.name === previous) option.selected = true;
            processSelect.appendChild(option);
        });
        processCode.value = processSelect.selectedOptions[0]?.dataset.code || '';
    }

    managerSelect?.addEventListener('change', () => refreshTls());
    tlSelect?.addEventListener('change', refreshProcesses);
    processSelect?.addEventListener('change', () => {
        processCode.value = processSelect.selectedOptions[0]?.dataset.code || '';
    });

    if (managerSelect) {
        refreshTls(savedTlId);
    } else {
        refreshProcesses();
    }

    const floorSelect = document.getElementById('floorSelect');
    const blockSelect = document.getElementById('blockSelect');
    function filterBlocks() {
        const floorId = floorSelect?.value || '';
        [...(blockSelect?.options || [])].forEach((option, index) => {
            if (index === 0) return;
            option.hidden = !!floorId && option.dataset.floor !== floorId;
            if (option.hidden && option.selected) blockSelect.value = '';
        });
    }
    floorSelect?.addEventListener('change', filterBlocks);
    filterBlocks();

    const workingMode = document.getElementById('workingMode');
    const sixDayOptions = document.getElementById('sixDayOptions');
    const weekOffPreview = document.getElementById('weekOffPreview');
    const checkboxes = [...document.querySelectorAll('.working-day-check')];
    const allDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

    function updateWorkingDays() {
        const sixDay = workingMode.value === '6';
        sixDayOptions.style.display = sixDay ? '' : 'none';
        const selected = sixDay
            ? checkboxes.filter(c => c.checked).map(c => c.value)
            : ['Monday','Tuesday','Wednesday','Thursday','Friday'];
        const offs = allDays.filter(day => !selected.includes(day));
        weekOffPreview.value = offs.join(', ');
    }
    workingMode.addEventListener('change', updateWorkingDays);
    checkboxes.forEach(c => c.addEventListener('change', updateWorkingDays));
    updateWorkingDays();

    const statusSelect = document.getElementById('employeeStatus') || document.querySelector('input[name="status"]');
    const billingType = document.getElementById('billingType');
    const leftDateWrap = document.getElementById('leftDateWrap');
    const leftDate = document.getElementById('leftDate');
    const exitCase = document.getElementById('exitCase');
    const exitCasePreview = document.getElementById('exitCasePreview');

    function updateAccountStatus() {
        const status = statusSelect.value;
        const inactive = ['Long Leave', 'Left', 'Absconding', 'Resigned'].includes(status);
        const value = inactive ? 'Non-active' : 'Active';
        exitCase.value = value;
        exitCasePreview.value = value;

        if (status === 'Bench' || status === 'Training' || status === 'Notice Period') {
            billingType.value = 'Non-Billable';
            billingType.disabled = true;
        } else {
            billingType.disabled = false;
        }
        leftDateWrap.style.display = status === 'Left' ? '' : 'none';
        leftDate.required = status === 'Left';
        if (status !== 'Left') leftDate.value = '';
    }
    function enforceTrainingManagerStatus() {
        const selectedOption = managerSelect ? managerSelect.options[managerSelect.selectedIndex] : null;
        const isTrainingManager = !!(selectedOption && selectedOption.dataset.role === 'training_manager');
        // Employee Status is editable by Managers / Training Managers.
        // Server-side validation still limits each role to its permitted statuses.

        // Do not force the status to Training: Training Managers may choose
        // Working, Resigned, Training or Notice Period. Their resources remain Non-Billable.
        if (isTrainingManager) {
            billingType.value = 'Non-Billable';
            billingType.disabled = true;
        } else if (statusSelect.value === 'Training') {
            statusSelect.value = '';
            billingType.disabled = false;
        }
        updateAccountStatus();
        if (isTrainingManager) {
            billingType.value = 'Non-Billable';
            billingType.disabled = true;
        }
    }
    statusSelect.addEventListener('change', updateAccountStatus);
    if (managerSelect) managerSelect.addEventListener('change', enforceTrainingManagerStatus);
    enforceTrainingManagerStatus();

    const form = document.getElementById('employeeForm');
    form.addEventListener('submit', function (event) {
        if (workingMode.value === '6' && checkboxes.filter(c => c.checked).length !== 6) {
            event.preventDefault();
            alert('For a 6-day week, please select exactly six working days.');
            return;
        }
        const times = getSelectedShiftTimes();
        if (!times.start || !times.end || times.end <= times.start) {
            event.preventDefault();
            alert('Please select a valid shift. Shift End Time must be later than Shift Start Time.');
        }
    });

    const shiftPreset = document.getElementById('shiftPreset');
    const shiftStart = document.getElementById('shiftStart');
    const shiftEnd = document.getElementById('shiftEnd');
    const shiftStartWrap = document.getElementById('customShiftStartWrap');
    const shiftEndWrap = document.getElementById('customShiftEndWrap');
    function getSelectedShiftTimes() {
        if (shiftPreset.value === 'custom') return {start: shiftStart.value, end: shiftEnd.value};
        const parts = (shiftPreset.value || '').split('|');
        return {start: parts[0] || '', end: parts[1] || ''};
    }
    function syncShiftFields() {
        const custom = shiftPreset.value === 'custom';
        shiftStartWrap.style.display = custom ? '' : 'none';
        shiftEndWrap.style.display = custom ? '' : 'none';
        if (!custom) {
            const times = getSelectedShiftTimes();
            shiftStart.value = times.start;
            shiftEnd.value = times.end;
        }
    }
    shiftPreset.addEventListener('change', syncShiftFields);
    syncShiftFields();
})();
</script>
<?php layout_footer(); ?>
