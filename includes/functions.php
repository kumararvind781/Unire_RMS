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
// Shared employee movement eligibility rules.
// Maker employees: <12 months = Low, 12-18 months = Medium, >18 months = High.
// Checker employees currently in Training are always High.
function movement_eligibility(?string $doj, ?string $last, string $employeeRole = '', string $status = ''): string
{
    if (strcasecmp(trim($employeeRole), 'Checker') === 0 && strcasecmp(trim($status), 'Training') === 0) {
        return 'High';
    }

    try {
        if (!$doj) {
            return 'Low';
        }

        $today = new DateTimeImmutable('today');
        $baseline = new DateTimeImmutable($doj);

        if ($baseline > $today) {
            return 'Low';
        }

        if ($last) {
            try {
                $movementDate = new DateTimeImmutable($last);
                if ($movementDate > $baseline && $movementDate <= $today) {
                    $baseline = $movementDate;
                }
            } catch (Throwable $ignored) {
                // Invalid movement dates are ignored; DOJ remains the baseline.
            }
        }

        $twelveMonths = $baseline->modify('+12 months');
        $eighteenMonths = $baseline->modify('+18 months');

        if ($today < $twelveMonths) {
            return 'Low';
        }
        if ($today <= $eighteenMonths) {
            return 'Medium';
        }
        return 'High';
    } catch (Throwable $e) {
        return 'Low';
    }
}

function app_mail(PDO $pdo, array $config, string $event, string $subject, string $body,
    array $extraTo = [], array $extraCc = [], array $extraBcc = []): void
{
    // Recipients (including optional BCC) are maintained only on Email Notification Settings.
    $q = $pdo->prepare("
        SELECT recipient_type, email
        FROM email_recipients
        WHERE event_key = ? AND is_active = 1
    ");
    $q->execute([$event]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);

    $to = $cc = $bcc = [];
    foreach ($rows as $r) {
        $email = trim((string)($r['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        if (($r['recipient_type'] ?? '') === 'to') {
            $to[] = $email;
        } elseif (($r['recipient_type'] ?? '') === 'cc') {
            $cc[] = $email;
        } elseif (($r['recipient_type'] ?? '') === 'bcc') {
            $bcc[] = $email;
        }
    }

    $valid = static fn($v) => is_string($v) && filter_var(trim($v), FILTER_VALIDATE_EMAIL);
    $to = array_values(array_unique(array_filter(array_merge($to, $extraTo), $valid)));
    $cc = array_values(array_unique(array_filter(array_merge($cc, $extraCc), $valid)));
    $bcc = array_values(array_unique(array_filter(array_merge($bcc, $extraBcc), $valid)));
    $cc = array_values(array_diff($cc, $to));
    $bcc = array_values(array_diff($bcc, $to, $cc));

    $status = 'disabled';
    $err = null;

    if (!$to) {
        $status = 'failed';
        $err = 'No valid To recipients resolved for this event.';
    } elseif (!(bool)($config['mail']['enabled'] ?? false)) {
        $status = 'disabled';
        $err = 'Mail transport is disabled in config/config.php (mail.enabled=false).';
    } else {
        $fromEmail = (string)($config['mail']['from_email'] ?? 'noreply@unire.co.in');
        $fromName = (string)($config['mail']['from_name'] ?? 'Unire RMS');
        $headers = "From: {$fromName} <{$fromEmail}>\r\n";
        $headers .= "Reply-To: {$fromEmail}\r\n";
        if ($cc) {
            $headers .= 'Cc: ' . implode(',', $cc) . "\r\n";
        }
        if ($bcc) {
            $headers .= 'Bcc: ' . implode(',', $bcc) . "\r\n";
        }

        $body .= "\n\n----------------------------------------\n";
        $body .= "This is an automated notification from UNIRE RMS. Please do not reply to this email. This mailbox is not monitored.\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

        $status = @mail(implode(',', $to), $subject, $body, $headers) ? 'sent' : 'failed';
        if ($status === 'failed') {
            $err = 'PHP mail() returned false. Check server mail logs / SMTP relay configuration.';
        }
    }

    // Support both database versions: older log tables may not have recipient_bcc.
    $logColumns = $pdo->query("SHOW COLUMNS FROM email_notification_logs")->fetchAll(PDO::FETCH_COLUMN);
    $hasBccLog = in_array('recipient_bcc', $logColumns, true);

    if ($hasBccLog) {
        $log = $pdo->prepare("
            INSERT INTO email_notification_logs
                (event_key, recipient_to, recipient_cc, recipient_bcc, subject, body, status, error_message)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $log->execute([$event, implode(',', $to), implode(',', $cc), implode(',', $bcc), $subject, $body, $status, $err]);
    } else {
        $log = $pdo->prepare("
            INSERT INTO email_notification_logs
                (event_key, recipient_to, recipient_cc, subject, body, status, error_message)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $log->execute([$event, implode(',', $to), implode(',', $cc), $subject, $body, $status, $err]);
    }
}

function app_user_email(PDO $pdo, int $userId): ?string
{
    if ($userId <= 0) return null;
    $stmt=$pdo->prepare("SELECT email FROM users WHERE id=? AND is_active=1 LIMIT 1");
    $stmt->execute([$userId]); $email=trim((string)$stmt->fetchColumn());
    return filter_var($email,FILTER_VALIDATE_EMAIL) ? $email : null;
}

/** Reports To user first; fallback role order is Admin, HR, Super Admin. */
function app_reporting_manager_or_fallback_emails(PDO $pdo, int $userId): array
{
    if ($userId > 0) {
        $stmt=$pdo->prepare("SELECT r.email FROM users u LEFT JOIN users r ON r.id=u.manager_id AND r.is_active=1 WHERE u.id=? AND u.is_active=1 LIMIT 1");
        $stmt->execute([$userId]); $email=trim((string)$stmt->fetchColumn());
        if (filter_var($email,FILTER_VALIDATE_EMAIL)) return [$email];
    }
    foreach (['admin','hr','super_admin'] as $role) {
        $stmt=$pdo->prepare("SELECT email FROM users WHERE role=? AND is_active=1 AND email IS NOT NULL AND email<>'' ORDER BY id");
        $stmt->execute([$role]); $emails=[];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) { $email=trim((string)$email); if (filter_var($email,FILTER_VALIDATE_EMAIL)) $emails[]=$email; }
        if ($emails) return array_values(array_unique($emails));
    }
    return [];
}
function app_movement_final_approver_emails(PDO $pdo, int $targetManagerId): array
{ return app_reporting_manager_or_fallback_emails($pdo,$targetManagerId); }
function app_movement_email_summary(array $m): string
{
    return "Request Code: ".($m['request_code']??'-')."\nEmployee: ".($m['employee_name']??'-')." (".($m['emp_code']??'-').")\nFrom Manager: ".($m['current_manager']??'-')."\nTo Manager: ".($m['target_manager']??'-')."\nPrevious Process: ".($m['old_process_name']??'-')."\nRequested Process: ".($m['new_process_name']??'-')."\nMovement Reason: ".($m['movement_reason']??'-')."\n";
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
