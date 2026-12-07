<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

class StaffOrderHistoryManagementException extends RuntimeException
{
}

final class StaffOrderHistoryManagement
{
    public const RELEASED_STATUS = 'Released';

    public static function validateOrderId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffOrderHistoryManagementException('Select a valid order.');
        }

        return $value;
    }

    public static function count(array $filters): int
    {
        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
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
            throw new StaffOrderHistoryManagementException('Select a valid results page.');
        }

        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.booking_id,
                b.booking_number,
                COALESCE(
                    NULLIF(o.customer_name_snapshot, \'\'),
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\'))
                ) AS customer_name,
                u.username AS customer_username,
                o.total_amount,
                o.payment_status,
                o.completed_at
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY o.completed_at DESC, o.id DESC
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

    public static function details(mixed $rawOrderId): ?array
    {
        $orderId = self::validateOrderId($rawOrderId);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.booking_id,
                b.booking_number,
                o.status AS order_status,
                COALESCE(
                    NULLIF(o.customer_name_snapshot, \'\'),
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\'))
                ) AS customer_name,
                u.username AS customer_username,
                o.total_amount,
                o.payment_status,
                o.completed_at
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE o.id = ? AND o.status = ?
             LIMIT 1'
        );
        $query->execute([$orderId, self::RELEASED_STATUS]);
        $order = $query->fetch();

        return $order === false ? null : $order;
    }

    public static function servicesForOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        if (count($orderIds) > 100) {
            throw new StaffOrderHistoryManagementException('Too many orders were requested.');
        }

        $orderIds = array_map(
            static function (mixed $orderId): string {
                if (!is_int($orderId) && !is_string($orderId)) {
                    throw new StaffOrderHistoryManagementException('Select a valid order.');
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
                COALESCE(NULLIF(fragrance_name, \'\'), \'No Fragrance\') AS fragrance_name
             FROM order_items
             WHERE order_id IN (' . $placeholders . ')
             ORDER BY order_id, id'
        );
        foreach ($orderIds as $index => $orderId) {
            $query->bindValue($index + 1, $orderId, PDO::PARAM_STR);
        }
        $query->execute();

        $servicesByOrder = [];
        foreach ($query->fetchAll() as $row) {
            $servicesByOrder[(string) $row['order_id']][] =
                $row['service_name'] . ' (' . $row['fragrance_name'] . ')';
        }

        return $servicesByOrder;
    }

    public static function items(mixed $rawOrderId): array
    {
        $orderId = self::validateOrderId($rawOrderId);
        $query = Database::connection()->prepare(
            'SELECT
                service_name,
                category_name,
                COALESCE(NULLIF(fragrance_name, \'\'), \'No Fragrance\') AS fragrance_name,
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

    public static function paymentHistory(mixed $rawOrderId): array
    {
        $orderId = self::validateOrderId($rawOrderId);
        $query = Database::connection()->prepare(
            'SELECT
                p.payment_number,
                p.amount,
                p.payment_method,
                p.reference_number,
                p.paid_at,
                p.notes,
                u.username AS recorded_by
             FROM payments AS p
             LEFT JOIN users AS u ON u.id = p.recorded_by
             WHERE p.order_id = ?
             ORDER BY p.paid_at ASC, p.id ASC'
        );
        $query->execute([$orderId]);

        return $query->fetchAll();
    }

    private static function filters(array $filters): array
    {
        $where = ['o.status = ?'];
        $parameters = [self::RELEASED_STATUS];
        $search = $filters['search'] ?? '';
        $dateFrom = self::validateDate($filters['date_from'] ?? '');
        $dateTo = self::validateDate($filters['date_to'] ?? '');

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new StaffOrderHistoryManagementException('Enter a valid search term.');
        }
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new StaffOrderHistoryManagementException('The start date must not be after the end date.');
        }

        if ($dateFrom !== '') {
            $where[] = 'o.completed_at >= ?';
            $parameters[] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '') {
            $where[] = 'o.completed_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $parameters[] = $dateTo . ' 00:00:00';
        }

        $search = trim($search);
        if ($search !== '') {
            $escapedSearch = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $searchConditions = [
                'o.order_number LIKE ? ESCAPE \'!\'',
                'b.booking_number LIKE ? ESCAPE \'!\'',
                'o.customer_name_snapshot LIKE ? ESCAPE \'!\'',
                'CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\')) LIKE ? ESCAPE \'!\'',
                'u.username LIKE ? ESCAPE \'!\'',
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

    private static function validateDate(mixed $value): string
    {
        if ($value === '') {
            return '';
        }
        if (
            !is_string($value)
            || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) !== 1
            || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
        ) {
            throw new StaffOrderHistoryManagementException('Enter a valid release date.');
        }

        return $value;
    }
}
