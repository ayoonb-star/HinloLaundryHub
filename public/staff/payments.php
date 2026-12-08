<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/StaffLayout.php';
require_once HINLO_APP_ROOT . '/app/core/StaffPaymentManagement.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Staff']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$errors = [];
$search = '';
$statusFilter = '';
$sourceFilter = 'all';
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

if (array_key_exists('status', $filterSource)) {
    if (!is_string($filterSource['status'])) {
        $errors[] = 'Select a valid payment status.';
    } elseif ($filterSource['status'] !== '') {
        if (in_array($filterSource['status'], StaffPaymentManagement::PAYMENT_STATUSES, true)) {
            $statusFilter = $filterSource['status'];
        } else {
            $errors[] = 'Select a valid payment status.';
        }
    }
}

if (array_key_exists('source', $filterSource)) {
    if (!is_string($filterSource['source']) || !in_array($filterSource['source'], ['all', 'booking', 'walkin'], true)) {
        $errors[] = 'Select a valid order source.';
    } else {
        $sourceFilter = $filterSource['source'];
    }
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
        $viewId = StaffPaymentManagement::validateOrderId($filterSource['view']);
    } catch (StaffPaymentManagementException $exception) {
        http_response_code(400);
        $errors[] = $exception->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfInput = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfInput) || !verifyCsrfToken($csrfInput)) {
        http_response_code(400);
        $errors[] = 'Your request could not be verified. Reload the page and try again.';
    } elseif ($errors === []) {
        try {
            if (($_POST['action'] ?? null) !== 'record_payment') {
                throw new StaffPaymentManagementException('Select a valid payment action.');
            }
            if (($_POST['confirm_payment'] ?? null) !== 'yes') {
                throw new StaffPaymentManagementException('Confirm that the payment was received before submitting.');
            }

            $postedOrderId = StaffPaymentManagement::validateOrderId($_POST['order_id'] ?? null);
            if ($viewId === null || !hash_equals($viewId, $postedOrderId)) {
                throw new StaffPaymentManagementException('The order selection changed. Reload the order and try again.');
            }

            $submissionToken = $_POST['submission_token'] ?? null;
            $storedTokens = $_SESSION['staff_payment_form_tokens'] ?? [];
            $storedToken = is_array($storedTokens) ? ($storedTokens[$postedOrderId] ?? null) : null;
            if (
                !is_string($submissionToken)
                || !is_string($storedToken)
                || !hash_equals($storedToken, $submissionToken)
            ) {
                throw new StaffPaymentConflictException(
                    'This payment form has already been used or expired. Reload the order details.'
                );
            }
            unset($_SESSION['staff_payment_form_tokens'][$postedOrderId]);

            $result = StaffPaymentManagement::recordPayment(
                $postedOrderId,
                $user['id'],
                $_POST['amount'] ?? null,
                $_POST['payment_method'] ?? null,
                $_POST['reference_number'] ?? null,
                $_POST['notes'] ?? null,
                $submissionToken
            );
            $_SESSION['staff_payments_flash'] =
                'Payment ' . $result['payment_number'] . ' of ' . $result['amount']
                . ' was recorded. The order is now ' . $result['payment_status'] . '.';

            $returnParameters = [];
            if ($search !== '') {
                $returnParameters['search'] = $search;
            }
            if ($statusFilter !== '') {
                $returnParameters['status'] = $statusFilter;
            }
            if ($sourceFilter !== 'all') {
                $returnParameters['source'] = $sourceFilter;
            }
            if ($page > 1) {
                $returnParameters['page'] = $page;
            }
            $returnParameters['view'] = $postedOrderId;
            $returnUrl = '/staff/payments.php?' . http_build_query(
                $returnParameters,
                '',
                '&',
                PHP_QUERY_RFC3986
            );
            header('Location: ' . $returnUrl, true, 303);
            exit;
        } catch (StaffPaymentConflictException $exception) {
            http_response_code(409);
            $errors[] = $exception->getMessage();
        } catch (StaffPaymentManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Staff payment recording failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'The payment could not be recorded. No payment was saved; try again later.';
        } catch (RuntimeException $exception) {
            error_log('Staff payment recording failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'The payment could not be recorded. No payment was saved; try again later.';
        }
    }
}

$successMessage = '';
if (isset($_SESSION['staff_payments_flash']) && is_string($_SESSION['staff_payments_flash'])) {
    $successMessage = $_SESSION['staff_payments_flash'];
    unset($_SESSION['staff_payments_flash']);
}

$filters = [
    'search' => $search,
    'status' => $statusFilter,
    'source' => $sourceFilter,
];
$summary = [
    'payment_count' => 0,
    'amount_recorded' => '0.00',
    'unpaid_orders' => 0,
    'partial_orders' => 0,
    'paid_orders' => 0,
    'refunded_orders' => 0,
];
$totalRows = 0;
$totalPages = 1;
$rows = [];
$dataUnavailable = false;

try {
    $summary = StaffPaymentManagement::summary();
    $totalRows = StaffPaymentManagement::count($filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $rows = StaffPaymentManagement::page($filters, $perPage, ($page - 1) * $perPage);
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff payment list could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $dataUnavailable = true;
    $errors[] = 'Payment records are temporarily unavailable.';
}

$detail = null;
$detailItems = [];
$paymentHistory = [];
$detailUnavailable = false;
if ($viewId !== null && !$dataUnavailable) {
    try {
        $detail = StaffPaymentManagement::details($viewId);
        if ($detail === null) {
            http_response_code(404);
            $errors[] = 'Order not found.';
        } else {
            $detailItems = StaffPaymentManagement::items($viewId);
            $paymentHistory = StaffPaymentManagement::history($viewId);
        }
    } catch (PDOException | RuntimeException $exception) {
        error_log('Staff payment details could not be loaded: ' . get_class($exception));
        http_response_code(503);
        $detailUnavailable = true;
        $errors[] = 'Order payment details are temporarily unavailable.';
    }
}

$returnParameters = [];
if ($search !== '') {
    $returnParameters['search'] = $search;
}
if ($statusFilter !== '') {
    $returnParameters['status'] = $statusFilter;
}
if ($sourceFilter !== 'all') {
    $returnParameters['source'] = $sourceFilter;
}
if ($page > 1) {
    $returnParameters['page'] = $page;
}
if ($viewId !== null) {
    $returnParameters['view'] = $viewId;
}

$pageUrl = static function (array $parameters): string {
    $url = '/staff/payments.php';
    return $parameters === []
        ? $url
        : $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

$dashboardUrl = '/staff/dashboard.php';
$paymentStatusClasses = [
    'Unpaid' => 'text-bg-warning',
    'Partial' => 'text-bg-info',
    'Paid' => 'text-bg-success',
    'Refunded' => 'text-bg-secondary',
];
$orderStatusClasses = [
    'Received' => 'text-bg-warning',
    'Washing' => 'text-bg-primary',
    'Drying' => 'text-bg-info',
    'Folding' => 'text-bg-secondary',
    'Dry Cleaning' => 'text-bg-primary',
    'Comforter Cleaning' => 'text-bg-info',
    'Ready for Pick-Up' => 'text-bg-success',
    'Released' => 'text-bg-success',
    'Cancelled' => 'text-bg-secondary',
];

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
        return 'No payment recorded';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? 'Unavailable' : date('M j, Y g:i A', $timestamp);
};

$formatMoney = static function (mixed $amount): string {
    return StaffPaymentManagement::formatMoney($amount);
};

$firstResult = $totalRows === 0 ? 0 : (($page - 1) * $perPage) + 1;
$lastResult = min($page * $perPage, $totalRows);
$paymentFormAction = '';
$submissionToken = null;
$canRecordPayment = false;
if ($detail !== null) {
    try {
        $canRecordPayment = StaffPaymentManagement::canRecordPayment($detail);
        if ($canRecordPayment) {
            if (!isset($_SESSION['staff_payment_form_tokens']) || !is_array($_SESSION['staff_payment_form_tokens'])) {
                $_SESSION['staff_payment_form_tokens'] = [];
            }
            $submissionToken = $_SESSION['staff_payment_form_tokens'][$viewId] ?? null;
            if (!is_string($submissionToken) || preg_match('/^[a-f0-9]{64}$/', $submissionToken) !== 1) {
                $submissionToken = bin2hex(random_bytes(32));
                $_SESSION['staff_payment_form_tokens'][$viewId] = $submissionToken;
            }
            $formParameters = $returnParameters;
            $formParameters['view'] = $viewId;
            $paymentFormAction = $pageUrl($formParameters);
        }
    } catch (RuntimeException $exception) {
        error_log('Staff payment form could not be prepared: ' . get_class($exception));
        $detailUnavailable = true;
        $errors[] = 'The payment form is temporarily unavailable.';
    }
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payments Management | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root {
            --ink: #17283f;
            --muted: #748197;
            --page: #f3f6fa;
        }
        body {
            background: var(--page);
            color: var(--ink);
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        .topbar, .surface {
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
        .metric-card {
            height: 100%;
            border: 1px solid #e6ebf1;
            border-radius: 1rem;
            background: #fff;
        }
        .metric-label, .detail-label { color: var(--muted); font-size: .86rem; }
        .metric-value { font-size: 1.65rem; font-weight: 750; line-height: 1.2; }
        .table > :not(caption) > * > * { vertical-align: middle; }
        @media (max-width: 575.98px) {
            .page-title { font-size: 1.45rem; }
            .topbar { border-radius: .75rem; }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('payments'); ?>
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
            <a class="btn btn-outline-secondary btn-sm" href="<?= e($dashboardUrl) ?>">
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
            <p class="text-uppercase small fw-semibold text-secondary mb-1">Operations</p>
            <h1 class="page-title h2 mb-1">Payments Management</h1>
            <p class="text-secondary mb-0">Review order balances and record payments received at the shop.</p>
        </div>
        <a class="btn btn-outline-primary" href="<?= e($dashboardUrl) ?>">
            <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to Staff Dashboard
        </a>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($successMessage) ?></div>
    <?php endif; ?>

    <?php foreach (array_unique($errors) as $error): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php endforeach; ?>

    <section class="row g-3 mb-4" aria-label="Payment summary">
        <?php
        $metrics = [
            ['Payment records', $summary['payment_count'], 'bi-receipt', 'primary'],
            ['Amount recorded', $formatMoney($summary['amount_recorded']), 'bi-cash-stack', 'success'],
            ['Unpaid orders', $summary['unpaid_orders'], 'bi-hourglass-split', 'warning'],
            ['Partial orders', $summary['partial_orders'], 'bi-pie-chart', 'info'],
            ['Paid orders', $summary['paid_orders'], 'bi-check-circle', 'success'],
            ['Refunded orders', $summary['refunded_orders'], 'bi-arrow-counterclockwise', 'secondary'],
        ];
        foreach ($metrics as [$label, $value, $icon, $color]):
        ?>
            <div class="col-6 col-xl">
                <article class="metric-card p-3 p-lg-4">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label mb-2"><?= e($label) ?></div>
                            <div class="metric-value"><?= is_int($value) ? e(number_format($value)) : e($value) ?></div>
                        </div>
                        <span class="text-<?= e($color) ?> fs-4" aria-hidden="true"><i class="bi <?= e($icon) ?>"></i></span>
                    </div>
                </article>
            </div>
        <?php endforeach; ?>
    </section>

    <?php if ($viewId !== null): ?>
        <section class="surface p-3 p-lg-4 mb-4" aria-labelledby="payment-details-heading">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <p class="text-uppercase small fw-semibold text-secondary mb-1">Order payment details</p>
                    <h2 class="h4 mb-0" id="payment-details-heading">
                        <?= $detail !== null ? e($detail['order_number']) : 'Order unavailable' ?>
                    </h2>
                </div>
                <?php
                $detailReturnParameters = $returnParameters;
                unset($detailReturnParameters['view']);
                ?>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e($pageUrl($detailReturnParameters)) ?>">
                    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to results
                </a>
            </div>

            <?php if ($detailUnavailable): ?>
                <p class="text-secondary mb-0">Order payment details could not be loaded.</p>
            <?php elseif ($detail !== null): ?>
                <?php
                $detailStatusClass = $paymentStatusClasses[$detail['payment_status']] ?? 'text-bg-secondary';
                $orderStatusClass = $orderStatusClasses[$detail['order_status']] ?? 'text-bg-secondary';
                ?>
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order reference</div>
                        <div class="fw-semibold"><?= e($detail['order_number']) ?></div>
                        <small class="text-secondary">ID <?= e($detail['id']) ?></small>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Customer</div>
                        <div class="fw-semibold"><?= e($displayCustomerName($detail)) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order source</div>
                        <span class="badge <?= $detail['booking_id'] !== null ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                            <?= $detail['booking_id'] !== null ? 'Customer Booking' : 'Walk-in' ?>
                        </span>
                        <div class="small text-secondary">
                            <?= $detail['booking_id'] !== null
                                ? e($detail['booking_number'] ?? 'Booking reference unavailable')
                                : e($detail['customer_name'] ?? 'Customer name unavailable') ?>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order status</div>
                        <span class="badge <?= e($orderStatusClass) ?>"><?= e($detail['order_status']) ?></span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Payment status</div>
                        <span class="badge <?= e($detailStatusClass) ?>"><?= e($detail['payment_status']) ?></span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order total</div>
                        <div class="fw-semibold"><?= e($formatMoney($detail['total_amount'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Amount paid</div>
                        <div class="fw-semibold"><?= e($formatMoney($detail['amount_paid'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Remaining balance</div>
                        <div class="fw-semibold"><?= e($formatMoney($detail['remaining_balance'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order date</div>
                        <div><?= e($formatDateTime($detail['created_at'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Customer's requested pick-up</div>
                        <div><?= $detail['preferred_pickup_date'] === null ? 'Not recorded' : e($detail['preferred_pickup_date']) ?></div>
                        <small class="text-secondary"><?= e(PickupSchedule::formatWindow($detail['preferred_pickup_start_time'] ?? null, $detail['preferred_pickup_end_time'] ?? null)) ?> · Subject to Staff confirmation</small>
                    </div>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Laundry items</h3>
                    <?php if ($detailItems === []): ?>
                        <p class="text-secondary mb-0">No order items are recorded.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Service</th>
                                        <th scope="col">Fragrance</th>
                                        <th scope="col" class="text-end">Quantity</th>
                                        <th scope="col" class="text-end">Weight</th>
                                        <th scope="col" class="text-end">Line total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($detailItems as $item): ?>
                                        <tr>
                                            <td><?= e($item['service_name']) ?></td>
                                            <td><?= e($item['fragrance_name'] ?? 'No Fragrance') ?></td>
                                            <td class="text-end"><?= $item['quantity'] === null ? '—' : e($item['quantity']) ?></td>
                                            <td class="text-end"><?= $item['weight'] === null ? '—' : e($item['weight']) ?></td>
                                            <td class="text-end"><?= e($formatMoney($item['line_total'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Payment history</h3>
                    <?php if ($paymentHistory === []): ?>
                        <p class="text-secondary mb-0">No payment records are recorded for this order.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Payment reference</th>
                                        <th scope="col" class="text-end">Amount</th>
                                        <th scope="col">Method</th>
                                        <th scope="col">Date and time</th>
                                        <th scope="col">Recorded by</th>
                                        <th scope="col">Reference / notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($paymentHistory as $payment): ?>
                                        <?php
                                        $paymentReference = trim((string) ($payment['reference_number'] ?? ''));
                                        $paymentNotes = trim((string) ($payment['notes'] ?? ''));
                                        $paymentMeta = array_filter([$paymentReference, $paymentNotes], static fn (string $value): bool => $value !== '');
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

                <?php if ($canRecordPayment && !$detailUnavailable): ?>
                    <div class="border-top pt-4">
                        <h3 class="h5 mb-1">Record manual payment</h3>
                        <p class="text-secondary small mb-3">
                            Enter the amount received. The server will recheck the balance before saving.
                        </p>
                        <form method="post" action="<?= e($paymentFormAction) ?>" class="row g-3">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="record_payment">
                            <input type="hidden" name="order_id" value="<?= e($viewId) ?>">
                            <input type="hidden" name="submission_token" value="<?= e($submissionToken) ?>">
                            <div class="col-md-4">
                                <label class="form-label" for="payment-amount">Amount received</label>
                                <div class="input-group">
                                    <span class="input-group-text">₱</span>
                                    <input
                                        class="form-control"
                                        id="payment-amount"
                                        name="amount"
                                        type="number"
                                        min="0.01"
                                        max="<?= e($detail['remaining_balance']) ?>"
                                        step="0.01"
                                        inputmode="decimal"
                                        required
                                        autocomplete="off"
                                    >
                                </div>
                                <div class="form-text">Maximum <?= e($formatMoney($detail['remaining_balance'])) ?> remaining.</div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="payment-method">Payment method</label>
                                <select class="form-select" id="payment-method" name="payment_method" required>
                                    <option value="">Select a method</option>
                                    <?php foreach (StaffPaymentManagement::PAYMENT_METHODS as $method): ?>
                                        <option value="<?= e($method) ?>"><?= e($method) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="reference-number">Reference number <span class="text-secondary">(optional)</span></label>
                                <input class="form-control" id="reference-number" name="reference_number" type="text" maxlength="100" autocomplete="off">
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="payment-notes">Notes <span class="text-secondary">(optional)</span></label>
                                <textarea class="form-control" id="payment-notes" name="notes" rows="2" maxlength="255"></textarea>
                            </div>
                            <div class="col-12">
                                <div class="form-check">
                                    <input class="form-check-input" id="confirm-payment" name="confirm_payment" type="checkbox" value="yes" required>
                                    <label class="form-check-label" for="confirm-payment">I confirm this payment has been received.</label>
                                </div>
                            </div>
                            <div class="col-12">
                                <button class="btn btn-primary" type="submit">
                                    <i class="bi bi-cash-coin me-1" aria-hidden="true"></i>Record payment
                                </button>
                            </div>
                        </form>
                    </div>
                <?php elseif ($detail['order_status'] === 'Cancelled'): ?>
                    <div class="alert alert-secondary mb-0">Payments cannot be recorded for a cancelled order.</div>
                <?php elseif ($detail['payment_status'] === 'Paid' || $detail['payment_status'] === 'Refunded'): ?>
                    <div class="alert alert-secondary mb-0">This order is not eligible for another payment.</div>
                <?php else: ?>
                    <div class="alert alert-secondary mb-0">There is no remaining balance to pay.</div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="surface p-3 p-lg-4" aria-labelledby="payment-list-heading">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div>
                <h2 class="h4 mb-1" id="payment-list-heading">Orders and payments</h2>
                <p class="text-secondary small mb-0">Paid amounts are calculated from the recorded payment entries.</p>
            </div>
            <form method="get" action="/staff/payments.php" class="row g-2">
                <div class="col-sm">
                    <label class="visually-hidden" for="payment-search">Search orders or customers</label>
                    <input
                        class="form-control"
                        id="payment-search"
                        name="search"
                        type="search"
                        maxlength="200"
                        placeholder="Order reference or customer"
                        value="<?= e($search) ?>"
                    >
                </div>
                <div class="col-sm-auto">
                    <label class="visually-hidden" for="payment-status-filter">Filter by payment status</label>
                    <select class="form-select" id="payment-status-filter" name="status">
                        <option value="">All payment statuses</option>
                        <?php foreach (StaffPaymentManagement::PAYMENT_STATUSES as $paymentStatus): ?>
                            <option value="<?= e($paymentStatus) ?>" <?= $statusFilter === $paymentStatus ? 'selected' : '' ?>>
                                <?= e($paymentStatus) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-auto">
                    <label class="visually-hidden" for="payment-source-filter">Filter by order source</label>
                    <select class="form-select" id="payment-source-filter" name="source">
                        <option value="all" <?= $sourceFilter === 'all' ? 'selected' : '' ?>>All Orders</option>
                        <option value="booking" <?= $sourceFilter === 'booking' ? 'selected' : '' ?>>Customer Booking</option>
                        <option value="walkin" <?= $sourceFilter === 'walkin' ? 'selected' : '' ?>>Walk-in</option>
                    </select>
                </div>
                <div class="col-sm-auto">
                    <button class="btn btn-primary w-100" type="submit">
                        <i class="bi bi-search me-1" aria-hidden="true"></i>Search
                    </button>
                </div>
            </form>
        </div>

        <?php if ($dataUnavailable): ?>
            <div class="alert alert-warning mb-0">Payment and order records cannot be displayed until the database is available.</div>
        <?php elseif ($rows === []): ?>
            <div class="text-center py-5">
                <div class="fs-2 text-secondary mb-2" aria-hidden="true"><i class="bi bi-credit-card"></i></div>
                <h3 class="h5">No orders found</h3>
                <p class="text-secondary mb-0">
                    <?= $search !== '' || $statusFilter !== '' || $sourceFilter !== 'all'
                        ? 'No orders match the selected search and payment-status filter.'
                        : 'There are currently no orders or payment records.' ?>
                </p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Order</th>
                            <th scope="col">Source</th>
                            <th scope="col">Customer</th>
                            <th scope="col" class="text-end">Order total</th>
                            <th scope="col" class="text-end">Amount paid</th>
                            <th scope="col" class="text-end">Remaining</th>
                            <th scope="col">Payment status</th>
                            <th scope="col">Latest payment</th>
                            <th scope="col">Method / staff</th>
                            <th scope="col" class="text-end">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $order): ?>
                            <?php
                            $rowStatusClass = $paymentStatusClasses[$order['payment_status']] ?? 'text-bg-secondary';
                            $detailParameters = $returnParameters;
                            $detailParameters['view'] = (string) $order['id'];
                            $detailLink = $pageUrl($detailParameters);
                            ?>
                            <tr>
                                <td>
                                    <a class="fw-semibold text-decoration-none" href="<?= e($detailLink) ?>"><?= e($order['order_number']) ?></a>
                                    <div class="small text-secondary">ID <?= e($order['id']) ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $order['booking_id'] !== null ? 'text-bg-primary' : 'text-bg-secondary' ?>">
                                        <?= $order['booking_id'] !== null ? 'Customer Booking' : 'Walk-in' ?>
                                    </span>
                                    <?php if ($order['booking_id'] !== null): ?>
                                        <div class="small text-secondary"><?= e($order['booking_number'] ?? 'Booking reference unavailable') ?></div>
                                    <?php else: ?>
                                        <div class="small text-secondary"><?= e($order['customer_name'] ?? 'Customer name unavailable') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($displayCustomerName($order)) ?></td>
                                <td class="text-end"><?= e($formatMoney($order['total_amount'])) ?></td>
                                <td class="text-end"><?= e($formatMoney($order['amount_paid'])) ?></td>
                                <td class="text-end"><?= e($formatMoney($order['remaining_balance'])) ?></td>
                                <td><span class="badge <?= e($rowStatusClass) ?>"><?= e($order['payment_status']) ?></span></td>
                                <td><?= e($formatDateTime($order['latest_paid_at'])) ?></td>
                                <td>
                                    <?php if ($order['latest_payment_method'] === null): ?>
                                        <span class="text-secondary">—</span>
                                    <?php else: ?>
                                        <div><?= e($order['latest_payment_method']) ?></div>
                                        <small class="text-secondary"><?= e($order['latest_recorded_by'] ?? 'Staff account unavailable') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e($detailLink) ?>">View details</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" aria-label="Payment list pagination">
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
