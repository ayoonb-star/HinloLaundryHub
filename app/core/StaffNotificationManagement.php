<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

class StaffNotificationManagementException extends RuntimeException
{
}

final class StaffNotificationNotFoundException extends StaffNotificationManagementException
{
}

final class StaffNotificationManagement
{
    public static function validateNotificationId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffNotificationManagementException('Select a valid notification.');
        }

        return $value;
    }

    public static function summary(mixed $rawStaffId): array
    {
        $staffId = self::validateStaffId($rawStaffId);
        $query = Database::connection()->prepare(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(n.is_read = 0), 0) AS unread,
                COALESCE(SUM(n.is_read = 1), 0) AS read_count
             FROM notifications AS n
             WHERE n.user_id = ?'
        );
        $query->execute([$staffId]);
        $summary = $query->fetch();
        if ($summary === false) {
            throw new RuntimeException('Notification summary could not be calculated.');
        }

        return [
            'total' => (int) $summary['total'],
            'unread' => (int) $summary['unread'],
            'read' => (int) $summary['read_count'],
        ];
    }

    public static function count(mixed $rawStaffId, array $filters): int
    {
        $staffId = self::validateStaffId($rawStaffId);
        [$where, $parameters] = self::filters($staffId, $filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM notifications AS n
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function page(mixed $rawStaffId, array $filters, int $limit, int $offset): array
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new StaffNotificationManagementException('Select a valid results page.');
        }

        $staffId = self::validateStaffId($rawStaffId);
        [$where, $parameters] = self::filters($staffId, $filters);
        $query = Database::connection()->prepare(
            'SELECT
                n.id,
                n.title,
                n.message,
                n.type,
                n.is_read,
                n.read_at,
                n.created_at
             FROM notifications AS n
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY n.created_at DESC, n.id DESC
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

    public static function markRead(mixed $rawNotificationId, mixed $rawStaffId): bool
    {
        $notificationId = self::validateNotificationId($rawNotificationId);
        $staffId = self::validateStaffId($rawStaffId);
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            self::lockActiveStaff($pdo, $staffId);

            $notificationQuery = $pdo->prepare(
                'SELECT is_read
                 FROM notifications
                 WHERE id = ? AND user_id = ?
                 FOR UPDATE'
            );
            $notificationQuery->execute([$notificationId, $staffId]);
            $isRead = $notificationQuery->fetchColumn();
            if ($isRead === false) {
                throw new StaffNotificationNotFoundException('Notification not found.');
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
            $update->execute([$notificationId, $staffId]);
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

    public static function markAllRead(mixed $rawStaffId): int
    {
        $staffId = self::validateStaffId($rawStaffId);
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            self::lockActiveStaff($pdo, $staffId);

            $update = $pdo->prepare(
                'UPDATE notifications
                 SET is_read = 1, read_at = CURRENT_TIMESTAMP
                 WHERE user_id = ? AND is_read = 0'
            );
            $update->execute([$staffId]);
            $updatedCount = $update->rowCount();
            $pdo->commit();

            return $updatedCount;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function filters(string $staffId, array $filters): array
    {
        $where = ['n.user_id = ?'];
        $parameters = [$staffId];
        $search = $filters['search'] ?? '';
        $filter = $filters['filter'] ?? 'all';

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new StaffNotificationManagementException('Enter a valid search term.');
        }
        if (!is_string($filter) || !in_array($filter, ['all', 'unread', 'read'], true)) {
            throw new StaffNotificationManagementException('Select a valid notification filter.');
        }

        if ($filter === 'unread') {
            $where[] = 'n.is_read = 0';
        } elseif ($filter === 'read') {
            $where[] = 'n.is_read = 1';
        }

        $search = trim($search);
        if ($search !== '') {
            $escapedSearch = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $where[] = '(n.title LIKE ? ESCAPE \'!\' OR n.message LIKE ? ESCAPE \'!\' OR n.type LIKE ? ESCAPE \'!\')';
            $parameters = array_merge($parameters, [$escapedSearch, $escapedSearch, $escapedSearch]);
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
            throw new StaffNotificationManagementException('Select a valid Staff account.');
        }

        return $value;
    }

    private static function lockActiveStaff(PDO $pdo, string $staffId): void
    {
        $query = $pdo->prepare(
            'SELECT id
             FROM users
             WHERE id = ? AND role = ? AND status = ?
             LOCK IN SHARE MODE'
        );
        $query->execute([$staffId, 'Staff', 'Active']);
        if ($query->fetchColumn() === false) {
            throw new StaffNotificationManagementException('Your Staff account is no longer active.');
        }
    }
}
