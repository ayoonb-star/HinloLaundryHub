<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffManagement.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$errors = [];
$flash = $_SESSION['staff_management_flash'] ?? null;
unset($_SESSION['staff_management_flash']);

$createValues = [
    'staff_name' => '',
    'username' => '',
    'email' => '',
];
$editValues = [
    'staff_id' => '',
    'staff_name' => '',
    'username' => '',
    'email' => '',
];

if ($requestMethod === 'POST') {
    $submittedAction = $_POST['action'] ?? null;

    if ($submittedAction === 'create') {
        foreach (['staff_name', 'username', 'email'] as $field) {
            $value = $_POST[$field] ?? null;
            if (is_string($value)) {
                $createValues[$field] = trim($value);
            }
        }
    }

    if ($submittedAction === 'update') {
        foreach (['staff_id', 'staff_name', 'username', 'email'] as $field) {
            $value = $_POST[$field] ?? null;
            if (is_string($value)) {
                $editValues[$field] = trim($value);
            }
        }
    }

    $submittedToken = $_POST['csrf_token'] ?? null;
    if (!is_string($submittedToken) || !verifyCsrfToken($submittedToken)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        $action = $submittedAction;
        $successMessage = null;
        $password = null;
        $passwordConfirmation = null;

        try {
            if (!is_string($action)) {
                throw new StaffManagementException('Select a valid Staff management action.');
            }

            switch ($action) {
                case 'create':
                    [$firstName, $lastName] = StaffManagement::splitStaffName($_POST['staff_name'] ?? null);
                    $username = StaffManagement::validateUsername($_POST['username'] ?? null);
                    $email = StaffManagement::validateEmail($_POST['email'] ?? null);
                    $password = $_POST['password'] ?? null;
                    $passwordConfirmation = $_POST['password_confirmation'] ?? null;
                    $password = StaffManagement::validatePassword($password, $passwordConfirmation);

                    StaffManagement::create(
                        $username,
                        $email,
                        $password,
                        $firstName,
                        $lastName,
                        $administrator['id']
                    );
                    $successMessage = 'Staff account created.';
                    break;

                case 'update':
                    $staffId = StaffManagement::validateStaffId($_POST['staff_id'] ?? null);
                    [$firstName, $lastName] = StaffManagement::splitStaffName($_POST['staff_name'] ?? null);
                    $username = StaffManagement::validateUsername($_POST['username'] ?? null);
                    $email = StaffManagement::validateEmail($_POST['email'] ?? null);

                    StaffManagement::update(
                        $staffId,
                        $username,
                        $email,
                        $firstName,
                        $lastName,
                        $administrator['id']
                    );
                    $successMessage = 'Staff information updated.';
                    break;

                case 'change_status':
                    $staffId = StaffManagement::validateStaffId($_POST['staff_id'] ?? null);
                    $newStatus = $_POST['new_status'] ?? null;
                    $confirmation = $_POST['confirm_status_change'] ?? null;

                    if (!is_string($newStatus)) {
                        throw new StaffManagementException('Select a valid Staff account status.');
                    }
                    if ($confirmation !== 'yes') {
                        throw new StaffManagementException('Confirm the status change before continuing.');
                    }

                    StaffManagement::changeStatus($staffId, $newStatus, $administrator['id']);
                    $successMessage = $newStatus === 'Inactive'
                        ? 'Staff account deactivated.'
                        : 'Staff account reactivated.';
                    break;

                case 'reset_password':
                    $staffId = StaffManagement::validateStaffId($_POST['staff_id'] ?? null);
                    $password = $_POST['password'] ?? null;
                    $passwordConfirmation = $_POST['password_confirmation'] ?? null;
                    $password = StaffManagement::validatePassword($password, $passwordConfirmation);

                    StaffManagement::resetPassword($staffId, $password, $administrator['id']);
                    $successMessage = 'Staff password reset.';
                    break;

                default:
                    throw new StaffManagementException('Select a valid Staff management action.');
            }
        } catch (StaffManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            if ($driverCode === 1062) {
                http_response_code(409);
                $errors[] = 'Username, email, or employee number is already in use.';
            } else {
                error_log('Staff management database operation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'Staff management is temporarily unavailable. Please try again later.';
            }
        } catch (RuntimeException $exception) {
            error_log('Staff management operation failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Staff management is temporarily unavailable. Please try again later.';
        } finally {
            unset($password, $passwordConfirmation);
        }

        if ($successMessage !== null && $errors === []) {
            $_SESSION['staff_management_flash'] = $successMessage;
            header('Location: /admin/staff.php', true, 303);
            exit;
        }
    }
}

$search = '';
$searchValue = $_GET['search'] ?? '';
if (is_string($searchValue)) {
    $search = trim($searchValue);
}
if (
    strlen($search) > 191
    || preg_match('/[\x00-\x1F\x7F]/', $search) === 1
) {
    $search = '';
    $errors[] = 'Search must be no more than 191 characters and contain no control characters.';
}

$requestedPage = $_GET['page'] ?? '1';
$pageNumber = is_string($requestedPage) && ctype_digit($requestedPage)
    ? max(1, (int) $requestedPage)
    : 1;
$perPage = 20;
$totalStaff = 0;
$totalPages = 1;
$staffRows = [];
$databaseUnavailable = false;

try {
    $totalStaff = StaffManagement::count($search);
    $totalPages = max(1, (int) ceil($totalStaff / $perPage));
    $pageNumber = min($pageNumber, $totalPages);
    $staffRows = StaffManagement::page($search, $perPage, ($pageNumber - 1) * $perPage);
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff management could not load Staff records: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Staff management is temporarily unavailable. Please try again later.';
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Staff Management | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
<main class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h1 class="h3 mb-1">Staff Management</h1>
            <p class="text-secondary mb-0">Manage Staff accounts and access.</p>
        </div>
        <a class="btn btn-outline-secondary" href="/admin/dashboard.php">Administrator Dashboard</a>
    </div>
    <nav class="nav nav-pills flex-wrap gap-1 mb-4" aria-label="Administrator navigation">
        <a class="nav-link" href="/admin/dashboard.php">Dashboard</a>
        <a class="nav-link" href="/admin/customers.php">Customers</a>
        <a class="nav-link active" aria-current="page" href="/admin/staff.php">Staff</a>
        <a class="nav-link" href="/admin/services.php">Services</a>
        <a class="nav-link" href="/admin/categories.php">Categories</a>
        <a class="nav-link" href="/admin/pricing.php">Pricing</a>
        <a class="nav-link" href="/admin/fragrances.php">Fragrances</a>
        <a class="nav-link" href="/admin/reports.php">Reports</a>
        <a class="nav-link" href="/admin/settings.php">Settings</a>
        <a class="nav-link" href="/admin/activity_logs.php">Activity Logs</a>
    </nav>

    <?php if (is_string($flash) && $flash !== ''): ?>
        <div class="alert alert-success" role="status"><?= e($flash) ?></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!$databaseUnavailable): ?>
        <section class="card mb-4" aria-labelledby="create-staff-heading">
            <div class="card-body">
                <h2 class="h5" id="create-staff-heading">Create Staff Account</h2>
                <p class="text-secondary">An employee number is generated automatically.</p>
                <form method="post" action="/admin/staff.php" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="create">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="staff_name" class="form-label">Staff name</label>
                            <input
                                type="text"
                                class="form-control"
                                id="staff_name"
                                name="staff_name"
                                value="<?= e($createValues['staff_name']) ?>"
                                maxlength="201"
                                autocomplete="name"
                                required
                            >
                            <div class="form-text">Enter a first name and last name.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="username" class="form-label">Username</label>
                            <input
                                type="text"
                                class="form-control"
                                id="username"
                                name="username"
                                value="<?= e($createValues['username']) ?>"
                                maxlength="50"
                                autocomplete="off"
                                required
                            >
                        </div>
                        <div class="col-md-6">
                            <label for="email" class="form-label">Email</label>
                            <input
                                type="email"
                                class="form-control"
                                id="email"
                                name="email"
                                value="<?= e($createValues['email']) ?>"
                                maxlength="191"
                                autocomplete="off"
                                required
                            >
                        </div>
                        <div class="col-md-6">
                            <label for="password" class="form-label">Password</label>
                            <input
                                type="password"
                                class="form-control"
                                id="password"
                                name="password"
                                minlength="12"
                                maxlength="72"
                                autocomplete="new-password"
                                required
                            >
                        </div>
                        <div class="col-md-6">
                            <label for="password_confirmation" class="form-label">Confirm password</label>
                            <input
                                type="password"
                                class="form-control"
                                id="password_confirmation"
                                name="password_confirmation"
                                minlength="12"
                                maxlength="72"
                                autocomplete="new-password"
                                required
                            >
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary mt-3">Create Staff Account</button>
                </form>
            </div>
        </section>

        <section aria-labelledby="staff-list-heading">
            <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
                <div>
                    <h2 class="h5 mb-1" id="staff-list-heading">Staff Accounts</h2>
                    <p class="text-secondary mb-0"><?= e($totalStaff) ?> account(s)</p>
                </div>
                <form class="d-flex gap-2" method="get" action="/admin/staff.php">
                    <label class="visually-hidden" for="staff-search">Search username or email</label>
                    <input
                        type="search"
                        class="form-control"
                        id="staff-search"
                        name="search"
                        value="<?= e($search) ?>"
                        maxlength="191"
                        placeholder="Search username or email"
                    >
                    <button type="submit" class="btn btn-outline-primary">Search</button>
                </form>
            </div>

            <?php if ($staffRows === []): ?>
                <p class="text-secondary">No Staff accounts found.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead>
                        <tr>
                            <th scope="col">Staff name</th>
                            <th scope="col">Username</th>
                            <th scope="col">Email</th>
                            <th scope="col">Status</th>
                            <th scope="col">Created</th>
                            <th scope="col">Actions</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($staffRows as $staff): ?>
                            <?php
                            $staffId = (string) $staff['id'];
                            $currentName = trim((string) $staff['first_name'] . ' ' . (string) $staff['last_name']);
                            $editName = $editValues['staff_id'] === $staffId
                                ? $editValues['staff_name']
                                : $currentName;
                            $editUsername = $editValues['staff_id'] === $staffId
                                ? $editValues['username']
                                : (string) $staff['username'];
                            $editEmail = $editValues['staff_id'] === $staffId
                                ? $editValues['email']
                                : (string) $staff['email'];
                            $statusClasses = [
                                'Active' => 'text-bg-success',
                                'Inactive' => 'text-bg-secondary',
                                'Suspended' => 'text-bg-warning',
                            ];
                            $statusClass = $statusClasses[$staff['status']] ?? 'text-bg-secondary';
                            ?>
                            <tr>
                                <td>
                                    <?php if ($currentName !== ''): ?>
                                        <?= e($currentName) ?>
                                    <?php else: ?>
                                        <span class="text-secondary">Profile name unavailable</span>
                                    <?php endif; ?>
                                    <?php if (is_string($staff['employee_number'])): ?>
                                        <small class="d-block text-secondary"><?= e($staff['employee_number']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($staff['username']) ?></td>
                                <td><?= e($staff['email']) ?></td>
                                <td><span class="badge <?= e($statusClass) ?>"><?= e($staff['status']) ?></span></td>
                                <td><?= e($staff['created_at']) ?></td>
                                <td>
                                    <details class="mb-2">
                                        <summary>Edit information</summary>
                                        <form method="post" action="/admin/staff.php" class="border rounded p-3 mt-2">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="update">
                                            <input type="hidden" name="staff_id" value="<?= e($staffId) ?>">
                                            <div class="mb-2">
                                                <label class="form-label" for="staff_name_<?= e($staffId) ?>">Staff name</label>
                                                <input
                                                    type="text"
                                                    class="form-control"
                                                    id="staff_name_<?= e($staffId) ?>"
                                                    name="staff_name"
                                                    value="<?= e($editName) ?>"
                                                    maxlength="201"
                                                    required
                                                >
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label" for="username_<?= e($staffId) ?>">Username</label>
                                                <input
                                                    type="text"
                                                    class="form-control"
                                                    id="username_<?= e($staffId) ?>"
                                                    name="username"
                                                    value="<?= e($editUsername) ?>"
                                                    maxlength="50"
                                                    required
                                                >
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label" for="email_<?= e($staffId) ?>">Email</label>
                                                <input
                                                    type="email"
                                                    class="form-control"
                                                    id="email_<?= e($staffId) ?>"
                                                    name="email"
                                                    value="<?= e($editEmail) ?>"
                                                    maxlength="191"
                                                    required
                                                >
                                            </div>
                                            <button type="submit" class="btn btn-sm btn-primary">Save changes</button>
                                        </form>
                                    </details>

                                    <details class="mb-2">
                                        <summary>Reset password</summary>
                                        <form method="post" action="/admin/staff.php" class="border rounded p-3 mt-2">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="reset_password">
                                            <input type="hidden" name="staff_id" value="<?= e($staffId) ?>">
                                            <div class="mb-2">
                                                <label class="form-label" for="new_password_<?= e($staffId) ?>">New password</label>
                                                <input
                                                    type="password"
                                                    class="form-control"
                                                    id="new_password_<?= e($staffId) ?>"
                                                    name="password"
                                                    minlength="12"
                                                    maxlength="72"
                                                    autocomplete="new-password"
                                                    required
                                                >
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label" for="confirm_password_<?= e($staffId) ?>">Confirm password</label>
                                                <input
                                                    type="password"
                                                    class="form-control"
                                                    id="confirm_password_<?= e($staffId) ?>"
                                                    name="password_confirmation"
                                                    minlength="12"
                                                    maxlength="72"
                                                    autocomplete="new-password"
                                                    required
                                                >
                                            </div>
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Set new password</button>
                                        </form>
                                    </details>

                                    <?php if ($staff['status'] === 'Active' || $staff['status'] === 'Inactive'): ?>
                                        <?php
                                        $newStatus = $staff['status'] === 'Active' ? 'Inactive' : 'Active';
                                        $statusAction = $newStatus === 'Inactive' ? 'deactivate' : 'reactivate';
                                        ?>
                                        <form
                                            method="post"
                                            action="/admin/staff.php"
                                            onsubmit="return confirm('Confirm that you want to <?= e($statusAction) ?> this Staff account.');"
                                        >
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="change_status">
                                            <input type="hidden" name="staff_id" value="<?= e($staffId) ?>">
                                            <input type="hidden" name="new_status" value="<?= e($newStatus) ?>">
                                            <div class="form-check mb-2">
                                                <input
                                                    class="form-check-input"
                                                    type="checkbox"
                                                    id="confirm_status_<?= e($staffId) ?>"
                                                    name="confirm_status_change"
                                                    value="yes"
                                                    required
                                                >
                                                <label class="form-check-label" for="confirm_status_<?= e($staffId) ?>">
                                                    Confirm <?= e($statusAction) ?>
                                                </label>
                                            </div>
                                            <button
                                                type="submit"
                                                class="btn btn-sm <?= $newStatus === 'Inactive' ? 'btn-outline-danger' : 'btn-outline-success' ?>"
                                            >
                                                <?= $newStatus === 'Inactive' ? 'Deactivate' : 'Reactivate' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav aria-label="Staff account pages">
                        <ul class="pagination">
                            <?php for ($page = 1; $page <= $totalPages; $page++): ?>
                                <?php $pageQuery = http_build_query(['search' => $search, 'page' => $page]); ?>
                                <li class="page-item <?= $page === $pageNumber ? 'active' : '' ?>">
                                    <a class="page-link" href="/admin/staff.php?<?= e($pageQuery) ?>">
                                        <?= e($page) ?>
                                    </a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
