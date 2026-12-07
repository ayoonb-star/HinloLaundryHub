-- Apply once to an existing Hinlo Laundry Hub database after backing it up.
-- Existing orders retain NULL snapshots and are not changed.
ALTER TABLE `laundry_orders`
    ADD COLUMN `customer_name_snapshot` VARCHAR(201) NULL AFTER `customer_id`;
