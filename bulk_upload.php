<?php



require __DIR__ . '/includes/bootstrap.php';



roles(['super_admin', 'admin', 'hr', 'approver']);







$message = '';



$messageType = 'info';



$summary = [];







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

                    $tlOwnerStmt = $pdo->prepare("SELECT id,tl_name,manager_id FROM tl_master WHERE LOWER(TRIM(tl_name))=LOWER(TRIM(?)) AND is_active=1 ORDER BY id LIMIT 1");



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







                            // Manager account: create as restricted employee with login disabled.



                            $managerStmt->execute([$managerEmail]);



                            $manager = $managerStmt->fetch(PDO::FETCH_ASSOC);



                            $newManagerCreated = false;
                            if ($manager) {
                                if (!in_array($manager['role'], ['manager', 'training_manager'], true)) {
                                    throw new RuntimeException("Email '{$managerEmail}' exists, but its role is not Manager or Training Manager.");
                                }
                                if ((int)$manager['is_active'] !== 1) {
                                    throw new RuntimeException("Manager '{$managerEmail}' is inactive. Activate the account before uploading employees under this Manager.");
                                }
                                $managerId = (int)$manager['id'];
                                if (strcasecmp(trim($manager['name']), $managerName) !== 0) {
                                    throw new RuntimeException("Manager email '{$managerEmail}' already exists with a different name.");
                                }
                            } else {
                                $temporaryPassword = bin2hex(random_bytes(24));



                                $pdo->prepare("INSERT INTO users(name,email,password_hash,role,is_active) VALUES(?,?,?,'employee',0)")



                                    ->execute([$managerName, $managerEmail, password_hash($temporaryPassword, PASSWORD_DEFAULT)]);



                                $managerId = (int)$pdo->lastInsertId();
                                $newManagerCreated = true;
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

                                    if ($existingTlOwner && (int)$existingTlOwner['manager_id'] !== $managerId) {
                                        throw new RuntimeException(
                                            "TL '{$tlName}' is already assigned to another Manager. A TL cannot belong to multiple Managers."
                                        );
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



                            if (!in_array($department, $departments, true))



                                throw new RuntimeException('Invalid Department. Allowed: ' . implode(', ', $departments));



                            if ($employeeRole === '')



                                throw new RuntimeException('Employee Role is required.');



                            if (!in_array($status, $statuses, true))



                                throw new RuntimeException('Invalid Status. Allowed: ' . implode(', ', $statuses));



                            $managerRole = $newManagerCreated ? 'manager' : (string)($manager['role'] ?? '');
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



    <p class="muted">Upload a CSV UTF-8 file. New Manager accounts, TLs and Processes are created automatically.



        Existing employees are matched by EMP Code and updated; new EMP Codes are inserted.</p>



    <div class="alert alert-light border">



        <strong>Automatic master creation:</strong> New Managers are created with role employee and login disabled



        (is_active=0). Admin must manually activate the account and change its role to manager. TL and Process are



        created and linked automatically. Existing Process assigned to another TL is not reassigned. Floor Code and



        Block Code must already exist in Master Management.



    </div>



    <a class="btn btn-outline-primary btn-sm mb-3" href="templates/employee_upload_template.csv">Download CSV



        Template</a>



    <form method="post" enctype="multipart/form-data">



        <?= csrf_field() ?>



        <input class="form-control mb-2" type="file" name="file" accept=".csv,text/csv" required>



        <small class="text-muted d-block mb-3">Manager Name and Manager Email are required. TL is optional. Floor Code and Block Code are mandatory and must exist in Master Management. Seat Number, System Expertise and Destinations are optional. Status must be Working, Bench, Training (Training Manager only), or Resigned. Excel workbook ko CSV UTF-8 format mein save karein.</small>



        <button class="btn btn-primary" type="submit">Upload and Process</button>



    </form>



    <?php if ($message): ?>



        <div class="alert alert-<?= e($messageType) ?> mt-3" style="white-space:pre-line"><?= e($message) ?></div>



    <?php endif; ?>



</div>



<?php layout_footer(); ?>
