<?php
// Variables are supplied by layout_header():
// $layoutUser = current_user();
// $currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');

$sidebarRole = strtolower(trim((string) ($layoutUser['role'] ?? '')));
$sidebarRole = str_replace([' ', '-'], '_', $sidebarRole);

$sidebarLinks = [
    ['href' => 'index.php', 'label' => 'Dashboard', 'icon' => '▦', 'roles' => null],
    ['href' => 'employees.php', 'label' => 'All Employees', 'icon' => '♙', 'roles' => null],
    ['href' => 'employee_form.php', 'label' => 'Add New Resource', 'icon' => '＋', 'roles' => ['hr', 'admin', 'super_admin']],
    ['href' => 'bulk_upload.php', 'label' => 'Bulk Upload', 'icon' => '⇧', 'roles' => ['hr', 'admin', 'super_admin']],
    ['href' => 'hr_employee_status.php', 'label' => 'Exit & Leave Management', 'icon' => '▣', 'roles' => ['hr', 'admin', 'super_admin']],
    ['href' => 'movement.php', 'label' => 'Employee Movement', 'icon' => '⇄', 'roles' => null],
    ['href' => 'resource_request.php', 'label' => 'New Team Member Request', 'icon' => '＋', 'roles' => ['manager', 'hr', 'admin', 'super_admin', 'training_manager']],
    ['href' => 'requests.php', 'label' => 'My / Incoming Requests', 'icon' => '▤', 'roles' => ['manager', 'training_manager', 'hr', 'admin', 'super_admin']],
    ['href' => 'all_requests.php', 'label' => 'All Requests', 'icon' => '☷', 'roles' => ['admin', 'super_admin', 'approver']],
    ['href' => 'approvals.php', 'label' => 'Final Approval', 'icon' => '✓', 'roles' => ['approver', 'admin', 'super_admin']],
    ['href' => 'reports.php', 'label' => 'Reports', 'icon' => '▥', 'roles' => ['hr', 'admin', 'super_admin', 'approver']],
    ['href' => 'process_management.php', 'label' => 'Process Management', 'icon' => '▦', 'roles' => ['hr', 'admin', 'approver', 'super_admin']],
    ['href' => 'masters.php', 'label' => 'Master Management', 'icon' => '⚙', 'roles' => ['admin', 'super_admin']],
    ['href' => 'email_settings.php', 'label' => 'Email Settings', 'icon' => '✉', 'roles' => ['super_admin']],
    ['href' => 'users.php', 'label' => 'User Management', 'icon' => '♧', 'roles' => ['super_admin']],
    ['href' => 'audit.php', 'label' => 'Audit Logs', 'icon' => '◷', 'roles' => ['hr', 'admin', 'super_admin', 'approver']],
    ['href' => 'resource_audit.php', 'label' => 'Resource Data Audit', 'icon' => '⌕', 'roles' => ['hr', 'admin', 'super_admin', 'approver', 'manager']]
];

$managerMenu = [
    'index.php',
    'employees.php',
    'movement.php',
    'resource_request.php',
    'requests.php',
    'resource_audit.php'
];

$trainingManagerMenu = [
    'index.php',
    'employees.php',
    'movement.php',
    'resource_request.php',
    'requests.php'
];

echo '<aside class="app-sidebar">';
echo '<div class="sidebar-caption">WORKSPACE</div>';
echo '<nav class="sidebar-nav">';

foreach ($sidebarLinks as $link) {
    $href = $link['href'];

    if ($sidebarRole === 'super_admin') {
        $allowed = true;
    } elseif ($sidebarRole === 'manager') {
        $allowed = in_array($href, $managerMenu, true);
    } elseif ($sidebarRole === 'training_manager') {
        $allowed = in_array($href, $trainingManagerMenu, true);
    } else {
        $allowed = $link['roles'] === null ||
            in_array($sidebarRole, $link['roles'] ?? [], true);
    }

    if (!$allowed) {
        continue;
    }

    $active = ($currentPage === $href) ? ' active' : '';

    echo '<a class="side-link' . $active . '" href="' . e($href) . '"' .
        ($active !== '' ? ' aria-current="page"' : '') . '>';
    echo '<span class="side-icon" aria-hidden="true">' . e($link['icon']) . '</span>';
    echo '<span>' . e($link['label']) . '</span>';
    echo '</a>';
}

echo '</nav>';
echo '<div class="sidebar-bottom">';
echo '<span class="sidebar-bottom-mark">U</span>';
echo '<span><strong>UNIRE RMS</strong><small>Resource Management</small></span>';
echo '</div>';
echo '</aside>';
