<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerPortalManagement.php';
require_once dirname(__DIR__, 2) . '/app/core/CustomerLayout.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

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

$page = 1;
$perPage = 10;
$totalRows = 0;
$totalPages = 1;
$summary = null;
$payments = [];
$errors = [];

try {
    if (isset($_GET['page'])) {
        if (!is_string($_GET['page']) || preg_match('/^[1-9][0-9]{0,8}$/', $_GET['page']) !== 1) {
            throw new CustomerPortalManagementException('Select a valid results page.');
        }
        $page = (int) $_GET['page'];
    }

    $summary = CustomerPortalManagement::paymentSummary($user['id']);
    $totalRows = CustomerPortalManagement::paymentCount($user['id']);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $payments = CustomerPortalManagement::paymentPage(
        $user['id'],
        $perPage,
        ($page - 1) * $perPage
    );
} catch (CustomerPortalManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer payment history could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $errors[] = 'Payment history is temporarily unavailable.';
}

CustomerLayout::start($user, 'payments', 'Payment History', 'Review payments recorded by Staff and balances calculated from your actual orders.');
?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if ($summary !== null): ?>
    <div class="row g-3 mb-4">
        <div class="col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-secondary">Payments recorded</div><div class="h3 mb-0"><?= e($summary['payment_count']) ?></div></div></div></div>
        <div class="col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-secondary">Total paid</div><div class="h3 mb-0">PHP <?= e($summary['total_paid']) ?></div></div></div></div>
        <div class="col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body"><div class="small text-secondary">Remaining balance</div><div class="h3 mb-0">PHP <?= e($summary['remaining_balance']) ?></div></div></div></div>
    </div>
<?php endif; ?>

<section class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5 mb-3">Recorded payments</h2>
        <?php if ($summary === null): ?>
            <p class="text-secondary mb-0">Payment history could not be loaded.</p>
        <?php elseif ($payments === []): ?>
            <div class="text-center py-4">
                <h3 class="h6">No payments recorded</h3>
                <p class="text-secondary mb-0">Payments are recorded manually by Staff at the laundry shop. Online payment is not available.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Payment</th><th>Order</th><th>Amount</th><th>Method and date</th><th>Order payment status</th><th>Balance</th></tr></thead>
                    <tbody>
                        <?php foreach ($payments as $payment): ?>
                            <tr>
                                <td>
                                    <?= e($payment['payment_number']) ?>
                                    <?php if ($payment['reference_number'] !== null && $payment['reference_number'] !== ''): ?>
                                        <div class="small text-secondary">Reference: <?= e($payment['reference_number']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="/customer/order_tracking.php?view=<?= e($payment['order_id'] ?? '') ?>"><?= e($payment['order_number']) ?></a>
                                    <div class="small text-secondary">Order total: PHP <?= e($payment['order_total']) ?></div>
                                </td>
                                <td>PHP <?= e($payment['amount']) ?></td>
                                <td><?= e($payment['payment_method']) ?><br><span class="small text-secondary"><?= e($payment['paid_at']) ?></span></td>
                                <td><?= e($payment['payment_status']) ?></td>
                                <td>
                                    PHP <?= e($payment['remaining_balance']) ?>
                                    <div class="small text-secondary">Paid to date: PHP <?= e($payment['total_paid']) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Payment history pages">
                    <ul class="pagination mb-0">
                        <?php for ($number = 1; $number <= $totalPages; $number++): ?>
                            <li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="/customer/payment_history.php<?= $number > 1 ? '?page=' . $number : '' ?>"><?= e($number) ?></a></li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<p class="small text-secondary mt-3 mb-0">Balances are calculated as each order total minus payments recorded in the database; no online payment is initiated from this page.</p>
<?php CustomerLayout::end(); ?>
