<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once dirname(__DIR__) . '/helpers/validation.php';

class CustomerManagementException extends RuntimeException
{
}

final class CustomerManagement
{
    public static function validateRegistration(
        mixed $rawUsername,
        mixed $rawEmail,
        mixed $rawFirstName,
        mixed $rawLastName,
        mixed $rawPhone,
        mixed $rawPassword,
        mixed $rawConfirmation
    ): array {
        return [
            'username' => self::validateUsername($rawUsername),
            'email' => self::validateEmail($rawEmail),
            'first_name' => self::validateName($rawFirstName, 'First name'),
            'last_name' => self::validateName($rawLastName, 'Last name'),
            'phone' => self::validatePhone($rawPhone, true),
            'password' => self::validatePassword($rawPassword, $rawConfirmation),
        ];
    }

    public static function register(
        mixed $rawUsername,
        mixed $rawEmail,
        mixed $rawFirstName,
        mixed $rawLastName,
        mixed $rawPhone,
        mixed $rawPassword,
        mixed $rawConfirmation,
        mixed $rawConsent = null
    ): string {
        if ($rawConsent !== true && $rawConsent !== '1') {
            throw new CustomerManagementException('You must accept the Terms and Conditions and Privacy Policy.');
        }
        $input = self::validateRegistration(
            $rawUsername,
            $rawEmail,
            $rawFirstName,
            $rawLastName,
            $rawPhone,
            $rawPassword,
            $rawConfirmation
        );
        $passwordHash = password_hash($input['password'], PASSWORD_DEFAULT);
        unset($input['password']);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Password hashing failed.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $duplicate = $pdo->prepare(
                'SELECT id
                 FROM users
                 WHERE username = ? OR email = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $duplicate->execute([$input['username'], $input['email']]);
            if ($duplicate->fetchColumn() !== false) {
                throw new CustomerManagementException('That username or email address is already in use.');
            }

            $insertUser = $pdo->prepare(
                'INSERT INTO users (username, email, password_hash, role, status, email_verified_at, terms_accepted_at)
                 VALUES (?, ?, ?, ?, ?, NULL, NOW())'
            );
            $insertUser->execute([
                $input['username'],
                $input['email'],
                $passwordHash,
                'Customer',
                'Active',
            ]);
            $customerId = (string) $pdo->lastInsertId();

            $insertProfile = $pdo->prepare(
                'INSERT INTO customer_profiles (user_id, first_name, last_name, phone)
                 VALUES (?, ?, ?, ?)'
            );
            $insertProfile->execute([
                $customerId,
                $input['first_name'],
                $input['last_name'],
                $input['phone'],
            ]);

            self::recordActivity(
                $pdo,
                $customerId,
                'customer.registered',
                'Customer account registered.'
            );
            $pdo->commit();

            return $customerId;
        } catch (PDOException $exception) {
            if (self::isUniqueViolation($exception)) {
                throw new CustomerManagementException(
                    'That username or email address is already in use.',
                    0,
                    $exception
                );
            }
            throw $exception;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function profile(mixed $rawCustomerId): array
    {
        $customerId = self::validateCustomerId($rawCustomerId);
        $query = Database::connection()->prepare(
            'SELECT
                u.id,
                u.username,
                u.email,
                u.status,
                u.created_at,
                cp.first_name,
                cp.last_name,
                cp.phone,
                cp.address
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ? AND u.status = ?
             LIMIT 1'
        );
        $query->execute([$customerId, 'Customer', 'Active']);
        $profile = $query->fetch();
        if ($profile === false) {
            throw new CustomerManagementException('Customer profile not found or no longer active.');
        }

        return $profile;
    }

    public static function updateProfile(
        mixed $rawCustomerId,
        mixed $rawUsername,
        mixed $rawEmail,
        mixed $rawFirstName,
        mixed $rawLastName,
        mixed $rawPhone,
        mixed $rawAddress
    ): bool {
        $customerId = self::validateCustomerId($rawCustomerId);
        $username = self::validateUsername($rawUsername);
        $email = self::validateEmail($rawEmail);
        $firstName = self::validateName($rawFirstName, 'First name');
        $lastName = self::validateName($rawLastName, 'Last name');
        $phone = self::validatePhone($rawPhone, false);
        $address = self::validateOptionalText($rawAddress, 255, 'Address');

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $current = self::lockCustomer($pdo, $customerId);
            $userChanged = $username !== $current['username'] || $email !== $current['email'];
            $profileChanged = $firstName !== $current['first_name']
                || $lastName !== $current['last_name']
                || $phone !== $current['phone']
                || $address !== $current['address'];

            if (!$userChanged && !$profileChanged) {
                $pdo->commit();
                return false;
            }

            if ($userChanged) {
                self::assertCredentialsAvailable($pdo, $username, $email, $customerId);
                $updateUser = $pdo->prepare(
                    'UPDATE users
                     SET username = ?, email = ?
                     WHERE id = ? AND role = ? AND status = ?'
                );
                $updateUser->execute([$username, $email, $customerId, 'Customer', 'Active']);
                if ($updateUser->rowCount() !== 1) {
                    throw new CustomerManagementException('Customer account could not be updated.');
                }
            }

            if ($profileChanged) {
                $updateProfile = $pdo->prepare(
                    'UPDATE customer_profiles
                     SET first_name = ?, last_name = ?, phone = ?, address = ?
                     WHERE user_id = ?'
                );
                $updateProfile->execute([$firstName, $lastName, $phone, $address, $customerId]);
                if ($updateProfile->rowCount() !== 1) {
                    throw new CustomerManagementException('Customer profile could not be updated.');
                }
            }

            self::recordActivity(
                $pdo,
                $customerId,
                'customer.profile_updated',
                'Customer updated their own profile.'
            );
            $pdo->commit();

            return true;
        } catch (PDOException $exception) {
            if (self::isUniqueViolation($exception)) {
                throw new CustomerManagementException(
                    'That username or email address is already in use.',
                    0,
                    $exception
                );
            }
            throw $exception;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function changePassword(
        mixed $rawCustomerId,
        mixed $rawCurrentPassword,
        mixed $rawNewPassword,
        mixed $rawConfirmation
    ): void {
        $customerId = self::validateCustomerId($rawCustomerId);
        if (
            !is_string($rawCurrentPassword)
            || $rawCurrentPassword === ''
            || strlen($rawCurrentPassword) > 72
        ) {
            throw new CustomerManagementException('Enter your current password.');
        }
        $newPassword = self::validatePassword($rawNewPassword, $rawConfirmation);

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $query = $pdo->prepare(
                'SELECT password_hash
                 FROM users
                 WHERE id = ? AND role = ? AND status = ?
                 FOR UPDATE'
            );
            $query->execute([$customerId, 'Customer', 'Active']);
            $passwordHash = $query->fetchColumn();
            if (!is_string($passwordHash)) {
                throw new CustomerManagementException('Customer profile not found or no longer active.');
            }
            if (!password_verify($rawCurrentPassword, $passwordHash)) {
                throw new CustomerManagementException('Current password is incorrect.');
            }
            if (password_verify($newPassword, $passwordHash)) {
                throw new CustomerManagementException('New password must be different from your current password.');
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
            $update->execute([$newPasswordHash, $customerId, 'Customer', 'Active']);
            if ($update->rowCount() !== 1) {
                throw new CustomerManagementException('The password could not be changed.');
            }

            self::recordActivity(
                $pdo,
                $customerId,
                'customer.password_changed',
                'Customer changed their own password.'
            );
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function validateCustomerId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new CustomerManagementException('Select a valid Customer account.');
        }

        return $value;
    }

    public static function validateUsername(mixed $value): string
    {
        if (!is_string($value)) {
            throw new CustomerManagementException('Enter a valid username.');
        }
        $username = trim($value);
        if (
            !isValidLength($username, 1, 50)
            || preg_match('/[\x00-\x1F\x7F]/', $username) === 1
        ) {
            throw new CustomerManagementException('Username must be 1 to 50 characters.');
        }

        return $username;
    }

    public static function validateEmail(mixed $value): string
    {
        if (!is_string($value)) {
            throw new CustomerManagementException('Enter a valid email address.');
        }
        $email = trim($value);
        if (!isValidLength($email, 3, 191) || !isValidEmail($email)) {
            throw new CustomerManagementException('Enter a valid email address of no more than 191 characters.');
        }

        return strtolower($email);
    }

    public static function validateName(mixed $value, string $label): string
    {
        if (!is_string($value)) {
            throw new CustomerManagementException('Enter a valid ' . strtolower($label) . '.');
        }
        $name = trim($value);
        if (
            !isValidLength($name, 1, 100)
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw new CustomerManagementException($label . ' must be 1 to 100 characters.');
        }

        return $name;
    }

    public static function validatePhone(mixed $value, bool $required): ?string
    {
        if (!is_string($value)) {
            throw new CustomerManagementException('Enter a valid contact number.');
        }
        $phone = trim($value);
        if ($phone === '' && !$required) {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $phone);
        if (
            !is_string($digits)
            || !isValidLength($phone, 1, 30)
            || preg_match('/^\+?[0-9][0-9 ()-]*$/', $phone) !== 1
            || strlen($digits) < 7
        ) {
            throw new CustomerManagementException('Enter a valid contact number with at least 7 digits.');
        }

        return $phone;
    }

    public static function validatePassword(mixed $password, mixed $confirmation): string
    {
        if (!is_string($password) || !is_string($confirmation)) {
            throw new CustomerManagementException('Enter and confirm your password.');
        }
        if (mb_strlen($password, 'UTF-8') < 12 || strlen($password) > 72) {
            throw new CustomerManagementException('Password must be at least 12 characters and no more than 72 bytes.');
        }
        if (!hash_equals($password, $confirmation)) {
            throw new CustomerManagementException('Password and confirmation do not match.');
        }

        return $password;
    }

    private static function validateOptionalText(mixed $value, int $maximum, string $label): ?string
    {
        if (!is_string($value)) {
            throw new CustomerManagementException('Enter a valid ' . strtolower($label) . '.');
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (
            !isValidLength($text, 1, $maximum)
            || preg_match('/[\x00-\x1F\x7F]/', $text) === 1
        ) {
            throw new CustomerManagementException($label . ' must be no more than ' . $maximum . ' characters.');
        }

        return $text;
    }

    private static function lockCustomer(PDO $pdo, string $customerId): array
    {
        $query = $pdo->prepare(
            'SELECT u.username, u.email, cp.first_name, cp.last_name, cp.phone, cp.address
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ? AND u.status = ?
             FOR UPDATE'
        );
        $query->execute([$customerId, 'Customer', 'Active']);
        $customer = $query->fetch();
        if ($customer === false) {
            throw new CustomerManagementException('Customer profile not found or no longer active.');
        }

        return $customer;
    }

    private static function assertCredentialsAvailable(
        PDO $pdo,
        string $username,
        string $email,
        string $customerId
    ): void {
        $query = $pdo->prepare(
            'SELECT 1
             FROM users
             WHERE id <> ? AND (username = ? OR email = ?)
             LIMIT 1'
        );
        $query->execute([$customerId, $username, $email]);
        if ($query->fetchColumn() !== false) {
            throw new CustomerManagementException('That username or email address is already in use.');
        }
    }

    private static function recordActivity(
        PDO $pdo,
        string $customerId,
        string $action,
        string $details
    ): void {
        $query = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $query->execute([$customerId, $action, 'Customer', $customerId, $details]);
    }

    private static function isUniqueViolation(PDOException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            && is_array($exception->errorInfo)
            && (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }
}
