<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Staff']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$pdo = null;
$profile = null;
try {
    $pdo = Database::connection();
    $profileQuery = $pdo->prepare(
        'SELECT sp.first_name, sp.last_name, u.username
         FROM users AS u
         LEFT JOIN staff_profiles AS sp ON sp.user_id = u.id
         WHERE u.id = ? AND u.role = ? AND u.status = ?
         LIMIT 1'
    );
    $profileQuery->execute([$user['id'], 'Staff', 'Active']);
    $profile = $profileQuery->fetch();
} catch (PDOException | RuntimeException $exception) {
    error_log('Staff dashboard profile could not be loaded: ' . get_class($exception));
}

$username = is_array($profile) ? (string) $profile['username'] : (string) $user['username'];
$profileName = is_array($profile)
    ? trim((string) $profile['first_name'] . ' ' . (string) $profile['last_name'])
    : '';
$displayName = $profileName !== '' ? $profileName : $username;
$nameParts = preg_split('/\s+/u', trim($displayName), -1, PREG_SPLIT_NO_EMPTY);
$initials = '';
if (is_array($nameParts)) {
    foreach (array_slice($nameParts, 0, 2) as $namePart) {
        $initials .= mb_strtoupper(mb_substr($namePart, 0, 1, 'UTF-8'), 'UTF-8');
    }
}
if ($initials === '') {
    $initials = 'S';
}

$fetchMetric = static function (string $metricName, string $sql, array $parameters = []) use (&$pdo): ?int {
    try {
        if (!$pdo instanceof PDO) {
            $pdo = Database::connection();
        }

        $query = $pdo->prepare($sql);
        $query->execute($parameters);
        $count = $query->fetchColumn();

        if ($count === false || !ctype_digit((string) $count)) {
            error_log('Staff dashboard metric returned an invalid count: ' . $metricName);
            return null;
        }

        return (int) $count;
    } catch (PDOException | RuntimeException $exception) {
        error_log('Staff dashboard metric is unavailable: ' . $metricName . ' (' . get_class($exception) . ')');
        return null;
    }
};

$metrics = [
    [
        'title' => "Today's Bookings",
        'value' => $fetchMetric(
            'today_bookings',
            'SELECT COUNT(*)
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             WHERE bs.slot_date = CURRENT_DATE() AND b.status IN (?, ?)',
            ['Pending', 'Confirmed']
        ),
        'description' => 'Pending or confirmed bookings scheduled for today.',
        'icon' => 'bi-calendar2-check',
        'color' => 'blue',
        'scope' => 'Today',
    ],
    [
        'title' => 'Pending Bookings',
        'value' => $fetchMetric(
            'pending_bookings',
            'SELECT COUNT(*) FROM bookings WHERE status = ?',
            ['Pending']
        ),
        'description' => 'Bookings awaiting confirmation.',
        'icon' => 'bi-hourglass-split',
        'color' => 'amber',
        'scope' => 'Current',
    ],
    [
        'title' => 'Orders Being Processed',
        'value' => $fetchMetric(
            'orders_in_process',
            'SELECT COUNT(*) FROM laundry_orders WHERE status IN (?, ?, ?, ?, ?)',
            ['Washing', 'Drying', 'Folding', 'Dry Cleaning', 'Comforter Cleaning']
        ),
        'description' => 'Orders in their applicable service processing stages.',
        'icon' => 'bi-arrow-repeat',
        'color' => 'teal',
        'scope' => 'Current',
    ],
    [
        'title' => 'Ready for Pick-Up',
        'value' => $fetchMetric(
            'ready_for_pickup',
            'SELECT COUNT(*) FROM laundry_orders WHERE status = ?',
            ['Ready for Pick-Up']
        ),
        'description' => 'Orders ready for customer collection.',
        'icon' => 'bi-bag-check',
        'color' => 'green',
        'scope' => 'Current',
    ],
    [
        'title' => 'Payments Recorded Today',
        'value' => $fetchMetric(
            'payments_today',
            'SELECT COUNT(*)
             FROM payments
             WHERE paid_at >= CURRENT_DATE()
               AND paid_at < DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY)'
        ),
        'description' => 'Payment entries recorded today.',
        'icon' => 'bi-credit-card',
        'color' => 'purple',
        'scope' => 'Today',
    ],
];

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Staff Dashboard | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root {
            --ink: #17283f;
            --muted: #748197;
            --sidebar: #12243a;
            --sidebar-muted: #a7b5c8;
            --surface: #ffffff;
            --page: #f3f6fa;
        }

        body {
            background: var(--page);
            color: var(--ink);
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
        }

        .app-sidebar {
            --bs-offcanvas-width: 278px;
            background: var(--sidebar);
            color: #fff;
        }

        .sidebar-brand {
            min-height: 76px;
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
            letter-spacing: .04em;
        }

        .sidebar-label {
            color: var(--sidebar-muted);
            font-size: .72rem;
            font-weight: 700;
            letter-spacing: .12em;
            text-transform: uppercase;
        }

        .app-sidebar .nav-link {
            align-items: center;
            border-radius: 10px;
            color: #e4ebf3;
            display: flex;
            gap: .8rem;
            min-height: 44px;
            padding: .65rem .8rem;
        }

        .app-sidebar .nav-link i {
            font-size: 1.05rem;
            text-align: center;
            width: 22px;
        }

        .app-sidebar .nav-link.active {
            background: #24415d;
            color: #fff;
        }

        .app-sidebar .nav-link.disabled {
            color: var(--sidebar-muted);
            opacity: .8;
        }

        .soon-badge {
            color: #cad5e2;
            font-size: .65rem;
            letter-spacing: .04em;
            margin-left: auto;
            text-transform: uppercase;
        }

        .sidebar-logout {
            background: transparent;
            border: 0;
            text-align: left;
            width: 100%;
        }

        .topbar {
            background: rgba(255, 255, 255, .94);
            border-bottom: 1px solid #e6ebf1;
            min-height: 76px;
            position: sticky;
            top: 0;
            z-index: 1020;
        }

        .page-content {
            max-width: 1500px;
        }

        .welcome-panel {
            background: linear-gradient(120deg, #173650, #236879);
            border: 0;
            border-radius: 18px;
            color: #fff;
            overflow: hidden;
            position: relative;
        }

        .welcome-panel::after {
            border: 1px solid rgba(255, 255, 255, .14);
            border-radius: 50%;
            content: "";
            height: 260px;
            position: absolute;
            right: -65px;
            top: -110px;
            width: 260px;
        }

        .welcome-panel .card-body {
            position: relative;
            z-index: 1;
        }

        .eyebrow {
            color: #b7d9de;
            font-size: .76rem;
            font-weight: 700;
            letter-spacing: .13em;
            text-transform: uppercase;
        }

        .profile-card,
        .metric-card {
            background: var(--surface);
            border: 1px solid #e8edf3;
            border-radius: 16px;
            box-shadow: 0 8px 24px rgba(27, 47, 72, .045);
        }

        .profile-avatar {
            align-items: center;
            background: #dceff0;
            border-radius: 16px;
            color: #17636c;
            display: flex;
            flex: 0 0 54px;
            font-size: 1.1rem;
            font-weight: 750;
            height: 54px;
            justify-content: center;
        }

        .profile-meta,
        .metric-description {
            color: var(--muted);
        }

        .metric-card {
            height: 100%;
            padding: 1.1rem;
        }

        .metric-icon {
            align-items: center;
            border-radius: 12px;
            display: flex;
            font-size: 1.15rem;
            height: 44px;
            justify-content: center;
            width: 44px;
        }

        .metric-icon.blue { background: #e8f0ff; color: #315eb8; }
        .metric-icon.amber { background: #fff4dc; color: #a66a00; }
        .metric-icon.teal { background: #def4f0; color: #167465; }
        .metric-icon.green { background: #e2f4e7; color: #287c42; }
        .metric-icon.purple { background: #f0e9ff; color: #6945a6; }

        .metric-value {
            color: var(--ink);
            font-size: clamp(1.7rem, 3vw, 2.2rem);
            font-weight: 750;
            letter-spacing: -.04em;
            line-height: 1.1;
        }

        .metric-unavailable {
            color: #8a5360;
            font-size: 1rem;
            letter-spacing: 0;
        }

        .section-heading {
            font-size: 1.05rem;
            font-weight: 700;
        }

        @media (min-width: 992px) {
            .app-sidebar {
                background-color: var(--sidebar) !important;
                flex: 0 0 278px;
                height: 100vh;
                position: sticky;
                top: 0;
                visibility: visible !important;
                width: 278px;
            }

            .app-sidebar .nav-link:not(.disabled):not(.active):hover,
            .app-sidebar .nav-link:not(.disabled):not(.active):focus-visible {
                background: #1a344f;
                color: #fff;
            }

            .app-sidebar .nav-link:focus-visible {
                outline: 3px solid #82d8e2;
                outline-offset: 2px;
            }

            .app-sidebar .offcanvas-body {
                overflow-y: auto;
            }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<div class="d-flex min-vh-100">
    <aside
        class="offcanvas-lg offcanvas-start app-sidebar"
        tabindex="-1"
        id="staffSidebar"
        aria-labelledby="staffSidebarLabel"
    >
        <div class="offcanvas-header d-lg-none border-bottom border-secondary-subtle">
            <h2 class="h6 mb-0" id="staffSidebarLabel">Hinlo Laundry Hub</h2>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close navigation"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="d-flex flex-column h-100 p-3">
                <div class="sidebar-brand d-flex align-items-center gap-3 px-2">
                    <div class="brand-mark" aria-hidden="true">HL</div>
                    <div>
                        <div class="fw-semibold">Hinlo Laundry Hub</div>
                        <small class="text-white-50">Staff workspace</small>
                    </div>
                </div>

                <nav class="mt-3" aria-label="Staff navigation">
                    <div class="sidebar-label px-2 mb-2">Workspace</div>
                    <ul class="nav flex-column gap-1">
                        <li class="nav-item">
                            <a class="nav-link active" href="/staff/dashboard.php" aria-current="page">
                                <i class="bi bi-grid-1x2-fill" aria-hidden="true"></i><span>Dashboard</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/bookings.php">
                                <i class="bi bi-calendar2-week" aria-hidden="true"></i><span>Booking Management</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/walk_in_orders.php">
                                <i class="bi bi-bag-plus" aria-hidden="true"></i><span>Walk-in Orders</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/laundry_queue.php">
                                <i class="bi bi-list-check" aria-hidden="true"></i><span>Laundry Queue</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/order_status.php">
                                <i class="bi bi-arrow-left-right" aria-hidden="true"></i><span>Order Status</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/payments.php">
                                <i class="bi bi-credit-card" aria-hidden="true"></i><span>Payments</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/pickup_release.php">
                                <i class="bi bi-bag-check" aria-hidden="true"></i><span>Pick-Up and Release</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/released_orders.php">
                                <i class="bi bi-clock-history" aria-hidden="true"></i><span>Released Orders</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/notifications.php">
                                <i class="bi bi-bell" aria-hidden="true"></i><span>Notifications</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" href="/staff/profile.php">
                                <i class="bi bi-person-circle" aria-hidden="true"></i><span>My Profile</span>
                            </a>
                        </li>
                    </ul>
                </nav>

                <div class="mt-auto pt-3 border-top border-secondary-subtle">
                    <form method="post" action="/authentication/logout.php">
                        <?= csrfField() ?>
                        <button class="nav-link sidebar-logout" type="submit">
                            <i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Logout</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </aside>

    <div class="flex-grow-1 min-vh-100">
        <header class="topbar d-flex align-items-center px-3 px-lg-4">
            <button
                class="btn btn-outline-secondary d-lg-none me-3"
                type="button"
                data-bs-toggle="offcanvas"
                data-bs-target="#staffSidebar"
                aria-controls="staffSidebar"
                aria-label="Open navigation"
            >
                <i class="bi bi-list fs-5" aria-hidden="true"></i>
            </button>
            <div class="d-lg-none fw-semibold me-auto">Staff Workspace</div>
            <div class="ms-auto d-flex align-items-center gap-3">
                <div class="d-none d-sm-block text-end">
                    <div class="fw-semibold small"><?= e($displayName) ?></div>
                    <div class="profile-meta small">@<?= e($username) ?></div>
                </div>
                <div class="profile-avatar" style="width: 42px; height: 42px; flex-basis: 42px;" aria-hidden="true">
                    <?= e($initials) ?>
                </div>
            </div>
        </header>

        <main class="page-content container-fluid px-3 px-md-4 px-xl-5 py-4 py-lg-5">
            <section class="card welcome-panel mb-4">
                <div class="card-body p-4 p-lg-5">
                    <div class="eyebrow mb-2">Staff Dashboard</div>
                    <h1 class="h2 fw-bold mb-2">Welcome back, <?= e($displayName) ?></h1>
                    <p class="mb-0 text-white-50">Here is your shop overview for today.</p>
                </div>
            </section>

            <section class="mb-4" aria-labelledby="overview-heading">
                <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                    <div>
                        <h2 class="section-heading mb-1" id="overview-heading">Operations Overview</h2>
                        <p class="profile-meta small mb-0">Live counts from the laundry management records.</p>
                    </div>
                    <div class="small profile-meta"><?= e(date('l, F j, Y')) ?></div>
                </div>

                <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-5 g-3">
                    <?php foreach ($metrics as $metric): ?>
                        <div class="col">
                            <article class="metric-card">
                                <div class="d-flex align-items-center justify-content-between mb-3">
                                    <div class="metric-icon <?= e($metric['color']) ?>" aria-hidden="true">
                                        <i class="bi <?= e($metric['icon']) ?>"></i>
                                    </div>
                                    <span class="small text-uppercase fw-semibold profile-meta"><?= e($metric['scope']) ?></span>
                                </div>
                                <h3 class="small fw-semibold mb-2"><?= e($metric['title']) ?></h3>
                                <?php if (is_int($metric['value'])): ?>
                                    <div class="metric-value mb-2"><?= e(number_format($metric['value'])) ?></div>
                                <?php else: ?>
                                    <div class="metric-value metric-unavailable mb-2">Unavailable</div>
                                <?php endif; ?>
                                <p class="metric-description small mb-0"><?= e($metric['description']) ?></p>
                            </article>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="profile-card p-3 p-md-4" aria-labelledby="profile-heading">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="profile-avatar" aria-hidden="true"><?= e($initials) ?></div>
                    <div class="flex-grow-1">
                        <h2 class="section-heading mb-1" id="profile-heading">Your Profile</h2>
                        <div class="fw-semibold"><?= e($displayName) ?></div>
                        <div class="profile-meta small">@<?= e($username) ?></div>
                    </div>
                    <span class="badge rounded-pill text-bg-info px-3 py-2">Staff</span>
                </div>
            </section>
        </main>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
