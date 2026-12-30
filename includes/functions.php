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
    // A manager who also has Approver access must not be restricted to their
    // own team when viewing company-wide employee data.
    return user_has_role('manager') && !user_has_role('approver')
        ? ' AND e.manager_id = ' . (int) current_user()['id']
        : '';
}
// Eligibility calculation rules
// Maker: movement in the last 6 months = Low; otherwise calculate from
// the latest of DOJ / movement date using the 12- and 18-month thresholds.
// Checker in Training: always High. Other non-Maker roles: no eligibility.
// The role/status arguments are optional for backward compatibility; callers
// displaying Checker eligibility must pass the employee's role and status.
function movement_eligibility(
    ?string $doj,
    ?string $last,
    ?string $role = null,
    ?string $status = null
): string {
    $normalizedRole = strtolower(trim((string) $role));
    $normalizedStatus = strtolower(trim((string) $status));

    if ($normalizedRole === 'checker' && $normalizedStatus === 'training') {
        return 'High';
    }

    if ($normalizedRole !== '' && $normalizedRole !== 'maker') {
        return '';
    }

    if (!$doj) {
        return 'Low';
    }

    try {
        $today = new DateTimeImmutable('today');
        $startDate = new DateTimeImmutable($doj);

        if ($last) {
            $movementDate = new DateTimeImmutable($last);

            // Any movement within the last 6 months keeps Maker eligibility Low.
            if ($movementDate >= $today->modify('-6 months')) {
                return 'Low';
            }

            // Use whichever is later: DOJ or latest movement date.
            if ($movementDate > $startDate) {
                $startDate = $movementDate;
            }
        }

        // A future start date is treated as Low.
        if ($startDate > $today) {
            return 'Low';
        }

        $diff = $startDate->diff($today);
        $months = ($diff->y * 12) + $diff->m;

        if ($months < 12) {
            return 'Low';
        }

        if ($months <= 18) {
            return 'Medium';
        }

        return 'High';
    } catch (Throwable $e) {
        // Invalid/missing date values should not break the employee listing.
        return 'Low';
    }
}



/* Restored original RMS employee and notification helpers. */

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

function app_movement_manager_emails(PDO $pdo, array $movement): array
{
    return app_user_emails($pdo, [
        (int)($movement['source_manager_id'] ?? 0),
        (int)($movement['current_manager_id'] ?? 0),
        (int)($movement['target_manager_id'] ?? 0)
    ]);
}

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

function app_mail(
    PDO $pdo,
    array $config,
    string $event,
    string $subject,
    string $body,
    array $extraTo = [],
    array $extraCc = []
): void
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

    // Merge automatic user recipients with the event's configured To/CC list.
    $to = array_values(array_unique(array_filter(array_merge($to, $extraTo), static fn($v) => filter_var($v, FILTER_VALIDATE_EMAIL))));
    $cc = array_values(array_unique(array_filter(array_merge($cc, $extraCc), static fn($v) => filter_var($v, FILTER_VALIDATE_EMAIL))));
    $cc = array_values(array_diff($cc, $to));

    $status = 'disabled';
    $err = null;

    if (($config['mail']['enabled'] ?? false) && $to) {
        $fromEmail = (string)($config['mail']['from_email'] ?? 'noreply@example.com');
        $fromName = (string)($config['mail']['from_name'] ?? 'Unire RMS');
        $headers = "From: " . $fromName . " <" . $fromEmail . ">\r\n";
        $headers .= "Reply-To: " . $fromEmail . "\r\n";
        if ($cc) {
            $headers .= "Cc: " . implode(',', $cc) . "\r\n";
        }
        $body .= "\n\n----------------------------------------\n";
        $body .= "This is an automated notification from UNIRE RMS. Please do not reply to this email. This mailbox is not monitored.\n";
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

/**
 * Return an active user's email address. User emails are used automatically
 * for movement workflow notifications; event To/CC remains configurable.
 */
function app_user_email(PDO $pdo, int $userId): ?string
{
    if ($userId <= 0) return null;
    $stmt = $pdo->prepare("SELECT email FROM users WHERE id = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$userId]);
    $email = trim((string)$stmt->fetchColumn());
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

/** Return active final approver RMS user IDs. */
function app_final_approver_ids(PDO $pdo): array
{
    $q = $pdo->query("SELECT id FROM users WHERE is_active=1 AND (role='approver' OR can_final_approve=1)");
    return array_values(array_unique(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))));
}

/** Return active final approver email addresses. */
function app_final_approver_emails(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT DISTINCT email
        FROM users
        WHERE is_active = 1
          AND email IS NOT NULL AND email <> ''
          AND (role = 'approver' OR can_final_approve = 1)
    ");
    $emails = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
        $email = trim((string)$email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[] = $email;
    }
    return array_values(array_unique($emails));
}

/** Build a readable movement summary for email bodies. */
function app_movement_email_summary(array $m): string
{
    return "Request Code: " . ($m['request_code'] ?? '-') . "\n"
        . "Employee: " . ($m['employee_name'] ?? '-') . " (" . ($m['emp_code'] ?? '-') . ")\n"
        . "From Manager: " . ($m['current_manager'] ?? '-') . "\n"
        . "To Manager: " . ($m['target_manager'] ?? '-') . "\n"
        . "Previous Process: " . ($m['old_process_name'] ?? '-') . "\n"
        . "Requested Process: " . ($m['new_process_name'] ?? '-') . "\n"
        . "Movement Reason: " . ($m['movement_reason'] ?? '-') . "\n";
}


/** Read a Bitrix24 setting stored in RMS database. */
function app_bitrix_setting(PDO $pdo, string $key, string $default = ''): string
{
    try {
        $q = $pdo->prepare('SELECT setting_value FROM bitrix24_settings WHERE setting_key=? LIMIT 1');
        $q->execute([$key]);
        $v = $q->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

/**
 * Format RMS events for Bitrix24 Messenger and personal notifications.
 * Uses Bitrix IM BBCode rather than HTML, which is not rendered as an email template.
 */
function app_bitrix_format_message(string $subject, string $body, string $rmsUrl = 'https://rms.unire.co.in'): string
{
    $subject = trim($subject);
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    $lines = [];

    foreach (explode("\n", $body) as $line) {
        $line = trim($line);
        if ($line === '') {
            $lines[] = '';
            continue;
        }

        // Make request fields easier to scan in Bitrix Messenger.
        if (preg_match('/^([^:]{2,45}:)(\s*)(.*)$/u', $line, $m)) {
            $lines[] = '[b]' . $m[1] . '[/b] ' . $m[3];
        } else {
            $lines[] = $line;
        }
    }

    $upperSubject = strtoupper($subject);
    $upperBody = strtoupper($body);
    $status = '🔵 NEW REQUEST';

    // A first-stage decision is not the final movement outcome.
    $isAwaitingFinal = (
        strpos($upperSubject, 'AWAITING FINAL APPROVAL') !== false
        || strpos($upperSubject, 'PENDING FINAL') !== false
    );

    if ($isAwaitingFinal) {
        if (
            preg_match('/(?:MANAGER|TRAINING) DECISION:\s*REJECT\b/', $upperBody)
            || preg_match('/\bDECISION:\s*REJECT\b/', $upperBody)
        ) {
            $status = '🟠 PENDING FINAL APPROVAL · FIRST-STAGE REJECTED';
        } elseif (
            preg_match('/(?:MANAGER|TRAINING) DECISION:\s*APPROVE\b/', $upperBody)
            || preg_match('/\bDECISION:\s*APPROVE\b/', $upperBody)
        ) {
            $status = '🟠 PENDING FINAL APPROVAL · FIRST-STAGE APPROVED';
        } else {
            $status = '🟠 PENDING FINAL APPROVAL';
        }
    } elseif (preg_match('/\bMOVEMENT\s+REJECT\b/', $upperSubject)) {
        $status = '🔴 REJECTED';
    } elseif (preg_match('/\bMOVEMENT\s+APPROVE\b/', $upperSubject)) {
        $status = '🟢 APPROVED';
    } elseif (strpos($upperSubject, 'REJECT') !== false) {
        $status = '🔴 REJECTED';
    } elseif (strpos($upperSubject, 'APPROV') !== false && strpos($upperSubject, 'AWAITING') === false) {
        $status = '🟢 APPROVED';
    } elseif (strpos($upperSubject, 'TRAINING') !== false) {
        $status = '🟠 TRAINING';
    }

    $parts = [
        '[b]UNIRE RMS[/b]  |  [i]RESOURCE MANAGEMENT SYSTEM[/i]',
        $status,
        '',
        '[b]' . $subject . '[/b]',
        '',
        implode("\n", $lines),
        '',
        '━━━━━━━━━━━━━━━━━━━━',
        '[b]UNIRE Resource Management[/b]'
    ];

    $rmsUrl = trim($rmsUrl);
    if (
        $rmsUrl !== ''
        && filter_var($rmsUrl, FILTER_VALIDATE_URL)
        && in_array(strtolower((string)parse_url($rmsUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
    ) {
        $parts[] = '[url=' . $rmsUrl . ']Open UNIRE RMS[/url]';
    }

    $parts[] = '[i]Automated notification from UNIRE RMS. Please do not reply.[/i]';
    return implode("\n", $parts);
}

/**
 * Send both a Bitrix24 Messenger message and a personal notification.
 * All Bitrix failures are isolated: they are logged and never interrupt RMS workflows.
 */
function app_bitrix_notify(PDO $pdo, string $event, string $subject, string $body, array $userIds = []): void
{
    $status = 'disabled';
    $error = null;
    $recipients = [];
    // Build a compact, branded Bitrix24 message (BBCode supported by Bitrix IM).
    $message = app_bitrix_format_message($subject, $body, app_bitrix_setting($pdo, 'rms_url', 'https://rms.unire.co.in'));

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS bitrix24_notification_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            event_key VARCHAR(100) NOT NULL,
            recipients TEXT NULL,
            message TEXT NOT NULL,
            status VARCHAR(30) NOT NULL,
            error_message TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        if (app_bitrix_setting($pdo, 'enabled', '0') !== '1') {
            $status = 'disabled';
        } elseif (app_bitrix_setting($pdo, 'event_' . $event, '1') !== '1') {
            $status = 'skipped';
        } else {
            $hook = rtrim(trim(app_bitrix_setting($pdo, 'webhook_url')), '/') . '/';
            if (!preg_match('~^https://[^/]+/rest/\d+/[^/]+/$~i', $hook)) {
                throw new RuntimeException('Bitrix24 webhook URL is missing or invalid.');
            }

            $map = $pdo->prepare(
                'SELECT bitrix_user_id FROM bitrix24_user_map WHERE rms_user_id=? AND is_active=1 LIMIT 1'
            );
            foreach (array_unique(array_filter(array_map('intval', $userIds))) as $rmsUserId) {
                $map->execute([$rmsUserId]);
                $bitrixUserId = (int)$map->fetchColumn();
                if ($bitrixUserId > 0) {
                    $recipients[] = $bitrixUserId;
                }
            }

            $extra = preg_split('/[\s,;]+/', app_bitrix_setting($pdo, 'extra_user_ids')) ?: [];
            foreach ($extra as $id) {
                if ((int)$id > 0) {
                    $recipients[] = (int)$id;
                }
            }
            $recipients = array_values(array_unique($recipients));
            $chatId = (int)app_bitrix_setting($pdo, 'group_chat_id');

            if (!$recipients && $chatId < 1) {
                throw new RuntimeException('No mapped Bitrix24 users or group chat configured for this event.');
            }

            $failures = [];
            $successes = [];

            // Each recipient receives a Messenger chat message and a personal notification.
            foreach ($recipients as $bitrixUserId) {
                foreach ([
                    'im.message.add' => ['DIALOG_ID' => (string)$bitrixUserId, 'MESSAGE' => $message],
                    'im.notify' => ['USER_ID' => $bitrixUserId, 'MESSAGE' => $message],
                ] as $method => $params) {
                    $ch = curl_init($hook . $method . '.json');
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 8,
                        CURLOPT_TIMEOUT => 15,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
                        CURLOPT_POSTFIELDS => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
                    ]);

                    $raw = curl_exec($ch);
                    $curlError = curl_error($ch);
                    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    $decoded = is_string($raw) ? json_decode($raw, true) : null;
                    if ($curlError !== '') {
                        $failures[] = $method . ' for user ' . $bitrixUserId . ': cURL ' . $curlError;
                    } elseif ($httpCode < 200 || $httpCode >= 300) {
                        $failures[] = $method . ' for user ' . $bitrixUserId . ': HTTP ' . $httpCode;
                    } elseif (!is_array($decoded)) {
                        $failures[] = $method . ' for user ' . $bitrixUserId . ': invalid JSON response';
                    } elseif (!empty($decoded['error'])) {
                        $failures[] = $method . ' for user ' . $bitrixUserId . ': '
                            . (string)($decoded['error_description'] ?? $decoded['error']);
                    } elseif (!array_key_exists('result', $decoded) || $decoded['result'] === null || $decoded['result'] === false) {
                        $failures[] = $method . ' for user ' . $bitrixUserId . ': Bitrix24 did not confirm success';
                    } else {
                        $successes[] = $method . ' user ' . $bitrixUserId;
                    }
                }
            }

            // Only final approval/rejection decisions are posted to the configured group chat.
            // Individual Bitrix messages and notifications above remain unchanged for all events.
            if ($chatId > 0 && $event === 'final_decision') {
                $method = 'im.message.add';
                $params = ['DIALOG_ID' => 'chat' . $chatId, 'MESSAGE' => $message];
                $ch = curl_init($hook . $method . '.json');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 15,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
                    CURLOPT_POSTFIELDS => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
                ]);
                $raw = curl_exec($ch);
                $curlError = curl_error($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;

                if ($curlError !== '') {
                    $failures[] = $method . ' group chat ' . $chatId . ': cURL ' . $curlError;
                } elseif ($httpCode < 200 || $httpCode >= 300) {
                    // Keep the provider response so HTTP errors (for example 400)
                    // can be diagnosed without changing notification delivery logic.
                    $responseDetail = is_string($raw) ? trim($raw) : '';
                    if ($responseDetail === '') {
                        $responseDetail = 'Empty response body';
                    }
                    $failures[] = $method . ' group chat ' . $chatId . ': HTTP ' . $httpCode
                        . ' | Bitrix response: ' . substr($responseDetail, 0, 1500);
                } elseif (!is_array($decoded)) {
                    $responseDetail = is_string($raw) ? trim($raw) : '';
                    $failures[] = $method . ' group chat ' . $chatId . ': invalid JSON response'
                        . ($responseDetail !== '' ? ' | Bitrix response: ' . substr($responseDetail, 0, 1500) : '');
                } elseif (!empty($decoded['error'])) {
                    $failures[] = $method . ' group chat ' . $chatId . ': '
                        . (string)($decoded['error_description'] ?? $decoded['error']);
                } elseif (!array_key_exists('result', $decoded) || $decoded['result'] === null || $decoded['result'] === false) {
                    $failures[] = $method . ' group chat ' . $chatId . ': Bitrix24 did not confirm success';
                } else {
                    $successes[] = $method . ' group chat ' . $chatId;
                }
            }

            if ($failures) {
                throw new RuntimeException(implode(' | ', $failures));
            }
            $status = $successes ? 'sent' : 'failed';
            if (!$successes) {
                $error = 'Bitrix24 returned no confirmed delivery result.';
            }
        }
    } catch (Throwable $e) {
        $status = 'failed';
        $error = $e->getMessage();
        error_log('UNIRE RMS Bitrix24 notification failed: ' . $error);
    }

    try {
        $pdo->prepare(
            'INSERT INTO bitrix24_notification_logs(event_key,recipients,message,status,error_message) VALUES(?,?,?,?,?)'
        )->execute([$event, implode(',', $recipients), $message, $status, $error]);
    } catch (Throwable $ignored) {
        error_log('UNIRE RMS Bitrix24 log failed: ' . $ignored->getMessage());
    }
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
        echo '<span class="app-role-badge">' . e(user_has_role('manager') && user_has_role('approver') ? 'Manager + Approver' : ucwords(str_replace('_', ' ', $layoutUser['role'] ?? ''))) . '</span>';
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

// Central role and access controller. All page-level role helpers live here.
require_once __DIR__ . '/access_control.php';
