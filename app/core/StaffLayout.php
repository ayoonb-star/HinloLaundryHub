<?php

declare(strict_types=1);

final class StaffLayout
{
    private const NAVIGATION = [
        'dashboard' => ['Dashboard', '/staff/dashboard.php', 'bi-grid-1x2-fill'],
        'bookings' => ['Booking Management', '/staff/bookings.php', 'bi-calendar2-week'],
        'walk_in_orders' => ['Walk-in Orders', '/staff/walk_in_orders.php', 'bi-bag-plus'],
        'laundry_queue' => ['Laundry Queue', '/staff/laundry_queue.php', 'bi-list-check'],
        'order_status' => ['Order Status', '/staff/order_status.php', 'bi-arrow-left-right'],
        'payments' => ['Payments', '/staff/payments.php', 'bi-credit-card'],
        'pickup_release' => ['Pick-Up and Release', '/staff/pickup_release.php', 'bi-bag-check'],
        'released_orders' => ['Released Orders', '/staff/released_orders.php', 'bi-clock-history'],
        'notifications' => ['Notifications', '/staff/notifications.php', 'bi-bell'],
        'profile' => ['My Profile', '/staff/profile.php', 'bi-person-circle'],
    ];

    public static function start(string $activePage, bool $showMobileToggle = true): void
    {
        if (!array_key_exists($activePage, self::NAVIGATION)) {
            throw new InvalidArgumentException('A valid Staff navigation page is required.');
        }
        ?>
<div class="staff-layout d-flex min-vh-100">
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
                        <?php foreach (self::NAVIGATION as $key => [$label, $href, $icon]): ?>
                            <?php $isActive = $key === $activePage; ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $isActive ? ' active' : '' ?>" href="<?= e($href) ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
                                    <i class="bi <?= e($icon) ?>" aria-hidden="true"></i><span><?= e($label) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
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

    <div class="staff-layout-content flex-grow-1 min-vh-100">
        <?php if ($showMobileToggle): ?>
            <button
                class="btn btn-outline-secondary d-lg-none staff-sidebar-toggle"
                type="button"
                data-bs-toggle="offcanvas"
                data-bs-target="#staffSidebar"
                aria-controls="staffSidebar"
                aria-label="Open navigation"
            >
                <i class="bi bi-list fs-5" aria-hidden="true"></i>
            </button>
        <?php endif; ?>
<?php
    }

    public static function end(): void
    {
        ?>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php
    }
}
