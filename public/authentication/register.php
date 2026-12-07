<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$errors = [];
$values = [
    'username' => '',
    'email' => '',
    'first_name' => '',
    'last_name' => '',
    'phone' => '',
];

try {
    $currentUser = RoleMiddleware::currentUser();
    if ($currentUser !== null) {
        $destination = RoleMiddleware::dashboardPath($currentUser['role']);
        if ($destination !== null) {
            header('Location: ' . $destination, true, 302);
            exit;
        }
    }
} catch (PDOException | RuntimeException $exception) {
    error_log('Registration could not inspect the current account: ' . get_class($exception));
    http_response_code(503);
    $errors[] = 'Registration is temporarily unavailable. Please try again later.';
}

if ($requestMethod === 'POST' && $errors === []) {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        foreach (array_keys($values) as $field) {
            $rawValue = $_POST[$field] ?? '';
            $values[$field] = is_string($rawValue) ? $rawValue : '';
        }

        try {
            CustomerManagement::register(
                $_POST['username'] ?? null,
                $_POST['email'] ?? null,
                $_POST['first_name'] ?? null,
                $_POST['last_name'] ?? null,
                $_POST['phone'] ?? null,
                $_POST['password'] ?? null,
                $_POST['password_confirmation'] ?? null
            );
            unset($_POST['password'], $_POST['password_confirmation']);
            $_SESSION['customer_registration_flash'] = 'Your Customer account is ready. Sign in to continue.';
            header('Location: /authentication/login.php', true, 303);
            exit;
        } catch (CustomerManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException | RuntimeException $exception) {
            error_log('Customer registration failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Your account could not be created right now. Please try again later.';
        }
    }
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Customer Registration | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body class="auth-page">
<main class="container py-5 auth-shell">
    <div class="row justify-content-center">
        <div class="col-lg-7 col-xl-6">
            <section class="card auth-panel">
                <div class="card-body p-4 p-md-5">
                    <div class="auth-brand">
                        <img src="/assets/images/hinlo-laundry-hub-logo.png" alt="Hinlo Laundry Hub">
                        <span>Laundry care, made simple</span>
                    </div>
                    <h1 class="h3 mb-2">Create a Customer Account</h1>
                    <p class="text-secondary mb-4">Register to book a drop-off time and follow your laundry.</p>

                    <?php if ($errors !== []): ?>
                        <div class="alert alert-danger" role="alert">
                            <ul class="mb-0">
                                <?php foreach ($errors as $error): ?>
                                    <li><?= e($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="/authentication/register.php" autocomplete="on">
                        <?= csrfField() ?>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="first_name">First name</label>
                                <input class="form-control" id="first_name" name="first_name" maxlength="100" value="<?= e($values['first_name']) ?>" autocomplete="given-name" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="last_name">Last name</label>
                                <input class="form-control" id="last_name" name="last_name" maxlength="100" value="<?= e($values['last_name']) ?>" autocomplete="family-name" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="username">Username</label>
                                <input class="form-control" id="username" name="username" maxlength="50" value="<?= e($values['username']) ?>" autocomplete="username" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="email">Email address</label>
                                <input class="form-control" id="email" name="email" type="email" maxlength="191" value="<?= e($values['email']) ?>" autocomplete="email" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="phone">Contact number</label>
                                <input class="form-control" id="phone" name="phone" type="tel" maxlength="30" value="<?= e($values['phone']) ?>" autocomplete="tel" placeholder="+63 912 345 6789" required>
                                <div class="form-text">Use at least 7 digits; spaces, +, parentheses, and hyphens are accepted.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="password">Password</label>
                                <input class="form-control" id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                                <div class="form-text">At least 12 characters.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="password_confirmation">Confirm password</label>
                                <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                            </div>
                        </div>
                        <button class="btn btn-primary mt-4" type="submit">Create account</button>
                    </form>

                    <p class="mb-0 mt-4 text-secondary">Already registered? <a href="/authentication/login.php">Sign in</a></p>
                </div>
            </section>
        </div>
    </div>
</main>
</body>
</html>
