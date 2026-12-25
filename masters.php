<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin', 'hr', 'approver']);

$msg = '';
$kind = '';
$user = current_user();
$canManageMasterStatus = user_has_any_role(['admin', 'super_admin']);
$selectedManager = (int)($_POST['manager_id'] ?? 0);

// Central dropdown masters used by the New Employee form.
$pdo->exec("CREATE TABLE IF NOT EXISTS designation_master (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    designation_name VARCHAR(150) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_designation_name (designation_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS department_master (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    department_name VARCHAR(150) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_department_name (department_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS employee_role_master (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(150) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_employee_role_name (role_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function loadActiveReportingManagers(PDO $pdo): array {
    return $pdo->query("SELECT id, name, email, role FROM users WHERE role IN ('manager','training_manager') AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
}

function validateTlManager(PDO $pdo, int $tlId, int $managerId): bool {
    $q = $pdo->prepare("SELECT COUNT(*) FROM tl_master WHERE id=? AND manager_id=?");
    $q->execute([$tlId, $managerId]);
    return (int)$q->fetchColumn() > 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'process') {
            $processName = trim($_POST['process_name'] ?? '');
            $processCode = strtoupper(trim($_POST['process_code'] ?? ''));
            $tlId = (int)($_POST['tl_id'] ?? 0);
            if ($processName === '' || $processCode === '' || !$tlId) {
                throw new RuntimeException('Process name, code and TL are required.');
            }
            $tlCheck = $pdo->prepare("SELECT COUNT(*) FROM tl_master WHERE id=? AND is_active=1 AND manager_id IS NOT NULL");
            $tlCheck->execute([$tlId]);
            if (!(int)$tlCheck->fetchColumn()) {
                throw new RuntimeException('Selected TL must have an active Reporting Manager.');
            }

            $duplicateProcess = $pdo->prepare("
                SELECT COUNT(*) FROM process_master
                WHERE UPPER(TRIM(process_name))=UPPER(TRIM(?))
                   OR UPPER(TRIM(process_code))=UPPER(TRIM(?))
            ");
            $duplicateProcess->execute([$processName, $processCode]);
            if ((int)$duplicateProcess->fetchColumn() > 0) {
                throw new RuntimeException('This Process Name or Process Code already exists. Use Assign Existing Process to Another TL to add another TL assignment.');
            }

            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO process_master(process_name, process_code) VALUES(?,?)")
                ->execute([$processName, $processCode]);
            $processId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO tl_process_mapping(tl_id, process_id) VALUES(?,?)")
                ->execute([$tlId, $processId]);
            $pdo->commit();

            $msg = 'Process created and assigned to the selected TL.';
            $kind = 'success';

        } elseif ($action === 'edit_process') {
            $processId = (int)($_POST['process_id'] ?? 0);
            $processName = trim($_POST['process_name'] ?? '');
            $processCode = strtoupper(trim($_POST['process_code'] ?? ''));
            if (!$processId || $processName === '' || $processCode === '') {
                throw new RuntimeException('Process name and code are required.');
            }
            $pdo->prepare("UPDATE process_master SET process_name=?, process_code=? WHERE id=?")
                ->execute([$processName, $processCode, $processId]);
            $msg = 'Existing process updated successfully. Its TL assignments have been retained.';
            $kind = 'success';

        } elseif ($action === 'manager') {
            $name = trim($_POST['manager_name'] ?? '');
            $email = trim($_POST['manager_email'] ?? '');
            $password = $_POST['manager_password'] ?? '';
            $newRole = (string)($_POST['manager_role'] ?? 'manager');
            if (!in_array($newRole, ['manager','training_manager'], true)) {
                throw new RuntimeException('Select a valid account role.');
            }
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid Manager / Training Manager name and email.');
            }
            if (strlen($password) < 12) {
                throw new RuntimeException('Manager password must contain at least 12 characters.');
            }
            $pdo->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)")
                ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $newRole]);
            $msg = $newRole === 'training_manager' ? 'Training Manager account created successfully.' : 'Manager account created successfully.';
            $kind = 'success';

        } elseif ($action === 'tl') {
            $tlName = trim($_POST['tl_name'] ?? '');
            $managerId = (int)($_POST['tl_manager_id'] ?? 0);
            if ($tlName === '' || !$managerId) {
                throw new RuntimeException('TL name and Reporting Manager are required.');
            }
            $q = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id=? AND role IN ('manager','training_manager') AND is_active=1");
            $q->execute([$managerId]);
            if (!(int)$q->fetchColumn()) {
                throw new RuntimeException('Please select a valid active Manager.');
            }
            // TL names must be unique across the company (case/space insensitive).
            $duplicateTl = $pdo->prepare("
                SELECT id FROM tl_master
                WHERE LOWER(TRIM(tl_name)) = LOWER(TRIM(?))
                LIMIT 1
            ");
            $duplicateTl->execute([$tlName]);
            if ($duplicateTl->fetchColumn()) {
                throw new RuntimeException('This TL name already exists. Edit the existing TL instead of creating it again.');
            }

            $pdo->prepare("INSERT INTO tl_master(tl_name,manager_id) VALUES(?,?)")
                ->execute([$tlName, $managerId]);
            $msg = 'TL created and linked to the selected Manager.';
            $kind = 'success';

        } elseif ($action === 'edit_tl') {
            $tlId = (int)($_POST['tl_id'] ?? 0);
            $tlName = trim($_POST['tl_name'] ?? '');
            $managerId = (int)($_POST['tl_manager_id'] ?? 0);
            if (!$tlId || $tlName === '' || !$managerId) {
                throw new RuntimeException('TL name and Reporting Manager are required.');
            }
            $managerCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id=? AND role IN ('manager','training_manager') AND is_active=1");
            $managerCheck->execute([$managerId]);
            if (!(int)$managerCheck->fetchColumn()) {
                throw new RuntimeException('Please select a valid active Manager.');
            }
            $duplicateTl = $pdo->prepare("
                SELECT id FROM tl_master
                WHERE LOWER(TRIM(tl_name)) = LOWER(TRIM(?)) AND id <> ?
                LIMIT 1
            ");
            $duplicateTl->execute([$tlName, $tlId]);
            if ($duplicateTl->fetchColumn()) {
                throw new RuntimeException('Another TL already has this name. TL names must be unique.');
            }
            // Reassign the complete TL structure in one transaction.
            // Process links remain attached to this tl_id and therefore follow
            // the TL automatically. Employee rows also store manager_id, so
            // update them here to keep All Employees and team filters in sync.
            $pdo->beginTransaction();
            try {
                $oldTlStmt = $pdo->prepare(
                    "SELECT tl_name FROM tl_master WHERE id=? FOR UPDATE"
                );
                $oldTlStmt->execute([$tlId]);
                $oldTlName = $oldTlStmt->fetchColumn();

                if ($oldTlName === false) {
                    throw new RuntimeException('Selected TL was not found.');
                }

                $pdo->prepare(
                    "UPDATE tl_master SET tl_name=?, manager_id=? WHERE id=?"
                )->execute([$tlName, $managerId, $tlId]);

                $employeeUpdate = $pdo->prepare("
                    UPDATE employees
                    SET manager_id = ?,
                        tl_name = ?
                    WHERE LOWER(TRIM(COALESCE(tl_name,''))) = LOWER(TRIM(?))
                ");
                $employeeUpdate->execute([$managerId, $tlName, (string)$oldTlName]);
                $movedEmployeeCount = $employeeUpdate->rowCount();

                $pdo->commit();
            } catch (Throwable $updateError) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $updateError;
            }

            $msg = 'TL reporting Manager updated successfully. '
                . $movedEmployeeCount . ' employee record(s) reassigned. '
                . 'All processes linked to this TL remain assigned and now report under the new Manager.';
            $kind = 'success';

        } elseif ($action === 'toggle_tl_status') {
            if (!$canManageMasterStatus) {
                throw new RuntimeException('Only Admin and Super Admin can change TL status.');
            }
            $tlId = (int)($_POST['tl_id'] ?? 0);
            $newStatus = (int)($_POST['is_active'] ?? -1);
            if (!$tlId || !in_array($newStatus, [0, 1], true)) {
                throw new RuntimeException('Invalid TL status request.');
            }
            $pdo->prepare("UPDATE tl_master SET is_active=? WHERE id=?")->execute([$newStatus, $tlId]);
            $msg = 'TL status updated to ' . ($newStatus ? 'Active' : 'Inactive') . '.';
            $kind = 'success';

        } elseif ($action === 'toggle_process_status') {
            if (!$canManageMasterStatus) {
                throw new RuntimeException('Only Admin and Super Admin can change Process status.');
            }
            $processId = (int)($_POST['process_id'] ?? 0);
            $newStatus = (int)($_POST['is_active'] ?? -1);
            if (!$processId || !in_array($newStatus, [0, 1], true)) {
                throw new RuntimeException('Invalid Process status request.');
            }
            $pdo->prepare("UPDATE process_master SET is_active=? WHERE id=?")->execute([$newStatus, $processId]);
            $msg = 'Process status updated to ' . ($newStatus ? 'Active' : 'Inactive') . '.';
            $kind = 'success';

        } elseif ($action === 'delete_tl') {
            if (!$canManageMasterStatus) throw new RuntimeException('Only Admin and Super Admin can delete TL records.');
            $tlId = (int)($_POST['tl_id'] ?? 0);
            if (!$tlId) {
                throw new RuntimeException('Invalid TL selected.');
            }
            $q = $pdo->prepare("SELECT id,tl_name FROM tl_master WHERE id=?");
            $q->execute([$tlId]);
            $tl = $q->fetch(PDO::FETCH_ASSOC);
            if (!$tl) {
                throw new RuntimeException('TL not found.');
            }

            $q = $pdo->prepare("SELECT COUNT(*) FROM tl_process_mapping WHERE tl_id=?");
            $q->execute([$tlId]);
            if ((int)$q->fetchColumn() > 0) {
                throw new RuntimeException('Cannot delete this TL because processes are assigned to it. Shift or unassign its processes first.');
            }

            $q = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE LOWER(TRIM(COALESCE(tl_name,'')))=LOWER(TRIM(?)) OR LOWER(TRIM(name))=LOWER(TRIM(?))");
            $q->execute([$tl['tl_name'], $tl['tl_name']]);
            if ((int)$q->fetchColumn() > 0) {
                throw new RuntimeException('Cannot delete this TL because employees are assigned to it. Move those employees to another TL first.');
            }

            $pdo->prepare("DELETE FROM tl_master WHERE id=?")->execute([$tlId]);
            $msg = 'TL deleted successfully.';
            $kind = 'success';

        } elseif ($action === 'delete_process') {
            if (!$canManageMasterStatus) throw new RuntimeException('Only Admin and Super Admin can delete Process records.');
            $processId = (int)($_POST['process_id'] ?? 0);
            if (!$processId) {
                throw new RuntimeException('Invalid Process selected.');
            }
            $q = $pdo->prepare("SELECT id,process_name FROM process_master WHERE id=?");
            $q->execute([$processId]);
            $process = $q->fetch(PDO::FETCH_ASSOC);
            if (!$process) {
                throw new RuntimeException('Process not found.');
            }

            $q = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE LOWER(TRIM(process_name))=LOWER(TRIM(?))");
            $q->execute([$process['process_name']]);
            if ((int)$q->fetchColumn() > 0) {
                throw new RuntimeException('Cannot delete this Process because employees are assigned to it. Move those employees to another Process first.');
            }

            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM tl_process_mapping WHERE process_id=?")->execute([$processId]);
            $pdo->prepare("DELETE FROM process_master WHERE id=?")->execute([$processId]);
            $pdo->commit();
            $msg = 'Process and its TL mapping deleted successfully.';
            $kind = 'success';

        } elseif ($action === 'assign_existing') {
            $tlId = (int)($_POST['tl_id'] ?? 0);
            $processId = (int)($_POST['process_id'] ?? 0);
            if (!$tlId || !$processId) {
                throw new RuntimeException('Select TL and Process.');
            }

            $tlCheck = $pdo->prepare("SELECT COUNT(*) FROM tl_master WHERE id=? AND is_active=1 AND manager_id IS NOT NULL");
            $tlCheck->execute([$tlId]);
            if (!(int)$tlCheck->fetchColumn()) {
                throw new RuntimeException('Selected TL must have an active Reporting Manager.');
            }

            // A Process may be assigned to many TLs; a TL may handle many Processes.
            $pdo->beginTransaction();
            $processLock = $pdo->prepare("SELECT id FROM process_master WHERE id=? AND is_active=1 FOR UPDATE");
            $processLock->execute([$processId]);
            if (!$processLock->fetchColumn()) {
                throw new RuntimeException('Selected active Process does not exist.');
            }

            $pairCheck = $pdo->prepare("SELECT id FROM tl_process_mapping WHERE tl_id=? AND process_id=? LIMIT 1");
            $pairCheck->execute([$tlId, $processId]);
            if ($pairCheck->fetchColumn()) {
                throw new RuntimeException('This Process is already assigned to the selected TL.');
            }

            $pdo->prepare("INSERT INTO tl_process_mapping(tl_id,process_id) VALUES(?,?)")
                ->execute([$tlId, $processId]);
            $pdo->commit();
            $msg = 'Process assigned successfully. Other TL assignments for this Process have been retained.';
            $kind = 'success';

        } elseif ($action === 'remove_mapping') {
            $mappingId = (int)($_POST['mapping_id'] ?? 0);
            if (!$mappingId) throw new RuntimeException('Invalid Process mapping selected.');

            $q = $pdo->prepare("
                SELECT m.id,m.tl_id,m.process_id,t.tl_name,p.process_name,p.process_code,t.manager_id
                FROM tl_process_mapping m
                JOIN tl_master t ON t.id=m.tl_id
                JOIN process_master p ON p.id=m.process_id
                WHERE m.id=?
            ");
            $q->execute([$mappingId]);
            $mapping = $q->fetch(PDO::FETCH_ASSOC);
            if (!$mapping) throw new RuntimeException('Process mapping not found.');

            $employeeCheck = $pdo->prepare("
                SELECT COUNT(*) FROM employees e
                WHERE e.manager_id=?
                  AND (LOWER(TRIM(COALESCE(e.tl_name,'')))=LOWER(TRIM(?)) OR LOWER(TRIM(e.name))=LOWER(TRIM(?)))
                  AND ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(?))
                       OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(?))))
            ");
            $employeeCheck->execute([(int)$mapping['manager_id'], $mapping['tl_name'], $mapping['tl_name'], $mapping['process_code'], $mapping['process_name']]);
            if ((int)$employeeCheck->fetchColumn() > 0) {
                throw new RuntimeException('Employees are still assigned to this TL + Process combination. Reassign those employees before removing this mapping.');
            }

            $pdo->prepare("DELETE FROM tl_process_mapping WHERE id=?")->execute([$mappingId]);
            $msg = 'Selected TL + Process assignment removed. Other TL assignments are unchanged.';
            $kind = 'success';

        } elseif (in_array($action, ['department', 'employee_role'], true)) {
            $isDepartment = $action === 'department';
            $name = trim((string)($_POST[$isDepartment ? 'department_name' : 'employee_role_name'] ?? ''));
            if ($name === '') throw new RuntimeException(($isDepartment ? 'Department' : 'Employee Role') . ' name is required.');
            if (mb_strlen($name) > 150) throw new RuntimeException('Name cannot exceed 150 characters.');
            $table = $isDepartment ? 'department_master' : 'employee_role_master';
            $column = $isDepartment ? 'department_name' : 'role_name';
            $check = $pdo->prepare("SELECT id,is_active FROM {$table} WHERE LOWER(TRIM({$column}))=LOWER(TRIM(?)) LIMIT 1");
            $check->execute([$name]);
            $existing = $check->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ((int)$existing['is_active'] === 1) throw new RuntimeException('This value already exists and is active.');
                $pdo->prepare("UPDATE {$table} SET is_active=1 WHERE id=?")->execute([(int)$existing['id']]);
                $msg = 'Existing value reactivated successfully.';
            } else {
                $pdo->prepare("INSERT INTO {$table}({$column}) VALUES(?)")->execute([$name]);
                $msg = ($isDepartment ? 'Department' : 'Employee Role') . ' added to Master Management successfully.';
            }
            $kind = 'success';

        } elseif (in_array($action, ['toggle_department_status', 'toggle_employee_role_status'], true)) {
            if (!$canManageMasterStatus) throw new RuntimeException('Only Admin and Super Admin can change this master status.');
            $isDepartment = $action === 'toggle_department_status';
            $idField = $isDepartment ? 'department_id' : 'employee_role_id';
            $table = $isDepartment ? 'department_master' : 'employee_role_master';
            $masterId = (int)($_POST[$idField] ?? 0);
            $newStatus = (int)($_POST['is_active'] ?? -1);
            if (!$masterId || !in_array($newStatus, [0, 1], true)) throw new RuntimeException('Invalid master status request.');
            $pdo->prepare("UPDATE {$table} SET is_active=? WHERE id=?")->execute([$newStatus, $masterId]);
            $msg = 'Master status updated to ' . ($newStatus ? 'Active' : 'Inactive') . '.';
            $kind = 'success';

        } elseif ($action === 'designation') {
            $designationName = trim((string)($_POST['designation_name'] ?? ''));
            if ($designationName === '') {
                throw new RuntimeException('Designation name is required.');
            }
            if (mb_strlen($designationName) > 150) {
                throw new RuntimeException('Designation name cannot exceed 150 characters.');
            }
            $check = $pdo->prepare("SELECT id,is_active FROM designation_master WHERE LOWER(TRIM(designation_name))=LOWER(TRIM(?)) LIMIT 1");
            $check->execute([$designationName]);
            $existingDesignation = $check->fetch(PDO::FETCH_ASSOC);
            if ($existingDesignation) {
                if ((int)$existingDesignation['is_active'] === 1) {
                    throw new RuntimeException('This designation already exists and is active.');
                }
                $pdo->prepare("UPDATE designation_master SET is_active=1 WHERE id=?")->execute([(int)$existingDesignation['id']]);
                $msg = 'Existing designation reactivated successfully.';
            } else {
                $pdo->prepare("INSERT INTO designation_master(designation_name) VALUES(?)")->execute([$designationName]);
                $msg = 'Designation added to Master Management successfully.';
            }
            $kind = 'success';

        } elseif ($action === 'toggle_designation_status') {
            if (!$canManageMasterStatus) {
                throw new RuntimeException('Only Admin and Super Admin can change Designation status.');
            }
            $designationId = (int)($_POST['designation_id'] ?? 0);
            $newStatus = (int)($_POST['is_active'] ?? -1);
            if (!$designationId || !in_array($newStatus, [0, 1], true)) {
                throw new RuntimeException('Invalid designation status request.');
            }
            $pdo->prepare("UPDATE designation_master SET is_active=? WHERE id=?")->execute([$newStatus, $designationId]);
            $msg = 'Designation status updated to ' . ($newStatus ? 'Active' : 'Inactive') . '.';
            $kind = 'success';

        } elseif ($action === 'floor') {
            $floorCode = strtoupper(trim($_POST['floor_code'] ?? ''));
            $blocksInput = strtoupper(trim($_POST['blocks'] ?? ''));
            if ($floorCode === '' || $blocksInput === '') {
                throw new RuntimeException('Floor Code and Blocks are required.');
            }
            // Keep the existing NOT NULL floor_name column compatible; use the code internally.
            $floorName = $floorCode;
            $blocks = preg_split('/[,;\\s]+/', $blocksInput, -1, PREG_SPLIT_NO_EMPTY);
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO floor_master(floor_code,floor_name) VALUES(?,?)")->execute([$floorCode, $floorName]);
            $floorId = (int)$pdo->lastInsertId();
            foreach (array_unique($blocks) as $blockCode) {
                $pdo->prepare("INSERT INTO floor_blocks(floor_id,block_code) VALUES(?,?)")->execute([$floorId, $blockCode]);
            }
            $pdo->commit();
            $msg = 'Floor and blocks added successfully.';
            $kind = 'success';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Keep technical details in the PHP error log; do not expose SQL/schema
        // information in the browser. Expected validation messages remain visible.
        error_log(
            '[UNIRE RMS masters.php] action=' . (string)$action .
            ' error=' . $e->getMessage() .
            ' file=' . $e->getFile() .
            ' line=' . $e->getLine()
        );

        $msg = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to save this change. The technical error has been recorded in the PHP error log. Please check the latest [UNIRE RMS masters.php] entry.';
        $kind = 'danger';
    }
}

$processes = $pdo->query("SELECT id,process_name,process_code,is_active FROM process_master ORDER BY process_name")->fetchAll(PDO::FETCH_ASSOC);
$designations = $pdo->query("SELECT id,designation_name,is_active FROM designation_master ORDER BY designation_name")->fetchAll(PDO::FETCH_ASSOC);
$departments = $pdo->query("SELECT id,department_name,is_active FROM department_master ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);
$employeeRoles = $pdo->query("SELECT id,role_name,is_active FROM employee_role_master ORDER BY role_name")->fetchAll(PDO::FETCH_ASSOC);
$managers = loadActiveReportingManagers($pdo);
$tls = $pdo->query("
    SELECT t.id,t.tl_name,t.manager_id,t.is_active,u.name AS manager_name
    FROM tl_master t
    LEFT JOIN users u ON u.id=t.manager_id
    ORDER BY u.name,t.tl_name
")->fetchAll(PDO::FETCH_ASSOC);
$floors = $pdo->query("
    SELECT f.*,GROUP_CONCAT(b.block_code ORDER BY b.block_code SEPARATOR ', ') blocks
    FROM floor_master f
    LEFT JOIN floor_blocks b ON b.floor_id=f.id
    GROUP BY f.id
    ORDER BY f.floor_code
")->fetchAll(PDO::FETCH_ASSOC);

$mappingRows = $pdo->query("
    SELECT m.id AS mapping_id,p.id AS process_id,p.process_name,p.process_code,
           t.id AS tl_id,t.tl_name,u.id AS manager_id,u.name AS manager_name
    FROM tl_process_mapping m
    INNER JOIN process_master p ON p.id=m.process_id
    INNER JOIN tl_master t ON t.id=m.tl_id
    LEFT JOIN users u ON u.id=t.manager_id
    ORDER BY u.name,t.tl_name,p.process_name
")->fetchAll(PDO::FETCH_ASSOC);

layout_header('Master Management');
?>
<?php if ($msg): ?>
    <div class="alert alert-<?= e($kind) ?>"><?= e($msg) ?></div>
<?php endif; ?>

<div class="content-card mb-3">
    <h5 class="section-heading">Manager → TL → Process Link Manager</h5>
    <p class="text-muted small mb-0">
        One Manager can have multiple TLs. Create each TL under its Manager. When assigning a Process, select only the TL;
        the Manager is automatically taken from that TL's reporting relationship. A Process can be assigned to multiple TLs; each TL reports to one Manager and can handle multiple Processes.
    </p>
</div>

<div class="row g-3">
    <div class="col-xl-6">
        <div class="content-card h-100">
            <h5 class="section-heading">Add New Process + Assign TL</h5>
            <form method="post" class="row g-2 mb-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="process">
                <div class="col-md-6">
                    <label class="form-label">Process Name</label>
                    <input class="form-control" name="process_name" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Process Code</label>
                    <input class="form-control" name="process_code" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Assign to TL</label>
                    <select class="form-select" name="tl_id" data-tl-only="new-process" required>
                        <option value="">Select TL</option>
                        <?php foreach ($tls as $t): ?>
                            <option value="<?= (int)$t['id'] ?>" data-manager="<?= e($t['manager_name'] ?? '') ?>">
                                <?= e($t['tl_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Manager (Automatic)</label>
                    <input class="form-control" data-manager-display="new-process" placeholder="Auto from selected TL" readonly>
                </div>
                <div class="col-12"><button class="btn btn-primary">Create Process & Assign</button></div>
            </form>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="content-card h-100">
            <h5 class="section-heading">Assign Existing Process to Another TL</h5>
            <form method="post" class="row g-2">
                <?= csrf_field() ?><input type="hidden" name="action" value="assign_existing">
                <div class="col-md-6">
                    <label class="form-label">Select TL</label>
                    <select class="form-select" name="tl_id" data-tl-only="add-existing" required>
                        <option value="">Select TL</option>
                        <?php foreach ($tls as $t): ?>
                            <option value="<?= (int)$t['id'] ?>" data-manager="<?= e($t['manager_name'] ?? '') ?>">
                                <?= e($t['tl_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Manager (Automatic)</label>
                    <input class="form-control" data-manager-display="add-existing" placeholder="Auto from selected TL" readonly>
                </div>
                <div class="col-12">
                    <label class="form-label">Existing Process (multiple TL assignments allowed)</label>
                    <select class="form-select" name="process_id" required>
                        <option value="">Select Process</option>
                        <?php foreach ($processes as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= e($p['process_name']) ?> (<?= e($p['process_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12"><button class="btn btn-outline-primary">Add Process Link</button></div>
            </form>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="content-card h-100">
            <h5 class="section-heading">Add New Manager / Training Manager</h5>
            <form method="post" class="row g-2">
                <?= csrf_field() ?><input type="hidden" name="action" value="manager">
                <div class="col-md-6"><label class="form-label">Manager Name</label><input class="form-control" name="manager_name" required></div>
                <div class="col-md-6"><label class="form-label">Manager Email / Login</label><input class="form-control" type="email" name="manager_email" required></div>
                <div class="col-md-6"><label class="form-label">Account Role</label><select class="form-select" name="manager_role" required><option value="manager">Manager</option><option value="training_manager">Training Manager</option></select></div>
                <div class="col-md-8"><label class="form-label">Temporary Password (12+ characters)</label><input class="form-control" type="password" name="manager_password" minlength="12" required></div>
                <div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary w-100">Create Account</button></div>
            </form>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="content-card h-100">
            <h5 class="section-heading">Add New TL + Assign Manager</h5>
            <form method="post" class="row g-2">
                <?= csrf_field() ?><input type="hidden" name="action" value="tl">
                <div class="col-md-6"><label class="form-label">TL Name</label><input class="form-control" name="tl_name" required></div>
                <div class="col-md-6">
                    <label class="form-label">Reporting Manager</label>
                    <select class="form-select" name="tl_manager_id" required>
                        <option value="">Select Manager</option>
                        <?php foreach ($managers as $m): ?>
                            <option value="<?= (int)$m['id'] ?>">
                                                <?= e($m['name']) ?> (<?= $m['role'] === 'training_manager' ? 'Training Manager' : 'Manager' ?>)
                                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12"><button class="btn btn-primary">Create TL</button></div>
            </form>
        </div>
    </div>

    <div class="col-12">
        <div class="content-card">
            <details>
                <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
                    <span>
                        <strong class="section-heading mb-0">Current Manager – TL – Process Mapping</strong>
                        <small class="text-muted d-block">Click to view all Manager, TL and Process assignments.</small>
                    </span>
                    <span class="badge bg-info text-dark"><?= count($mappingRows) ?> Mappings</span>
                </summary>
                <div class="table-responsive master-table mt-3">
                    <table class="table table-sm table-hover align-middle">
                        <thead><tr><th>Manager</th><th>TL</th><th>Process</th><th>Process Code</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php if (!$mappingRows): ?>
                            <tr><td colspan="5" class="text-center text-muted">No process assignments found.</td></tr>
                        <?php else: foreach ($mappingRows as $r): ?>
                            <tr>
                                <td><?= e($r['manager_name'] ?? 'Not assigned') ?></td>
                                <td><?= e($r['tl_name']) ?></td>
                                <td><?= e($r['process_name']) ?></td>
                                <td><?= e($r['process_code']) ?></td>
                                <td>
                                    <form method="post" onsubmit="return confirm('Remove only this TL + Process assignment? Other TL assignments will remain unchanged.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="remove_mapping">
                                        <input type="hidden" name="mapping_id" value="<?= (int)$r['mapping_id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Remove Link</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="content-card h-100">
            <details>
                <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
                    <span>
                        <strong class="section-heading mb-0">Process Master</strong>
                        <small class="text-muted d-block">Click to view and edit process names and codes.</small>
                    </span>
                    <span class="badge bg-info text-dark"><?= count($processes) ?> Processes</span>
                </summary>
                <div class="table-responsive master-table mt-3">
                <table class="table table-sm table-hover align-middle">
                    <thead><tr><th>Process Name</th><th>Process Code</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php foreach ($processes as $p): ?>
                        <?php $editFormId = 'edit-process-' . (int)$p['id']; ?>
                        <tr>
                            <td class="align-middle">
                                <form id="<?= e($editFormId) ?>" method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="edit_process">
                                    <input type="hidden" name="process_id" value="<?= (int)$p['id'] ?>">
                                </form>
                                <input form="<?= e($editFormId) ?>" class="form-control form-control-sm"
                                       name="process_name" value="<?= e($p['process_name']) ?>" required>
                            </td>
                            <td class="align-middle">
                                <input form="<?= e($editFormId) ?>" class="form-control form-control-sm"
                                       name="process_code" value="<?= e($p['process_code']) ?>" required>
                            </td>
                            <td class="align-middle text-nowrap">
                                <span class="badge <?= (int)$p['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int)$p['is_active'] ? 'Active' : 'Inactive' ?></span>
                            </td>
                            <td class="align-middle">
                                <div class="d-flex flex-wrap gap-1">
                                    <button form="<?= e($editFormId) ?>" class="btn btn-sm btn-outline-primary" type="submit">Save Edit</button>
                                    <?php if ($canManageMasterStatus): ?>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Change this Process status?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_process_status">
                                            <input type="hidden" name="process_id" value="<?= (int)$p['id'] ?>">
                                            <input type="hidden" name="is_active" value="<?= (int)$p['is_active'] ? 0 : 1 ?>">
                                            <button class="btn btn-sm <?= (int)$p['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>" type="submit"><?= (int)$p['is_active'] ? 'Set Inactive' : 'Set Active' ?></button>
                                        </form>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this Process and its TL mapping? This is allowed only when no employees are assigned to it.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_process">
                                            <input type="hidden" name="process_id" value="<?= (int)$p['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </details>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="content-card h-100">
            <details>
                <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
                    <span>
                        <strong class="section-heading mb-0">Manager & TL Master</strong>
                        <small class="text-muted d-block">Click to view and edit TL names and reporting Managers.</small>
                    </span>
                    <span class="badge bg-info text-dark"><?= count($tls) ?> TLs</span>
                </summary>
                <div class="table-responsive master-table mt-3">
            <div class="table-responsive master-table">
                <table class="table table-sm table-hover align-middle">
                    <thead><tr><th>TL Name</th><th>Reporting Manager</th><th>Status</th><th style="min-width:300px">Action</th></tr></thead>
                    <tbody>
                    <?php foreach ($tls as $t): ?>
                        <?php $tlEditFormId = 'edit-tl-' . (int)$t['id']; ?>
                        <tr>
                            <td>
                                <form id="<?= e($tlEditFormId) ?>" method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="edit_tl">
                                    <input type="hidden" name="tl_id" value="<?= (int)$t['id'] ?>">
                                </form>
                                <input form="<?= e($tlEditFormId) ?>" class="form-control form-control-sm"
                                       name="tl_name" value="<?= e($t['tl_name']) ?>" required>
                            </td>
                            <td>
                                <select form="<?= e($tlEditFormId) ?>" class="form-select form-select-sm"
                                        name="tl_manager_id" required>
                                    <option value="">Select Manager</option>
                                    <?php foreach ($managers as $m): ?>
                                        <option value="<?= (int)$m['id'] ?>"
                                            <?= (int)$t['manager_id'] === (int)$m['id'] ? 'selected' : '' ?>>
                                            <?= e($m['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="text-nowrap">
                                <span class="badge <?= (int)$t['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int)$t['is_active'] ? 'Active' : 'Inactive' ?></span>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <button form="<?= e($tlEditFormId) ?>" class="btn btn-sm btn-outline-primary" type="submit">Save Edit</button>
                                    <?php if ($canManageMasterStatus): ?>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Change this TL status?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_tl_status">
                                            <input type="hidden" name="tl_id" value="<?= (int)$t['id'] ?>">
                                            <input type="hidden" name="is_active" value="<?= (int)$t['is_active'] ? 0 : 1 ?>">
                                            <button class="btn btn-sm <?= (int)$t['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>" type="submit"><?= (int)$t['is_active'] ? 'Set Inactive' : 'Set Active' ?></button>
                                        </form>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this TL? Deletion is blocked if processes or employees are assigned.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_tl">
                                            <input type="hidden" name="tl_id" value="<?= (int)$t['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$tls): ?>
                        <tr><td colspan="4" class="text-center text-muted">No TL records found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </details>
        </div>
    </div>

    <div class="col-12">
        <div class="row g-3">
            <?php
            $dropdownMasters = [
                ['title' => 'Designation Master', 'description' => 'Designations available in the New Employee form.', 'items' => $designations, 'name_key' => 'designation_name', 'id_key' => 'id', 'add_action' => 'designation', 'input_name' => 'designation_name', 'input_label' => 'New Designation', 'placeholder' => 'e.g. Lead Trainer', 'toggle_action' => 'toggle_designation_status', 'id_field' => 'designation_id', 'empty' => 'No designations found.'],
                ['title' => 'Department Master', 'description' => 'Departments available in the New Employee form.', 'items' => $departments, 'name_key' => 'department_name', 'id_key' => 'id', 'add_action' => 'department', 'input_name' => 'department_name', 'input_label' => 'New Department', 'placeholder' => 'e.g. Travel Operations', 'toggle_action' => 'toggle_department_status', 'id_field' => 'department_id', 'empty' => 'No departments found.'],
                ['title' => 'Employee Role Master', 'description' => 'Employee roles available in the New Employee form.', 'items' => $employeeRoles, 'name_key' => 'role_name', 'id_key' => 'id', 'add_action' => 'employee_role', 'input_name' => 'employee_role_name', 'input_label' => 'New Employee Role', 'placeholder' => 'e.g. Maker', 'toggle_action' => 'toggle_employee_role_status', 'id_field' => 'employee_role_id', 'empty' => 'No employee roles found.'],
            ];
            ?>
            <?php foreach ($dropdownMasters as $master): ?>
                <div class="col-xl-4 col-md-6">
                    <div class="content-card h-100">
                        <details>
                            <summary class="d-flex justify-content-between align-items-start gap-2"
                                     style="cursor:pointer;list-style:none;">
                                <span>
                                    <strong class="section-heading d-block mb-1"><?= e($master['title']) ?></strong>
                                    <small class="text-muted"><?= e($master['description']) ?></small>
                                </span>
                                <span class="badge bg-info text-dark text-nowrap">
                                    <?= count(array_filter($master['items'], static fn($item) => (int)$item['is_active'] === 1)) ?> Active
                                </span>
                            </summary>
                            <div class="mt-3">
                                <form method="post" class="mb-3">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="<?= e($master['add_action']) ?>">
                                    <label class="form-label"><?= e($master['input_label']) ?></label>
                                    <div class="input-group">
                                        <input class="form-control" name="<?= e($master['input_name']) ?>" maxlength="150" placeholder="<?= e($master['placeholder']) ?>" required>
                                        <button class="btn btn-primary" type="submit">Add</button>
                                    </div>
                                </form>
                                <div class="table-responsive master-table">
                                    <table class="table table-sm table-hover align-middle mb-0">
                                        <thead><tr><th>Name</th><th>Status</th><th>Action</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($master['items'] as $item): ?>
                                            <tr>
                                                <td><?= e($item[$master['name_key']]) ?></td>
                                                <td><span class="badge <?= (int)$item['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int)$item['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                                <td>
                                                    <?php if ($canManageMasterStatus): ?>
                                                        <form method="post" class="d-inline" onsubmit="return confirm('Change this master value status?');">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="<?= e($master['toggle_action']) ?>">
                                                            <input type="hidden" name="<?= e($master['id_field']) ?>" value="<?= (int)$item[$master['id_key']] ?>">
                                                            <input type="hidden" name="is_active" value="<?= (int)$item['is_active'] ? 0 : 1 ?>">
                                                            <button class="btn btn-sm <?= (int)$item['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>" type="submit"><?= (int)$item['is_active'] ? 'Inactive' : 'Activate' ?></button>
                                                        </form>
                                                    <?php else: ?><span class="text-muted small">Admin only</span><?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php if (!$master['items']): ?><tr><td colspan="3" class="text-center text-muted"><?= e($master['empty']) ?></td></tr><?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </details>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="col-12">
        <div class="content-card">
            <details>
                <summary class="d-flex justify-content-between align-items-center" style="cursor:pointer;list-style:none;">
                    <span>
                        <strong class="section-heading mb-0">Floor & Block Master</strong>
                        <small class="text-muted d-block">Click to add floors, manage blocks and view existing records.</small>
                    </span>
                    <span class="badge bg-info text-dark"><?= count($floors) ?> Floors</span>
                </summary>
                <div class="mt-3">
                    <h6 class="mb-2">Add Floor & Blocks</h6>
            <p class="small text-muted mb-2">Example: Floor Code <b>NB1F</b>, Blocks <b>A, B, C, D</b>.</p>
            <form method="post" class="row g-2 mb-3" id="floorForm" novalidate>
                <?= csrf_field() ?><input type="hidden" name="action" value="floor">
                <div class="col-md-4"><label class="form-label">Floor Code</label><input class="form-control" name="floor_code" id="floorCode" placeholder="NB1F"></div>
                <div class="col-md-8"><label class="form-label">Blocks (comma separated)</label><input class="form-control" name="blocks" id="floorBlocks" placeholder="A, B, C, D"></div>
                <div class="col-12"><button class="btn btn-primary">Add Floor & Blocks</button></div>
            </form>
            <div class="table-responsive master-table">
                <table class="table table-sm"><thead><tr><th>Floor Code</th><th>Blocks</th></tr></thead><tbody>
                <?php foreach ($floors as $f): ?>
                    <tr><td><?= e($f['floor_code']) ?></td><td><?= e($f['blocks'] ?? '') ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </div>
                </div>
            </details>
        </div>
    </div>
</div>

<script>
(function () {
    document.querySelectorAll('[data-tl-only]').forEach(function (tlSelect) {
        const key = tlSelect.getAttribute('data-tl-only');
        const managerDisplay = document.querySelector('[data-manager-display="' + key + '"]');

        function updateManagerDisplay() {
            const selected = tlSelect.selectedOptions[0];
            managerDisplay.value = selected && selected.value
                ? (selected.dataset.manager || 'No Manager assigned')
                : '';
        }

        tlSelect.addEventListener('change', updateManagerDisplay);
        updateManagerDisplay();
    });

    const moveProcessSelect = document.getElementById('moveProcessSelect');
    const currentTlDisplay = document.getElementById('moveCurrentTlDisplay');
    const currentTlId = document.getElementById('moveCurrentTlId');

    const destinationTlSelect = document.querySelector('select[name="to_tl_id"]');

    function updateCurrentTlFromProcess() {
        if (!moveProcessSelect || !currentTlDisplay || !currentTlId) return;

        const processOption = moveProcessSelect.selectedOptions[0];
        const ownerId = processOption ? (processOption.dataset.currentTlId || '') : '';
        const ownerName = processOption ? (processOption.dataset.currentTlName || '') : '';

        currentTlId.value = ownerId;

        // Show the current TL name (not its numeric database ID).
        currentTlDisplay.innerHTML = '';
        const currentOption = document.createElement('option');
        currentOption.value = ownerId;
        currentOption.textContent = ownerName || (ownerId ? 'Current TL' : 'Auto from selected Process');
        currentTlDisplay.appendChild(currentOption);
        currentTlDisplay.value = ownerId;

        // A process cannot be shifted to its existing owner.
        if (destinationTlSelect) {
            Array.from(destinationTlSelect.options).forEach(function (option) {
                if (!option.value) return;
                option.disabled = !!ownerId && option.value === ownerId;
                if (option.disabled && destinationTlSelect.value === option.value) {
                    destinationTlSelect.value = '';
                }
            });
            destinationTlSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    moveProcessSelect?.addEventListener('change', updateCurrentTlFromProcess);
    updateCurrentTlFromProcess();

    const shiftForm = moveProcessSelect?.closest('form');
    shiftForm?.addEventListener('submit', function (event) {
        if (!currentTlId.value) {
            event.preventDefault();
            alert('The selected Process does not have a TL assignment. Assign it to a TL before shifting.');
            moveProcessSelect.focus();
        }
    });

    const floorForm = document.getElementById('floorForm');
    floorForm?.addEventListener('submit', function (event) {
        const floorCode = document.getElementById('floorCode');
        const floorBlocks = document.getElementById('floorBlocks');
        if (!floorCode.value.trim()) {
            event.preventDefault();
            alert('Please enter Floor Code.');
            floorCode.focus();
            return;
        }
        if (!floorBlocks.value.trim()) {
            event.preventDefault();
            alert('Please enter Blocks, for example A,B,C,D.');
            floorBlocks.focus();
        }
    });
})();
</script>
<?php layout_footer(); ?>
