<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/CustomerManagement.php';

class CustomerNotificationManagementException extends RuntimeException
{
}

final class CustomerNotificationManagement
{
    public static function validateNotificationId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new CustomerNotificationManagementException('Select a valid notification.');
        }

        return $value;
    }

    public static function summary(mixed $rawCustomerId): array
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $query = Database::connection()->prepare(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(is_read = 0), 0) AS unread,
                COALESCE(SUM(is_read = 1), 0) AS read_count
             FROM notifications
             WHERE user_id = ?'
        );
        $query->execute([$customerId]);
        $summary = $query->fetch();
        if ($summary === false) {
            throw new RuntimeException('Customer notification summary could not be calculated.');
        }

        return [
            'total' => (int) $summary['total'],
            'unread' => (int) $summary['unread'],
            'read' => (int) $summary['read_count'],
        ];
    }

    public static function count(mixed $rawCustomerId, array $filters): int
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        [$where, $parameters] = self::where($customerId, $filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM notifications AS n
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function page(
        mixed $rawCustomerId,
        array $filters,
        int $limit,
        int $offset
    ): array {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new CustomerNotificationManagementException('Select a valid results page.');
        }

        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        [$where, $parameters] = self::where($customerId, $filters);
        $query = Database::connection()->prepare(
            'SELECT id, order_id, title, message, type, is_read, read_at, created_at
             FROM notifications AS n
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY created_at DESC, id DESC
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

    public static function markRead(mixed $rawNotificationId, mixed $rawCustomerId): bool
    {
        $notificationId = self::validateNotificationId($rawNotificationId);
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            self::lockActiveCustomer($pdo, $customerId);
            $notificationQuery = $pdo->prepare(
                'SELECT is_read
                 FROM notifications
                 WHERE id = ? AND user_id = ?
                 FOR UPDATE'
            );
            $notificationQuery->execute([$notificationId, $customerId]);
            $isRead = $notificationQuery->fetchColumn();
            if ($isRead === false) {
                throw new CustomerNotificationManagementException('Notification not found.');
            }
            if ((int) $isRead === 1) {
                $pdo->commit();
                return false;
            }

            $update = $pdo->prepare(
                'UPDATE notifications
                 SET is_read = 1, read_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND user_id = ? AND is_read = 0'
            );
            $update->execute([$notificationId, $customerId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The notification could not be marked as read.');
            }
            $pdo->commit();

            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function markAllRead(mixed $rawCustomerId): int
    {
        $customerId = CustomerManagement::validateCustomerId($rawCustomerId);
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            self::lockActiveCustomer($pdo, $customerId);
            $update = $pdo->prepare(
                'UPDATE notifications
                 SET is_read = 1, read_at = CURRENT_TIMESTAMP
                 WHERE user_id = ? AND is_read = 0'
            );
            $update->execute([$customerId]);
            $updatedCount = $update->rowCount();
            $pdo->commit();

            return $updatedCount;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function where(string $customerId, array $filters): array
    {
        $where = ['n.user_id = ?'];
        $parameters = [$customerId];
        $search = $filters['search'] ?? '';
        $filter = $filters['filter'] ?? 'all';
        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new CustomerNotificationManagementException('Search must be 200 characters or fewer.');
        }
        if (!is_string($filter) || !in_array($filter, ['all', 'unread', 'read'], true)) {
            throw new CustomerNotificationManagementException('Select a valid notification filter.');
        }

        if ($filter === 'unread') {
            $where[] = 'n.is_read = 0';
        } elseif ($filter === 'read') {
            $where[] = 'n.is_read = 1';
        }

        $search = trim($search);
        if ($search !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $where[] = '(n.title LIKE ? ESCAPE \'!\' OR n.message LIKE ? ESCAPE \'!\' OR n.type LIKE ? ESCAPE \'!\')';
            array_push($parameters, $pattern, $pattern, $pattern);
        }

        return [$where, $parameters];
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
            throw new CustomerNotificationManagementException('Customer account is unavailable.');
        }
    }
}
