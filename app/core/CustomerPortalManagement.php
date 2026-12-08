<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/CustomerManagement.php';
require_once __DIR__ . '/PickupSchedule.php';

class CustomerPortalManagementException extends RuntimeException
{
}

final class CustomerPortalManagement
{
    public const BOOKING_STATUSES = ['Pending', 'Confirmed', 'Cancelled', 'Completed'];
    public const ORDER_STATUSES = [
        'Received',
        'Washing',
        'Drying',
        'Folding',
        'Dry Cleaning',
        'Comforter Cleaning',
        'Ready for Pick-Up',
        'Released',
        'Cancelled',
    ];

    public static function dashboardSummary(mixed $rawCustomerId): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $bookingQuery = Database::connection()->prepare(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(status = ?), 0) AS pending,
                COALESCE(SUM(status = ?), 0) AS confirmed,
                COALESCE(SUM(status = ?), 0) AS completed
             FROM bookings
             WHERE customer_id = ?'
        );
        $bookingQuery->execute(['Pending', 'Confirmed', 'Completed', $customerId]);
        $booking = $bookingQuery->fetch();
        $orderQuery = Database::connection()->prepare(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(status IN (?, ?, ?, ?, ?)), 0) AS processing,
                COALESCE(SUM(status = ?), 0) AS ready,
                COALESCE(SUM(status = ?), 0) AS released
             FROM laundry_orders
             WHERE customer_id = ?'
        );
        $orderQuery->execute([
            'Washing',
            'Drying',
            'Folding',
            'Dry Cleaning',
            'Comforter Cleaning',
            'Ready for Pick-Up',
            'Released',
            $customerId,
        ]);
        $order = $orderQuery->fetch();
        if ($booking === false || $order === false) {
            throw new RuntimeException('Customer dashboard totals could not be calculated.');
        }

        return [
            'bookings' => array_map('intval', $booking),
            'orders' => array_map('intval', $order),
        ];
    }

    public static function recentBookings(mixed $rawCustomerId, int $limit = 5): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        self::validateLimit($limit);
        $query = Database::connection()->prepare(
            'SELECT
                b.id,
                b.booking_number,
                b.status,
                b.created_at,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                b.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                (
                    SELECT GROUP_CONCAT(bi.notes ORDER BY bi.id SEPARATOR \'; \')
                    FROM booking_items AS bi
                    WHERE bi.booking_id = b.id AND bi.notes IS NOT NULL
                ) AS quote_summary
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = b.preferred_pickup_slot_type_id
             WHERE b.customer_id = ?
             ORDER BY b.created_at DESC, b.id DESC
             LIMIT ?'
        );
        $query->bindValue(1, $customerId, PDO::PARAM_STR);
        $query->bindValue(2, $limit, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function recentOrders(mixed $rawCustomerId, int $limit = 5): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        self::validateLimit($limit);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.status,
                o.payment_status,
                o.total_amount,
                o.received_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time
             FROM laundry_orders AS o
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             WHERE o.customer_id = ?
             ORDER BY o.received_at DESC, o.id DESC
             LIMIT ?'
        );
        $query->bindValue(1, $customerId, PDO::PARAM_STR);
        $query->bindValue(2, $limit, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function bookingCount(mixed $rawCustomerId, array $filters): int
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        [$where, $parameters] = self::bookingWhere($customerId, $filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function bookingPage(
        mixed $rawCustomerId,
        array $filters,
        int $limit,
        int $offset
    ): array {
        self::validatePage($limit, $offset);
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        [$where, $parameters] = self::bookingWhere($customerId, $filters);
        $query = Database::connection()->prepare(
            'SELECT
                b.id,
                b.booking_number,
                b.service_type,
                b.status,
                b.notes,
                b.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                b.created_at,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                (
                    SELECT GROUP_CONCAT(bi.notes ORDER BY bi.id SEPARATOR \'; \')
                    FROM booking_items AS bi
                    WHERE bi.booking_id = b.id AND bi.notes IS NOT NULL
                ) AS quote_summary
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = b.preferred_pickup_slot_type_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY b.created_at DESC, b.id DESC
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

    public static function bookingDetails(mixed $rawCustomerId, mixed $rawBookingId): ?array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $bookingId = self::validateRecordId($rawBookingId, 'booking');
        $query = Database::connection()->prepare(
            'SELECT
                b.id,
                b.booking_number,
                b.service_type,
                b.status,
                b.notes,
                b.preferred_pickup_date,
                b.created_at,
                b.updated_at,
                bs.slot_date,
                bst.slot_code,
                bst.start_time,
                bst.end_time,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = b.preferred_pickup_slot_type_id
             WHERE b.id = ? AND b.customer_id = ?
             LIMIT 1'
        );
        $query->execute([$bookingId, $customerId]);
        $booking = $query->fetch();

        return $booking === false ? null : $booking;
    }

    public static function bookingItems(mixed $rawCustomerId, mixed $rawBookingId): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $bookingId = self::validateRecordId($rawBookingId, 'booking');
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
             INNER JOIN bookings AS b ON b.id = bi.booking_id
             LEFT JOIN laundry_categories AS lc ON lc.id = bi.laundry_category_id
             LEFT JOIN fragrances AS f ON f.id = bi.fragrance_id
             WHERE bi.booking_id = ? AND b.customer_id = ?
             ORDER BY bi.id'
        );
        $query->execute([$bookingId, $customerId]);

        return $query->fetchAll();
    }

    public static function orderCount(mixed $rawCustomerId, array $filters = []): int
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        [$where, $parameters] = self::orderWhere($customerId, $filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM laundry_orders AS o
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function orderPage(
        mixed $rawCustomerId,
        array $filters,
        int $limit,
        int $offset
    ): array {
        self::validatePage($limit, $offset);
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        [$where, $parameters] = self::orderWhere($customerId, $filters);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.status,
                o.payment_status,
                o.total_amount,
                o.received_at,
                o.completed_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                COALESCE(paid.total_paid, 0.00) AS total_paid,
                GREATEST(o.total_amount - COALESCE(paid.total_paid, 0.00), 0.00) AS remaining_balance
             FROM laundry_orders AS o
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             LEFT JOIN (
                SELECT order_id, SUM(amount) AS total_paid
                FROM payments
                GROUP BY order_id
             ) AS paid ON paid.order_id = o.id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY o.received_at DESC, o.id DESC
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

    public static function orderDetails(mixed $rawCustomerId, mixed $rawOrderId): ?array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $orderId = self::validateRecordId($rawOrderId, 'order');
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.status,
                o.payment_status,
                o.total_amount,
                o.received_at,
                o.completed_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                COALESCE(paid.total_paid, 0.00) AS total_paid,
                GREATEST(o.total_amount - COALESCE(paid.total_paid, 0.00), 0.00) AS remaining_balance
             FROM laundry_orders AS o
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             LEFT JOIN (
                SELECT order_id, SUM(amount) AS total_paid
                FROM payments
                GROUP BY order_id
             ) AS paid ON paid.order_id = o.id
             WHERE o.id = ? AND o.customer_id = ?
             LIMIT 1'
        );
        $query->execute([$orderId, $customerId]);
        $order = $query->fetch();

        return $order === false ? null : $order;
    }

    public static function orderItems(mixed $rawCustomerId, mixed $rawOrderId): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $orderId = self::validateRecordId($rawOrderId, 'order');
        $query = Database::connection()->prepare(
            'SELECT
                oi.service_name,
                oi.pricing_mode,
                oi.category_name,
                oi.fragrance_name,
                oi.quantity,
                oi.weight,
                oi.unit_price,
                oi.line_total
             FROM order_items AS oi
             INNER JOIN laundry_orders AS o ON o.id = oi.order_id
             WHERE oi.order_id = ? AND o.customer_id = ?
             ORDER BY oi.id'
        );
        $query->execute([$orderId, $customerId]);

        return $query->fetchAll();
    }

    public static function orderStatusHistory(mixed $rawCustomerId, mixed $rawOrderId): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $orderId = self::validateRecordId($rawOrderId, 'order');
        $query = Database::connection()->prepare(
            'SELECT
                h.status,
                h.notes,
                h.changed_at,
                COALESCE(u.username, \'System\') AS changed_by
             FROM order_status_history AS h
             INNER JOIN laundry_orders AS o ON o.id = h.order_id
             LEFT JOIN users AS u ON u.id = h.changed_by
             WHERE h.order_id = ? AND o.customer_id = ?
             ORDER BY h.changed_at, h.id'
        );
        $query->execute([$orderId, $customerId]);

        return $query->fetchAll();
    }

    public static function paymentSummary(mixed $rawCustomerId): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $query = Database::connection()->prepare(
            'SELECT
                (SELECT COUNT(*)
                 FROM payments AS p
                 INNER JOIN laundry_orders AS po ON po.id = p.order_id
                 WHERE po.customer_id = ?) AS payment_count,
                (SELECT COALESCE(SUM(p.amount), 0.00)
                 FROM payments AS p
                 INNER JOIN laundry_orders AS po ON po.id = p.order_id
                 WHERE po.customer_id = ?) AS total_paid,
                (SELECT COALESCE(SUM(
                    GREATEST(o.total_amount - COALESCE(paid.total_paid, 0.00), 0.00)
                 ), 0.00)
                 FROM laundry_orders AS o
                 LEFT JOIN (
                    SELECT order_id, SUM(amount) AS total_paid
                    FROM payments
                    GROUP BY order_id
                 ) AS paid ON paid.order_id = o.id
                 WHERE o.customer_id = ?) AS remaining_balance'
        );
        $query->execute([$customerId, $customerId, $customerId]);
        $summary = $query->fetch();
        if ($summary === false) {
            throw new RuntimeException('Customer payment totals could not be calculated.');
        }

        return $summary;
    }

    public static function paymentCount(mixed $rawCustomerId): int
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM payments AS p
             INNER JOIN laundry_orders AS o ON o.id = p.order_id
             WHERE o.customer_id = ?'
        );
        $query->execute([$customerId]);

        return (int) $query->fetchColumn();
    }

    public static function paymentPage(
        mixed $rawCustomerId,
        int $limit,
        int $offset
    ): array {
        self::validatePage($limit, $offset);
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $query = Database::connection()->prepare(
            'SELECT
                p.payment_number,
                p.amount,
                p.payment_method,
                p.paid_at,
                p.reference_number,
                o.id AS order_id,
                o.order_number,
                o.total_amount AS order_total,
                o.payment_status,
                COALESCE(paid.total_paid, 0.00) AS total_paid,
                GREATEST(o.total_amount - COALESCE(paid.total_paid, 0.00), 0.00) AS remaining_balance
             FROM payments AS p
             INNER JOIN laundry_orders AS o ON o.id = p.order_id
             LEFT JOIN (
                SELECT order_id, SUM(amount) AS total_paid
                FROM payments
                GROUP BY order_id
             ) AS paid ON paid.order_id = o.id
             WHERE o.customer_id = ?
             ORDER BY p.paid_at DESC, p.id DESC
             LIMIT ? OFFSET ?'
        );
        $query->bindValue(1, $customerId, PDO::PARAM_STR);
        $query->bindValue(2, $limit, PDO::PARAM_INT);
        $query->bindValue(3, $offset, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function validateRecordId(mixed $value, string $type): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new CustomerPortalManagementException('Select a valid ' . $type . '.');
        }

        return $value;
    }

    private static function bookingWhere(string $customerId, array $filters): array
    {
        $where = ['b.customer_id = ?'];
        $parameters = [$customerId];
        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';
        $start = $filters['start'] ?? '';
        $end = $filters['end'] ?? '';

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new CustomerPortalManagementException('Search must be 200 characters or fewer.');
        }
        if (!is_string($status) || ($status !== '' && !in_array($status, self::BOOKING_STATUSES, true))) {
            throw new CustomerPortalManagementException('Select a valid booking status.');
        }
        self::validateDateRange($start, $end);

        if (trim($search) !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)) . '%';
            $where[] = 'b.booking_number LIKE ? ESCAPE \'!\'';
            $parameters[] = $pattern;
        }
        if ($status !== '') {
            $where[] = 'b.status = ?';
            $parameters[] = $status;
        }
        if ($start !== '') {
            $where[] = 'bs.slot_date >= ?';
            $parameters[] = $start;
        }
        if ($end !== '') {
            $where[] = 'bs.slot_date <= ?';
            $parameters[] = $end;
        }

        return [$where, $parameters];
    }

    private static function orderWhere(string $customerId, array $filters): array
    {
        $where = ['o.customer_id = ?'];
        $parameters = [$customerId];
        $status = $filters['status'] ?? '';
        if (!is_string($status) || ($status !== '' && !in_array($status, self::ORDER_STATUSES, true))) {
            throw new CustomerPortalManagementException('Select a valid order status.');
        }
        if ($status !== '') {
            $where[] = 'o.status = ?';
            $parameters[] = $status;
        }

        return [$where, $parameters];
    }

    private static function validateDateRange(mixed $start, mixed $end): void
    {
        foreach ([$start, $end] as $date) {
            if ($date !== '' && (
                !is_string($date)
                || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date) !== 1
                || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            )) {
                throw new CustomerPortalManagementException('Enter valid booking dates.');
            }
        }
        if ($start !== '' && $end !== '' && $start > $end) {
            throw new CustomerPortalManagementException('The start date must not be after the end date.');
        }
    }

    private static function validatePage(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new CustomerPortalManagementException('Select a valid results page.');
        }
    }

    private static function validateLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 100) {
            throw new CustomerPortalManagementException('Select a valid results limit.');
        }
    }
}
