<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/AuthenticationService.php';

header('Cache-Control: no-store');
$token = $_POST['token'] ?? ($_GET['token'] ?? null);
$token = is_string($token) ? $token : '';
$errors = [];
$success = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrf = $_POST['csrf_token'] ?? null;
    if (!is_string($csrf) || !verifyCsrfToken($csrf)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified.';
    } else {
        $password = $_POST['password'] ?? null;
        $confirmation = $_POST['password_confirmation'] ?? null;
        if (!is_string($password) || !is_string($confirmation)) {
            $errors[] = 'Enter and confirm a new password.';
        } elseif (!hash_equals($password, $confirmation)) {
            $errors[] = 'Password and confirmation do not match.';
        } else {
            $requirementError = AuthenticationService::verifyPasswordRequirements($password);
            if ($requirementError !== null) {
                $errors[] = $requirementError;
            } else {
                try {
                    $pdo = Database::connection();
                    $pdo->beginTransaction();
                    $row = AuthenticationService::consumeToken($pdo, $token, 'reset');
                    if ($row === null) {
                        $pdo->rollBack();
                        http_response_code(410);
                        $errors[] = 'This reset link is invalid, expired, or has already been used.';
                    } else {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        if (!is_string($hash)) {
                            throw new RuntimeException('Password hashing failed.');
                        }
                        $update = $pdo->prepare(
                            'UPDATE users SET password_hash = ? WHERE id = ? AND role = ? AND status = ?'
                        );
                        $update->execute([$hash, (string) $row['user_id'], 'Customer', 'Active']);
                        if ($update->rowCount() !== 1) {
                            throw new RuntimeException('Password reset account update failed.');
                        }
                        AuthenticationService::invalidateUserSessions($pdo, (string) $row['user_id']);
                        $pdo->commit();
                        destroySecureSession();
                        setcookie('HINLOREMEMBER', '', ['expires' => time() - 42000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
                        $success = true;
                    }
                } catch (PDOException | RuntimeException $exception) {
                    if (isset($pdo) && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Password reset failed: ' . get_class($exception));
                    http_response_code(503);
                    $errors[] = 'The password could not be reset right now.';
                }
            }
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset Password | Hinlo Laundry Hub</title><link href="/assets/css/system.css" rel="stylesheet"></head>
<body class="auth-page"><main class="container py-5 auth-shell"><div class="row justify-content-center"><div class="col-lg-6 col-xl-5 auth-panel">
<h1 class="h3 mb-3">Reset Password</h1>
<?php if ($success): ?><div class="alert alert-success">Your password has been reset. Existing remembered sessions have been signed out.</div><a class="btn btn-primary" href="/authentication/login.php">Sign In</a>
<?php else: ?>
<?php if ($errors !== []): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post"><?= csrfField() ?><input type="hidden" name="token" value="<?= e($token) ?>">
<div class="mb-3"><label class="form-label" for="password">New password</label><input class="form-control" id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required><div class="form-text">At least 12 characters.</div></div>
<div class="mb-3"><label class="form-label" for="password_confirmation">Confirm new password</label><input class="form-control" id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></div>
<button class="btn btn-primary" type="submit">Reset Password</button>
</form>
<?php endif; ?>
</div></div></main></body></html>
