<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/StaffLaundryQueue.php';

class StaffOrderStatusManagementException extends RuntimeException
{
}

final class StaffOrderStatusConflictException extends StaffOrderStatusManagementException
{
}

final class StaffOrderStatusManagement
{
    private const SERVICE_TYPE_BY_NAME = [
        'wash only' => 'regular',
        'wash & dry' => 'regular',
        'wash-dry-fold' => 'regular',
        'wash, dry & fold' => 'regular',
        'wash, dry, fold & iron' => 'regular',
        'dry only' => 'regular',
        'ironing' => 'regular',
        'dry cleaning' => 'dry_cleaning',
        'comforter cleaning' => 'comforter',
    ];

    public static function workflowForServiceNames(array $serviceNames): ?array
    {
        if ($serviceNames === []) {
            return null;
        }

        $serviceTypes = [];
        foreach ($serviceNames as $serviceName) {
            if (!is_string($serviceName) || trim($serviceName) === '') {
                return null;
            }

            $serviceType = self::SERVICE_TYPE_BY_NAME[mb_strtolower(trim($serviceName), 'UTF-8')] ?? null;
            if ($serviceType === null) {
                return null;
            }
            $serviceTypes[$serviceType] = true;
        }

        $workflow = ['Received'];
        if (isset($serviceTypes['dry_cleaning'])) {
            $workflow[] = 'Dry Cleaning';
        }
        if (isset($serviceTypes['comforter'])) {
            $workflow[] = 'Comforter Cleaning';
        }
        if (isset($serviceTypes['regular'])) {
            array_push($workflow, 'Washing', 'Drying', 'Folding');
        }
        $workflow[] = 'Ready for Pick-Up';
        $workflow[] = 'Released';

        return $workflow;
    }

    public static function nextStatus(
        string $currentStatus,
        array $serviceNames,
        array $statusHistory
    ): ?string
    {
        $workflow = self::workflowForServiceNames($serviceNames);
        if ($workflow === null) {
            return null;
        }

        $processingWorkflow = array_slice($workflow, 0, -1);
        if (
            $statusHistory === []
            || $statusHistory[array_key_last($statusHistory)] !== $currentStatus
        ) {
            return null;
        }
        $completedStatuses = array_slice($statusHistory, 0, -1);

        $position = array_search($currentStatus, $processingWorkflow, true);
        if ($position === false) {
            if (!in_array($currentStatus, ['Washing', 'Drying', 'Folding'], true)) {
                return null;
            }

            foreach (array_slice($processingWorkflow, 1) as $stage) {
                if ($stage !== 'Ready for Pick-Up') {
                    return $stage;
                }
            }

            return null;
        }

        foreach (array_slice($processingWorkflow, 1, max(0, $position - 1)) as $requiredStage) {
            if (!in_array($requiredStage, $completedStatuses, true)) {
                return $requiredStage;
            }
        }

        return $processingWorkflow[$position + 1] ?? null;
    }

    public static function transition(
        mixed $rawOrderId,
        string $staffId,
        mixed $rawNewStatus,
        mixed $rawRemarks
    ): array {
        $orderId = self::validateId($rawOrderId, 'order');
        $staffId = self::validateId($staffId, 'Staff user');

        if (
            !is_string($rawNewStatus)
            || !in_array($rawNewStatus, StaffLaundryQueue::QUEUE_STATUSES, true)
        ) {
            throw new StaffOrderStatusManagementException('Select a valid processing status.');
        }

        if ($rawRemarks !== null && !is_string($rawRemarks)) {
            throw new StaffOrderStatusManagementException('Enter valid remarks.');
        }
        $remarks = trim((string) $rawRemarks);
        if (mb_strlen($remarks, 'UTF-8') > 255) {
            throw new StaffOrderStatusManagementException('Remarks must be 255 characters or fewer.');
        }
        if ($remarks === '') {
            $remarks = null;
        }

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
                throw new StaffOrderStatusManagementException('Your Staff account is no longer active.');
            }

            $orderQuery = $pdo->prepare(
                'SELECT status, customer_id, order_number
                 FROM laundry_orders
                 WHERE id = ?
                 FOR UPDATE'
            );
            $orderQuery->execute([$orderId]);
            $order = $orderQuery->fetch();

            if ($order === false) {
                throw new StaffOrderStatusManagementException('Order not found.');
            }
            $currentStatus = (string) $order['status'];

            if ($rawNewStatus === $currentStatus) {
                throw new StaffOrderStatusConflictException(
                    'This status was already applied. No duplicate history entry was created.'
                );
            }

            $itemsQuery = $pdo->prepare(
                'SELECT service_name
                 FROM order_items
                 WHERE order_id = ?
                 ORDER BY id
                 FOR UPDATE'
            );
            $itemsQuery->execute([$orderId]);
            $serviceNames = array_column($itemsQuery->fetchAll(), 'service_name');
            if (self::workflowForServiceNames($serviceNames) === null) {
                throw new StaffOrderStatusManagementException(
                    'This order contains a service without a configured processing workflow. No status change was saved.'
                );
            }

            $historyQuery = $pdo->prepare(
                'SELECT status
                 FROM order_status_history
                 WHERE order_id = ?
                 ORDER BY changed_at ASC, id ASC
                 FOR UPDATE'
            );
            $historyQuery->execute([$orderId]);
            $statusHistory = array_column($historyQuery->fetchAll(), 'status');
            $expectedStatus = self::nextStatus($currentStatus, $serviceNames, $statusHistory);
            if ($expectedStatus === null) {
                throw new StaffOrderStatusConflictException(
                    'This order cannot be updated in Order Status Management.'
                );
            }
            if ($rawNewStatus !== $expectedStatus) {
                throw new StaffOrderStatusConflictException(
                    'The order status changed or the requested transition is not the next valid step. Reload the order and try again.'
                );
            }

            $update = $pdo->prepare(
                'UPDATE laundry_orders
                 SET status = ?
                 WHERE id = ? AND status = ?'
            );
            $update->execute([$rawNewStatus, $orderId, $currentStatus]);
            if ($update->rowCount() !== 1) {
                throw new StaffOrderStatusConflictException(
                    'The order status changed before the update completed. Reload the order and try again.'
                );
            }

            $history = $pdo->prepare(
                'INSERT INTO order_status_history (order_id, changed_by, status, notes)
                 VALUES (?, ?, ?, ?)'
            );
            $history->execute([$orderId, $staffId, $rawNewStatus, $remarks]);

            $activity = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $activity->execute([
                $staffId,
                'order.status_changed',
                'LaundryOrder',
                $orderId,
                'Order status changed from ' . $currentStatus . ' to ' . $rawNewStatus . '.',
            ]);

            if ($rawNewStatus === 'Ready for Pick-Up' && $order['customer_id'] !== null) {
                self::createCustomerNotification(
                    $pdo,
                    $orderId,
                    (string) $order['customer_id'],
                    'ReadyForPickUp',
                    'Your Laundry Is Ready!',
                    'Your laundry order is now ready for pick-up. Please visit Hinlo Laundry Hub to claim your items.'
                );
            }

            $pdo->commit();

            return [
                'previous_status' => $currentStatus,
                'new_status' => $rawNewStatus,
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

    private static function validateId(mixed $value, string $field): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffOrderStatusManagementException('Select a valid ' . $field . '.');
        }

        return $value;
    }
}
