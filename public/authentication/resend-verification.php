<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/AuthenticationService.php';
require_once HINLO_APP_ROOT . '/app/core/Mailer.php';

header('Cache-Control: no-store');
$message = '';
$messageType = 'success';
$errors = [];
$email = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified.';
    } else {
        $rawEmail = $_POST['email'] ?? '';
        $email = is_string($rawEmail) ? trim($rawEmail) : '';
        try {
            $mailer = new Mailer();
            $mailer->assertReady($email);
            $pdo = Database::connection();
            $query = $pdo->prepare(
                'SELECT id, email FROM users
                 WHERE email = ? AND role = ? AND status = ? AND email_verified_at IS NULL
                 LIMIT 1'
            );
            $query->execute([strtolower($email), 'Customer', 'Active']);
            $user = $query->fetch();
            if ($user !== false) {
                $userId = (string) $user['id'];
                if (AuthenticationService::canResend($pdo, $userId, 'verification', 3600, 3)) {
                    $verificationToken = AuthenticationService::createToken($pdo, $userId, 'verification', 86400);
                    $url = $mailer->baseUrl() . '/authentication/verify-email.php?token=' . rawurlencode($verificationToken);
                    try {
                        $mailer->send((string) $user['email'], 'Verify your Hinlo Laundry Hub email',
                            "Verify your email address by opening this link:\n" . $url . "\n\nThis link expires in 24 hours.");
                    } catch (Throwable $exception) {
                        Mailer::logFailure('customer-verification-resend', $exception);
                    }
                }
            }
            $message = 'Request processed. This page cannot confirm inbox delivery. If this email belongs to an unverified customer account, check the inbox and spam folder; if no link arrives shortly, try again later or contact the shop.';
        } catch (PDOException | RuntimeException $exception) {
            Mailer::logFailure('customer-verification-resend-request', $exception);
            $messageType = 'warning';
            $message = 'We could not process the verification request right now. Please try again later.';
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Resend Verification | Hinlo Laundry Hub</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="/assets/css/system.css" rel="stylesheet"></head>
<body class="auth-page"><main class="container py-5 auth-shell"><div class="row justify-content-center"><div class="col-lg-6 col-xl-5 auth-panel rounded-0">
<h1 class="h3 mb-3">Resend Verification</h1>
<?php if ($errors !== []): ?><div class="alert alert-danger rounded-0"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($message !== ''): ?><div class="alert alert-<?= e($messageType) ?> rounded-0" role="<?= $messageType === 'success' ? 'status' : 'alert' ?>"><?= e($message) ?></div><?php endif; ?>
<form method="post">
<?= csrfField() ?>
<div class="mb-3"><label class="form-label" for="email">Email address</label><input class="form-control" id="email" name="email" type="email" maxlength="191" value="<?= e($email) ?>" required></div>
<button class="btn btn-primary" type="submit">Send Verification Email</button>
</form><p class="mt-4 mb-0"><a href="/authentication/login.php">Back to Sign In</a></p>
</div></div></main></body></html>
