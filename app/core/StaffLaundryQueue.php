<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';

final class StaffLaundryQueueException extends RuntimeException
{
}

final class StaffLaundryQueue
{
    public const QUEUE_STATUSES = [
        'Received',
        'Washing',
        'Drying',
        'Folding',
        'Dry Cleaning',
        'Comforter Cleaning',
        'Ready for Pick-Up',
    ];

    public const PROCESSING_STATUSES = [
        'Washing',
        'Drying',
        'Folding',
        'Dry Cleaning',
        'Comforter Cleaning',
    ];

    public static function validateOrderId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffLaundryQueueException('Select a valid order.');
        }

        return $value;
    }

    public static function summary(): array
    {
        $processingPlaceholders = implode(
            ', ',
            array_fill(0, count(self::PROCESSING_STATUSES), '?')
        );
        $query = Database::connection()->prepare(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(status = ?), 0) AS waiting,
                COALESCE(SUM(status IN (' . $processingPlaceholders . ')), 0) AS processing,
                COALESCE(SUM(status = ?), 0) AS ready
             FROM laundry_orders
             WHERE status IN (' . implode(', ', array_fill(0, count(self::QUEUE_STATUSES), '?')) . ')'
        );
        $query->execute([
            'Received',
            ...self::PROCESSING_STATUSES,
            'Ready for Pick-Up',
            ...self::QUEUE_STATUSES,
        ]);
        $summary = $query->fetch();

        if ($summary === false) {
            throw new RuntimeException('Laundry queue summary could not be calculated.');
        }

        return [
            'total' => (int) $summary['total'],
            'waiting' => (int) $summary['waiting'],
            'processing' => (int) $summary['processing'],
            'ready' => (int) $summary['ready'],
        ];
    }

    public static function count(array $filters): int
    {
        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM laundry_orders AS o
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function page(array $filters, int $limit, int $offset): array
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new StaffLaundryQueueException('Select a valid results page.');
        }

        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.booking_id,
                b.booking_number,
                o.status,
                o.payment_status,
                o.total_amount,
                o.created_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                COALESCE(
                    NULLIF(o.customer_name_snapshot, \'\'),
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\'))
                ) AS customer_name,
                u.username AS customer_username
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY
                CASE o.status
                    WHEN \'Received\' THEN 0
                    WHEN \'Dry Cleaning\' THEN 1
                    WHEN \'Comforter Cleaning\' THEN 2
                    WHEN \'Washing\' THEN 3
                    WHEN \'Drying\' THEN 4
                    WHEN \'Folding\' THEN 5
                    WHEN \'Ready for Pick-Up\' THEN 6
                    ELSE 7
                END,
                o.created_at ASC,
                o.id ASC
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

    public static function itemsForOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        if (count($orderIds) > 100) {
            throw new StaffLaundryQueueException('Too many orders were requested.');
        }

        $orderIds = array_map(
            static function (mixed $orderId): string {
                if (!is_int($orderId) && !is_string($orderId)) {
                    throw new StaffLaundryQueueException('Select a valid order.');
                }

                return self::validateOrderId((string) $orderId);
            },
            array_values($orderIds)
        );
        $placeholders = implode(', ', array_fill(0, count($orderIds), '?'));
        $query = Database::connection()->prepare(
            'SELECT
                order_id,
                service_name,
                category_name,
                quantity,
                weight
             FROM order_items
             WHERE order_id IN (' . $placeholders . ')
             ORDER BY order_id, id'
        );

        foreach ($orderIds as $index => $orderId) {
            $query->bindValue($index + 1, $orderId, PDO::PARAM_STR);
        }
        $query->execute();

        $itemsByOrder = [];
        foreach ($query->fetchAll() as $item) {
            $itemsByOrder[(string) $item['order_id']][] = $item;
        }

        return $itemsByOrder;
    }

    public static function details(string $orderId): ?array
    {
        $orderId = self::validateOrderId($orderId);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.booking_id,
                b.booking_number,
                o.status,
                o.payment_status,
                o.total_amount,
                o.received_at,
                o.created_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                COALESCE(
                    NULLIF(o.customer_name_snapshot, \'\'),
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\'))
                ) AS customer_name,
                u.username AS customer_username,
                cp.phone AS customer_phone
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE o.id = ?
               AND o.status IN (' . implode(', ', array_fill(0, count(self::QUEUE_STATUSES), '?')) . ')
             LIMIT 1'
        );
        $query->execute([$orderId, ...self::QUEUE_STATUSES]);
        $order = $query->fetch();

        return $order === false ? null : $order;
    }

    public static function items(string $orderId): array
    {
        $orderId = self::validateOrderId($orderId);
        $query = Database::connection()->prepare(
            'SELECT
                service_name,
                pricing_mode,
                category_name,
                fragrance_name,
                quantity,
                weight,
                unit_price,
                line_total
             FROM order_items
             WHERE order_id = ?
             ORDER BY id'
        );
        $query->execute([$orderId]);

        return $query->fetchAll();
    }

    public static function statusHistory(string $orderId): array
    {
        $orderId = self::validateOrderId($orderId);
        $query = Database::connection()->prepare(
            'SELECT
                h.status,
                h.notes,
                h.changed_at,
                u.username AS changed_by_username
             FROM order_status_history AS h
             LEFT JOIN users AS u ON u.id = h.changed_by
             WHERE h.order_id = ?
             ORDER BY h.changed_at ASC, h.id ASC'
        );
        $query->execute([$orderId]);

        return $query->fetchAll();
    }

    private static function filters(array $filters): array
    {
        $where = [
            'o.status IN (' . implode(', ', array_fill(0, count(self::QUEUE_STATUSES), '?')) . ')',
        ];
        $parameters = self::QUEUE_STATUSES;
        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';
        $source = $filters['source'] ?? 'all';

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new StaffLaundryQueueException('Enter a valid search term.');
        }
        if (!is_string($status) || ($status !== '' && !in_array($status, self::QUEUE_STATUSES, true))) {
            throw new StaffLaundryQueueException('Select a valid queue status.');
        }
        if (!is_string($source) || !in_array($source, ['all', 'booking', 'walkin'], true)) {
            throw new StaffLaundryQueueException('Select a valid order source.');
        }

        if ($status !== '') {
            $where[] = 'o.status = ?';
            $parameters[] = $status;
        }
        if ($source === 'booking') {
            $where[] = 'o.booking_id IS NOT NULL';
        } elseif ($source === 'walkin') {
            $where[] = 'o.booking_id IS NULL';
        }

        $search = trim($search);
        if ($search !== '') {
            $escapedSearch = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $searchConditions = [
                'o.order_number LIKE ? ESCAPE \'!\'',
                'o.customer_name_snapshot LIKE ? ESCAPE \'!\'',
                'CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\')) LIKE ? ESCAPE \'!\'',
                'u.username LIKE ? ESCAPE \'!\'',
                'cp.phone LIKE ? ESCAPE \'!\'',
            ];
            $parameters = array_merge(
                $parameters,
                array_fill(0, count($searchConditions), $escapedSearch)
            );
            if (preg_match('/^[0-9]{1,20}$/', $search) === 1) {
                $searchConditions[] = 'CAST(o.id AS CHAR) = ?';
                $parameters[] = $search;
            }

            $where[] = '(' . implode(' OR ', $searchConditions) . ')';
        }

        return [$where, $parameters];
    }
}
