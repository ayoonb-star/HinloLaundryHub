<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';

class StaffPaymentManagementException extends RuntimeException
{
}

final class StaffPaymentConflictException extends StaffPaymentManagementException
{
}

final class StaffPaymentManagement
{
    public const PAYMENT_STATUSES = ['Unpaid', 'Partial', 'Paid', 'Refunded'];
    public const PAYMENT_METHODS = ['Cash', 'GCash', 'Bank Transfer', 'Card', 'Other'];

    public static function validateOrderId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffPaymentManagementException('Select a valid order.');
        }

        return $value;
    }

    public static function summary(): array
    {
        $query = Database::connection()->prepare(
            'SELECT
                (SELECT COUNT(*) FROM payments) AS payment_count,
                COALESCE((SELECT SUM(amount) FROM payments), 0.00) AS amount_recorded,
                COALESCE(SUM(o.payment_status = ?), 0) AS unpaid_orders,
                COALESCE(SUM(o.payment_status = ?), 0) AS partial_orders,
                COALESCE(SUM(o.payment_status = ?), 0) AS paid_orders,
                COALESCE(SUM(o.payment_status = ?), 0) AS refunded_orders
             FROM laundry_orders AS o'
        );
        $query->execute(self::PAYMENT_STATUSES);
        $summary = $query->fetch();

        if ($summary === false) {
            throw new RuntimeException('Payment summary could not be calculated.');
        }

        return [
            'payment_count' => (int) $summary['payment_count'],
            'amount_recorded' => (string) $summary['amount_recorded'],
            'unpaid_orders' => (int) $summary['unpaid_orders'],
            'partial_orders' => (int) $summary['partial_orders'],
            'paid_orders' => (int) $summary['paid_orders'],
            'refunded_orders' => (int) $summary['refunded_orders'],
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
            throw new StaffPaymentManagementException('Select a valid results page.');
        }

        [$where, $parameters] = self::filters($filters);
        $query = Database::connection()->prepare(
            'SELECT
                o.id,
                o.order_number,
                o.booking_id,
                b.booking_number,
                o.status AS order_status,
                o.total_amount,
                o.payment_status,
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
                latest_payment.paid_at AS latest_paid_at,
                latest_payment.payment_method AS latest_payment_method,
                recorder.username AS latest_recorded_by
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
             LEFT JOIN payments AS latest_payment
                ON latest_payment.id = (
                    SELECT p.id
                    FROM payments AS p
                    WHERE p.order_id = o.id
                    ORDER BY p.paid_at DESC, p.id DESC
                    LIMIT 1
                )
             LEFT JOIN users AS recorder ON recorder.id = latest_payment.recorded_by
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY o.created_at DESC, o.id DESC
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
                o.total_amount,
                o.payment_status,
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
                GREATEST(o.total_amount - COALESCE(payment_totals.amount_paid, 0.00), 0.00) AS remaining_balance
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
             WHERE o.id = ?
             LIMIT 1'
        );
        $query->execute([$orderId, $orderId]);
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

    public static function history(mixed $rawOrderId): array
    {
        $orderId = self::validateOrderId($rawOrderId);
        $query = Database::connection()->prepare(
            'SELECT
                p.id,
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

    public static function canRecordPayment(array $order): bool
    {
        if (
            !in_array($order['payment_status'] ?? null, ['Unpaid', 'Partial'], true)
            || ($order['order_status'] ?? null) === 'Cancelled'
        ) {
            return false;
        }

        return self::amountToCents((string) ($order['remaining_balance'] ?? '0.00')) > 0;
    }

    public static function formatMoney(mixed $rawAmount): string
    {
        if (
            (!is_string($rawAmount) && !is_int($rawAmount))
            || preg_match('/^([0-9]+)(?:\.([0-9]{1,2}))?$/', (string) $rawAmount, $matches) !== 1
        ) {
            throw new RuntimeException('A database amount could not be formatted.');
        }

        $whole = ltrim($matches[1], '0');
        if ($whole === '') {
            $whole = '0';
        }
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        return '₱' . $whole . '.' . $fraction;
    }

    public static function recordPayment(
        mixed $rawOrderId,
        mixed $rawStaffId,
        mixed $rawAmount,
        mixed $rawMethod,
        mixed $rawReference,
        mixed $rawNotes,
        mixed $rawSubmissionToken
    ): array {
        $orderId = self::validateOrderId($rawOrderId);
        $staffId = self::validateStaffId($rawStaffId);
        $amountCents = self::amountToCents($rawAmount);
        if ($amountCents < 1) {
            throw new StaffPaymentManagementException('Enter a payment amount greater than zero.');
        }
        if (!is_string($rawMethod) || !in_array($rawMethod, self::PAYMENT_METHODS, true)) {
            throw new StaffPaymentManagementException('Select a payment method supported by the database.');
        }
        $reference = self::normalizeOptionalText($rawReference, 100, 'Reference number');
        $notes = self::normalizeOptionalText($rawNotes, 255, 'Notes');
        if (!is_string($rawSubmissionToken) || preg_match('/^[a-f0-9]{64}$/', $rawSubmissionToken) !== 1) {
            throw new StaffPaymentManagementException('Reload the payment form before submitting.');
        }

        $amount = self::centsToDecimal($amountCents);
        $paymentNumber = 'PM-' . strtoupper(substr(hash('sha256', $rawSubmissionToken), 0, 27));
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
                throw new StaffPaymentManagementException('Your Staff account is no longer active.');
            }

            $orderQuery = $pdo->prepare(
                'SELECT id, order_number, status, total_amount, payment_status
                 FROM laundry_orders
                 WHERE id = ?
                 FOR UPDATE'
            );
            $orderQuery->execute([$orderId]);
            $order = $orderQuery->fetch();
            if ($order === false) {
                throw new StaffPaymentManagementException('Order not found.');
            }
            if ($order['status'] === 'Cancelled') {
                throw new StaffPaymentConflictException('Payments cannot be recorded for a cancelled order.');
            }
            if (!in_array($order['payment_status'], ['Unpaid', 'Partial'], true)) {
                throw new StaffPaymentConflictException('This order is already settled or is not eligible for payment.');
            }

            $balanceQuery = $pdo->prepare(
                'SELECT
                    COALESCE(SUM(p.amount), 0.00) AS amount_paid,
                    GREATEST(o.total_amount - COALESCE(SUM(p.amount), 0.00), 0.00) AS remaining_balance
                 FROM laundry_orders AS o
                 LEFT JOIN payments AS p ON p.order_id = o.id
                 WHERE o.id = ?
                 GROUP BY o.id, o.total_amount'
            );
            $balanceQuery->execute([$orderId]);
            $balance = $balanceQuery->fetch();
            if ($balance === false) {
                throw new StaffPaymentManagementException('The order balance could not be calculated.');
            }

            $remainingCents = self::amountToCents((string) $balance['remaining_balance']);
            if ($remainingCents < 1) {
                throw new StaffPaymentConflictException('This order has no remaining balance.');
            }
            if ($amountCents > $remainingCents) {
                throw new StaffPaymentConflictException('The payment amount exceeds the remaining balance.');
            }

            try {
                $insert = $pdo->prepare(
                    'INSERT INTO payments
                        (order_id, recorded_by, payment_number, amount, payment_method, reference_number, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([
                    $orderId,
                    $staffId,
                    $paymentNumber,
                    $amount,
                    $rawMethod,
                    $reference,
                    $notes,
                ]);
            } catch (PDOException $exception) {
                if (
                    isset($exception->errorInfo[1])
                    && (int) $exception->errorInfo[1] === 1062
                ) {
                    throw new StaffPaymentConflictException(
                        'This payment submission has already been processed. Reload the order details.'
                    );
                }

                throw $exception;
            }

            $paymentId = (string) $pdo->lastInsertId();
            $statusQuery = $pdo->prepare(
                'SELECT CASE
                    WHEN COALESCE(SUM(p.amount), 0.00) >= o.total_amount THEN ?
                    ELSE ?
                 END AS payment_status
                 FROM laundry_orders AS o
                 LEFT JOIN payments AS p ON p.order_id = o.id
                 WHERE o.id = ?
                 GROUP BY o.id, o.total_amount'
            );
            $statusQuery->execute(['Paid', 'Partial', $orderId]);
            $newStatus = $statusQuery->fetchColumn();
            if (!in_array($newStatus, ['Partial', 'Paid'], true)) {
                throw new RuntimeException('The updated payment status could not be calculated.');
            }

            $update = $pdo->prepare(
                'UPDATE laundry_orders
                 SET payment_status = ?
                 WHERE id = ? AND payment_status IN (?, ?)'
            );
            $update->execute([$newStatus, $orderId, 'Unpaid', 'Partial']);
            $verifyStatus = $pdo->prepare('SELECT payment_status FROM laundry_orders WHERE id = ?');
            $verifyStatus->execute([$orderId]);
            if ($verifyStatus->fetchColumn() !== $newStatus) {
                throw new RuntimeException('The order payment status could not be saved.');
            }

            $activity = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $activity->execute([
                $staffId,
                'payment.recorded',
                'Payment',
                $paymentId,
                'Manual payment ' . $paymentNumber . ' recorded for order ' . $order['order_number']
                    . ' (' . $amount . ' ' . $rawMethod . ').',
            ]);

            $pdo->commit();

            return [
                'payment_number' => $paymentNumber,
                'amount' => $amount,
                'payment_status' => $newStatus,
            ];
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
        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';
        $source = $filters['source'] ?? 'all';

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new StaffPaymentManagementException('Enter a valid search term.');
        }
        if (!is_string($status) || ($status !== '' && !in_array($status, self::PAYMENT_STATUSES, true))) {
            throw new StaffPaymentManagementException('Select a valid payment status.');
        }
        if (!is_string($source) || !in_array($source, ['all', 'booking', 'walkin'], true)) {
            throw new StaffPaymentManagementException('Select a valid order source.');
        }

        if ($status !== '') {
            $where[] = 'o.payment_status = ?';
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

    private static function validateStaffId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffPaymentManagementException('Select a valid Staff account.');
        }

        return $value;
    }

    private static function amountToCents(mixed $rawAmount): int
    {
        if (
            !is_string($rawAmount)
            || preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/', trim($rawAmount), $matches) !== 1
        ) {
            throw new StaffPaymentManagementException('Enter a valid amount with no more than two decimal places.');
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');

        return ($whole * 100) + $fraction;
    }

    private static function centsToDecimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function normalizeOptionalText(mixed $value, int $maximum, string $label): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new StaffPaymentManagementException('Enter a valid ' . strtolower($label) . '.');
        }
        $text = trim((string) $value);
        if (mb_strlen($text, 'UTF-8') > $maximum) {
            throw new StaffPaymentManagementException($label . ' must be ' . $maximum . ' characters or fewer.');
        }

        return $text === '' ? null : $text;
    }
}
