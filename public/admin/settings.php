<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminSettingsManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$errors = [];
$success = '';
$settings = [];
$databaseUnavailable = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        try {
            if (($_POST['action'] ?? null) !== 'update') {
                throw new AdminSettingsManagementException('Select a valid settings action.');
            }
            $changed = AdminSettingsManagement::update(
                $_POST['id'] ?? null,
                $_POST['setting_value'] ?? null,
                $administrator['id']
            );
            $_SESSION['admin_settings_flash'] = $changed ? 'Setting updated.' : 'No setting changes were made.';
            header('Location: /admin/settings.php', true, 303);
            exit;
        } catch (AdminSettingsManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('System settings database operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'System settings are temporarily unavailable.';
        } catch (RuntimeException $exception) {
            error_log('System settings operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'System settings are temporarily unavailable.';
        }
    }
}
if (isset($_SESSION['admin_settings_flash']) && is_string($_SESSION['admin_settings_flash'])) {
    $success = $_SESSION['admin_settings_flash'];
    unset($_SESSION['admin_settings_flash']);
}
try {
    $settings = AdminSettingsManagement::page();
} catch (PDOException | RuntimeException $exception) {
    error_log('System settings could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'System settings are temporarily unavailable.';
}

adminPageHeader('System Settings', 'settings', $administrator);
?>
<?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach (array_unique($errors) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="admin-surface p-3 p-lg-4">
    <p class="text-secondary">Only existing non-secret settings can be edited. Setting keys and groups are preserved; no new configuration keys are created here.</p>
    <?php if ($databaseUnavailable): ?>
        <p class="mb-0">Settings cannot be displayed until the database is available.</p>
    <?php elseif ($settings === []): ?>
        <div class="text-center text-secondary py-5">
            <h2 class="h5">No system settings are configured</h2>
            <p class="mb-0">The live database contains no supported setting keys. No settings have been invented or added.</p>
        </div>
    <?php else: ?>
        <div class="d-flex flex-column gap-3">
            <?php foreach ($settings as $setting): ?>
                <article class="border rounded-3 p-3">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <div><h2 class="h5 mb-1"><?= e($setting['setting_key']) ?></h2><span class="badge text-bg-light border"><?= e($setting['setting_group']) ?></span></div>
                        <small class="text-secondary">Updated <?= e($setting['updated_at']) ?></small>
                    </div>
                    <?php if ($setting['description'] !== null && $setting['description'] !== ''): ?><p class="text-secondary"><?= e($setting['description']) ?></p><?php endif; ?>
                    <form method="post" action="/admin/settings.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= e($setting['id']) ?>">
                        <label class="form-label" for="setting-<?= e($setting['id']) ?>">Value</label>
                        <textarea class="form-control mb-2" id="setting-<?= e($setting['id']) ?>" name="setting_value" rows="3" maxlength="65535"><?= e($setting['setting_value'] ?? '') ?></textarea>
                        <button class="btn btn-primary" type="submit">Save setting</button>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php adminPageFooter(); ?>
