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

/**
 * Shared employee classification rules used by Dashboard, Process Management
 * and Resource Data Audit. Keep aliases internal to application SQL.
 */
function app_active_employee_sql(string $employeeAlias = 'e'): string
{
    return "{$employeeAlias}.status NOT IN ('Left','Resigned','Absconding','Long Leave','Asked to Leave','Terminated')
        AND (
            COALESCE({$employeeAlias}.exit_case,'Active')='Active'
            OR ({$employeeAlias}.status='Training' AND COALESCE({$employeeAlias}.account_status,'Working')='Working')
        )
        AND COALESCE({$employeeAlias}.account_status,'Working')<>'Left'";
}

function app_billable_employee_sql(string $employeeAlias = 'e', string $userAlias = 'u'): string
{
    return "{$employeeAlias}.status='Working'
        AND COALESCE({$employeeAlias}.billing_type,'Billable')='Billable'
        AND COALESCE({$userAlias}.role,'')<>'training_manager'
        AND LOWER(TRIM(COALESCE({$employeeAlias}.employee_role,''))) NOT IN ('mr','management resource')";
}

function app_non_billable_employee_sql(string $employeeAlias = 'e', string $userAlias = 'u'): string
{
    return "(
        COALESCE({$userAlias}.role,'')='training_manager'
        OR COALESCE({$employeeAlias}.billing_type,'')='Non-Billable'
        OR {$employeeAlias}.status IN ('Bench','Training')
    )";
}

function app_management_resource_sql(string $employeeAlias = 'e', string $userAlias = 'u'): string
{
    return "(
        COALESCE({$employeeAlias}.billing_type,'')='Management Resource'
        OR LOWER(TRIM(COALESCE({$employeeAlias}.employee_role,''))) IN ('mr','management resource')
    )
    AND COALESCE({$userAlias}.role,'')<>'training_manager'
    AND COALESCE({$employeeAlias}.billing_type,'')<>'Non-Billable'
    AND {$employeeAlias}.status NOT IN ('Bench','Training')";
}

function app_effective_billing_type_sql(string $employeeAlias = 'e', string $userAlias = 'u'): string
{
    $active = app_active_employee_sql($employeeAlias);
    $billable = app_billable_employee_sql($employeeAlias, $userAlias);
    $nonBillable = app_non_billable_employee_sql($employeeAlias, $userAlias);
    $managementResource = app_management_resource_sql($employeeAlias, $userAlias);

    return "(CASE
        WHEN {$active} THEN
            CASE
                WHEN {$nonBillable} THEN 'Non-Billable'
                WHEN {$managementResource} THEN 'Management Resource'
                WHEN {$billable} THEN 'Billable'
                ELSE COALESCE({$employeeAlias}.billing_type,'Billable')
            END
        ELSE COALESCE({$employeeAlias}.billing_type,'Billable')
    END)";
}

/**
 * Convert the existing plain-text notification body into a branded, responsive
 * HTML email while retaining a readable plain-text alternative.
 */
function app_mail_render_html(string $subject, string $body, string $logoCid, string $appUrl = ''): string
{
    $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $lines = preg_split('/\r\n|\r|\n/', trim($body));
    $rows = [];
    $paragraphs = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || preg_match('/^-{5,}$/', $line)) {
            continue;
        }

        // Preserve key/value detail lines as a two-column table.
        if (preg_match('/^([A-Za-z][A-Za-z0-9 _()\/-]{1,45}):\s*(.*)$/u', $line, $m)) {
            $rows[] = [$m[1], $m[2]];
        } else {
            $paragraphs[] = $line;
        }
    }

    $statusText = '';
    foreach ($rows as [$label, $value]) {
        if (strcasecmp($label, 'Status') === 0 || strcasecmp($label, 'Current Status') === 0) {
            $statusText = $value;
            break;
        }
    }
    $decisionText = '';
    foreach ($rows as [$label, $value]) {
        if (strcasecmp($label, 'Manager Decision') === 0 || strcasecmp($label, 'Decision') === 0) {
            $decisionText = strtoupper($value);
            break;
        }
    }

    $badgeText = $decisionText !== '' ? $decisionText : $statusText;
    $badgeColor = '#64748b';
    if (preg_match('/approve|completed|complete|sent to final/i', $badgeText)) {
        $badgeColor = '#15803d';
    } elseif (preg_match('/reject|failed/i', $badgeText)) {
        $badgeColor = '#b91c1c';
    } elseif (preg_match('/pending|awaiting/i', $badgeText)) {
        $badgeColor = '#b45309';
    }

    $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>';
    $html .= '<body style="margin:0;padding:24px 10px;background:#f3f6f9;font-family:Arial,Helvetica,sans-serif;color:#243447;">';
    $html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:680px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;">';
    $html .= '<tr><td style="background:#173b56;padding:22px 28px;">';
    $html .= '<img src="cid:' . $esc($logoCid) . '" alt="Unire" width="138" style="display:block;width:138px;max-width:100%;height:auto;border:0;">';
    $html .= '<div style="margin-top:12px;color:#dceaf4;font-size:11px;letter-spacing:1.2px;">RESOURCE MANAGEMENT SYSTEM</div>';
    $html .= '</td></tr>';
    $html .= '<tr><td style="padding:26px 28px 10px;">';
    $html .= '<div style="font-size:20px;font-weight:700;color:#173b56;line-height:1.35;">' . $esc($subject) . '</div>';
    if ($badgeText !== '') {
        $html .= '<div style="padding-top:14px;"><span style="display:inline-block;background:' . $badgeColor . ';color:#fff;border-radius:4px;padding:6px 10px;font-size:11px;font-weight:700;letter-spacing:.4px;">' . $esc($badgeText) . '</span></div>';
    }
    $html .= '</td></tr>';

    if ($paragraphs) {
        $html .= '<tr><td style="padding:8px 28px 12px;font-size:14px;line-height:1.65;color:#475569;">';
        foreach ($paragraphs as $paragraph) {
            $html .= '<p style="margin:0 0 9px;">' . $esc($paragraph) . '</p>';
        }
        $html .= '</td></tr>';
    }

    if ($rows) {
        $html .= '<tr><td style="padding:8px 28px 22px;">';
        $html .= '<div style="font-size:14px;font-weight:700;color:#173b56;margin:0 0 10px;">Request Details</div>';
        $html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-collapse:collapse;border:1px solid #e2e8f0;">';
        foreach ($rows as $index => [$label, $value]) {
            $bg = ($index % 2 === 0) ? '#f8fafc' : '#ffffff';
            $html .= '<tr style="background:' . $bg . ';">';
            $html .= '<td width="36%" valign="top" style="padding:10px 12px;border-bottom:1px solid #e2e8f0;color:#64748b;font-size:12px;font-weight:700;">' . $esc($label) . '</td>';
            $html .= '<td valign="top" style="padding:10px 12px;border-bottom:1px solid #e2e8f0;color:#243447;font-size:13px;line-height:1.5;word-break:break-word;">' . nl2br($esc($value)) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table></td></tr>';
    }

    if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL) && !str_contains($appUrl, 'your-domain.example')) {
        $html .= '<tr><td align="center" style="padding:0 28px 26px;">';
        $html .= '<a href="' . $esc(rtrim($appUrl, '/') . '/login.php') . '" style="display:inline-block;background:#173b56;color:#ffffff;text-decoration:none;font-size:13px;font-weight:700;padding:12px 22px;border-radius:5px;">Open UNIRE RMS</a>';
        $html .= '</td></tr>';
    }

    $html .= '<tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:18px 28px;text-align:center;">';
    $html .= '<div style="font-size:12px;font-weight:700;color:#173b56;">UNIRE Resource Management</div>';
    $html .= '<div style="margin-top:6px;font-size:11px;line-height:1.5;color:#64748b;">This is an automated notification from UNIRE RMS. Please do not reply to this email. This mailbox is not monitored.</div>';
    $html .= '</td></tr></table></body></html>';
    return $html;
}

function app_mail(PDO $pdo, array $config, string $event, string $subject, string $body,
    array $extraTo = [], array $extraCc = [], array $extraBcc = []): void
{
    try {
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
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            if (($r['recipient_type'] ?? '') === 'to') $to[] = $email;
            elseif (($r['recipient_type'] ?? '') === 'cc') $cc[] = $email;
            elseif (($r['recipient_type'] ?? '') === 'bcc') $bcc[] = $email;
        }

        $valid = static fn($v) => is_string($v) && filter_var(trim($v), FILTER_VALIDATE_EMAIL);
        $to = array_values(array_unique(array_filter(array_merge($to, $extraTo), $valid)));
        $cc = array_values(array_unique(array_filter(array_merge($cc, $extraCc), $valid)));
        $bcc = array_values(array_unique(array_filter(array_merge($bcc, $extraBcc), $valid)));
        $cc = array_values(array_diff($cc, $to));
        $bcc = array_values(array_diff($bcc, $to, $cc));

        $status = 'disabled';
        $err = null;
        $footer = "\n\n----------------------------------------\n"
            . "This is an automated notification from UNIRE RMS. Please do not reply to this email. "
            . "This mailbox is not monitored.\n";
        $loggedBody = $body . $footer;

        if (!$to) {
            $status = 'failed';
            $err = 'No valid To recipients resolved for this event.';
        } elseif (!(bool)($config['mail']['enabled'] ?? false)) {
            $status = 'disabled';
            $err = 'Mail transport is disabled in config/config.php (mail.enabled=false).';
        } else {
            $mailConfig = $config['mail'] ?? [];
            $fromEmail = trim((string)($mailConfig['from_email'] ?? $mailConfig['username'] ?? ''));
            $fromName = (string)($mailConfig['from_name'] ?? 'Unire RMS');

            try {
                if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
                    throw new RuntimeException('PHPMailer is not loaded. Run composer install in the RMS project directory.');
                }

                $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mailer->isSMTP();
                $mailer->Host = trim((string)($mailConfig['host'] ?? ''));
                $mailer->Port = (int)($mailConfig['port'] ?? 587);
                $mailer->SMTPAuth = true;
                $mailer->Username = trim((string)($mailConfig['username'] ?? ''));
                $mailer->Password = (string)($mailConfig['password'] ?? '');
                $encryption = strtolower(trim((string)($mailConfig['encryption'] ?? 'tls')));
                $mailer->SMTPSecure = ($encryption === 'ssl' || $encryption === 'smtps')
                    ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                    : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                $mailer->CharSet = 'UTF-8';
                $mailer->SMTPDebug = 0;
                $mailer->Timeout = 20;

                if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Invalid mail.from_email in config/config.php.');
                }
                $mailer->setFrom($fromEmail, $fromName);
                $mailer->addReplyTo($fromEmail, $fromName);
                foreach ($to as $email) $mailer->addAddress($email);
                foreach ($cc as $email) $mailer->addCC($email);
                foreach ($bcc as $email) $mailer->addBCC($email);

                // Preserve the notification subject in the outgoing email.
                $mailer->Subject = $subject;

                $appUrl = trim((string)($config['app']['url'] ?? ''));
                $logoPath = __DIR__ . '/../assets/images/unire-logo.png';
                $logoEmbedded = is_file($logoPath);
                $html = app_mail_render_html($subject, $body, 'unire_logo', $appUrl);
                $mailer->isHTML(true);
                $mailer->Body = $html;
                $mailer->AltBody = $loggedBody;
                if ($logoEmbedded) {
                    $mailer->addEmbeddedImage($logoPath, 'unire_logo', 'unire-logo.png', 'base64', 'image/png');
                }

                $mailer->send();
                $status = 'sent';
            } catch (Throwable $mailError) {
                $status = 'failed';
                $err = $mailError->getMessage();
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
            $log->execute([$event, implode(',', $to), implode(',', $cc), implode(',', $bcc), $subject, $loggedBody, $status, $err]);
        } else {
            $log = $pdo->prepare("
                INSERT INTO email_notification_logs
                    (event_key, recipient_to, recipient_cc, subject, body, status, error_message)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $log->execute([$event, implode(',', $to), implode(',', $cc), $subject, $loggedBody, $status, $err]);
        }
    } catch (Throwable $e) {
        // Email delivery/logging must never roll back or interrupt a saved RMS action.
        error_log('UNIRE RMS email notification error [' . $event . ']: ' . $e->getMessage());
    }
}

function app_user_email(PDO $pdo, int $userId): ?string
{
    if ($userId <= 0) return null;
    $stmt=$pdo->prepare("SELECT email FROM users WHERE id=? AND is_active=1 LIMIT 1");
    $stmt->execute([$userId]); $email=trim((string)$stmt->fetchColumn());
    return filter_var($email,FILTER_VALIDATE_EMAIL) ? $email : null;
}

function app_user_emails(PDO $pdo, array $userIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn(int $id): bool => $id > 0)));
    if (!$ids) return [];

    try {
        $stmt = $pdo->prepare(
            "SELECT email FROM users WHERE is_active=1 AND id IN (" .
            implode(',', array_fill(0, count($ids), '?')) . ")"
        );
        $stmt->execute($ids);
    } catch (Throwable $e) {
        error_log('UNIRE RMS recipient lookup failed: ' . $e->getMessage());
        return [];
    }
    $emails = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $email = trim((string)$value);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[] = $email;
    }
    return array_values(array_unique($emails));
}

function app_role_emails(PDO $pdo, array $roles): array
{
    $allowedRoles = ['hr', 'approver', 'admin', 'super_admin', 'manager', 'training_manager'];
    $roles = array_values(array_unique(array_intersect($allowedRoles, array_map('strval', $roles))));
    if (!$roles) return [];

    try {
        $stmt = $pdo->prepare(
            "SELECT email FROM users WHERE is_active=1 AND role IN (" .
            implode(',', array_fill(0, count($roles), '?')) . ")
             AND email IS NOT NULL AND TRIM(email)<>'' ORDER BY id"
        );
        $stmt->execute($roles);
    } catch (Throwable $e) {
        error_log('UNIRE RMS role recipient lookup failed: ' . $e->getMessage());
        return [];
    }
    $emails = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $email = trim((string)$value);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[] = $email;
    }
    return array_values(array_unique($emails));
}

/** Email addresses for both sides of an employee movement. */
function app_movement_manager_emails(PDO $pdo, array $movement): array
{
    return app_user_emails($pdo, [
        (int)($movement['source_manager_id'] ?? 0),
        (int)($movement['current_manager_id'] ?? 0),
        (int)($movement['target_manager_id'] ?? 0)
    ]);
}

/** Active users who can act as Final Approver in the RMS approval workflow. */
function app_movement_final_approver_emails(PDO $pdo, int $unusedTargetManagerId = 0): array
{
    try {
        $stmt = $pdo->query("
            SELECT email
            FROM users
            WHERE is_active=1
              AND (role='approver' OR can_final_approve=1)
              AND email IS NOT NULL AND TRIM(email)<>''
            ORDER BY id
        ");
    } catch (Throwable $e) {
        // Compatibility fallback for an older database before can_final_approve migration.
        try {
            $stmt = $pdo->query("
                SELECT email FROM users
                WHERE is_active=1 AND role='approver'
                  AND email IS NOT NULL AND TRIM(email)<>''
                ORDER BY id
            ");
        } catch (Throwable $fallbackError) {
            error_log('UNIRE RMS Final Approver lookup failed: ' . $fallbackError->getMessage());
            return [];
        }
    }
    $emails = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $email = trim((string)$value);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[] = $email;
    }
    return array_values(array_unique($emails));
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
