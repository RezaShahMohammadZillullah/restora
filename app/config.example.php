<?php
declare(strict_types=1);

/* Copy outside the public document root; set RESTORA_CONFIG to its absolute path. */
return [
    'app_env' => 'production',
    'app_key' => 'REPLACE_WITH_AT_LEAST_32_RANDOM_BYTES',
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'cpanel_database_name',
        'user' => 'cpanel_database_user',
        'pass' => 'CHANGE_THIS_PASSWORD',
        'charset' => 'utf8mb4',
    ],
    'storage_path' => '/home/CPANEL_USER/private/restora-storage',
];
