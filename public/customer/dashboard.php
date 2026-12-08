<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerLayout.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerPortalManagement.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerNotificationManagement.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerManagement.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerBookingManagement.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Customer']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$dataUnavailable = false;
$summary = null;
$recentBookings = [];
$recentOrders = [];
$notificationSummary = null;
$profile = null;
$bookingCatalog = null;
$availableSlots = [];
$catalogUnavailable = false;
$slotsUnavailable = false;
try {
    $summary = CustomerPortalManagement::dashboardSummary($user['id']);
    $recentBookings = CustomerPortalManagement::recentBookings($user['id']);
    $recentOrders = CustomerPortalManagement::recentOrders($user['id']);
    $notificationSummary = CustomerNotificationManagement::summary($user['id']);
    $profile = CustomerManagement::profile($user['id']);
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer dashboard data could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $dataUnavailable = true;
}

try {
    $bookingCatalog = CustomerBookingManagement::catalog();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer dashboard service catalog could not be loaded: ' . get_class($exception));
    $catalogUnavailable = true;
}

try {
    $availableSlots = CustomerBookingManagement::availableSlots();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer dashboard drop-off slots could not be loaded: ' . get_class($exception));
    $slotsUnavailable = true;
}

$displayName = $profile === null
    ? (string) $user['username']
    : trim((string) $profile['first_name'] . ' ' . (string) $profile['last_name']);
if ($displayName === '') {
    $displayName = (string) $user['username'];
}

$dashboardServices = [];
if (is_array($bookingCatalog)) {
    foreach ($bookingCatalog['services'] as $service) {
        $pricingMode = (string) $service['pricing_mode'];
        $rate = $bookingCatalog['general_rates'][(string) $service['id']] ?? null;
        if (!in_array($pricingMode, ['PerKilogram', 'PerPiece'], true) || !is_array($rate)) {
            continue;
        }

        $description = trim((string) ($service['description'] ?? ''));
        if ($description === '') {
            $description = $pricingMode === 'PerKilogram'
                ? 'A weight-based service with a database-configured rate per kilogram.'
                : 'An item-based service with a database-configured rate per piece.';
        }

        $dashboardServices[] = [
            'service' => $service,
            'unit_price' => (string) $rate['unit_price'],
            'unit' => $pricingMode === 'PerKilogram' ? 'kg' : 'item',
            'description' => $description,
        ];
    }
}

CustomerLayout::start(
    $user,
    'dashboard',
    'Customer Dashboard',
    'Welcome, ' . $displayName . '. Manage your drop-off bookings and follow your laundry.'
);
?>
<section class="customer-hero mb-4" aria-labelledby="customer-hero-heading">
    <div class="customer-hero-copy">
        <span class="customer-eyebrow">HINLO LAUNDRY HUB</span>
        <p class="customer-hero-welcome">Welcome back, <?= e($displayName) ?></p>
        <h1 id="customer-hero-heading">Your Laundry, Our Care.</h1>
        <p>Book your laundry service easily and track every step of the process.</p>
        <a class="btn customer-button-primary" href="/customer/booking.php">Book Your Laundry</a>
    </div>
    <div class="customer-hero-art" aria-hidden="true">
        <svg viewBox="0 0 220 180" focusable="false">
            <path class="hero-art-spark" d="M37 38v16m-8-8h16M178 30v12m-6-6h12"/>
            <path class="hero-art-cloth" d="m60 50 23-10 18 10 18-10 23 10-10 22-10-5v65H80V67l-10 5-10-22Z"/>
            <path class="hero-art-fold" d="M80 91c15 8 34 8 52 0M80 113c15 8 34 8 52 0"/>
            <path class="hero-art-ground" d="M42 145h136"/>
            <circle class="hero-art-dot" cx="48" cy="90" r="4"/>
            <circle class="hero-art-dot" cx="174" cy="76" r="3"/>
        </svg>
    </div>
    <div class="customer-hero-slot">
        <span class="customer-hero-slot-label">Next available drop-off</span>
        <?php if ($slotsUnavailable): ?>
            <strong>Currently unavailable</strong>
            <span>Please check again shortly.</span>
        <?php elseif ($availableSlots === []): ?>
            <strong>No open slots</strong>
            <span>Check back for a future time.</span>
        <?php else: ?>
            <?php $nextSlot = $availableSlots[0]; ?>
            <strong><?= e(date('D, M j', strtotime((string) $nextSlot['slot_date']))) ?></strong>
            <span><?= e(PickupSchedule::formatWindow((string) $nextSlot['start_time'], (string) $nextSlot['end_time'])) ?></span>
            <span class="customer-slot-capacity"><?= e($nextSlot['remaining_capacity']) ?> spots remaining</span>
        <?php endif; ?>
    </div>
</section>

<section class="customer-service-section mb-5" aria-labelledby="booking-options-heading">
    <div class="customer-section-heading">
        <div>
            <span class="customer-eyebrow">CHOOSE WHAT YOU NEED</span>
            <h2 id="booking-options-heading">Laundry services</h2>
            <p>Choose a laundry process, see its configured rate, and start a drop-off booking.</p>
        </div>
        <a class="customer-text-link" href="/customer/booking.php">View booking form <span aria-hidden="true">→</span></a>
    </div>

    <?php if ($catalogUnavailable): ?>
        <div class="alert alert-warning" role="status">Service rates are temporarily unavailable. Please try again later.</div>
    <?php elseif ($dashboardServices === []): ?>
        <div class="customer-empty-state">
            <h3>No services available right now</h3>
            <p>There are no active services with current online booking prices at the moment.</p>
        </div>
    <?php else: ?>
        <div class="row g-3 g-xl-4">
            <?php foreach ($dashboardServices as $serviceCard): ?>
                <?php $service = $serviceCard['service']; ?>
                <div class="col-md-6 col-xl-3">
                    <article class="customer-service-card h-100">
                        <div class="customer-service-card-top">
                            <span class="customer-service-icon" aria-hidden="true">
                                <svg viewBox="0 0 40 40" focusable="false">
                                    <path d="M10 5h20a2 2 0 0 1 2 2v26a2 2 0 0 1-2 2H10a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z"/>
                                    <path d="M9 11h22"/>
                                    <circle cx="20" cy="23" r="7"/>
                                    <path d="m24.5 18.5 3-3"/>
                                </svg>
                            </span>
                            <span class="customer-service-unit"><?= $serviceCard['unit'] === 'kg' ? 'Per kg' : 'Per item' ?></span>
                        </div>
                        <h3><?= e($service['customer_label']) ?></h3>
                        <p class="customer-service-description"><?= e($serviceCard['description']) ?></p>
                        <div class="customer-service-rate">
                            <span>Current rate</span>
                            <strong>₱<?= e($serviceCard['unit_price']) ?><small> / <?= e($serviceCard['unit']) ?></small></strong>
                        </div>
                        <a class="btn customer-button-outline w-100" href="/customer/booking.php?service_id=<?= e($service['id']) ?>">Book this service</a>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="customer-service-disclaimer">Prices are loaded from active general database rates. Other packages appear after their own service and rate are configured; no package price is inferred. The server recalculates the estimate before confirmation.</p>
    <?php endif; ?>
</section>

<?php if ($dataUnavailable): ?>
    <div class="alert alert-danger" role="alert">Dashboard information is temporarily unavailable. Please try again later.</div>
<?php else: ?>
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="customer-stat-card h-100">
                <span class="customer-stat-label">Active bookings</span>
                <strong><?= e($summary['bookings']['pending'] + $summary['bookings']['confirmed']) ?></strong>
                <span class="customer-stat-footnote"><?= e($summary['bookings']['pending']) ?> pending · <?= e($summary['bookings']['confirmed']) ?> confirmed</span>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="customer-stat-card h-100">
                <span class="customer-stat-label">Orders in process</span>
                <strong><?= e($summary['orders']['processing']) ?></strong>
                <span class="customer-stat-footnote">Across washing, drying, and folding</span>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <a class="customer-stat-card customer-stat-link h-100" href="/customer/order_tracking.php?status=Ready%20for%20Pick-Up">
                <span class="customer-stat-label">Ready for pick-up</span>
                <strong><?= e($summary['orders']['ready']) ?></strong>
                <span class="customer-stat-footnote">View ready orders <span aria-hidden="true">→</span></span>
            </a>
        </div>
        <div class="col-6 col-lg-3">
            <a class="customer-stat-card customer-stat-link h-100" href="/customer/notifications.php?filter=unread">
                <span class="customer-stat-label">Unread notifications</span>
                <strong><?= e($notificationSummary['unread']) ?></strong>
                <span class="customer-stat-footnote">View notifications <span aria-hidden="true">→</span></span>
            </a>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2 mb-4">
        <a class="btn btn-primary" href="/customer/booking.php">Book a drop-off</a>
        <a class="btn btn-outline-primary" href="/customer/bookings.php">Booking history</a>
        <a class="btn btn-outline-primary" href="/customer/order_tracking.php">Track laundry</a>
        <a class="btn btn-outline-primary" href="/customer/payment_history.php">Payment history</a>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <section class="card border-0 shadow-sm h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                        <h2 class="h5 mb-0">Recent bookings</h2>
                        <a href="/customer/bookings.php">View all</a>
                    </div>
                    <?php if ($recentBookings === []): ?>
                        <p class="text-secondary mb-0">You do not have any bookings yet. Choose a drop-off slot to get started.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>Reference</th><th>Drop-off</th><th>Preferred pick-up</th><th>Status</th></tr></thead>
                                <tbody>
                                    <?php foreach ($recentBookings as $booking): ?>
                                        <tr>
                                            <td><a href="/customer/bookings.php?view=<?= e($booking['id']) ?>"><?= e($booking['booking_number']) ?></a></td>
                                            <td><?= e($booking['slot_date']) ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($booking['start_time'], $booking['end_time'])) ?></span></td>
                                            <td><?= e($booking['preferred_pickup_date'] ?? 'Not recorded') ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($booking['preferred_pickup_start_time'] ?? null, $booking['preferred_pickup_end_time'] ?? null)) ?></span></td>
                                            <td><?= e($booking['status']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
        <div class="col-lg-6">
            <section class="card border-0 shadow-sm h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                        <h2 class="h5 mb-0">Recent laundry orders</h2>
                        <a href="/customer/order_tracking.php">Track all</a>
                    </div>
                    <?php if ($recentOrders === []): ?>
                        <p class="text-secondary mb-0">Laundry orders created by Staff for your account will appear here.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>Order</th><th>Received</th><th>Preferred pick-up</th><th>Status</th></tr></thead>
                                <tbody>
                                    <?php foreach ($recentOrders as $order): ?>
                                        <tr>
                                            <td><a href="/customer/order_tracking.php?view=<?= e($order['id']) ?>"><?= e($order['order_number']) ?></a></td>
                                            <td><?= e($order['received_at']) ?></td>
                                            <td><?= e($order['preferred_pickup_date'] ?? 'Not recorded') ?><br><span class="small text-secondary"><?= e(PickupSchedule::formatWindow($order['preferred_pickup_start_time'] ?? null, $order['preferred_pickup_end_time'] ?? null)) ?></span></td>
                                            <td><?= e($order['status']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
<?php endif; ?>
<?php CustomerLayout::end(); ?>
