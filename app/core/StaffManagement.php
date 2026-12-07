<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once dirname(__DIR__) . '/helpers/validation.php';

final class StaffManagementException extends RuntimeException
{
}

final class StaffManagement
{
    private const EMPLOYEE_NUMBER_LOCK = 'hinlo_staff_employee_number_sequence';

    public static function splitStaffName(mixed $value): array
    {
        if (!is_string($value)) {
            throw new StaffManagementException("Enter the Staff member's first and last name.");
        }

        $name = trim($value);
        $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($parts) || count($parts) < 2) {
            throw new StaffManagementException('Enter at least a first and last name.');
        }

        $firstName = array_shift($parts);
        $lastName = implode(' ', $parts);

        if (
            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $name) === 1
            || !isValidLength($firstName, 1, 100)
            || !isValidLength($lastName, 1, 100)
        ) {
            throw new StaffManagementException('First and last names must each be no more than 100 characters.');
        }

        return [$firstName, $lastName];
    }

    public static function validateUsername(mixed $value): string
    {
        if (!is_string($value)) {
            throw new StaffManagementException('Enter a username.');
        }

        $username = trim($value);
        if (
            !isValidLength($username, 1, 50)
            || preg_match('/[\x00-\x1F\x7F]/', $username) === 1
        ) {
            throw new StaffManagementException('Username must be 1 to 50 characters and contain no control characters.');
        }

        return $username;
    }

    public static function validateEmail(mixed $value): string
    {
        if (!is_string($value)) {
            throw new StaffManagementException('Enter a valid email address.');
        }

        $email = trim($value);
        if (!isValidLength($email, 3, 191) || !isValidEmail($email)) {
            throw new StaffManagementException('Enter a valid email address of no more than 191 characters.');
        }

        return strtolower($email);
    }

    public static function validatePassword(mixed $password, mixed $confirmation): string
    {
        if (!is_string($password) || !is_string($confirmation)) {
            throw new StaffManagementException('Enter and confirm the password.');
        }

        if (mb_strlen($password, 'UTF-8') < 12 || strlen($password) > 72) {
            throw new StaffManagementException('Password must be at least 12 characters and no more than 72 bytes.');
        }

        if (!hash_equals($password, $confirmation)) {
            throw new StaffManagementException('Password and confirmation do not match.');
        }

        return $password;
    }

    public static function validateStaffId(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1) {
            throw new StaffManagementException('Select a valid Staff account.');
        }

        return $value;
    }

    public static function count(string $search): int
    {
        $statement = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM users AS u
             WHERE u.role = ?
               AND (u.username LIKE ? ESCAPE \'!\' OR u.email LIKE ? ESCAPE \'!\')'
        );
        $pattern = self::searchPattern($search);
        $statement->execute(['Staff', $pattern, $pattern]);

        return (int) $statement->fetchColumn();
    }

    public static function page(string $search, int $limit, int $offset): array
    {
        $statement = Database::connection()->prepare(
            'SELECT
                u.id,
                u.username,
                u.email,
                u.status,
                u.created_at,
                sp.first_name,
                sp.last_name,
                sp.employee_number
             FROM users AS u
             LEFT JOIN staff_profiles AS sp ON sp.user_id = u.id
             WHERE u.role = ?
               AND (u.username LIKE ? ESCAPE \'!\' OR u.email LIKE ? ESCAPE \'!\')
             ORDER BY u.created_at DESC, u.id DESC
             LIMIT ? OFFSET ?'
        );
        $pattern = self::searchPattern($search);
        $statement->bindValue(1, 'Staff', PDO::PARAM_STR);
        $statement->bindValue(2, $pattern, PDO::PARAM_STR);
        $statement->bindValue(3, $pattern, PDO::PARAM_STR);
        $statement->bindValue(4, $limit, PDO::PARAM_INT);
        $statement->bindValue(5, $offset, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public static function create(
        string $username,
        string $email,
        string $password,
        string $firstName,
        string $lastName,
        string $administratorId
    ): void {
        $pdo = Database::connection();
        $lockAcquired = false;

        try {
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $lock->execute([self::EMPLOYEE_NUMBER_LOCK]);
            $lockAcquired = (int) $lock->fetchColumn() === 1;

            if (!$lockAcquired) {
                throw new StaffManagementException('Staff account creation is busy. Please try again.');
            }

            $pdo->beginTransaction();
            self::assertCredentialsAvailable($pdo, $username, $email);

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($passwordHash)) {
                throw new RuntimeException('Password hashing failed.');
            }

            $insertUser = $pdo->prepare(
                'INSERT INTO users (username, email, password_hash, role, status)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insertUser->execute([$username, $email, $passwordHash, 'Staff', 'Active']);
            $staffId = $pdo->lastInsertId();

            if (!is_string($staffId) || $staffId === '' || $staffId === '0') {
                throw new RuntimeException('The Staff account ID could not be determined.');
            }

            $employeeNumber = self::nextEmployeeNumber($pdo);
            $insertProfile = $pdo->prepare(
                'INSERT INTO staff_profiles (user_id, employee_number, first_name, last_name)
                 VALUES (?, ?, ?, ?)'
            );
            $insertProfile->execute([$staffId, $employeeNumber, $firstName, $lastName]);

            self::recordActivity($pdo, $administratorId, $staffId, 'staff.created', 'Staff account created.');
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($lockAcquired) {
                try {
                    $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $releaseLock->execute([self::EMPLOYEE_NUMBER_LOCK]);
                    if ((int) $releaseLock->fetchColumn() !== 1) {
                        error_log('Staff account creation could not confirm employee-number lock release.');
                    }
                } catch (PDOException $exception) {
                    error_log('Staff account creation failed to release employee-number lock.');
                }
            }
        }
    }

    public static function update(
        string $staffId,
        string $username,
        string $email,
        string $firstName,
        string $lastName,
        string $administratorId
    ): void {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            self::lockStaff($pdo, $staffId);
            self::assertCredentialsAvailable($pdo, $username, $email, $staffId);

            $updateUser = $pdo->prepare(
                'UPDATE users
                 SET username = ?, email = ?
                 WHERE id = ? AND role = ?'
            );
            $updateUser->execute([$username, $email, $staffId, 'Staff']);

            $updateProfile = $pdo->prepare(
                'UPDATE staff_profiles
                 SET first_name = ?, last_name = ?
                 WHERE user_id = ?'
            );
            $updateProfile->execute([$firstName, $lastName, $staffId]);

            self::recordActivity($pdo, $administratorId, $staffId, 'staff.updated', 'Staff information updated.');
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function changeStatus(string $staffId, string $newStatus, string $administratorId): void
    {
        if ($newStatus === 'Inactive') {
            $expectedStatus = 'Active';
            $action = 'staff.deactivated';
            $details = 'Staff account deactivated.';
        } elseif ($newStatus === 'Active') {
            $expectedStatus = 'Inactive';
            $action = 'staff.reactivated';
            $details = 'Staff account reactivated.';
        } else {
            throw new StaffManagementException('Select a valid Staff account status.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $staff = self::lockStaff($pdo, $staffId);
            if ($staff['status'] !== $expectedStatus) {
                throw new StaffManagementException('The Staff account status changed. Reload the page and try again.');
            }

            $update = $pdo->prepare(
                'UPDATE users
                 SET status = ?
                 WHERE id = ? AND role = ? AND status = ?'
            );
            $update->execute([$newStatus, $staffId, 'Staff', $expectedStatus]);

            self::recordActivity($pdo, $administratorId, $staffId, $action, $details);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function resetPassword(
        string $staffId,
        string $password,
        string $administratorId
    ): void {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            self::lockStaff($pdo, $staffId);

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($passwordHash)) {
                throw new RuntimeException('Password hashing failed.');
            }

            $update = $pdo->prepare(
                'UPDATE users
                 SET password_hash = ?
                 WHERE id = ? AND role = ?'
            );
            $update->execute([$passwordHash, $staffId, 'Staff']);

            self::recordActivity(
                $pdo,
                $administratorId,
                $staffId,
                'staff.password_reset',
                'Staff password reset.'
            );
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function searchPattern(string $search): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    }

    private static function assertCredentialsAvailable(
        PDO $pdo,
        string $username,
        string $email,
        ?string $excludeId = null
    ): void {
        if ($excludeId === null) {
            $query = $pdo->prepare(
                'SELECT 1
                 FROM users
                 WHERE username = ? OR email = ? OR username = ? OR email = ?
                 LIMIT 1'
            );
            $query->execute([$username, $email, $email, $username]);
        } else {
            $query = $pdo->prepare(
                'SELECT 1
                 FROM users
                 WHERE (username = ? OR email = ? OR username = ? OR email = ?) AND id <> ?
                 LIMIT 1'
            );
            $query->execute([$username, $email, $email, $username, $excludeId]);
        }

        if ($query->fetchColumn() !== false) {
            throw new StaffManagementException('Username or email is already in use.');
        }
    }

    private static function nextEmployeeNumber(PDO $pdo): string
    {
        $maximum = (int) $pdo->query(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(employee_number, 5) AS UNSIGNED)), 0)
             FROM staff_profiles
             WHERE employee_number REGEXP '^EMP-[0-9]+$'"
        )->fetchColumn();
        $exists = $pdo->prepare(
            'SELECT 1 FROM staff_profiles WHERE employee_number = ? LIMIT 1'
        );

        do {
            if ($maximum >= PHP_INT_MAX) {
                throw new StaffManagementException('No further employee numbers can be generated.');
            }

            $maximum++;
            $employeeNumber = sprintf('EMP-%04d', $maximum);
            $exists->execute([$employeeNumber]);
        } while ($exists->fetchColumn() !== false);

        return $employeeNumber;
    }

    private static function lockStaff(PDO $pdo, string $staffId): array
    {
        $query = $pdo->prepare(
            'SELECT u.status
             FROM users AS u
             INNER JOIN staff_profiles AS sp ON sp.user_id = u.id
             WHERE u.id = ? AND u.role = ?
             FOR UPDATE'
        );
        $query->execute([$staffId, 'Staff']);
        $staff = $query->fetch();

        if ($staff === false) {
            throw new StaffManagementException('Staff account not found or cannot be managed.');
        }

        return $staff;
    }

    private static function recordActivity(
        PDO $pdo,
        string $administratorId,
        string $staffId,
        string $action,
        string $details
    ): void {
        $query = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $query->execute([$administratorId, $action, 'Staff', $staffId, $details]);
    }
}
