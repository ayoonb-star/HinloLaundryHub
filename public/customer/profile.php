<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerManagement.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerLayout.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Customer']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$errors = [];
$successMessage = '';
$profile = null;
$profileInput = [];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (isset($_SESSION['customer_profile_flash']) && is_string($_SESSION['customer_profile_flash'])) {
    $successMessage = $_SESSION['customer_profile_flash'];
    unset($_SESSION['customer_profile_flash']);
}

if ($requestMethod === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        $action = $_POST['action'] ?? null;
        try {
            if ($action === 'profile') {
                foreach (['username', 'email', 'first_name', 'last_name', 'phone', 'address'] as $field) {
                    $value = $_POST[$field] ?? '';
                    $profileInput[$field] = is_string($value) ? $value : '';
                }
                $changed = CustomerManagement::updateProfile(
                    $user['id'],
                    $_POST['username'] ?? null,
                    $_POST['email'] ?? null,
                    $_POST['first_name'] ?? null,
                    $_POST['last_name'] ?? null,
                    $_POST['phone'] ?? null,
                    $_POST['address'] ?? null
                );
                $_SESSION['customer_profile_flash'] = $changed
                    ? 'Your profile has been updated.'
                    : 'Your profile is already up to date.';
                header('Location: /customer/profile.php', true, 303);
                exit;
            }

            if ($action === 'password') {
                CustomerManagement::changePassword(
                    $user['id'],
                    $_POST['current_password'] ?? null,
                    $_POST['new_password'] ?? null,
                    $_POST['password_confirmation'] ?? null
                );
                unset($_POST['current_password'], $_POST['new_password'], $_POST['password_confirmation']);
                $_SESSION['customer_profile_flash'] = 'Your password has been changed.';
                header('Location: /customer/profile.php', true, 303);
                exit;
            }

            throw new CustomerManagementException('Select a valid profile action.');
        } catch (CustomerManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException | RuntimeException $exception) {
            error_log('Customer profile update failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Your profile could not be updated right now. Please try again later.';
        }
    }
}

try {
    $profile = CustomerManagement::profile($user['id']);
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer profile could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $errors[] = 'Profile information is temporarily unavailable.';
}

if ($profile !== null) {
    foreach (['username', 'email', 'first_name', 'last_name', 'phone', 'address'] as $field) {
        if (!array_key_exists($field, $profileInput)) {
            $profileInput[$field] = (string) ($profile[$field] ?? '');
        }
    }
}

CustomerLayout::start($user, 'profile', 'My Profile', 'Manage your own contact details and account password.');
?>
<?php if ($successMessage !== ''): ?>
    <div class="alert alert-success" role="status"><?= e($successMessage) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if ($profile !== null): ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <section class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <h2 class="h5 mb-3">Personal information</h2>
                    <form method="post" action="/customer/profile.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="profile">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="first_name">First name</label>
                                <input class="form-control" id="first_name" name="first_name" maxlength="100" value="<?= e($profileInput['first_name']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="last_name">Last name</label>
                                <input class="form-control" id="last_name" name="last_name" maxlength="100" value="<?= e($profileInput['last_name']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="username">Username</label>
                                <input class="form-control" id="username" name="username" maxlength="50" value="<?= e($profileInput['username']) ?>" autocomplete="username" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="email">Email address</label>
                                <input class="form-control" id="email" name="email" type="email" maxlength="191" value="<?= e($profileInput['email']) ?>" autocomplete="email" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="phone">Contact number</label>
                                <input class="form-control" id="phone" name="phone" type="tel" maxlength="30" value="<?= e($profileInput['phone']) ?>" autocomplete="tel">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="address">Address</label>
                                <input class="form-control" id="address" name="address" maxlength="255" value="<?= e($profileInput['address']) ?>" autocomplete="street-address">
                            </div>
                        </div>
                        <button class="btn btn-primary mt-4" type="submit">Save profile</button>
                    </form>
                </div>
            </section>

            <section class="card border-0 shadow-sm mt-4">
                <div class="card-body p-4">
                    <h2 class="h5 mb-3">Change password</h2>
                    <form method="post" action="/customer/profile.php" autocomplete="off">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="password">
                        <div class="mb-3">
                            <label class="form-label" for="current_password">Current password</label>
                            <input class="form-control" id="current_password" name="current_password" type="password" maxlength="72" autocomplete="current-password" required>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="new_password">New password</label>
                                <input class="form-control" id="new_password" name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="password_confirmation">Confirm new password</label>
                                <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
                            </div>
                        </div>
                        <button class="btn btn-outline-primary mt-4" type="submit">Change password</button>
                    </form>
                </div>
            </section>
        </div>
        <div class="col-lg-5">
            <section class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <h2 class="h5">Account details</h2>
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Account status</dt>
                        <dd class="col-sm-7"><?= e($profile['status']) ?></dd>
                        <dt class="col-sm-5">Member since</dt>
                        <dd class="col-sm-7"><?= e($profile['created_at']) ?></dd>
                    </dl>
                    <p class="small text-secondary mt-3 mb-0">Your account role and status are managed by the service team and cannot be changed here.</p>
                </div>
            </section>
        </div>
    </div>
<?php endif; ?>
<?php CustomerLayout::end(); ?>
