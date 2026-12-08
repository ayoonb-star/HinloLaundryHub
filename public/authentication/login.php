<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';
require_once HINLO_APP_ROOT . '/app/core/AuthenticationService.php';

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
$identifier = '';
$databaseUnavailable = false;
$registrationSuccess = isset($_SESSION['customer_registration_flash'])
    && is_string($_SESSION['customer_registration_flash'])
    ? $_SESSION['customer_registration_flash']
    : '';
$registrationFlashType = isset($_SESSION['customer_registration_flash_type'])
    && is_string($_SESSION['customer_registration_flash_type'])
    && in_array($_SESSION['customer_registration_flash_type'], ['success', 'warning'], true)
    ? $_SESSION['customer_registration_flash_type']
    : 'success';
unset($_SESSION['customer_registration_flash']);
unset($_SESSION['customer_registration_flash_type']);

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
    error_log('Login could not inspect the current account: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Login is temporarily unavailable. Please try again later.';
}

if ($requestMethod === 'POST' && !$databaseUnavailable) {
    $submittedToken = $_POST['csrf_token'] ?? null;
    if (!is_string($submittedToken) || !verifyCsrfToken($submittedToken)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        $submittedIdentifier = $_POST['identifier'] ?? null;
        $password = $_POST['password'] ?? null;

        if (is_string($submittedIdentifier)) {
            $identifier = trim($submittedIdentifier);
        }

        if (
            !is_string($submittedIdentifier)
            || !is_string($password)
            || $identifier === ''
            || strlen($identifier) > 191
            || preg_match('/[\x00-\x1F\x7F]/', $identifier) === 1
            || $password === ''
            || strlen($password) > 72
        ) {
            $errors[] = 'Invalid username/email or password.';
        } else {
            $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;
            $normalizedIdentifier = $isEmail ? strtolower($identifier) : $identifier;

            try {
                $pdo = Database::connection();
                if (AuthenticationService::isLoginLimited($pdo, $identifier)) {
                    http_response_code(429);
                    $errors[] = 'Too many login attempts. Please try again after 15 minutes.';
                } else {
                $query = Database::connection()->prepare(
                    'SELECT id, password_hash, role, email_verified_at
                     FROM users
                     WHERE (username = ? OR email = ?) AND status = ?
                     LIMIT 2'
                );
                $query->execute([$normalizedIdentifier, $normalizedIdentifier, 'Active']);
                $accounts = $query->fetchAll();
                $account = false;

                foreach ($accounts as $candidate) {
                    if (
                        is_string($candidate['password_hash'])
                        && password_verify($password, $candidate['password_hash'])
                        && RoleMiddleware::dashboardPath((string) $candidate['role']) !== null
                    ) {
                        $account = $candidate;
                        break;
                    }
                }

                if ($account !== false) {
                    if ((string) $account['role'] === 'Customer' && $account['email_verified_at'] === null) {
                        AuthenticationService::recordLoginAttempt($pdo, $identifier);
                        http_response_code(403);
                        $errors[] = 'Verify your email address before signing in.';
                        $account = false;
                    }
                }

                if ($account !== false) {
                    if (!session_regenerate_id(true)) {
                        error_log('Login could not regenerate the session identifier.');
                        http_response_code(500);
                        $errors[] = 'Login could not be completed. Please try again.';
                    } else {
                        $_SESSION = [];
                        $_SESSION['user_id'] = (string) $account['id'];

                        $updateLogin = $pdo->prepare(
                            'UPDATE users SET last_login_at = NOW() WHERE id = ?'
                        );
                        $updateLogin->execute([(string) $account['id']]);
                        AuthenticationService::clearLoginAttempts($pdo, $identifier);

                        if (($_POST['remember'] ?? null) === '1') {
                            $rememberToken = AuthenticationService::createToken(
                                $pdo,
                                (string) $account['id'],
                                'remember',
                                30 * 24 * 60 * 60
                            );
                            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
                            setcookie('HINLOREMEMBER', $rememberToken, [
                                'expires' => time() + (30 * 24 * 60 * 60),
                                'path' => '/',
                                'secure' => $secure,
                                'httponly' => true,
                                'samesite' => 'Lax',
                            ]);
                        }

                        $destination = RoleMiddleware::dashboardPath((string) $account['role']);
                        header('Location: ' . $destination, true, 303);
                        exit;
                    }
                } else {
                    if (!isset($errors[0])) {
                        AuthenticationService::recordLoginAttempt($pdo, $identifier);
                        $errors[] = 'Invalid username/email or password.';
                    }
                }
                }
            } catch (PDOException | RuntimeException $exception) {
                error_log('Login authentication query failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'Login is temporarily unavailable. Please try again later.';
            }
        }

        unset($password, $account, $accounts, $candidate, $normalizedIdentifier);
    }
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body class="auth-page">
<main class="container py-5 auth-shell">
    <div class="row justify-content-center">
        <div class="col-lg-6 col-xl-5 auth-panel">
            <div class="auth-brand auth-brand--compact">
                <img src="/assets/images/hinlo-laundry-hub-logo.png" alt="Hinlo Laundry Hub">
                <span>Laundry care, made simple</span>
            </div>
            <h1 class="h3 mb-3">Sign In</h1>
            <p class="text-secondary">Sign in with your username or email address.</p>

            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                            <li><?= e($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($registrationSuccess !== ''): ?>
                <div class="alert alert-<?= e($registrationFlashType) ?>" role="<?= $registrationFlashType === 'success' ? 'status' : 'alert' ?>"><?= e($registrationSuccess) ?></div>
            <?php endif; ?>

            <?php if (!$databaseUnavailable): ?>
                <form method="post" action="/authentication/login.php">
                    <?= csrfField() ?>

                    <div class="mb-3">
                        <label for="identifier" class="form-label">Username or email</label>
                        <input
                            type="text"
                            class="form-control"
                            id="identifier"
                            name="identifier"
                            value="<?= e($identifier) ?>"
                            maxlength="191"
                            autocomplete="username"
                            required
                        >
                    </div>

                    <div class="mb-4">
                        <label for="password" class="form-label">Password</label>
                        <div class="input-group">
                            <input
                                type="password"
                                class="form-control"
                                id="password"
                                name="password"
                                maxlength="72"
                                autocomplete="current-password"
                                required
                            >
                            <button class="btn btn-outline-secondary" type="button" id="password-toggle">Show</button>
                        </div>
                    </div>

                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="remember" name="remember" value="1">
                            <label class="form-check-label" for="remember">Remember me on this device</label>
                        </div>
                        <a href="/authentication/forgot-password.php">Forgot Password?</a>
                    </div>

                    <button type="submit" class="btn btn-primary">Sign In</button>
                    <a class="ms-2" href="/authentication/resend-verification.php">Resend verification email</a>
                </form>
            <?php endif; ?>
            <p class="mt-4 mb-0 text-secondary">Don't have an account? <a href="/authentication/register.php">Create Account</a></p>
        </div>
    </div>
</main>
<script>
(() => {
    const input = document.getElementById('password');
    const button = document.getElementById('password-toggle');
    if (input && button) {
        button.addEventListener('click', () => {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.textContent = show ? 'Hide' : 'Show';
        });
    }
})();
</script>
</body>
</html>
