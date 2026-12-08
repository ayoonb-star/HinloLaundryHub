<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/BookingSlotAvailability.php';
require_once __DIR__ . '/PickupSchedule.php';
require_once __DIR__ . '/WalkInOrderManagement.php';

class CustomerBookingManagementException extends RuntimeException
{
}

final class CustomerBookingManagement
{
    private const MAX_BOOKING_TOTAL_CENTS = 9999999999;
    private const CUSTOMER_SERVICE_OPTIONS = [
        'Wash Only' => ['label' => 'Wash Only', 'pricing_mode' => 'PerKilogram'],
        'Wash & Dry' => ['label' => 'Wash & Dry', 'pricing_mode' => 'PerKilogram'],
        'Wash-Dry-Fold' => ['label' => 'Wash, Dry & Fold', 'pricing_mode' => 'PerKilogram'],
        'Wash, Dry, Fold & Iron' => ['label' => 'Wash, Dry, Fold & Iron', 'pricing_mode' => 'PerKilogram'],
        'Dry Only' => ['label' => 'Dry Only', 'pricing_mode' => 'PerKilogram'],
        'Dry Cleaning' => ['label' => 'Dry Cleaning', 'pricing_mode' => 'PerPiece'],
        'Comforter Cleaning' => ['label' => 'Comforter Cleaning', 'pricing_mode' => 'PerPiece'],
    ];

    public static function catalog(): array
    {
        $catalog = WalkInOrderManagement::catalog();
        $descriptions = Database::connection()
            ->query('SELECT id, description FROM services WHERE is_active = 1')
            ->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach ($catalog['services'] as &$service) {
            $service['description'] = $descriptions[(string) $service['id']] ?? null;
            $customerLabel = self::customerServiceLabel($service);
            $service['customer_label'] = $customerLabel;
        }
        unset($service);

        $catalog['services'] = array_values(array_filter(
            $catalog['services'],
            static fn (array $service): bool => $service['customer_label'] !== null
        ));

        $generalRates = [];
        foreach ($catalog['prices'] as $price) {
            if ((string) $price['category_scope_id'] !== '0' || (int) $price['is_active'] !== 1) {
                continue;
            }

            $generalRates[(string) $price['service_id']] = [
                'unit_price' => (string) $price['price'],
            ];
        }

        return [
            'services' => $catalog['services'],
            'general_rates' => $generalRates,
            'fragrances' => $catalog['fragrances'],
        ];
    }

    public static function availableSlots(): array
    {
        $pdo = Database::connection();
        BookingSlotAvailability::ensureNextSevenDays($pdo);
        $query = $pdo->query(
            'SELECT
                bs.id,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                bs.capacity - bs.reserved_count AS remaining_capacity
             FROM booking_slots AS bs
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             LEFT JOIN (
                SELECT booking_slot_id, COUNT(*) AS active_bookings
                FROM bookings
                WHERE status IN (\'Pending\', \'Confirmed\')
                GROUP BY booking_slot_id
             ) AS reserved ON reserved.booking_slot_id = bs.id
             WHERE bst.is_active = 1
               AND bs.slot_date >= CURRENT_DATE()
               AND bs.slot_date <= DATE_ADD(CURRENT_DATE(), INTERVAL 6 DAY)
               AND (bs.slot_date > CURRENT_DATE() OR bst.start_time > CURRENT_TIME())
               AND bs.reserved_count < bs.capacity
               AND COALESCE(reserved.active_bookings, 0) = bs.reserved_count
             ORDER BY bs.slot_date, bst.start_time, bs.id'
        );

        return $query->fetchAll();
    }

    public static function pickupTimeWindows(): array
    {
        return PickupSchedule::activeWindows(Database::connection());
    }

    public static function quote(
        mixed $rawServiceId,
        mixed $rawFragranceId,
        mixed $rawMeasure
    ): array {
        $serviceId = self::validateId($rawServiceId, 'service');
        $fragranceId = $rawFragranceId === '' || $rawFragranceId === null
            ? null
            : self::validateId($rawFragranceId, 'fragrance');

        return self::calculateQuote(
            Database::connection(),
            $serviceId,
            $fragranceId,
            $rawMeasure,
            null,
            false
        );
    }

    public static function createBooking(
        mixed $rawCustomerId,
        mixed $rawSlotId,
        mixed $rawServiceId,
        mixed $rawFragranceId,
        mixed $rawMeasure,
        mixed $rawPickupDate,
        mixed $rawPickupWindowId,
        mixed $rawNotes
    ): array {
        $customerId = self::validateId($rawCustomerId, 'Customer');
        $slotId = self::validateId($rawSlotId, 'time slot');
        $serviceId = self::validateId($rawServiceId, 'service');
        $fragranceId = $rawFragranceId === '' || $rawFragranceId === null
            ? null
            : self::validateId($rawFragranceId, 'fragrance');
        $customerNotes = self::validateNotes($rawNotes);

        $pdo = Database::connection();
        BookingSlotAvailability::ensureNextSevenDays($pdo);
        $pdo->beginTransaction();

        try {
            self::lockActiveCustomer($pdo, $customerId);
            $slot = self::lockAvailableSlot($pdo, $slotId);
            $pickupSelection = PickupSchedule::validateSelection(
                $pdo,
                $rawPickupDate,
                $rawPickupWindowId,
                (string) $slot['slot_date'],
                (string) $slot['start_time']
            );
            if ($pickupSelection === null) {
                throw new CustomerBookingManagementException(
                    'Choose a pick-up date and time that follows the selected drop-off schedule.'
                );
            }
            $pickupDate = $pickupSelection['date'];
            $pickupWindow = $pickupSelection['window'];
            $notes = self::composeStaffNotes(
                $pickupDate,
                PickupSchedule::formatWindow(
                    (string) $pickupWindow['start_time'],
                    (string) $pickupWindow['end_time']
                ),
                $customerNotes
            );

            $transactionTime = (string) $pdo->query('SELECT CURRENT_TIMESTAMP()')->fetchColumn();
            if ($transactionTime === '') {
                throw new RuntimeException('The database transaction time is unavailable.');
            }
            $quote = self::calculateQuote(
                $pdo,
                $serviceId,
                $fragranceId,
                $rawMeasure,
                $transactionTime,
                true
            );

            $dateQuery = $pdo->query("SELECT DATE_FORMAT(CURRENT_DATE(), '%Y%m%d')");
            $databaseDate = (string) $dateQuery->fetchColumn();
            if (preg_match('/^[0-9]{8}$/', $databaseDate) !== 1) {
                throw new RuntimeException('The database date could not be used for booking numbers.');
            }
            $bookingNumber = 'BK-' . $databaseDate . '-' . strtoupper(bin2hex(random_bytes(8)));

            $insertBooking = $pdo->prepare(
                'INSERT INTO bookings
                    (
                        booking_number,
                        customer_id,
                        booking_slot_id,
                        preferred_pickup_date,
                        preferred_pickup_slot_type_id,
                        service_type,
                        status,
                        notes
                    )
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insertBooking->execute([
                $bookingNumber,
                $customerId,
                $slotId,
                $pickupDate,
                (string) $pickupWindow['id'],
                'Drop-off',
                'Pending',
                $notes,
            ]);
            $bookingId = (string) $pdo->lastInsertId();
            self::ensureBookingReservation(
                $pdo,
                $slotId,
                (int) $slot['reserved_count'],
                (int) $slot['capacity']
            );

            $itemNote = self::quoteSnapshot($quote);
            $insertItem = $pdo->prepare(
                'INSERT INTO booking_items
                    (
                        booking_id,
                        service_id,
                        service_price_id,
                        service_name_snapshot,
                        pricing_mode_snapshot,
                        unit_price_snapshot,
                        estimated_total_snapshot,
                        laundry_category_id,
                        fragrance_id,
                        fragrance_name_snapshot,
                        estimated_weight,
                        estimated_quantity,
                        notes
                    )
                 VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)'
            );
            $insertItem->execute([
                $bookingId,
                $serviceId,
                $quote['service_price_id'],
                $quote['service_name'],
                $quote['pricing_mode'],
                $quote['unit_price'],
                $quote['estimated_total'],
                $fragranceId,
                $quote['fragrance_name'],
                $quote['weight'],
                $quote['quantity'],
                $itemNote,
            ]);

            $activity = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $activity->execute([
                $customerId,
                'customer.booking_created',
                'Booking',
                $bookingId,
                'Customer submitted a drop-off booking request.',
            ]);

            $pdo->commit();

            return [
                'booking_number' => $bookingNumber,
                'estimated_total' => $quote['estimated_total'],
                'service_id' => $serviceId,
                'service_price_id' => $quote['service_price_id'],
                'service_name' => $quote['service_name'],
                'pricing_mode' => $quote['pricing_mode'],
                'fragrance_name' => $quote['fragrance_name'],
                'unit_price' => $quote['unit_price'],
                'measure' => $quote['measure'],
                'slot_date' => (string) $slot['slot_date'],
                'slot_code' => (string) $slot['slot_code'],
                'start_time' => (string) $slot['start_time'],
                'end_time' => (string) $slot['end_time'],
                'preferred_pickup_date' => $pickupDate,
                'preferred_pickup_slot_code' => (string) $pickupWindow['slot_code'],
                'preferred_pickup_start_time' => (string) $pickupWindow['start_time'],
                'preferred_pickup_end_time' => (string) $pickupWindow['end_time'],
            ];
        } catch (PDOException $exception) {
            $errorInfo = $exception->errorInfo;
            if (
                (string) $exception->getCode() === '45000'
                || (is_array($errorInfo) && (int) ($errorInfo[1] ?? 0) === 1644)
            ) {
                throw new CustomerBookingManagementException(
                    'That time slot is no longer available. Choose another available slot.',
                    0,
                    $exception
                );
            }
            throw $exception;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function validateId(mixed $value, string $field): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new CustomerBookingManagementException('Select a valid ' . $field . '.');
        }

        return $value;
    }

    private static function calculateQuote(
        PDO $pdo,
        string $serviceId,
        ?string $fragranceId,
        mixed $rawMeasure,
        ?string $transactionTime,
        bool $forUpdate
    ): array {
        $lockClause = $forUpdate ? ' FOR UPDATE' : '';
        $serviceQuery = $pdo->prepare(
            'SELECT id, name, pricing_mode
             FROM services
             WHERE id = ? AND is_active = 1' . $lockClause
        );
        $serviceQuery->execute([$serviceId]);
        $service = $serviceQuery->fetch();
        if ($service === false || self::customerServiceLabel($service) === null) {
            throw new CustomerBookingManagementException('The selected service is unavailable.');
        }

        $fragrance = null;
        if ($fragranceId !== null) {
            $fragranceQuery = $pdo->prepare(
                'SELECT id, name
                 FROM fragrances
                 WHERE id = ? AND is_active = 1' . $lockClause
            );
            $fragranceQuery->execute([$fragranceId]);
            $fragrance = $fragranceQuery->fetch();
            if ($fragrance === false) {
                throw new CustomerBookingManagementException('The selected fragrance is unavailable.');
            }
        }

        $pricingMode = (string) $service['pricing_mode'];
        if (!in_array($pricingMode, ['PerKilogram', 'PerPiece'], true)) {
            throw new CustomerBookingManagementException(
                'This service does not have a measurement supported by Customer bookings and Staff order processing.'
            );
        }
        [$weight, $quantity, $measure] = self::normalizeMeasure($rawMeasure, $pricingMode);

        if ($transactionTime === null) {
            $transactionTime = (string) $pdo->query('SELECT CURRENT_TIMESTAMP()')->fetchColumn();
        }

        $priceQuery = $pdo->prepare(
            'SELECT id, laundry_category_id, category_scope_id, price, is_active
             FROM service_prices
             WHERE service_id = ?
               AND category_scope_id = 0
               AND effective_from <= ?
             ORDER BY effective_from DESC
             LIMIT 1' . $lockClause
        );
        $priceQuery->execute([$serviceId, $transactionTime]);
        $price = $priceQuery->fetch();

        if ($price === false || (int) $price['is_active'] !== 1) {
            throw new CustomerBookingManagementException(
                'No active current general price is available for that service.'
            );
        }
        if ($price['laundry_category_id'] !== null) {
            throw new CustomerBookingManagementException('The general service price is inconsistent.');
        }

        $multiplierCast = $pricingMode === 'PerKilogram'
            ? 'DECIMAL(10,2)'
            : 'DECIMAL(10,0)';
        $totalQuery = $pdo->prepare(
            'SELECT ROUND(CAST(? AS DECIMAL(10,2)) * CAST(? AS ' . $multiplierCast . '), 2)'
        );
        $totalQuery->execute([(string) $price['price'], $measure]);
        $estimatedTotal = $totalQuery->fetchColumn();
        if (!is_string($estimatedTotal)) {
            throw new CustomerBookingManagementException('The estimated total could not be calculated.');
        }
        self::validateAmount($estimatedTotal);

        return [
            'service_id' => $serviceId,
            'service_price_id' => (string) $price['id'],
            'service_name' => (string) self::customerServiceLabel($service),
            'pricing_mode' => $pricingMode,
            'fragrance_name' => $fragrance === null ? null : (string) $fragrance['name'],
            'unit_price' => (string) $price['price'],
            'estimated_total' => $estimatedTotal,
            'weight' => $weight,
            'quantity' => $quantity,
            'measure' => $measure,
        ];
    }

    private static function customerServiceLabel(array $service): ?string
    {
        $option = self::CUSTOMER_SERVICE_OPTIONS[(string) $service['name']] ?? null;
        if ($option === null || (string) $service['pricing_mode'] !== $option['pricing_mode']) {
            return null;
        }

        return $option['label'];
    }

    private static function composeStaffNotes(
        string $pickupDate,
        string $pickupWindow,
        ?string $customerNotes
    ): string
    {
        $notes = [
            'Preferred pick-up requested: ' . $pickupDate . ' (' . $pickupWindow . '; pending Staff confirmation).',
        ];
        if ($customerNotes !== null) {
            $notes[] = 'Customer instructions: ' . $customerNotes;
        }

        return implode("\n\n", $notes);
    }

    private static function normalizeMeasure(mixed $rawMeasure, string $pricingMode): array
    {
        if (!is_string($rawMeasure)) {
            throw new CustomerBookingManagementException('Enter a valid estimated weight or quantity.');
        }
        $value = trim($rawMeasure);

        if ($pricingMode === 'PerKilogram') {
            if (preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/', $value, $matches) !== 1) {
                throw new CustomerBookingManagementException(
                    'Enter a positive weight with up to two decimal places.'
                );
            }
            $whole = ltrim($matches[1], '0');
            $whole = $whole === '' ? '0' : $whole;
            $fraction = str_pad($matches[2] ?? '', 2, '0');
            if ($whole === '0' && $fraction === '00') {
                throw new CustomerBookingManagementException('Estimated weight must be greater than zero.');
            }
            $weight = $whole . '.' . $fraction;

            return [$weight, null, $weight];
        }

        if (preg_match('/^[0-9]{1,10}$/', $value) !== 1) {
            throw new CustomerBookingManagementException('Enter a whole item quantity.');
        }
        $normalized = ltrim($value, '0');
        if (
            $normalized === ''
            || strlen($normalized) > 10
            || (strlen($normalized) === 10 && strcmp($normalized, '4294967295') > 0)
        ) {
            throw new CustomerBookingManagementException('Quantity must be a positive value supported by the schema.');
        }

        return [null, $normalized, $normalized];
    }

    private static function validateAmount(string $amount): void
    {
        if (preg_match('/^([0-9]{1,8})\.([0-9]{2})$/', $amount, $matches) !== 1) {
            throw new CustomerBookingManagementException('The estimated total exceeds the supported amount limit.');
        }
        $cents = ((int) $matches[1] * 100) + (int) $matches[2];
        if ($cents < 1 || $cents > self::MAX_BOOKING_TOTAL_CENTS) {
            throw new CustomerBookingManagementException('The estimated total must be positive and within the supported limit.');
        }
    }

    private static function quoteSnapshot(array $quote): string
    {
        $unit = $quote['pricing_mode'] === 'PerKilogram' ? 'kg' : 'piece';
        $snapshot = 'Service: ' . $quote['service_name']
            . ' | Rate: PHP ' . $quote['unit_price'] . '/' . $unit
            . ' | Estimate: PHP ' . $quote['estimated_total'];
        if (mb_strlen($snapshot, 'UTF-8') > 255) {
            throw new CustomerBookingManagementException('The service quote cannot be stored within the booking item limit.');
        }

        return $snapshot;
    }

    private static function validateNotes(mixed $rawNotes): ?string
    {
        if (!is_string($rawNotes)) {
            throw new CustomerBookingManagementException('Enter valid booking notes.');
        }
        $notes = trim($rawNotes);
        if (
            mb_strlen($notes, 'UTF-8') > 2000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $notes) === 1
        ) {
            throw new CustomerBookingManagementException('Booking notes must be 2,000 characters or fewer.');
        }

        return $notes === '' ? null : $notes;
    }

    private static function lockActiveCustomer(PDO $pdo, string $customerId): void
    {
        $query = $pdo->prepare(
            'SELECT u.id
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ? AND u.status = ?
             LOCK IN SHARE MODE'
        );
        $query->execute([$customerId, 'Customer', 'Active']);
        if ($query->fetchColumn() === false) {
            throw new CustomerBookingManagementException('Customer account is unavailable.');
        }
    }

    private static function ensureBookingReservation(
        PDO $pdo,
        string $slotId,
        int $previousReservedCount,
        int $capacity
    ): void {
        $reserve = $pdo->prepare(
            'UPDATE booking_slots
             SET reserved_count = reserved_count + 1
             WHERE id = ? AND reserved_count = ? AND reserved_count < capacity'
        );
        $reserve->execute([$slotId, $previousReservedCount]);
        $affectedRows = $reserve->rowCount();
        if ($affectedRows === 1) {
            return;
        }
        if ($affectedRows !== 0) {
            throw new CustomerBookingManagementException('The selected time slot reservation could not be recorded.');
        }

        // Existing local installs may still have the legacy insert trigger.
        $counterQuery = $pdo->prepare('SELECT reserved_count FROM booking_slots WHERE id = ? FOR UPDATE');
        $counterQuery->execute([$slotId]);
        $currentReservedCount = $counterQuery->fetchColumn();

        $activeBookingsQuery = $pdo->prepare(
            'SELECT COUNT(*) FROM bookings WHERE booking_slot_id = ? AND status IN (?, ?)'
        );
        $activeBookingsQuery->execute([$slotId, 'Pending', 'Confirmed']);
        $activeBookings = (int) $activeBookingsQuery->fetchColumn();

        if (
            $currentReservedCount === false
            || (int) $currentReservedCount !== $previousReservedCount + 1
            || $activeBookings !== $previousReservedCount + 1
            || $activeBookings > $capacity
        ) {
            throw new CustomerBookingManagementException('The selected time slot reservation could not be recorded.');
        }
    }

    private static function lockAvailableSlot(PDO $pdo, string $slotId): array
    {
        $query = $pdo->prepare(
            'SELECT
                bs.capacity,
                bs.reserved_count,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                bst.is_active,
                (bs.slot_date >= CURRENT_DATE()
                 AND bs.slot_date <= DATE_ADD(CURRENT_DATE(), INTERVAL 6 DAY)) AS within_booking_window,
                (bs.slot_date > CURRENT_DATE() OR bst.start_time > CURRENT_TIME()) AS slot_is_future
             FROM booking_slots AS bs
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             WHERE bs.id = ?
             FOR UPDATE'
        );
        $query->execute([$slotId]);
        $slot = $query->fetch();
        if (
            $slot === false
            || (int) $slot['is_active'] !== 1
            || (int) $slot['within_booking_window'] !== 1
            || (int) $slot['slot_is_future'] !== 1
        ) {
            throw new CustomerBookingManagementException('The selected time slot is unavailable.');
        }

        $capacity = (int) $slot['capacity'];
        $reservedCount = (int) $slot['reserved_count'];
        if ($capacity < 1 || $capacity > 5 || $reservedCount < 0 || $reservedCount > $capacity) {
            throw new CustomerBookingManagementException('The time slot capacity is inconsistent.');
        }

        $activeBookingsQuery = $pdo->prepare(
            'SELECT COUNT(*)
             FROM bookings
             WHERE booking_slot_id = ? AND status IN (?, ?)'
        );
        $activeBookingsQuery->execute([$slotId, 'Pending', 'Confirmed']);
        $activeBookings = (int) $activeBookingsQuery->fetchColumn();
        if (
            $activeBookings !== $reservedCount
            || $reservedCount >= $capacity
        ) {
            throw new CustomerBookingManagementException('The selected time slot is no longer available.');
        }

        return $slot;
    }
}
