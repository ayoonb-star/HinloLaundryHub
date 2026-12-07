<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AdminAuditLog.php';

class AdminSettingsManagementException extends RuntimeException
{
}

final class AdminSettingsManagement
{
    public static function page(): array
    {
        return Database::connection()->query(
            "SELECT id, setting_key, setting_value, setting_group, description, updated_at
             FROM system_settings
             WHERE LOWER(setting_key) NOT REGEXP '(password|secret|token|credential|api[_-]?key|database)'
             ORDER BY setting_group, setting_key"
        )->fetchAll();
    }

    public static function update(mixed $rawId, mixed $rawValue, string $administratorId): bool
    {
        $id = self::validateId($rawId);
        if (
            !is_string($rawValue)
            || strlen($rawValue) > 65535
            || preg_match('/\x00/', $rawValue) === 1
        ) {
            throw new AdminSettingsManagementException('Setting values must be valid text up to 65,535 bytes.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                'SELECT setting_key, setting_value
                 FROM system_settings
                 WHERE id = ?
                 FOR UPDATE'
            );
            $query->execute([$id]);
            $setting = $query->fetch();
            if ($setting === false || self::isSensitive((string) $setting['setting_key'])) {
                throw new AdminSettingsManagementException('Supported setting not found.');
            }
            if ((string) $setting['setting_value'] === $rawValue) {
                $pdo->commit();
                return false;
            }

            $update = $pdo->prepare(
                'UPDATE system_settings SET setting_value = ? WHERE id = ?'
            );
            $update->execute([$rawValue, $id]);
            if ($update->rowCount() !== 1) {
                throw new AdminSettingsManagementException('Setting could not be updated.');
            }
            AdminAuditLog::record(
                $pdo,
                $administratorId,
                'system_setting.updated',
                'SystemSetting',
                $id,
                'System setting updated: ' . (string) $setting['setting_key'] . '.'
            );
            $pdo->commit();

            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function validateId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new AdminSettingsManagementException('Select a valid setting.');
        }

        return $value;
    }

    private static function isSensitive(string $key): bool
    {
        return preg_match('/(password|secret|token|credential|api[_-]?key|database)/i', $key) === 1;
    }
}
