<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/core/bootstrap.php';

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body class="auth-page">
<main class="container py-5 auth-shell">
    <div class="row justify-content-center">
        <div class="col-lg-8 auth-panel text-center">
            <div class="auth-brand">
                <img src="/assets/images/hinlo-laundry-hub-logo.png" alt="Hinlo Laundry Hub">
                <span>Laundry care, made simple</span>
            </div>
            <h1 class="h3 mb-3">Hinlo Laundry Hub</h1>
            <p class="text-secondary">Sign in to continue to your role-specific workspace.</p>
            <a class="btn btn-primary" href="/authentication/login.php">Centralized Login</a>
        </div>
    </div>
</main>
</body>
</html>
