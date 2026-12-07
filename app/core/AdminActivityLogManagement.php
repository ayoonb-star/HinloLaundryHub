<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

class AdminActivityLogManagementException extends RuntimeException
{
}

final class AdminActivityLogManagement
{
    public static function actors(): array
    {
        return Database::connection()->query(
            'SELECT id, username, role
             FROM users
             ORDER BY role, username, id'
        )->fetchAll();
    }

    public static function actions(): array
    {
        return Database::connection()->query(
            'SELECT DISTINCT action
             FROM activity_logs
             ORDER BY action'
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function count(array $filters): int
    {
        [$where, $parameters] = self::where($filters);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM activity_logs AS a
             LEFT JOIN users AS u ON u.id = a.user_id
             WHERE ' . implode(' AND ', $where)
        );
        $query->execute($parameters);

        return (int) $query->fetchColumn();
    }

    public static function page(array $filters, int $limit, int $offset): array
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new AdminActivityLogManagementException('Select a valid results page.');
        }
        [$where, $parameters] = self::where($filters);
        $query = Database::connection()->prepare(
            'SELECT a.id, a.user_id, a.action, a.entity_type, a.entity_id,
                    a.details, a.created_at,
                    u.username, u.role
             FROM activity_logs AS a
             LEFT JOIN users AS u ON u.id = a.user_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY a.created_at DESC, a.id DESC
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

    private static function where(array $filters): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        $search = $filters['search'] ?? '';
        $actor = $filters['actor'] ?? 'all';
        $action = $filters['action'] ?? 'all';
        $start = $filters['start'] ?? '';
        $end = $filters['end'] ?? '';

        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 200) {
            throw new AdminActivityLogManagementException('Search must be 200 characters or fewer.');
        }
        if (!is_string($actor) || ($actor !== 'all' && self::validId($actor) === false)) {
            throw new AdminActivityLogManagementException('Select a valid activity actor.');
        }
        if (!is_string($action) || strlen($action) > 100) {
            throw new AdminActivityLogManagementException('Select a valid activity action.');
        }
        if (($start !== '' && !self::validDate($start)) || ($end !== '' && !self::validDate($end))) {
            throw new AdminActivityLogManagementException('Enter valid activity dates.');
        }
        if ($start !== '' && $end !== '' && $start > $end) {
            throw new AdminActivityLogManagementException('The start date must not be after the end date.');
        }

        $search = trim($search);
        if ($search !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $where[] = '(a.action LIKE ? ESCAPE \'!\' OR a.entity_type LIKE ? ESCAPE \'!\'
                        OR a.details LIKE ? ESCAPE \'!\' OR u.username LIKE ? ESCAPE \'!\')';
            array_push($parameters, $pattern, $pattern, $pattern, $pattern);
        }
        if ($actor !== 'all') {
            $where[] = 'a.user_id = ?';
            $parameters[] = $actor;
        }
        if ($action !== 'all' && $action !== '') {
            $where[] = 'a.action = ?';
            $parameters[] = $action;
        }
        if ($start !== '') {
            $where[] = 'a.created_at >= ?';
            $parameters[] = $start;
        }
        if ($end !== '') {
            $where[] = 'a.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $parameters[] = $end;
        }

        return [$where, $parameters];
    }

    private static function validId(string $value): bool
    {
        return preg_match('/^[1-9][0-9]{0,19}$/', $value) === 1
            && (strlen($value) !== 20 || strcmp($value, '18446744073709551615') <= 0);
    }

    private static function validDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) === 1
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }
}
