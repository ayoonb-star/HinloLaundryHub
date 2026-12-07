-- Apply once to an existing Hinlo Laundry Hub database after backing it up.
-- Existing booking selections are backfilled where their fragrance still exists.
ALTER TABLE `booking_items`
    ADD COLUMN `fragrance_name_snapshot` VARCHAR(100) NULL AFTER `fragrance_id`;

UPDATE `booking_items` AS bi
INNER JOIN `fragrances` AS f ON f.`id` = bi.`fragrance_id`
SET bi.`fragrance_name_snapshot` = f.`name`
WHERE bi.`fragrance_name_snapshot` IS NULL;
