<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/StaffNotificationManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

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
$filter = 'all';
$page = 1;
$perPage = 20;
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

if (array_key_exists('filter', $filterSource)) {
    if (!is_string($filterSource['filter']) || !in_array($filterSource['filter'], ['all', 'unread', 'read'], true)) {
        $errors[] = 'Select a valid notification filter.';
    } else {
        $filter = $filterSource['filter'];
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfInput = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfInput) || !verifyCsrfToken($csrfInput)) {
        http_response_code(400);
        $errors[] = 'Your request could not be verified. Reload the page and try again.';
    } elseif ($errors === []) {
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'mark_read') {
                $notificationId = StaffNotificationManagement::validateNotificationId(
                    $_POST['notification_id'] ?? null
                );
                $updated = StaffNotificationManagement::markRead($notificationId, $user['id']);
                $_SESSION['staff_notifications_flash'] = $updated
                    ? 'Notification marked as read.'
                    : 'This notification was already read.';
            } elseif ($action === 'mark_all_read') {
                $updatedCount = StaffNotificationManagement::markAllRead($user['id']);
                $_SESSION['staff_notifications_flash'] = $updatedCount === 0
                    ? 'There are no unread notifications to mark as read.'
                    : 'Marked ' . number_format($updatedCount) . ' notification'
                        . ($updatedCount === 1 ? '' : 's') . ' as read.';
            } else {
                throw new StaffNotificationManagementException('Select a valid notification action.');
            }

            $returnParameters = [];
            if ($search !== '') {
                $returnParameters['search'] = $search;
            }
            if ($filter !== 'all') {
                $returnParameters['filter'] = $filter;
            }
            if ($page > 1) {
                $returnParameters['page'] = $page;
            }
            $returnUrl = '/staff/notifications.php';
            if ($returnParameters !== []) {
                $returnUrl .= '?' . http_build_query($returnParameters, '', '&', PHP_QUERY_RFC3986);
            }
            header('Location: ' . $returnUrl, true, 303);
            exit;
        } catch (StaffNotificationNotFoundException $exception) {
            http_response_code(404);
            $errors[] = $exception->getMessage();
        } catch (StaffNotificationManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Staff notification update failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Notifications could not be updated. Please try again later.';
        } catch (RuntimeException $exception) {
            error_log('Staff notification update failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'Notifications could not be updated. Please try again later.';
        }
    }
}

$successMessage = '';
if (isset($_SESSION['staff_notifications_flash']) && is_string($_SESSION['staff_notifications_flash'])) {
    $successMessage = $_SESSION['staff_notifications_flash'];
    unset($_SESSION['staff_notifications_flash']);
}

$filters = [
    'search' => $search,
    'filter' => $filter,
];
$summary = ['total' => 0, 'unread' => 0, 'read' => 0];
$totalRows = 0;
$totalPages = 1;
$notifications = [];
$dataUnavailable = false;

try {
    $summary = StaffNotificationManagement::summary($user['id']);
    $totalRows = StaffNotificationManagement::count($user['id'], $filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $notifications = StaffNotificationManagement::page(
        $user['id'],
        $filters,
        $perPage,
        ($page - 1) * $perPage
    );
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff notifications could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $dataUnavailable = true;
    $errors[] = 'Notifications are temporarily unavailable.';
}

$returnParameters = [];
if ($search !== '') {
    $returnParameters['search'] = $search;
}
if ($filter !== 'all') {
    $returnParameters['filter'] = $filter;
}
if ($page > 1) {
    $returnParameters['page'] = $page;
}

$pageUrl = static function (array $parameters): string {
    $url = '/staff/notifications.php';
    return $parameters === []
        ? $url
        : $url . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
};

$dashboardUrl = '/staff/dashboard.php';
$formatDateTime = static function (?string $value): string {
    if ($value === null || $value === '') {
        return 'Not recorded';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? 'Unavailable' : date('M j, Y g:i A', $timestamp);
};
$firstResult = $totalRows === 0 ? 0 : (($page - 1) * $perPage) + 1;
$lastResult = min($page * $perPage, $totalRows);

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Notifications | Hinlo Laundry Hub</title>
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
        .metric-label { color: var(--muted); font-size: .86rem; }
        .metric-value { font-size: 1.8rem; font-weight: 750; line-height: 1.2; }
        .notification-card { border: 1px solid #e6ebf1; border-radius: .9rem; }
        .notification-card.unread { border-left: 4px solid #0d6efd; }
        .notification-message { white-space: pre-wrap; overflow-wrap: anywhere; }
        @media (max-width: 575.98px) {
            .page-title { font-size: 1.45rem; }
            .topbar { border-radius: .75rem; }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('notifications'); ?>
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
            <p class="text-uppercase small fw-semibold text-secondary mb-1">Workspace</p>
            <h1 class="page-title h2 mb-1">Notifications</h1>
            <p class="text-secondary mb-0">Review updates addressed to your Staff account.</p>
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

    <section class="row g-3 mb-4" aria-label="Notification summary">
        <?php
        $metrics = [
            ['Total notifications', $summary['total'], 'bi-bell', 'primary'],
            ['Unread', $summary['unread'], 'bi-envelope', 'warning'],
            ['Read', $summary['read'], 'bi-envelope-open', 'success'],
        ];
        foreach ($metrics as [$label, $value, $icon, $color]):
        ?>
            <div class="col-6 col-xl-4">
                <article class="metric-card p-3 p-lg-4">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="metric-label mb-2"><?= e($label) ?></div>
                            <div class="metric-value"><?= e(number_format($value)) ?></div>
                        </div>
                        <span class="text-<?= e($color) ?> fs-4" aria-hidden="true"><i class="bi <?= e($icon) ?>"></i></span>
                    </div>
                </article>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="surface p-3 p-lg-4" aria-labelledby="notification-list-heading">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
            <div>
                <h2 class="h4 mb-1" id="notification-list-heading">Your notifications</h2>
                <p class="text-secondary small mb-0">Newest notifications appear first.</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <form method="get" action="/staff/notifications.php" class="row g-2">
                    <div class="col-sm">
                        <label class="visually-hidden" for="notification-search">Search notifications</label>
                        <input
                            class="form-control"
                            id="notification-search"
                            name="search"
                            type="search"
                            maxlength="200"
                            placeholder="Search title, message, or type"
                            value="<?= e($search) ?>"
                        >
                    </div>
                    <div class="col-sm-auto">
                        <label class="visually-hidden" for="notification-filter">Filter notifications</label>
                        <select class="form-select" id="notification-filter" name="filter">
                            <option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>All</option>
                            <option value="unread" <?= $filter === 'unread' ? 'selected' : '' ?>>Unread</option>
                            <option value="read" <?= $filter === 'read' ? 'selected' : '' ?>>Read</option>
                        </select>
                    </div>
                    <div class="col-sm-auto">
                        <button class="btn btn-primary w-100" type="submit">
                            <i class="bi bi-search me-1" aria-hidden="true"></i>Apply
                        </button>
                    </div>
                </form>
                <?php if ($summary['unread'] > 0): ?>
                    <form method="post" action="<?= e($pageUrl($returnParameters)) ?>" class="m-0">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="mark_all_read">
                        <button class="btn btn-outline-primary w-100" type="submit">
                            <i class="bi bi-check2-all me-1" aria-hidden="true"></i>Mark all as read
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($dataUnavailable): ?>
            <div class="alert alert-warning mb-0">Notifications cannot be displayed until the database is available.</div>
        <?php elseif ($notifications === []): ?>
            <div class="text-center py-5">
                <div class="fs-2 text-secondary mb-2" aria-hidden="true"><i class="bi bi-bell-slash"></i></div>
                <h3 class="h5"><?= $summary['total'] === 0 ? 'No notifications yet' : 'No notifications found' ?></h3>
                <p class="text-secondary mb-0">
                    <?= $summary['total'] === 0
                        ? 'Notifications addressed to your Staff account will appear here.'
                        : 'No notifications match the selected search and read status.' ?>
                </p>
            </div>
        <?php else: ?>
            <div class="d-flex flex-column gap-3">
                <?php foreach ($notifications as $notification): ?>
                    <?php $isUnread = (int) $notification['is_read'] === 0; ?>
                    <article class="notification-card <?= $isUnread ? 'unread' : '' ?> p-3 p-lg-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                            <div class="flex-grow-1">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                    <h3 class="h5 mb-0"><?= e($notification['title']) ?></h3>
                                    <?php if (trim((string) $notification['type']) !== ''): ?>
                                        <span class="badge text-bg-light border"><?= e($notification['type']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($isUnread): ?>
                                        <span class="badge text-bg-primary">Unread</span>
                                    <?php else: ?>
                                        <span class="badge text-bg-success">Read</span>
                                    <?php endif; ?>
                                </div>
                                <div class="notification-message text-body-secondary"><?= e($notification['message']) ?></div>
                                <div class="small text-secondary mt-3">
                                    <i class="bi bi-clock me-1" aria-hidden="true"></i>
                                    <?= e($formatDateTime($notification['created_at'])) ?>
                                    <?php if (!$isUnread && $notification['read_at'] !== null): ?>
                                        <span class="ms-2">Read <?= e($formatDateTime($notification['read_at'])) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($isUnread): ?>
                                <form method="post" action="<?= e($pageUrl($returnParameters)) ?>" class="m-0">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="mark_read">
                                    <input type="hidden" name="notification_id" value="<?= e($notification['id']) ?>">
                                    <button class="btn btn-sm btn-outline-primary" type="submit">
                                        <i class="bi bi-check2 me-1" aria-hidden="true"></i>Mark as read
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4" aria-label="Notification pagination">
                <span class="small text-secondary">
                    Showing <?= e(number_format($firstResult)) ?>–<?= e(number_format($lastResult)) ?> of <?= e(number_format($totalRows)) ?>
                </span>
                <ul class="pagination pagination-sm mb-0">
                    <?php
                    $previousParameters = $returnParameters;
                    $previousParameters['page'] = max(1, $page - 1);
                    $nextParameters = $returnParameters;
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
