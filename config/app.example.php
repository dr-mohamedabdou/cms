<?php

declare(strict_types=1);

/*
 * Example of the file the installer generates as config/app.php (Phase 3).
 * For local development copy it to config/app.php and adjust the values.
 * config/app.php is secret: keep it chmod 600 and never commit it.
 */
return [
    'app' => [
        'env' => 'development',
        'debug' => true,
        'url' => 'http://localhost:8000',
        'key' => '',
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'cms',
        'username' => 'cms',
        'password' => 'change-me',
        'prefix' => 'cms_',
    ],
    'logging' => [
        'level' => 'debug',
    ],
];
