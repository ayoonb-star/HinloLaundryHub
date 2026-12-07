<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminCatalogManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$errors = [];
$success = '';
$perPage = 20;
$searchValue = $_GET['search'] ?? '';
$search = is_string($searchValue) ? trim($searchValue) : '';
$scopeValue = $_GET['scope'] ?? 'all';
$scope = is_string($scopeValue) && in_array($scopeValue, ['all', 'general', 'category'], true) ? $scopeValue : 'all';
$activeValue = $_GET['availability'] ?? 'all';
$active = is_string($activeValue) && in_array($activeValue, ['all', 'active', 'inactive'], true) ? $activeValue : 'all';
$requestedPage = $_GET['page'] ?? '1';
$page = is_string($requestedPage) && preg_match('/^[1-9][0-9]{0,8}$/', $requestedPage) === 1 ? (int) $requestedPage : 1;
$totalRows = 0;
$totalPages = 1;
$prices = [];
$services = [];
$categories = [];
$databaseUnavailable = false;
if (strlen($search) > 200 || preg_match('/[\x00-\x1F\x7F]/', $search) === 1) {
    $errors[] = 'Search must be no more than 200 characters and contain no control characters.';
    $search = '';
}
if ($scopeValue !== $scope || $activeValue !== $active) {
    $errors[] = 'Invalid pricing filter.';
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'add') {
                AdminCatalogManagement::addPrice(
                    $_POST['service_id'] ?? null,
                    $_POST['category_id'] ?? '',
                    $_POST['price'] ?? null,
                    $_POST['effective_from'] ?? null,
                    $administrator['id']
                );
                $_SESSION['admin_pricing_flash'] = 'Service price added.';
            } elseif ($action === 'update') {
                $changed = AdminCatalogManagement::updatePrice(
                    $_POST['id'] ?? null,
                    $_POST['price'] ?? null,
                    $_POST['is_active'] ?? null,
                    $administrator['id']
                );
                $_SESSION['admin_pricing_flash'] = $changed
                    ? 'Service price updated.'
                    : 'No service price changes were made.';
            } else {
                throw new AdminCatalogManagementException('Select a valid pricing action.');
            }

            $parameters = [];
            if ($search !== '') {
                $parameters['search'] = $search;
            }
            if ($scope !== 'all') {
                $parameters['scope'] = $scope;
            }
            if ($active !== 'all') {
                $parameters['availability'] = $active;
            }
            if ($page > 1) {
                $parameters['page'] = $page;
            }
            $location = '/admin/pricing.php';
            if ($parameters !== []) {
                $location .= '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
            }
            header('Location: ' . $location, true, 303);
            exit;
        } catch (AdminCatalogManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                http_response_code(409);
                $errors[] = 'A price already exists for this service, category scope, and effective date.';
            } else {
                error_log('Pricing database operation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'Pricing management is temporarily unavailable.';
            }
        } catch (RuntimeException $exception) {
            error_log('Pricing operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Pricing management is temporarily unavailable.';
        }
    }
}

if (isset($_SESSION['admin_pricing_flash']) && is_string($_SESSION['admin_pricing_flash'])) {
    $success = $_SESSION['admin_pricing_flash'];
    unset($_SESSION['admin_pricing_flash']);
}

try {
    $services = AdminCatalogManagement::activeServices();
    $categories = AdminCatalogManagement::activeCategories();
    $totalRows = AdminCatalogManagement::priceCount($search, $scope, $active);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $prices = AdminCatalogManagement::pricePage($search, $scope, $active, $perPage, ($page - 1) * $perPage);
} catch (AdminCatalogManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Pricing records could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Pricing information is temporarily unavailable.';
}

$pageUrl = static function (int $number) use ($search, $scope, $active): string {
    $parameters = [];
    if ($search !== '') { $parameters['search'] = $search; }
    if ($scope !== 'all') { $parameters['scope'] = $scope; }
    if ($active !== 'all') { $parameters['availability'] = $active; }
    if ($number > 1) { $parameters['page'] = $number; }
    return '/admin/pricing.php' . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
};

adminPageHeader('Pricing Management', 'pricing', $administrator);
?>
<?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach (array_unique($errors) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<section class="admin-surface p-3 p-lg-4 mb-4">
    <h2 class="h5">Add service price</h2>
    <p class="small text-secondary">Choose General pricing or a category-specific override. Category-specific prices take precedence; the database trigger maintains category_scope_id.</p>
    <?php if ($services === []): ?>
        <p class="text-secondary mb-0">No active services are available for pricing.</p>
    <?php else: ?>
        <form method="post" action="/admin/pricing.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add">
            <div class="row g-3">
                <div class="col-md-3"><label class="form-label" for="service_id">Service</label><select class="form-select" id="service_id" name="service_id" required><?php foreach ($services as $service): ?><option value="<?= e($service['id']) ?>"><?= e($service['name'] . ' (' . $service['pricing_mode'] . ')') ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="form-label" for="category_id">Pricing scope</label><select class="form-select" id="category_id" name="category_id"><option value="">General service price</option><?php foreach ($categories as $category): ?><option value="<?= e($category['id']) ?>"><?= e($category['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-2"><label class="form-label" for="price">Price</label><input class="form-control" id="price" name="price" type="number" min="0.01" max="99999999.99" step="0.01" required></div>
                <div class="col-md-3"><label class="form-label" for="effective_from">Effective from</label><input class="form-control" id="effective_from" name="effective_from" type="datetime-local" value="<?= e(date('Y-m-d\TH:i')) ?>" required></div>
                <div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Add</button></div>
            </div>
        </form>
    <?php endif; ?>
</section>

<section class="admin-surface p-3 p-lg-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
        <div><h2 class="h4 mb-1">Service prices</h2><p class="text-secondary mb-0"><?= e(number_format($totalRows)) ?> price record(s); historical order-item snapshots are not modified.</p></div>
        <form class="row g-2" method="get" action="/admin/pricing.php">
            <div class="col-sm"><label class="visually-hidden" for="price-search">Search prices</label><input class="form-control" id="price-search" type="search" name="search" maxlength="200" value="<?= e($search) ?>" placeholder="Search service or category"></div>
            <div class="col-sm-auto"><label class="visually-hidden" for="price-scope">Scope</label><select class="form-select" id="price-scope" name="scope"><option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>All scopes</option><option value="general" <?= $scope === 'general' ? 'selected' : '' ?>>General</option><option value="category" <?= $scope === 'category' ? 'selected' : '' ?>>Category-specific</option></select></div>
            <div class="col-sm-auto"><label class="visually-hidden" for="price-availability">Availability</label><select class="form-select" id="price-availability" name="availability"><option value="all" <?= $active === 'all' ? 'selected' : '' ?>>All</option><option value="active" <?= $active === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $active === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
            <div class="col-sm-auto"><button class="btn btn-outline-primary w-100" type="submit">Filter</button></div>
        </form>
    </div>
    <?php if ($databaseUnavailable): ?>
        <p class="text-secondary mb-0">Prices cannot be displayed until the database is available.</p>
    <?php elseif ($prices === []): ?>
        <div class="text-center text-secondary py-5"><h3 class="h5">No prices found</h3><p class="mb-0">No price records match this filter.</p></div>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-striped align-middle">
            <thead><tr><th>Service</th><th>Pricing scope</th><th>Effective from</th><th>Price and availability</th></tr></thead>
            <tbody>
            <?php foreach ($prices as $record): ?>
                <tr>
                    <td><?= e($record['service_name']) ?><small class="d-block text-secondary"><?= e($record['pricing_mode']) ?></small></td>
                    <td><?= e($record['category_name'] ?? 'General service price') ?></td>
                    <td><?= e($record['effective_from']) ?></td>
                    <td>
                        <form class="d-flex flex-wrap align-items-center gap-2" method="post" action="/admin/pricing.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="id" value="<?= e($record['id']) ?>">
                            <label class="visually-hidden" for="price-value-<?= e($record['id']) ?>">Price</label>
                            <input class="form-control form-control-sm" style="max-width: 130px" id="price-value-<?= e($record['id']) ?>" name="price" type="number" min="0.01" max="99999999.99" step="0.01" value="<?= e($record['price']) ?>" required>
                            <select class="form-select form-select-sm" style="max-width: 125px" name="is_active" aria-label="Price availability"><option value="1" <?= (int) $record['is_active'] === 1 ? 'selected' : '' ?>>Active</option><option value="0" <?= (int) $record['is_active'] === 0 ? 'selected' : '' ?>>Inactive</option></select>
                            <button class="btn btn-sm btn-outline-primary" type="submit">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($totalPages > 1): ?><nav aria-label="Price pages"><ul class="pagination mb-0"><?php for ($number = 1; $number <= $totalPages; $number++): ?><li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="<?= e($pageUrl($number)) ?>"><?= e($number) ?></a></li><?php endfor; ?></ul></nav><?php endif; ?>
    <?php endif; ?>
</section>
<?php adminPageFooter(); ?>
