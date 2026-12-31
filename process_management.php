<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin', 'hr', 'approver']);

$user = current_user();
$currentRole = strtolower(trim((string)($user['role'] ?? '')));
$canManageAllocations = in_array($currentRole, ['admin', 'super_admin'], true);
$msg = '';
$kind = '';

$activeWhere = app_active_employee_sql('e') . "\n        AND LOWER(TRIM(COALESCE(e.status,''))) NOT IN ('resigned')\n        AND LOWER(TRIM(COALESCE(e.exit_case,''))) NOT IN ('resigned')";
$billableWhere = app_billable_employee_sql('e', 'u');
$nonBillableWhere = app_non_billable_employee_sql('e', 'u');
$managementResourceWhere = app_management_resource_sql('e', 'u');

$roleNorm = "LOWER(TRIM(COALESCE(e.employee_role,'')))";
$designationNorm = "LOWER(TRIM(COALESCE(e.designation,'')))";
$tlRoleCondition = "($roleNorm IN ('tl','team lead','team leader','handler') OR $designationNorm IN ('tl','team lead','team leader','handler'))";
$checkerRoleCondition = "(NOT ($tlRoleCondition) AND ($roleNorm IN ('checker','executive') OR $designationNorm IN ('checker','executive')))";
$makerRoleCondition = "(NOT ($tlRoleCondition) AND NOT ($checkerRoleCondition) AND $roleNorm='maker')";


// Store Approved Billable breakdown separately while retaining billable_target
// as the automatically calculated combined total for existing reports.
$targetColumns = [
    'approved_maker' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_checker' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_tl' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    'approved_mr' => 'INT UNSIGNED NOT NULL DEFAULT 0',
];
foreach ($targetColumns as $column => $definition) {
    $checkColumn = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'manager_process_resource_targets'
          AND COLUMN_NAME = ?
    ");
    $checkColumn->execute([$column]);
    if (!(int)$checkColumn->fetchColumn()) {
        $pdo->exec("ALTER TABLE manager_process_resource_targets ADD COLUMN `{$column}` {$definition}");
    }
}

// Preserve existing configured totals as Maker until the breakdown is edited.
$pdo->exec("
    UPDATE manager_process_resource_targets
    SET approved_maker = billable_target
    WHERE approved_maker = 0 AND approved_checker = 0
      AND approved_tl = 0 AND approved_mr = 0 AND billable_target > 0
");


// Resource planning audit trail and temporary/future allocation schedules.
$pdo->exec("
    CREATE TABLE IF NOT EXISTS manager_process_resource_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        manager_id INT UNSIGNED NOT NULL,
        process_id INT UNSIGNED NOT NULL,
        action_type VARCHAR(40) NOT NULL,
        previous_counts_json JSON NULL,
        new_counts_json JSON NULL,
        effective_from DATE NULL,
        effective_until DATE NULL,
        remarks VARCHAR(1000) NULL,
        changed_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pm_history_manager_process (manager_id, process_id),
        KEY idx_pm_history_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS manager_process_audit_trail (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_type VARCHAR(60) NOT NULL,
        event_title VARCHAR(255) NOT NULL,
        details TEXT NULL,
        manager_id INT UNSIGNED NULL,
        process_id INT UNSIGNED NULL,
        schedule_id BIGINT UNSIGNED NULL,
        before_data_json JSON NULL,
        after_data_json JSON NULL,
        performed_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pm_audit_created (created_at),
        KEY idx_pm_audit_type (event_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pmLogAudit = static function (
    PDO $pdo, string $eventType, string $title, string $details,
    ?int $managerId, ?int $processId, ?int $scheduleId,
    ?array $beforeData, ?array $afterData, ?int $actorId
): void {
    $stmt = $pdo->prepare("
        INSERT INTO manager_process_audit_trail
            (event_type,event_title,details,manager_id,process_id,schedule_id,
             before_data_json,after_data_json,performed_by)
        VALUES (?,?,?,?,?,?,?,?,?)
    ");
    $stmt->execute([
        $eventType, $title, $details, $managerId, $processId, $scheduleId,
        $beforeData === null ? null : json_encode($beforeData),
        $afterData === null ? null : json_encode($afterData),
        $actorId
    ]);
};

$pdo->exec("
    CREATE TABLE IF NOT EXISTS manager_process_resource_schedules (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        manager_id INT UNSIGNED NOT NULL,
        process_id INT UNSIGNED NOT NULL,
        previous_counts_json JSON NULL,
        planned_counts_json JSON NOT NULL,
        effective_from DATE NOT NULL,
        effective_until DATE NULL,
        remarks VARCHAR(1000) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        applied_at DATETIME NULL,
        completed_at DATETIME NULL,
        KEY idx_pm_schedule_due (status, effective_from),
        KEY idx_pm_schedule_manager_process (manager_id, process_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pmCurrentCounts = static function (PDO $pdo, int $managerId, int $processId): array {
    $stmt = $pdo->prepare("
        SELECT approved_maker, approved_checker, approved_tl, approved_mr
        FROM manager_process_resource_targets
        WHERE manager_id=? AND process_id=? LIMIT 1
    ");
    $stmt->execute([$managerId, $processId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'maker' => (int)($row['approved_maker'] ?? 0),
        'checker' => (int)($row['approved_checker'] ?? 0),
        'tl' => (int)($row['approved_tl'] ?? 0),
        'mr' => (int)($row['approved_mr'] ?? 0),
    ];
};

$pmWriteTarget = static function (PDO $pdo, int $managerId, int $processId, array $counts, int $actorId): void {
    $total = array_sum([
        (int)$counts['maker'], (int)$counts['checker'],
        (int)$counts['tl'], (int)$counts['mr']
    ]);
    if ($total === 0) {
        $stmt = $pdo->prepare("DELETE FROM manager_process_resource_targets WHERE manager_id=? AND process_id=?");
        $stmt->execute([$managerId, $processId]);
        return;
    }
    $stmt = $pdo->prepare("
        INSERT INTO manager_process_resource_targets
            (manager_id,process_id,billable_target,approved_maker,approved_checker,approved_tl,approved_mr,updated_by)
        VALUES (?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            billable_target=VALUES(billable_target),
            approved_maker=VALUES(approved_maker),
            approved_checker=VALUES(approved_checker),
            approved_tl=VALUES(approved_tl),
            approved_mr=VALUES(approved_mr),
            updated_by=VALUES(updated_by), updated_at=CURRENT_TIMESTAMP
    ");
    $stmt->execute([
        $managerId, $processId, $total,
        (int)$counts['maker'], (int)$counts['checker'],
        (int)$counts['tl'], (int)$counts['mr'], $actorId
    ]);
};

$pmLogHistory = static function (
    PDO $pdo, int $managerId, int $processId, string $action,
    ?array $before, ?array $after, ?string $from, ?string $until,
    string $remarks, ?int $actorId
): void {
    $stmt = $pdo->prepare("
        INSERT INTO manager_process_resource_history
            (manager_id,process_id,action_type,previous_counts_json,new_counts_json,
             effective_from,effective_until,remarks,changed_by)
        VALUES (?,?,?,?,?,?,?,?,?)
    ");
    $stmt->execute([
        $managerId, $processId, $action,
        $before === null ? null : json_encode($before),
        $after === null ? null : json_encode($after),
        $from, $until, $remarks, $actorId
    ]);
};

$pmNotify = static function (PDO $pdo, string $subject, string $body): void {
    if (!function_exists('app_bitrix_notify')) return;
    try {
        $recipients = $pdo->query("
            SELECT id FROM users
            WHERE is_active=1 AND role IN ('super_admin','admin')
        ")->fetchAll(PDO::FETCH_COLUMN);
        app_bitrix_notify($pdo, 'process_management_update', $subject, $body, array_map('intval', $recipients));
    } catch (Throwable $notifyError) {
        error_log('Process Management Bitrix notification: ' . $notifyError->getMessage());
    }
};

// Apply due scheduled allocations and automatically expire temporary allocations.
// Each transition is audited. If the page is not visited on the exact date, the
// due transition is applied on the next Process Management visit.
try {
    $today = date('Y-m-d');
    $dueSchedules = $pdo->query("
        SELECT * FROM manager_process_resource_schedules
        WHERE status='pending' AND effective_from <= CURDATE()
        ORDER BY effective_from, id
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($dueSchedules as $schedule) {
        $managerId = (int)$schedule['manager_id'];
        $processId = (int)$schedule['process_id'];
        $before = json_decode((string)($schedule['previous_counts_json'] ?? ''), true);
        $planned = json_decode((string)($schedule['planned_counts_json'] ?? ''), true);
        if (!is_array($before)) $before = ['maker'=>0,'checker'=>0,'tl'=>0,'mr'=>0];
        if (!is_array($planned)) continue;

        $pdo->beginTransaction();
        try {
            $pmWriteTarget($pdo, $managerId, $processId, $planned, (int)($schedule['created_by'] ?? 0));
            $pmLogHistory(
                $pdo, $managerId, $processId, 'scheduled_applied',
                $before, $planned, (string)$schedule['effective_from'],
                $schedule['effective_until'] ?: null,
                (string)($schedule['remarks'] ?? ''), null
            );
            $pmLogAudit(
                $pdo, 'schedule_applied', 'Scheduled resource change applied',
                'Scheduled resource allocation became effective automatically.',
                $managerId, $processId, (int)$schedule['id'],
                $before, $planned, null
            );
            $hasEnd = !empty($schedule['effective_until']);
            $isAlreadyExpired = $hasEnd && (string)$schedule['effective_until'] < $today;
            if ($isAlreadyExpired) {
                $pmWriteTarget($pdo, $managerId, $processId, $before, (int)($schedule['created_by'] ?? 0));
                $pmLogHistory(
                    $pdo, $managerId, $processId, 'temporary_allocation_expired',
                    $planned, $before, (string)$schedule['effective_from'],
                    (string)$schedule['effective_until'],
                    'Temporary allocation expired; previous approved counts restored.', null
                );
                $pmLogAudit(
                    $pdo, 'temporary_allocation_expired', 'Temporary allocation expired',
                    'Previous approved resource counts were automatically restored after the temporary end date.',
                    $managerId, $processId, (int)$schedule['id'],
                    $planned, $before, null
                );
                $status = 'inactive';
                $completedAt = date('Y-m-d H:i:s');
            } else {
                $status = 'active';
                $completedAt = null;
            }
            $updateSchedule = $pdo->prepare("
                UPDATE manager_process_resource_schedules
                SET status=?, applied_at=NOW(), completed_at=?
                WHERE id=? AND status='pending'
            ");
            $updateSchedule->execute([$status, $completedAt, (int)$schedule['id']]);
            $pdo->commit();

            $managerNameStmt = $pdo->prepare("SELECT name FROM users WHERE id=?");
            $managerNameStmt->execute([$managerId]);
            $managerName = (string)($managerNameStmt->fetchColumn() ?: 'Manager');
            $processNameStmt = $pdo->prepare("SELECT process_name FROM process_master WHERE id=?");
            $processNameStmt->execute([$processId]);
            $processName = (string)($processNameStmt->fetchColumn() ?: 'Process');
            $pmNotify(
                $pdo,
                'Scheduled resource allocation applied',
                "Manager: {$managerName}\nProcess: {$processName}\nMaker: {$planned['maker']}, Checker/Executive: {$planned['checker']}, TL: {$planned['tl']}, MR: {$planned['mr']}\nEffective from: {$schedule['effective_from']}\nTemporary end: " . ($schedule['effective_until'] ?: 'Not set')
            );
        } catch (Throwable $scheduleError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Process Management schedule apply failed: ' . $scheduleError->getMessage());
        }
    }

    $expiredSchedules = $pdo->query("
        SELECT * FROM manager_process_resource_schedules
        WHERE status='active' AND effective_until IS NOT NULL AND effective_until < CURDATE()
        ORDER BY effective_until, id
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($expiredSchedules as $schedule) {
        $managerId = (int)$schedule['manager_id'];
        $processId = (int)$schedule['process_id'];
        $before = json_decode((string)($schedule['previous_counts_json'] ?? ''), true);
        $planned = json_decode((string)($schedule['planned_counts_json'] ?? ''), true);
        if (!is_array($before)) $before = ['maker'=>0,'checker'=>0,'tl'=>0,'mr'=>0];
        if (!is_array($planned)) $planned = ['maker'=>0,'checker'=>0,'tl'=>0,'mr'=>0];

        $pdo->beginTransaction();
        try {
            $pmWriteTarget($pdo, $managerId, $processId, $before, (int)($schedule['created_by'] ?? 0));
            $pmLogHistory(
                $pdo, $managerId, $processId, 'temporary_allocation_expired',
                $planned, $before, (string)$schedule['effective_from'],
                (string)$schedule['effective_until'],
                'Temporary allocation expired; previous approved counts restored.', null
            );
            $pmLogAudit(
                $pdo, 'temporary_allocation_expired', 'Temporary allocation expired',
                'Previous approved resource counts were automatically restored after the temporary end date.',
                $managerId, $processId, (int)$schedule['id'],
                $planned, $before, (int)($schedule['created_by'] ?? 0)
            );
            $updateSchedule = $pdo->prepare("
                UPDATE manager_process_resource_schedules
                SET status='inactive', completed_at=NOW()
                WHERE id=? AND status='active'
            ");
            $updateSchedule->execute([(int)$schedule['id']]);
            $pdo->commit();

            $managerNameStmt = $pdo->prepare("SELECT name FROM users WHERE id=?");
            $managerNameStmt->execute([$managerId]);
            $managerName = (string)($managerNameStmt->fetchColumn() ?: 'Manager');
            $processNameStmt = $pdo->prepare("SELECT process_name FROM process_master WHERE id=?");
            $processNameStmt->execute([$processId]);
            $processName = (string)($processNameStmt->fetchColumn() ?: 'Process');
            $pmNotify(
                $pdo,
                'Temporary resource allocation expired',
                "Manager: {$managerName}\nProcess: {$processName}\nPrevious approved counts restored after end date {$schedule['effective_until']}."
            );
        } catch (Throwable $scheduleError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Process Management schedule expiry failed: ' . $scheduleError->getMessage());
        }
    }
} catch (Throwable $scheduleSetupError) {
    error_log('Process Management schedule setup: ' . $scheduleSetupError->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        // Allocation configuration is restricted to Admin and Super Admin.
        // This server-side check also blocks direct/manual POST requests.
        $allocationWriteActions = [
            'save_single_manager_process_target',
            'save_manager_process_targets',
            'schedule_resource_change',
            'cancel_resource_schedule',
            'save_manager_bench'
        ];
        if (in_array($action, $allocationWriteActions, true) && !$canManageAllocations) {
            http_response_code(403);
            throw new RuntimeException('Access denied: only Admin and Super Admin can create or change Process resource allocations.');
        }

        if ($action === 'save_single_manager_process_target') {
            $mid = (int)($_POST['manager_id'] ?? 0);
            $pid = (int)($_POST['process_id'] ?? 0);
            $counts = [];
            foreach (['maker','checker','tl','mr'] as $part) {
                $value = (string)($_POST['approved_part'][$part] ?? '');
                if ($value === '' || !ctype_digit($value)) {
                    throw new RuntimeException('Maker, Checker / Executive, TL and MR must be zero or positive whole numbers.');
                }
                $counts[$part] = (int)$value;
            }

            $valid = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN process_master p ON p.id=?
                WHERE u.id=? AND u.role='manager' AND u.is_active=1 AND p.is_active=1
            ");
            $valid->execute([$pid, $mid]);
            if (!$valid->fetchColumn()) {
                throw new RuntimeException('Selected Manager or Process is no longer active. Refresh and try again.');
            }

            $beforeCounts = $pmCurrentCounts($pdo, $mid, $pid);
            if ($beforeCounts !== $counts) {
                $pdo->beginTransaction();
                try {
                    $total = array_sum($counts);
                    if ($total === 0) {
                        $clearOne = $pdo->prepare("DELETE FROM manager_process_resource_targets WHERE manager_id=? AND process_id=?");
                        $clearOne->execute([$mid, $pid]);
                    } else {
                        $pmWriteTarget($pdo, $mid, $pid, $counts, (int)$user['id']);
                    }

                    // A manual save for this exact Manager / Process supersedes its schedule only.
                    $cancelOne = $pdo->prepare("
                        UPDATE manager_process_resource_schedules
                        SET status='cancelled', completed_at=NOW()
                        WHERE manager_id=? AND process_id=? AND status IN ('pending','active')
                    ");
                    $cancelOne->execute([$mid, $pid]);

                    $pmLogHistory(
                        $pdo, $mid, $pid, 'admin_updated',
                        $beforeCounts, $counts, date('Y-m-d'), null,
                        'Approved resource breakdown updated by administrator.', (int)$user['id']
                    );
                    $pmLogAudit(
                        $pdo, 'resource_allocation_edited', 'Resource allocation edited',
                        'Administrator changed approved Maker / Checker / TL / MR counts for one Manager and Process.',
                        $mid, $pid, null, $beforeCounts, $counts, (int)$user['id']
                    );
                    $pdo->commit();

                    $managerNameStmt = $pdo->prepare("SELECT name FROM users WHERE id=?");
                    $managerNameStmt->execute([$mid]);
                    $managerName = (string)($managerNameStmt->fetchColumn() ?: 'Manager');
                    $processNameStmt = $pdo->prepare("SELECT process_name FROM process_master WHERE id=?");
                    $processNameStmt->execute([$pid]);
                    $processName = (string)($processNameStmt->fetchColumn() ?: 'Process');
                    $pmNotify(
                        $pdo,
                        'Process resource target updated',
                        'Updated by: ' . (string)($user['name'] ?? 'Admin') .
                        "\\nManager: {$managerName}\\nProcess: {$processName}" .
                        "\\nMaker: {$counts['maker']}\\nChecker / Executive: {$counts['checker']}" .
                        "\\nTL: {$counts['tl']}\\nMR: {$counts['mr']}"
                    );
                    $msg = 'Saved successfully for ' . $managerName . ' - ' . $processName . '. Other Process targets were not changed.';
                } catch (Throwable $saveOneError) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $saveOneError;
                }
            } else {
                $msg = 'No changes detected for this Manager / Process.';
            }
            $kind = 'success';

        } elseif ($action === 'save_manager_process_targets') {
            $targets = $_POST['approved_target'] ?? [];
            if (!is_array($targets)) throw new RuntimeException('Invalid Manager / Process target data.');

            $pdo->beginTransaction();
            $valid = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN process_master p ON p.id=?
                WHERE u.id=? AND u.role='manager' AND u.is_active=1 AND p.is_active=1
            ");
            $save = $pdo->prepare("
                INSERT INTO manager_process_resource_targets
                    (manager_id,process_id,billable_target,approved_maker,approved_checker,approved_tl,approved_mr,updated_by)
                VALUES (?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                    billable_target=VALUES(billable_target),
                    approved_maker=VALUES(approved_maker),
                    approved_checker=VALUES(approved_checker),
                    approved_tl=VALUES(approved_tl),
                    approved_mr=VALUES(approved_mr),
                    updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP
            ");
            $clear = $pdo->prepare("DELETE FROM manager_process_resource_targets WHERE manager_id=? AND process_id=?");
            $pmChangedCount = 0;

            foreach ($targets as $managerId => $processTargets) {
                if (!is_array($processTargets) || !ctype_digit((string)$managerId)) {
                    throw new RuntimeException('Invalid Manager target data.');
                }
                foreach ($processTargets as $processId => $parts) {
                    if (!ctype_digit((string)$processId) || !is_array($parts)) {
                        throw new RuntimeException('Invalid Manager / Process approved target.');
                    }
                    $counts = [];
                    foreach (['maker','checker','tl','mr'] as $part) {
                        $value = (string)($parts[$part] ?? '0');
                        if (!ctype_digit($value)) {
                            throw new RuntimeException('Approved Maker, Checker, TL and MR counts must be zero or positive whole numbers.');
                        }
                        $counts[$part] = (int)$value;
                    }
                    $total = array_sum($counts);
                    $mid=(int)$managerId; $pid=(int)$processId;
                    $beforeCounts = $pmCurrentCounts($pdo, $mid, $pid);
                    $valid->execute([$pid,$mid]);
                    if (!$valid->fetchColumn()) throw new RuntimeException('A selected Manager or Process is no longer active. Refresh and try again.');
                    if ($total === 0) {
                        $clear->execute([$mid,$pid]);
                    } else {
                        $save->execute([
                            $mid, $pid, $total,
                            $counts['maker'], $counts['checker'], $counts['tl'], $counts['mr'],
                            (int)$user['id']
                        ]);
                    }
                    if ($beforeCounts !== $counts) {
                        $pmChangedCount++;
                        $pmLogAudit(
                            $pdo, 'resource_allocation_edited', 'Resource allocation edited',
                            'Administrator changed approved resource counts through the multi-row save action.',
                            $mid, $pid, null, $beforeCounts, $counts, (int)$user['id']
                        );
                        // A direct administrator edit supersedes any pending/temporary schedule.
                        $cancelSchedule = $pdo->prepare("
                            UPDATE manager_process_resource_schedules
                            SET status='cancelled', completed_at=NOW()
                            WHERE manager_id=? AND process_id=? AND status IN ('pending','active')
                        ");
                        $cancelSchedule->execute([$mid, $pid]);
                        $pmLogHistory(
                            $pdo, $mid, $pid, 'admin_updated',
                            $beforeCounts, $counts, date('Y-m-d'), null,
                            'Approved resource breakdown updated by administrator.', (int)$user['id']
                        );
                    }
                }
            }
            $pdo->commit();
            $msg='Manager-wise and Process-wise approved Billable targets saved. Changes have been recorded in Resource Change History.';
            $kind='success';
            if ($pmChangedCount > 0) {
                $pmNotify(
                    $pdo,
                    'Process resource targets updated',
                    'Administrator: ' . (string)($user['name'] ?? 'Admin') . "\nChanged Manager / Process combinations: {$pmChangedCount}. Open Process Management → Resource Change History to review the audit trail."
                );
            }

        } elseif ($action === 'schedule_resource_change') {
            $managerId = (int)($_POST['schedule_manager_id'] ?? 0);
            $processId = (int)($_POST['schedule_process_id'] ?? 0);
            $from = trim((string)($_POST['effective_from'] ?? ''));
            $changeType = strtolower(trim((string)($_POST['change_type'] ?? '')));
            $until = trim((string)($_POST['effective_until'] ?? ''));
            $remarks = trim((string)($_POST['schedule_remarks'] ?? ''));

            if (!in_array($changeType, ['permanent', 'temporary'], true)) {
                throw new RuntimeException('Please select whether this resource change is Permanent or Temporary.');
            }
            if ($changeType === 'permanent') {
                $until = '';
            } elseif ($until === '') {
                throw new RuntimeException('Please select an end date for a Temporary change.');
            }
            $counts = [];
            foreach (['maker','checker','tl','mr'] as $part) {
                $value = (string)($_POST['schedule_counts'][$part] ?? '0');
                if (!ctype_digit($value)) throw new RuntimeException('All resource counts must be zero or positive whole numbers.');
                $counts[$part] = (int)$value;
            }
            $today = date('Y-m-d');
            $dateCheck = DateTime::createFromFormat('Y-m-d', $from);
            if (!$dateCheck || $dateCheck->format('Y-m-d') !== $from) {
                throw new RuntimeException('Please select a valid effective start date.');
            }
            if ($until !== '') {
                $endCheck = DateTime::createFromFormat('Y-m-d', $until);
                if (!$endCheck || $endCheck->format('Y-m-d') !== $until || $until < $from) {
                    throw new RuntimeException('End date must be valid and cannot be before the start date.');
                }
            }
            $valid = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN process_master p ON p.id=?
                WHERE u.id=? AND u.role='manager' AND u.is_active=1 AND p.is_active=1
            ");
            $valid->execute([$processId, $managerId]);
            if (!$valid->fetchColumn()) throw new RuntimeException('Select an active Manager and Process.');

            // Server-side enforcement: the selected Process must be assigned to a TL
            // reporting to the selected Manager.
            $mappedCheck = $pdo->prepare("
                SELECT COUNT(*)
                FROM tl_master t
                INNER JOIN tl_process_mapping m ON m.tl_id=t.id
                WHERE t.manager_id=? AND m.process_id=? AND t.is_active=1
            ");
            $mappedCheck->execute([$managerId, $processId]);
            if ((int)$mappedCheck->fetchColumn() < 1) {
                throw new RuntimeException('This Process is not assigned to the selected Manager. Please refresh and select one of the Manager’s mapped Processes.');
            }

            $overlap = $pdo->prepare("
                SELECT COUNT(*) FROM manager_process_resource_schedules
                WHERE manager_id=? AND process_id=? AND status IN ('pending','active')
            ");
            $overlap->execute([$managerId, $processId]);
            if ((int)$overlap->fetchColumn() > 0) {
                throw new RuntimeException('This Manager / Process already has a pending or active schedule. Complete or cancel it before adding another.');
            }

            $before = $pmCurrentCounts($pdo, $managerId, $processId);
            $status = $from > $today ? 'pending' : 'active';
            $pdo->beginTransaction();
            try {
                if ($status === 'active') {
                    $pmWriteTarget($pdo, $managerId, $processId, $counts, (int)$user['id']);
                    $pmLogHistory(
                        $pdo, $managerId, $processId, 'admin_scheduled_immediate',
                        $before, $counts, $from, $until ?: null,
                        $remarks, (int)$user['id']
                    );
                }
                $insertSchedule = $pdo->prepare("
                    INSERT INTO manager_process_resource_schedules
                        (manager_id,process_id,previous_counts_json,planned_counts_json,
                         effective_from,effective_until,remarks,status,created_by,applied_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?)
                ");
                $insertSchedule->execute([
                    $managerId, $processId, json_encode($before), json_encode($counts),
                    $from, $until ?: null, $remarks, $status, (int)$user['id'],
                    $status === 'active' ? date('Y-m-d H:i:s') : null
                ]);
                $newScheduleId = (int)$pdo->lastInsertId();
                $pmLogAudit(
                    $pdo, 'resource_schedule_created', 'Resource change plan created',
                    'Resource plan created. Effective from ' . $from .
                    ($until !== '' ? ' until ' . $until : ' with no end date') .
                    ($remarks !== '' ? '. Remarks: ' . $remarks : ''),
                    $managerId, $processId, $newScheduleId, $before, $counts, (int)$user['id']
                );
                $pdo->commit();
            } catch (Throwable $saveScheduleError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $saveScheduleError;
            }

            $managerNameStmt = $pdo->prepare("SELECT name FROM users WHERE id=?");
            $managerNameStmt->execute([$managerId]);
            $managerName = (string)($managerNameStmt->fetchColumn() ?: 'Manager');
            $processNameStmt = $pdo->prepare("SELECT process_name FROM process_master WHERE id=?");
            $processNameStmt->execute([$processId]);
            $processName = (string)($processNameStmt->fetchColumn() ?: 'Process');
            $pmNotify(
                $pdo,
                $from > $today ? 'Future resource change scheduled' : 'Process resource allocation updated',
                "Administrator: " . (string)($user['name'] ?? 'Admin') . "\nManager: {$managerName}\nProcess: {$processName}\nMaker: {$counts['maker']}\nChecker / Executive: {$counts['checker']}\nTL: {$counts['tl']}\nMR: {$counts['mr']}\nEffective from: {$from}\nEnd date: " . ($until ?: 'No end date') . "\nRemarks: " . ($remarks ?: '—')
            );
            $msg = $from > $today
                ? 'Future resource change scheduled. It will be applied automatically when Process Management is opened on or after the effective date.'
                : 'Resource allocation updated and recorded in history.';
            $kind = 'success';

        } elseif ($action === 'cancel_resource_schedule') {
            $scheduleId = (int)($_POST['schedule_id'] ?? 0);
            $cancel = $pdo->prepare("
                UPDATE manager_process_resource_schedules
                SET status='cancelled', completed_at=NOW()
                WHERE id=? AND status='pending'
            ");
            $cancel->execute([$scheduleId]);
            if ($cancel->rowCount() < 1) {
                throw new RuntimeException('Only a pending schedule can be cancelled. It may already be active or completed.');
            }
            $scheduleInfo = $pdo->prepare("SELECT manager_id,process_id,previous_counts_json,planned_counts_json FROM manager_process_resource_schedules WHERE id=?");
            $scheduleInfo->execute([$scheduleId]);
            $cancelledPlan = $scheduleInfo->fetch(PDO::FETCH_ASSOC) ?: [];
            $pmLogAudit(
                $pdo, 'resource_schedule_cancelled', 'Future resource plan cancelled',
                'Administrator cancelled a pending future resource plan.',
                isset($cancelledPlan['manager_id']) ? (int)$cancelledPlan['manager_id'] : null,
                isset($cancelledPlan['process_id']) ? (int)$cancelledPlan['process_id'] : null,
                $scheduleId,
                json_decode((string)($cancelledPlan['previous_counts_json'] ?? ''), true) ?: null,
                json_decode((string)($cancelledPlan['planned_counts_json'] ?? ''), true) ?: null,
                (int)$user['id']
            );
            $msg = 'Pending resource schedule cancelled.';
            $kind = 'success';
            $pmNotify(
                $pdo,
                'Future resource change cancelled',
                'Administrator: ' . (string)($user['name'] ?? 'Admin') . "\\nA pending Manager / Process resource schedule was cancelled. Schedule ID: {$scheduleId}"
            );

        } elseif ($action === 'save_manager_bench') {
            $targets = $_POST['bench_percentage'] ?? [];
            if (!is_array($targets)) throw new RuntimeException('Invalid Bench percentage data.');

            $pdo->beginTransaction();
            $exists=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1");
            // Bench percentage is based on configured Approved Total, not actual Billable headcount.
            $approvedTotalStmt=$pdo->prepare("
                SELECT COALESCE(SUM(approved_maker + approved_checker + approved_tl),0)
                FROM manager_process_resource_targets
                WHERE manager_id=?
            ");
            $save=$pdo->prepare("
                INSERT INTO manager_bench_targets (manager_id,bench_target,bench_percentage,updated_by)
                VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE bench_target=VALUES(bench_target),
                    bench_percentage=VALUES(bench_percentage),
                    updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP
            ");
            foreach ($targets as $managerId=>$target) {
                if (!ctype_digit((string)$managerId) || !is_numeric((string)$target)) {
                    throw new RuntimeException('Bench percentage must be a number between 0 and 100.');
                }
                $percentage=(float)$target;
                if ($percentage < 0 || $percentage > 100 || round($percentage,2) !== $percentage) {
                    throw new RuntimeException('Bench percentage must be between 0 and 100, with up to 2 decimal places.');
                }
                $mid=(int)$managerId;
                $exists->execute([$mid]);
                if (!$exists->fetchColumn()) throw new RuntimeException('A selected Manager is no longer active. Refresh and try again.');
                $oldBenchStmt = $pdo->prepare("SELECT bench_percentage FROM manager_bench_targets WHERE manager_id=?");
                $oldBenchStmt->execute([$mid]);
                $oldPercentage = $oldBenchStmt->fetchColumn();
                $approvedTotalStmt->execute([$mid]);
                $approvedTotal=(int)$approvedTotalStmt->fetchColumn();
                $approvedBench=(int)ceil($approvedTotal*$percentage/100);
                $save->execute([$mid,$approvedBench,$percentage,(int)$user['id']]);
                if ($oldPercentage === false || (float)$oldPercentage !== $percentage) {
                    $pmLogAudit(
                        $pdo, 'bench_percentage_updated', 'Manager Bench percentage updated',
                        'Approved Bench percentage changed from ' .
                        ($oldPercentage === false ? 'not configured' : (string)$oldPercentage . '%') .
                        ' to ' . $percentage . '%. Approved Bench count: ' . $approvedBench . '.',
                        $mid, null, null,
                        ['bench_percentage' => $oldPercentage === false ? null : (float)$oldPercentage],
                        ['bench_percentage' => $percentage, 'approved_bench_count' => $approvedBench],
                        (int)$user['id']
                    );
                }
            }
            $pdo->commit();
            $msg='Manager-wise Bench percentages saved. Approved Bench counts are calculated automatically from the Manager-wise Approved Total.';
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

$filterManager = isset($_GET['manager_id']) && ctype_digit((string)$_GET['manager_id']) ? (int)$_GET['manager_id'] : 0;
$filterProcess = isset($_GET['process_id']) && ctype_digit((string)$_GET['process_id']) ? (int)$_GET['process_id'] : 0;
$filterTl = trim((string)($_GET['tl_name'] ?? ''));
$scheduleManagerId = isset($_GET['schedule_manager_id']) && ctype_digit((string)$_GET['schedule_manager_id'])
    ? (int)$_GET['schedule_manager_id'] : 0;
$scheduleProcessId = isset($_GET['schedule_process_id']) && ctype_digit((string)$_GET['schedule_process_id'])
    ? (int)$_GET['schedule_process_id'] : 0;

// Master mapping is the source of truth for which Processes belong to each TL.
// This makes a newly mapped Process appear even before its first employee is added.
$mappedProcessIdsByManager = [];
$mappingRowsForAllocation = $pdo->query("
    SELECT t.manager_id, m.process_id
    FROM tl_master t
    INNER JOIN tl_process_mapping m ON m.tl_id=t.id
    INNER JOIN process_master p ON p.id=m.process_id AND p.is_active=1
    WHERE t.is_active=1 AND t.manager_id IS NOT NULL
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($mappingRowsForAllocation as $mappingRow) {
    $mappedProcessIdsByManager[(int)$mappingRow['manager_id']][(int)$mappingRow['process_id']] = true;
}

$selectedTlManagerId = 0;
$selectedTlProcessIds = [];
if ($filterTl !== '') {
    $selectedTlStmt = $pdo->prepare("
        SELECT t.manager_id, m.process_id
        FROM tl_master t
        INNER JOIN tl_process_mapping m ON m.tl_id=t.id
        INNER JOIN process_master p ON p.id=m.process_id AND p.is_active=1
        WHERE t.is_active=1 AND LOWER(TRIM(t.tl_name))=LOWER(TRIM(?))
    ");
    $selectedTlStmt->execute([$filterTl]);
    foreach ($selectedTlStmt->fetchAll(PDO::FETCH_ASSOC) as $selectedMapping) {
        $selectedTlManagerId = (int)$selectedMapping['manager_id'];
        $selectedTlProcessIds[(int)$selectedMapping['process_id']] = true;
    }
    // A selected TL belongs to one Manager. Do not show that TL under another Manager filter.
    if ($filterManager > 0 && $selectedTlManagerId > 0 && $filterManager !== $selectedTlManagerId) {
        $selectedTlProcessIds = [];
    }
}

$targetMap=[];
foreach ($pdo->query("
    SELECT manager_id,process_id,billable_target,
           approved_maker,approved_checker,approved_tl,approved_mr
    FROM manager_process_resource_targets
")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $targetMap[(int)$r['manager_id']][(int)$r['process_id']] = [
        'total' => (int)$r['billable_target'],
        'maker' => (int)$r['approved_maker'],
        'checker' => (int)$r['approved_checker'],
        'tl' => (int)$r['approved_tl'],
        'mr' => (int)$r['approved_mr'],
    ];
}
$benchRows=$pdo->query("
    SELECT u.id,u.name,COALESCE(t.bench_percentage,0.00) AS bench_percentage
    FROM users u LEFT JOIN manager_bench_targets t ON t.manager_id=u.id
    WHERE u.role='manager' AND u.is_active=1 ORDER BY u.name
")->fetchAll(PDO::FETCH_ASSOC);

$benchApprovedTotalStmt=$pdo->query("
    SELECT t.manager_id,COALESCE(SUM(t.approved_maker + t.approved_checker + t.approved_tl),0) AS approved_total
    FROM manager_process_resource_targets t
    JOIN users u ON u.id=t.manager_id AND u.role='manager' AND u.is_active=1
    GROUP BY t.manager_id
");
$benchApprovedTotalMap=[];
foreach ($benchApprovedTotalStmt->fetchAll(PDO::FETCH_ASSOC) as $approvedRow) {
    $benchApprovedTotalMap[(int)$approvedRow['manager_id']]=(int)$approvedRow['approved_total'];
}
foreach ($benchRows as &$benchRow) {
    $approvedTotal=$benchApprovedTotalMap[(int)$benchRow['id']] ?? 0;
    $percentage=(float)$benchRow['bench_percentage'];
    $benchRow['approved_total']=$approvedTotal;
    $benchRow['approved_bench_count']=(int)ceil($approvedTotal*$percentage/100);
}
unset($benchRow);

/* Actual Bench = every active Non-Billable resource under a normal Manager. */
$actualBenchStmt = $pdo->query("
    SELECT e.manager_id, COUNT(DISTINCT e.id) AS actual_bench_count
    FROM employees e
    INNER JOIN users u ON u.id=e.manager_id AND u.role='manager' AND u.is_active=1
    WHERE $activeWhere
      AND $nonBillableWhere
    GROUP BY e.manager_id
");
$actualBenchMap = [];
foreach ($actualBenchStmt->fetchAll(PDO::FETCH_ASSOC) as $benchActualRow) {
    $actualBenchMap[(int)$benchActualRow['manager_id']] = (int)$benchActualRow['actual_bench_count'];
}
foreach ($benchRows as &$benchRow) {
    $benchRow['actual_bench_count'] = $actualBenchMap[(int)$benchRow['id']] ?? 0;
    $benchRow['bench_difference'] = $benchRow['actual_bench_count'] - $benchRow['approved_bench_count'];
}
unset($benchRow);

/* Actual counts use the same active, Billable and Non-Billable rules as Dashboard. */
$actualRowsStmt=$pdo->query("
    SELECT e.manager_id,p.id AS process_id,
        COUNT(DISTINCT CASE WHEN $billableWhere THEN e.id END) AS actual_billable,
        /* Actual counts remain the full Manager + Process total. */
        COUNT(DISTINCT CASE WHEN $billableWhere AND $makerRoleCondition THEN e.id END) AS actual_maker,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $checkerRoleCondition THEN e.id END) AS actual_checker,
        COUNT(DISTINCT CASE WHEN $billableWhere AND $tlRoleCondition THEN e.id END) AS actual_tl,
        COUNT(DISTINCT CASE WHEN $managementResourceWhere THEN e.id END) AS actual_management_resource,
        COUNT(DISTINCT CASE WHEN $nonBillableWhere THEN e.id END) AS actual_non_billable
    FROM employees e
    JOIN users u ON u.id=e.manager_id
    JOIN process_master p ON (
        (e.process_code IS NOT NULL AND TRIM(e.process_code)<>'' AND TRIM(e.process_code)=TRIM(p.process_code))
        OR (
            LOWER(TRIM(COALESCE(e.process_name,'')))<>'' 
            AND LOWER(TRIM(e.process_name))=LOWER(TRIM(p.process_name))
            AND (
                e.process_code IS NULL OR TRIM(e.process_code)=''
                OR NOT EXISTS (
                    SELECT 1 FROM process_master px
                    WHERE px.is_active=1 AND TRIM(COALESCE(px.process_code,''))=TRIM(e.process_code)
                )
            )
        )
    )
    WHERE $activeWhere AND p.is_active=1
    GROUP BY e.manager_id,p.id
");
$actualRows=$actualRowsStmt->fetchAll(PDO::FETCH_ASSOC);
$actualMap=[];
foreach ($actualRows as $r) {
    $actualMap[(int)$r['manager_id']][(int)$r['process_id']]=[
        'billable'=>(int)$r['actual_billable'],
        'maker'=>(int)$r['actual_maker'],
        'checker'=>(int)$r['actual_checker'],
        'tl'=>(int)$r['actual_tl'],
        'non_billable'=>(int)$r['actual_non_billable'],
        'management_resource'=>(int)($r['actual_management_resource'] ?? 0)
    ];
}

if ($filterManager > 0) {
    $tlStmt=$pdo->prepare("SELECT DISTINCT tl_name FROM tl_master WHERE manager_id=? AND is_active=1 AND tl_name IS NOT NULL AND TRIM(tl_name)<>'' ORDER BY tl_name");
    $tlStmt->execute([$filterManager]);
    $tlOptions=$tlStmt->fetchAll(PDO::FETCH_COLUMN);
} else {
    $tlOptions=$pdo->query("SELECT DISTINCT tl_name FROM tl_master WHERE is_active=1 AND tl_name IS NOT NULL AND TRIM(tl_name)<>'' ORDER BY tl_name")->fetchAll(PDO::FETCH_COLUMN);
}
$historyRows = $pdo->query("
    SELECT h.*, u.name AS changed_by_name, m.name AS manager_name,
           p.process_name, p.process_code
    FROM manager_process_resource_history h
    LEFT JOIN users u ON u.id=h.changed_by
    LEFT JOIN users m ON m.id=h.manager_id
    LEFT JOIN process_master p ON p.id=h.process_id
    ORDER BY h.created_at DESC, h.id DESC
    LIMIT 150
")->fetchAll(PDO::FETCH_ASSOC);

$auditRows = $pdo->query("
    SELECT a.*, u.name AS performed_by_name, m.name AS manager_name,
           p.process_name, p.process_code
    FROM manager_process_audit_trail a
    LEFT JOIN users u ON u.id=a.performed_by
    LEFT JOIN users m ON m.id=a.manager_id
    LEFT JOIN process_master p ON p.id=a.process_id
    ORDER BY a.created_at DESC, a.id DESC
    LIMIT 300
")->fetchAll(PDO::FETCH_ASSOC);

$scheduleSql = "
    SELECT s.*, u.name AS created_by_name, m.name AS manager_name,
           p.process_name, p.process_code
    FROM manager_process_resource_schedules s
    LEFT JOIN users u ON u.id=s.created_by
    LEFT JOIN users m ON m.id=s.manager_id
    LEFT JOIN process_master p ON p.id=s.process_id
    WHERE s.status IN ('pending','active')
";
$scheduleParams = [];
if ($scheduleManagerId > 0) {
    $scheduleSql .= " AND s.manager_id=?";
    $scheduleParams[] = $scheduleManagerId;
}
$scheduleSql .= " ORDER BY s.effective_from, s.id";
$scheduleStmt = $pdo->prepare($scheduleSql);
$scheduleStmt->execute($scheduleParams);
$scheduleRows = $scheduleStmt->fetchAll(PDO::FETCH_ASSOC);

$scheduleProcessOptions = [];
if ($scheduleManagerId > 0) {
    foreach ($processes as $processOption) {
        $pid = (int)$processOption['id'];
        if (isset($mappedProcessIdsByManager[$scheduleManagerId][$pid])) {
            $scheduleProcessOptions[] = $processOption;
        }
    }
}

// Resource Details Process filter follows the selected Manager / TL mapping.
// With no Manager or TL selected, show only Processes mapped to at least one active Manager TL.
$filterProcessOptions = [];
foreach ($processes as $processOption) {
    $pid = (int)$processOption['id'];
    $isAvailable = false;

    if ($filterTl !== '') {
        $isAvailable = isset($selectedTlProcessIds[$pid]);
    } elseif ($filterManager > 0) {
        $isAvailable = isset($mappedProcessIdsByManager[$filterManager][$pid]);
    } else {
        foreach ($mappedProcessIdsByManager as $managerProcessMap) {
            if (isset($managerProcessMap[$pid])) {
                $isAvailable = true;
                break;
            }
        }
    }

    if ($isAvailable) {
        $filterProcessOptions[] = $processOption;
    }
}

// Ignore a stale URL Process selection if it is not mapped to the selected Manager / TL.
$allowedFilterProcessIds = array_map(
    static fn(array $option): int => (int)$option['id'],
    $filterProcessOptions
);
if ($filterProcess > 0 && !in_array($filterProcess, $allowedFilterProcessIds, true)) {
    $filterProcess = 0;
}

$chartRows=[];
foreach ($managers as $m) {
    $b=0; $nb=0;
    foreach ($processes as $p) {
        $a=$actualMap[(int)$m['id']][(int)$p['id']] ?? ['billable'=>0,'maker'=>0,'checker'=>0,'tl'=>0,'non_billable'=>0,'management_resource'=>0];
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
.pm-process-table tbody tr.pm-process-row:nth-of-type(odd)>td{background-color:#f4f7fc!important}
.pm-process-table tbody tr.pm-process-row:nth-of-type(even)>td{background-color:#fff!important}
.pm-process-table tbody tr.pm-process-row td{font-weight:600}\n.pm-process-table .btn{white-space:nowrap}\n.pm-process-table input{min-width:95px}
.pm-process-table tbody tr.pm-process-row td:first-child,
.pm-process-table tbody tr.pm-process-row td:nth-child(2){font-weight:700}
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

<div class="accordion mb-4" id="pmPlanningAccordion">
    <div class="accordion-item content-card mb-2">
        <h2 class="accordion-header" id="pmScheduleHeading">
            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                    data-bs-target="#pmSchedulePanel" aria-expanded="false" aria-controls="pmSchedulePanel">
                <span class="fw-bold">Client Resource Change Schedule</span>
                <span class="badge bg-primary ms-3">Admin Only</span>
            </button>
        </h2>
        <div id="pmSchedulePanel" class="accordion-collapse collapse" aria-labelledby="pmScheduleHeading"
             data-bs-parent="#pmPlanningAccordion">
            <div class="accordion-body">
                <p class="small text-muted">
                    Schedule a client-requested increase or decrease. Select the Manager first; only Processes assigned to that Manager will be available.
                    For a temporary change, enter an end date. The previous allocation will be restored after that date.
                </p>
                <?php if ($canManageAllocations): ?>
                <form method="get" action="process_management.php" class="row g-2 mb-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label">Manager</label>
                        <select name="schedule_manager_id" class="form-select js-schedule-selector" required>
                            <option value="">Select Manager</option>
                            <?php foreach ($managers as $m): ?>
                                <option value="<?= (int)$m['id'] ?>" <?= $scheduleManagerId === (int)$m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Process</label>
                        <select name="schedule_process_id" class="form-select js-schedule-selector" <?= $scheduleManagerId > 0 ? 'required' : 'disabled' ?>>
                            <option value="">Select Process</option>
                            <?php foreach ($scheduleProcessOptions as $p):
                                $current = $pmCurrentCounts($pdo, $scheduleManagerId, (int)$p['id']);
                            ?>
                                <option value="<?= (int)$p['id'] ?>"
                                    data-maker="<?= (int)$current['maker'] ?>"
                                    data-checker="<?= (int)$current['checker'] ?>"
                                    data-tl="<?= (int)$current['tl'] ?>"
                                    data-mr="<?= (int)$current['mr'] ?>"
                                    <?= $scheduleProcessId === (int)$p['id'] ? 'selected' : '' ?>>
                                    <?= e($p['process_name']) ?> (<?= e($p['process_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($scheduleManagerId > 0 && !$scheduleProcessOptions): ?>
                            <small class="text-danger">No Process is currently mapped to this Manager's TLs.</small>
                        <?php endif; ?>
                    </div>
                </form>

                <?php if ($scheduleManagerId > 0 && $scheduleProcessId > 0): ?>
                    <?php
                    $selectedProcessIsMapped = isset($mappedProcessIdsByManager[$scheduleManagerId][$scheduleProcessId]);
                    $selectedProcessExists = false;
                    foreach ($scheduleProcessOptions as $option) {
                        if ((int)$option['id'] === $scheduleProcessId) { $selectedProcessExists = true; break; }
                    }
                    $selectedCounts = $selectedProcessExists
                        ? $pmCurrentCounts($pdo, $scheduleManagerId, $scheduleProcessId)
                        : ['maker'=>0,'checker'=>0,'tl'=>0,'mr'=>0];
                    ?>
                    <?php if ($selectedProcessExists && $selectedProcessIsMapped): ?>
                    <form method="post" action="process_management.php?schedule_manager_id=<?= $scheduleManagerId ?>&schedule_process_id=<?= $scheduleProcessId ?>" class="row g-3 border rounded p-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="schedule_resource_change">
                        <input type="hidden" name="schedule_manager_id" value="<?= $scheduleManagerId ?>">
                        <input type="hidden" name="schedule_process_id" value="<?= $scheduleProcessId ?>">
                        <div class="col-12">
                            <div class="alert alert-light border mb-0">
                                <strong>Current approved counts:</strong>
                                Maker <?= $selectedCounts['maker'] ?> /
                                Checker <?= $selectedCounts['checker'] ?> /
                                TL <?= $selectedCounts['tl'] ?> /
                                MR <?= $selectedCounts['mr'] ?>
                            </div>
                        </div>
                        <?php foreach (['maker'=>'Maker','checker'=>'Checker / Executive','tl'=>'TL','mr'=>'MR'] as $key=>$label): ?>
                            <div class="col-md-3">
                                <label class="form-label"><?= $label ?></label>
                                <input type="number" min="0" step="1" class="form-control"
                                       name="schedule_counts[<?= $key ?>]" value="<?= (int)$selectedCounts[$key] ?>" required>
                            </div>
                        <?php endforeach; ?>
                        <div class="col-md-3">
                            <label class="form-label d-block">Change Type</label>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" name="change_type" id="pmChangePermanent" value="permanent" checked>
                                <label class="form-check-label" for="pmChangePermanent">Permanent</label>
                            </div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" name="change_type" id="pmChangeTemporary" value="temporary">
                                <label class="form-check-label" for="pmChangeTemporary">Temporary</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Effective From</label>
                            <input type="date" name="effective_from" class="form-control"
                                   min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-3" id="pmTemporaryEndDateWrap" hidden>
                            <label class="form-label">Effective Until</label>
                            <input type="date" name="effective_until" id="pmEffectiveUntil" class="form-control"
                                   min="<?= date('Y-m-d') ?>" disabled>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Client instruction / remarks</label>
                            <input type="text" name="schedule_remarks" maxlength="1000" class="form-control"
                                   placeholder="Example: Client requested 2 additional Makers for one month">
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary">Save Client Resource Change</button>
                        </div>
                    </form>
                    <?php else: ?>
                        <div class="alert alert-warning">Please select a Process assigned to the selected Manager.</div>
                    <?php endif; ?>
                <?php elseif ($scheduleManagerId > 0): ?>
                    <p class="small text-muted mb-0">Select one of this Manager's Processes to schedule a client resource change.</p>
                <?php else: ?>
                    <p class="small text-muted mb-0">Select a Manager to see only that Manager's assigned Processes.</p>
                <?php endif; ?>
                <?php else: ?>
                    <div class="alert alert-info mb-0">
                        Only Admin and Super Admin can schedule or change client resource allocations.
                    </div>
                <?php endif; ?>
                <hr>
                <h6 class="fw-bold">Upcoming / Current Client Changes</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-striped align-middle">
                        <thead><tr><th>Manager</th><th>Process</th><th>New Counts (M / C / TL / MR)</th><th>Change Type</th><th>Effective From</th><th>Effective Until</th><th>Status</th><th>Created By</th><th>Remarks</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($scheduleRows as $schedule):
                            $plan = json_decode((string)$schedule['planned_counts_json'], true);
                            if (!is_array($plan)) $plan = [];
                        ?>
                            <tr>
                                <td><?= e($schedule['manager_name'] ?? '—') ?></td>
                                <td><?= e($schedule['process_name'] ?? '—') ?><br><small class="text-muted"><?= e($schedule['process_code'] ?? '') ?></small></td>
                                <td><?= (int)($plan['maker'] ?? 0) ?> / <?= (int)($plan['checker'] ?? 0) ?> / <?= (int)($plan['tl'] ?? 0) ?> / <?= (int)($plan['mr'] ?? 0) ?></td>
                                <td><?= !empty($schedule['effective_until']) ? 'Temporary' : 'Permanent' ?></td>
                                <td><?= e($schedule['effective_from']) ?></td>
                                <td><?= e($schedule['effective_until'] ?: 'No end date') ?></td>
                                <td><span class="badge <?= $schedule['status']==='pending'?'bg-warning text-dark':'bg-success' ?>"><?= e($schedule['status'] === 'pending' ? 'Upcoming' : 'Active') ?></span></td>
                                <td><?= e($schedule['created_by_name'] ?? 'System') ?></td>
                                <td><?= e($schedule['remarks'] ?? '') ?></td>
                                <td>
                                    <?php if ($schedule['status'] === 'pending' && $canManageAllocations): ?>
                                        <form method="post" action="process_management.php" onsubmit="return confirm('Cancel this future resource plan?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="cancel_resource_schedule">
                                            <input type="hidden" name="schedule_id" value="<?= (int)$schedule['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Cancel</button>
                                        </form>
                                    <?php elseif ($schedule['status'] === 'pending'): ?>
                                        <span class="text-muted small">Admin only</span>
                                    <?php else: ?>
                                        <span class="text-muted small">In effect</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$scheduleRows): ?><tr><td colspan="10" class="text-center text-muted">No upcoming or active client changes.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <small class="text-muted">Permanent changes remain in effect from the selected date. Temporary changes run only between the selected start and end dates; after the end date, previous approved counts are restored and the schedule becomes Inactive. Only Admin and Super Admin can create or cancel these changes.</small>
            </div>
        </div>
    </div>

    

    <div class="accordion-item content-card mb-2">
        <h2 class="accordion-header" id="pmAuditHeading">
            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                    data-bs-target="#pmAuditPanel" aria-expanded="false" aria-controls="pmAuditPanel">
                <span class="fw-bold">Audit Trail</span>
                <span class="badge bg-dark ms-3"><?= count($auditRows) ?> Activities</span>
            </button>
        </h2>
        <div id="pmAuditPanel" class="accordion-collapse collapse" aria-labelledby="pmAuditHeading"
             data-bs-parent="#pmPlanningAccordion">
            <div class="accordion-body">
                <p class="small text-muted">Separate administrative activity log. It records who created, edited, scheduled, cancelled or automatically applied a resource plan, with date/time and the affected Manager / Process.</p>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead><tr><th>Date / Time</th><th>Performed By</th><th>Activity</th><th>Manager</th><th>Process</th><th>Schedule ID</th><th>Details</th><th>Before</th><th>After</th></tr></thead>
                        <tbody>
                        <?php foreach ($auditRows as $audit):
                            $auditBefore = json_decode((string)($audit['before_data_json'] ?? ''), true);
                            $auditAfter = json_decode((string)($audit['after_data_json'] ?? ''), true);
                            if (!is_array($auditBefore)) $auditBefore = [];
                            if (!is_array($auditAfter)) $auditAfter = [];
                            $auditCounts = static function(array $v): string {
                                return 'M '.(int)($v['maker'] ?? 0).' / C '.(int)($v['checker'] ?? 0).' / TL '.(int)($v['tl'] ?? 0).' / MR '.(int)($v['mr'] ?? 0);
                            };
                        ?>
                            <tr>
                                <td><?= e($audit['created_at']) ?></td>
                                <td><?= e($audit['performed_by_name'] ?? 'System') ?></td>
                                <td><strong><?= e($audit['event_title']) ?></strong><br><small class="text-muted"><?= e($audit['event_type']) ?></small></td>
                                <td><?= e($audit['manager_name'] ?? '—') ?></td>
                                <td><?= e($audit['process_name'] ?? '—') ?><br><small class="text-muted"><?= e($audit['process_code'] ?? '') ?></small></td>
                                <td><?= $audit['schedule_id'] ? (int)$audit['schedule_id'] : '—' ?></td>
                                <td><?= e($audit['details'] ?? '') ?></td>
                                <td><?= $auditBefore ? e($auditCounts($auditBefore)) : '—' ?></td>
                                <td><?= $auditAfter ? e($auditCounts($auditAfter)) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$auditRows): ?><tr><td colspan="9" class="text-center text-muted">No administrative activities recorded yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="accordion mb-4" id="pmResourceDetailsAccordion">
    <div class="accordion-item content-card">
        <h2 class="accordion-header" id="pmResourceDetailsHeading">
            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                    data-bs-target="#pmResourceDetailsPanel" aria-expanded="false" aria-controls="pmResourceDetailsPanel">
                <span class="fw-bold">Manager / Process Resource Details</span>
                <span class="badge bg-primary ms-3"><?= count($managers) ?> Managers / <?= count($processes) ?> Processes</span>
            </button>
        </h2>
        <div id="pmResourceDetailsPanel" class="accordion-collapse collapse"
             aria-labelledby="pmResourceDetailsHeading" data-bs-parent="#pmResourceDetailsAccordion">
            <div class="accordion-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <p class="small text-muted mb-0">Management enters Approved Maker, Checker / Executive, TL and MR counts separately for each Manager and Process. Approved Total is calculated automatically. Non-Billable has no fixed Process target.</p>
                    </div>
        <form method="get" action="process_management.php" class="d-flex flex-wrap gap-2">
            <select name="manager_id" class="form-select form-select-sm pm-filter" onchange="this.form.submit()">
                <option value="0">All Managers</option>
                <?php foreach ($managers as $m): ?><option value="<?= (int)$m['id'] ?>" <?= $filterManager===(int)$m['id']?'selected':'' ?>><?= e($m['name']) ?></option><?php endforeach; ?>
            </select>
            <select name="tl_name" class="form-select form-select-sm pm-filter"><option value="">All TLs</option><?php foreach($tlOptions as $tl): ?><option value="<?= e($tl) ?>" <?= $filterTl===$tl?'selected':'' ?>><?= e($tl) ?></option><?php endforeach; ?></select>
            <select name="process_id" class="form-select form-select-sm pm-filter">
                <option value="0">All Processes</option>
                <?php foreach ($filterProcessOptions as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $filterProcess===(int)$p['id']?'selected':'' ?>><?= e($p['process_name']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-outline-primary">Filter</button>
            <a class="btn btn-sm btn-outline-secondary" href="process_management.php">Reset</a>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover table-sm align-middle table-sortable pm-process-table">
            <thead><tr><th>Manager</th><th>Process</th><th>Approved Breakdown</th><th>Approved Total</th><th>Actual Maker</th><th>Actual Checker / Executive</th><th>Actual TL</th><th>Actual MR</th><th>Actual Non-Billable</th><th>Difference</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($managers as $m): if ($filterManager && $filterManager!==(int)$m['id']) continue; ?>
                <?php foreach ($processes as $p): if ($filterProcess && $filterProcess!==(int)$p['id']) continue;
                    $mid=(int)$m['id']; $pid=(int)$p['id'];
                    if ($filterTl !== '') {
                        if ($selectedTlManagerId !== $mid || !isset($selectedTlProcessIds[$pid])) continue;
                    }
                    $isMappedToManager = isset($mappedProcessIdsByManager[$mid][$pid]);
                    $isConfigured=array_key_exists($pid, $targetMap[$mid] ?? []);
                    // Never show a Manager / Process row unless the Process is
                    // actually mapped to one of that Manager's active TLs.
                    if (!$isMappedToManager) continue;
                    $approvedParts=$targetMap[$mid][$pid] ?? ['total'=>0,'maker'=>0,'checker'=>0,'tl'=>0,'mr'=>0];
                    $approved=$approvedParts['total'];
                    $actual=$actualMap[$mid][$pid] ?? ['billable'=>0,'maker'=>0,'checker'=>0,'tl'=>0,'non_billable'=>0,'management_resource'=>0];
                    $actualForComparison=$actual['billable']+$actual['management_resource'];
                    $delta=$actualForComparison-$approved;

                    $makerDelta=(int)$actual['maker']-(int)$approvedParts['maker'];
                    $checkerDelta=(int)$actual['checker']-(int)$approvedParts['checker'];
                    $tlDelta=(int)$actual['tl']-(int)$approvedParts['tl'];
                    $mrDelta=(int)$actual['management_resource']-(int)$approvedParts['mr'];
                    $breakdownMatches=($makerDelta===0 && $checkerDelta===0 && $tlDelta===0 && $mrDelta===0);
                    $breakdownIssues=[];
                    foreach ([
                        'Maker'=>$makerDelta,
                        'Checker / Executive'=>$checkerDelta,
                        'TL'=>$tlDelta,
                        'MR'=>$mrDelta
                    ] as $bucketLabel=>$bucketDelta) {
                        if ($bucketDelta !== 0) {
                            $breakdownIssues[]=$bucketLabel.' '.($bucketDelta>0?'+':'').$bucketDelta;
                        }
                    }
                    if (!$isConfigured && $actual['billable']===0 && $actual['non_billable']===0
                        && $actual['management_resource']===0 && !$isMappedToManager
                        && $filterTl === '') continue;
                    $rowFormId = 'pm-save-' . $mid . '-' . $pid;
                ?>
                <tr class="pm-process-row">
                    <td>
                        <strong><?= e($m['name']) ?></strong>
                        <form id="<?= e($rowFormId) ?>" method="post"
                              action="process_management.php?<?= e(http_build_query(['manager_id'=>$filterManager,'tl_name'=>$filterTl,'process_id'=>$filterProcess])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="save_single_manager_process_target">
                            <input type="hidden" name="manager_id" value="<?= $mid ?>">
                            <input type="hidden" name="process_id" value="<?= $pid ?>">
                        </form>
                    </td>
                    <td><strong><?= e($p['process_name']) ?></strong><br><small class="text-muted"><?= e($p['process_code']) ?></small></td>
                    <td style="min-width:310px">
                        <div class="row g-1">
                            <?php foreach (['maker'=>'Maker','checker'=>'Checker / Executive','tl'=>'TL','mr'=>'MR'] as $partKey=>$partLabel): ?>
                                <div class="col-6">
                                    <label class="form-label small mb-1"><?= $partLabel ?></label>
                                    <input class="form-control form-control-sm js-approved-part"
                                           type="number" min="0" step="1"
                                           <?= $canManageAllocations ? 'form="'.e($rowFormId).'" name="approved_part['.$partKey.']"' : 'disabled aria-readonly="true"' ?>
                                           value="<?= (int)$approvedParts[$partKey] ?>" <?= $canManageAllocations ? 'required' : '' ?>>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td><strong class="js-approved-total"><?= $approved ?></strong></td>
                    <td><?= (int)$actual['maker'] ?></td>
                    <td><?= (int)$actual['checker'] ?></td>
                    <td><?= (int)$actual['tl'] ?></td>
                    <td><?= (int)$actual['management_resource'] ?></td>
                    <td><?= (int)$actual['non_billable'] ?></td>
                    <td>
                        <?php if (!$isConfigured): ?>
                            <span class="badge bg-secondary">Not Set</span>
                        <?php elseif ($breakdownMatches): ?>
                            <span class="badge bg-success">Match</span>
                        <?php else: ?>
                            <span class="badge bg-danger">Mismatch</span>
                            <div class="small text-danger mt-1"><?= e(implode(' | ', $breakdownIssues)) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($canManageAllocations): ?>
                            <button type="submit" form="<?= e($rowFormId) ?>" class="btn btn-sm btn-primary">
                                <i class="bi bi-save"></i> Save
                            </button>
                        <?php else: ?>
                            <span class="text-muted small">View only</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <?php if (!$managers || !$processes): ?><tr><td colspan="11" class="text-center text-muted">Active Managers and Processes are required.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
            </div>
        </div>
    </div>
</div>

<div class="content-card">
    <h5 class="section-heading">Manager-wise Approved Bench Count</h5>
    <p class="small text-muted">Approved Bench count is calculated from the Manager's configured Approved Maker + Checker + TL total across all Processes; MR is excluded from the Bench calculation. Actual Bench counts active Non-Billable employees only; MR employees are excluded.</p>
    <form method="post" action="process_management.php?<?= e(http_build_query(['manager_id'=>$filterManager,'tl_name'=>$filterTl,'process_id'=>$filterProcess])) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_manager_bench">
        <div class="table-responsive">
            <table class="table table-hover align-middle table-sortable">
                <thead><tr><th>Manager</th><th>Approved Total (Excl. MR)</th><th style="width:180px">Approved Bench %</th><th>Approved Bench</th><th>Actual Bench (Non-Billable)</th><th>Difference</th></tr></thead>
                <tbody>
                <?php foreach ($benchRows as $m): ?>
                    <tr>
                        <td><?= e($m['name']) ?></td>
                        <td><?= (int)$m['approved_total'] ?></td>
                        <td><div class="input-group"><input class="form-control js-bench-percent" type="number" min="0" max="100" step="0.01" <?= $canManageAllocations ? 'name="bench_percentage['.(int)$m['id'].']"' : 'disabled aria-readonly="true"' ?> value="<?= e(number_format((float)$m['bench_percentage'],2,'.','')) ?>" data-approved-total="<?= (int)$m['approved_total'] ?>" <?= $canManageAllocations ? 'required' : '' ?>><span class="input-group-text">%</span></div></td>
                        <td><strong class="js-bench-count"><?= (int)$m['approved_bench_count'] ?></strong></td>
                        <td><strong><?= (int)$m['actual_bench_count'] ?></strong></td>
                        <td>
                            <?php if ((int)$m['bench_difference'] > 0): ?>
                                <strong class="text-danger"><?= (int)$m['bench_difference'] ?> Excess</strong>
                            <?php elseif ((int)$m['bench_difference'] < 0): ?>
                                <strong class="text-warning"><?= abs((int)$m['bench_difference']) ?> Short</strong>
                            <?php else: ?>
                                <strong class="text-success">Match</strong>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$benchRows): ?><tr><td colspan="6" class="text-center text-muted">No active Managers found.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($benchRows && $canManageAllocations): ?>
            <button class="btn btn-primary">Save Bench Percentages</button>
        <?php elseif ($benchRows): ?>
            <p class="small text-muted mb-0">Only Admin and Super Admin can change Bench percentages.</p>
        <?php endif; ?>
    </form>
</div>

<div class="accordion-item content-card mb-2">
        <h2 class="accordion-header" id="pmHistoryHeading">
            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                    data-bs-target="#pmHistoryPanel" aria-expanded="false" aria-controls="pmHistoryPanel">
                <span class="fw-bold">Resource Change History</span>
                <span class="badge bg-secondary ms-3"><?= count($historyRows) ?> Records</span>
            </button>
        </h2>
        <div id="pmHistoryPanel" class="accordion-collapse collapse" aria-labelledby="pmHistoryHeading"
             data-bs-parent="#pmPlanningAccordion">
            <div class="accordion-body">
                <p class="small text-muted">Approved resource count changes only: Manager, Process, previous and new counts, effective dates, remarks and who updated them.</p>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead><tr><th>Date / Time</th><th>Updated By</th><th>Manager</th><th>Process</th><th>Change Type</th><th>Previous (M / C / TL / MR)</th><th>New (M / C / TL / MR)</th><th>Effective Period</th><th>Remarks</th></tr></thead>
                        <tbody>
                        <?php foreach ($historyRows as $history):
                            $before = json_decode((string)($history['previous_counts_json'] ?? ''), true);
                            $after = json_decode((string)($history['new_counts_json'] ?? ''), true);
                            if (!is_array($before)) $before = [];
                            if (!is_array($after)) $after = [];
                            $formatCounts = static function(array $v): string {
                                return (int)($v['maker'] ?? 0).' / '.(int)($v['checker'] ?? 0).' / '.(int)($v['tl'] ?? 0).' / '.(int)($v['mr'] ?? 0);
                            };
                        ?>
                            <tr>
                                <td><?= e($history['created_at']) ?></td>
                                <td><?= e($history['changed_by_name'] ?? 'System / Scheduled') ?></td>
                                <td><?= e($history['manager_name'] ?? '—') ?></td>
                                <td><?= e($history['process_name'] ?? '—') ?><br><small class="text-muted"><?= e($history['process_code'] ?? '') ?></small></td>
                                <td><?= e(ucwords(str_replace('_',' ',(string)$history['action_type']))) ?></td>
                                <td><?= e($formatCounts($before)) ?></td>
                                <td><?= e($formatCounts($after)) ?></td>
                                <td><?= e($history['effective_from'] ?: '—') ?><?= !empty($history['effective_until']) ? ' to '.e($history['effective_until']) : '' ?></td>
                                <td><?= e($history['remarks'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$historyRows): ?><tr><td colspan="9" class="text-center text-muted">No resource changes recorded yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
<script>
(function () {
    const permanent = document.getElementById('pmChangePermanent');
    const temporary = document.getElementById('pmChangeTemporary');
    const endWrap = document.getElementById('pmTemporaryEndDateWrap');
    const endDate = document.getElementById('pmEffectiveUntil');
    const startDate = document.querySelector('input[name="effective_from"]');
    function updateChangeType() {
        const isTemporary = !!(temporary && temporary.checked);
        if (endWrap) endWrap.hidden = !isTemporary;
        if (endDate) {
            endDate.disabled = !isTemporary;
            endDate.required = isTemporary;
            if (!isTemporary) endDate.value = '';
            if (startDate) endDate.min = startDate.value || endDate.min;
        }
    }
    if (permanent) permanent.addEventListener('change', updateChangeType);
    if (temporary) temporary.addEventListener('change', updateChangeType);
    if (startDate) startDate.addEventListener('change', updateChangeType);
    updateChangeType();
})();

document.querySelectorAll('.js-approved-part').forEach(function(input){
    input.addEventListener('input', function(){
        const row = input.closest('tr');
        if (!row) return;
        let total = 0;
        row.querySelectorAll('.js-approved-part').forEach(function(part){
            total += Math.max(0, parseInt(part.value || '0', 10) || 0);
        });
        const output = row.querySelector('.js-approved-total');
        if (output) output.textContent = String(total);
    });
});

document.querySelectorAll('.js-bench-percent').forEach(function(input){
    input.addEventListener('input', function(){
        const approvedTotal=Number(input.dataset.approvedTotal||0);
        const percent=Math.max(0,Math.min(100,Number(input.value||0)));
        const count=Math.ceil(approvedTotal*percent/100);
        const output=input.closest('tr').querySelector('.js-bench-count');
        if(output) output.textContent=String(count);
    });
});


// Update only the schedule panel when its Manager / Process dropdown changes.
// This keeps the rest of Process Management on screen and avoids a full-page reload.
document.addEventListener('change', async function(event){
    const select = event.target;
    if (!select || !select.classList || !select.classList.contains('js-schedule-selector')) return;

    const form = select.closest('form');
    const panel = document.querySelector('#pmSchedulePanel .accordion-body');
    if (!form || !panel) return;

    const url = new URL(form.action, window.location.href);
    const managerSelect = form.querySelector('[name="schedule_manager_id"]');
    const processSelect = form.querySelector('[name="schedule_process_id"]');
    url.searchParams.set('schedule_manager_id', managerSelect ? managerSelect.value : '');
    if (select.name === 'schedule_manager_id') {
        url.searchParams.delete('schedule_process_id');
    } else if (processSelect && processSelect.value) {
        url.searchParams.set('schedule_process_id', processSelect.value);
    } else {
        url.searchParams.delete('schedule_process_id');
    }

    const oldMarkup = panel.innerHTML;
    panel.setAttribute('aria-busy', 'true');
    try {
        const response = await fetch(url.toString(), {
            method: 'GET',
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        });
        if (!response.ok) throw new Error('Unable to load Manager / Process options.');
        const html = await response.text();
        const parsed = new DOMParser().parseFromString(html, 'text/html');
        const updatedPanel = parsed.querySelector('#pmSchedulePanel .accordion-body');
        if (!updatedPanel) throw new Error('Schedule panel was not found in the response.');
        panel.innerHTML = updatedPanel.innerHTML;
        window.history.replaceState({}, '', url.toString());
    } catch (error) {
        panel.innerHTML = oldMarkup;
        console.error(error);
        window.alert('Manager / Process options could not be refreshed. Please try again.');
    } finally {
        panel.removeAttribute('aria-busy');
    }
});

</script>
<?php layout_footer(); ?>
