<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$errors = [];
$adminName = '';
$email = '';
$databaseReady = true;
$activeAdministratorExists = false;
$setupCompleted = false;
$pdo = null;

try {
    $pdo = Database::connection();
    $activeAdminQuery = $pdo->prepare(
        'SELECT 1
         FROM users
         WHERE role = ? AND status = ?
         LIMIT 1'
    );
    $activeAdminQuery->execute(['Administrator', 'Active']);
    $activeAdministratorExists = $activeAdminQuery->fetchColumn() !== false;
} catch (PDOException | RuntimeException $exception) {
    error_log('First Administrator Setup could not inspect account state: ' . get_class($exception));
    $databaseReady = false;
    http_response_code(503);
    $errors[] = 'Setup is temporarily unavailable. Please check the application database connection.';
}

if ($requestMethod === 'POST' && $databaseReady) {
    if ($activeAdministratorExists) {
        http_response_code(403);
        $errors[] = 'An active Administrator account already exists. First Administrator Setup is disabled.';
    } else {
        $submittedToken = $_POST['csrf_token'] ?? null;
        if (!is_string($submittedToken) || !verifyCsrfToken($submittedToken)) {
            http_response_code(400);
            $errors[] = 'The form expired or could not be verified. Please try again.';
        }

        $submittedName = $_POST['admin_name'] ?? null;
        if (!is_string($submittedName)) {
            $errors[] = 'Enter an Administrator name.';
        } else {
            $adminName = trim($submittedName);
            if (!isValidLength($adminName, 2, 50)) {
                $errors[] = 'Administrator name must be between 2 and 50 characters.';
            } elseif (preg_match('/[\x00-\x1F\x7F]/', $adminName) === 1) {
                $errors[] = 'Administrator name contains invalid characters.';
            }
        }

        $submittedEmail = $_POST['email'] ?? null;
        if (!is_string($submittedEmail)) {
            $errors[] = 'Enter an email address.';
        } else {
            $email = trim($submittedEmail);
            if (!isValidLength($email, 3, 191) || !isValidEmail($email)) {
                $errors[] = 'Enter a valid email address of no more than 191 characters.';
            }
        }

        $password = $_POST['password'] ?? null;
        $passwordConfirmation = $_POST['password_confirmation'] ?? null;
        if (!is_string($password) || !is_string($passwordConfirmation)) {
            $errors[] = 'Enter and confirm a password.';
        } else {
            if (mb_strlen($password, 'UTF-8') < 12 || strlen($password) > 72) {
                $errors[] = 'Password must be at least 12 characters and no more than 72 bytes.';
            }
            if (!hash_equals($password, $passwordConfirmation)) {
                $errors[] = 'Password and confirmation do not match.';
            }
        }

        if ($errors === []) {
            $lockName = 'hinlo_first_administrator_setup';
            $lockAcquired = false;

            try {
                $lockQuery = $pdo->prepare('SELECT GET_LOCK(?, 10)');
                $lockQuery->execute([$lockName]);
                $lockAcquired = (int) $lockQuery->fetchColumn() === 1;

                if (!$lockAcquired) {
                    $errors[] = 'Another setup request is in progress. Please try again.';
                } else {
                    $pdo->beginTransaction();

                    $lockedAdminQuery = $pdo->prepare(
                        'SELECT id
                         FROM users
                         WHERE role = ? AND status = ?
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $lockedAdminQuery->execute(['Administrator', 'Active']);

                    if ($lockedAdminQuery->fetchColumn() !== false) {
                        $pdo->rollBack();
                        $activeAdministratorExists = true;
                        http_response_code(403);
                        $errors[] = 'An active Administrator account already exists. First Administrator Setup is disabled.';
                    } else {
                        $usernameQuery = $pdo->prepare(
                            'SELECT 1 FROM users WHERE username = ? LIMIT 1'
                        );
                        $usernameQuery->execute([$adminName]);
                        $emailQuery = $pdo->prepare(
                            'SELECT 1 FROM users WHERE email = ? LIMIT 1'
                        );
                        $emailQuery->execute([$email]);

                        if ($usernameQuery->fetchColumn() !== false || $emailQuery->fetchColumn() !== false) {
                            $pdo->rollBack();
                            $errors[] = 'That Administrator name or email address is already in use.';
                        } else {
                            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                            if (!is_string($passwordHash)) {
                                $pdo->rollBack();
                                $errors[] = 'The password could not be secured. Please try again.';
                            } else {
                                $insertAdmin = $pdo->prepare(
                                    'INSERT INTO users (username, email, password_hash, role, status)
                                     VALUES (?, ?, ?, ?, ?)'
                                );
                                $insertAdmin->execute([
                                    $adminName,
                                    $email,
                                    $passwordHash,
                                    'Administrator',
                                    'Active',
                                ]);
                                $pdo->commit();

                                session_regenerate_id(true);
                                unset($_SESSION['csrf_token']);
                                $activeAdministratorExists = true;
                                $setupCompleted = true;
                            }
                        }
                    }
                }
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $driverCode = (int) ($exception->errorInfo[1] ?? 0);
                if ((string) $exception->getCode() === '23000' || $driverCode === 1062) {
                    $errors[] = 'That Administrator name or email address is already in use.';
                } else {
                    error_log('First Administrator Setup database operation failed with SQLSTATE ' . $exception->getCode());
                    $errors[] = 'Setup could not be completed. Please try again later.';
                }
            } finally {
                if ($lockAcquired) {
                    try {
                        $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                        $releaseLock->execute([$lockName]);
                        if ((int) $releaseLock->fetchColumn() !== 1) {
                            error_log('First Administrator Setup could not confirm release of its database lock.');
                        }
                    } catch (PDOException $exception) {
                        error_log('First Administrator Setup failed to release its database lock.');
                    }
                }
            }
        }
    }
}

unset($password, $passwordConfirmation, $passwordHash);

if ($activeAdministratorExists && !$setupCompleted) {
    http_response_code(403);
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>First Administrator Setup | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body class="auth-page">
<main class="container py-5 auth-shell">
    <div class="row justify-content-center">
        <div class="col-lg-7 col-xl-6 auth-panel">
            <div class="auth-brand">
                <img src="/assets/images/hinlo-laundry-hub-logo.png" alt="Hinlo Laundry Hub">
                <span>Laundry care, made simple</span>
            </div>
            <h1 class="h3 mb-3">First Administrator Setup</h1>
            <p class="text-secondary">Create the initial Administrator account for this single-shop system.</p>

            <?php if ($setupCompleted): ?>
                <div class="alert alert-success" role="status">
                    The Administrator account was created. First Administrator Setup is now closed.
                    Continue to the centralized <a href="/authentication/login.php">login page</a>.
                </div>
            <?php elseif (!$databaseReady): ?>
                <div class="alert alert-danger" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <p class="mb-0"><?= e($error) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($activeAdministratorExists): ?>
                <div class="alert alert-info" role="status">
                    An active Administrator account already exists. First Administrator Setup is disabled.
                </div>
            <?php else: ?>
                <?php if ($errors !== []): ?>
                    <div class="alert alert-danger" role="alert">
                        <ul class="mb-0">
                            <?php foreach ($errors as $error): ?>
                                <li><?= e($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="post" action="">
                    <?= csrfField() ?>

                    <div class="mb-3">
                        <label for="admin_name" class="form-label">Administrator name</label>
                        <input
                            type="text"
                            class="form-control"
                            id="admin_name"
                            name="admin_name"
                            value="<?= e($adminName) ?>"
                            minlength="2"
                            maxlength="50"
                            autocomplete="name"
                            required
                        >
                        <div class="form-text">This name is stored in the account's username field.</div>
                    </div>

                    <div class="mb-3">
                        <label for="email" class="form-label">Email address</label>
                        <input
                            type="email"
                            class="form-control"
                            id="email"
                            name="email"
                            value="<?= e($email) ?>"
                            maxlength="191"
                            autocomplete="email"
                            required
                        >
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Password</label>
                        <input
                            type="password"
                            class="form-control"
                            id="password"
                            name="password"
                            minlength="12"
                            autocomplete="new-password"
                            required
                        >
                        <div class="form-text">Use at least 12 characters; passwords are limited to 72 bytes.</div>
                    </div>

                    <div class="mb-4">
                        <label for="password_confirmation" class="form-label">Confirm password</label>
                        <input
                            type="password"
                            class="form-control"
                            id="password_confirmation"
                            name="password_confirmation"
                            minlength="12"
                            autocomplete="new-password"
                            required
                        >
                    </div>

                    <button type="submit" class="btn btn-primary">Create Administrator</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</main>
</body>
</html>
