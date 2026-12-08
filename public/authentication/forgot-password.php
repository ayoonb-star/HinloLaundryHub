<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/AuthenticationService.php';
require_once HINLO_APP_ROOT . '/app/core/Mailer.php';

header('Cache-Control: no-store');
$message = '';
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $message = 'The form could not be verified.';
    } else {
        $rawEmail = $_POST['email'] ?? '';
        $email = is_string($rawEmail) ? trim($rawEmail) : '';
        try {
            $pdo = Database::connection();
            $query = $pdo->prepare(
                'SELECT id, email FROM users
                 WHERE email = ? AND role = ? AND status = ?
                 LIMIT 1'
            );
            $query->execute([strtolower($email), 'Customer', 'Active']);
            $user = $query->fetch();
            if ($user !== false) {
                $userId = (string) $user['id'];
                if (AuthenticationService::canResend($pdo, $userId, 'reset', 900, 3)) {
                    $resetToken = AuthenticationService::createToken($pdo, $userId, 'reset', 3600);
                    $mailer = new Mailer();
                    $url = $mailer->baseUrl() . '/authentication/reset-password.php?token=' . rawurlencode($resetToken);
                    try {
                        $mailer->send((string) $user['email'], 'Reset your Hinlo Laundry Hub password',
                            "A password reset was requested.\n\nReset your password using this link:\n"
                            . $url . "\n\nIf you did not request this, ignore this email. This link expires in 1 hour.");
                    } catch (Throwable $exception) {
                        error_log('Password reset email failed: ' . get_class($exception));
                    }
                }
            }
        } catch (PDOException | RuntimeException $exception) {
            error_log('Forgot password request failed: ' . get_class($exception));
        }
        $message = 'If that email address is registered, a password reset link has been sent.';
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Forgot Password | Hinlo Laundry Hub</title><link href="/assets/css/system.css" rel="stylesheet"></head>
<body class="auth-page"><main class="container py-5 auth-shell"><div class="row justify-content-center"><div class="col-lg-6 col-xl-5 auth-panel">
<h1 class="h3 mb-3">Forgot Password</h1>
<?php if ($message !== ''): ?><div class="alert alert-success"><?= e($message) ?></div><?php endif; ?>
<form method="post"><?= csrfField() ?>
<div class="mb-3"><label class="form-label" for="email">Registered email address</label><input class="form-control" id="email" name="email" type="email" maxlength="191" value="<?= e($email) ?>" required></div>
<button class="btn btn-primary" type="submit">Send Reset Link</button>
</form><p class="mt-4 mb-0"><a href="/authentication/login.php">Back to Sign In</a></p>
</div></div></main></body></html>
