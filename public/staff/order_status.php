<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/StaffLayout.php';
require_once HINLO_APP_ROOT . '/app/core/StaffLaundryQueue.php';
require_once HINLO_APP_ROOT . '/app/core/StaffOrderStatusManagement.php';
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
        $errors[] = 'Select a valid queue status.';
    } elseif ($filterSource['status'] !== '') {
        if (in_array($filterSource['status'], StaffLaundryQueue::QUEUE_STATUSES, true)) {
            $statusFilter = $filterSource['status'];
        } else {
            $errors[] = 'Select a valid queue status.';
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
        $viewId = StaffLaundryQueue::validateOrderId($filterSource['view']);
    } catch (StaffLaundryQueueException $exception) {
        http_response_code(400);
        $errors[] = $exception->getMessage();
    }
}

$oldRemarks = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (is_string($_POST['remarks'] ?? null)) {
        $oldRemarks = mb_substr(trim($_POST['remarks']), 0, 255, 'UTF-8');
    }

    $csrfInput = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfInput) || !verifyCsrfToken($csrfInput)) {
        http_response_code(400);
        $errors[] = 'Your request could not be verified. Reload the page and try again.';
    } elseif ($errors === []) {
        try {
            if (($_POST['action'] ?? null) !== 'transition') {
                throw new StaffOrderStatusManagementException('Select a valid order status action.');
            }
            if (($_POST['confirm_status'] ?? null) !== 'yes') {
                throw new StaffOrderStatusManagementException('Confirm the order status update before submitting.');
            }

            $postedOrderId = StaffLaundryQueue::validateOrderId($_POST['order_id'] ?? null);
            if ($viewId === null || !hash_equals($viewId, $postedOrderId)) {
                throw new StaffOrderStatusManagementException('The order selection changed. Reload the order and try again.');
            }

            $result = StaffOrderStatusManagement::transition(
                $postedOrderId,
                $user['id'],
                $_POST['new_status'] ?? null,
                $_POST['remarks'] ?? null
            );
            $_SESSION['staff_order_status_flash'] =
                'Order status changed from ' . $result['previous_status'] . ' to ' . $result['new_status'] . '.';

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
            $returnParameters['status'] = $result['new_status'];
            $returnParameters['view'] = $postedOrderId;
            $returnUrl = '/staff/order_status.php?' . http_build_query(
                $returnParameters,
                '',
                '&',
                PHP_QUERY_RFC3986
            );
            header('Location: ' . $returnUrl, true, 303);
            exit;
        } catch (StaffOrderStatusConflictException $exception) {
            http_response_code(409);
            $errors[] = $exception->getMessage();
        } catch (StaffOrderStatusManagementException | StaffLaundryQueueException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Staff order status update failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'The order status could not be updated. No status change was saved; please try again later.';
        } catch (RuntimeException $exception) {
            error_log('Staff order status update failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'The order status could not be updated. No status change was saved; please try again later.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$successMessage = '';
if (isset($_SESSION['staff_order_status_flash']) && is_string($_SESSION['staff_order_status_flash'])) {
    $successMessage = $_SESSION['staff_order_status_flash'];
    unset($_SESSION['staff_order_status_flash']);
}

$filters = [
    'search' => $search,
    'status' => $statusFilter,
    'source' => $sourceFilter,
];
$summary = ['total' => 0, 'waiting' => 0, 'processing' => 0, 'ready' => 0];
$totalRows = 0;
$totalPages = 1;
$rows = [];
$listItems = [];
$dataUnavailable = false;

try {
    $summary = StaffLaundryQueue::summary();
    $totalRows = StaffLaundryQueue::count($filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $rows = StaffLaundryQueue::page($filters, $perPage, ($page - 1) * $perPage);
    $listItems = StaffLaundryQueue::itemsForOrders(array_column($rows, 'id'));
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff order-status list could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $dataUnavailable = true;
    $errors[] = 'Order data is temporarily unavailable.';
}

$detail = null;
$detailItems = [];
$statusHistory = [];
$detailUnavailable = false;
if ($viewId !== null && !$dataUnavailable) {
    try {
        $detail = StaffLaundryQueue::details($viewId);
        if ($detail === null) {
            http_response_code(404);
            $errors[] = 'Order not found in the processing queue.';
        } else {
            $detailItems = StaffLaundryQueue::items($viewId);
            $statusHistory = StaffLaundryQueue::statusHistory($viewId);
        }
    } catch (PDOException | RuntimeException $exception) {
        error_log('Staff order-status details could not be loaded: ' . get_class($exception));
        http_response_code(503);
        $detailUnavailable = true;
        $errors[] = 'Order details are temporarily unavailable.';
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
    $url = '/staff/order_status.php';
    return $parameters === []
        ? $url
        : $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

$dashboardUrl = '/staff/dashboard.php';
$statusClasses = [
    'Received' => 'text-bg-warning',
    'Washing' => 'text-bg-primary',
    'Drying' => 'text-bg-info',
    'Folding' => 'text-bg-secondary',
    'Dry Cleaning' => 'text-bg-primary',
    'Comforter Cleaning' => 'text-bg-info',
    'Ready for Pick-Up' => 'text-bg-success',
];
$paymentStatusClasses = [
    'Unpaid' => 'text-bg-warning',
    'Partial' => 'text-bg-info',
    'Paid' => 'text-bg-success',
    'Refunded' => 'text-bg-secondary',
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
        return 'Unavailable';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? 'Unavailable' : date('M j, Y g:i A', $timestamp);
};

$formatMeasure = static function (array $item): string {
    $measurements = [];
    if ($item['weight'] !== null) {
        $measurements[] = (string) $item['weight'] . ' kg';
    }
    if ($item['quantity'] !== null) {
        $measurements[] = (string) $item['quantity'] . ' item' . ((int) $item['quantity'] === 1 ? '' : 's');
    }

    return $measurements === [] ? 'Measurement unavailable' : implode(' · ', $measurements);
};

$formatMoney = static function (mixed $amount): string {
    return '₱' . number_format((float) $amount, 2);
};

$detailWorkflow = $detail === null
    ? null
    : StaffOrderStatusManagement::workflowForServiceNames(array_column($detailItems, 'service_name'));
$detailHistoryStatuses = array_column($statusHistory, 'status');
$nextStatus = $detail === null
    ? null
    : StaffOrderStatusManagement::nextStatus(
        (string) $detail['status'],
        array_column($detailItems, 'service_name'),
        $detailHistoryStatuses
    );
$detailWorkflowPosition = $detailWorkflow === null
    ? false
    : array_search((string) $detail['status'], $detailWorkflow, true);
$nextWorkflowPosition = $detailWorkflow === null || $nextStatus === null
    ? false
    : array_search($nextStatus, $detailWorkflow, true);
$workflowCorrectionNeeded = $detail !== null
    && $detailWorkflow !== null
    && $nextStatus !== null
    && (
        $detailWorkflowPosition === false
        || ($nextWorkflowPosition !== false && $nextWorkflowPosition < $detailWorkflowPosition)
    );
$activeWorkflowPosition = $workflowCorrectionNeeded
    ? $nextWorkflowPosition
    : $detailWorkflowPosition;
$detailReturnParameters = $returnParameters;
unset($detailReturnParameters['view']);
$filterUrl = '/staff/order_status.php';
$firstResult = $totalRows === 0 ? 0 : (($page - 1) * $perPage) + 1;
$lastResult = min($page * $perPage, $totalRows);

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Order Status Management | Hinlo Laundry Hub</title>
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
        .metric-label { color: var(--muted); font-size: .9rem; }
        .metric-value { font-size: 1.8rem; font-weight: 750; line-height: 1.2; }
        .detail-label { color: var(--muted); font-size: .82rem; }
        .table > :not(caption) > * > * { vertical-align: middle; }
        @media (max-width: 575.98px) {
            .page-title { font-size: 1.45rem; }
            .topbar { border-radius: .75rem; }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('order_status'); ?>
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
            <h1 class="page-title h2 mb-1">Order Status Management</h1>
            <p class="text-secondary mb-0">Move processing orders through their next valid status.</p>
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

    <section class="row g-3 mb-4" aria-label="Order status summary">
        <?php
        $metrics = [
            ['Orders in workflow', $summary['total'], 'bi-list-check', 'primary'],
            ['Received', $summary['waiting'], 'bi-hourglass-split', 'warning'],
            ['Being processed', $summary['processing'], 'bi-arrow-repeat', 'info'],
            ['Ready for Pick-Up', $summary['ready'], 'bi-bag-check', 'success'],
        ];
        foreach ($metrics as [$label, $value, $icon, $color]):
        ?>
            <div class="col-6 col-xl-3">
                <article class="metric-card p-3 p-lg-4">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label mb-2"><?= e($label) ?></div>
                            <div class="metric-value"><?= e(number_format((int) $value)) ?></div>
                        </div>
                        <span class="text-<?= e($color) ?> fs-4" aria-hidden="true"><i class="bi <?= e($icon) ?>"></i></span>
                    </div>
                </article>
            </div>
        <?php endforeach; ?>
    </section>

    <?php if ($viewId !== null): ?>
        <section class="surface p-3 p-lg-4 mb-4" aria-labelledby="order-details-heading">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <p class="text-uppercase small fw-semibold text-secondary mb-1">Order details</p>
                    <h2 class="h4 mb-0" id="order-details-heading">
                        <?= $detail !== null ? e($detail['order_number']) : 'Order unavailable' ?>
                    </h2>
                </div>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e($pageUrl($detailReturnParameters)) ?>">
                    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to results
                </a>
            </div>

            <?php if ($detailUnavailable): ?>
                <p class="text-secondary mb-0">Order details could not be loaded.</p>
            <?php elseif ($detail !== null): ?>
                <?php
                $detailStatusClass = $statusClasses[$detail['status']] ?? 'text-bg-secondary';
                $detailPaymentClass = $paymentStatusClasses[$detail['payment_status']] ?? 'text-bg-secondary';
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
                        <?php if (trim((string) ($detail['customer_phone'] ?? '')) !== ''): ?>
                            <small class="text-secondary"><?= e($detail['customer_phone']) ?></small>
                        <?php endif; ?>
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
                        <div class="detail-label">Current status</div>
                        <span class="badge <?= e($detailStatusClass) ?>"><?= e($detail['status']) ?></span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Order total</div>
                        <div class="fw-semibold"><?= e($formatMoney($detail['total_amount'])) ?></div>
                        <span class="badge <?= e($detailPaymentClass) ?>"><?= e($detail['payment_status']) ?></span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Created</div>
                        <div><?= e($formatDateTime($detail['created_at'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Received</div>
                        <div><?= e($formatDateTime($detail['received_at'])) ?></div>
                    </div>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Applicable processing stages</h3>
                    <?php if ($detailWorkflow === null): ?>
                        <div class="alert alert-warning mb-0" role="status">
                            The service-specific workflow cannot be determined from this order's service items. Status changes are disabled until its service configuration is reviewed.
                        </div>
                    <?php else: ?>
                        <?php if ($workflowCorrectionNeeded): ?>
                            <div class="alert alert-warning" role="status">
                                The current status, <?= e($detail['status']) ?>, does not satisfy all required service stages. The next required stage is <?= e($nextStatus ?? 'unavailable') ?>; complete it before the order can become ready.
                            </div>
                        <?php endif; ?>
                        <ol class="list-unstyled d-flex flex-wrap gap-2 mb-0" aria-label="Applicable order workflow">
                            <?php foreach ($detailWorkflow as $workflowIndex => $workflowStatus): ?>
                                <?php
                                if ($activeWorkflowPosition !== false && $workflowIndex < $activeWorkflowPosition) {
                                    $workflowClass = 'text-bg-success';
                                } elseif (
                                    $activeWorkflowPosition !== false
                                    && $workflowIndex === $activeWorkflowPosition
                                ) {
                                    $workflowClass = 'text-bg-primary';
                                } else {
                                    $workflowClass = 'text-bg-light border text-secondary';
                                }
                                $isCurrentWorkflowStep = $activeWorkflowPosition !== false
                                    && $workflowIndex === $activeWorkflowPosition;
                                ?>
                                <li>
                                    <span class="badge <?= e($workflowClass) ?>"<?= $isCurrentWorkflowStep ? ' aria-current="step"' : '' ?>>
                                        <?= e($workflowStatus) ?>
                                        <?php if ($workflowStatus === 'Released'): ?>
                                            <span class="fw-normal">(Pick-Up and Release)</span>
                                        <?php endif; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Laundry items</h3>
                    <?php if ($detailItems === []): ?>
                        <p class="text-secondary mb-0">No order items are recorded.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Service</th>
                                        <th scope="col">Category snapshot</th>
                                        <th scope="col">Weight</th>
                                        <th scope="col">Quantity</th>
                                        <th scope="col">Fragrance snapshot</th>
                                        <th scope="col" class="text-end">Unit price</th>
                                        <th scope="col" class="text-end">Line total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($detailItems as $item): ?>
                                        <?php
                                        $categorySnapshot = trim((string) ($item['category_name'] ?? ''));
                                        $fragranceSnapshot = trim((string) ($item['fragrance_name'] ?? ''));
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold"><?= e($item['service_name']) ?></div>
                                                <small class="text-secondary"><?= e($item['pricing_mode']) ?></small>
                                            </td>
                                            <td><?= e($categorySnapshot !== '' ? $categorySnapshot : 'Not recorded') ?></td>
                                            <td><?= $item['weight'] === null ? '—' : e($item['weight']) . ' kg' ?></td>
                                            <td><?= $item['quantity'] === null ? '—' : e($item['quantity']) ?></td>
                                            <td><?= e($fragranceSnapshot !== '' ? $fragranceSnapshot : 'No Fragrance') ?></td>
                                            <td class="text-end"><?= e($formatMoney($item['unit_price'])) ?></td>
                                            <td class="text-end"><?= e($formatMoney($item['line_total'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Status history</h3>
                    <p class="form-text">Previous status is derived from the prior chronological entry; the database stores each recorded status.</p>
                    <?php if ($statusHistory === []): ?>
                        <p class="text-secondary mb-0">No status history is recorded for this order.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Previous status</th>
                                        <th scope="col">New status</th>
                                        <th scope="col">Changed by</th>
                                        <th scope="col">Date and time</th>
                                        <th scope="col">Remarks</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($statusHistory as $index => $history): ?>
                                        <?php
                                        $previousHistoryStatus = $index === 0
                                            ? '—'
                                            : (string) $statusHistory[$index - 1]['status'];
                                        $changedBy = trim((string) ($history['changed_by_username'] ?? ''));
                                        ?>
                                        <tr>
                                            <td><?= e($previousHistoryStatus) ?></td>
                                            <td><?= e($history['status']) ?></td>
                                            <td><?= e($changedBy !== '' ? $changedBy : 'Unavailable') ?></td>
                                            <td><?= e($formatDateTime($history['changed_at'])) ?></td>
                                            <td class="text-break"><?= $history['notes'] !== null && trim((string) $history['notes']) !== '' ? nl2br(e($history['notes'])) : '—' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($nextStatus !== null): ?>
                    <form method="post" action="<?= e($pageUrl($returnParameters)) ?>" class="border-top pt-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="transition">
                        <input type="hidden" name="order_id" value="<?= e($detail['id']) ?>">
                        <input type="hidden" name="new_status" value="<?= e($nextStatus) ?>">
                        <div class="row g-3 align-items-end">
                            <div class="col-12 col-md-4">
                                <div class="detail-label">Current status</div>
                                <div class="fw-semibold"><?= e($detail['status']) ?></div>
                            </div>
                            <div class="col-12 col-md-4">
                                <div class="detail-label">Next valid status</div>
                                <div class="fw-semibold"><?= e($nextStatus) ?></div>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="status-remarks">Remarks <span class="text-secondary">(optional, up to 255 characters)</span></label>
                                <textarea class="form-control" id="status-remarks" name="remarks" rows="2" maxlength="255"><?= e($oldRemarks) ?></textarea>
                            </div>
                            <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-3">
                                <label class="form-check mb-0">
                                    <input class="form-check-input" type="checkbox" name="confirm_status" value="yes" required>
                                    <span class="form-check-label">Confirm change to <?= e($nextStatus) ?></span>
                                </label>
                                <button class="btn btn-primary" type="submit">
                                    <i class="bi bi-arrow-right-circle me-1" aria-hidden="true"></i>Update order status
                                </button>
                            </div>
                        </div>
                    </form>
                <?php else: ?>
                    <div class="alert alert-light border mb-0">
                        <?php if ($detailWorkflow === null): ?>
                            Status changes are disabled because this order's service workflow could not be determined.
                        <?php elseif ($detail['status'] === 'Ready for Pick-Up'): ?>
                            This order is ready. Pick-Up and Release is handled separately.
                        <?php else: ?>
                            No next service-specific processing stage is available for this order status.
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="surface p-3 p-lg-4" aria-labelledby="order-list-heading">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h2 class="h4 mb-1" id="order-list-heading">Orders in the processing workflow</h2>
                <p class="text-secondary small mb-0">
                    <?= $dataUnavailable ? 'Order records are unavailable.' : e(number_format($totalRows)) . ' matching order' . ($totalRows === 1 ? '' : 's') ?>
                </p>
            </div>
        </div>

        <form method="get" action="<?= e($filterUrl) ?>" class="row g-2 align-items-end mb-4">
            <div class="col-12 col-md-6">
                <label class="form-label" for="order-search">Search</label>
                <input class="form-control" type="search" id="order-search" name="search" maxlength="200"
                       value="<?= e($search) ?>" placeholder="Order reference, ID, customer name, username, or phone">
            </div>
            <div class="col-8 col-md-4">
                <label class="form-label" for="order-status-filter">Status</label>
                <select class="form-select" id="order-status-filter" name="status">
                    <option value="">All processing statuses</option>
                    <?php foreach (StaffLaundryQueue::QUEUE_STATUSES as $validStatus): ?>
                        <option value="<?= e($validStatus) ?>" <?= $statusFilter === $validStatus ? 'selected' : '' ?>><?= e($validStatus) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-8 col-md-3">
                <label class="form-label" for="order-source-filter">Order source</label>
                <select class="form-select" id="order-source-filter" name="source">
                    <option value="all" <?= $sourceFilter === 'all' ? 'selected' : '' ?>>All Orders</option>
                    <option value="booking" <?= $sourceFilter === 'booking' ? 'selected' : '' ?>>Customer Booking</option>
                    <option value="walkin" <?= $sourceFilter === 'walkin' ? 'selected' : '' ?>>Walk-in</option>
                </select>
            </div>
            <div class="col-4 col-md-3 d-flex gap-2">
                <button class="btn btn-primary flex-grow-1" type="submit">
                    <i class="bi bi-search me-1" aria-hidden="true"></i>Filter
                </button>
                <a class="btn btn-outline-secondary" href="/staff/order_status.php" aria-label="Clear filters" title="Clear filters">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </a>
            </div>
        </form>

        <div class="alert alert-light border small" role="note">
            Orders follow the stages required by their recorded services. Mixed-service orders must complete every applicable stage before Ready for Pick-Up. Released and Cancelled orders cannot be updated in this module.
        </div>

        <?php if ($dataUnavailable): ?>
            <div class="alert alert-warning mb-0">Orders cannot be displayed until the database is available.</div>
        <?php elseif ($rows === []): ?>
            <div class="text-center py-5">
                <div class="fs-2 text-secondary mb-2" aria-hidden="true"><i class="bi bi-inboxes"></i></div>
                <h3 class="h5">No orders found</h3>
                <p class="text-secondary mb-0">
                    <?= $search !== '' || $statusFilter !== '' || $sourceFilter !== 'all'
                        ? 'No processing orders match the selected search and filters.'
                        : 'There are currently no orders in the processing workflow.' ?>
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
                            <th scope="col">Laundry items</th>
                            <th scope="col">Applicable workflow</th>
                            <th scope="col">Current status</th>
                            <th scope="col">Total</th>
                            <th scope="col">Payment</th>
                            <th scope="col">Order date</th>
                            <th scope="col">Preferred pick-up</th>
                            <th scope="col" class="text-end">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $order): ?>
                            <?php
                            $rowStatusClass = $statusClasses[$order['status']] ?? 'text-bg-secondary';
                            $rowPaymentClass = $paymentStatusClasses[$order['payment_status']] ?? 'text-bg-secondary';
                            $detailParameters = $returnParameters;
                            $detailParameters['view'] = (string) $order['id'];
                            $detailLink = $pageUrl($detailParameters);
                            $orderItems = $listItems[(string) $order['id']] ?? [];
                            $orderWorkflow = StaffOrderStatusManagement::workflowForServiceNames(
                                array_column($orderItems, 'service_name')
                            );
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
                                <td class="text-break">
                                    <?php if ($orderItems === []): ?>
                                        <span class="small text-secondary">No items recorded</span>
                                    <?php else: ?>
                                        <?php foreach ($orderItems as $item): ?>
                                            <?php $categorySnapshot = trim((string) ($item['category_name'] ?? '')); ?>
                                            <div class="small">
                                                <span class="fw-semibold"><?= e($item['service_name']) ?></span>
                                                <span class="text-secondary">· <?= e($categorySnapshot !== '' ? $categorySnapshot : 'Category not recorded') ?> · <?= e($formatMeasure($item)) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-break">
                                    <?php if ($orderWorkflow === null): ?>
                                        <span class="text-warning-emphasis">Workflow unavailable</span>
                                    <?php else: ?>
                                        <span class="small"><?= e(implode(' → ', $orderWorkflow)) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= e($rowStatusClass) ?>"><?= e($order['status']) ?></span></td>
                                <td><?= e($formatMoney($order['total_amount'])) ?></td>
                                <td><span class="badge <?= e($rowPaymentClass) ?>"><?= e($order['payment_status']) ?></span></td>
                                <td><?= e($formatDateTime($order['created_at'])) ?></td>
                                <td><?= $order['preferred_pickup_date'] === null ? 'Not recorded' : e($order['preferred_pickup_date']) ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($order['preferred_pickup_start_time'] ?? null, $order['preferred_pickup_end_time'] ?? null)) ?> · Subject to Staff confirmation</span></td>
                                <td class="text-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e($detailLink) ?>">View details</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" aria-label="Order status pagination">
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
