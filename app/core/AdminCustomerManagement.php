<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';
require_once __DIR__ . '/AdminAuditLog.php';
require_once dirname(__DIR__) . '/helpers/validation.php';

class AdminCustomerManagementException extends RuntimeException
{
}

final class AdminCustomerManagement
{
    public static function count(string $search): int
    {
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM users AS u
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.role = ?
               AND (u.username LIKE ? ESCAPE \'!\' OR u.email LIKE ? ESCAPE \'!\'
                    OR cp.first_name LIKE ? ESCAPE \'!\' OR cp.last_name LIKE ? ESCAPE \'!\'
                    OR cp.phone LIKE ? ESCAPE \'!\')'
        );
        $pattern = self::searchPattern($search);
        $query->execute(['Customer', $pattern, $pattern, $pattern, $pattern, $pattern]);

        return (int) $query->fetchColumn();
    }

    public static function page(string $search, int $limit, int $offset): array
    {
        self::validatePage($limit, $offset);
        $query = Database::connection()->prepare(
            'SELECT u.id, u.username, u.email, u.status, u.created_at,
                    cp.first_name, cp.last_name, cp.phone
             FROM users AS u
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.role = ?
               AND (u.username LIKE ? ESCAPE \'!\' OR u.email LIKE ? ESCAPE \'!\'
                    OR cp.first_name LIKE ? ESCAPE \'!\' OR cp.last_name LIKE ? ESCAPE \'!\'
                    OR cp.phone LIKE ? ESCAPE \'!\')
             ORDER BY u.created_at DESC, u.id DESC
             LIMIT ? OFFSET ?'
        );
        $pattern = self::searchPattern($search);
        $query->bindValue(1, 'Customer', PDO::PARAM_STR);
        for ($index = 2; $index <= 6; $index++) {
            $query->bindValue($index, $pattern, PDO::PARAM_STR);
        }
        $query->bindValue(7, $limit, PDO::PARAM_INT);
        $query->bindValue(8, $offset, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function details(mixed $rawCustomerId): array
    {
        $customerId = self::validateCustomerId($rawCustomerId);
        $query = Database::connection()->prepare(
            'SELECT u.id, u.username, u.email, u.status, u.created_at,
                    cp.first_name, cp.last_name, cp.phone, cp.address
             FROM users AS u
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ?
             LIMIT 1'
        );
        $query->execute([$customerId, 'Customer']);
        $customer = $query->fetch();
        if ($customer === false) {
            throw new AdminCustomerManagementException('Customer not found.');
        }

        return $customer;
    }

    public static function bookingHistory(string $customerId): array
    {
        $query = Database::connection()->prepare(
            'SELECT b.id, b.booking_number, b.status, b.created_at,
                    bs.slot_date, bst.start_time, bst.end_time, items.item_summary
             FROM bookings AS b
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             LEFT JOIN (
                 SELECT booking_id,
                        GROUP_CONCAT(DISTINCT lc.name ORDER BY lc.name SEPARATOR \', \') AS item_summary
                 FROM booking_items AS bi
                 LEFT JOIN laundry_categories AS lc ON lc.id = bi.laundry_category_id
                 GROUP BY booking_id
             ) AS items ON items.booking_id = b.id
             WHERE b.customer_id = ?
             ORDER BY b.created_at DESC, b.id DESC'
        );
        $query->execute([$customerId]);

        return $query->fetchAll();
    }

    public static function orderHistory(string $customerId): array
    {
        $query = Database::connection()->prepare(
            'SELECT o.id, o.order_number, o.status, o.payment_status, o.total_amount,
                    o.received_at, COALESCE(paid.total_paid, 0.00) AS amount_paid
             FROM laundry_orders AS o
             LEFT JOIN (
                 SELECT order_id, SUM(amount) AS total_paid
                 FROM payments
                 GROUP BY order_id
             ) AS paid ON paid.order_id = o.id
             WHERE o.customer_id = ?
             ORDER BY o.received_at DESC, o.id DESC'
        );
        $query->execute([$customerId]);

        return $query->fetchAll();
    }

    public static function paymentHistory(string $customerId): array
    {
        $query = Database::connection()->prepare(
            'SELECT p.payment_number, p.amount, p.payment_method, p.paid_at,
                    p.reference_number, o.order_number
             FROM payments AS p
             INNER JOIN laundry_orders AS o ON o.id = p.order_id
             WHERE o.customer_id = ?
             ORDER BY p.paid_at DESC, p.id DESC'
        );
        $query->execute([$customerId]);

        return $query->fetchAll();
    }

    public static function validateCustomerId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new AdminCustomerManagementException('Select a valid Customer.');
        }

        return $value;
    }

    public static function validateProfile(
        mixed $rawUsername,
        mixed $rawEmail,
        mixed $rawFirstName,
        mixed $rawLastName,
        mixed $rawPhone,
        mixed $rawAddress
    ): array {
        $username = self::requiredText($rawUsername, 50, 'Username');
        $email = self::validateEmail($rawEmail);
        $firstName = self::requiredText($rawFirstName, 100, 'First name');
        $lastName = self::requiredText($rawLastName, 100, 'Last name');
        $phone = self::optionalText($rawPhone, 30, 'Contact number');
        $address = self::optionalText($rawAddress, 255, 'Address');

        return [$username, $email, $firstName, $lastName, $phone, $address];
    }

    public static function updateProfile(
        mixed $rawCustomerId,
        mixed $rawUsername,
        mixed $rawEmail,
        mixed $rawFirstName,
        mixed $rawLastName,
        mixed $rawPhone,
        mixed $rawAddress,
        string $administratorId
    ): bool {
        $customerId = self::validateCustomerId($rawCustomerId);
        [$username, $email, $firstName, $lastName, $phone, $address] = self::validateProfile(
            $rawUsername,
            $rawEmail,
            $rawFirstName,
            $rawLastName,
            $rawPhone,
            $rawAddress
        );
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
                    'UPDATE users SET username = ?, email = ? WHERE id = ? AND role = ?'
                );
                $updateUser->execute([$username, $email, $customerId, 'Customer']);
                if ($updateUser->rowCount() !== 1) {
                    throw new AdminCustomerManagementException('Customer account could not be updated.');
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
                    throw new AdminCustomerManagementException('Customer profile could not be updated.');
                }
            }

            AdminAuditLog::record(
                $pdo,
                $administratorId,
                'customer.profile_updated',
                'Customer',
                $customerId,
                'Customer contact and profile information updated.'
            );
            $pdo->commit();

            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function setStatus(
        mixed $rawCustomerId,
        mixed $rawNewStatus,
        string $administratorId
    ): void {
        $customerId = self::validateCustomerId($rawCustomerId);
        if (!is_string($rawNewStatus) || !in_array($rawNewStatus, ['Active', 'Inactive'], true)) {
            throw new AdminCustomerManagementException('Select Active or Inactive for the Customer account.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $query = $pdo->prepare(
                'SELECT status FROM users WHERE id = ? AND role = ? FOR UPDATE'
            );
            $query->execute([$customerId, 'Customer']);
            $currentStatus = $query->fetchColumn();
            if (!is_string($currentStatus)) {
                throw new AdminCustomerManagementException('Customer not found.');
            }
            if ($currentStatus === $rawNewStatus) {
                throw new AdminCustomerManagementException('Customer already has that account status.');
            }

            $update = $pdo->prepare(
                'UPDATE users SET status = ? WHERE id = ? AND role = ? AND status = ?'
            );
            $update->execute([$rawNewStatus, $customerId, 'Customer', $currentStatus]);
            if ($update->rowCount() !== 1) {
                throw new AdminCustomerManagementException('Customer status changed; reload and try again.');
            }

            AdminAuditLog::record(
                $pdo,
                $administratorId,
                $rawNewStatus === 'Active' ? 'customer.activated' : 'customer.deactivated',
                'Customer',
                $customerId,
                'Customer account status changed to ' . $rawNewStatus . '.'
            );
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function lockCustomer(PDO $pdo, string $customerId): array
    {
        $query = $pdo->prepare(
            'SELECT u.username, u.email, cp.first_name, cp.last_name, cp.phone, cp.address
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ?
             FOR UPDATE'
        );
        $query->execute([$customerId, 'Customer']);
        $customer = $query->fetch();
        if ($customer === false) {
            throw new AdminCustomerManagementException('Customer profile not found.');
        }

        return $customer;
    }

    private static function assertCredentialsAvailable(
        PDO $pdo,
        string $username,
        string $email,
        string $excludeId
    ): void {
        $query = $pdo->prepare(
            'SELECT 1 FROM users
             WHERE id <> ? AND (username = ? OR email = ? OR username = ? OR email = ?)
             LIMIT 1'
        );
        $query->execute([$excludeId, $username, $email, $email, $username]);
        if ($query->fetchColumn() !== false) {
            throw new AdminCustomerManagementException('Username or email is already in use.');
        }
    }

    private static function validateEmail(mixed $value): string
    {
        if (!is_string($value)) {
            throw new AdminCustomerManagementException('Enter a valid email address.');
        }
        $email = trim($value);
        if (!isValidLength($email, 3, 191) || !isValidEmail($email)) {
            throw new AdminCustomerManagementException('Enter a valid email address of no more than 191 characters.');
        }

        return strtolower($email);
    }

    private static function requiredText(mixed $value, int $maximum, string $label): string
    {
        if (
            !is_string($value)
            || !isValidLength($value, 1, $maximum)
            || preg_match('/[\x00-\x1F\x7F]/', trim($value)) === 1
        ) {
            throw new AdminCustomerManagementException($label . ' must be 1 to ' . $maximum . ' characters.');
        }

        return trim($value);
    }

    private static function optionalText(mixed $value, int $maximum, string $label): ?string
    {
        if (!is_string($value)) {
            throw new AdminCustomerManagementException('Enter a valid ' . strtolower($label) . '.');
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (
            !isValidLength($text, 1, $maximum)
            || preg_match('/[\x00-\x1F\x7F]/', $text) === 1
        ) {
            throw new AdminCustomerManagementException($label . ' must be no more than ' . $maximum . ' characters.');
        }

        return $text;
    }

    private static function searchPattern(string $search): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    }

    private static function validatePage(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new AdminCustomerManagementException('Select a valid results page.');
        }
    }
}
