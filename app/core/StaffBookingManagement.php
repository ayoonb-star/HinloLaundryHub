<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';

final class StaffBookingManagementException extends RuntimeException
{
}

final class StaffBookingManagement
{
    public const STATUSES = ['Pending', 'Confirmed', 'Cancelled', 'Completed'];

    public static function validateBookingId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffBookingManagementException('Select a valid booking.');
        }

        return $value;
    }

    public static function summary(): array
    {
        $summary = [
            'total' => 0,
            'Pending' => 0,
            'Confirmed' => 0,
            'Cancelled' => 0,
        ];
        $query = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS booking_count
             FROM bookings
             GROUP BY status'
        );
        $query->execute();

        foreach ($query->fetchAll() as $row) {
            $count = (int) $row['booking_count'];
            $summary['total'] += $count;
            if (array_key_exists($row['status'], $summary)) {
                $summary[$row['status']] = $count;
            }
        }

        return $summary;
    }

    public static function count(array $filters): int
    {
        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             INNER JOIN users AS u ON u.id = b.customer_id
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function page(array $filters, int $limit, int $offset): array
    {
        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT
                b.id,
                b.booking_number,
                b.customer_id,
                b.status,
                b.created_at,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\')) AS customer_name,
                u.username AS customer_username
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             INNER JOIN users AS u ON u.id = b.customer_id
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY bs.slot_date DESC, bst.start_time ASC, b.id DESC
             LIMIT ? OFFSET ?'
        );

        foreach ($parameters as $index => $parameter) {
            $query->bindValue($index + 1, $parameter, PDO::PARAM_STR);
        }
        $query->bindValue(count($parameters) + 1, $limit, PDO::PARAM_INT);
        $query->bindValue(count($parameters) + 2, $offset, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function details(string $bookingId): ?array
    {
        $query = Database::connection()->prepare(
            'SELECT
                b.id,
                b.booking_number,
                b.customer_id,
                b.booking_slot_id,
                b.service_type,
                b.status,
                b.notes,
                b.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                b.created_at,
                b.updated_at,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\')) AS customer_name,
                u.username AS customer_username
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             INNER JOIN users AS u ON u.id = b.customer_id
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = b.preferred_pickup_slot_type_id
             WHERE b.id = ?
             LIMIT 1'
        );
        $query->execute([$bookingId]);
        $booking = $query->fetch();

        return $booking === false ? null : $booking;
    }

    public static function items(string $bookingId): array
    {
        $query = Database::connection()->prepare(
            'SELECT
                bi.estimated_weight,
                bi.estimated_quantity,
                bi.notes,
                bi.service_name_snapshot,
                bi.pricing_mode_snapshot,
                bi.unit_price_snapshot,
                bi.estimated_total_snapshot,
                lc.name AS category_name,
                COALESCE(NULLIF(bi.fragrance_name_snapshot, \'\'), f.name, \'No Fragrance\') AS fragrance_name
             FROM booking_items AS bi
             LEFT JOIN laundry_categories AS lc ON lc.id = bi.laundry_category_id
             LEFT JOIN fragrances AS f ON f.id = bi.fragrance_id
             WHERE bi.booking_id = ?
             ORDER BY bi.id'
        );
        $query->execute([$bookingId]);

        return $query->fetchAll();
    }

    public static function transition(string $bookingId, string $action, string $staffId): void
    {
        if (!in_array($action, ['confirm', 'cancel'], true)) {
            throw new StaffBookingManagementException('Select a valid booking action.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $bookingQuery = $pdo->prepare(
                'SELECT
                    b.status,
                    b.booking_slot_id,
                    b.customer_id,
                    b.booking_number,
                    b.preferred_pickup_date,
                    b.preferred_pickup_slot_type_id,
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\')) AS customer_name
                 FROM bookings AS b
                 LEFT JOIN users AS u ON u.id = b.customer_id
                 LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
                 WHERE b.id = ?
                 FOR UPDATE'
            );
            $bookingQuery->execute([$bookingId]);
            $booking = $bookingQuery->fetch();

            if ($booking === false) {
                throw new StaffBookingManagementException('Booking not found.');
            }

            $oldStatus = (string) $booking['status'];
            if (
                ($action === 'confirm' && $oldStatus !== 'Pending')
                || ($action === 'cancel' && !in_array($oldStatus, ['Pending', 'Confirmed'], true))
            ) {
                throw new StaffBookingManagementException('This booking cannot make that status transition.');
            }

            $slotQuery = $pdo->prepare(
                'SELECT
                    bs.capacity,
                    bs.reserved_count,
                    bs.slot_date,
                    bst.is_active,
                    (bs.slot_date >= CURRENT_DATE()
                     AND bs.slot_date <= DATE_ADD(CURRENT_DATE(), INTERVAL 6 DAY)) AS within_booking_window
                 FROM booking_slots AS bs
                 INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
                 WHERE bs.id = ?
                 FOR UPDATE'
            );
            $slotQuery->execute([(string) $booking['booking_slot_id']]);
            $slot = $slotQuery->fetch();

            if ($slot === false) {
                throw new StaffBookingManagementException('The booking slot is unavailable.');
            }

            self::assertSlotReservationIsConsistent(
                $pdo,
                (string) $booking['booking_slot_id'],
                $slot
            );

            if (
                $action === 'confirm'
                && ((int) $slot['is_active'] !== 1 || (int) $slot['within_booking_window'] !== 1)
            ) {
                throw new StaffBookingManagementException('The booking slot is no longer available for confirmation.');
            }

            $newStatus = $action === 'confirm' ? 'Confirmed' : 'Cancelled';
            $update = $pdo->prepare(
                'UPDATE bookings
                 SET status = ?
                 WHERE id = ? AND status = ? AND booking_slot_id = ?'
            );
            $update->execute([
                $newStatus,
                $bookingId,
                $oldStatus,
                (string) $booking['booking_slot_id'],
            ]);

            if ($update->rowCount() !== 1) {
                throw new StaffBookingManagementException('The booking changed. Reload and try again.');
            }

            if ($action === 'cancel') {
                self::ensureCancelledBookingReservationReleased(
                    $pdo,
                    (string) $booking['booking_slot_id'],
                    (int) $slot['reserved_count']
                );
            }

            if ($action === 'confirm') {
                self::createLaundryOrderForBooking($pdo, $bookingId, $staffId, $booking);
            }

            $actionName = $action === 'confirm' ? 'booking.confirmed' : 'booking.cancelled';
            $details = $action === 'confirm' ? 'Booking confirmed by Staff.' : 'Booking cancelled by Staff.';
            self::recordActivity($pdo, $staffId, $bookingId, $actionName, $details);

            if ($action === 'confirm') {
                $bookingNumber = (string) $booking['booking_number'];
                self::createConfirmationNotification(
                    $pdo,
                    (string) $booking['customer_id'],
                    'BookingConfirmed',
                    'Booking Confirmed',
                    'Booking ' . $bookingNumber . ' has been confirmed by Staff. Please arrive during your scheduled drop-off time.'
                );
            }

            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function filters(array $filters): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        $search = (string) ($filters['search'] ?? '');

        if ($search !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $exactId = ctype_digit($search) ? $search : '';
            $where[] = '(b.booking_number LIKE ? ESCAPE \'!\'
                OR CAST(b.id AS CHAR) = ?
                OR CONCAT_WS(\' \', cp.first_name, cp.last_name) LIKE ? ESCAPE \'!\'
                OR u.username LIKE ? ESCAPE \'!\')';
            array_push($parameters, $pattern, $exactId, $pattern, $pattern);
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '') {
            if (!in_array($status, self::STATUSES, true)) {
                throw new StaffBookingManagementException('Select a valid booking status.');
            }

            $where[] = 'b.status = ?';
            $parameters[] = $status;
        }

        $bookingDate = (string) ($filters['date'] ?? '');
        if ($bookingDate !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate) !== 1) {
                throw new StaffBookingManagementException('Enter a valid booking date.');
            }

            $where[] = 'bs.slot_date = ?';
            $parameters[] = $bookingDate;
        }

        return [$where, $parameters];
    }

    private static function assertSlotReservationIsConsistent(PDO $pdo, string $slotId, array $slot): void
    {
        $capacity = (int) $slot['capacity'];
        $reservedCount = (int) $slot['reserved_count'];
        if ($capacity < 1 || $capacity > 5 || $reservedCount < 0 || $reservedCount > $capacity) {
            throw new StaffBookingManagementException('The booking slot capacity is inconsistent. No change was made.');
        }

        $countQuery = $pdo->prepare(
            'SELECT COUNT(*)
             FROM bookings
             WHERE booking_slot_id = ? AND status IN (?, ?)'
        );
        $countQuery->execute([$slotId, 'Pending', 'Confirmed']);
        $activeBookings = (int) $countQuery->fetchColumn();

        if (
            $activeBookings < 1
            || $activeBookings > $capacity
            || $activeBookings !== $reservedCount
        ) {
            throw new StaffBookingManagementException('The booking slot reservation count is inconsistent. No change was made.');
        }
    }

    private static function ensureCancelledBookingReservationReleased(
        PDO $pdo,
        string $slotId,
        int $previousReservedCount
    ): void {
        $release = $pdo->prepare(
            'UPDATE booking_slots
             SET reserved_count = reserved_count - 1
             WHERE id = ? AND reserved_count = ? AND reserved_count > 0'
        );
        $release->execute([$slotId, $previousReservedCount]);
        $affectedRows = $release->rowCount();
        if ($affectedRows === 1) {
            return;
        }
        if ($affectedRows !== 0) {
            throw new StaffBookingManagementException('The booking slot reservation count is inconsistent. No change was made.');
        }

        // Existing local installs may still have the legacy update trigger.
        $counterQuery = $pdo->prepare('SELECT reserved_count FROM booking_slots WHERE id = ? FOR UPDATE');
        $counterQuery->execute([$slotId]);
        $currentReservedCount = $counterQuery->fetchColumn();

        $countQuery = $pdo->prepare(
            'SELECT COUNT(*) FROM bookings WHERE booking_slot_id = ? AND status IN (?, ?)'
        );
        $countQuery->execute([$slotId, 'Pending', 'Confirmed']);
        $activeBookings = (int) $countQuery->fetchColumn();

        if (
            $currentReservedCount === false
            || $previousReservedCount < 1
            || (int) $currentReservedCount !== $previousReservedCount - 1
            || $activeBookings !== $previousReservedCount - 1
        ) {
            throw new StaffBookingManagementException('The booking slot reservation count is inconsistent. No change was made.');
        }
    }

    private static function recordActivity(
        PDO $pdo,
        string $staffId,
        string $bookingId,
        string $action,
        string $details
    ): void {
        $query = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $query->execute([$staffId, $action, 'Booking', $bookingId, $details]);
    }

    private static function createLaundryOrderForBooking(
        PDO $pdo,
        string $bookingId,
        string $staffId,
        array $booking
    ): void {
        $existingOrder = $pdo->prepare(
            'SELECT id
             FROM laundry_orders
             WHERE booking_id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $existingOrder->execute([$bookingId]);
        if ($existingOrder->fetchColumn() !== false) {
            throw new StaffBookingManagementException(
                'A laundry order has already been created for this booking. Reload the booking.'
            );
        }

        $itemsQuery = $pdo->prepare(
            'SELECT
                bi.service_id,
                bi.service_price_id,
                bi.fragrance_id,
                bi.service_name_snapshot,
                bi.pricing_mode_snapshot,
                bi.unit_price_snapshot,
                bi.estimated_total_snapshot,
                bi.estimated_quantity,
                bi.estimated_weight,
                COALESCE(NULLIF(bi.fragrance_name_snapshot, \'\'), f.name) AS fragrance_name
             FROM booking_items AS bi
             LEFT JOIN fragrances AS f ON f.id = bi.fragrance_id
             WHERE bi.booking_id = ?
             ORDER BY bi.id
             FOR UPDATE'
        );
        $itemsQuery->execute([$bookingId]);
        $bookingItems = $itemsQuery->fetchAll();
        if ($bookingItems === []) {
            throw new StaffBookingManagementException(
                'This booking has no laundry items and cannot create an order.'
            );
        }

        $totalCents = 0;
        foreach ($bookingItems as $item) {
            if (
                $item['service_name_snapshot'] === null
                || $item['pricing_mode_snapshot'] === null
                || $item['unit_price_snapshot'] === null
                || $item['estimated_total_snapshot'] === null
            ) {
                throw new StaffBookingManagementException(
                    'This legacy booking has no complete price snapshot and cannot create an order.'
                );
            }
            $totalCents += self::amountToCents((string) $item['estimated_total_snapshot']);
        }
        if ($totalCents < 1 || $totalCents > 9999999999) {
            throw new StaffBookingManagementException(
                'The booking order total is outside the supported database amount range.'
            );
        }

        $dateQuery = $pdo->prepare('SELECT DATE_FORMAT(CURRENT_DATE(), ?)');
        $dateQuery->execute(['%Y%m%d']);
        $databaseDate = (string) $dateQuery->fetchColumn();
        if (preg_match('/^[0-9]{8}$/', $databaseDate) !== 1) {
            throw new RuntimeException('The database date could not be used for booking order numbering.');
        }
        $orderNumber = 'LO-' . $databaseDate . '-' . strtoupper(bin2hex(random_bytes(6)));

        $insertOrder = $pdo->prepare(
            'INSERT INTO laundry_orders
                (
                    booking_id,
                    customer_id,
                    customer_name_snapshot,
                    created_by,
                    order_number,
                    status,
                    total_amount,
                    payment_status,
                    preferred_pickup_date,
                    preferred_pickup_slot_type_id
                )
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertOrder->execute([
            $bookingId,
            (string) $booking['customer_id'],
            $booking['customer_name'] === null ? null : trim((string) $booking['customer_name']),
            $staffId,
            $orderNumber,
            'Received',
            self::centsToDecimal($totalCents),
            'Unpaid',
            $booking['preferred_pickup_date'],
            $booking['preferred_pickup_slot_type_id'],
        ]);
        $orderId = (string) $pdo->lastInsertId();

        $insertItem = $pdo->prepare(
            'INSERT INTO order_items
                (
                    order_id,
                    service_id,
                    fragrance_id,
                    service_price_id,
                    service_name,
                    pricing_mode,
                    fragrance_name,
                    quantity,
                    weight,
                    unit_price,
                    line_total
                )
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($bookingItems as $item) {
            $insertItem->execute([
                $orderId,
                $item['service_id'],
                $item['fragrance_id'],
                $item['service_price_id'],
                $item['service_name_snapshot'],
                $item['pricing_mode_snapshot'],
                $item['fragrance_name'] ?? 'No Fragrance',
                $item['estimated_quantity'],
                $item['estimated_weight'],
                $item['unit_price_snapshot'],
                $item['estimated_total_snapshot'],
            ]);
        }

        $history = $pdo->prepare(
            'INSERT INTO order_status_history (order_id, changed_by, status, notes)
             VALUES (?, ?, ?, ?)'
        );
        $history->execute([
            $orderId,
            $staffId,
            'Received',
            'Laundry order created from confirmed Customer booking.',
        ]);

        $activity = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $activity->execute([
            $staffId,
            'booking.laundry_order_created',
            'LaundryOrder',
            $orderId,
            'Laundry order ' . $orderNumber . ' created from confirmed booking ' . $booking['booking_number'] . '.',
        ]);
    }

    private static function amountToCents(string $amount): int
    {
        if (preg_match('/^([0-9]{1,8})\.([0-9]{2})$/', $amount, $matches) !== 1) {
            throw new StaffBookingManagementException(
                'The booking contains an invalid price snapshot.'
            );
        }
        return ((int) $matches[1] * 100) + (int) $matches[2];
    }

    private static function centsToDecimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function createConfirmationNotification(
        PDO $pdo,
        string $customerId,
        string $type,
        string $title,
        string $message
    ): void {
        $customerQuery = $pdo->prepare(
            'SELECT u.id
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ? AND u.status = ?
             LIMIT 1'
        );
        $customerQuery->execute([$customerId, 'Customer', 'Active']);
        if ($customerQuery->fetchColumn() === false) {
            return;
        }

        $existingQuery = $pdo->prepare(
            'SELECT id
             FROM notifications
             WHERE user_id = ? AND title = ? AND message = ? AND type = ?
             LIMIT 1
             FOR UPDATE'
        );
        $existingQuery->execute([$customerId, $title, $message, $type]);
        if ($existingQuery->fetchColumn() !== false) {
            return;
        }

        $insert = $pdo->prepare(
            'INSERT INTO notifications (user_id, order_id, title, message, type)
             VALUES (?, NULL, ?, ?, ?)'
        );
        $insert->execute([$customerId, $title, $message, $type]);
    }
}
