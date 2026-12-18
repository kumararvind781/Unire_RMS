<?php
// Variables are supplied by layout_header():
// $layoutUser, $currentPage and the application's PDO connection.

$sidebarRole = strtolower(trim((string) ($layoutUser['role'] ?? '')));
$sidebarRole = str_replace([' ', '-'], '_', $sidebarRole);

// Treat combined labels containing "approver" as the Final Approver role.
if (strpos($sidebarRole, 'approver') !== false) {
    $sidebarRole = 'approver';
}

$sidebarLinks = [
    ['href' => 'index.php', 'label' => 'Dashboard', 'icon' => '▦'],
    ['href' => 'employees.php', 'label' => 'All Employees', 'icon' => '♙'],
    ['href' => 'movement.php', 'label' => 'Employee Movement', 'icon' => '⇄'],
    ['href' => 'requests.php', 'label' => 'My / Incoming Requests', 'icon' => '▤'],
    ['href' => 'resource_request.php', 'label' => 'New Team Member Request', 'icon' => '＋'],
    ['href' => 'employee_form.php', 'label' => 'Add New Resource', 'icon' => '＋'],
    ['href' => 'bulk_upload.php', 'label' => 'Bulk Upload', 'icon' => '⇧'],
    ['href' => 'hr_employee_status.php', 'label' => 'Exit & Leave Management', 'icon' => '▣'],
    ['href' => 'all_requests.php', 'label' => 'All Requests', 'icon' => '☷'],
    ['href' => 'approvals.php', 'label' => 'Final Approval', 'icon' => '✓'],
    ['href' => 'reports.php', 'label' => 'Reports', 'icon' => '▥'],
    ['href' => 'process_management.php', 'label' => 'Process Management', 'icon' => '▦'],
    ['href' => 'masters.php', 'label' => 'Master Management', 'icon' => '⚙'],
    ['href' => 'email_settings.php', 'label' => 'Email Settings', 'icon' => '✉'],
    ['href' => 'users.php', 'label' => 'User Management', 'icon' => '♧'],
    ['href' => 'audit.php', 'label' => 'Audit Logs', 'icon' => '◷'],
    ['href' => 'resource_audit.php', 'label' => 'Resource Data Audit', 'icon' => '⌕']
];

// Count only requests currently awaiting a decision from the logged-in user.
$pendingRequestCount = 0;
$finalApprovalCount = 0;
$sidebarUserId = (int) ($layoutUser['id'] ?? 0);
$sidebarCanFinalApprove = false;
global $pdo;
try {
    if ($sidebarUserId > 0 && isset($pdo) && $pdo instanceof PDO) {
        $sidebarApprovalStmt = $pdo->prepare("SELECT can_final_approve FROM users WHERE id = ?");
        $sidebarApprovalStmt->execute([$sidebarUserId]);
        $sidebarCanFinalApprove = (int)$sidebarApprovalStmt->fetchColumn() === 1;
    }
} catch (Throwable $e) {
    $sidebarCanFinalApprove = false;
}


try {
    global $pdo;

    if (isset($pdo) && $pdo instanceof PDO) {
        // Final Approval badge: all movement and resource requests waiting for final approval.
        $finalMovementCount = (int) $pdo->query("
            SELECT COUNT(*)
            FROM movement_requests
            WHERE approval_stage = 'pending_final'
        ")->fetchColumn();

        $finalResourceCount = (int) $pdo->query("
            SELECT COUNT(*)
            FROM resource_requests
            WHERE status = 'pending_final'
        ")->fetchColumn();

        $finalApprovalCount = $finalMovementCount + $finalResourceCount;
    }

    if ($sidebarUserId > 0 && isset($pdo) && $pdo instanceof PDO) {
        if ($sidebarRole === 'manager') {
            $movementCountStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM movement_requests m
                LEFT JOIN users source_user
                  ON source_user.id = COALESCE(NULLIF(m.source_manager_id, 0), m.current_manager_id)
                WHERE m.approval_stage = 'pending_manager'
                  AND (
                    CASE
                      WHEN source_user.role = 'training_manager' THEN m.target_manager_id
                      ELSE COALESCE(NULLIF(m.source_manager_id, 0), m.current_manager_id)
                    END
                  ) = ?
            ");
            $movementCountStmt->execute([$sidebarUserId]);
            $pendingMovementCount = (int) $movementCountStmt->fetchColumn();

            $resourceCountStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM resource_requests
                WHERE status = 'pending_current_manager'
                  AND current_manager_id = ?
            ");
            $resourceCountStmt->execute([$sidebarUserId]);
            $pendingResourceCount = (int) $resourceCountStmt->fetchColumn();

            $pendingRequestCount = $pendingMovementCount + $pendingResourceCount;

        } elseif ($sidebarRole === 'training_manager') {
            $movementCountStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM movement_requests
                WHERE approval_stage = 'pending_training'
                  AND COALESCE(NULLIF(target_training_manager_id, 0), target_manager_id) = ?
            ");
            $movementCountStmt->execute([$sidebarUserId]);
            $pendingMovementCount = (int) $movementCountStmt->fetchColumn();

            $resourceCountStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM resource_requests
                WHERE status = 'pending_current_manager'
                  AND current_manager_id = ?
            ");
            $resourceCountStmt->execute([$sidebarUserId]);
            $pendingResourceCount = (int) $resourceCountStmt->fetchColumn();

            $pendingRequestCount = $pendingMovementCount + $pendingResourceCount;

        } elseif ($sidebarRole === 'hr') {
            $stmt = $pdo->query("
                SELECT COUNT(*)
                FROM resource_requests
                WHERE request_type = 'new_hire'
                  AND status = 'pending_hr'
            ");
            $pendingRequestCount = (int) $stmt->fetchColumn();

        } elseif (in_array($sidebarRole, ['admin', 'super_admin'], true)) {
            $movementCount = (int) $pdo->query("
                SELECT COUNT(*)
                FROM movement_requests
                WHERE approval_stage = 'pending_final'
            ")->fetchColumn();

            $resourceCount = (int) $pdo->query("
                SELECT COUNT(*)
                FROM resource_requests
                WHERE status = 'pending_final'
                   OR (request_type = 'new_hire' AND status = 'pending_hr')
            ")->fetchColumn();

            $pendingRequestCount = $movementCount + $resourceCount;

        } elseif ($sidebarRole === 'approver') {
            $movementCount = (int) $pdo->query("
                SELECT COUNT(*)
                FROM movement_requests
                WHERE approval_stage = 'pending_final'
            ")->fetchColumn();

            $resourceCount = (int) $pdo->query("
                SELECT COUNT(*)
                FROM resource_requests
                WHERE status = 'pending_final'
            ")->fetchColumn();

            $pendingRequestCount = $movementCount + $resourceCount;
        }
    }
} catch (Throwable $e) {
    // A sidebar count must never prevent the rest of the application from loading.
    $pendingRequestCount = 0;
}

// Sidebar visibility only. This does not change backend/page-level permissions.
$sidebarMaxItemByRole = [
    'manager' => 4,
    'training_manager' => 5,
    'approver' => 10,
    'admin' => 13,
    'hr' => 13,
    'super_admin' => 17
];

$sidebarMaxItem = $sidebarMaxItemByRole[$sidebarRole] ?? 0;

// Use explicit menu permissions for HR. HR needs All Requests and Process
// Management, but must not see Employee Movement or New Team Member Request.
// Explicit indexes also prevent HR from inheriting the Admin-only Master menu.
if ($sidebarRole === 'hr') {
    $sidebarAllowedItems = [1, 2, 4, 6, 7, 8, 9, 10, 11, 12];
} elseif ($sidebarRole === 'approver') {
    // Final Approver should not see New Team Member Request, Add New Resource,
    // Bulk Upload, or Exit & Leave Management. Keep All Requests and Final Approval.
    $sidebarAllowedItems = [1, 2, 4, 9, 10];
} else {
    $sidebarAllowedItems = range(1, $sidebarMaxItem);
}

// A Manager with Final Approval permission keeps Manager tabs and additionally
// receives company-wide All Requests and Final Approval tabs.
if ($sidebarCanFinalApprove && $sidebarRole === 'manager') {
    $sidebarAllowedItems = array_values(array_unique(array_merge($sidebarAllowedItems, [9, 10])));
}

echo '<aside class="app-sidebar">';
echo '<div class="sidebar-caption">WORKSPACE</div>';
echo '<nav class="sidebar-nav">';

foreach ($sidebarLinks as $index => $link) {
    $itemNumber = $index + 1;

    if (!in_array($itemNumber, $sidebarAllowedItems, true)) {
        continue;
    }

    $href = $link['href'];
    $active = ($currentPage === $href) ? ' active' : '';

    echo '<a class="side-link' . $active . '" href="' . e($href) . '"' .
        ($active !== '' ? ' aria-current="page"' : '') . '>';
    echo '<span class="side-icon" aria-hidden="true">' . e($link['icon']) . '</span>';
    echo '<span>' . e($link['label']) . '</span>';

    if ($href === 'requests.php') {
        $badgeClass = $pendingRequestCount > 0 ? 'bg-danger' : 'bg-secondary';
        echo '<span class="badge rounded-pill ' . $badgeClass . ' ms-auto">' .
            (int) $pendingRequestCount . '</span>';
    }

    if ($href === 'approvals.php') {
        $badgeClass = $finalApprovalCount > 0 ? 'bg-warning text-dark' : 'bg-secondary';
        echo '<span class="badge rounded-pill ' . $badgeClass . ' ms-auto">' .
            (int) $finalApprovalCount . '</span>';
    }

    echo '</a>';
}

// Self-service password change is available to every authenticated role.
$passwordHref = 'change_password.php';
$passwordActive = ($currentPage === $passwordHref) ? ' active' : '';
echo '<a class="side-link' . $passwordActive . '" href="' . e($passwordHref) . '"' .
    ($passwordActive !== '' ? ' aria-current="page"' : '') . '>';
echo '<span class="side-icon" aria-hidden="true">🔒</span>';
echo '<span>Change Password</span>';
echo '</a>';

echo '</nav>';
echo '<div class="sidebar-bottom">';
echo '<span class="sidebar-bottom-mark">U</span>';
echo '<span><strong>UNIRE RMS</strong><small>Resource Management</small></span>';
echo '</div>';
echo '</aside>';
