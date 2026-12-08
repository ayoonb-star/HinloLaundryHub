<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/StaffLayout.php';
require_once HINLO_APP_ROOT . '/app/core/WalkInOrderManagement.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Staff']);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$nonceSessionKey = 'walk_in_order_form_nonces';
$issuedNonces = $_SESSION[$nonceSessionKey] ?? [];
if (!is_array($issuedNonces)) {
    $issuedNonces = [];
}
foreach ($issuedNonces as $issuedToken => $issuedAt) {
    if (
        !is_string($issuedToken)
        || !is_int($issuedAt)
        || $issuedAt < time() - 1800
    ) {
        unset($issuedNonces[$issuedToken]);
    }
}

$errors = [];
$customerSearch = '';
if (array_key_exists('customer_search', $_GET)) {
    if (!is_string($_GET['customer_search'])) {
        $errors[] = 'Enter a valid customer search.';
    } else {
        $customerSearch = trim($_GET['customer_search']);
        if (mb_strlen($customerSearch, 'UTF-8') > 100) {
            $errors[] = 'Customer searches must be 100 characters or fewer.';
            $customerSearch = mb_substr($customerSearch, 0, 100, 'UTF-8');
        }
    }
}

$oldCustomerId = '';
$oldCustomerName = '';
$oldPreferredPickupDate = '';
$oldPreferredPickupWindowId = '';
$oldItems = [['service_id' => '', 'fragrance_id' => '', 'measure' => '']];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCustomerId = $_POST['customer_id'] ?? null;
    if (is_string($postedCustomerId)) {
        $oldCustomerId = $postedCustomerId;
    }
    $postedCustomerName = $_POST['customer_name'] ?? null;
    if (is_string($postedCustomerName)) {
        $oldCustomerName = $postedCustomerName;
    }
    $postedPreferredPickupDate = $_POST['preferred_pickup_date'] ?? null;
    if (is_string($postedPreferredPickupDate)) {
        $oldPreferredPickupDate = $postedPreferredPickupDate;
    }
    $postedPreferredPickupWindowId = $_POST['preferred_pickup_slot_type_id'] ?? null;
    if (is_string($postedPreferredPickupWindowId)) {
        $oldPreferredPickupWindowId = $postedPreferredPickupWindowId;
    }

    $postedItems = $_POST['items'] ?? null;
    if (is_array($postedItems) && $postedItems !== []) {
        $oldItems = array_values(array_slice($postedItems, 0, 20, true));
    }

    $csrfInput = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfInput) || !verifyCsrfToken($csrfInput)) {
        http_response_code(400);
        $errors[] = 'Your request could not be verified. Reload the page and try again.';
    } elseif ($errors === []) {
        $submittedNonce = $_POST['form_nonce'] ?? null;
        $matchedNonce = null;
        if (is_string($submittedNonce) && preg_match('/^[a-f0-9]{64}$/', $submittedNonce) === 1) {
            foreach ($issuedNonces as $knownNonce => $issuedAt) {
                if (hash_equals($knownNonce, $submittedNonce)) {
                    $matchedNonce = $knownNonce;
                    break;
                }
            }
        }

        if ($matchedNonce === null) {
            http_response_code(409);
            $errors[] = 'This order form has already been submitted or expired. Review the details and submit the refreshed form.';
        } else {
            unset($issuedNonces[$matchedNonce]);
            $_SESSION[$nonceSessionKey] = $issuedNonces;

            try {
                $result = WalkInOrderManagement::createOrder(
                    $_POST['customer_id'] ?? null,
                    $_POST['customer_name'] ?? null,
                    $_POST['preferred_pickup_date'] ?? null,
                    $_POST['preferred_pickup_slot_type_id'] ?? null,
                    $user['id'],
                    $_POST['items'] ?? null
                );
                $_SESSION['walk_in_order_flash'] = $result;

                $returnUrl = '/staff/walk_in_orders.php';
                if ($customerSearch !== '') {
                    $returnUrl .= '?' . http_build_query(
                        ['customer_search' => $customerSearch],
                        '',
                        '&',
                        PHP_QUERY_RFC3986
                    );
                }

                header('Location: ' . $returnUrl, true, 303);
                exit;
            } catch (WalkInOrderException $exception) {
                http_response_code(422);
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Walk-in order creation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'The order could not be created. No order was saved; please review the details and try again.';
            } catch (RuntimeException $exception) {
                error_log('Walk-in order creation failed: ' . get_class($exception));
                http_response_code(503);
                $errors[] = 'The order could not be created. No order was saved; please try again later.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$flash = $_SESSION['walk_in_order_flash'] ?? null;
if (!is_array($flash)) {
    $flash = null;
} else {
    unset($_SESSION['walk_in_order_flash']);
}

$catalog = ['services' => [], 'prices' => [], 'fragrances' => []];
$pickupSchedule = [
    'windows' => [],
    'date' => '',
    'is_morning' => false,
    'minimum_date' => '',
];
$customerResults = [];
$catalogUnavailable = false;
try {
    $catalog = WalkInOrderManagement::catalog();
    $pickupSchedule = WalkInOrderManagement::pickupScheduleOptions();
    if (mb_strlen($customerSearch, 'UTF-8') >= 2 && $errors === []) {
        $customerResults = WalkInOrderManagement::findCustomers($customerSearch);
    }
} catch (PDOException | RuntimeException $exception) {
    error_log('Walk-in order form data could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $catalogUnavailable = true;
    $errors[] = 'Customer and catalog data are temporarily unavailable.';
}

$selectedCustomer = null;
foreach ($customerResults as $customer) {
    if ((string) $customer['id'] === $oldCustomerId) {
        $selectedCustomer = $customer;
        break;
    }
}
if (
    $selectedCustomer === null
    && preg_match('/^[1-9][0-9]{0,19}$/', $oldCustomerId) === 1
    && (strlen($oldCustomerId) < 20 || strcmp($oldCustomerId, '18446744073709551615') <= 0)
) {
    try {
        $selectedCustomer = WalkInOrderManagement::findCustomer($oldCustomerId);
    } catch (PDOException | RuntimeException $exception) {
        error_log('Walk-in selected customer could not be reloaded: ' . get_class($exception));
        $catalogUnavailable = true;
        $errors[] = 'The selected Customer could not be reloaded.';
    }
}
$customerOptions = $customerResults;
if (
    $selectedCustomer !== null
    && !in_array((string) $selectedCustomer['id'], array_map(
        static fn (array $customer): string => (string) $customer['id'],
        $customerOptions
    ), true)
) {
    $customerOptions[] = $selectedCustomer;
}

$availableServices = WalkInOrderManagement::availableServices($catalog);
$priceMap = [];
foreach ($availableServices as $serviceOption) {
    $priceMap[(string) $serviceOption['id']] = [
        'pricing_mode' => $serviceOption['pricing_mode'],
        'unit_price' => $serviceOption['unit_price'],
    ];
}
$priceMapJson = json_encode(
    $priceMap,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
);

asort($issuedNonces);
while (count($issuedNonces) >= 10) {
    $oldestNonce = array_key_first($issuedNonces);
    if ($oldestNonce === null) {
        break;
    }
    unset($issuedNonces[$oldestNonce]);
}
$formNonce = bin2hex(random_bytes(32));
$issuedNonces[$formNonce] = time();
$_SESSION[$nonceSessionKey] = $issuedNonces;

$searchUrl = '/staff/walk_in_orders.php';
$postParameters = [];
if ($customerSearch !== '') {
    $postParameters['customer_search'] = $customerSearch;
}
$postUrl = $searchUrl;
if ($postParameters !== []) {
    $postUrl .= '?' . http_build_query($postParameters, '', '&', PHP_QUERY_RFC3986);
}

$selectedCustomerName = '';
$selectedCustomerPhone = '';
if ($selectedCustomer !== null) {
    $selectedCustomerName = trim((string) $selectedCustomer['first_name'] . ' ' . (string) $selectedCustomer['last_name']);
    $selectedCustomerPhone = (string) ($selectedCustomer['phone'] ?? '');
}
$customerNameInput = $selectedCustomer !== null ? $selectedCustomerName : $oldCustomerName;

$renderOrderItem = static function (string $index, array $oldItem = []) use ($availableServices, $catalog): void {
    $selectedServiceId = is_string($oldItem['service_id'] ?? null) ? $oldItem['service_id'] : '';
    $selectedFragranceId = is_string($oldItem['fragrance_id'] ?? null) ? $oldItem['fragrance_id'] : '';
    $measure = is_string($oldItem['measure'] ?? null) ? $oldItem['measure'] : '';
    $selectedService = null;
    foreach ($availableServices as $serviceOption) {
        if ((string) $serviceOption['id'] === $selectedServiceId) {
            $selectedService = $serviceOption;
            break;
        }
    }
    $mode = $selectedService['pricing_mode'] ?? '';
    $measureLabel = $mode === 'PerPiece' ? 'Quantity (items)' : 'Actual weight (kg)';
    $step = $mode === 'PerPiece' ? '1' : '0.01';
    $minimum = $mode === 'PerPiece' ? '1' : '0.01';
    ?>
    <article class="order-item card border-0 shadow-sm mb-3" data-order-item>
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 mb-0">Laundry item <span data-item-number></span></h3>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-remove-item aria-label="Remove item">
                    <i class="bi bi-trash3 me-1" aria-hidden="true"></i>Remove
                </button>
            </div>
            <div class="row g-3">
                <div class="col-12 col-md-6 col-xl-3">
                    <label class="form-label" for="service-<?= e($index) ?>">Laundry service</label>
                    <select class="form-select" id="service-<?= e($index) ?>" name="items[<?= e($index) ?>][service_id]" required>
                        <option value="">Select service</option>
                        <?php foreach ($availableServices as $serviceOption): ?>
                            <option
                                value="<?= e($serviceOption['id']) ?>"
                                data-pricing-mode="<?= e($serviceOption['pricing_mode']) ?>"
                                <?= $selectedServiceId === (string) $serviceOption['id'] ? 'selected' : '' ?>
                            >
                                <?= e($serviceOption['name']) ?> · ₱<?= e($serviceOption['unit_price']) ?>
                                <?= $serviceOption['pricing_mode'] === 'PerKilogram' ? '/kg' : '/item' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-6 col-xl-2">
                    <label class="form-label" for="measure-<?= e($index) ?>" data-unit-label><?= e($measureLabel) ?></label>
                    <input
                        class="form-control"
                        type="number"
                        id="measure-<?= e($index) ?>"
                        name="items[<?= e($index) ?>][measure]"
                        min="<?= e($minimum) ?>"
                        step="<?= e($step) ?>"
                        value="<?= e($measure) ?>"
                        placeholder="<?= $mode === 'PerPiece' ? 'e.g. 3' : 'e.g. 2.50' ?>"
                        required
                    >
                </div>
                <div class="col-12 col-md-6 col-xl-2">
                    <label class="form-label" for="fragrance-<?= e($index) ?>">Fragrance <span class="text-secondary">(optional)</span></label>
                    <select class="form-select" id="fragrance-<?= e($index) ?>" name="items[<?= e($index) ?>][fragrance_id]">
                        <option value="">No Fragrance</option>
                        <?php foreach ($catalog['fragrances'] as $fragrance): ?>
                            <option value="<?= e($fragrance['id']) ?>" <?= $selectedFragranceId === (string) $fragrance['id'] ? 'selected' : '' ?>>
                                <?= e($fragrance['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-xl-2 d-flex flex-column justify-content-end">
                    <div class="small text-secondary">Line estimate</div>
                    <div class="fw-semibold" data-line-estimate aria-live="polite">—</div>
                </div>
                <div class="col-12">
                    <div class="form-text" data-item-price-status aria-live="polite">
                        Select a service and enter its weight or item quantity.
                    </div>
                </div>
            </div>
        </div>
    </article>
    <?php
};

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Walk-in Orders | Hinlo Laundry Hub</title>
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
        @media (max-width: 575.98px) {
            .page-title { font-size: 1.45rem; }
            .topbar { border-radius: .75rem; }
        }
    </style>
    <link href="/assets/css/system.css" rel="stylesheet">
</head>
<body>
<?php StaffLayout::start('walk_in_orders'); ?>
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
            <a class="btn btn-outline-secondary btn-sm" href="/staff/dashboard.php">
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

    <div class="mb-4">
        <p class="text-uppercase small fw-semibold text-secondary mb-1">Order intake</p>
        <h1 class="page-title h2 mb-1">Walk-in Orders</h1>
        <p class="text-secondary mb-0">Create a laundry order for a customer visiting the shop without an online booking.</p>
    </div>

    <?php if (is_array($flash)): ?>
        <div class="alert alert-success" role="status">
            Walk-in order <strong><?= e($flash['order_number'] ?? '') ?></strong>
            for <strong><?= e($flash['customer_name'] ?? '') ?></strong> was created.
            Order total: <strong>₱<?= e($flash['total_amount'] ?? '') ?></strong>.
            Customer's requested pick-up: <strong><?= e($flash['preferred_pickup_date'] ?? '') ?> · <?= e($flash['preferred_pickup_time_range'] ?? 'Time not recorded') ?></strong> (subject to Staff confirmation).
            Its status is Received and its payment status is Unpaid.
        </div>
    <?php endif; ?>

    <?php foreach (array_unique($errors) as $error): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php endforeach; ?>

    <div class="alert alert-info" role="note">
        Enter the walk-in customer's name directly, or optionally link an existing active Customer account. The order will start at Received and be automatically accepted for processing. This form does not create customer accounts or bookings, and it does not record payment.
    </div>

    <?php if (!$catalogUnavailable && $catalog['fragrances'] === []): ?>
        <div class="alert alert-light border" role="note">
            No active fragrances are configured. Fragrance is optional.
        </div>
    <?php endif; ?>

    <?php if (!$catalogUnavailable && $availableServices === []): ?>
        <div class="alert alert-warning" role="alert">
            No supported Walk-in services have an active current general price. Unconfigured services are unavailable.
        </div>
    <?php endif; ?>

    <?php if ($catalogUnavailable): ?>
        <div class="alert alert-warning" role="alert">Customer and catalog data could not be loaded. Order creation is unavailable.</div>
    <?php endif; ?>
    <?php if (!$catalogUnavailable && $pickupSchedule['windows'] === []): ?>
        <div class="alert alert-warning" role="alert">Pick-up time windows are unavailable. Order creation is disabled until the shop schedule can be loaded.</div>
    <?php endif; ?>

    <section class="surface p-3 p-lg-4 mb-4" aria-labelledby="customer-search-heading">
        <div class="mb-3">
            <h2 class="h5 mb-1" id="customer-search-heading">Find an existing customer</h2>
            <p class="small text-secondary mb-0">Search by name, username, or phone. Only active Customer accounts with profiles are listed.</p>
        </div>
        <form method="get" action="/staff/walk_in_orders.php" class="row g-2 align-items-end">
            <div class="col-12 col-md-8 col-lg-9">
                <label class="form-label" for="customer-search">Customer search</label>
                <input class="form-control" type="search" id="customer-search" name="customer_search"
                       value="<?= e($customerSearch) ?>" maxlength="100" minlength="2"
                       placeholder="Enter at least 2 characters">
            </div>
            <div class="col-12 col-md-4 col-lg-3 d-flex gap-2">
                <button class="btn btn-primary flex-grow-1" type="submit">
                    <i class="bi bi-search me-1" aria-hidden="true"></i>Find customer
                </button>
                <a class="btn btn-outline-secondary" href="/staff/walk_in_orders.php" aria-label="Clear customer search" title="Clear search">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </a>
            </div>
        </form>
        <?php if ($customerSearch !== '' && mb_strlen($customerSearch, 'UTF-8') < 2): ?>
            <div class="form-text mt-2">Enter at least two characters to search.</div>
        <?php elseif ($customerSearch !== '' && $customerOptions === [] && $errors === []): ?>
            <div class="form-text mt-2">No active Customer account matched that search.</div>
        <?php elseif ($customerOptions !== []): ?>
            <div class="form-text mt-2"><?= e(count($customerOptions)) ?> matching customer<?= count($customerOptions) === 1 ? '' : 's' ?> available for selection.</div>
        <?php endif; ?>
    </section>

    <form
        method="post"
        action="<?= e($postUrl) ?>"
        id="walk-in-order-form"
        data-pickup-schedule
        data-dropoff-date="<?= e($pickupSchedule['date']) ?>"
        data-morning-dropoff="<?= $pickupSchedule['is_morning'] ? 'true' : 'false' ?>"
        novalidate
    >
        <?= csrfField() ?>
        <input type="hidden" name="form_nonce" value="<?= e($formNonce) ?>">

        <section class="surface p-3 p-lg-4 mb-4" aria-labelledby="create-order-heading">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-4">
                <div>
                    <h2 class="h4 mb-1" id="create-order-heading">Create Walk-in Order</h2>
                    <p class="small text-secondary mb-0">Enter the customer's name and add one or more priced laundry services.</p>
                </div>
                <span class="badge text-bg-light border">Initial status: Received</span>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-12 col-lg-7">
                    <label class="form-label" for="customer-name">Customer name</label>
                    <input
                        class="form-control"
                        type="text"
                        id="customer-name"
                        name="customer_name"
                        value="<?= e($customerNameInput) ?>"
                        maxlength="201"
                        required
                        <?= $selectedCustomer !== null ? 'readonly' : '' ?>
                        placeholder="Enter the walk-in customer's name"
                    >
                    <div class="form-text" id="selected-customer-information" aria-live="polite">
                        <?php if ($selectedCustomer !== null): ?>
                            Linked to <?= e($selectedCustomerName) ?><?= $selectedCustomerPhone !== '' ? ' · ' . e($selectedCustomerPhone) : '' ?>.
                        <?php else: ?>
                            A registered account is optional. Choose one below to link this order.
                        <?php endif; ?>
                    </div>
                    <label class="form-label mt-3" for="customer-id">Link registered account <span class="text-secondary">(optional)</span></label>
                    <select class="form-select" id="customer-id" name="customer_id" <?= $catalogUnavailable ? 'disabled' : '' ?>>
                        <option value="">Walk-in customer without an account</option>
                        <?php foreach ($customerOptions as $customer): ?>
                            <?php
                            $customerName = trim((string) $customer['first_name'] . ' ' . (string) $customer['last_name']);
                            $customerPhone = trim((string) ($customer['phone'] ?? ''));
                            ?>
                            <option
                                value="<?= e($customer['id']) ?>"
                                data-customer-name="<?= e($customerName) ?>"
                                data-customer-username="<?= e($customer['username']) ?>"
                                data-customer-phone="<?= e($customerPhone) ?>"
                                <?= $oldCustomerId === (string) $customer['id'] ? 'selected' : '' ?>
                            >
                                <?= e($customerName) ?> · @<?= e($customer['username']) ?><?= $customerPhone !== '' ? ' · ' . e($customerPhone) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Search above to add an existing Customer account to the list.</div>
                </div>
                <div class="col-12 col-lg-4">
                    <label class="form-label" for="preferred-pickup-date">Preferred pick-up date <span class="text-danger">*</span></label>
                    <input
                        class="form-control"
                        type="date"
                        id="preferred-pickup-date"
                        name="preferred_pickup_date"
                        data-pickup-date
                        min="<?= e($pickupSchedule['minimum_date']) ?>"
                        value="<?= e($oldPreferredPickupDate) ?>"
                        required
                    >
                    <div class="form-text">Subject to Staff confirmation.</div>
                </div>
                <div class="col-12 col-lg-3">
                    <label class="form-label" for="preferred-pickup-window">Preferred pick-up time <span class="text-danger">*</span></label>
                    <select
                        class="form-select"
                        id="preferred-pickup-window"
                        name="preferred_pickup_slot_type_id"
                        data-pickup-window
                        required
                    >
                        <option value="">Choose a pick-up window</option>
                        <?php foreach ($pickupSchedule['windows'] as $window): ?>
                            <option
                                value="<?= e($window['id']) ?>"
                                data-start-time="<?= e($window['start_time']) ?>"
                                <?= $oldPreferredPickupWindowId === (string) $window['id'] ? 'selected' : '' ?>
                            >
                                <?= e(PickupSchedule::formatWindow((string) $window['start_time'], (string) $window['end_time'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Morning walk-ins may request same-day afternoon or later; afternoon walk-ins start the next day.</div>
                </div>
                <div class="col-12 col-lg-5">
                    <div class="detail-note rounded-3 bg-light p-3 h-100">
                        <div class="fw-semibold small mb-1">Order and payment handling</div>
                        <div class="small text-secondary">This creates an order with status Received and payment status Unpaid. No payment record or booking is created.</div>
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <h3 class="h5 mb-0">Laundry items</h3>
                <button class="btn btn-sm btn-outline-primary" type="button" id="add-order-item" <?= $availableServices === [] || $catalogUnavailable ? 'disabled' : '' ?>>
                    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add another item
                </button>
            </div>

            <div id="order-items">
                <?php
                foreach ($oldItems as $index => $oldItem) {
                    $renderOrderItem((string) $index, is_array($oldItem) ? $oldItem : []);
                }
                ?>
            </div>

            <template id="order-item-template">
                <?php $renderOrderItem('__INDEX__'); ?>
            </template>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-top pt-3 mt-4">
                <div>
                    <div class="small text-secondary">Estimated total</div>
                    <div class="h4 mb-0" id="order-estimate" aria-live="polite">—</div>
                    <div class="form-text">Estimate uses current database prices; the server recalculates the total at submission.</div>
                </div>
                <button
                    class="btn btn-success btn-lg"
                    type="submit"
                    <?= $availableServices === [] || $catalogUnavailable || $pickupSchedule['windows'] === [] ? 'disabled' : '' ?>
                >
                    <i class="bi bi-receipt me-1" aria-hidden="true"></i>Create Walk-in Order
                </button>
            </div>
        </section>

        <div class="alert alert-light border" role="note">
            Special instructions are not saved because the existing order and order-item schema has no instructions field.
        </div>
    </form>
</main>
<?php StaffLayout::end(); ?>
<script src="/assets/js/pickup-schedule.js" defer></script>
<script type="application/json" id="walk-in-price-map"><?= $priceMapJson ?></script>
<script>
(() => {
    'use strict';

    const priceMap = JSON.parse(document.getElementById('walk-in-price-map').textContent);
    const itemContainer = document.getElementById('order-items');
    const itemTemplate = document.getElementById('order-item-template');
    const addItemButton = document.getElementById('add-order-item');
    const orderEstimate = document.getElementById('order-estimate');
    const customerSelect = document.getElementById('customer-id');
    const customerNameInput = document.getElementById('customer-name');
    const customerInformation = document.getElementById('selected-customer-information');
    const maxItems = 20;
    const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });

    function formatCurrency(amount) {
        return currency.format(amount);
    }

    function updateCustomerInformation() {
        const option = customerSelect.options[customerSelect.selectedIndex];
        if (!option || !option.value) {
            customerNameInput.readOnly = false;
            customerInformation.textContent = 'A registered account is optional. Choose one below to link this order.';
            return;
        }

        const name = option.dataset.customerName || 'Customer';
        const phone = option.dataset.customerPhone || '';
        customerNameInput.value = name;
        customerNameInput.readOnly = true;
        customerInformation.textContent = `Linked to ${name}${phone ? ` · ${phone}` : ''}.`;
    }

    function updateRow(row) {
        const service = row.querySelector('select[name$="[service_id]"]');
        const measure = row.querySelector('input[name$="[measure]"]');
        const label = row.querySelector('[data-unit-label]');
        const estimate = row.querySelector('[data-line-estimate]');
        const priceStatus = row.querySelector('[data-item-price-status]');
        const serviceOption = service.options[service.selectedIndex];
        const mode = serviceOption ? serviceOption.dataset.pricingMode : '';

        measure.disabled = !mode || mode === 'Flat';
        if (mode === 'PerPiece') {
            label.textContent = 'Quantity (items)';
            measure.step = '1';
            measure.min = '1';
            measure.placeholder = 'e.g. 3';
        } else {
            label.textContent = 'Actual weight (kg)';
            measure.step = '0.01';
            measure.min = '0.01';
            measure.placeholder = 'e.g. 2.50';
        }

        if (!service.value) {
            estimate.textContent = '—';
            priceStatus.textContent = 'Select a service and enter its weight or item quantity.';
            priceStatus.className = 'form-text';
            return null;
        }

        const price = priceMap[service.value];
        if (!price) {
            estimate.textContent = 'Unavailable';
            priceStatus.textContent = 'No active current general price is available for this service.';
            priceStatus.className = 'form-text text-danger';
            return null;
        }

        const amount = Number(measure.value);
        if (!Number.isFinite(amount) || amount <= 0 || (mode === 'PerPiece' && !Number.isInteger(amount))) {
            estimate.textContent = '—';
            priceStatus.textContent = mode === 'PerPiece'
                ? `Current unit price: ${formatCurrency(Number(price.unit_price))} per item. Enter a positive whole quantity.`
                : `Current unit price: ${formatCurrency(Number(price.unit_price))} per kg. Enter a positive weight.`;
            priceStatus.className = 'form-text';
            return null;
        }

        const lineTotal = Math.round(Number(price.unit_price) * amount * 100) / 100;
        estimate.textContent = formatCurrency(lineTotal);
        priceStatus.textContent = mode === 'PerPiece'
            ? `Current unit price: ${formatCurrency(Number(price.unit_price))} per item.`
            : `Current unit price: ${formatCurrency(Number(price.unit_price))} per kg.`;
        priceStatus.className = 'form-text text-success';
        return lineTotal;
    }

    function renumberRows() {
        const rows = [...itemContainer.querySelectorAll('[data-order-item]')];
        rows.forEach((row, index) => {
            row.querySelector('[data-item-number]').textContent = String(index + 1);
            row.querySelectorAll('[name]').forEach((field) => {
                field.name = field.name.replace(/items\[\d+\]/, `items[${index}]`);
            });
            row.querySelectorAll('[id]').forEach((field) => {
                field.id = field.id.replace(/-\d+$/, `-${index}`);
            });
            row.querySelectorAll('label[for]').forEach((label) => {
                label.htmlFor = label.htmlFor.replace(/-\d+$/, `-${index}`);
            });
            row.querySelector('[data-remove-item]').disabled = rows.length <= 1;
        });
        addItemButton.disabled = rows.length >= maxItems;
    }

    function updateAll() {
        let total = 0;
        let hasEstimate = false;
        itemContainer.querySelectorAll('[data-order-item]').forEach((row) => {
            const lineTotal = updateRow(row);
            if (lineTotal !== null) {
                total += lineTotal;
                hasEstimate = true;
            }
        });
        orderEstimate.textContent = hasEstimate ? formatCurrency(Math.round(total * 100) / 100) : '—';
    }

    itemContainer.addEventListener('change', updateAll);
    itemContainer.addEventListener('input', (event) => {
        if (event.target.matches('input[name$="[measure]"]')) {
            updateAll();
        }
    });
    itemContainer.addEventListener('click', (event) => {
        const removeButton = event.target.closest('[data-remove-item]');
        if (removeButton && itemContainer.querySelectorAll('[data-order-item]').length > 1) {
            removeButton.closest('[data-order-item]').remove();
            renumberRows();
            updateAll();
        }
    });
    addItemButton.addEventListener('click', () => {
        const rows = itemContainer.querySelectorAll('[data-order-item]');
        if (rows.length >= maxItems) {
            return;
        }
        const row = itemTemplate.content.firstElementChild.cloneNode(true);
        const nextIndex = String(rows.length);
        row.querySelectorAll('[name], [id]').forEach((field) => {
            ['name', 'id'].forEach((attribute) => {
                if (field.hasAttribute(attribute)) {
                    field.setAttribute(attribute, field.getAttribute(attribute).replaceAll('__INDEX__', nextIndex));
                }
            });
        });
        row.querySelectorAll('label[for]').forEach((label) => {
            label.htmlFor = label.htmlFor.replaceAll('__INDEX__', nextIndex);
        });
        itemContainer.appendChild(row);
        renumberRows();
        updateAll();
    });
    customerSelect.addEventListener('change', updateCustomerInformation);
    renumberRows();
    updateAll();
})();
</script>
</body>
</html>
