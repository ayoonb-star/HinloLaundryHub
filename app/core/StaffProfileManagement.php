<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once dirname(__DIR__) . '/helpers/validation.php';

class StaffProfileManagementException extends RuntimeException
{
}

final class StaffProfileManagement
{
    public static function getProfile(mixed $rawStaffId): array
    {
        $staffId = self::validateStaffId($rawStaffId);
        $query = Database::connection()->prepare(
            'SELECT
                u.username,
                u.email,
                u.status,
                u.created_at,
                sp.first_name,
                sp.last_name,
                sp.employee_number,
                sp.phone
             FROM users AS u
             INNER JOIN staff_profiles AS sp ON sp.user_id = u.id
             WHERE u.id = ? AND u.role = ? AND u.status = ?
             LIMIT 1'
        );
        $query->execute([$staffId, 'Staff', 'Active']);
        $profile = $query->fetch();
        if ($profile === false) {
            throw new StaffProfileManagementException('Staff profile not found or no longer active.');
        }

        return $profile;
    }

    public static function validateStaffId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new StaffProfileManagementException('Select a valid Staff profile.');
        }

        return $value;
    }

    public static function validateName(mixed $value, string $field): string
    {
        $label = $field === 'first' ? 'First name' : 'Last name';
        if (!is_string($value)) {
            throw new StaffProfileManagementException('Enter a valid ' . strtolower($label) . '.');
        }

        $name = trim($value);
        if (
            !isValidLength($name, 1, 100)
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw new StaffProfileManagementException($label . ' must be 1 to 100 characters and contain no control characters.');
        }

        return $name;
    }

    public static function validateUsername(mixed $value): string
    {
        if (!is_string($value)) {
            throw new StaffProfileManagementException('Enter a valid username.');
        }

        $username = trim($value);
        if (
            !isValidLength($username, 1, 50)
            || preg_match('/[\x00-\x1F\x7F]/', $username) === 1
        ) {
            throw new StaffProfileManagementException('Username must be 1 to 50 characters and contain no control characters.');
        }

        return $username;
    }

    public static function validateEmail(mixed $value): string
    {
        if (!is_string($value)) {
            throw new StaffProfileManagementException('Enter a valid email address.');
        }

        $email = trim($value);
        if (!isValidLength($email, 3, 191) || !isValidEmail($email)) {
            throw new StaffProfileManagementException('Enter a valid email address of no more than 191 characters.');
        }

        return strtolower($email);
    }

    public static function validatePhone(mixed $value): ?string
    {
        if (!is_string($value)) {
            throw new StaffProfileManagementException('Enter a valid contact number.');
        }

        $phone = trim($value);
        if ($phone === '') {
            return null;
        }
        if (
            !isValidLength($phone, 1, 30)
            || preg_match('/[\x00-\x1F\x7F]/', $phone) === 1
        ) {
            throw new StaffProfileManagementException('Contact number must be no more than 30 characters and contain no control characters.');
        }

        return $phone;
    }

    public static function validateNewPassword(mixed $password, mixed $confirmation): string
    {
        if (!is_string($password) || !is_string($confirmation)) {
            throw new StaffProfileManagementException('Enter and confirm the new password.');
        }
        if (mb_strlen($password, 'UTF-8') < 12 || strlen($password) > 72) {
            throw new StaffProfileManagementException('New password must be at least 12 characters and no more than 72 bytes.');
        }
        if (!hash_equals($password, $confirmation)) {
            throw new StaffProfileManagementException('New password and confirmation do not match.');
        }

        return $password;
    }

    public static function updateProfile(
        mixed $rawStaffId,
        mixed $rawUsername,
        mixed $rawEmail,
        mixed $rawFirstName,
        mixed $rawLastName,
        mixed $rawPhone
    ): bool {
        $staffId = self::validateStaffId($rawStaffId);
        $username = self::validateUsername($rawUsername);
        $email = self::validateEmail($rawEmail);
        $firstName = self::validateName($rawFirstName, 'first');
        $lastName = self::validateName($rawLastName, 'last');
        $phone = self::validatePhone($rawPhone);

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $current = self::lockProfile($pdo, $staffId);
            $userChanged = $username !== $current['username'] || $email !== $current['email'];
            $profileChanged = $firstName !== $current['first_name']
                || $lastName !== $current['last_name']
                || $phone !== $current['phone'];

            if (!$userChanged && !$profileChanged) {
                $pdo->commit();
                return false;
            }

            if ($userChanged) {
                self::assertCredentialsAvailable($pdo, $username, $email, $staffId);
                $updateUser = $pdo->prepare(
                    'UPDATE users
                     SET username = ?, email = ?
                     WHERE id = ? AND role = ? AND status = ?'
                );
                $updateUser->execute([$username, $email, $staffId, 'Staff', 'Active']);
                if ($updateUser->rowCount() !== 1) {
                    throw new StaffProfileManagementException('The Staff account could not be updated.');
                }
            }

            if ($profileChanged) {
                $updateProfile = $pdo->prepare(
                    'UPDATE staff_profiles
                     SET first_name = ?, last_name = ?, phone = ?
                     WHERE user_id = ?'
                );
                $updateProfile->execute([$firstName, $lastName, $phone, $staffId]);
                if ($updateProfile->rowCount() !== 1) {
                    throw new StaffProfileManagementException('The Staff profile could not be updated.');
                }
            }

            self::recordActivity($pdo, $staffId, 'staff.profile_updated', 'Staff member updated their profile.');
            $pdo->commit();

            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function changePassword(
        mixed $rawStaffId,
        mixed $currentPassword,
        mixed $newPassword,
        mixed $confirmation
    ): void {
        $staffId = self::validateStaffId($rawStaffId);
        if (
            !is_string($currentPassword)
            || $currentPassword === ''
            || strlen($currentPassword) > 72
        ) {
            throw new StaffProfileManagementException('Enter your current password.');
        }
        $newPassword = self::validateNewPassword($newPassword, $confirmation);

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $query = $pdo->prepare(
                'SELECT u.password_hash
                 FROM users AS u
                 INNER JOIN staff_profiles AS sp ON sp.user_id = u.id
                 WHERE u.id = ? AND u.role = ? AND u.status = ?
                 FOR UPDATE'
            );
            $query->execute([$staffId, 'Staff', 'Active']);
            $passwordHash = $query->fetchColumn();
            if (!is_string($passwordHash)) {
                throw new StaffProfileManagementException('Staff profile not found or no longer active.');
            }
            if (!password_verify($currentPassword, $passwordHash)) {
                throw new StaffProfileManagementException('Current password is incorrect.');
            }
            if (password_verify($newPassword, $passwordHash)) {
                throw new StaffProfileManagementException('New password must be different from your current password.');
            }

            $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
            if (!is_string($newPasswordHash)) {
                throw new RuntimeException('Password hashing failed.');
            }

            $update = $pdo->prepare(
                'UPDATE users
                 SET password_hash = ?
                 WHERE id = ? AND role = ? AND status = ?'
            );
            $update->execute([$newPasswordHash, $staffId, 'Staff', 'Active']);
            if ($update->rowCount() !== 1) {
                throw new StaffProfileManagementException('The password could not be changed.');
            }

            self::recordActivity($pdo, $staffId, 'staff.password_changed', 'Staff member changed their password.');
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function lockProfile(PDO $pdo, string $staffId): array
    {
        $query = $pdo->prepare(
            'SELECT
                u.username,
                u.email,
                u.status,
                sp.first_name,
                sp.last_name,
                sp.phone
             FROM users AS u
             INNER JOIN staff_profiles AS sp ON sp.user_id = u.id
             WHERE u.id = ? AND u.role = ?
             FOR UPDATE'
        );
        $query->execute([$staffId, 'Staff']);
        $profile = $query->fetch();
        if ($profile === false || $profile['status'] !== 'Active') {
            throw new StaffProfileManagementException('Staff profile not found or no longer active.');
        }

        return $profile;
    }

    private static function assertCredentialsAvailable(
        PDO $pdo,
        string $username,
        string $email,
        string $staffId
    ): void {
        $query = $pdo->prepare(
            'SELECT 1
             FROM users
             WHERE id <> ?
               AND (username = ? OR email = ? OR username = ? OR email = ?)
             LIMIT 1'
        );
        $query->execute([$staffId, $username, $email, $email, $username]);
        if ($query->fetchColumn() !== false) {
            throw new StaffProfileManagementException('Username or email is already in use.');
        }
    }

    private static function recordActivity(PDO $pdo, string $staffId, string $action, string $details): void
    {
        $query = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $query->execute([$staffId, $action, 'Staff', $staffId, $details]);
    }
}
