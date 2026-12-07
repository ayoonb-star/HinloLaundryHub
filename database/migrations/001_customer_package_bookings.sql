-- Apply once to an existing Hinlo Laundry Hub database after backing it up.
-- Existing booking rows remain valid with NULL pickup dates and snapshots.
ALTER TABLE `bookings`
    ADD COLUMN `preferred_pickup_date` DATE NULL AFTER `booking_slot_id`;

ALTER TABLE `booking_items`
    ADD COLUMN `service_id` BIGINT UNSIGNED NULL AFTER `booking_id`,
    ADD COLUMN `service_price_id` BIGINT UNSIGNED NULL AFTER `service_id`,
    ADD COLUMN `service_name_snapshot` VARCHAR(100) NULL AFTER `service_price_id`,
    ADD COLUMN `pricing_mode_snapshot` ENUM('PerKilogram', 'PerPiece', 'Flat') NULL AFTER `service_name_snapshot`,
    ADD COLUMN `unit_price_snapshot` DECIMAL(10,2) NULL AFTER `pricing_mode_snapshot`,
    ADD COLUMN `estimated_total_snapshot` DECIMAL(10,2) NULL AFTER `unit_price_snapshot`,
    ADD KEY `idx_booking_items_service` (`service_id`),
    ADD KEY `idx_booking_items_price` (`service_price_id`),
    ADD CONSTRAINT `chk_booking_items_snapshot_fields` CHECK (
        (
            `service_name_snapshot` IS NULL
            AND `pricing_mode_snapshot` IS NULL
            AND `unit_price_snapshot` IS NULL
            AND `estimated_total_snapshot` IS NULL
        )
        OR (
            `service_name_snapshot` IS NOT NULL
            AND `pricing_mode_snapshot` IS NOT NULL
            AND `unit_price_snapshot` IS NOT NULL
            AND `unit_price_snapshot` > 0
            AND `estimated_total_snapshot` IS NOT NULL
            AND `estimated_total_snapshot` > 0
        )
    ),
    ADD CONSTRAINT `fk_booking_items_service`
        FOREIGN KEY (`service_id`) REFERENCES `services` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT `fk_booking_items_price`
        FOREIGN KEY (`service_price_id`) REFERENCES `service_prices` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL;
