<?php
// Variables are supplied by layout_header():
// $layoutUser, $currentPage and the application's PDO connection.

$sidebarRoles = user_roles();

// Keep the highest-level role for badge-count logic. Menu visibility itself
// comes only from the central access controller below.
$sidebarRole = 'manager';
// For the My / Incoming Requests badge, use the user's operational approval role
// before the generic Approver role. A Manager + Approver must see their assigned
// manager-stage count here; company-wide final approvals are counted separately.
foreach (['super_admin', 'admin', 'hr', 'training_manager', 'manager', 'approver'] as $candidateRole) {
    if (in_array($candidateRole, $sidebarRoles, true)) {
        $sidebarRole = $candidateRole;
        break;
    }
}
$sidebarHasManager = user_has_role('manager');
$sidebarHasApprover = user_has_role('approver');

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
    ['href' => 'resource_audit.php', 'label' => 'Resource Data Audit', 'icon' => '⌕'],
    ['href' => 'bitrix24_settings.php', 'label' => 'Bitrix24 Settings', 'icon' => '◈'],
    ['href' => 'access_management.php', 'label' => 'Access Management', 'icon' => '🔐']
];

// Optional local-only Super Admin utility. The ignored include is absent on live deployments.
$localHealthNav = __DIR__ . '/local_health_nav.php';
if (in_array('super_admin', $sidebarRoles, true) && is_file($localHealthNav)) {
    $healthLink = require $localHealthNav;
    if (is_array($healthLink)) $sidebarLinks[] = $healthLink;
}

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

// All sidebar visibility is resolved centrally. Keep menu indexes stable.
$sidebarAllowedItems = access_sidebar_items();

echo '<aside class="app-sidebar">';
echo '<div class="sidebar-caption">WORKSPACE</div>';
echo '<nav class="sidebar-nav">';

foreach ($sidebarLinks as $index => $link) {
    $itemNumber = $index + 1;

    if (!in_array($itemNumber, $sidebarAllowedItems, true)) {
        continue;
    }

    $href = $link['href'];

    // HR must not see Process Management or Final Approval in the sidebar.
    // Keep the menu item indexes stable for access_sidebar_items().
    if (user_has_role('hr') && in_array($href, ['process_management.php', 'approvals.php'], true)) {
        continue;
    }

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
