<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';

class StaffReleaseManagementException extends RuntimeException
{
}

final class StaffReleaseConflictException extends StaffReleaseManagementException
{
}

final class StaffReleaseManagement
{
    public const READY_STATUS = 'Ready for Pick-Up';
    public const RELEASED_STATUS = 'Released';

    public static function validateOrderId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffReleaseManagementException('Select a valid order.');
        }

        return $value;
    }

    public static function summary(): array
    {
        $query = Database::connection()->prepare(
            'SELECT
                COUNT(*) AS ready_orders,
                COALESCE(SUM(
                    o.payment_status = ?
                    AND COALESCE(payment_totals.amount_paid, 0.00) = o.total_amount
                ), 0) AS eligible_orders,
                COALESCE(SUM(
                    NOT (
                        o.payment_status = ?
                        AND COALESCE(payment_totals.amount_paid, 0.00) = o.total_amount
                    )
                ), 0) AS payment_holds,
                COALESCE(SUM(
                    GREATEST(o.total_amount - COALESCE(payment_totals.amount_paid, 0.00), 0.00)
                ), 0.00) AS remaining_balance
             FROM laundry_orders AS o
             LEFT JOIN (
                SELECT order_id, SUM(amount) AS amount_paid
                FROM payments
                GROUP BY order_id
             ) AS payment_totals ON payment_totals.order_id = o.id
             WHERE o.status = ?'
        );
        $query->execute(['Paid', 'Paid', self::READY_STATUS]);
        $summary = $query->fetch();
        if ($summary === false) {
            throw new RuntimeException('Pick-up summary could not be calculated.');
        }

        return [
            'ready_orders' => (int) $summary['ready_orders'],
            'eligible_orders' => (int) $summary['eligible_orders'],
            'payment_holds' => (int) $summary['payment_holds'],
            'remaining_balance' => (string) $summary['remaining_balance'],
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
            throw new StaffReleaseManagementException('Select a valid results page.');
        }

        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.booking_id,
                b.booking_number,
                o.status AS order_status,
                o.payment_status,
                o.total_amount,
                o.completed_at,
                o.created_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                COALESCE(
                    NULLIF(o.customer_name_snapshot, \'\'),
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\'))
                ) AS customer_name,
                u.username AS customer_username,
                COALESCE(payment_totals.amount_paid, 0.00) AS amount_paid,
                GREATEST(o.total_amount - COALESCE(payment_totals.amount_paid, 0.00), 0.00) AS remaining_balance,
                CASE
                    WHEN COALESCE(payment_totals.amount_paid, 0.00) = o.total_amount THEN 1
                    ELSE 0
                END AS balance_is_zero,
                CASE
                    WHEN COALESCE(payment_totals.amount_paid, 0.00) > o.total_amount THEN 1
                    ELSE 0
                END AS has_overpayment
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             LEFT JOIN (
                SELECT order_id, SUM(amount) AS amount_paid
                FROM payments
                GROUP BY order_id
             ) AS payment_totals ON payment_totals.order_id = o.id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY o.completed_at ASC, o.created_at ASC, o.id ASC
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
                o.payment_status,
                o.total_amount,
                o.completed_at,
                o.created_at,
                o.preferred_pickup_date,
                pickup_type.start_time AS preferred_pickup_start_time,
                pickup_type.end_time AS preferred_pickup_end_time,
                COALESCE(
                    NULLIF(o.customer_name_snapshot, \'\'),
                    CONCAT_WS(\' \', NULLIF(cp.first_name, \'\'), NULLIF(cp.last_name, \'\'))
                ) AS customer_name,
                u.username AS customer_username,
                COALESCE(payment_totals.amount_paid, 0.00) AS amount_paid,
                GREATEST(o.total_amount - COALESCE(payment_totals.amount_paid, 0.00), 0.00) AS remaining_balance,
                CASE
                    WHEN COALESCE(payment_totals.amount_paid, 0.00) = o.total_amount THEN 1
                    ELSE 0
                END AS balance_is_zero,
                CASE
                    WHEN COALESCE(payment_totals.amount_paid, 0.00) > o.total_amount THEN 1
                    ELSE 0
                END AS has_overpayment
             FROM laundry_orders AS o
             LEFT JOIN bookings AS b ON b.id = o.booking_id
             LEFT JOIN booking_slot_types AS pickup_type
                ON pickup_type.id = o.preferred_pickup_slot_type_id
             LEFT JOIN users AS u ON u.id = o.customer_id AND u.role = \'Customer\'
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             LEFT JOIN (
                SELECT order_id, SUM(amount) AS amount_paid
                FROM payments
                WHERE order_id = ?
                GROUP BY order_id
             ) AS payment_totals ON payment_totals.order_id = o.id
             WHERE o.id = ? AND o.status = ?
             LIMIT 1'
        );
        $query->execute([$orderId, $orderId, self::READY_STATUS]);
        $order = $query->fetch();

        return $order === false ? null : $order;
    }

    public static function items(mixed $rawOrderId): array
    {
        $orderId = self::validateOrderId($rawOrderId);
        $query = Database::connection()->prepare(
            'SELECT
                service_name,
                COALESCE(NULLIF(fragrance_name, \'\'), \'No Fragrance\') AS fragrance_name,
                quantity,
                weight,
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

    public static function canRelease(array $order): bool
    {
        return ($order['order_status'] ?? null) === self::READY_STATUS
            && ($order['payment_status'] ?? null) === 'Paid'
            && (int) ($order['balance_is_zero'] ?? 0) === 1
            && (int) ($order['has_overpayment'] ?? 0) === 0;
    }

    public static function release(mixed $rawOrderId, mixed $rawStaffId): array
    {
        $orderId = self::validateOrderId($rawOrderId);
        $staffId = self::validateStaffId($rawStaffId);
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $staffQuery = $pdo->prepare(
                'SELECT id
                 FROM users
                 WHERE id = ? AND role = ? AND status = ?
                 LOCK IN SHARE MODE'
            );
            $staffQuery->execute([$staffId, 'Staff', 'Active']);
            if ($staffQuery->fetchColumn() === false) {
                throw new StaffReleaseManagementException('Your Staff account is no longer active.');
            }

            $orderQuery = $pdo->prepare(
                'SELECT id, order_number, status, payment_status, total_amount, customer_id
                 FROM laundry_orders
                 WHERE id = ?
                 FOR UPDATE'
            );
            $orderQuery->execute([$orderId]);
            $order = $orderQuery->fetch();
            if ($order === false) {
                throw new StaffReleaseManagementException('Order not found.');
            }
            if ($order['status'] === self::RELEASED_STATUS) {
                throw new StaffReleaseConflictException('This order has already been released.');
            }
            if ($order['status'] !== self::READY_STATUS) {
                throw new StaffReleaseConflictException('Only orders marked Ready for Pick-Up can be released.');
            }
            if ($order['payment_status'] !== 'Paid') {
                throw new StaffReleaseConflictException('The order must have Paid status before release.');
            }

            $balanceQuery = $pdo->prepare(
                'SELECT
                    COALESCE(SUM(p.amount), 0.00) AS amount_paid,
                    GREATEST(o.total_amount - COALESCE(SUM(p.amount), 0.00), 0.00) AS remaining_balance,
                    CASE
                        WHEN COALESCE(SUM(p.amount), 0.00) = o.total_amount THEN 1
                        ELSE 0
                    END AS balance_is_zero,
                    CASE
                        WHEN COALESCE(SUM(p.amount), 0.00) > o.total_amount THEN 1
                        ELSE 0
                    END AS has_overpayment
                 FROM laundry_orders AS o
                 LEFT JOIN payments AS p ON p.order_id = o.id
                 WHERE o.id = ?
                 GROUP BY o.id, o.total_amount'
            );
            $balanceQuery->execute([$orderId]);
            $balance = $balanceQuery->fetch();
            if ($balance === false) {
                throw new StaffReleaseManagementException('The order balance could not be calculated.');
            }
            if (!self::canRelease([
                'order_status' => $order['status'],
                'payment_status' => $order['payment_status'],
                'balance_is_zero' => $balance['balance_is_zero'],
                'has_overpayment' => $balance['has_overpayment'],
            ])) {
                if ((int) $balance['has_overpayment'] === 1) {
                    throw new StaffReleaseConflictException(
                        'Recorded payments exceed the order total. Reconcile the balance before release.'
                    );
                }

                throw new StaffReleaseConflictException(
                    'The recalculated payment balance is not exactly zero. The order cannot be released.'
                );
            }

            $update = $pdo->prepare(
                'UPDATE laundry_orders
                 SET status = ?, completed_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = ? AND payment_status = ?'
            );
            $update->execute([
                self::RELEASED_STATUS,
                $orderId,
                self::READY_STATUS,
                'Paid',
            ]);
            if ($update->rowCount() !== 1) {
                throw new StaffReleaseConflictException(
                    'The order changed before release completed. Reload the pick-up queue and try again.'
                );
            }

            $history = $pdo->prepare(
                'INSERT INTO order_status_history (order_id, changed_by, status, notes)
                 VALUES (?, ?, ?, ?)'
            );
            $history->execute([
                $orderId,
                $staffId,
                self::RELEASED_STATUS,
                null,
            ]);

            $activity = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $activity->execute([
                $staffId,
                'order.released',
                'LaundryOrder',
                $orderId,
                'Order ' . $order['order_number'] . ' released after full payment.',
            ]);

            if ($order['customer_id'] !== null) {
                self::createCustomerNotification(
                    $pdo,
                    $orderId,
                    (string) $order['customer_id'],
                    'Released',
                    'Order Completed!',
                    'Your laundry has been successfully released. Thank you for choosing Hinlo Laundry Hub!'
                );
            }

            $pdo->commit();

            return [
                'order_number' => (string) $order['order_number'],
                'status' => self::RELEASED_STATUS,
            ];
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function createCustomerNotification(
        PDO $pdo,
        string $orderId,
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
             WHERE order_id = ? AND type = ?
             LIMIT 1
             FOR UPDATE'
        );
        $existingQuery->execute([$orderId, $type]);
        if ($existingQuery->fetchColumn() !== false) {
            return;
        }

        $insert = $pdo->prepare(
            'INSERT INTO notifications (user_id, order_id, title, message, type)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([$customerId, $orderId, $title, $message, $type]);
    }

    private static function filters(array $filters): array
    {
        $where = ['o.status = ?'];
        $parameters = [self::READY_STATUS];
        $search = $filters['search'] ?? '';
        $source = $filters['source'] ?? 'all';

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new StaffReleaseManagementException('Enter a valid search term.');
        }
        if (!is_string($source) || !in_array($source, ['all', 'booking', 'walkin'], true)) {
            throw new StaffReleaseManagementException('Select a valid order source.');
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

    private static function validateStaffId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffReleaseManagementException('Select a valid Staff account.');
        }

        return $value;
    }
}
