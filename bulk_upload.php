<?php



require __DIR__ . '/includes/bootstrap.php';



roles(['super_admin', 'admin', 'hr', 'approver']);







$message = '';



$messageType = 'info';



$summary = [];

// One-time credentials for Manager accounts created during this upload; never stored in plaintext.
$createdManagerAccounts = [];







$statuses = ['Working', 'Bench', 'Training', 'Resigned'];



$designations = ['Assistant Manager', 'Consultant', 'Executive', 'Process Associate', 'Quality Associate', 'Senior Executive', 'Senior Process Associate', 'Senior Quality Associate', 'SME', 'Team Lead'];



$departments = ['Accounting', 'Travel Contracting', 'Travel Operations', 'Travel Reservation'];



$employeeRoles = ['Checker', 'Executive', 'Handler', 'Maker'];



$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];



// Keep Bulk Upload master lists in sync with Employee Form. These tables are created automatically.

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

foreach ($departments as $option) {

    $pdo->prepare("INSERT IGNORE INTO department_master(department_name) VALUES(?)")->execute([$option]);

}

$pdo->exec("UPDATE department_master SET is_active=0 WHERE department_name IN ('Contracting','Reservation')");

$departments = $pdo->query("SELECT department_name FROM department_master WHERE is_active=1 ORDER BY department_name")->fetchAll(PDO::FETCH_COLUMN);



$pdo->exec("

    CREATE TABLE IF NOT EXISTS employee_role_master (

        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,

        role_name VARCHAR(150) NOT NULL,

        is_active TINYINT(1) NOT NULL DEFAULT 1,

        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,

        UNIQUE KEY uq_employee_role_name (role_name)

    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4

");



foreach ($designations as $option) {

    $pdo->prepare("INSERT IGNORE INTO designation_master(designation_name) VALUES(?)")->execute([$option]);

}

foreach ($employeeRoles as $option) {

    $pdo->prepare("INSERT IGNORE INTO employee_role_master(role_name) VALUES(?)")->execute([$option]);

}



$pdo->exec("UPDATE designation_master SET is_active=0 WHERE designation_name IN ('PA','Sr PA','QA','Sr QA')");

$pdo->exec("UPDATE employee_role_master SET is_active=0 WHERE role_name='Trainee'");

// Use the active database masters shared with the New Employee form and Master Management.
// This keeps newly added designations and employee roles valid in Bulk Upload automatically.
$designations = $pdo->query("SELECT designation_name FROM designation_master WHERE is_active=1 ORDER BY designation_name")->fetchAll(PDO::FETCH_COLUMN);
$employeeRoles = $pdo->query("SELECT role_name FROM employee_role_master WHERE is_active=1 ORDER BY role_name")->fetchAll(PDO::FETCH_COLUMN);
$designationSet = array_fill_keys(array_map(static fn($value) => strtolower(trim((string)$value)), $designations), true);
$employeeRoleSet = array_fill_keys(array_map(static fn($value) => strtolower(trim((string)$value)), $employeeRoles), true);



$defaultDestinations = ['UAE','OMAN','Turkey','Maldives','Mauritius','Sri Lanka','Seychelles','Carribean','India','South Africa','Thailand','Jordan'];

foreach ($defaultDestinations as $option) {

    $pdo->prepare("INSERT IGNORE INTO managed_destination_master(destination_name) VALUES(?)")->execute([$option]);

}









/** Normalize a CSV header so BOM, spaces and case do not break matching. */



function normalize_csv_header(string $value): string



{



    $value = preg_replace('/^\xEF\xBB\xBF/', '', $value);



    return strtolower(trim(str_replace([' ', '-'], '_', $value)));



}







/** Parse CSV dates accepted by the employee form/template. */



function csv_date_to_sql(?string $value): ?string



{



    $value = trim((string) $value);



    if ($value === '')



        return null;



    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'm/d/Y'] as $format) {



        $date = DateTime::createFromFormat('!' . $format, $value);



        $errors = DateTime::getLastErrors();



        if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {



            return $date->format('Y-m-d');



        }



    }



    return null;



}







/** Normalize multiple tag values into the same comma-separated format as employee_form.php. */



function normalize_csv_tags(?string $value): ?string



{



    $parts = preg_split('/[,;|\n]+/', (string) $value) ?: [];



    $parts = array_values(array_unique(array_filter(array_map('trim', $parts), static fn($v) => $v !== '')));



    return $parts ? implode(', ', $parts) : null;



}







// Read-only server-side validation used by the upload preview. No master or employee rows are inserted/updated here.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_validate'])) {
    verify_csrf();
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Please choose a valid CSV file.');
        }
        if (strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION)) !== 'csv') {
            throw new RuntimeException('CSV only. Save your Excel workbook as CSV UTF-8.');
        }
        $vf = fopen($_FILES['file']['tmp_name'], 'rb');
        if (!$vf) throw new RuntimeException('Unable to read uploaded CSV.');
        $vh = fgetcsv($vf);
        if (!$vh || count($vh) < 2) throw new RuntimeException('CSV header is missing or invalid.');
        $vi = [];
        foreach ($vh as $n => $heading) { $k = normalize_csv_header((string)$heading); if ($k !== '') $vi[$k] = $n; }
        $required = ['emp_code','name','doj','manager_name','manager_email','designation','department','employee_role','process_name','process_code','status','floor_code','block_code','shift_time','working_days'];
        $missing = array_values(array_diff($required, array_keys($vi)));
        if ($missing) throw new RuntimeException('Missing required CSV headers: ' . implode(', ', $missing));

        $mgrQ = $pdo->prepare("SELECT id,name,email,role,is_active FROM users WHERE LOWER(email)=LOWER(?) LIMIT 1");
        $tlQ = $pdo->prepare("SELECT id,manager_id,is_active FROM tl_master WHERE LOWER(TRIM(tl_name))=LOWER(TRIM(?)) ORDER BY id LIMIT 1");
        $floorQ = $pdo->prepare("SELECT id FROM floor_master WHERE UPPER(floor_code)=UPPER(?) AND is_active=1 LIMIT 1");
        $blockQ = $pdo->prepare("SELECT id FROM floor_blocks WHERE floor_id=? AND UPPER(block_code)=UPPER(?) AND is_active=1 LIMIT 1");
        $procQ = $pdo->prepare("SELECT process_name,process_code,is_active FROM process_master WHERE LOWER(TRIM(process_name))=LOWER(TRIM(?)) OR LOWER(TRIM(process_code))=LOWER(TRIM(?))");
        $deptSet = array_fill_keys($departments, true);
        $daySet = array_fill_keys($days, true);
        $seen = []; $seenManagers = []; $seenTlOwners = []; $results = []; $line = 1; $ready = 0; $failed = 0;
        while (($r = fgetcsv($vf)) !== false) {
            $line++;
            if (count($r) === 1 && trim((string)$r[0]) === '') continue;
            $v = []; foreach ($vi as $k=>$ix) $v[$k] = trim((string)($r[$ix] ?? ''));
            $err = []; $code = $v['emp_code'] ?? ''; $name = $v['name'] ?? '';
            foreach ($required as $k) if (($v[$k] ?? '') === '') $err[] = ucfirst(str_replace('_',' ',$k)) . ' is required.';
            if ($code !== '') { $ck=strtolower($code); if(isset($seen[$ck])) $err[]='Duplicate EMP Code in this CSV (also line '.$seen[$ck].').'; else $seen[$ck]=$line; }
            if (($v['manager_email'] ?? '') !== '' && !filter_var($v['manager_email'], FILTER_VALIDATE_EMAIL)) $err[]='Manager Email format is invalid.';
            $managerEmailKey = strtolower(trim($v['manager_email'] ?? ''));
            $managerNameValue = trim($v['manager_name'] ?? '');
            if ($managerEmailKey !== '' && filter_var($managerEmailKey, FILTER_VALIDATE_EMAIL)) {
                if (isset($seenManagers[$managerEmailKey]) && strcasecmp($seenManagers[$managerEmailKey], $managerNameValue) !== 0) {
                    $err[] = 'The same Manager Email is used with different Manager Names in this CSV.';
                } else {
                    $seenManagers[$managerEmailKey] = $managerNameValue;
                }
                $mgrQ->execute([$managerEmailKey]); $m=$mgrQ->fetch(PDO::FETCH_ASSOC);
                if (!$m) {
                    // Missing valid manager account will be created once during confirmed upload.
                    $managerWillBeCreated = true;
                } else {
                    if (!in_array(strtolower(trim((string)$m['role'])), ['manager','training_manager'], true)) $err[]="Email '{$managerEmailKey}' exists, but role '{$m['role']}' is not Manager or Training Manager.";
                    if ((int)$m['is_active'] !== 1) $err[]='Manager account is inactive.';
                    if (strcasecmp(trim((string)$m['name']), $managerNameValue) !== 0) $err[]='Manager Name does not match this email account.';
                }
            }
            $doj = csv_date_to_sql($v['doj'] ?? ''); if (!$doj && ($v['doj'] ?? '') !== '') $err[]='Invalid DOJ. Use YYYY-MM-DD or DD-MM-YYYY.';
            if (($v['designation'] ?? '') !== '' && !isset($designationSet[strtolower(trim($v['designation']))])) $err[]='Designation is not in the active Employee Form Designation Master list.';
            if (($v['department'] ?? '') !== '' && !isset($deptSet[$v['department']])) $err[]='Invalid Department. Select an active Department Master value.';
            if (($v['employee_role'] ?? '') !== '' && !isset($employeeRoleSet[strtolower(trim($v['employee_role']))])) $err[]='Employee Role is not in the active Employee Form Role Master list.';
            if (($v['status'] ?? '') !== '' && !in_array($v['status'], $statuses, true)) $err[]='Invalid Status. Allowed: Working, Bench, Training, Resigned.';
            if (($v['manager_email'] ?? '') !== '' && filter_var($v['manager_email'], FILTER_VALIDATE_EMAIL)) {
                $mgrQ->execute([$v['manager_email']]); $m2=$mgrQ->fetch(PDO::FETCH_ASSOC);
                if ($m2 && strtolower(trim((string)$m2['role']))==='training_manager' && !in_array($v['status'] ?? '', ['Working','Resigned','Training'], true)) $err[]='Training Manager employees can be Working, Resigned or Training only.';
                if ((!$m2 || strtolower(trim((string)$m2['role']))!=='training_manager') && ($v['status'] ?? '')==='Training') $err[]='Training status can only be assigned under a Training Manager. New Manager accounts are created with the Manager role.';
                if (trim($v['tl_name'] ?? '') !== '') {
                    $tlNameKey = strtolower(trim($v['tl_name']));
                    if (isset($seenTlOwners[$tlNameKey]) && $seenTlOwners[$tlNameKey] !== $managerEmailKey) {
                        $err[] = "TL '{$v['tl_name']}' is assigned to more than one Manager in this CSV.";
                    } else {
                        $seenTlOwners[$tlNameKey] = $managerEmailKey;
                    }
                    $tlQ->execute([$v['tl_name']]); $tl=$tlQ->fetch(PDO::FETCH_ASSOC);
                    if ($tl && (int)$tl['is_active'] !== 1) $err[]="TL '{$v['tl_name']}' already exists but is inactive. Activate it in TL Master; upload will not create a duplicate.";
                    elseif ($tl && $m2 && (int)$tl['manager_id'] !== (int)$m2['id']) $err[]="TL '{$v['tl_name']}' belongs to another Manager.";
                    elseif ($tl && !$m2) $err[]="TL '{$v['tl_name']}' already exists under another Manager; it cannot be reassigned.";
                }
            }
            $floorId=0;
            if (($v['floor_code'] ?? '') !== '') { $floorQ->execute([$v['floor_code']]); $floorId=(int)($floorQ->fetchColumn() ?: 0); if(!$floorId) $err[]="Active Floor Code '{$v['floor_code']}' not found."; }
            if ($floorId && ($v['block_code'] ?? '') !== '') { $blockQ->execute([$floorId,$v['block_code']]); if(!$blockQ->fetchColumn()) $err[]="Block '{$v['block_code']}' does not belong to Floor '{$v['floor_code']}'."; }
            if (($v['process_name'] ?? '') !== '' && ($v['process_code'] ?? '') !== '') {
                $procQ->execute([$v['process_name'],$v['process_code']]); $matches=$procQ->fetchAll(PDO::FETCH_ASSOC);
                foreach($matches as $pm) if (strcasecmp(trim($pm['process_name']),$v['process_name'])!==0 || strcasecmp(trim($pm['process_code']),$v['process_code'])!==0) { $err[]="Process Master mismatch: '{$v['process_name']}' [{$v['process_code']}] conflicts with '{$pm['process_name']}' [{$pm['process_code']}]."; break; } elseif ((int)$pm['is_active']!==1) { $err[]='Matching Process Master record is inactive.'; break; }
            }
            $st=trim($v['shift_time'] ?? '');
            if ($st !== '' && (!preg_match('/^(.+?)\s+-\s+(.+)$/',$st,$sm) || strtotime(trim($sm[1]))===false || strtotime(trim($sm[2]))===false || strtotime(trim($sm[2]))<=strtotime(trim($sm[1])))) $err[]='Invalid Shift Time. Use 09:30 AM - 06:30 PM with end later than start.';
            $wd=preg_split('/[,;|]+/', trim($v['working_days'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []; $wd=array_values(array_unique(array_map('trim',$wd)));
            foreach($wd as $d) if(!isset($daySet[$d])) { $err[]="Invalid Working Day '{$d}'. Use full day names."; break; }
            if(count($wd)!==5 && count($wd)!==6) $err[]='Working Days must contain exactly 5 or 6 days.';
            $results[]=['line'=>$line,'emp_code'=>$code,'name'=>$name,'manager_email'=>$v['manager_email'] ?? '', 'status'=>$v['status'] ?? '', 'errors'=>$err];
            if($err) $failed++; else $ready++;
        }
        fclose($vf);
        echo json_encode(['ok'=>true,'rows'=>$results,'ready'=>$ready,'failed'=>$failed,'total'=>count($results)]);
    } catch (Throwable $e) { if(isset($vf) && is_resource($vf)) fclose($vf); http_response_code(400); echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {



    verify_csrf();







    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {



        $message = 'Please choose a valid CSV file.';



        $messageType = 'danger';



    } elseif (strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION)) !== 'csv') {



        $message = 'CSV only. Save your Excel workbook as CSV UTF-8 before uploading.';



        $messageType = 'danger';



    } else {



        $fh = fopen($_FILES['file']['tmp_name'], 'rb');



        if (!$fh) {



            $message = 'Unable to read the uploaded CSV file.';



            $messageType = 'danger';



        } else {



            // Read header and map its normalized names to column positions.



            $rawHeader = fgetcsv($fh);



            if (!$rawHeader || count($rawHeader) < 2) {



                $message = 'CSV header is missing or invalid.';



                $messageType = 'danger';



            } else {



                $headerMap = [];



                foreach ($rawHeader as $index => $heading) {



                    $key = normalize_csv_header((string) $heading);



                    if ($key !== '')



                        $headerMap[$key] = $index;



                }







                $requiredHeaders = [



                    'emp_code',



                    'name',



                    'doj',



                    'manager_name',



                    'manager_email',






                    'designation',



                    'department',



                    'employee_role',



                    'process_name',



                    'process_code',



                    'status',

                    'floor_code',

                    'block_code',





                    'shift_time',



                    'working_days'



                ];



                $missing = array_values(array_diff($requiredHeaders, array_keys($headerMap)));







                if ($missing) {



                    $message = 'Missing required CSV headers: ' . implode(', ', $missing);



                    $messageType = 'danger';



                } else {



                    $processed = 0;



                    $created = 0;



                    $updated = 0;



                    $errors = [];



                    $lineNumber = 1;







                    // Masters are created automatically per row; all operations for a row are transactional.



                    $managerStmt = $pdo->prepare("SELECT id,name,email,role,is_active FROM users WHERE LOWER(email)=LOWER(?) LIMIT 1");



                    $tlStmt = $pdo->prepare("SELECT id,tl_name,manager_id FROM tl_master WHERE LOWER(TRIM(tl_name))=LOWER(TRIM(?)) AND manager_id=? AND is_active=1 LIMIT 1");

                    $tlOwnerStmt = $pdo->prepare("SELECT id,tl_name,manager_id,is_active FROM tl_master WHERE LOWER(TRIM(tl_name))=LOWER(TRIM(?)) ORDER BY id LIMIT 1");



                    // A process is a shared master: one process can be mapped to many TLs / Managers.

                    // First find the exact Name + Code pair; only report a conflict if the name or code

                    // is already tied to a different pair in Process Master.

                    // Process Master rule: one Process Name has one Code, and one Code has one Name.
            // A valid existing exact pair is reused across Managers and TLs.
            $processExactLookup = $pdo->prepare("
                SELECT id,process_name,process_code,is_active
                FROM process_master
                WHERE LOWER(TRIM(process_name))=LOWER(TRIM(?))
                  AND LOWER(TRIM(process_code))=LOWER(TRIM(?))
                ORDER BY id
                LIMIT 1
            ");
            $processConflictLookup = $pdo->prepare("
                SELECT process_name,process_code
                FROM process_master
                WHERE LOWER(TRIM(process_name))=LOWER(TRIM(?))
                   OR LOWER(TRIM(process_code))=LOWER(TRIM(?))
                ORDER BY id
            ");

            // Mapping uniqueness is the TL + Process pair; one Process may have multiple TLs.

                    $mappingLookup = $pdo->prepare("SELECT 1 FROM tl_process_mapping WHERE tl_id=? AND process_id=? LIMIT 1");



                    $floorStmt = $pdo->prepare("SELECT id FROM floor_master WHERE UPPER(floor_code)=UPPER(?) AND is_active=1 LIMIT 1");



                    $blockStmt = $pdo->prepare("SELECT id FROM floor_blocks WHERE floor_id=? AND UPPER(block_code)=UPPER(?) AND is_active=1 LIMIT 1");



                    $existingStmt = $pdo->prepare("SELECT id FROM employees WHERE emp_code=? LIMIT 1");







                    while (($csvRow = fgetcsv($fh)) !== false) {



                        $lineNumber++;



                        if (count($csvRow) === 1 && trim((string) $csvRow[0]) === '')



                            continue;







                        // Build associative row safely even when a CSV row has missing trailing cells.



                        $row = [];



                        foreach ($headerMap as $key => $index) {



                            $row[$key] = trim((string) ($csvRow[$index] ?? ''));



                        }







                        $empCode = $row['emp_code'] ?? '';



                        $empName = $row['name'] ?? '';



                        if ($empCode === '' || $empName === '') {



                            $errors[] = "Line {$lineNumber}: EMP Code and Name are required.";



                            continue;



                        }







                        $createdManagerForRow = null;

                        try {



                            $doj = csv_date_to_sql($row['doj'] ?? '');



                            if (!$doj)



                                throw new RuntimeException('Invalid DOJ. Use YYYY-MM-DD or DD-MM-YYYY.');







                            $managerName = trim($row['manager_name'] ?? '');



                            $managerEmail = strtolower(trim($row['manager_email'] ?? ''));



                            if ($managerName === '' || !filter_var($managerEmail, FILTER_VALIDATE_EMAIL)) {



                                throw new RuntimeException('Valid Manager Name and Manager Email are required.');



                            }







                            $pdo->beginTransaction();







                            // Reuse an existing Manager/Training Manager. If the email is genuinely new,
                            // create one active Manager account with a strong one-time temporary password.
                            // Existing non-manager accounts are never changed or converted.
                            $managerStmt->execute([$managerEmail]);
                            $manager = $managerStmt->fetch(PDO::FETCH_ASSOC);

                            if (!$manager) {
                                $temporaryPassword = 'Unire@' . bin2hex(random_bytes(12));
                                $pdo->prepare("INSERT INTO users(name,email,password_hash,role,manager_id,can_final_approve,is_active) VALUES(?,?,?,'manager',NULL,0,1)")
                                    ->execute([$managerName, $managerEmail, password_hash($temporaryPassword, PASSWORD_DEFAULT)]);
                                $managerId = (int)$pdo->lastInsertId();
                                $manager = [
                                    'id' => $managerId,
                                    'name' => $managerName,
                                    'email' => $managerEmail,
                                    'role' => 'manager',
                                    'is_active' => 1
                                ];
                                $createdManagerForRow = [
                                    'name' => $managerName,
                                    'email' => $managerEmail,
                                    'temporary_password' => $temporaryPassword
                                ];
                            } else {
                                $managerRoleForValidation = strtolower(trim((string)$manager['role']));
                                if (!in_array($managerRoleForValidation, ['manager', 'training_manager'], true)) {
                                    throw new RuntimeException("Email '{$managerEmail}' already exists with role '{$manager['role']}'. Existing accounts are not modified or converted.");
                                }
                                if ((int)$manager['is_active'] !== 1) {
                                    throw new RuntimeException("Manager '{$managerEmail}' is inactive. Activate the account before uploading employees under this Manager.");
                                }
                                if (strcasecmp(trim((string)$manager['name']), $managerName) !== 0) {
                                    throw new RuntimeException("Manager email '{$managerEmail}' already exists with a different name.");
                                }
                                $managerId = (int)$manager['id'];
                            }







                            // TL is optional for employees reporting directly to a Manager.
                            $tlName = trim($row['tl_name'] ?? '');
                            $selectedTl = null;
                            $tlId = 0;

                            if ($tlName !== '') {
                                $tlStmt->execute([$tlName, $managerId]);
                                $selectedTl = $tlStmt->fetch(PDO::FETCH_ASSOC);

                                if (!$selectedTl) {
                                    $tlOwnerStmt->execute([$tlName]);
                                    $existingTlOwner = $tlOwnerStmt->fetch(PDO::FETCH_ASSOC);

                                    if ($existingTlOwner) {
                                        if ((int)$existingTlOwner['is_active'] !== 1) {
                                            throw new RuntimeException("TL '{$tlName}' already exists but is inactive. Activate it in TL Master; a duplicate will not be created.");
                                        }
                                        if ((int)$existingTlOwner['manager_id'] !== $managerId) {
                                            throw new RuntimeException(
                                                "TL '{$tlName}' is already assigned to another Manager. A TL cannot belong to multiple Managers."
                                            );
                                        }
                                    }

                                    $pdo->prepare("
                                        INSERT INTO tl_master(tl_name, manager_id, is_active)
                                        VALUES (?, ?, 1)
                                    ")->execute([$tlName, $managerId]);

                                    $tlId = (int)$pdo->lastInsertId();
                                    $selectedTl = [
                                        'id' => $tlId,
                                        'tl_name' => $tlName,
                                        'manager_id' => $managerId
                                    ];
                                } else {
                                    $tlId = (int)$selectedTl['id'];
                                    $tlName = (string)$selectedTl['tl_name'];
                                }
                            }

                            // Reuse the global Process Master record. The TL + Process pair is independently mapped.



                            $processName = trim($row['process_name'] ?? '');



                            $processCode = strtoupper(trim($row['process_code'] ?? ''));



                            if ($processName === '' || $processCode === '')



                                throw new RuntimeException('Process Name and Process Code are required.');



                            $processExactLookup->execute([$processName, $processCode]);

                            $exactProcess = $processExactLookup->fetch(PDO::FETCH_ASSOC);

                            if ($exactProcess && (int)$exactProcess['is_active'] !== 1) {
                                throw new RuntimeException("Process '{$processName}' [{$processCode}] exists but is inactive in Process Master. Reactivate it before uploading.");
                            }
                            $processId = $exactProcess ? (int)$exactProcess['id'] : 0;



                            if (!$processId) {
                    // Either name or code may not be linked to a different Process Master record.
                    $processConflictLookup->execute([$processName, $processCode]);
                    $conflicts = $processConflictLookup->fetchAll(PDO::FETCH_ASSOC);

                    if ($conflicts) {
                        $details = [];
                        foreach ($conflicts as $conflict) {
                            $details[] = trim($conflict['process_name']) . ' [' . trim($conflict['process_code']) . ']';
                        }
                        throw new RuntimeException(
                            "Process Master mismatch. CSV has '{$processName}' [{$processCode}], but the existing Process Master record is: " .
                            implode('; ', array_unique($details)) .
                            ". One Process Name must have one Code, and one Code must have one Process Name. Correct the CSV."
                        );
                    }

                    $pdo->prepare("INSERT INTO process_master(process_name,process_code) VALUES(?,?)")
                        ->execute([$processName, $processCode]);
                    $processId = (int)$pdo->lastInsertId();
                }

                // Create/reuse this exact TL + Process mapping only when a TL was supplied.
                            if ($tlId > 0) {
                                $mappingLookup->execute([$tlId, $processId]);
                                $mappingExists = (bool)$mappingLookup->fetchColumn();

                                if (!$mappingExists) {
                                    $pdo->prepare("INSERT INTO tl_process_mapping(tl_id,process_id) VALUES(?,?)")
                                        ->execute([$tlId, $processId]);
                                }
                            }

                            $validProcess = ['process_name' => $processName, 'process_code' => $processCode];







                            // Floor and Block are optional in the simple CSV template.

                            // If both are blank, employee seating location remains unassigned.

                            $floorCode = strtoupper(trim($row['floor_code'] ?? ''));

                            $blockCode = strtoupper(trim($row['block_code'] ?? ''));

                            $floorId = null;

                            $blockId = null;



                            if ($floorCode === '' || $blockCode === '') {
                                throw new RuntimeException('Floor Code and Block Code are mandatory, matching the Employee Form.');
                            }

                            if ($floorCode !== '' && $blockCode !== '') {



                                $floorStmt->execute([$floorCode]);

                                $floorId = (int) ($floorStmt->fetchColumn() ?: 0);

                                if (!$floorId) {

                                    throw new RuntimeException("Active Floor Code '{$floorCode}' not found.");

                                }



                                $blockStmt->execute([$floorId, $blockCode]);

                                $blockId = (int) ($blockStmt->fetchColumn() ?: 0);

                                if (!$blockId) {

                                    throw new RuntimeException("Block '{$blockCode}' does not belong to Floor '{$floorCode}'.");

                                }

                            }







                            $designation = trim($row['designation'] ?? '');



                            $department = trim($row['department'] ?? '');



                            $employeeRole = trim($row['employee_role'] ?? '');



                            $status = trim($row['status'] ?? '');



                            if ($designation === '')



                                throw new RuntimeException('Designation is required.');

                            if (!isset($designationSet[strtolower(trim($designation))]))
                                throw new RuntimeException("Designation '{$designation}' is not in the active Designation Master. Add or activate it in Master Management, then retry.");



                            if (!in_array($department, $departments, true))



                                throw new RuntimeException('Invalid Department. Allowed: ' . implode(', ', $departments));



                            if ($employeeRole === '')



                                throw new RuntimeException('Employee Role is required.');

                            if (!isset($employeeRoleSet[strtolower(trim($employeeRole))]))
                                throw new RuntimeException("Employee Role '{$employeeRole}' is not in the active Employee Role Master. Add or activate it in Master Management, then retry.");



                            if (!in_array($status, $statuses, true))



                                throw new RuntimeException('Invalid Status. Allowed: ' . implode(', ', $statuses));



                            $managerRole = strtolower(trim((string)($manager['role'] ?? '')));
                            if (!in_array($managerRole, ['manager', 'training_manager'], true)) {
                                throw new RuntimeException('Selected Manager must have Manager or Training Manager role.');
                            }
                            if ($managerRole === 'training_manager' && !in_array($status, ['Working', 'Resigned', 'Training'], true)) {
                                throw new RuntimeException('Employees under a Training Manager can be Working, Resigned or Training only.');
                            }
                            if ($managerRole !== 'training_manager' && $status === 'Training') {
                                throw new RuntimeException('Training status can only be assigned under a Training Manager.');
                            }

                            $billingType = trim($row['billing_type'] ?? '');
                            if ($billingType !== '' && !in_array($billingType, ['Billable', 'Non-Billable', 'Management Resource'], true)) {
                                throw new RuntimeException('Invalid Billing Type. Allowed: Billable, Non-Billable, Management Resource.');
                            }
                            if ($managerRole === 'training_manager' || in_array($status, ['Bench', 'Training', 'Resigned'], true)) {
                                $billingType = 'Non-Billable';
                            } elseif (
                                in_array(strtolower($employeeRole), ['mr', 'management resource'], true)
                                && $billingType !== 'Non-Billable'
                            ) {
                                $billingType = 'Management Resource';
                            } else {
                                $billingType = ($billingType !== '') ? $billingType : 'Billable';
                            }







                            $shiftTime = trim($row['shift_time'] ?? '');
                            if ($shiftTime === '') {
                                throw new RuntimeException('Shift Time is required (example: 09:30 AM - 06:30 PM).');
                            }
                            if (!preg_match('/^(.+?)\s+-\s+(.+)$/', $shiftTime, $shiftMatch)) {
                                throw new RuntimeException('Invalid Shift Time. Use format: 09:30 AM - 06:30 PM.');
                            }
                            $shiftStart = strtotime(trim($shiftMatch[1]));
                            $shiftEnd = strtotime(trim($shiftMatch[2]));
                            if ($shiftStart === false || $shiftEnd === false || $shiftEnd <= $shiftStart) {
                                throw new RuntimeException('Invalid Shift Time. Shift End Time must be later than Shift Start Time.');
                            }
                            $shiftTime = date('h:i A', $shiftStart) . ' - ' . date('h:i A', $shiftEnd);







                            $workingInput = trim($row['working_days'] ?? '');



                            $workingParts = preg_split('/[,;|]+/', $workingInput, -1, PREG_SPLIT_NO_EMPTY) ?: [];



                            $workingParts = array_values(array_unique(array_map('trim', $workingParts)));



                            foreach ($workingParts as $day) {



                                if (!in_array($day, $days, true))



                                    throw new RuntimeException("Invalid Working Day '{$day}'. Use full day names.");



                            }



                            if (count($workingParts) !== 5 && count($workingParts) !== 6) {



                                throw new RuntimeException('Working Days must contain exactly 5 or 6 days, separated by commas.');



                            }



                            $weekOffs = array_values(array_diff($days, $workingParts));







                            $seatNumber = trim($row['seat_number'] ?? '');

                            $seatNumber = ($seatNumber === '') ? null : $seatNumber;







                            // TL is optional. If supplied, it must resolve to an active TL owned by the selected Manager.
                            if ($tlName !== '' && (!is_array($selectedTl) || empty($selectedTl['tl_name']))) {
                                throw new RuntimeException("TL '{$tlName}' was not found under Manager Email '{$managerEmail}'. Please verify the Manager-TL mapping.");
                            }







                            // Add new CSV values to shared master lists for future form and bulk-upload use.

                            $pdo->prepare("INSERT IGNORE INTO department_master(department_name) VALUES(?)")->execute([$department]);

                            $pdo->prepare("INSERT IGNORE INTO designation_master(designation_name) VALUES(?)")->execute([$designation]);

                            $pdo->prepare("INSERT IGNORE INTO employee_role_master(role_name) VALUES(?)")->execute([$employeeRole]);



                            $systemValues = preg_split('/[,;|\\\n]+/', (string)($row['system_expertise'] ?? '')) ?: [];

                            foreach ($systemValues as $systemValue) {

                                $systemValue = trim($systemValue);

                                if ($systemValue !== '') {

                                    $pdo->prepare("INSERT IGNORE INTO system_expertise_master(system_name) VALUES(?)")->execute([$systemValue]);

                                }

                            }



                            $destinationValues = preg_split('/[,;|\\\n]+/', (string)($row['destinations'] ?? '')) ?: [];

                            foreach ($destinationValues as $destinationValue) {

                                $destinationValue = trim($destinationValue);

                                if ($destinationValue !== '') {

                                    $pdo->prepare("INSERT IGNORE INTO managed_destination_master(destination_name) VALUES(?)")->execute([$destinationValue]);

                                }

                            }



                            $fields = [



                                'emp_code' => $empCode,



                                'name' => $empName,



                                'doj' => $doj,



                                'manager_id' => $managerId,



                                'tl_name' => $selectedTl ? (string) $selectedTl['tl_name'] : null,



                                'designation' => $designation,



                                'department' => $department,



                                'employee_role' => $employeeRole,



                                'process_name' => (string) $validProcess['process_name'],



                                'process_code' => (string) $validProcess['process_code'],



                                'system_expertise' => normalize_csv_tags($row['system_expertise'] ?? ''),



                                'destinations' => normalize_csv_tags($row['destinations'] ?? ''),



                                'status' => $status,



                                'billing_type' => $billingType,



                                'seat_number' => $seatNumber,



                                'floor_id' => $floorId,



                                'block_id' => $blockId,



                                'shift_time' => $shiftTime,



                                'working_days' => implode(', ', $workingParts),



                                'week_offs' => implode(', ', $weekOffs),
                                'left_date' => null,
                                'exit_case' => ($status === 'Resigned') ? 'Non-active' : 'Active'



                            ];







                            $existingStmt->execute([$empCode]);



                            $existingId = (int) ($existingStmt->fetchColumn() ?: 0);







                            if ($existingId) {



                                $oldStmt = $pdo->prepare('SELECT * FROM employees WHERE id=?');



                                $oldStmt->execute([$existingId]);



                                $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;



                                $setParts = [];



                                foreach (array_keys($fields) as $column)



                                    $setParts[] = "`{$column}`=?";



                                $values = array_values($fields);



                                $values[] = $existingId;



                                $pdo->prepare('UPDATE employees SET ' . implode(',', $setParts) . ' WHERE id=?')->execute($values);



                                audit($pdo, (int) current_user()['id'], 'bulk_employee_updated', $existingId, $oldData, $fields);



                                $updated++;



                            } else {



                                $fields['created_by'] = (int) current_user()['id'];



                                $columns = array_map(static fn($column) => '`' . $column . '`', array_keys($fields));



                                $placeholders = array_fill(0, count($fields), '?');



                                $pdo->prepare('INSERT INTO employees(' . implode(',', $columns) . ') VALUES(' . implode(',', $placeholders) . ')')->execute(array_values($fields));



                                $newId = (int) $pdo->lastInsertId();



                                audit($pdo, (int) current_user()['id'], 'bulk_employee_created', $newId, null, $fields);



                                $created++;



                            }



                            $pdo->commit();

                            if (is_array($createdManagerForRow)) {
                                $createdManagerAccounts[strtolower($createdManagerForRow['email'])] = $createdManagerForRow;
                            }

                            $processed++;



                        } catch (Throwable $rowError) {



                            if ($pdo->inTransaction())



                                $pdo->rollBack();



                            $errors[] = "Line {$lineNumber} ({$empCode}): " . $rowError->getMessage();



                        }



                    }



                    fclose($fh);







                    $summary[] = "{$processed} rows processed";



                    $summary[] = "{$created} new employees added";



                    $summary[] = "{$updated} existing employees updated";



                    if ($errors)



                        $summary[] = count($errors) . ' row(s) failed';



                    $message = implode(' | ', $summary);



                    $messageType = $errors ? 'warning' : 'success';



                    if ($errors) {



                        $message .= "\n" . implode("\n", array_slice($errors, 0, 30));



                        if (count($errors) > 30)



                            $message .= "\n...and " . (count($errors) - 30) . ' more error(s).';



                    }



                }



            }



            if (is_resource($fh))



                fclose($fh);



        }



    }



}







layout_header('Bulk Upload');



?>



<div class="content-card">



    <h5>Bulk Employee Upload / Update</h5>



    <p class="muted">Upload a CSV UTF-8 file. Existing active Manager accounts are reused; missing Manager accounts and TL masters are created automatically after confirmation.



        Existing employees are matched by EMP Code and updated; new EMP Codes are inserted.</p>



    <div class="alert alert-light border">



        <strong>Manager validation:</strong> Existing active Manager or Training Manager accounts are reused. If the email is new, an active Manager account is created automatically with a one-time temporary password.



        Final Approver permission does not change Manager eligibility. Existing non-Manager accounts are never modified or converted.
        TL and Process masters are created and linked automatically. Existing Process assigned to another TL is not reassigned. Floor Code and



        Block Code must already exist in Master Management.



    </div>



    <a class="btn btn-outline-primary btn-sm mb-3" href="templates/employee_upload_template.csv">Download CSV



        Template</a>



    <form method="post" enctype="multipart/form-data" id="bulkUploadForm">
        <?= csrf_field() ?>
        <input class="form-control mb-2" type="file" name="file" id="bulkCsvFile" accept=".csv,text/csv" required>
        <small class="text-muted d-block mb-3">Manager Name and Manager Email are required. TL is optional. Floor Code and Block Code are mandatory and must exist in Master Management. Seat Number, System Expertise and Destinations are optional. Status must be Working, Bench, Training (Training Manager only), or Resigned. Excel workbook ko CSV UTF-8 format mein save karein.</small>
        <div class="small text-muted" id="bulkFileHint">Select a CSV file to review its rows before uploading.</div>

        <div class="modal fade" id="bulkPreviewModal" tabindex="-1" aria-labelledby="bulkPreviewTitle" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="bulkPreviewTitle">Review Employee Upload</h5>
                            <div class="small text-muted" id="bulkPreviewSummary">Checking CSV...</div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-info py-2">Green rows passed server-side validation. Red rows contain errors; upload is blocked until they are corrected.</div>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-hover align-middle">
                                <thead class="table-light"><tr><th>CSV Line</th><th>EMP Code</th><th>Employee Name</th><th>Manager Email</th><th>Status</th><th>Preview Result / Why not ready</th></tr></thead>
                                <tbody id="bulkPreviewRows"></tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="bulkUploadConfirm">Upload to Server</button>
                    </div>
                </div>
            </div>
        </div>
    </form>



    <?php if ($message): ?>



        <div class="alert alert-<?= e($messageType) ?> mt-3" style="white-space:pre-line"><?= e($message) ?></div>



    <?php endif; ?>

    <?php if (!empty($createdManagerAccounts)): ?>
        <div class="alert alert-warning mt-3">
            <strong>New Manager Accounts Created — Save These Temporary Passwords Now</strong>
            <p class="mb-2">Passwords are shown only in this upload result and are not stored in plaintext. Share securely and ask each Manager to change the password after first login.</p>
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0">
                    <thead><tr><th>Manager Name</th><th>Email</th><th>Temporary Password</th></tr></thead>
                    <tbody>
                    <?php foreach ($createdManagerAccounts as $account): ?>
                        <tr>
                            <td><?= e($account['name']) ?></td>
                            <td><?= e($account['email']) ?></td>
                            <td><code><?= e($account['temporary_password']) ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

</div>




<script>
(function () {
    const form = document.getElementById('bulkUploadForm');
    const fileInput = document.getElementById('bulkCsvFile');
    const tbody = document.getElementById('bulkPreviewRows');
    const summary = document.getElementById('bulkPreviewSummary');
    const hint = document.getElementById('bulkFileHint');
    const confirmButton = document.getElementById('bulkUploadConfirm');
    const modalElement = document.getElementById('bulkPreviewModal');
    if (!form || !fileInput || !modalElement) return;

    const requiredHeaders = [
        'emp_code','name','doj','manager_name','manager_email','designation',
        'department','employee_role','process_name','process_code','status',
        'floor_code','block_code','shift_time','working_days'
    ];
    const normalize = value => String(value || '').replace(/^\uFEFF/, '').trim().toLowerCase().replace(/[ -]/g, '_');

    function parseCsv(text) {
        const rows = [];
        let row = [], cell = '', quoted = false;
        for (let i = 0; i < text.length; i++) {
            const ch = text[i];
            if (quoted) {
                if (ch === '"' && text[i + 1] === '"') { cell += '"'; i++; }
                else if (ch === '"') quoted = false;
                else cell += ch;
            } else if (ch === '"') quoted = true;
            else if (ch === ',') { row.push(cell); cell = ''; }
            else if (ch === '\n') { row.push(cell.replace(/\r$/, '')); rows.push(row); row = []; cell = ''; }
            else cell += ch;
        }
        if (cell.length || row.length) { row.push(cell.replace(/\r$/, '')); rows.push(row); }
        return rows;
    }

    function cell(value) {
        const td = document.createElement('td');
        td.textContent = value || '—';
        return td;
    }

    fileInput.addEventListener('change', function () {
        const file = fileInput.files && fileInput.files[0];
        if (!file) return;
        if (!/\.csv$/i.test(file.name)) {
            alert('Please select a CSV file. Save your Excel workbook as CSV UTF-8.');
            fileInput.value = '';
            return;
        }
        const reader = new FileReader();
        reader.onload = function () {
            const records = parseCsv(String(reader.result || ''));
            tbody.replaceChildren();
            if (records.length < 2) {
                alert('CSV file has no employee data rows.');
                fileInput.value = '';
                return;
            }
            const headers = records[0].map(normalize);
            const index = {};
            headers.forEach((h, i) => { if (h) index[h] = i; });
            const missingHeaders = requiredHeaders.filter(h => !(h in index));
            const counts = {};
            records.slice(1).forEach(r => {
                const code = String(r[index.emp_code] || '').trim().toLowerCase();
                if (code) counts[code] = (counts[code] || 0) + 1;
            });

            let ready = 0, failed = 0, dataRows = 0;
            summary.textContent = 'Running server-side checks (Manager roles, master mappings and business rules)...';
            confirmButton.disabled = true;
            const payload = new FormData(form);
            payload.append('ajax_validate', '1');
            fetch(window.location.href, { method: 'POST', body: payload, credentials: 'same-origin' })
                .then(async response => { const data = await response.json(); if (!response.ok || !data.ok) throw new Error(data.error || 'Server validation failed.'); return data; })
                .then(data => {
                    tbody.replaceChildren();
                    data.rows.forEach(item => {
                        const tr = document.createElement('tr');
                        tr.className = item.errors.length ? 'table-danger' : 'table-success';
                        tr.append(cell(String(item.line)));
                        tr.append(cell(item.emp_code));
                        tr.append(cell(item.name));
                        tr.append(cell(item.manager_email));
                        tr.append(cell(item.status));
                        const result = document.createElement('td');
                        result.textContent = item.errors.length ? item.errors.join(' | ') : 'All server-side checks passed.';
                        tr.append(result); tbody.append(tr);
                    });
                    summary.textContent = `${file.name} | ${data.total} data row(s) | ${data.ready} passed | ${data.failed} error row(s)`;
                    if (data.failed > 0) {
                        confirmButton.disabled = true;
                        hint.textContent = 'Upload blocked: correct the red rows in the CSV and select the file again.';
                    } else {
                        confirmButton.disabled = data.total === 0;
                        hint.textContent = 'All rows passed server-side validation. You can now upload.';
                    }
                    bootstrap.Modal.getOrCreateInstance(modalElement).show();
                })
                .catch(error => {
                    summary.textContent = 'Validation could not be completed.';
                    tbody.replaceChildren();
                    const tr=document.createElement('tr'); tr.className='table-danger'; const td=document.createElement('td'); td.colSpan=6; td.textContent=error.message; tr.append(td); tbody.append(tr);
                    confirmButton.disabled = true;
                    bootstrap.Modal.getOrCreateInstance(modalElement).show();
                });
            return;
            records.slice(1).forEach((r, i) => {
                if (r.every(v => !String(v || '').trim())) return;
                dataRows++;
                const get = key => String(r[index[key]] || '').trim();
                const code = get('emp_code'), name = get('name'), managerEmail = get('manager_email'), status = get('status');
                const problems = [];
                if (missingHeaders.length) problems.push('Missing CSV columns: ' + missingHeaders.join(', '));
                ['emp_code','name','doj','manager_name','manager_email','designation','department','employee_role','process_name','process_code','status','floor_code','block_code','shift_time','working_days']
                    .forEach(key => { if (key in index && !get(key)) problems.push(key.replace(/_/g, ' ') + ' is blank'); });
                if (managerEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(managerEmail)) problems.push('Manager Email format is invalid');
                if (code && counts[code.toLowerCase()] > 1) problems.push('Duplicate EMP Code in this CSV');
                const tr = document.createElement('tr');
                tr.className = problems.length ? 'table-danger' : 'table-success';
                tr.append(cell(String(i + 2)));
                tr.append(cell(code));
                tr.append(cell(name));
                tr.append(cell(managerEmail));
                tr.append(cell(status));
                const result = document.createElement('td');
                result.textContent = problems.length ? problems.join('; ') : 'Basic checks passed — server will verify master mappings and business rules.';
                tr.append(result);
                tbody.append(tr);
                if (problems.length) failed++; else ready++;
            });
            summary.textContent = `${file.name} | ${dataRows} data row(s) | ${ready} ready for server validation | ${failed} row(s) with basic issues`;
            hint.textContent = `${file.name} selected. Review the preview before uploading.`;
            confirmButton.disabled = dataRows === 0 || missingHeaders.length > 0;
            const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
            modal.show();
        };
        reader.onerror = function () {
            alert('Could not read this CSV file. Please try again.');
            fileInput.value = '';
        };
        reader.readAsText(file);
    });

    form.addEventListener('submit', function (event) {
        if (!fileInput.files || !fileInput.files.length) {
            event.preventDefault();
            alert('Please select a CSV file first.');
        }
    });
})();
</script>

<?php layout_footer(); ?>
