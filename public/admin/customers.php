<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/AdminLayout.php';
require_once HINLO_APP_ROOT . '/app/core/AdminCustomerManagement.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$errors = [];
$success = '';
$perPage = 20;
$searchValue = $_GET['search'] ?? '';
$search = is_string($searchValue) ? trim($searchValue) : '';
$requestedPage = $_GET['page'] ?? '1';
$page = is_string($requestedPage) && preg_match('/^[1-9][0-9]{0,8}$/', $requestedPage) === 1
    ? (int) $requestedPage
    : 1;
$detailId = $_GET['id'] ?? null;
$customer = null;
$bookingHistory = [];
$orderHistory = [];
$paymentHistory = [];
$totalCustomers = 0;
$totalPages = 1;
$customers = [];
$databaseUnavailable = false;

if (strlen($search) > 200 || preg_match('/[\x00-\x1F\x7F]/', $search) === 1) {
    $errors[] = 'Search must be no more than 200 characters and contain no control characters.';
    $search = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        try {
            $action = $_POST['action'] ?? null;
            $customerId = $_POST['customer_id'] ?? null;
            if ($action === 'update_profile') {
                $changed = AdminCustomerManagement::updateProfile(
                    $customerId,
                    $_POST['username'] ?? null,
                    $_POST['email'] ?? null,
                    $_POST['first_name'] ?? null,
                    $_POST['last_name'] ?? null,
                    $_POST['phone'] ?? null,
                    $_POST['address'] ?? null,
                    $administrator['id']
                );
                $_SESSION['admin_customer_flash'] = $changed
                    ? 'Customer information updated.'
                    : 'No Customer profile changes were made.';
            } elseif ($action === 'set_status') {
                AdminCustomerManagement::setStatus(
                    $customerId,
                    $_POST['new_status'] ?? null,
                    $administrator['id']
                );
                $_SESSION['admin_customer_flash'] = 'Customer account status updated.';
            } else {
                throw new AdminCustomerManagementException('Select a valid Customer management action.');
            }

            $redirect = '/admin/customers.php';
            $redirectQuery = [];
            if (is_string($customerId) && $customerId !== '') {
                $redirectQuery['id'] = $customerId;
            }
            if ($search !== '') {
                $redirectQuery['search'] = $search;
            }
            if ($redirectQuery !== []) {
                $redirect .= '?' . http_build_query($redirectQuery, '', '&', PHP_QUERY_RFC3986);
            }
            header('Location: ' . $redirect, true, 303);
            exit;
        } catch (AdminCustomerManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                http_response_code(409);
                $errors[] = 'Username or email is already in use.';
            } else {
                error_log('Customer management database operation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'Customer management is temporarily unavailable.';
            }
        } catch (RuntimeException $exception) {
            error_log('Customer management operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Customer management is temporarily unavailable.';
        }
    }
}

if (isset($_SESSION['admin_customer_flash']) && is_string($_SESSION['admin_customer_flash'])) {
    $success = $_SESSION['admin_customer_flash'];
    unset($_SESSION['admin_customer_flash']);
}

try {
    if ($detailId !== null) {
        $customer = AdminCustomerManagement::details($detailId);
        $customerId = (string) $customer['id'];
        $bookingHistory = AdminCustomerManagement::bookingHistory($customerId);
        $orderHistory = AdminCustomerManagement::orderHistory($customerId);
        $paymentHistory = AdminCustomerManagement::paymentHistory($customerId);
    } else {
        $totalCustomers = AdminCustomerManagement::count($search);
        $totalPages = max(1, (int) ceil($totalCustomers / $perPage));
        $page = min($page, $totalPages);
        $customers = AdminCustomerManagement::page($search, $perPage, ($page - 1) * $perPage);
    }
} catch (AdminCustomerManagementException $exception) {
    http_response_code(404);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer records could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Customer information is temporarily unavailable.';
}

adminPageHeader('Customer Management', 'customers', $administrator);
?>
<?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach (array_unique($errors) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($customer !== null): ?>
    <?php
    $customerName = trim((string) $customer['first_name'] . ' ' . (string) $customer['last_name']);
    $backQuery = $search === '' ? '' : '?search=' . rawurlencode($search);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="h4 mb-0"><?= e($customerName !== '' ? $customerName : $customer['username']) ?></h2>
        <a class="btn btn-outline-secondary" href="/admin/customers.php<?= e($backQuery) ?>">Back to Customers</a>
    </div>
    <div class="row g-4">
        <div class="col-12 col-xl-5">
            <section class="admin-surface p-3 p-lg-4 mb-4">
                <h3 class="h5">Customer details</h3>
                <dl class="row mb-0">
                    <dt class="col-sm-5">Username</dt><dd class="col-sm-7"><?= e($customer['username']) ?></dd>
                    <dt class="col-sm-5">Email</dt><dd class="col-sm-7"><?= e($customer['email']) ?></dd>
                    <dt class="col-sm-5">Contact number</dt><dd class="col-sm-7"><?= e($customer['phone'] ?? 'Not provided') ?></dd>
                    <dt class="col-sm-5">Address</dt><dd class="col-sm-7"><?= e($customer['address'] ?? 'Not provided') ?></dd>
                    <dt class="col-sm-5">Account status</dt><dd class="col-sm-7"><?= e($customer['status']) ?></dd>
                    <dt class="col-sm-5">Created</dt><dd class="col-sm-7"><?= e($customer['created_at']) ?></dd>
                </dl>
            </section>
            <?php if ($customer['first_name'] !== null && $customer['last_name'] !== null): ?>
                <section class="admin-surface p-3 p-lg-4">
                    <h3 class="h5">Edit permitted information</h3>
                    <form method="post" action="/admin/customers.php?id=<?= e($customer['id']) ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_profile">
                        <input type="hidden" name="customer_id" value="<?= e($customer['id']) ?>">
                        <?php foreach ([
                            'username' => ['Username', $customer['username'], 50, 'text'],
                            'email' => ['Email', $customer['email'], 191, 'email'],
                            'first_name' => ['First name', $customer['first_name'], 100, 'text'],
                            'last_name' => ['Last name', $customer['last_name'], 100, 'text'],
                            'phone' => ['Contact number', $customer['phone'] ?? '', 30, 'tel'],
                            'address' => ['Address', $customer['address'] ?? '', 255, 'text'],
                        ] as $field => [$label, $value, $maxlength, $type]): ?>
                            <div class="mb-3">
                                <label class="form-label" for="customer_<?= e($field) ?>"><?= e($label) ?></label>
                                <input class="form-control" id="customer_<?= e($field) ?>" name="<?= e($field) ?>" type="<?= e($type) ?>" maxlength="<?= e($maxlength) ?>" value="<?= e($value) ?>" <?= in_array($field, ['username', 'email', 'first_name', 'last_name'], true) ? 'required' : '' ?>>
                            </div>
                        <?php endforeach; ?>
                        <button class="btn btn-primary" type="submit">Save Customer Information</button>
                    </form>
                </section>
            <?php else: ?>
                <div class="alert alert-warning">This account has no Customer profile to edit.</div>
            <?php endif; ?>
        </div>
        <div class="col-12 col-xl-7">
            <section class="admin-surface p-3 p-lg-4 mb-4">
                <h3 class="h5">Booking history</h3>
                <?php if ($bookingHistory === []): ?><p class="text-secondary mb-0">No bookings recorded.</p><?php else: ?>
                    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Reference</th><th>Slot</th><th>Categories</th><th>Status</th></tr></thead><tbody>
                    <?php foreach ($bookingHistory as $booking): ?><tr><td><?= e($booking['booking_number']) ?></td><td><?= e($booking['slot_date']) ?> · <?= e(PickupSchedule::formatWindow($booking['start_time'], $booking['end_time'])) ?></td><td><?= e($booking['item_summary'] ?? 'Not specified') ?></td><td><?= e($booking['status']) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
            <section class="admin-surface p-3 p-lg-4 mb-4">
                <h3 class="h5">Laundry order history</h3>
                <?php if ($orderHistory === []): ?><p class="text-secondary mb-0">No orders recorded.</p><?php else: ?>
                    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Reference</th><th>Received</th><th>Status</th><th>Payment</th><th>Total</th><th>Paid</th></tr></thead><tbody>
                    <?php foreach ($orderHistory as $order): ?><tr><td><?= e($order['order_number']) ?></td><td><?= e($order['received_at']) ?></td><td><?= e($order['status']) ?></td><td><?= e($order['payment_status']) ?></td><td><?= e(adminMoney($order['total_amount'])) ?></td><td><?= e(adminMoney($order['amount_paid'])) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
            <section class="admin-surface p-3 p-lg-4">
                <h3 class="h5">Payment history</h3>
                <?php if ($paymentHistory === []): ?><p class="text-secondary mb-0">No payments recorded.</p><?php else: ?>
                    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Payment</th><th>Order</th><th>Paid at</th><th>Method</th><th>Amount</th><th>Reference</th></tr></thead><tbody>
                    <?php foreach ($paymentHistory as $payment): ?><tr><td><?= e($payment['payment_number']) ?></td><td><?= e($payment['order_number']) ?></td><td><?= e($payment['paid_at']) ?></td><td><?= e($payment['payment_method']) ?></td><td><?= e(adminMoney($payment['amount'])) ?></td><td><?= e($payment['reference_number'] ?? '—') ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
        </div>
    </div>
<?php elseif (!$databaseUnavailable): ?>
    <section class="admin-surface p-3 p-lg-4">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
            <div><h2 class="h4 mb-1">Customers</h2><p class="text-secondary mb-0"><?= e(number_format($totalCustomers)) ?> account(s)</p></div>
            <form class="d-flex gap-2" method="get" action="/admin/customers.php">
                <label class="visually-hidden" for="customer-search">Search Customers</label>
                <input class="form-control" id="customer-search" type="search" name="search" maxlength="200" value="<?= e($search) ?>" placeholder="Name, username, email or phone">
                <button class="btn btn-primary" type="submit">Search</button>
            </form>
        </div>
        <?php if ($customers === []): ?>
            <div class="text-center text-secondary py-5"><h3 class="h5">No Customers found</h3><p class="mb-0">Customer accounts will appear here when present in the database.</p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table table-striped align-middle">
                <thead><tr><th>Name</th><th>Username</th><th>Email</th><th>Contact</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($customers as $row): ?>
                    <?php $name = trim((string) $row['first_name'] . ' ' . (string) $row['last_name']); ?>
                    <tr>
                        <td><?= e($name !== '' ? $name : 'Profile unavailable') ?></td>
                        <td><?= e($row['username']) ?></td>
                        <td><?= e($row['email']) ?></td>
                        <td><?= e($row['phone'] ?? '—') ?></td>
                        <td><span class="badge <?= $row['status'] === 'Active' ? 'text-bg-success' : ($row['status'] === 'Suspended' ? 'text-bg-warning' : 'text-bg-secondary') ?>"><?= e($row['status']) ?></span></td>
                        <td><?= e($row['created_at']) ?></td>
                        <td>
                            <a class="btn btn-sm btn-outline-primary mb-1" href="/admin/customers.php?id=<?= e($row['id']) ?><?= $search !== '' ? '&amp;search=' . rawurlencode($search) : '' ?>">Details</a>
                            <?php $nextStatus = $row['status'] === 'Active' ? 'Inactive' : 'Active'; ?>
                            <form method="post" action="/admin/customers.php<?= $search !== '' ? '?search=' . rawurlencode($search) : '' ?>" class="d-inline" onsubmit="return confirm('Change this Customer account status?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="set_status">
                                <input type="hidden" name="customer_id" value="<?= e($row['id']) ?>">
                                <input type="hidden" name="new_status" value="<?= e($nextStatus) ?>">
                                <button class="btn btn-sm <?= $nextStatus === 'Inactive' ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit"><?= $nextStatus === 'Inactive' ? 'Deactivate' : 'Activate' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Customer pages"><ul class="pagination mb-0">
                    <?php for ($number = 1; $number <= $totalPages; $number++): ?>
                        <?php $query = http_build_query(array_filter(['search' => $search, 'page' => $number], static fn ($value) => $value !== '')); ?>
                        <li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="/admin/customers.php?<?= e($query) ?>"><?= e($number) ?></a></li>
                    <?php endfor; ?>
                </ul></nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php adminPageFooter(); ?>
