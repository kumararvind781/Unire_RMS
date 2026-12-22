<?php
declare(strict_types=1);

$configFile = __DIR__ . '/../config/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    exit('Configuration missing. Copy config/config.example.php to config/config.php.');
}

$config = require $configFile;
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Kolkata');
session_name($config['app']['session_name'] ?? 'UNIRE_RMS_SESSION');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$dsn = sprintf(
    'mysql:host=%s;dbname=%s;charset=%s',
    $config['db']['host'],
    $config['db']['name'],
    $config['db']['charset'] ?? 'utf8mb4'
);

try {
    $pdo = new PDO(
        $dsn,
        $config['db']['user'],
        $config['db']['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (Throwable $e) {
    http_response_code(500);
    exit('Database connection failed. Check config/config.php.');
}

/*
 * Portal-managed SMTP settings.
 * config/config.php supplies the initial/default values. Once saved from the
 * Email Settings page, the database row becomes the effective source for all
 * mail calls that receive the shared $config array.
 */
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rms_mail_settings (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            host VARCHAR(255) NOT NULL DEFAULT '',
            port SMALLINT UNSIGNED NOT NULL DEFAULT 587,
            username VARCHAR(255) NOT NULL DEFAULT '',
            password TEXT NULL,
            encryption VARCHAR(10) NOT NULL DEFAULT 'tls',
            from_email VARCHAR(255) NOT NULL DEFAULT '',
            from_name VARCHAR(255) NOT NULL DEFAULT 'Unire RMS',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $mailRow = $pdo->query("
        SELECT enabled, host, port, username, password, encryption, from_email, from_name
        FROM rms_mail_settings
        WHERE id = 1
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    if ($mailRow) {
        $config['mail'] = array_merge($config['mail'] ?? [], [
            'enabled'    => (bool)$mailRow['enabled'],
            'host'       => (string)$mailRow['host'],
            'port'       => (int)$mailRow['port'],
            'username'   => (string)$mailRow['username'],
            'password'   => (string)($mailRow['password'] ?? ''),
            'encryption' => (string)$mailRow['encryption'],
            'from_email' => (string)$mailRow['from_email'],
            'from_name'  => (string)$mailRow['from_name'],
        ]);
    }
} catch (Throwable $e) {
    error_log('UNIRE RMS portal mail settings could not be loaded: ' . $e->getMessage());
}

$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}

require_once __DIR__ . '/functions.php';


// Viewer is strictly read-only. Enforce this centrally so direct POST/API form
// submissions cannot bypass hidden/disabled UI controls.
if (function_exists('current_user') && current_user()
    && (string)(current_user()['role'] ?? '') === 'viewer'
    && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    http_response_code(403);
    exit('View Only access: changes are not permitted for this account.');
}
