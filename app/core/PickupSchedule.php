<?php

declare(strict_types=1);

final class PickupSchedule
{
    public static function activeWindows(PDO $pdo): array
    {
        $query = $pdo->query(
            'SELECT id, slot_code, start_time, end_time
             FROM booking_slot_types
             WHERE is_active = 1
             ORDER BY start_time, id'
        );

        return $query->fetchAll();
    }

    public static function currentWalkInContext(PDO $pdo): array
    {
        $query = $pdo->query(
            "SELECT
                DATE_FORMAT(CURRENT_DATE(), '%Y-%m-%d') AS schedule_date,
                DATE_FORMAT(CURRENT_TIME(), '%H:%i:%s') AS schedule_time"
        );
        $context = $query->fetch();
        if (
            $context === false
            || !self::isValidDate((string) ($context['schedule_date'] ?? ''))
            || preg_match('/^[0-9]{2}:[0-9]{2}:[0-9]{2}$/', (string) ($context['schedule_time'] ?? '')) !== 1
        ) {
            throw new RuntimeException('The current database schedule could not be loaded.');
        }

        $isMorning = self::isMorningDropoff((string) $context['schedule_time']);

        return [
            'date' => (string) $context['schedule_date'],
            'time' => (string) $context['schedule_time'],
            'is_morning' => $isMorning,
            'minimum_date' => self::minimumDate((string) $context['schedule_date'], $isMorning),
        ];
    }

    public static function minimumDate(string $dropoffDate, bool $isMorning): string
    {
        if (!self::isValidDate($dropoffDate)) {
            throw new InvalidArgumentException('A valid drop-off date is required.');
        }
        if ($isMorning) {
            return $dropoffDate;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dropoffDate);
        if ($date === false) {
            throw new InvalidArgumentException('A valid drop-off date is required.');
        }

        return $date->modify('+1 day')->format('Y-m-d');
    }

    public static function isMorningDropoff(string $startTime): bool
    {
        return $startTime < '13:00:00';
    }

    public static function followsSchedule(
        string $pickupDate,
        string $pickupStartTime,
        string $dropoffDate,
        string $dropoffStartTime
    ): bool {
        if (!self::isValidDate($pickupDate) || !self::isValidDate($dropoffDate)) {
            return false;
        }

        $isMorningDropoff = self::isMorningDropoff($dropoffStartTime);
        if ($pickupDate < self::minimumDate($dropoffDate, $isMorningDropoff)) {
            return false;
        }

        return $pickupDate !== $dropoffDate
            || ($isMorningDropoff && $pickupStartTime >= '13:00:00');
    }

    public static function validateSelection(
        PDO $pdo,
        mixed $rawPickupDate,
        mixed $rawWindowId,
        string $dropoffDate,
        string $dropoffStartTime
    ): ?array {
        if (
            !is_string($rawPickupDate)
            || !self::isValidDate($rawPickupDate)
            || !is_string($rawWindowId)
            || preg_match('/^[1-9][0-9]{0,19}$/', $rawWindowId) !== 1
            || (strlen($rawWindowId) === 20 && strcmp($rawWindowId, '18446744073709551615') > 0)
        ) {
            return null;
        }

        $query = $pdo->prepare(
            'SELECT id, slot_code, start_time, end_time
             FROM booking_slot_types
             WHERE id = ? AND is_active = 1
             LIMIT 1'
        );
        $query->execute([$rawWindowId]);
        $window = $query->fetch();
        if (
            $window === false
            || !self::followsSchedule(
                $rawPickupDate,
                (string) $window['start_time'],
                $dropoffDate,
                $dropoffStartTime
            )
        ) {
            return null;
        }

        return [
            'date' => $rawPickupDate,
            'window' => $window,
        ];
    }

    public static function formatWindow(?string $startTime, ?string $endTime): string
    {
        if ($startTime === null || $endTime === null) {
            return 'Time not recorded';
        }

        $start = strtotime($startTime);
        $end = strtotime($endTime);
        if ($start === false || $end === false) {
            return 'Time unavailable';
        }

        return date('h:i A', $start) . ' – ' . date('h:i A', $end);
    }

    private static function isValidDate(string $date): bool
    {
        if (
            preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $date, $matches) !== 1
            || (int) $matches[1] < 1000
        ) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }
}
