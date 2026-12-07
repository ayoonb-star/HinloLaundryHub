<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffProfileManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Staff']);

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
$submittedProfileValues = null;

if ($requestMethod === 'POST') {
    $submittedProfileValues = [];
    foreach (['username', 'email', 'first_name', 'last_name', 'phone'] as $field) {
        $value = $_POST[$field] ?? null;
        if (is_string($value)) {
            $submittedProfileValues[$field] = $value;
        }
    }

    $submittedToken = $_POST['csrf_token'] ?? null;
    if (!is_string($submittedToken) || !verifyCsrfToken($submittedToken)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'update_profile') {
                $changed = StaffProfileManagement::updateProfile(
                    $user['id'],
                    $_POST['username'] ?? null,
                    $_POST['email'] ?? null,
                    $_POST['first_name'] ?? null,
                    $_POST['last_name'] ?? null,
                    $_POST['phone'] ?? null
                );
                $_SESSION['staff_profile_flash'] = $changed
                    ? 'Profile updated.'
                    : 'No profile changes were made.';
            } elseif ($action === 'change_password') {
                StaffProfileManagement::changePassword(
                    $user['id'],
                    $_POST['current_password'] ?? null,
                    $_POST['new_password'] ?? null,
                    $_POST['password_confirmation'] ?? null
                );
                $_SESSION['staff_profile_flash'] = 'Password changed.';
            } else {
                throw new StaffProfileManagementException('Select a valid profile action.');
            }

            header('Location: /staff/profile.php', true, 303);
            exit;
        } catch (StaffProfileManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if ($driverCode === 1062) {
                http_response_code(409);
                $errors[] = 'Username or email is already in use.';
            } else {
                error_log('Staff profile database operation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'Your profile could not be updated. Please try again later.';
            }
        } catch (RuntimeException $exception) {
            error_log('Staff profile operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Your profile could not be updated. Please try again later.';
        }
    }
}

$successMessage = '';
if (isset($_SESSION['staff_profile_flash']) && is_string($_SESSION['staff_profile_flash'])) {
    $successMessage = $_SESSION['staff_profile_flash'];
    unset($_SESSION['staff_profile_flash']);
}

$profile = null;
$databaseUnavailable = false;
try {
    $profile = StaffProfileManagement::getProfile($user['id']);
} catch (StaffProfileManagementException $exception) {
    http_response_code(404);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff profile could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Your profile is temporarily unavailable.';
}

$formValues = [
    'username' => (string) ($profile['username'] ?? ''),
    'email' => (string) ($profile['email'] ?? ''),
    'first_name' => (string) ($profile['first_name'] ?? ''),
    'last_name' => (string) ($profile['last_name'] ?? ''),
    'phone' => (string) ($profile['phone'] ?? ''),
];
if (is_array($submittedProfileValues)) {
    foreach ($submittedProfileValues as $field => $value) {
        $formValues[$field] = $value;
    }
}

$formatDateTime = static function (?string $value): string {
    if ($value === null || $value === '') {
        return 'Not recorded';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? 'Unavailable' : date('M j, Y g:i A', $timestamp);
};

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Profile | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root {
            --ink: #17283f;
            --page: #f3f6fa;
        }
        body {
            background: var(--page);
            color: var(--ink);
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        .surface {
            background: #fff;
            border: 1px solid #e6ebf1;
            border-radius: 1rem;
            box-shadow: 0 8px 26px rgba(23, 40, 63, .045);
        }
        .brand-mark {
            width: 42px;
            height: 42px;
            display: grid;
            place-items: center;
            border-radius: 14px;
            background: #d7eff2;
            color: #12616c;
            font-weight: 800;
        }
        .readonly-value {
            min-height: 38px;
            padding: .45rem .75rem;
            border: 1px solid #dee2e6;
            border-radius: .375rem;
            background: #f8f9fa;
        }
        @media (max-width: 575.98px) {
            .page-title { font-size: 1.45rem; }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('profile'); ?>
<main class="container-fluid px-3 px-lg-4 py-3 py-lg-4">
    <header class="surface d-flex flex-wrap justify-content-between align-items-center gap-3 p-3 p-lg-4 mb-4">
        <div class="d-flex align-items-center gap-3">
            <div class="brand-mark" aria-hidden="true">HL</div>
            <div>
                <div class="fw-semibold">Hinlo Laundry Hub</div>
                <div class="small text-secondary">Staff workspace</div>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="small text-secondary me-1">Staff: <?= e($user['username']) ?></span>
            <a class="btn btn-outline-secondary btn-sm" href="/staff/dashboard.php">Staff Dashboard</a>
            <form method="post" action="/authentication/logout.php" class="m-0">
                <?= csrfField() ?>
                <button class="btn btn-outline-danger btn-sm" type="submit">Log out</button>
            </form>
        </div>
    </header>

    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <p class="text-uppercase small fw-semibold text-secondary mb-1">Workspace</p>
            <h1 class="page-title h2 mb-1">My Profile</h1>
            <p class="text-secondary mb-0">Manage your personal information and password.</p>
        </div>
        <a class="btn btn-outline-primary" href="/staff/dashboard.php">Back to Staff Dashboard</a>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach (array_unique($errors) as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($databaseUnavailable): ?>
        <div class="surface p-4 text-secondary">Your profile cannot be displayed until the database is available.</div>
    <?php elseif ($profile !== null): ?>
        <div class="row g-4">
            <div class="col-12 col-xl-8">
                <section class="surface p-3 p-lg-4" aria-labelledby="profile-information-heading">
                    <div class="mb-4">
                        <h2 class="h4 mb-1" id="profile-information-heading">Profile information</h2>
                        <p class="text-secondary mb-0">User ID, role, account status, and employee number cannot be changed here.</p>
                    </div>
                    <form method="post" action="/staff/profile.php" autocomplete="off">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_profile">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="username" class="form-label">Username</label>
                                <input class="form-control" id="username" name="username" type="text" maxlength="50" autocomplete="username" required value="<?= e($formValues['username']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="email" class="form-label">Email</label>
                                <input class="form-control" id="email" name="email" type="email" maxlength="191" autocomplete="email" required value="<?= e($formValues['email']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="first_name" class="form-label">First name</label>
                                <input class="form-control" id="first_name" name="first_name" type="text" maxlength="100" autocomplete="given-name" required value="<?= e($formValues['first_name']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="last_name" class="form-label">Last name</label>
                                <input class="form-control" id="last_name" name="last_name" type="text" maxlength="100" autocomplete="family-name" required value="<?= e($formValues['last_name']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="phone" class="form-label">Contact number</label>
                                <input class="form-control" id="phone" name="phone" type="tel" maxlength="30" autocomplete="tel" value="<?= e($formValues['phone']) ?>">
                            </div>
                            <div class="col-md-6">
                                <span class="form-label d-block">Employee number</span>
                                <div class="readonly-value"><?= e($profile['employee_number']) ?></div>
                            </div>
                            <div class="col-md-6">
                                <span class="form-label d-block">Account status</span>
                                <div class="readonly-value"><span class="badge text-bg-success"><?= e($profile['status']) ?></span></div>
                            </div>
                            <div class="col-md-6">
                                <span class="form-label d-block">Account created</span>
                                <div class="readonly-value"><?= e($formatDateTime($profile['created_at'])) ?></div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end mt-4">
                            <button class="btn btn-primary" type="submit">Save profile</button>
                        </div>
                    </form>
                </section>
            </div>

            <div class="col-12 col-xl-4">
                <section class="surface p-3 p-lg-4" aria-labelledby="change-password-heading">
                    <div class="mb-4">
                        <h2 class="h4 mb-1" id="change-password-heading">Change password</h2>
                        <p class="text-secondary mb-0">Use your current password to set a new one.</p>
                    </div>
                    <form method="post" action="/staff/profile.php" autocomplete="off">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="change_password">
                        <div class="mb-3">
                            <label for="current_password" class="form-label">Current password</label>
                            <input class="form-control" id="current_password" name="current_password" type="password" maxlength="72" autocomplete="current-password" required>
                        </div>
                        <div class="mb-3">
                            <label for="new_password" class="form-label">New password</label>
                            <input class="form-control" id="new_password" name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                            <div class="form-text">At least 12 characters; maximum 72 bytes.</div>
                        </div>
                        <div class="mb-4">
                            <label for="password_confirmation" class="form-label">Confirm new password</label>
                            <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                        </div>
                        <button class="btn btn-outline-primary w-100" type="submit">Change password</button>
                    </form>
                </section>
            </div>
        </div>
    <?php endif; ?>
</main>
<?php StaffLayout::end(); ?>
</body>
</html>
