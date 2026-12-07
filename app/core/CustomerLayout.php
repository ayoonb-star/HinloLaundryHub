<?php

declare(strict_types=1);

final class CustomerLayout
{
    private const NAVIGATION = [
        'dashboard' => ['Dashboard', '/customer/dashboard.php'],
        'booking' => ['New Booking', '/customer/booking.php'],
        'bookings' => ['Booking History', '/customer/bookings.php'],
        'orders' => ['Order Tracking', '/customer/order_tracking.php'],
        'payments' => ['Payment History', '/customer/payment_history.php'],
        'notifications' => ['Notifications', '/customer/notifications.php'],
        'profile' => ['My Profile', '/customer/profile.php'],
    ];

    public static function start(array $user, string $active, string $title, string $description): void
    {
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> | Hinlo Laundry Hub</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/css/customer.css" rel="stylesheet">
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body class="customer-body">
<nav class="customer-site-header" aria-label="Customer navigation">
    <div class="customer-nav-inner">
        <a class="customer-brand" href="/customer/dashboard.php" aria-label="Hinlo Laundry Hub home">
            <span class="customer-brand-mark" aria-hidden="true">
                <img src="/assets/images/hinlo-laundry-hub-logo.png" alt="">
            </span>
            <span class="customer-brand-copy">
                <span class="customer-brand-tagline">Laundry care, made simple</span>
            </span>
        </a>

        <button class="customer-nav-toggle" type="button" aria-controls="customer-navigation" aria-expanded="false" aria-label="Open customer menu">
            <span></span><span></span><span></span>
        </button>

        <div class="customer-nav-panel" id="customer-navigation">
            <ul class="customer-nav-links">
                <?php foreach (self::NAVIGATION as $key => [$label, $href]): ?>
                    <li>
                        <a class="customer-nav-link<?= $active === $key ? ' is-active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?> href="<?= e($href) ?>"><?= e($label) ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>

            <details class="customer-account-menu">
                <summary>
                    <span class="customer-account-avatar" aria-hidden="true">
                        <?= e(strtoupper(substr((string) $user['username'], 0, 1))) ?>
                    </span>
                    <span class="customer-account-username"><?= e($user['username']) ?></span>
                    <svg class="customer-account-chevron" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                        <path d="m3 6 5 5 5-5"/>
                    </svg>
                </summary>
                <div class="customer-account-popover">
                    <span class="customer-account-label">Signed in as</span>
                    <strong><?= e($user['username']) ?></strong>
                    <a href="/customer/profile.php">My Profile</a>
                    <form method="post" action="/authentication/logout.php">
                        <?= csrfField() ?>
                        <button type="submit">Log out</button>
                    </form>
                </div>
            </details>
        </div>
    </div>
</nav>
<main class="customer-main container py-4">
    <?php if ($active !== 'dashboard'): ?>
        <header class="customer-page-header">
            <h1><?= e($title) ?></h1>
            <?php if ($description !== ''): ?>
                <p><?= e($description) ?></p>
            <?php endif; ?>
        </header>
    <?php endif; ?>
<?php
    }

    public static function end(): void
    {
        ?>
</main>
<script src="/assets/js/customer-layout.js" defer></script>
</body>
</html>
<?php
    }
}
