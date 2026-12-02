
<?php
declare(strict_types=1);

// Detect current hostname
$currentHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
$currentHost = preg_replace('/:\d+$/', '', $currentHost);

// Add all local URLs/IPs here
$localHosts = [
    'localhost',
    '127.0.0.1',
    '192.168.1.100',  // Replace with your local server IP
    'unire-rms.local', // Replace with your local hostname
];

// Detect environment
$isLocal = in_array($currentHost, $localHosts, true);

// Database configuration
if ($isLocal) {
    // LOCAL DATABASE
    $database = [
        'host' => 'localhost',
        'name' => 'unire_rms',
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4',
    ];
} else {
    // LIVE DATABASE
    $database = [
        'host' => 'localhost',
        'name' => 'rms_unire_DB',
        'user' => 'rms_unire_DB',
        'pass' => 'rms_unire_DB',
        'charset' => 'utf8mb4',
    ];
}

return [
    'app' => [
        'name' => 'Unire Resource Management',
        'url' => ($isLocal ? 'http://' : 'https://') . $currentHost,
        'timezone' => 'Asia/Kolkata',
        'session_name' => 'UNIRE_RMS_SESSION',
    ],

    'db' => $database,

    'mail' => [
        'enabled' => false,
        'host' => 'smtp.example.com',
        'port' => 587,
        'username' => '',
        'password' => '',
        'encryption' => 'tls',
        'from_email' => 'noreply@unire.co.in',
        'from_name' => 'Unire Resource Management',
    ],
];
