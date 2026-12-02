<?php
function e(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): void
{
    if (!current_user()) {
        redirect('login.php');
    }
}

function roles(array $allowed): void
{
    require_login();
    if (!in_array(current_user()['role'], $allowed, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
}

function is_privileged(): bool
{
    return in_array(current_user()['role'] ?? '', ['super_admin', 'admin', 'hr', 'approver'], true);
}

function csrf_field(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

function verify_csrf(): void
{
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST' &&
        !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')
    ) {
        http_response_code(419);
        exit('Invalid security token. Refresh and try again.');
    }
}

function audit(PDO $pdo, int $actor, string $action, ?int $employeeId = null, ?array $old = null, ?array $new = null): void
{
    $s = $pdo->prepare("INSERT INTO employee_audit_logs(employee_id,actor_id,action,old_data,new_data,ip_address) VALUES(?,?,?,?,?,?)");
    $s->execute([
        $employeeId,
        $actor,
        $action,
        $old ? json_encode($old) : null,
        $new ? json_encode($new) : null,
        $_SERVER['REMOTE_ADDR'] ?? null
    ]);
}

function manager_scope_sql(): string
{
    return current_user()['role'] === 'manager'
        ? ' AND e.manager_id = ' . (int) current_user()['id']
        : '';
}

function movement_eligibility(?string $doj, ?string $last): string
{
    if ($last && strtotime($last) > strtotime('-6 months')) {
        return 'Low';
    }
    if (!$doj) {
        return 'Low';
    }
    $months = (int) ((time() - strtotime($doj)) / (86400 * 30.4375));
    return $months > 12 ? 'High' : ($months >= 6 ? 'Medium' : 'Low');
}

function app_mail(PDO $pdo, array $config, string $event, string $subject, string $body): void
{
    $q = $pdo->prepare("SELECT recipient_type,email FROM email_recipients WHERE event_key=? AND is_active=1");
    $q->execute([$event]);
    $rows = $q->fetchAll();

    $to = [];
    $cc = [];
    foreach ($rows as $r) {
        if ($r['recipient_type'] === 'to') {
            $to[] = $r['email'];
        } else {
            $cc[] = $r['email'];
        }
    }

    $status = 'disabled';
    $err = null;

    if (($config['mail']['enabled'] ?? false) && $to) {
        $headers = "From: " . ($config['mail']['from_name'] ?? 'Unire RMS') .
            " <" . ($config['mail']['from_email'] ?? 'noreply@example.com') . ">\r\n";
        if ($cc) {
            $headers .= "Cc: " . implode(',', $cc) . "\r\n";
        }
        $headers .= "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n";
        $status = @mail(implode(',', $to), $subject, $body, $headers) ? 'sent' : 'failed';
        if ($status === 'failed') {
            $err = 'PHP mail() returned false. Configure server SMTP/relay.';
        }
    } elseif (!$to) {
        $status = 'failed';
        $err = 'No active To recipients configured.';
    }

    $s = $pdo->prepare("INSERT INTO email_notification_logs(event_key,recipient_to,recipient_cc,subject,body,status,error_message) VALUES(?,?,?,?,?,?,?)");
    $s->execute([$event, implode(',', $to), implode(',', $cc), $subject, $body, $status, $err]);
}

function layout_header(string $title): void
{
    $layoutUser = current_user();
    $currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');

    echo '<!doctype html><html lang="en"><head>';
    echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="theme-color" content="#ffffff"><title>' . e($title) . ' | UNIRE RMS</title>';
    echo '<link rel="preconnect" href="https://fonts.googleapis.com">';
    echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
    echo '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '<link href="assets/style.css?v=5" rel="stylesheet"></head><body class="rms-app">';

    echo '<nav class="navbar app-navbar navbar-expand-lg">';
    echo '<a class="navbar-brand app-brand" href="index.php"><img src="assets/images/unire-logo.png" alt="UNIRE"><span class="brand-rms">RMS</span></a>';
    echo '<div class="ms-auto d-flex align-items-center gap-3">';

    if ($layoutUser) {
        echo '<span class="app-user-name">' . e($layoutUser['name'] ?? '') . '</span>';
        echo '<span class="app-role-badge">' . e(str_replace('_', ' ', $layoutUser['role'] ?? '')) . '</span>';
        echo '<a class="app-logout" href="logout.php">Logout</a>';
    }

    echo '</div></nav>';
    echo '<div class="app-layout">';

    if ($layoutUser) {
        require __DIR__ . '/sidebar.php';
    }

    echo '<main class="app-main"><div class="app-page-heading"><div><span class="page-eyebrow">UNIRE RESOURCE MANAGEMENT</span><h1>' . e($title) . '</h1></div>';
    echo '<span class="page-heading-mark">UNIRE <b>RMS</b></span></div>';
}

function layout_footer(): void
{
    echo '<footer class="app-footer"><span>© ' . date('Y') . ' Unire Business Solutions Pvt Ltd</span><span>People. Process. Progress.</span></footer>';
    echo '</main></div>';
    echo '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>';
    echo '</body></html>';
}
