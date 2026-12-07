<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminReportManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed.');
}

$errors = [];
$report = null;
$databaseUnavailable = false;
$periodValue = $_GET['period'] ?? 'this_month';
$startValue = $_GET['start'] ?? '';
$endValue = $_GET['end'] ?? '';
$period = is_string($periodValue) ? $periodValue : 'this_month';
$startInput = is_string($startValue) ? $startValue : '';
$endInput = is_string($endValue) ? $endValue : '';
$startDate = '';
$endDate = '';
try {
    [$startDate, $endDate, $period] = AdminReportManagement::resolveDates($periodValue, $startValue, $endValue);
    $report = AdminReportManagement::report($startDate, $endDate);
} catch (AdminReportManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
    try {
        [$startDate, $endDate, $period] = AdminReportManagement::resolveDates('this_month', '', '');
        $report = AdminReportManagement::report($startDate, $endDate);
    } catch (PDOException | RuntimeException $databaseException) {
        error_log('Administrator report fallback failed: ' . get_class($databaseException));
        http_response_code(503);
        $databaseUnavailable = true;
    }
} catch (PDOException | RuntimeException $exception) {
    error_log('Administrator reports could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Reports are temporarily unavailable.';
}

$bookingTotal = $report === null ? 0 : array_sum($report['bookings']);
$orderTotal = $report === null ? 0 : array_sum($report['orders']);
$processingOrders = $report === null ? 0 : (int) (
    $report['orders']['Washing']
    + $report['orders']['Drying']
    + $report['orders']['Folding']
    + $report['orders']['Dry Cleaning']
    + $report['orders']['Comforter Cleaning']
);

adminPageHeader('Reports', 'reports', $administrator);
?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach (array_unique($errors) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="admin-surface p-3 p-lg-4 mb-4">
    <form class="row g-2 align-items-end" method="get" action="/admin/reports.php">
        <div class="col-sm-4 col-lg-3"><label class="form-label" for="report-period">Date range</label><select class="form-select" id="report-period" name="period"><option value="today" <?= $period === 'today' ? 'selected' : '' ?>>Today</option><option value="this_week" <?= $period === 'this_week' ? 'selected' : '' ?>>This week</option><option value="this_month" <?= $period === 'this_month' ? 'selected' : '' ?>>This month</option><option value="custom" <?= $period === 'custom' ? 'selected' : '' ?>>Custom range</option></select></div>
        <div class="col-sm-3 col-lg-2"><label class="form-label" for="report-start">Start date</label><input class="form-control" id="report-start" name="start" type="date" value="<?= e($startInput) ?>" <?= $period === 'custom' ? 'required' : '' ?>></div>
        <div class="col-sm-3 col-lg-2"><label class="form-label" for="report-end">End date</label><input class="form-control" id="report-end" name="end" type="date" value="<?= e($endInput) ?>" <?= $period === 'custom' ? 'required' : '' ?>></div>
        <div class="col-sm-2"><button class="btn btn-primary w-100" type="submit">Apply</button></div>
        <?php if ($report !== null): ?><div class="col-12 small text-secondary">Reporting <?= e($startDate) ?> through <?= e($endDate) ?>.</div><?php endif; ?>
    </form>
</section>

<?php if ($databaseUnavailable): ?>
    <div class="alert alert-warning">Reports cannot be displayed until the database is available.</div>
<?php elseif ($report !== null): ?>
    <p class="small text-secondary">Bookings are grouped by creation date; orders and service use by received date; payments by paid date. Revenue excludes payments associated with cancelled or refunded orders.</p>
    <section class="row g-3 mb-4" aria-label="Report totals">
        <?php foreach ([
            ['Bookings', $bookingTotal],
            ['Laundry orders', $orderTotal],
            ['Orders being processed', $processingOrders],
            ['Payments received', (int) $report['payments']['payment_count']],
            ['Revenue', adminMoney($report['payments']['revenue'])],
            ['Outstanding balances', adminMoney($report['balances']['outstanding'])],
        ] as [$label, $value]): ?>
            <div class="col-6 col-md-4 col-xl-2"><article class="metric-card p-3"><div class="metric-label mb-2"><?= e($label) ?></div><div class="metric-value"><?= e(is_int($value) ? number_format($value) : $value) ?></div></article></div>
        <?php endforeach; ?>
    </section>
    <section class="row g-4">
        <div class="col-12 col-xl-6"><div class="admin-surface p-3 p-lg-4 h-100">
            <h2 class="h5">Booking reports</h2>
            <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Status</th><th>Bookings</th></tr></thead><tbody><?php foreach ($report['bookings'] as $status => $count): ?><tr><td><?= e($status) ?></td><td><?= e(number_format($count)) ?></td></tr><?php endforeach; ?></tbody></table></div>
        </div></div>
        <div class="col-12 col-xl-6"><div class="admin-surface p-3 p-lg-4 h-100">
            <h2 class="h5">Laundry order reports</h2>
            <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Status</th><th>Orders</th></tr></thead><tbody><?php foreach ($report['orders'] as $status => $count): ?><tr><td><?= e($status) ?></td><td><?= e(number_format($count)) ?></td></tr><?php endforeach; ?></tbody></table></div>
        </div></div>
        <div class="col-12 col-xl-6"><div class="admin-surface p-3 p-lg-4 h-100">
            <h2 class="h5">Payment status and balances</h2>
            <dl class="row mb-0">
                <dt class="col-8">Unpaid orders</dt><dd class="col-4 text-end"><?= e(number_format((int) $report['balances']['unpaid_orders'])) ?></dd>
                <dt class="col-8">Partially paid orders</dt><dd class="col-4 text-end"><?= e(number_format((int) $report['balances']['partial_orders'])) ?></dd>
                <dt class="col-8">Fully paid orders</dt><dd class="col-4 text-end"><?= e(number_format((int) $report['balances']['paid_orders'])) ?></dd>
                <dt class="col-8">Outstanding</dt><dd class="col-4 text-end"><?= e(adminMoney($report['balances']['outstanding'])) ?></dd>
            </dl>
            <h3 class="h6 mt-4">Payment method breakdown</h3>
            <?php if ($report['payment_methods'] === []): ?><p class="text-secondary mb-0">No qualifying payments in this date range.</p><?php else: ?>
                <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Method</th><th>Payments</th><th>Amount</th></tr></thead><tbody><?php foreach ($report['payment_methods'] as $method): ?><tr><td><?= e($method['payment_method']) ?></td><td><?= e(number_format((int) $method['payment_count'])) ?></td><td><?= e(adminMoney($method['amount'])) ?></td></tr><?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
        </div></div>
        <div class="col-12 col-xl-6"><div class="admin-surface p-3 p-lg-4 h-100">
            <h2 class="h5">Service usage</h2>
            <?php if ($report['services'] === []): ?><p class="text-secondary mb-0">No service usage recorded in this date range.</p><?php else: ?>
                <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Service snapshot</th><th>Orders</th><th>Lines</th><th>Quantity</th><th>Weight</th><th>Value</th></tr></thead><tbody>
                <?php foreach ($report['services'] as $service): ?><tr><td><?= e($service['service_name']) ?></td><td><?= e(number_format((int) $service['order_count'])) ?></td><td><?= e(number_format((int) $service['line_count'])) ?></td><td><?= e(number_format((int) $service['total_quantity'])) ?></td><td><?= e((string) $service['total_weight']) ?></td><td><?= e(adminMoney($service['line_total'])) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </div></div>
    </section>
<?php endif; ?>
<?php adminPageFooter(); ?>
