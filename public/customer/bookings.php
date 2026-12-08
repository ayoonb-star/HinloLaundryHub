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
$successMessage = '';
$confirmation = null;
$filters = ['search' => '', 'status' => '', 'start' => '', 'end' => ''];
$page = 1;
$perPage = 10;
$viewId = null;
$totalRows = 0;
$totalPages = 1;
$bookings = [];
$detail = null;
$items = [];
$queryFailed = false;

if (isset($_SESSION['customer_booking_flash']) && is_array($_SESSION['customer_booking_flash'])) {
    $flash = $_SESSION['customer_booking_flash'];
    if (
        isset(
            $flash['booking_number'],
            $flash['estimated_total'],
            $flash['service_name'],
            $flash['pricing_mode'],
            $flash['unit_price'],
            $flash['measure'],
            $flash['slot_date'],
            $flash['slot_code'],
            $flash['start_time'],
            $flash['end_time'],
            $flash['preferred_pickup_date']
        )
        && is_string($flash['booking_number'])
        && is_string($flash['estimated_total'])
        && is_string($flash['service_name'])
        && is_string($flash['pricing_mode'])
        && is_string($flash['unit_price'])
        && is_string($flash['measure'])
        && is_string($flash['slot_date'])
        && is_string($flash['slot_code'])
        && is_string($flash['start_time'])
        && is_string($flash['end_time'])
        && is_string($flash['preferred_pickup_date'])
        && (
            !isset($flash['preferred_pickup_start_time'])
            || is_string($flash['preferred_pickup_start_time'])
        )
        && (
            !isset($flash['preferred_pickup_end_time'])
            || is_string($flash['preferred_pickup_end_time'])
        )
        && (
            !isset($flash['fragrance_name'])
            || $flash['fragrance_name'] === null
            || is_string($flash['fragrance_name'])
        )
    ) {
        $successMessage = 'Booking ' . $flash['booking_number']
            . ' was submitted. Estimated total: PHP ' . $flash['estimated_total'] . '.';
        $confirmation = $flash;
    }
    unset($_SESSION['customer_booking_flash']);
}

try {
    foreach (['search', 'status', 'start', 'end'] as $field) {
        if (!array_key_exists($field, $_GET)) {
            continue;
        }
        if (!is_string($_GET[$field])) {
            throw new CustomerPortalManagementException('Enter valid booking filters.');
        }
        $filters[$field] = trim($_GET[$field]);
    }
    if ($filters['status'] === 'all') {
        $filters['status'] = '';
    }
    if (isset($_GET['page'])) {
        if (!is_string($_GET['page']) || preg_match('/^[1-9][0-9]{0,8}$/', $_GET['page']) !== 1) {
            throw new CustomerPortalManagementException('Select a valid results page.');
        }
        $page = (int) $_GET['page'];
    }
    if (isset($_GET['view'])) {
        $viewId = CustomerPortalManagement::validateRecordId($_GET['view'], 'booking');
    }

    $totalRows = CustomerPortalManagement::bookingCount($user['id'], $filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $bookings = CustomerPortalManagement::bookingPage(
        $user['id'],
        $filters,
        $perPage,
        ($page - 1) * $perPage
    );

    if ($viewId !== null) {
        $detail = CustomerPortalManagement::bookingDetails($user['id'], $viewId);
        if ($detail === null) {
            http_response_code(404);
            $errors[] = 'Booking not found.';
        } else {
            $items = CustomerPortalManagement::bookingItems($user['id'], $viewId);
        }
    }
} catch (CustomerPortalManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer booking history could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $queryFailed = true;
    $errors[] = 'Booking history is temporarily unavailable.';
}

$statusClasses = [
    'Pending' => 'text-bg-warning',
    'Confirmed' => 'text-bg-success',
    'Cancelled' => 'text-bg-secondary',
    'Completed' => 'text-bg-info',
];
$queryForPage = static function (int $number) use ($filters): string {
    $parameters = array_filter($filters, static fn ($value) => $value !== '');
    if ($number > 1) {
        $parameters['page'] = $number;
    }
    return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

CustomerLayout::start($user, 'bookings', 'Booking History', 'Review your drop-off booking requests and estimated service details.');
?>
<?php if ($successMessage !== ''): ?>
    <div class="alert alert-success" role="status"><?= e($successMessage) ?></div>
<?php endif; ?>
<?php if ($confirmation !== null): ?>
    <section class="card border-success shadow-sm mb-4" aria-labelledby="booking-confirmation-heading">
        <div class="card-body p-4">
            <h2 class="h5" id="booking-confirmation-heading">Booking request received</h2>
            <dl class="row mb-0">
                <dt class="col-sm-3">Reference</dt><dd class="col-sm-9"><?= e($confirmation['booking_number']) ?></dd>
                <dt class="col-sm-3">Service/package</dt><dd class="col-sm-9"><?= e($confirmation['service_name']) ?></dd>
                <dt class="col-sm-3">Estimated measure</dt><dd class="col-sm-9"><?= e($confirmation['measure']) ?> <?= $confirmation['pricing_mode'] === 'PerKilogram' ? 'kg' : 'item(s)' ?></dd>
                <dt class="col-sm-3">Rate and estimate</dt><dd class="col-sm-9">₱<?= e($confirmation['unit_price']) ?> / <?= $confirmation['pricing_mode'] === 'PerKilogram' ? 'kg' : 'item' ?> · Total: <strong>₱<?= e($confirmation['estimated_total']) ?></strong></dd>
                <dt class="col-sm-3">Drop-off</dt><dd class="col-sm-9"><?= e($confirmation['slot_date']) ?> · <?= e(PickupSchedule::formatWindow($confirmation['start_time'], $confirmation['end_time'])) ?></dd>
                <dt class="col-sm-3">Preferred pick-up</dt><dd class="col-sm-9"><?= e($confirmation['preferred_pickup_date']) ?> · <?= e(PickupSchedule::formatWindow($confirmation['preferred_pickup_start_time'] ?? null, $confirmation['preferred_pickup_end_time'] ?? null)) ?> <span class="text-secondary">(subject to Staff confirmation)</span></dd>
                <?php if ($confirmation['fragrance_name'] !== null && $confirmation['fragrance_name'] !== ''): ?>
                    <dt class="col-sm-3">Fragrance</dt><dd class="col-sm-9"><?= e($confirmation['fragrance_name']) ?></dd>
                <?php endif; ?>
            </dl>
            <p class="small text-secondary mt-3 mb-0">Your booking is pending Staff review. This estimate is not a payment request. You can review the booking in the history below.</p>
        </div>
    </section>
<?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<section class="card border-0 shadow-sm mb-4">
    <div class="card-body p-4">
        <form class="row g-3 align-items-end" method="get" action="/customer/bookings.php">
            <div class="col-md-4">
                <label class="form-label" for="search">Booking reference</label>
                <input class="form-control" id="search" name="search" type="search" maxlength="200" value="<?= e($filters['search']) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="all" <?= $filters['status'] === '' ? 'selected' : '' ?>>All statuses</option>
                    <?php foreach (CustomerPortalManagement::BOOKING_STATUSES as $status): ?>
                        <option value="<?= e($status) ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= e($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="start">From date</label>
                <input class="form-control" id="start" name="start" type="date" value="<?= e($filters['start']) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="end">To date</label>
                <input class="form-control" id="end" name="end" type="date" value="<?= e($filters['end']) ?>">
            </div>
            <div class="col-md-1 d-grid">
                <button class="btn btn-primary" type="submit">Filter</button>
            </div>
        </form>
    </div>
</section>

<?php if ($detail !== null): ?>
    <section class="card border-0 shadow-sm mb-4" aria-labelledby="booking-details-heading">
        <div class="card-body p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <h2 class="h5 mb-1" id="booking-details-heading">Booking <?= e($detail['booking_number']) ?></h2>
                    <span class="badge <?= e($statusClasses[$detail['status']] ?? 'text-bg-secondary') ?>"><?= e($detail['status']) ?></span>
                </div>
                <a class="btn btn-sm btn-outline-secondary" href="/customer/bookings.php<?= $filters !== ['search' => '', 'status' => '', 'start' => '', 'end' => ''] ? '?' . e(http_build_query(array_filter($filters, static fn ($value) => $value !== ''), '', '&', PHP_QUERY_RFC3986)) : '' ?>">Close details</a>
            </div>
            <dl class="row mt-3 mb-4">
                <dt class="col-sm-3">Service type</dt><dd class="col-sm-9"><?= e($detail['service_type']) ?></dd>
                <dt class="col-sm-3">Drop-off date and time</dt><dd class="col-sm-9"><?= e($detail['slot_date']) ?> · <?= e(PickupSchedule::formatWindow($detail['start_time'], $detail['end_time'])) ?></dd>
                <dt class="col-sm-3">Preferred pick-up</dt><dd class="col-sm-9"><?= e($detail['preferred_pickup_date'] ?? 'Not recorded') ?> · <?= e(PickupSchedule::formatWindow($detail['preferred_pickup_start_time'] ?? null, $detail['preferred_pickup_end_time'] ?? null)) ?> <span class="text-secondary">(subject to Staff confirmation)</span></dd>
                <dt class="col-sm-3">Submitted</dt><dd class="col-sm-9"><?= e($detail['created_at']) ?></dd>
                <dt class="col-sm-3">Last updated</dt><dd class="col-sm-9"><?= e($detail['updated_at']) ?></dd>
                <?php if ($detail['notes'] !== null && trim((string) $detail['notes']) !== ''): ?>
                    <dt class="col-sm-3">Notes for Staff</dt><dd class="col-sm-9 text-break"><?= nl2br(e($detail['notes'])) ?></dd>
                <?php endif; ?>
            </dl>
            <h3 class="h6">Selected service and estimate</h3>
            <?php if ($items === []): ?>
                <p class="text-secondary mb-0">No booking items are recorded.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Service/package</th><th>Estimated measure</th><th>Fragrance</th><th>Rate and estimate</th></tr></thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?= e($item['service_name_snapshot'] ?? $item['category_name'] ?? 'Unavailable') ?></td>
                                    <td><?= $item['estimated_weight'] === null ? e($item['estimated_quantity']) . ' piece(s)' : e($item['estimated_weight']) . ' kg' ?></td>
                                    <td><?= e($item['fragrance_name'] ?? 'None selected') ?></td>
                                    <td class="text-break">
                                        <?php if ($item['unit_price_snapshot'] !== null && $item['estimated_total_snapshot'] !== null): ?>
                                            ₱<?= e($item['unit_price_snapshot']) ?> / <?= $item['pricing_mode_snapshot'] === 'PerKilogram' ? 'kg' : 'item' ?>
                                            · Estimated total: <strong>₱<?= e($item['estimated_total_snapshot']) ?></strong>
                                        <?php else: ?>
                                            <?= e($item['notes'] ?? 'Unavailable') ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="small text-secondary mt-3 mb-0">The estimate is based on the selected service rate. Staff confirms your final order and amount after receiving the laundry.</p>
        </div>
    </section>
<?php endif; ?>

<section class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="h5 mb-0">Your bookings</h2>
            <span class="small text-secondary"><?= e($totalRows) ?> total</span>
        </div>
        <?php if ($queryFailed): ?>
            <p class="text-secondary mb-0">Booking records could not be loaded.</p>
        <?php elseif ($bookings === []): ?>
            <div class="text-center py-4">
                <h3 class="h6">No bookings found</h3>
                <p class="text-secondary">Your drop-off requests will appear here after you submit a booking.</p>
                <a class="btn btn-primary" href="/customer/booking.php">Book a drop-off</a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Reference</th><th>Drop-off</th><th>Preferred pick-up</th><th>Status</th><th>Service estimate</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($bookings as $booking): ?>
                            <tr>
                                <td><?= e($booking['booking_number']) ?></td>
                                <td><?= e($booking['slot_date']) ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($booking['start_time'], $booking['end_time'])) ?></span></td>
                                <td><?= e($booking['preferred_pickup_date'] ?? 'Not recorded') ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($booking['preferred_pickup_start_time'] ?? null, $booking['preferred_pickup_end_time'] ?? null)) ?> · Subject to Staff confirmation</span></td>
                                <td><span class="badge <?= e($statusClasses[$booking['status']] ?? 'text-bg-secondary') ?>"><?= e($booking['status']) ?></span></td>
                                <td class="text-break"><?= e($booking['quote_summary'] ?? 'Estimate unavailable') ?></td>
                                <td><a class="btn btn-sm btn-outline-primary" href="/customer/bookings.php?<?= e(http_build_query(array_merge(array_filter($filters, static fn ($value) => $value !== ''), ['view' => $booking['id']]), '', '&', PHP_QUERY_RFC3986)) ?>">Details</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Booking history pages">
                    <ul class="pagination mb-0">
                        <?php for ($number = 1; $number <= $totalPages; $number++): ?>
                            <li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="/customer/bookings.php?<?= e($queryForPage($number)) ?>"><?= e($number) ?></a></li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php CustomerLayout::end(); ?>
