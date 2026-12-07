<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

class AdminReportManagementException extends RuntimeException
{
}

final class AdminReportManagement
{
    public static function resolveDates(mixed $rawPeriod, mixed $rawStart, mixed $rawEnd): array
    {
        if (!is_string($rawPeriod) || !in_array($rawPeriod, ['today', 'this_week', 'this_month', 'custom'], true)) {
            throw new AdminReportManagementException('Select a supported reporting period.');
        }

        if ($rawPeriod === 'custom') {
            $start = self::validateDate($rawStart);
            $end = self::validateDate($rawEnd);
            if ($start > $end) {
                throw new AdminReportManagementException('The start date must not be after the end date.');
            }

            return [$start, $end, $rawPeriod];
        }

        $today = (string) Database::connection()->query('SELECT CURRENT_DATE()')->fetchColumn();
        $date = new DateTimeImmutable($today);
        if ($rawPeriod === 'today') {
            $startDate = $date;
        } elseif ($rawPeriod === 'this_week') {
            $startDate = $date->modify('monday this week');
        } else {
            $startDate = $date->modify('first day of this month');
        }

        return [$startDate->format('Y-m-d'), $today, $rawPeriod];
    }

    public static function report(string $startDate, string $endDate): array
    {
        $pdo = Database::connection();
        $bookingQuery = $pdo->prepare(
            'SELECT status, COUNT(*) AS total
             FROM bookings
             WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
             GROUP BY status'
        );
        $bookingQuery->execute([$startDate, $endDate]);

        $orderQuery = $pdo->prepare(
            'SELECT status, COUNT(*) AS total
             FROM laundry_orders
             WHERE received_at >= ? AND received_at < DATE_ADD(?, INTERVAL 1 DAY)
             GROUP BY status'
        );
        $orderQuery->execute([$startDate, $endDate]);

        $paymentQuery = $pdo->prepare(
            "SELECT COUNT(*) AS payment_count, COALESCE(SUM(p.amount), 0.00) AS revenue
             FROM payments AS p
             INNER JOIN laundry_orders AS o ON o.id = p.order_id
             WHERE p.paid_at >= ? AND p.paid_at < DATE_ADD(?, INTERVAL 1 DAY)
               AND o.status <> 'Cancelled'
               AND o.payment_status <> 'Refunded'"
        );
        $paymentQuery->execute([$startDate, $endDate]);

        $methodQuery = $pdo->prepare(
            "SELECT p.payment_method, COUNT(*) AS payment_count, SUM(p.amount) AS amount
             FROM payments AS p
             INNER JOIN laundry_orders AS o ON o.id = p.order_id
             WHERE p.paid_at >= ? AND p.paid_at < DATE_ADD(?, INTERVAL 1 DAY)
               AND o.status <> 'Cancelled'
               AND o.payment_status <> 'Refunded'
             GROUP BY p.payment_method
             ORDER BY amount DESC, p.payment_method"
        );
        $methodQuery->execute([$startDate, $endDate]);

        $balanceQuery = $pdo->prepare(
            "SELECT
                COALESCE(SUM(GREATEST(o.total_amount - COALESCE(paid.total_paid, 0.00), 0.00)), 0.00) AS outstanding,
                COALESCE(SUM(o.payment_status = 'Unpaid'), 0) AS unpaid_orders,
                COALESCE(SUM(o.payment_status = 'Partial'), 0) AS partial_orders,
                COALESCE(SUM(o.payment_status = 'Paid'), 0) AS paid_orders
             FROM laundry_orders AS o
             LEFT JOIN (
                 SELECT order_id, SUM(amount) AS total_paid
                 FROM payments
                 GROUP BY order_id
             ) AS paid ON paid.order_id = o.id
             WHERE o.received_at >= ? AND o.received_at < DATE_ADD(?, INTERVAL 1 DAY)
               AND o.status <> 'Cancelled'
               AND o.payment_status <> 'Refunded'"
        );
        $balanceQuery->execute([$startDate, $endDate]);

        $serviceQuery = $pdo->prepare(
            "SELECT oi.service_name,
                    COUNT(DISTINCT oi.order_id) AS order_count,
                    COUNT(*) AS line_count,
                    COALESCE(SUM(oi.quantity), 0) AS total_quantity,
                    COALESCE(SUM(oi.weight), 0.00) AS total_weight,
                    COALESCE(SUM(oi.line_total), 0.00) AS line_total
             FROM order_items AS oi
             INNER JOIN laundry_orders AS o ON o.id = oi.order_id
             WHERE o.received_at >= ? AND o.received_at < DATE_ADD(?, INTERVAL 1 DAY)
               AND o.status <> 'Cancelled'
               AND o.payment_status <> 'Refunded'
             GROUP BY oi.service_name
             ORDER BY order_count DESC, oi.service_name"
        );
        $serviceQuery->execute([$startDate, $endDate]);

        return [
            'bookings' => self::statusMap(
                $bookingQuery->fetchAll(),
                ['Pending', 'Confirmed', 'Cancelled', 'Completed']
            ),
            'orders' => self::statusMap(
                $orderQuery->fetchAll(),
                [
                    'Received',
                    'Washing',
                    'Drying',
                    'Folding',
                    'Dry Cleaning',
                    'Comforter Cleaning',
                    'Ready for Pick-Up',
                    'Released',
                    'Cancelled',
                ]
            ),
            'payments' => $paymentQuery->fetch() ?: ['payment_count' => 0, 'revenue' => '0.00'],
            'payment_methods' => $methodQuery->fetchAll(),
            'balances' => $balanceQuery->fetch() ?: [
                'outstanding' => '0.00',
                'unpaid_orders' => 0,
                'partial_orders' => 0,
                'paid_orders' => 0,
            ],
            'services' => $serviceQuery->fetchAll(),
        ];
    }

    private static function statusMap(array $rows, array $statuses): array
    {
        $result = array_fill_keys($statuses, 0);
        foreach ($rows as $row) {
            if (array_key_exists($row['status'], $result)) {
                $result[$row['status']] = (int) $row['total'];
            }
        }

        return $result;
    }

    private static function validateDate(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) !== 1
            || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
        ) {
            throw new AdminReportManagementException('Enter a valid date.');
        }

        return $value;
    }
}
