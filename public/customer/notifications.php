<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerNotificationManagement.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerLayout.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Customer']);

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
$filters = ['search' => '', 'filter' => 'all'];
$page = 1;
$perPage = 10;
$summary = null;
$totalRows = 0;
$totalPages = 1;
$notifications = [];
$successMessage = '';

if (isset($_SESSION['customer_notification_flash']) && is_string($_SESSION['customer_notification_flash'])) {
    $successMessage = $_SESSION['customer_notification_flash'];
    unset($_SESSION['customer_notification_flash']);
}

if ($requestMethod === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'mark_read') {
                $changed = CustomerNotificationManagement::markRead(
                    $_POST['notification_id'] ?? null,
                    $user['id']
                );
                $_SESSION['customer_notification_flash'] = $changed
                    ? 'Notification marked as read.'
                    : 'That notification was already read.';
            } elseif ($action === 'mark_all_read') {
                $count = CustomerNotificationManagement::markAllRead($user['id']);
                $_SESSION['customer_notification_flash'] = $count > 0
                    ? 'All your unread notifications were marked as read.'
                    : 'You have no unread notifications.';
            } else {
                throw new CustomerNotificationManagementException('Select a valid notification action.');
            }

            $returnFilters = [];
            $rawSearch = $_POST['search'] ?? '';
            $rawFilter = $_POST['filter'] ?? 'all';
            $rawPage = $_POST['page'] ?? '1';
            if (is_string($rawSearch) && trim($rawSearch) !== '') {
                $returnFilters['search'] = trim($rawSearch);
            }
            if (is_string($rawFilter) && $rawFilter !== 'all') {
                $returnFilters['filter'] = $rawFilter;
            }
            if (is_string($rawPage) && preg_match('/^[1-9][0-9]{0,8}$/', $rawPage) === 1 && $rawPage !== '1') {
                $returnFilters['page'] = $rawPage;
            }
            $returnUrl = '/customer/notifications.php';
            if ($returnFilters !== []) {
                $returnUrl .= '?' . http_build_query($returnFilters, '', '&', PHP_QUERY_RFC3986);
            }
            header('Location: ' . $returnUrl, true, 303);
            exit;
        } catch (CustomerNotificationManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException | RuntimeException $exception) {
            error_log('Customer notification update failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Notifications could not be updated right now. Please try again later.';
        }
    }
}

if ($requestMethod === 'GET' || $errors !== []) {
    try {
        foreach (['search', 'filter'] as $field) {
            if (isset($_GET[$field])) {
                if (!is_string($_GET[$field])) {
                    throw new CustomerNotificationManagementException('Enter valid notification filters.');
                }
                $filters[$field] = trim($_GET[$field]);
            }
        }
        if (!in_array($filters['filter'], ['all', 'unread', 'read'], true)) {
            throw new CustomerNotificationManagementException('Select a valid notification filter.');
        }
        if (isset($_GET['page'])) {
            if (!is_string($_GET['page']) || preg_match('/^[1-9][0-9]{0,8}$/', $_GET['page']) !== 1) {
                throw new CustomerNotificationManagementException('Select a valid results page.');
            }
            $page = (int) $_GET['page'];
        }

        $summary = CustomerNotificationManagement::summary($user['id']);
        $totalRows = CustomerNotificationManagement::count($user['id'], $filters);
        $totalPages = max(1, (int) ceil($totalRows / $perPage));
        $page = min($page, $totalPages);
        $notifications = CustomerNotificationManagement::page(
            $user['id'],
            $filters,
            $perPage,
            ($page - 1) * $perPage
        );
    } catch (CustomerNotificationManagementException $exception) {
        http_response_code(422);
        $errors[] = $exception->getMessage();
    } catch (PDOException | RuntimeException $exception) {
        error_log('Customer notifications could not be loaded: ' . get_class($exception));
        http_response_code(503);
        $errors[] = 'Notifications are temporarily unavailable.';
    }
}

$paginationUrl = static function (int $number) use ($filters): string {
    $parameters = [];
    if ($filters['search'] !== '') {
        $parameters['search'] = $filters['search'];
    }
    if ($filters['filter'] !== 'all') {
        $parameters['filter'] = $filters['filter'];
    }
    if ($number > 1) {
        $parameters['page'] = $number;
    }
    return '/customer/notifications.php' . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
};

CustomerLayout::start($user, 'notifications', 'Notifications', 'View updates associated with your Customer account.');
?>
<?php if ($successMessage !== ''): ?>
    <div class="alert alert-success" role="status"><?= e($successMessage) ?></div>
<?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if ($summary !== null): ?>
<div class="row g-3 mb-4">
    <div class="col-4"><div class="card border-0 shadow-sm"><div class="card-body"><div class="small text-secondary">Total</div><div class="h3 mb-0"><?= e($summary['total']) ?></div></div></div></div>
    <div class="col-4"><div class="card border-0 shadow-sm"><div class="card-body"><div class="small text-secondary">Unread</div><div class="h3 mb-0"><?= e($summary['unread']) ?></div></div></div></div>
    <div class="col-4"><div class="card border-0 shadow-sm"><div class="card-body"><div class="small text-secondary">Read</div><div class="h3 mb-0"><?= e($summary['read']) ?></div></div></div></div>
</div>
<?php else: ?>
    <div class="alert alert-warning" role="status">Notification totals are unavailable.</div>
<?php endif; ?>

<section class="card border-0 shadow-sm mb-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
            <form class="row g-2 align-items-end flex-grow-1" method="get" action="/customer/notifications.php">
                <div class="col-md-6">
                    <label class="form-label" for="search">Search notifications</label>
                    <input class="form-control" id="search" name="search" type="search" maxlength="200" value="<?= e($filters['search']) ?>" placeholder="Title, message, or type">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="filter">Read status</label>
                    <select class="form-select" id="filter" name="filter">
                        <option value="all" <?= $filters['filter'] === 'all' ? 'selected' : '' ?>>All</option>
                        <option value="unread" <?= $filters['filter'] === 'unread' ? 'selected' : '' ?>>Unread</option>
                        <option value="read" <?= $filters['filter'] === 'read' ? 'selected' : '' ?>>Read</option>
                    </select>
                </div>
                <div class="col-md-2 d-grid"><button class="btn btn-primary" type="submit">Filter</button></div>
            </form>
            <?php if ($summary !== null && $summary['unread'] > 0): ?>
                <form method="post" action="/customer/notifications.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="mark_all_read">
                    <input type="hidden" name="search" value="<?= e($filters['search']) ?>">
                    <input type="hidden" name="filter" value="<?= e($filters['filter']) ?>">
                    <input type="hidden" name="page" value="<?= e($page) ?>">
                    <button class="btn btn-outline-primary" type="submit">Mark all as read</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5 mb-3">Your notifications</h2>
        <?php if ($summary === null): ?>
            <p class="text-secondary mb-0">Notification records could not be loaded.</p>
        <?php elseif ($notifications === []): ?>
            <div class="text-center py-4">
                <h3 class="h6">No notifications found</h3>
                <p class="text-secondary mb-0">Customer notifications associated with your account will appear here.</p>
            </div>
        <?php else: ?>
            <div class="list-group list-group-flush">
                <?php foreach ($notifications as $notification): ?>
                    <article class="list-group-item px-0 py-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center gap-2">
                                    <h3 class="h6 mb-0"><?= e($notification['title']) ?></h3>
                                    <span class="badge <?= (int) $notification['is_read'] === 1 ? 'text-bg-light' : 'text-bg-primary' ?>"><?= (int) $notification['is_read'] === 1 ? 'Read' : 'Unread' ?></span>
                                </div>
                                <p class="mb-1 mt-2 text-break"><?= nl2br(e($notification['message'])) ?></p>
                                <div class="small text-secondary"><?= e($notification['type']) ?> · <?= e($notification['created_at']) ?></div>
                                <?php if ($notification['order_id'] !== null): ?>
                                    <a class="btn btn-sm btn-outline-primary mt-2" href="/customer/order_tracking.php?view=<?= e($notification['order_id']) ?>">View linked order</a>
                                <?php endif; ?>
                            </div>
                            <?php if ((int) $notification['is_read'] === 0): ?>
                                <form method="post" action="/customer/notifications.php">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="mark_read">
                                    <input type="hidden" name="notification_id" value="<?= e($notification['id']) ?>">
                                    <input type="hidden" name="search" value="<?= e($filters['search']) ?>">
                                    <input type="hidden" name="filter" value="<?= e($filters['filter']) ?>">
                                    <input type="hidden" name="page" value="<?= e($page) ?>">
                                    <button class="btn btn-sm btn-outline-primary" type="submit">Mark as read</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav class="mt-3" aria-label="Notification pages">
                    <ul class="pagination mb-0">
                        <?php for ($number = 1; $number <= $totalPages; $number++): ?>
                            <li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="<?= e($paginationUrl($number)) ?>"><?= e($number) ?></a></li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php CustomerLayout::end(); ?>
