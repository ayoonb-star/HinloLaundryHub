<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/AuthenticationService.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

$token = $_GET['token'] ?? null;
$success = false;
$error = 'This verification link is invalid or has expired.';

if (is_string($token) && $token !== '' && strlen($token) <= 128) {
    $pdo = Database::connection();
    try {
        $pdo->beginTransaction();
        $row = AuthenticationService::consumeToken($pdo, $token, 'verification');
        if ($row !== null) {
            $update = $pdo->prepare(
                'UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW())
                 WHERE id = ? AND role = ? AND status = ?'
            );
            $update->execute([(string) $row['user_id'], 'Customer', 'Active']);
            if ($update->rowCount() === 1) {
                $pdo->commit();
                $success = true;
            } else {
                $pdo->rollBack();
            }
        } else {
            $pdo->rollBack();
        }
    } catch (PDOException | RuntimeException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Email verification failed: ' . get_class($exception));
        $error = 'Verification is temporarily unavailable.';
    }
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Email Verification | Hinlo Laundry Hub</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="/assets/css/system.css" rel="stylesheet"></head>
<body class="auth-page"><main class="container py-5 auth-shell"><div class="row justify-content-center"><div class="col-lg-6 col-xl-5 auth-panel rounded-0">
<h1 class="h3 mb-3"><?= $success ? 'Email Verified' : 'Verification Failed' ?></h1>
<div class="alert rounded-0 <?= $success ? 'alert-success' : 'alert-danger' ?>" role="alert">
<?= e($success ? 'Your email address has been verified. You can now sign in.' : $error) ?>
</div>
<a class="btn btn-primary" href="/authentication/login.php">Go to Sign In</a>
</div></div></main></body></html>
