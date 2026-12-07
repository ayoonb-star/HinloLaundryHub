<?php

declare(strict_types=1);

if (!isset($catalogEntity) || !in_array($catalogEntity, ['services', 'categories', 'fragrances'], true)) {
    http_response_code(404);
    exit('Not found.');
}

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminCatalogManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$titles = [
    'services' => 'Services Management',
    'categories' => 'Laundry Categories',
    'fragrances' => 'Fragrance Management',
];
$addLabels = [
    'services' => 'service',
    'categories' => 'laundry category',
    'fragrances' => 'fragrance',
];
$title = $titles[$catalogEntity];
$errors = [];
$success = '';
$perPage = 20;
$searchValue = $_GET['search'] ?? '';
$search = is_string($searchValue) ? trim($searchValue) : '';
$activeValue = $_GET['availability'] ?? 'all';
$active = is_string($activeValue) && in_array($activeValue, ['all', 'active', 'inactive'], true)
    ? $activeValue
    : 'all';
$requestedPage = $_GET['page'] ?? '1';
$page = is_string($requestedPage) && preg_match('/^[1-9][0-9]{0,8}$/', $requestedPage) === 1
    ? (int) $requestedPage
    : 1;
$totalRows = 0;
$totalPages = 1;
$records = [];
$databaseUnavailable = false;

if (strlen($search) > 200 || preg_match('/[\x00-\x1F\x7F]/', $search) === 1) {
    $errors[] = 'Search must be no more than 200 characters and contain no control characters.';
    $search = '';
}
if ($activeValue !== $active) {
    $errors[] = 'Invalid availability filter.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'save') {
                $changed = AdminCatalogManagement::saveEntity(
                    $catalogEntity,
                    $_POST['id'] ?? null,
                    $_POST['name'] ?? null,
                    $_POST['description'] ?? null,
                    $_POST['pricing_mode'] ?? null,
                    $administrator['id']
                );
                $_SESSION['admin_catalog_flash'] = $changed
                    ? 'Catalog information saved.'
                    : 'No catalog changes were made.';
            } elseif ($action === 'availability') {
                AdminCatalogManagement::setEntityActive(
                    $catalogEntity,
                    $_POST['id'] ?? null,
                    $_POST['is_active'] ?? null,
                    $administrator['id']
                );
                $_SESSION['admin_catalog_flash'] = 'Catalog availability updated.';
            } else {
                throw new AdminCatalogManagementException('Select a valid catalog action.');
            }

            $parameters = [];
            if ($search !== '') {
                $parameters['search'] = $search;
            }
            if ($active !== 'all') {
                $parameters['availability'] = $active;
            }
            if ($page > 1) {
                $parameters['page'] = $page;
            }
            $location = '/admin/' . $catalogEntity . '.php';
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
                $errors[] = 'A catalog record with that name already exists.';
            } else {
                error_log('Administrator catalog operation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'Catalog management is temporarily unavailable.';
            }
        } catch (RuntimeException $exception) {
            error_log('Administrator catalog operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Catalog management is temporarily unavailable.';
        }
    }
}

if (isset($_SESSION['admin_catalog_flash']) && is_string($_SESSION['admin_catalog_flash'])) {
    $success = $_SESSION['admin_catalog_flash'];
    unset($_SESSION['admin_catalog_flash']);
}

try {
    $totalRows = AdminCatalogManagement::count($catalogEntity, $search, $active);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $records = AdminCatalogManagement::page($catalogEntity, $search, $active, $perPage, ($page - 1) * $perPage);
} catch (AdminCatalogManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Administrator catalog records could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Catalog information is temporarily unavailable.';
}

$pageUrl = static function (int $number) use ($catalogEntity, $search, $active): string {
    $parameters = [];
    if ($search !== '') {
        $parameters['search'] = $search;
    }
    if ($active !== 'all') {
        $parameters['availability'] = $active;
    }
    if ($number > 1) {
        $parameters['page'] = $number;
    }
    $url = '/admin/' . $catalogEntity . '.php';
    return $parameters === [] ? $url : $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

adminPageHeader($title, $catalogEntity, $administrator);
?>
<?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach (array_unique($errors) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<section class="admin-surface p-3 p-lg-4 mb-4">
    <h2 class="h5"><?= $catalogEntity === 'services' ? 'Add service' : ($catalogEntity === 'categories' ? 'Add laundry category' : 'Add fragrance') ?></h2>
    <form method="post" action="<?= e('/admin/' . $catalogEntity . '.php') ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="">
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label" for="new-name">Name</label>
                <input class="form-control" id="new-name" name="name" maxlength="100" required>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="new-description">Description</label>
                <input class="form-control" id="new-description" name="description" maxlength="255">
            </div>
            <?php if ($catalogEntity === 'services'): ?>
                <div class="col-md-3">
                    <label class="form-label" for="new-pricing-mode">Pricing mode</label>
                    <select class="form-select" id="new-pricing-mode" name="pricing_mode" required>
                        <option value="PerKilogram">Per kilogram</option>
                        <option value="PerPiece">Per piece</option>
                        <option value="Flat">Flat</option>
                    </select>
                </div>
            <?php endif; ?>
        </div>
        <button class="btn btn-primary mt-3" type="submit">Add <?= e($addLabels[$catalogEntity]) ?></button>
    </form>
</section>

<section class="admin-surface p-3 p-lg-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
        <div><h2 class="h4 mb-1"><?= e($title) ?></h2><p class="text-secondary mb-0"><?= e(number_format($totalRows)) ?> record(s)</p></div>
        <form class="row g-2" method="get" action="<?= e('/admin/' . $catalogEntity . '.php') ?>">
            <div class="col-sm"><label class="visually-hidden" for="catalog-search">Search</label><input class="form-control" id="catalog-search" name="search" type="search" maxlength="200" value="<?= e($search) ?>" placeholder="Search name or description"></div>
            <div class="col-sm-auto"><label class="visually-hidden" for="availability-filter">Availability</label><select class="form-select" id="availability-filter" name="availability"><option value="all" <?= $active === 'all' ? 'selected' : '' ?>>All</option><option value="active" <?= $active === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $active === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
            <div class="col-sm-auto"><button class="btn btn-outline-primary w-100" type="submit">Filter</button></div>
        </form>
    </div>
    <?php if ($databaseUnavailable): ?>
        <p class="text-secondary mb-0">Catalog records cannot be displayed until the database is available.</p>
    <?php elseif ($records === []): ?>
        <div class="text-center text-secondary py-5"><h3 class="h5">No records found</h3><p class="mb-0">There are no <?= e(strtolower($title)) ?> matching this search.</p></div>
    <?php else: ?>
        <div class="d-flex flex-column gap-3">
            <?php foreach ($records as $record): ?>
                <article class="border rounded-3 p-3">
                    <div class="d-flex flex-wrap justify-content-between gap-3">
                        <div>
                            <h3 class="h5 mb-1"><?= e($record['name']) ?> <span class="badge <?= (int) $record['is_active'] === 1 ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= (int) $record['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></h3>
                            <p class="text-secondary mb-2"><?= e($record['description'] ?? 'No description') ?></p>
                            <?php if ($catalogEntity === 'services'): ?>
                                <div class="small"><strong>Pricing mode:</strong> <?= e($record['pricing_mode']) ?></div>
                                <div class="small"><strong>Current applicable prices:</strong> <?= e($record['price_summary'] ?? 'No current active prices') ?></div>
                            <?php elseif ($catalogEntity === 'categories'): ?>
                                <div class="small"><strong>Related services and applicable prices:</strong> <?= e($record['related_services'] ?? 'No current applicable service prices') ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-column gap-2">
                            <details>
                                <summary>Edit details</summary>
                                <form method="post" action="<?= e('/admin/' . $catalogEntity . '.php') ?>" class="border rounded p-3 mt-2">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="save">
                                    <input type="hidden" name="id" value="<?= e($record['id']) ?>">
                                    <label class="form-label" for="name-<?= e($record['id']) ?>">Name</label>
                                    <input class="form-control mb-2" id="name-<?= e($record['id']) ?>" name="name" maxlength="100" required value="<?= e($record['name']) ?>">
                                    <label class="form-label" for="description-<?= e($record['id']) ?>">Description</label>
                                    <textarea class="form-control mb-2" id="description-<?= e($record['id']) ?>" name="description" maxlength="255" rows="2"><?= e($record['description'] ?? '') ?></textarea>
                                    <?php if ($catalogEntity === 'services'): ?>
                                        <label class="form-label" for="mode-<?= e($record['id']) ?>">Pricing mode</label>
                                        <select class="form-select mb-2" id="mode-<?= e($record['id']) ?>" name="pricing_mode">
                                            <?php foreach (['PerKilogram', 'PerPiece', 'Flat'] as $mode): ?><option value="<?= e($mode) ?>" <?= $record['pricing_mode'] === $mode ? 'selected' : '' ?>><?= e($mode) ?></option><?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-primary" type="submit">Save changes</button>
                                </form>
                            </details>
                            <form method="post" action="<?= e('/admin/' . $catalogEntity . '.php') ?>" onsubmit="return confirm('Change availability for this record?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="availability">
                                <input type="hidden" name="id" value="<?= e($record['id']) ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $record['is_active'] === 1 ? '0' : '1' ?>">
                                <button class="btn btn-sm <?= (int) $record['is_active'] === 1 ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit"><?= (int) $record['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                            </form>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($totalPages > 1): ?>
            <nav class="mt-4" aria-label="Catalog pages"><ul class="pagination mb-0">
                <?php for ($number = 1; $number <= $totalPages; $number++): ?><li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="<?= e($pageUrl($number)) ?>"><?= e($number) ?></a></li><?php endfor; ?>
            </ul></nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php adminPageFooter(); ?>
