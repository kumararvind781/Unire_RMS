<?php
declare(strict_types=1);

return [
    'app' => [
        'name' => 'Unire Resource Management',
        'url' => 'https://your-domain.example',
        'timezone' => 'Asia/Kolkata',
        'session_name' => 'UNIRE_RMS_SESSION',
    ],
    'db' => [
        'host' => 'localhost',
        'name' => 'unire_rms',
        'user' => 'unire_rms_user',
        'pass' => 'CHANGE_THIS_PASSWORD',
        'charset' => 'utf8mb4',
    ],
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
