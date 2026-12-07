<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';

function csrfToken(): string
{
    startSecureSession();

    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

function verifyCsrfToken(?string $token): bool
{
    startSecureSession();
    $stored = $_SESSION['csrf_token'] ?? null;
    return is_string($stored) && is_string($token) && hash_equals($stored, $token);
}
