<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffOrderHistoryManagement.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffPaymentManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Staff']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed.');
}

$errors = [];
$search = '';
$dateFrom = '';
$dateTo = '';
$page = 1;
$viewId = null;
$perPage = 15;
$filterSource = $_GET;

if (array_key_exists('search', $filterSource)) {
    if (!is_string($filterSource['search'])) {
        $errors[] = 'Enter a valid search term.';
    } else {
        $search = trim($filterSource['search']);
        if (mb_strlen($search, 'UTF-8') > 200) {
            $errors[] = 'Search terms must be 200 characters or fewer.';
            $search = mb_substr($search, 0, 200, 'UTF-8');
        }
    }
}

$parseDateFilter = static function (string $key, array $source, array &$errors): string {
    if (!array_key_exists($key, $source)) {
        return '';
    }
    $value = $source[$key];
    if ($value === '') {
        return '';
    }
    if (
        !is_string($value)
        || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) !== 1
        || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
    ) {
        $errors[] = 'Enter a valid release date.';
        return '';
    }

    return $value;
};
$dateFrom = $parseDateFilter('date_from', $filterSource, $errors);
$dateTo = $parseDateFilter('date_to', $filterSource, $errors);
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $errors[] = 'The start date must not be after the end date.';
}

if (array_key_exists('page', $filterSource)) {
    if (
        !is_string($filterSource['page'])
        || strlen($filterSource['page']) > 9
        || preg_match('/^[1-9][0-9]*$/', $filterSource['page']) !== 1
    ) {
        $errors[] = 'Select a valid results page.';
    } else {
        $page = (int) $filterSource['page'];
    }
}

if (array_key_exists('view', $filterSource)) {
    try {
        $viewId = StaffOrderHistoryManagement::validateOrderId($filterSource['view']);
    } catch (StaffOrderHistoryManagementException $exception) {
        http_response_code(400);
        $errors[] = $exception->getMessage();
    }
}

$filters = [
    'search' => $search,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
$totalRows = 0;
$totalPages = 1;
$rows = [];
$servicesByOrder = [];
$dataUnavailable = false;

if ($errors === []) {
    try {
        $totalRows = StaffOrderHistoryManagement::count($filters);
        $totalPages = max(1, (int) ceil($totalRows / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $rows = StaffOrderHistoryManagement::page($filters, $perPage, ($page - 1) * $perPage);
        $servicesByOrder = StaffOrderHistoryManagement::servicesForOrders(array_column($rows, 'id'));
    } catch (PDOException | RuntimeException $exception) {
        error_log('Staff released order history could not be loaded: ' . get_class($exception));
        http_response_code(503);
        $dataUnavailable = true;
        $errors[] = 'Released order history is temporarily unavailable.';
    }
}

$detail = null;
$detailItems = [];
$paymentHistory = [];
$detailUnavailable = false;
if ($viewId !== null && !$dataUnavailable && $errors === []) {
    try {
        $detail = StaffOrderHistoryManagement::details($viewId);
        if ($detail === null) {
            http_response_code(404);
            $errors[] = 'Released order not found.';
        } else {
            $detailItems = StaffOrderHistoryManagement::items($viewId);
            $paymentHistory = StaffOrderHistoryManagement::paymentHistory($viewId);
        }
    } catch (PDOException | RuntimeException $exception) {
        error_log('Staff released order details could not be loaded: ' . get_class($exception));
        http_response_code(503);
        $detailUnavailable = true;
        $errors[] = 'Released order details are temporarily unavailable.';
    }
}

$returnParameters = [];
if ($search !== '') {
    $returnParameters['search'] = $search;
}
if ($dateFrom !== '') {
    $returnParameters['date_from'] = $dateFrom;
}
if ($dateTo !== '') {
    $returnParameters['date_to'] = $dateTo;
}
if ($page > 1) {
    $returnParameters['page'] = $page;
}
if ($viewId !== null) {
    $returnParameters['view'] = $viewId;
}

$pageUrl = static function (array $parameters): string {
    $url = '/staff/released_orders.php';
    return $parameters === []
        ? $url
        : $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

$displayCustomerName = static function (array $record): string {
    $name = trim((string) ($record['customer_name'] ?? ''));
    if ($name !== '') {
        return $name;
    }

    $username = trim((string) ($record['customer_username'] ?? ''));
    return $username !== '' ? $username : 'Customer not linked';
};
$formatDateTime = static function (?string $value): string {
    if ($value === null || $value === '') {
        return 'Not recorded';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? 'Unavailable' : date('M j, Y g:i A', $timestamp);
};
$formatMoney = static function (mixed $amount): string {
    return StaffPaymentManagement::formatMoney($amount);
};
$paymentStatusClasses = [
    'Unpaid' => 'text-bg-warning',
    'Partial' => 'text-bg-info',
    'Paid' => 'text-bg-success',
    'Refunded' => 'text-bg-secondary',
];
$firstResult = $totalRows === 0 ? 0 : (($page - 1) * $perPage) + 1;
$lastResult = min($page * $perPage, $totalRows);

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Released Orders | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root { --ink: #17283f; --muted: #748197; --page: #f3f6fa; }
        body { background: var(--page); color: var(--ink); font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
        .topbar, .surface { background: #fff; border: 1px solid #e6ebf1; border-radius: 1rem; box-shadow: 0 8px 26px rgba(23, 40, 63, .045); }
        .brand-mark { width: 42px; height: 42px; display: grid; place-items: center; border-radius: 14px; background: #d7eff2; color: #12616c; font-weight: 800; }
        .detail-label { color: var(--muted); font-size: .86rem; }
        .table > :not(caption) > * > * { vertical-align: middle; }
        @media (max-width: 575.98px) { .page-title { font-size: 1.45rem; } .topbar { border-radius: .75rem; } }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('released_orders'); ?>
<main class="container-fluid px-3 px-lg-4 py-3 py-lg-4">
    <header class="topbar d-flex flex-wrap justify-content-between align-items-center gap-3 p-3 p-lg-4 mb-4">
        <div class="d-flex align-items-center gap-3">
            <div class="brand-mark" aria-hidden="true">HL</div>
            <div>
                <div class="fw-semibold">Hinlo Laundry Hub</div>
                <div class="small text-secondary">Staff workspace</div>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="small text-secondary me-1">Staff: <?= e($user['username']) ?></span>
            <a class="btn btn-outline-secondary btn-sm" href="/staff/dashboard.php">
                <i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>Staff Dashboard
            </a>
            <form method="post" action="/authentication/logout.php" class="m-0">
                <?= csrfField() ?>
                <button class="btn btn-outline-danger btn-sm" type="submit">
                    <i class="bi bi-box-arrow-right me-1" aria-hidden="true"></i>Log out
                </button>
            </form>
        </div>
    </header>

    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <p class="text-uppercase small fw-semibold text-secondary mb-1">Order history</p>
            <h1 class="page-title h2 mb-1">Released Orders</h1>
            <p class="text-secondary mb-0">Read-only history of completed customer bookings and Walk-in orders.</p>
        </div>
        <a class="btn btn-outline-primary" href="/staff/dashboard.php">
            <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to Staff Dashboard
        </a>
    </div>

    <?php foreach (array_unique($errors) as $error): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php endforeach; ?>

    <?php if ($viewId !== null): ?>
        <section class="surface p-3 p-lg-4 mb-4" aria-labelledby="released-order-detail-heading">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <p class="text-uppercase small fw-semibold text-secondary mb-1">Read-only order details</p>
                    <h2 class="h4 mb-0" id="released-order-detail-heading">
                        <?= $detail !== null ? e($detail['order_number']) : 'Order unavailable' ?>
                    </h2>
                </div>
                <?php
                $detailReturnParameters = $returnParameters;
                unset($detailReturnParameters['view']);
                ?>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e($pageUrl($detailReturnParameters)) ?>">
                    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to released orders
                </a>
            </div>

            <?php if ($detailUnavailable): ?>
                <p class="text-secondary mb-0">Order details could not be loaded.</p>
            <?php elseif ($detail !== null): ?>
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order number</div>
                        <div class="fw-semibold"><?= e($detail['order_number']) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order source</div>
                        <span class="badge <?= $detail['booking_id'] !== null ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                            <?= $detail['booking_id'] !== null ? 'Customer Booking' : 'Walk-in' ?>
                        </span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Booking reference</div>
                        <div><?= $detail['booking_id'] === null ? '—' : e($detail['booking_number'] ?? 'Unavailable') ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Customer</div>
                        <div class="fw-semibold"><?= e($displayCustomerName($detail)) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Status</div>
                        <span class="badge text-bg-success"><?= e($detail['order_status']) ?></span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Total amount</div>
                        <div class="fw-semibold"><?= e($formatMoney($detail['total_amount'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Payment status</div>
                        <span class="badge <?= e($paymentStatusClasses[$detail['payment_status']] ?? 'text-bg-secondary') ?>">
                            <?= e($detail['payment_status']) ?>
                        </span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Released at</div>
                        <div><?= e($formatDateTime($detail['completed_at'])) ?></div>
                    </div>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Services</h3>
                    <?php if ($detailItems === []): ?>
                        <p class="text-secondary mb-0">No service items are recorded for this order.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Service</th>
                                        <th scope="col">Category</th>
                                        <th scope="col">Fragrance</th>
                                        <th scope="col" class="text-end">Quantity</th>
                                        <th scope="col" class="text-end">Weight</th>
                                        <th scope="col" class="text-end">Unit price</th>
                                        <th scope="col" class="text-end">Line total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($detailItems as $item): ?>
                                        <tr>
                                            <td><?= e($item['service_name']) ?></td>
                                            <td><?= e($item['category_name'] ?? '—') ?></td>
                                            <td><?= e($item['fragrance_name'] ?? 'No Fragrance') ?></td>
                                            <td class="text-end"><?= e($item['quantity']) ?></td>
                                            <td class="text-end"><?= $item['weight'] === null ? '—' : e($item['weight']) ?></td>
                                            <td class="text-end"><?= e($formatMoney($item['unit_price'])) ?></td>
                                            <td class="text-end"><?= e($formatMoney($item['line_total'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div>
                    <h3 class="h6">Payment history</h3>
                    <?php if ($paymentHistory === []): ?>
                        <p class="text-secondary mb-0">No payments are recorded for this order.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Payment number</th>
                                        <th scope="col" class="text-end">Amount</th>
                                        <th scope="col">Method</th>
                                        <th scope="col">Paid at</th>
                                        <th scope="col">Recorded by</th>
                                        <th scope="col">Reference / notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($paymentHistory as $payment): ?>
                                        <?php
                                        $paymentMeta = array_filter(
                                            [
                                                trim((string) ($payment['reference_number'] ?? '')),
                                                trim((string) ($payment['notes'] ?? '')),
                                            ],
                                            static fn (string $value): bool => $value !== ''
                                        );
                                        ?>
                                        <tr>
                                            <td class="text-break"><?= e($payment['payment_number']) ?></td>
                                            <td class="text-end"><?= e($formatMoney($payment['amount'])) ?></td>
                                            <td><?= e($payment['payment_method']) ?></td>
                                            <td><?= e($formatDateTime($payment['paid_at'])) ?></td>
                                            <td><?= e($payment['recorded_by'] ?? 'Staff account unavailable') ?></td>
                                            <td class="text-break"><?= $paymentMeta === [] ? '—' : e(implode(' · ', $paymentMeta)) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="surface p-3 p-lg-4" aria-labelledby="released-orders-heading">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div>
                <h2 class="h4 mb-1" id="released-orders-heading">Released order history</h2>
                <p class="text-secondary small mb-0">Only orders with Released status are shown. This page does not allow changes.</p>
            </div>
            <form method="get" action="/staff/released_orders.php" class="row g-2">
                <div class="col-sm">
                    <label class="visually-hidden" for="released-search">Search orders, booking references, or customers</label>
                    <input
                        class="form-control"
                        id="released-search"
                        name="search"
                        type="search"
                        maxlength="200"
                        placeholder="Order, booking, or customer"
                        value="<?= e($search) ?>"
                    >
                </div>
                <div class="col-sm-auto">
                    <label class="visually-hidden" for="released-date-from">Released from</label>
                    <input class="form-control" id="released-date-from" name="date_from" type="date" aria-label="Released from" value="<?= e($dateFrom) ?>">
                </div>
                <div class="col-sm-auto">
                    <label class="visually-hidden" for="released-date-to">Released through</label>
                    <input class="form-control" id="released-date-to" name="date_to" type="date" aria-label="Released through" value="<?= e($dateTo) ?>">
                </div>
                <div class="col-sm-auto">
                    <button class="btn btn-primary w-100" type="submit">
                        <i class="bi bi-search me-1" aria-hidden="true"></i>Search
                    </button>
                </div>
            </form>
        </div>

        <?php if ($dataUnavailable): ?>
            <div class="alert alert-warning mb-0">Released order history cannot be displayed until the database is available.</div>
        <?php elseif ($rows === []): ?>
            <div class="text-center py-5">
                <div class="fs-2 text-secondary mb-2" aria-hidden="true"><i class="bi bi-clock-history"></i></div>
                <h3 class="h5">No released orders found</h3>
                <p class="text-secondary mb-0">
                    <?= $search !== '' || $dateFrom !== '' || $dateTo !== ''
                        ? 'No released orders match these search and date filters.'
                        : 'There are no released orders to display.' ?>
                </p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Order Number</th>
                            <th scope="col">Order Source / Booking Reference</th>
                            <th scope="col">Customer Name</th>
                            <th scope="col">Services</th>
                            <th scope="col" class="text-end">Total Amount</th>
                            <th scope="col">Payment Status</th>
                            <th scope="col">Release Date and Time</th>
                            <th scope="col" class="text-end">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $order): ?>
                            <?php
                            $detailParameters = $returnParameters;
                            $detailParameters['view'] = (string) $order['id'];
                            $detailLink = $pageUrl($detailParameters);
                            $orderServices = $servicesByOrder[(string) $order['id']] ?? [];
                            $paymentStatusClass = $paymentStatusClasses[$order['payment_status']] ?? 'text-bg-secondary';
                            ?>
                            <tr>
                                <td class="fw-semibold"><?= e($order['order_number']) ?></td>
                                <td>
                                    <span class="badge <?= $order['booking_id'] !== null ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                                        <?= $order['booking_id'] !== null ? 'Customer Booking' : 'Walk-in' ?>
                                    </span>
                                    <?php if ($order['booking_id'] !== null): ?>
                                        <div class="small text-secondary"><?= e($order['booking_number'] ?? 'Booking reference unavailable') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($displayCustomerName($order)) ?></td>
                                <td><?= $orderServices === [] ? 'Not recorded' : e(implode(', ', $orderServices)) ?></td>
                                <td class="text-end"><?= e($formatMoney($order['total_amount'])) ?></td>
                                <td><span class="badge <?= e($paymentStatusClass) ?>"><?= e($order['payment_status']) ?></span></td>
                                <td><?= e($formatDateTime($order['completed_at'])) ?></td>
                                <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= e($detailLink) ?>">View details</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" aria-label="Released orders pagination">
                <span class="small text-secondary">
                    Showing <?= e(number_format($firstResult)) ?>–<?= e(number_format($lastResult)) ?> of <?= e(number_format($totalRows)) ?>
                </span>
                <ul class="pagination pagination-sm mb-0">
                    <?php
                    $previousParameters = $returnParameters;
                    unset($previousParameters['view']);
                    $previousParameters['page'] = max(1, $page - 1);
                    $nextParameters = $returnParameters;
                    unset($nextParameters['view']);
                    $nextParameters['page'] = min($totalPages, $page + 1);
                    ?>
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= $page > 1 ? e($pageUrl($previousParameters)) : '#' ?>" <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Previous</a>
                    </li>
                    <li class="page-item disabled"><span class="page-link">Page <?= e(number_format($page)) ?> of <?= e(number_format($totalPages)) ?></span></li>
                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= $page < $totalPages ? e($pageUrl($nextParameters)) : '#' ?>" <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Next</a>
                    </li>
                </ul>
            </nav>
        <?php endif; ?>
    </section>
</main>
<?php StaffLayout::end(); ?>
</body>
</html>
