<?php

return [
    'backup_dir' => env('ROOTSTOCK_BACKUP_DIR') ?: base_path('backups'),
    'external_backup_dir' => env('ROOTSTOCK_EXTERNAL_BACKUP_DIR') !== null
        ? (string) env('ROOTSTOCK_EXTERNAL_BACKUP_DIR')
        : (PHP_OS_FAMILY === 'Windows' ? 'C:\\Users\\crljs\\Backups\\RootStock' : ''),
    'admin' => [
        'username' => env('ROOTSTOCK_ADMIN_USERNAME', 'admin'),
        'name' => env('ROOTSTOCK_ADMIN_NAME', 'Admin'),
        'email' => env('ROOTSTOCK_ADMIN_EMAIL', 'admin@rootstock.local'),
        'password' => env('ROOTSTOCK_ADMIN_PASSWORD', ''),
    ],
];
