-- Apply once to an existing Hinlo Laundry Hub database after backing it up.
-- Existing bookings and orders keep NULL pickup-window references.

ALTER TABLE `bookings`
    ADD COLUMN `preferred_pickup_slot_type_id` BIGINT UNSIGNED NULL
        AFTER `preferred_pickup_date`,
    ADD KEY `idx_bookings_preferred_pickup_slot_type`
        (`preferred_pickup_slot_type_id`),
    ADD CONSTRAINT `fk_bookings_preferred_pickup_slot_type`
        FOREIGN KEY (`preferred_pickup_slot_type_id`)
        REFERENCES `booking_slot_types` (`id`)
        ON UPDATE RESTRICT
        ON DELETE RESTRICT;

ALTER TABLE `laundry_orders`
    ADD COLUMN `preferred_pickup_slot_type_id` BIGINT UNSIGNED NULL
        AFTER `preferred_pickup_date`,
    ADD KEY `idx_laundry_orders_preferred_pickup_slot_type`
        (`preferred_pickup_slot_type_id`),
    ADD CONSTRAINT `fk_laundry_orders_preferred_pickup_slot_type`
        FOREIGN KEY (`preferred_pickup_slot_type_id`)
        REFERENCES `booking_slot_types` (`id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL;
