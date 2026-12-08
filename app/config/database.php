<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/Environment.php';

return [
    'host' => Environment::get('DB_HOST') ?: '127.0.0.1',
    'port' => Environment::get('DB_PORT') ?: '3306',
    'database' => Environment::get('DB_NAME') ?: 'hinlo_laundry_hub_db',
    'username' => Environment::get('DB_USER') ?: 'root',
    'password' => Environment::get('DB_PASSWORD'),
    'charset' => 'utf8mb4',
];
