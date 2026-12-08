<?php
// Variables are supplied by layout_header():
// $layoutUser = current_user();
// $currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');

$sidebarRole = strtolower(trim((string) ($layoutUser['role'] ?? '')));
$sidebarRole = str_replace([' ', '-'], '_', $sidebarRole);

// Some user screens may display a combined label such as "Approver + Approver".
// Treat any role value containing "approver" as the Final Approver role.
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

// Final Approver should not see New Team Member Request, Add New Resource,
// Bulk Upload, or Exit & Leave Management. Keep All Requests and Final Approval.
$sidebarAllowedItems = ($sidebarRole === 'approver')
    ? [1, 2, 4, 9, 10]
    : range(1, $sidebarMaxItem);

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
    echo '</a>';
}

echo '</nav>';
echo '<div class="sidebar-bottom">';
echo '<span class="sidebar-bottom-mark">U</span>';
echo '<span><strong>UNIRE RMS</strong><small>Resource Management</small></span>';
echo '</div>';
echo '</aside>';
