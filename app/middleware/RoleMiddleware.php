<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/Database.php';
require_once dirname(__DIR__) . '/helpers/session.php';

final class RoleMiddleware
{
    private const ALLOWED_ROLES = ['Administrator', 'Staff', 'Customer'];
    private const DASHBOARD_PATHS = [
        'Administrator' => '/admin/dashboard.php',
        'Staff' => '/staff/dashboard.php',
        'Customer' => '/customer/dashboard.php',
    ];

    public static function dashboardPath(string $role): ?string
    {
        return self::DASHBOARD_PATHS[$role] ?? null;
    }

    public static function currentUser(): ?array
    {
        startSecureSession();
        $rawUserId = sessionValue('user_id');

        if (is_int($rawUserId) && $rawUserId > 0) {
            $userId = (string) $rawUserId;
        } elseif (is_string($rawUserId) && ctype_digit($rawUserId) && $rawUserId !== '0') {
            $userId = $rawUserId;
        } else {
            if (array_key_exists('user_id', $_SESSION)) {
                destroySecureSession();
            }

            return null;
        }

        $query = Database::connection()->prepare(
            'SELECT id, username, role, status
             FROM users
             WHERE id = ?
             LIMIT 1'
        );
        $query->execute([$userId]);
        $user = $query->fetch();

        if (
            $user === false
            || $user['status'] !== 'Active'
            || !in_array($user['role'], self::ALLOWED_ROLES, true)
        ) {
            destroySecureSession();
            return null;
        }

        return [
            'id' => (string) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
        ];
    }

    public static function authorize(array $allowedRoles): bool
    {
        $user = self::currentUser();
        return $user !== null && in_array($user['role'], $allowedRoles, true);
    }

    public static function requireRole(array $allowedRoles): array
    {
        try {
            $user = self::currentUser();
        } catch (PDOException | RuntimeException $exception) {
            error_log('Authorization account check failed: ' . get_class($exception));
            http_response_code(503);
            exit('Authentication is temporarily unavailable.');
        }

        if ($user === null) {
            header('Location: /authentication/login.php', true, 302);
            exit;
        }

        if (!in_array($user['role'], $allowedRoles, true)) {
            http_response_code(403);
            exit('Forbidden');
        }

        return $user;
    }
}
