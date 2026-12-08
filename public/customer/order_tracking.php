<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerPortalManagement.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerLayout.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Customer']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}

$errors = [];
$statusFilter = '';
$page = 1;
$perPage = 10;
$viewId = null;
$totalRows = 0;
$totalPages = 1;
$orders = [];
$detail = null;
$items = [];
$history = [];
$queryFailed = false;

try {
    if (isset($_GET['status'])) {
        if (!is_string($_GET['status'])) {
            throw new CustomerPortalManagementException('Select a valid order status.');
        }
        $statusFilter = $_GET['status'] === 'all' ? '' : $_GET['status'];
    }
    if ($statusFilter !== '' && !in_array($statusFilter, CustomerPortalManagement::ORDER_STATUSES, true)) {
        throw new CustomerPortalManagementException('Select a valid order status.');
    }
    if (isset($_GET['page'])) {
        if (!is_string($_GET['page']) || preg_match('/^[1-9][0-9]{0,8}$/', $_GET['page']) !== 1) {
            throw new CustomerPortalManagementException('Select a valid results page.');
        }
        $page = (int) $_GET['page'];
    }
    if (isset($_GET['view'])) {
        $viewId = CustomerPortalManagement::validateRecordId($_GET['view'], 'order');
    }

    $filters = ['status' => $statusFilter];
    $totalRows = CustomerPortalManagement::orderCount($user['id'], $filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $orders = CustomerPortalManagement::orderPage(
        $user['id'],
        $filters,
        $perPage,
        ($page - 1) * $perPage
    );

    if ($viewId !== null) {
        $detail = CustomerPortalManagement::orderDetails($user['id'], $viewId);
        if ($detail === null) {
            http_response_code(404);
            $errors[] = 'Laundry order not found.';
        } else {
            $items = CustomerPortalManagement::orderItems($user['id'], $viewId);
            $history = CustomerPortalManagement::orderStatusHistory($user['id'], $viewId);
        }
    }
} catch (CustomerPortalManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer order tracking data could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $queryFailed = true;
    $errors[] = 'Order information is temporarily unavailable.';
}

$statusClasses = [
    'Received' => 'text-bg-secondary',
    'Washing' => 'text-bg-primary',
    'Drying' => 'text-bg-primary',
    'Folding' => 'text-bg-primary',
    'Dry Cleaning' => 'text-bg-primary',
    'Comforter Cleaning' => 'text-bg-primary',
    'Ready for Pick-Up' => 'text-bg-success',
    'Released' => 'text-bg-dark',
    'Cancelled' => 'text-bg-danger',
];
$meaningForStatus = static function (string $status): string {
    if (in_array(
        $status,
        ['Received', 'Washing', 'Drying', 'Folding', 'Dry Cleaning', 'Comforter Cleaning'],
        true
    )) {
        return 'Processing';
    }
    if ($status === 'Ready for Pick-Up') {
        return 'Ready for pick-up';
    }
    return $status;
};

CustomerLayout::start($user, 'orders', 'Order Tracking', 'Follow the processing status and service details for orders on your account.');
?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<section class="card border-0 shadow-sm mb-4">
    <div class="card-body p-4">
        <form class="row g-3 align-items-end" method="get" action="/customer/order_tracking.php">
            <div class="col-md-5">
                <label class="form-label" for="status">Order status</label>
                <select class="form-select" id="status" name="status">
                    <option value="all" <?= $statusFilter === '' ? 'selected' : '' ?>>All statuses</option>
                    <?php foreach (CustomerPortalManagement::ORDER_STATUSES as $status): ?>
                        <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-grid"><button class="btn btn-primary" type="submit">Filter</button></div>
        </form>
    </div>
</section>

<?php if ($detail !== null): ?>
    <section class="card border-0 shadow-sm mb-4" aria-labelledby="order-details-heading">
        <div class="card-body p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <h2 class="h5 mb-1" id="order-details-heading">Order <?= e($detail['order_number']) ?></h2>
                    <span class="badge <?= e($statusClasses[$detail['status']] ?? 'text-bg-secondary') ?>"><?= e($detail['status']) ?></span>
                    <span class="ms-2 text-secondary"><?= e($meaningForStatus((string) $detail['status'])) ?></span>
                </div>
                <a class="btn btn-sm btn-outline-secondary" href="/customer/order_tracking.php<?= $statusFilter !== '' ? '?status=' . rawurlencode($statusFilter) : '' ?>">Close details</a>
            </div>

            <div class="row g-3 mt-2 mb-4">
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Received</div><div><?= e($detail['received_at']) ?></div></div>
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Customer's requested pick-up</div><div><?= e($detail['preferred_pickup_date'] ?? 'Not recorded') ?></div><small class="text-secondary"><?= e(PickupSchedule::formatWindow($detail['preferred_pickup_start_time'] ?? null, $detail['preferred_pickup_end_time'] ?? null)) ?> · Subject to Staff confirmation</small></div>
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Completed</div><div><?= e($detail['completed_at'] ?? 'Not completed') ?></div></div>
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Order total</div><div>PHP <?= e($detail['total_amount']) ?></div></div>
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Payment status</div><div><?= e($detail['payment_status']) ?></div></div>
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Total paid</div><div>PHP <?= e($detail['total_paid']) ?></div></div>
                <div class="col-sm-6 col-lg-3"><div class="small text-secondary">Remaining balance</div><div>PHP <?= e($detail['remaining_balance']) ?></div></div>
            </div>

            <h3 class="h6">Order items and price snapshots</h3>
            <?php if ($items === []): ?>
                <p class="text-secondary">No order items are recorded.</p>
            <?php else: ?>
                <div class="table-responsive mb-4">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Service</th><th>Category</th><th>Measure</th><th>Fragrance</th><th>Unit price</th><th>Line total</th></tr></thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?= e($item['service_name']) ?><br><span class="small text-secondary"><?= e($item['pricing_mode']) ?></span></td>
                                    <td><?= e($item['category_name'] ?? 'Unavailable') ?></td>
                                    <td><?= $item['weight'] === null ? e($item['quantity']) . ' piece(s)' : e($item['weight']) . ' kg' ?></td>
                                    <td><?= e($item['fragrance_name'] ?? 'None recorded') ?></td>
                                    <td>PHP <?= e($item['unit_price']) ?></td>
                                    <td>PHP <?= e($item['line_total']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3 class="h6">Status history</h3>
            <?php if ($history === []): ?>
                <p class="text-secondary mb-0">No status history is available for this order.</p>
            <?php else: ?>
                <ol class="list-group list-group-numbered">
                    <?php foreach ($history as $entry): ?>
                        <li class="list-group-item">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <strong><?= e($entry['status']) ?></strong>
                                <time datetime="<?= e(date('c', strtotime((string) $entry['changed_at']))) ?>"><?= e($entry['changed_at']) ?></time>
                            </div>
                            <div class="small text-secondary">Changed by <?= e($entry['changed_by']) ?></div>
                            <?php if ($entry['notes'] !== null && trim((string) $entry['notes']) !== ''): ?>
                                <div class="small mt-1"><?= e($entry['notes']) ?></div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            <p class="small text-secondary mt-3 mb-0">Order status changes are managed by Staff. Payment collection is handled in person at the laundry shop.</p>
        </div>
    </section>
<?php endif; ?>

<section class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5 mb-3">Your laundry orders</h2>
        <?php if ($queryFailed): ?>
            <p class="text-secondary mb-0">Order records could not be loaded.</p>
        <?php elseif ($orders === []): ?>
            <div class="text-center py-4">
                <h3 class="h6">No orders found</h3>
                <p class="text-secondary mb-0">Orders created by Staff for your Customer account will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Order</th><th>Received</th><th>Preferred pick-up</th><th>Status</th><th>Total</th><th>Payment</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($orders as $order): ?>
                            <tr>
                                <td><?= e($order['order_number']) ?></td>
                                <td><?= e($order['received_at']) ?></td>
                                <td><?= e($order['preferred_pickup_date'] ?? 'Not recorded') ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($order['preferred_pickup_start_time'] ?? null, $order['preferred_pickup_end_time'] ?? null)) ?></span></td>
                                <td><span class="badge <?= e($statusClasses[$order['status']] ?? 'text-bg-secondary') ?>"><?= e($order['status']) ?></span></td>
                                <td>PHP <?= e($order['total_amount']) ?></td>
                                <td><?= e($order['payment_status']) ?></td>
                                <td><a class="btn btn-sm btn-outline-primary" href="/customer/order_tracking.php?<?= e(http_build_query(array_filter(['status' => $statusFilter, 'view' => $order['id']], static fn ($value) => $value !== ''), '', '&', PHP_QUERY_RFC3986)) ?>">Details</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Order pages">
                    <ul class="pagination mb-0">
                        <?php for ($number = 1; $number <= $totalPages; $number++): ?>
                            <?php $parameters = array_filter(['status' => $statusFilter, 'page' => $number > 1 ? $number : ''], static fn ($value) => $value !== ''); ?>
                            <li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="/customer/order_tracking.php?<?= e(http_build_query($parameters, '', '&', PHP_QUERY_RFC3986)) ?>"><?= e($number) ?></a></li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php CustomerLayout::end(); ?>
