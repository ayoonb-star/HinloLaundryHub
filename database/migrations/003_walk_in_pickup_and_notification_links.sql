-- Apply once to an existing Hinlo Laundry Hub database after backing it up.
-- Existing records remain valid because both new columns are nullable.

ALTER TABLE `laundry_orders`
    ADD COLUMN `preferred_pickup_date` DATE NULL AFTER `received_at`,
    ADD INDEX `idx_laundry_orders_preferred_pickup_date`
        (`preferred_pickup_date`);

ALTER TABLE `notifications`
    ADD COLUMN `order_id` BIGINT UNSIGNED NULL AFTER `user_id`,
    ADD UNIQUE INDEX `uq_notifications_order_type` (`order_id`, `type`),
    ADD INDEX `idx_notifications_order` (`order_id`),
    ADD CONSTRAINT `fk_notifications_order`
        FOREIGN KEY (`order_id`) REFERENCES `laundry_orders` (`id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE;
