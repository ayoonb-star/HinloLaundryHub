<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/AdminLayout.php';
require_once HINLO_APP_ROOT . '/app/core/AdminDashboardManagement.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$summary = null;
$recentBookings = [];
$recentOrders = [];
$recentPayments = [];
$dashboardError = false;
try {
    $summary = AdminDashboardManagement::summary();
    $recentBookings = AdminDashboardManagement::recentBookings();
    $recentOrders = AdminDashboardManagement::recentOrders();
    $recentPayments = AdminDashboardManagement::recentPayments();
} catch (PDOException | RuntimeException $exception) {
    error_log('Administrator dashboard data could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $dashboardError = true;
}

$metrics = $summary === null ? [] : [
    ['Total Customers', $summary['total_customers'], false],
    ['Total Staff', $summary['total_staff'], false],
    ['Total Bookings', $summary['total_bookings'], false],
    ['Pending Bookings', $summary['pending_bookings'], false],
    ['Laundry Orders', $summary['total_orders'], false],
    ['Being Processed', $summary['processing_orders'], false],
    ['Ready for Pick-Up', $summary['ready_orders'], false],
    ['Total Payments', $summary['total_payments'], false],
    ["Today's Revenue", $summary['revenue_today'], true],
    ['Outstanding Balances', $summary['outstanding_balance'], true],
];

adminPageHeader('Dashboard', 'dashboard', $administrator);
?>
<p class="text-secondary mb-4">Live operational and financial overview, <?= e($administrator['username']) ?>.</p>

<?php if ($dashboardError): ?>
    <div class="alert alert-danger" role="alert">Dashboard information is temporarily unavailable.</div>
<?php else: ?>
    <section class="row g-3 mb-4" aria-label="Dashboard statistics">
        <?php foreach ($metrics as [$label, $value, $money]): ?>
            <div class="col-6 col-md-4 col-xl-3 col-xxl">
                <article class="metric-card p-3">
                    <div class="metric-label mb-2"><?= e($label) ?></div>
                    <div class="metric-value"><?= e($money ? adminMoney($value) : number_format((int) $value)) ?></div>
                </article>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="row g-4">
        <div class="col-12 col-xl-6">
            <div class="admin-surface p-3 p-lg-4 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0">Recent bookings</h2>
                    <a href="/admin/reports.php?section=bookings">Booking reports</a>
                </div>
                <?php if ($recentBookings === []): ?>
                    <p class="text-secondary mb-0">No bookings recorded.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Reference</th><th>Customer</th><th>Slot</th><th>Status</th></tr></thead>
                            <tbody>
                            <?php foreach ($recentBookings as $booking): ?>
                                <?php $customerName = trim((string) $booking['first_name'] . ' ' . (string) $booking['last_name']); ?>
                                <tr>
                                    <td><?= e($booking['booking_number']) ?></td>
                                    <td><?= e($customerName !== '' ? $customerName : $booking['username']) ?></td>
                                    <td><?= e($booking['slot_date']) ?> · <?= e(PickupSchedule::formatWindow($booking['start_time'], $booking['end_time'])) ?></td>
                                    <td><?= e($booking['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-12 col-xl-6">
            <div class="admin-surface p-3 p-lg-4 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0">Recent laundry orders</h2>
                    <a href="/admin/reports.php?section=orders">Order reports</a>
                </div>
                <?php if ($recentOrders === []): ?>
                    <p class="text-secondary mb-0">No laundry orders recorded.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Reference</th><th>Customer</th><th>Status</th><th>Total</th></tr></thead>
                            <tbody>
                            <?php foreach ($recentOrders as $order): ?>
                                <?php $customerName = trim((string) $order['first_name'] . ' ' . (string) $order['last_name']); ?>
                                <tr>
                                    <td><?= e($order['order_number']) ?></td>
                                    <td><?= e($order['customer_id'] === null ? 'Walk-in' : ($customerName !== '' ? $customerName : $order['username'])) ?></td>
                                    <td><?= e($order['status']) ?></td>
                                    <td><?= e(adminMoney($order['total_amount'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-12">
            <div class="admin-surface p-3 p-lg-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0">Recent payments</h2>
                    <a href="/admin/reports.php?section=payments">Payment reports</a>
                </div>
                <?php if ($recentPayments === []): ?>
                    <p class="text-secondary mb-0">No payments recorded.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Payment</th><th>Order</th><th>Method</th><th>Paid</th><th>Amount</th><th>Recorded by</th></tr></thead>
                            <tbody>
                            <?php foreach ($recentPayments as $payment): ?>
                                <tr>
                                    <td><?= e($payment['payment_number']) ?></td>
                                    <td><?= e($payment['order_number']) ?></td>
                                    <td><?= e($payment['payment_method']) ?></td>
                                    <td><?= e($payment['paid_at']) ?></td>
                                    <td><?= e(adminMoney($payment['amount'])) ?></td>
                                    <td><?= e($payment['recorded_by'] ?? 'Unassigned') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php endif; ?>
<?php adminPageFooter(); ?>
