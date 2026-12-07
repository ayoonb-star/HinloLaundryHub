<?php

declare(strict_types=1);

final class BookingSlotAvailability
{
    public static function ensureNextSevenDays(PDO $connection): void
    {
        $todayValue = $connection->query('SELECT CURRENT_DATE()')->fetchColumn();
        $today = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $todayValue);

        if ($today === false) {
            throw new RuntimeException('Unable to determine the database current date.');
        }

        $slotTypes = $connection
            ->query('SELECT id FROM booking_slot_types WHERE is_active = 1 ORDER BY start_time')
            ->fetchAll(PDO::FETCH_COLUMN);

        if ($slotTypes === []) {
            throw new RuntimeException('No active booking slot types are configured.');
        }

        $insertSlot = $connection->prepare(
            'INSERT INTO booking_slots (slot_date, slot_type_id, capacity)
             VALUES (:slot_date, :slot_type_id, 5)
             ON DUPLICATE KEY UPDATE slot_date = VALUES(slot_date)'
        );

        for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
            $slotDate = $today->modify('+' . $dayOffset . ' days')->format('Y-m-d');

            foreach ($slotTypes as $slotTypeId) {
                $insertSlot->execute([
                    'slot_date' => $slotDate,
                    'slot_type_id' => $slotTypeId,
                ]);
            }
        }
    }
}
