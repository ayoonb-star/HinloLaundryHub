<?php

declare(strict_types=1);

function adminMoney(mixed $value): string
{
    $amount = (string) $value;
    if (preg_match('/^([0-9]+)(?:\.([0-9]{1,2}))?$/', $amount, $matches) !== 1) {
        throw new InvalidArgumentException('A valid database monetary value is required.');
    }

    $whole = ltrim($matches[1], '0');
    $whole = number_format((int) ($whole === '' ? '0' : $whole));
    $fraction = str_pad($matches[2] ?? '', 2, '0');

    return '$' . $whole . '.' . $fraction;
}

function adminPageHeader(string $title, string $activePage, array $administrator): void
{
    $links = [
        'dashboard' => ['Dashboard', '/admin/dashboard.php'],
        'customers' => ['Customers', '/admin/customers.php'],
        'staff' => ['Staff', '/admin/staff.php'],
        'services' => ['Services', '/admin/services.php'],
        'categories' => ['Categories', '/admin/categories.php'],
        'pricing' => ['Pricing', '/admin/pricing.php'],
        'fragrances' => ['Fragrances', '/admin/fragrances.php'],
        'reports' => ['Reports', '/admin/reports.php'],
        'settings' => ['Settings', '/admin/settings.php'],
        'activity_logs' => ['Activity Logs', '/admin/activity_logs.php'],
    ];
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($title) ?> | Hinlo Laundry Hub Admin</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            body { background: #f3f6fa; color: #17283f; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
            .admin-topbar, .admin-surface { background: #fff; border: 1px solid #e6ebf1; border-radius: 1rem; box-shadow: 0 8px 26px rgba(23, 40, 63, .045); }
            .admin-nav { display: flex; flex-wrap: wrap; gap: .25rem; }
            .admin-nav a { color: #43536b; text-decoration: none; padding: .4rem .65rem; border-radius: .5rem; }
            .admin-nav a:hover, .admin-nav a.active { background: #e8f2f5; color: #0c5965; }
            .metric-card { height: 100%; background: #fff; border: 1px solid #e6ebf1; border-radius: .9rem; }
            .metric-label { color: #748197; font-size: .86rem; }
            .metric-value { font-size: 1.65rem; font-weight: 750; line-height: 1.2; }
            .table > :not(caption) > * > * { vertical-align: middle; }
            @media (max-width: 575.98px) { .admin-title { font-size: 1.45rem; } }
        </style>
        <link href="/assets/css/system.css" rel="stylesheet">
    </head>
    <body>
    <header class="admin-topbar container-fluid p-3 p-lg-4 mt-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex align-items-center gap-3">
                <img class="admin-brand-logo" src="/assets/images/hinlo-laundry-hub-logo.png" alt="Hinlo Laundry Hub" width="136" height="70">
                <div>
                    <div class="fw-bold">Administrator workspace</div>
                    <div class="small text-secondary"><?= e($administrator['username']) ?></div>
                </div>
            </div>
            <form method="post" action="/authentication/logout.php" class="m-0">
                <?= csrfField() ?>
                <button class="btn btn-outline-danger btn-sm" type="submit">Log out</button>
            </form>
        </div>
        <nav class="admin-nav mt-3" aria-label="Administrator navigation">
            <?php foreach ($links as $key => [$label, $href]): ?>
                <a class="<?= $activePage === $key ? 'active fw-semibold' : '' ?>" href="<?= e($href) ?>" <?= $activePage === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </header>
    <main class="container-fluid px-3 px-lg-4 py-4">
        <h1 class="admin-title h2 mb-4"><?= e($title) ?></h1>
    <?php
}

function adminPageFooter(): void
{
    ?>
    </main>
    </body>
    </html>
    <?php
}
