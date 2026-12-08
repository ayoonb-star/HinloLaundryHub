<?php

declare(strict_types=1);

$applicationRoot = null;
foreach ([__DIR__, dirname(__DIR__)] as $candidate) {
    $bootstrapPath = $candidate . '/app/core/bootstrap.php';
    if (@is_file($bootstrapPath) && @is_readable($bootstrapPath)) {
        $applicationRoot = $candidate;
        break;
    }
}

if ($applicationRoot === null) {
    error_log('Application bootstrap is unavailable.');
    http_response_code(500);
    exit('Application is unavailable.');
}

if (!defined('HINLO_APP_ROOT')) {
    define('HINLO_APP_ROOT', $applicationRoot);
}

require_once HINLO_APP_ROOT . '/app/core/bootstrap.php';
