<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$submittedToken = $_POST['csrf_token'] ?? null;
if (!is_string($submittedToken) || !verifyCsrfToken($submittedToken)) {
    http_response_code(400);
    exit('The logout request could not be verified.');
}

destroySecureSession();
header('Location: /authentication/login.php', true, 303);
exit;
