<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/StaffLayout.php';
require_once HINLO_APP_ROOT . '/app/core/StaffBookingManagement.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Staff']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$errors = [];
$search = '';
$statusFilter = '';
$bookingDate = '';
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
        $errors[] = 'Select a valid booking status.';
    } elseif ($filterSource['status'] !== '') {
        if (in_array($filterSource['status'], StaffBookingManagement::STATUSES, true)) {
            $statusFilter = $filterSource['status'];
        } else {
            $errors[] = 'Select a valid booking status.';
        }
    }
}

if (array_key_exists('date', $filterSource)) {
    if (!is_string($filterSource['date'])) {
        $errors[] = 'Enter a valid booking date.';
    } elseif ($filterSource['date'] !== '') {
        $dateValue = $filterSource['date'];
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
        $dateIssues = DateTimeImmutable::getLastErrors();
        $validDate = $parsedDate !== false
            && ($dateIssues === false || ($dateIssues['warning_count'] === 0 && $dateIssues['error_count'] === 0))
            && $parsedDate->format('Y-m-d') === $dateValue;

        if ($validDate) {
            $bookingDate = $dateValue;
        } else {
            $errors[] = 'Enter a valid booking date.';
        }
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
        $viewId = StaffBookingManagement::validateBookingId($filterSource['view']);
    } catch (StaffBookingManagementException $exception) {
        $errors[] = $exception->getMessage();
    }
}

$filters = [
    'search' => $search,
    'status' => $statusFilter,
    'date' => $bookingDate,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfInput = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfInput) || !verifyCsrfToken($csrfInput)) {
        http_response_code(400);
        $errors[] = 'Your request could not be verified. Reload the page and try again.';
    } elseif ($errors === []) {
        try {
            $bookingId = StaffBookingManagement::validateBookingId($_POST['booking_id'] ?? null);
            $action = $_POST['action'] ?? null;
            if (!is_string($action)) {
                throw new StaffBookingManagementException('Select a valid booking action.');
            }
            if ($action === 'cancel' && ($_POST['cancel_confirmation'] ?? null) !== 'yes') {
                throw new StaffBookingManagementException('Confirm the cancellation using the confirmation dialog.');
            }

            StaffBookingManagement::transition($bookingId, $action, $user['id']);
            $_SESSION['staff_booking_flash'] = $action === 'confirm'
                ? 'Booking confirmed.'
                : 'Booking cancelled.';

            $returnParameters = [];
            if ($search !== '') {
                $returnParameters['search'] = $search;
            }
            if ($statusFilter !== '') {
                $returnParameters['status'] = $statusFilter;
            }
            if ($bookingDate !== '') {
                $returnParameters['date'] = $bookingDate;
            }
            if ($page > 1) {
                $returnParameters['page'] = $page;
            }
            if ($viewId !== null) {
                $returnParameters['view'] = $viewId;
            }

            $returnUrl = '/staff/bookings.php';
            if ($returnParameters !== []) {
                $returnUrl .= '?' . http_build_query($returnParameters, '', '&', PHP_QUERY_RFC3986);
            }

            header('Location: ' . $returnUrl, true, 303);
            exit;
        } catch (StaffBookingManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            $sqlState = is_array($exception->errorInfo) ? (string) ($exception->errorInfo[0] ?? '') : '';
            $driverCode = is_array($exception->errorInfo) ? (int) ($exception->errorInfo[1] ?? 0) : 0;
            if ($sqlState === '45000' || $driverCode === 1644) {
                http_response_code(409);
                $errors[] = 'The database rejected the status change because the slot is no longer available or a booking rule was triggered.';
            } else {
                error_log('Staff booking action failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'The booking could not be updated right now. Please try again later.';
            }
        } catch (RuntimeException $exception) {
            error_log('Staff booking action failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'The booking could not be updated right now. Please try again later.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$successMessage = '';
if (isset($_SESSION['staff_booking_flash']) && is_string($_SESSION['staff_booking_flash'])) {
    $successMessage = $_SESSION['staff_booking_flash'];
    unset($_SESSION['staff_booking_flash']);
}

$summary = ['total' => 0, 'Pending' => 0, 'Confirmed' => 0, 'Cancelled' => 0];
$totalRows = 0;
$totalPages = 1;
$rows = [];
$dataUnavailable = false;

try {
    $summary = StaffBookingManagement::summary();
    $totalRows = StaffBookingManagement::count($filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $rows = StaffBookingManagement::page($filters, $perPage, ($page - 1) * $perPage);
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff booking list could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $dataUnavailable = true;
    $errors[] = 'Booking data is temporarily unavailable.';
}

$detail = null;
$detailItems = [];
$detailUnavailable = false;
if ($viewId !== null && !$dataUnavailable) {
    try {
        $detail = StaffBookingManagement::details($viewId);
        if ($detail === null) {
            http_response_code(404);
            $errors[] = 'Booking not found.';
        } else {
            $detailItems = StaffBookingManagement::items($viewId);
        }
    } catch (PDOException | RuntimeException $exception) {
        error_log('Staff booking details could not be loaded: ' . get_class($exception));
        http_response_code(503);
        $detailUnavailable = true;
        $errors[] = 'Booking details are temporarily unavailable.';
    }
}

$returnParameters = [];
if ($search !== '') {
    $returnParameters['search'] = $search;
}
if ($statusFilter !== '') {
    $returnParameters['status'] = $statusFilter;
}
if ($bookingDate !== '') {
    $returnParameters['date'] = $bookingDate;
}
if ($page > 1) {
    $returnParameters['page'] = $page;
}
if ($viewId !== null) {
    $returnParameters['view'] = $viewId;
}

$pageUrl = static function (array $parameters): string {
    $url = '/staff/bookings.php';
    return $parameters === []
        ? $url
        : $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

$actionUrl = $pageUrl($returnParameters);
$dashboardUrl = '/staff/dashboard.php';
$statusClasses = [
    'Pending' => 'text-bg-warning',
    'Confirmed' => 'text-bg-success',
    'Cancelled' => 'text-bg-secondary',
    'Completed' => 'text-bg-info',
];

$displayName = static function (array $record): string {
    $name = trim((string) ($record['customer_name'] ?? ''));
    if ($name !== '') {
        return $name;
    }

    $username = trim((string) ($record['customer_username'] ?? ''));
    return $username !== '' ? $username : 'Unavailable';
};

$formatDate = static function (?string $value): string {
    if ($value === null || $value === '') {
        return 'Unavailable';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? $value : date('M j, Y', $timestamp);
};

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Booking Management | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root {
            --ink: #17283f;
            --muted: #748197;
            --page: #f3f6fa;
            --accent: #176b75;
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
        .table > :not(caption) > * > * { vertical-align: middle; }
        .detail-label { color: var(--muted); font-size: .82rem; }
        @media (max-width: 575.98px) {
            .page-title { font-size: 1.45rem; }
            .topbar { border-radius: .75rem; }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('bookings'); ?>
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
            <h1 class="page-title h2 mb-1">Booking Management</h1>
            <p class="text-secondary mb-0">Review drop-off bookings, confirm available reservations, or cancel eligible bookings.</p>
        </div>
        <a class="btn btn-outline-primary" href="<?= e($dashboardUrl) ?>">
            <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to Dashboard
        </a>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($successMessage) ?></div>
    <?php endif; ?>

    <?php foreach (array_unique($errors) as $error): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php endforeach; ?>

    <section class="row g-3 mb-4" aria-label="Booking summary">
        <?php
        $metrics = [
            ['Total bookings', $summary['total'], 'bi-calendar2-week', 'primary'],
            ['Pending', $summary['Pending'], 'bi-hourglass-split', 'warning'],
            ['Confirmed', $summary['Confirmed'], 'bi-calendar2-check', 'success'],
            ['Cancelled', $summary['Cancelled'], 'bi-calendar2-x', 'secondary'],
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
        <section class="surface p-3 p-lg-4 mb-4" aria-labelledby="booking-details-heading">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <p class="text-uppercase small fw-semibold text-secondary mb-1">Booking details</p>
                    <h2 class="h4 mb-0" id="booking-details-heading">
                        <?= $detail !== null ? e($detail['booking_number']) : 'Booking unavailable' ?>
                    </h2>
                </div>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e($pageUrl(array_diff_key($returnParameters, ['view' => true]))) ?>">
                    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to results
                </a>
            </div>

            <?php if ($detailUnavailable): ?>
                <p class="text-secondary mb-0">Booking details could not be loaded.</p>
            <?php elseif ($detail !== null): ?>
                <?php
                $detailName = $displayName($detail);
                $detailStatusClass = $statusClasses[$detail['status']] ?? 'text-bg-secondary';
                ?>
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Booking reference</div>
                        <div class="fw-semibold"><?= e($detail['booking_number']) ?></div>
                        <small class="text-secondary">ID <?= e($detail['id']) ?></small>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Customer</div>
                        <div class="fw-semibold"><?= e($detailName) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Status</div>
                        <span class="badge <?= e($detailStatusClass) ?>"><?= e($detail['status']) ?></span>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Service type</div>
                        <div class="fw-semibold"><?= e($detail['service_type']) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Booking date</div>
                        <div><?= e($formatDate($detail['slot_date'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Preferred pick-up date and time</div>
                        <div><?= $detail['preferred_pickup_date'] === null ? 'Not provided' : e($formatDate($detail['preferred_pickup_date'])) ?></div>
                        <div><?= e(PickupSchedule::formatWindow($detail['preferred_pickup_start_time'] ?? null, $detail['preferred_pickup_end_time'] ?? null)) ?></div>
                        <small class="text-secondary">Customer request; subject to Staff confirmation.</small>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Drop-off time</div>
                        <div><?= e(PickupSchedule::formatWindow($detail['start_time'], $detail['end_time'])) ?></div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="detail-label">Date created</div>
                        <div><?= e($formatDate($detail['created_at'])) ?></div>
                    </div>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Special instructions</h3>
                    <p class="mb-0 text-break"><?= $detail['notes'] !== null && trim((string) $detail['notes']) !== '' ? nl2br(e($detail['notes'])) : '<span class="text-secondary">None provided</span>' ?></p>
                </div>

                <div class="mb-4">
                    <h3 class="h6">Laundry items</h3>
                    <p class="small text-secondary">Legacy items without structured snapshots are marked as not recorded; item notes are not used to reconstruct service or price data.</p>
                    <?php if ($detailItems === []): ?>
                        <p class="text-secondary mb-0">No booking items are recorded.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">Category</th>
                                        <th scope="col">Service/package</th>
                                        <th scope="col">Pricing mode</th>
                                        <th scope="col">Estimated weight</th>
                                        <th scope="col">Estimated quantity</th>
                                        <th scope="col">Fragrance</th>
                                        <th scope="col">Unit price</th>
                                        <th scope="col">Estimated total</th>
                                        <th scope="col">Item notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($detailItems as $item): ?>
                                        <tr>
                                            <td><?= e($item['category_name'] ?? 'Unavailable') ?></td>
                                            <td><?= e($item['service_name_snapshot'] ?? 'Not recorded') ?></td>
                                            <td>
                                                <?php
                                                $pricingMode = $item['pricing_mode_snapshot'];
                                                $pricingModeLabel = $pricingMode === 'PerKilogram'
                                                    ? 'Per kilogram'
                                                    : ($pricingMode === 'PerPiece' ? 'Per piece' : ($pricingMode === 'Flat' ? 'Flat' : 'Not recorded'));
                                                ?>
                                                <?= e($pricingModeLabel) ?>
                                            </td>
                                            <td><?= $item['estimated_weight'] === null ? '—' : e($item['estimated_weight']) . ' kg' ?></td>
                                            <td><?= $item['estimated_quantity'] === null ? '—' : e($item['estimated_quantity']) ?></td>
                                            <td><?= e($item['fragrance_name'] ?? 'No Fragrance') ?></td>
                                            <td><?= $item['unit_price_snapshot'] === null ? '—' : '₱' . e($item['unit_price_snapshot']) ?></td>
                                            <td><?= $item['estimated_total_snapshot'] === null ? '—' : '₱' . e($item['estimated_total_snapshot']) ?></td>
                                            <td class="text-break"><?= $item['notes'] !== null && trim((string) $item['notes']) !== '' ? e($item['notes']) : '—' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($detail['status'] === 'Pending' || $detail['status'] === 'Confirmed'): ?>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <?php if ($detail['status'] === 'Pending'): ?>
                            <form method="post" action="<?= e($actionUrl) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="booking_id" value="<?= e($detail['id']) ?>">
                                <input type="hidden" name="action" value="confirm">
                                <button class="btn btn-success" type="submit">
                                    <i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Confirm booking
                                </button>
                            </form>
                        <?php endif; ?>
                        <button
                            class="btn btn-outline-danger"
                            type="button"
                            data-bs-toggle="modal"
                            data-bs-target="#cancelBookingModal"
                            data-booking-id="<?= e($detail['id']) ?>"
                            data-booking-reference="<?= e($detail['booking_number']) ?>"
                            data-customer="<?= e($detail['customer_id'] . ' — ' . $detailName) ?>"
                            data-booking-date="<?= e($formatDate($detail['slot_date'])) ?>"
                            data-time-slot="<?= e(PickupSchedule::formatWindow($detail['start_time'], $detail['end_time'])) ?>"
                        >Cancel booking</button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="surface p-3 p-lg-4" aria-labelledby="booking-list-heading">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h2 class="h4 mb-1" id="booking-list-heading">Bookings</h2>
                <p class="text-secondary small mb-0">
                    <?= $dataUnavailable ? 'Booking records are unavailable.' : e(number_format($totalRows)) . ' matching booking' . ($totalRows === 1 ? '' : 's') ?>
                </p>
            </div>
        </div>

        <form method="get" action="/staff/bookings.php" class="row g-2 align-items-end mb-4">
            <div class="col-12 col-md-5">
                <label class="form-label" for="booking-search">Search</label>
                <input class="form-control" type="search" id="booking-search" name="search" maxlength="200"
                       value="<?= e($search) ?>" placeholder="Booking reference, ID, or customer name">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="booking-status">Status</label>
                <select class="form-select" id="booking-status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (StaffBookingManagement::STATUSES as $validStatus): ?>
                        <option value="<?= e($validStatus) ?>" <?= $statusFilter === $validStatus ? 'selected' : '' ?>><?= e($validStatus) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="booking-date">Booking date</label>
                <input class="form-control" type="date" id="booking-date" name="date" value="<?= e($bookingDate) ?>">
            </div>
            <div class="col-12 col-md-2 d-flex gap-2">
                <button class="btn btn-primary flex-grow-1" type="submit">
                    <i class="bi bi-search me-1" aria-hidden="true"></i>Filter
                </button>
                <a class="btn btn-outline-secondary" href="/staff/bookings.php" aria-label="Clear filters" title="Clear filters">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </a>
            </div>
        </form>

        <?php if ($dataUnavailable): ?>
            <div class="alert alert-warning mb-0">The booking list cannot be displayed until the database is available.</div>
        <?php elseif ($rows === []): ?>
            <div class="text-center py-5">
                <div class="fs-2 text-secondary mb-2" aria-hidden="true"><i class="bi bi-calendar2-x"></i></div>
                <h3 class="h5">No bookings found</h3>
                <p class="text-secondary mb-0"><?= $totalRows === 0 ? 'There are no bookings matching these filters.' : 'No bookings are available on this page.' ?></p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th scope="col">Booking</th>
                            <th scope="col">Customer</th>
                            <th scope="col">Booking date</th>
                            <th scope="col">Time slot</th>
                            <th scope="col">Status</th>
                            <th scope="col">Date created</th>
                            <th scope="col" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $booking): ?>
                            <?php
                            $rowStatusClass = $statusClasses[$booking['status']] ?? 'text-bg-secondary';
                            $detailParameters = $returnParameters;
                            $detailParameters['view'] = (string) $booking['id'];
                            $detailLink = $pageUrl($detailParameters);
                            ?>
                            <tr>
                                <td>
                                    <a class="fw-semibold text-decoration-none" href="<?= e($detailLink) ?>"><?= e($booking['booking_number']) ?></a>
                                    <div class="small text-secondary">ID <?= e($booking['id']) ?></div>
                                </td>
                                <td><?= e($displayName($booking)) ?></td>
                                <td><?= e($formatDate($booking['slot_date'])) ?></td>
                                <td>
                                    <div><?= e(PickupSchedule::formatWindow($booking['start_time'], $booking['end_time'])) ?></div>
                                </td>
                                <td><span class="badge <?= e($rowStatusClass) ?>"><?= e($booking['status']) ?></span></td>
                                <td><?= e($formatDate($booking['created_at'])) ?></td>
                                <td class="text-end">
                                    <div class="d-inline-flex flex-wrap justify-content-end align-items-center gap-2">
                                        <a class="btn btn-sm btn-outline-primary" href="<?= e($detailLink) ?>">View details</a>
                                        <?php if ($booking['status'] === 'Pending'): ?>
                                            <form method="post" action="<?= e($actionUrl) ?>" class="m-0">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="booking_id" value="<?= e($booking['id']) ?>">
                                                <input type="hidden" name="action" value="confirm">
                                                <button class="btn btn-sm btn-success" type="submit">Confirm</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($booking['status'] === 'Pending' || $booking['status'] === 'Confirmed'): ?>
                                            <button
                                                class="btn btn-sm btn-outline-danger"
                                                type="button"
                                                data-bs-toggle="modal"
                                                data-bs-target="#cancelBookingModal"
                                                data-booking-id="<?= e($booking['id']) ?>"
                                                data-booking-reference="<?= e($booking['booking_number']) ?>"
                                                data-customer="<?= e($booking['customer_id'] . ' — ' . $displayName($booking)) ?>"
                                                data-booking-date="<?= e($formatDate($booking['slot_date'])) ?>"
                                                data-time-slot="<?= e(PickupSchedule::formatWindow($booking['start_time'], $booking['end_time'])) ?>"
                                            >Cancel</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4" aria-label="Booking results pages">
                    <span class="small text-secondary">Page <?= e($page) ?> of <?= e($totalPages) ?></span>
                    <ul class="pagination pagination-sm mb-0">
                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                            <?php if ($page <= 1): ?>
                                <span class="page-link">Previous</span>
                            <?php else: ?>
                                <?php $previousParameters = $returnParameters; $previousParameters['page'] = $page - 1; unset($previousParameters['view']); ?>
                                <a class="page-link" href="<?= e($pageUrl($previousParameters)) ?>">Previous</a>
                            <?php endif; ?>
                        </li>
                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                            <?php if ($page >= $totalPages): ?>
                                <span class="page-link">Next</span>
                            <?php else: ?>
                                <?php $nextParameters = $returnParameters; $nextParameters['page'] = $page + 1; unset($nextParameters['view']); ?>
                                <a class="page-link" href="<?= e($pageUrl($nextParameters)) ?>">Next</a>
                            <?php endif; ?>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <div class="modal fade" id="cancelBookingModal" tabindex="-1" aria-labelledby="cancelBookingModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="cancelBookingModalTitle">Cancel booking</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="fw-semibold">Are you sure you want to cancel this booking?</p>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">Booking</th>
                                    <th scope="col">Customer</th>
                                    <th scope="col">Booking Date</th>
                                    <th scope="col">Time Slot</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td id="cancelBookingReference"></td>
                                    <td id="cancelBookingCustomer"></td>
                                    <td id="cancelBookingDate"></td>
                                    <td id="cancelBookingTimeSlot"></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep Booking</button>
                    <form method="post" action="<?= e($actionUrl) ?>" id="cancelBookingForm" class="m-0">
                        <?= csrfField() ?>
                        <input type="hidden" name="booking_id" id="cancelBookingId" value="">
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="cancel_confirmation" value="yes">
                        <button type="submit" class="btn btn-danger">Yes, Cancel Booking</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <script>
        (() => {
            const modal = document.getElementById('cancelBookingModal');
            const bookingId = document.getElementById('cancelBookingId');

            if (!(modal instanceof HTMLElement) || !(bookingId instanceof HTMLInputElement)) {
                return;
            }

            const setText = (id, value) => {
                const element = document.getElementById(id);
                if (element instanceof HTMLElement) {
                    element.textContent = value;
                }
            };

            modal.addEventListener('show.bs.modal', (event) => {
                const trigger = event.relatedTarget;
                if (!(trigger instanceof HTMLElement)) {
                    return;
                }

                bookingId.value = trigger.dataset.bookingId ?? '';
                setText('cancelBookingReference', trigger.dataset.bookingReference ?? '');
                setText('cancelBookingCustomer', trigger.dataset.customer ?? '');
                setText('cancelBookingDate', trigger.dataset.bookingDate ?? '');
                setText('cancelBookingTimeSlot', trigger.dataset.timeSlot ?? '');
            });
        })();
    </script>
</main>
<?php StaffLayout::end(); ?>
</body>
</html>
