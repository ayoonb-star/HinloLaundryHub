<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/_application_bootstrap.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerBookingManagement.php';
require_once HINLO_APP_ROOT . '/app/core/CustomerLayout.php';
require_once HINLO_APP_ROOT . '/app/middleware/RoleMiddleware.php';

$user = RoleMiddleware::requireRole(['Customer']);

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
$quote = null;
$input = [
    'slot_id' => '',
    'service_id' => '',
    'fragrance_id' => '',
    'measure' => '',
    'pickup_date' => '',
    'pickup_slot_type_id' => '',
    'notes' => '',
];
$requestedServiceId = $_GET['service_id'] ?? null;
if (
    $requestMethod === 'GET'
    && is_string($requestedServiceId)
    && preg_match('/^[1-9][0-9]{0,19}$/', $requestedServiceId) === 1
) {
    $input['service_id'] = $requestedServiceId;
}
$slots = [];
$pickupTimeWindows = [];
$catalog = null;

if (!isset($_SESSION['customer_booking_nonce']) || !is_string($_SESSION['customer_booking_nonce'])) {
    $_SESSION['customer_booking_nonce'] = bin2hex(random_bytes(32));
}
$bookingNonce = $_SESSION['customer_booking_nonce'];

if ($requestMethod === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        http_response_code(400);
        $errors[] = 'The form could not be verified. Reload the page and try again.';
    } else {
        foreach (array_keys($input) as $field) {
            $value = $_POST[$field] ?? '';
            $input[$field] = is_string($value) ? $value : '';
        }

        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'preview') {
                $quote = CustomerBookingManagement::quote(
                    $_POST['service_id'] ?? null,
                    $_POST['fragrance_id'] ?? '',
                    $_POST['measure'] ?? null
                );
            } elseif ($action === 'create') {
                $submittedNonce = $_POST['booking_nonce'] ?? null;
                if (
                    !is_string($submittedNonce)
                    || !hash_equals($bookingNonce, $submittedNonce)
                ) {
                    throw new CustomerBookingManagementException(
                        'This booking form was already used or expired. Reload the page before submitting again.'
                    );
                }

                $result = CustomerBookingManagement::createBooking(
                    $user['id'],
                    $_POST['slot_id'] ?? null,
                    $_POST['service_id'] ?? null,
                    $_POST['fragrance_id'] ?? '',
                    $_POST['measure'] ?? null,
                    $_POST['pickup_date'] ?? null,
                    $_POST['pickup_slot_type_id'] ?? null,
                    $_POST['notes'] ?? ''
                );
                unset($_SESSION['customer_booking_nonce']);
                $_SESSION['customer_booking_flash'] = [
                    'booking_number' => $result['booking_number'],
                    'estimated_total' => $result['estimated_total'],
                    'service_name' => $result['service_name'],
                    'pricing_mode' => $result['pricing_mode'],
                    'fragrance_name' => $result['fragrance_name'],
                    'unit_price' => $result['unit_price'],
                    'measure' => $result['measure'],
                    'slot_date' => $result['slot_date'],
                    'slot_code' => $result['slot_code'],
                    'start_time' => $result['start_time'],
                    'end_time' => $result['end_time'],
                    'preferred_pickup_date' => $result['preferred_pickup_date'],
                    'preferred_pickup_slot_code' => $result['preferred_pickup_slot_code'],
                    'preferred_pickup_start_time' => $result['preferred_pickup_start_time'],
                    'preferred_pickup_end_time' => $result['preferred_pickup_end_time'],
                ];
                header('Location: /customer/bookings.php?created=1', true, 303);
                exit;
            } else {
                throw new CustomerBookingManagementException('Select a valid booking action.');
            }
        } catch (CustomerBookingManagementException $exception) {
            http_response_code(422);
            $errors[] = $exception->getMessage();
        } catch (PDOException | RuntimeException $exception) {
            error_log('Customer booking request failed: ' . get_class($exception));
            http_response_code(503);
            $errors[] = 'The booking request could not be completed right now. Please try again later.';
        }
    }
}

try {
    $catalog = CustomerBookingManagement::catalog();
    $slots = CustomerBookingManagement::availableSlots();
    $pickupTimeWindows = CustomerBookingManagement::pickupTimeWindows();
} catch (PDOException | RuntimeException $exception) {
    error_log('Customer booking options could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $errors[] = 'Booking options are temporarily unavailable.';
}

$selectedMode = '';
$bookableServices = [];
if (is_array($catalog)) {
    foreach ($catalog['services'] as $service) {
        $serviceId = (string) $service['id'];
        $rate = $catalog['general_rates'][$serviceId] ?? null;
        if (
            in_array($service['pricing_mode'], ['PerKilogram', 'PerPiece'], true)
            && is_array($rate)
        ) {
            $service['unit_price'] = $rate['unit_price'];
            $bookableServices[] = $service;
        }
        if ($serviceId === $input['service_id'] && is_array($rate)) {
            $selectedMode = (string) $service['pricing_mode'];
        }
    }
}

CustomerLayout::start(
    $user,
    'booking',
    'Book a Drop-Off',
    'Choose a service and a currently available drop-off time. Staff will review the request.'
);
?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if ($catalog === null): ?>
    <div class="alert alert-warning">The booking form is unavailable until service and slot data can be loaded.</div>
<?php else: ?>
    <?php if ($slots === []): ?>
        <div class="alert alert-info" role="status">There are no available drop-off slots in the next seven days. Please check again later.</div>
    <?php endif; ?>
    <?php if ($pickupTimeWindows === []): ?>
        <div class="alert alert-warning" role="alert">Pick-up time windows are unavailable. Booking confirmation is disabled until the shop schedule can be loaded.</div>
    <?php endif; ?>

    <?php if ($bookableServices === []): ?>
        <div class="alert alert-info" role="status">There are currently no active services with a configured general price available for customer booking.</div>
    <?php else: ?>
        <div class="row g-4 align-items-start">
            <div class="col-lg-8">
                <section class="customer-booking-card" aria-label="Drop-off booking details">
                    <form
                        method="post"
                        action="/customer/booking.php"
                        data-pickup-schedule
                        data-dropoff-select="slot_id"
                    >
                        <?= csrfField() ?>
                        <input type="hidden" name="booking_nonce" value="<?= e($bookingNonce) ?>">

                        <div class="customer-booking-step">
                            <div class="customer-step-heading">
                                <span>01</span>
                                <div><h2>Select laundry service or package</h2><p>Choose one active, individually priced process for this booking.</p></div>
                            </div>
                            <label class="form-label" for="service_id">Laundry service</label>
                            <select class="form-select" id="service_id" name="service_id" required>
                                <option value="">Choose a service</option>
                                <?php foreach ($bookableServices as $service): ?>
                                    <?php $unit = $service['pricing_mode'] === 'PerKilogram' ? 'kg' : 'item'; ?>
                                    <option
                                        value="<?= e($service['id']) ?>"
                                        data-service-name="<?= e($service['customer_label']) ?>"
                                        data-pricing-mode="<?= e($service['pricing_mode']) ?>"
                                        data-unit-price="<?= e($service['unit_price']) ?>"
                                        <?= $input['service_id'] === (string) $service['id'] ? 'selected' : '' ?>
                                    >
                                        <?= e($service['customer_label']) ?> · ₱<?= e($service['unit_price']) ?> / <?= e($unit) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Only active services with a current general database price are bookable. Each process has its own rate; no package price or add-on is inferred. Other packages appear after they are configured and priced.</div>
                        </div>

                        <div class="customer-booking-step">
                            <div class="customer-step-heading">
                                <span>02</span>
                                <div><h2>Choose fragrance</h2><p>This preference is optional and does not change the service price.</p></div>
                            </div>
                            <label class="form-label" for="fragrance_id">Fragrance <span class="text-secondary">(optional)</span></label>
                            <select class="form-select" id="fragrance_id" name="fragrance_id">
                                <option value="">No Fragrance</option>
                                <?php foreach ($catalog['fragrances'] as $fragrance): ?>
                                    <option value="<?= e($fragrance['id']) ?>" <?= $input['fragrance_id'] === (string) $fragrance['id'] ? 'selected' : '' ?>>
                                        <?= e($fragrance['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($catalog['fragrances'] === []): ?>
                                <div class="form-text">No active fragrances are currently configured.</div>
                            <?php endif; ?>
                        </div>

                        <div class="customer-booking-step">
                            <div class="customer-step-heading">
                                <span>03</span>
                                <div><h2>Enter estimated weight or item quantity</h2><p>Use the unit shown for your selected service.</p></div>
                            </div>
                            <label class="form-label" id="measure-label" for="measure">
                                <?= $selectedMode === 'PerKilogram' ? 'Estimated weight (kg)' : ($selectedMode === 'PerPiece' ? 'Estimated quantity (items)' : 'Estimated weight or item quantity') ?>
                            </label>
                            <input class="form-control" id="measure" name="measure" type="text" inputmode="decimal" maxlength="13" value="<?= e($input['measure']) ?>" required>
                            <div class="form-text">Per-kilogram services accept up to two decimal places. Per-piece services require a whole number. The server validates the measurement.</div>
                        </div>

                        <div class="customer-booking-step">
                            <div class="customer-step-heading">
                                <span>04</span>
                                <div><h2>Select drop-off date and time</h2><p>Choose an open slot within the next seven days.</p></div>
                            </div>
                            <label class="form-label" for="slot_id">Available drop-off slot</label>
                            <select class="form-select" id="slot_id" name="slot_id" required>
                                <option value="">Choose an available date and time</option>
                                <?php foreach ($slots as $slot): ?>
                                    <option
                                        value="<?= e($slot['id']) ?>"
                                        data-slot-date="<?= e($slot['slot_date']) ?>"
                                        data-start-time="<?= e($slot['start_time']) ?>"
                                        <?= $input['slot_id'] === (string) $slot['id'] ? 'selected' : '' ?>
                                    >
                                        <?= e(date('D, M j, Y', strtotime((string) $slot['slot_date']))) ?> · <?= e(PickupSchedule::formatWindow((string) $slot['start_time'], (string) $slot['end_time'])) ?> (<?= e($slot['remaining_capacity']) ?> remaining)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="customer-booking-step">
                            <div class="customer-step-heading">
                                <span>05</span>
                                <div><h2>Choose preferred pick-up date and time</h2><p>This is a request; Staff will confirm the actual pick-up schedule.</p></div>
                            </div>
                            <label class="form-label" for="pickup_date">Preferred pick-up date</label>
                            <input class="form-control" id="pickup_date" name="pickup_date" type="date" data-pickup-date value="<?= e($input['pickup_date']) ?>" required>
                            <label class="form-label mt-3" for="pickup_slot_type_id">Preferred pick-up time</label>
                            <select class="form-select" id="pickup_slot_type_id" name="pickup_slot_type_id" data-pickup-window required>
                                <option value="">Choose a pick-up window</option>
                                <?php foreach ($pickupTimeWindows as $window): ?>
                                    <option
                                        value="<?= e($window['id']) ?>"
                                        data-start-time="<?= e($window['start_time']) ?>"
                                        <?= $input['pickup_slot_type_id'] === (string) $window['id'] ? 'selected' : '' ?>
                                    >
                                        <?= e(PickupSchedule::formatWindow((string) $window['start_time'], (string) $window['end_time'])) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Morning drop-offs may request same-day afternoon or a later window. Afternoon drop-offs may request the following day or later. Available windows follow the shop schedule.</div>
                        </div>

                        <div class="customer-booking-step customer-booking-notes">
                            <div class="customer-step-heading">
                                <span>06</span>
                                <div><h2>Additional details</h2><p>Leave any instructions Staff should know.</p></div>
                            </div>
                            <label class="form-label" for="notes">Notes for Staff <span class="text-secondary">(optional)</span></label>
                            <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="2000"><?= e($input['notes']) ?></textarea>
                        </div>

                        <div class="customer-review-panel" aria-live="polite">
                            <div class="customer-step-heading">
                                <span>07</span>
                                <div><h2>Review estimated price</h2><p>The live preview uses the current database rate; the server recalculates before saving.</p></div>
                            </div>
                            <div class="customer-quote-breakdown" id="customer-live-quote">
                                <div class="customer-quote-service" id="live-quote-service">Choose a priced service to see its estimate.</div>
                                <div class="customer-quote-line">
                                    <span id="live-quote-calculation">Enter a valid weight or quantity.</span>
                                    <strong id="live-quote-line-total">—</strong>
                                </div>
                                <div class="customer-quote-note" id="live-quote-fragrance"></div>
                                <div class="customer-quote-total">
                                    <span>Estimated total <small>(preview)</small></span>
                                    <strong id="live-quote-total">—</strong>
                                </div>
                            </div>
                            <?php if ($quote !== null): ?>
                                <div class="alert alert-info mt-3 mb-0" role="status">
                                    Server-calculated estimate: <?= e($quote['service_name']) ?> · <?= e($quote['measure']) ?> <?= $quote['pricing_mode'] === 'PerKilogram' ? 'kg' : 'item(s)' ?> × ₱<?= e($quote['unit_price']) ?> / <?= $quote['pricing_mode'] === 'PerKilogram' ? 'kg' : 'item' ?> = <strong>₱<?= e($quote['estimated_total']) ?></strong>.
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="customer-booking-confirm">
                            <div class="customer-step-heading">
                                <span>08</span>
                                <div><h2>Confirm booking</h2><p>This is a booking estimate, not a payment request. Staff confirms your final order total after drop-off.</p></div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button class="btn customer-button-primary" type="submit" name="action" value="create" <?= $slots === [] || $pickupTimeWindows === [] ? 'disabled' : '' ?>>Confirm booking</button>
                            </div>
                            <p class="customer-booking-policy">One booking selects one independently priced service/package. Package prices must be configured in the database; no drying, folding, or ironing fee is inferred or added.</p>
                        </div>
                    </form>
                </section>
            </div>

            <aside class="col-lg-4">
                <section class="customer-booking-aside">
                    <span class="customer-eyebrow">TRANSPARENT PRICING</span>
                    <h2>Available service rates</h2>
                    <p>Only current active general rates are shown. Services without a configured general rate cannot be booked here.</p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Service/package</th><th>Rate</th></tr></thead>
                            <tbody>
                                <?php foreach ($bookableServices as $service): ?>
                                    <tr>
                                        <td><?= e($service['customer_label']) ?></td>
                                        <td class="text-nowrap">₱<?= e($service['unit_price']) ?><span class="d-block small text-secondary">/ <?= $service['pricing_mode'] === 'PerKilogram' ? 'kg' : 'item' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="customer-booking-aside-note">
                        <strong>Need help?</strong>
                        <span>Per-kilogram services use your estimated weight; per-piece services use item quantity. No extra services are added automatically.</span>
                    </div>
                </section>
            </aside>
        </div>
    <?php endif; ?>
<?php endif; ?>
<script src="/assets/js/pickup-schedule.js" defer></script>
<?php CustomerLayout::end(); ?>
