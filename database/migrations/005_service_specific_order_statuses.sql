-- Apply once to an existing Hinlo Laundry Hub database after backing it up.
-- Adds processing states without removing or rewriting any existing status values.
ALTER TABLE `laundry_orders`
    MODIFY COLUMN `status` ENUM(
        'Received',
        'Washing',
        'Drying',
        'Folding',
        'Ready for Pick-Up',
        'Released',
        'Cancelled',
        'Dry Cleaning',
        'Comforter Cleaning'
    ) NOT NULL DEFAULT 'Received';

ALTER TABLE `order_status_history`
    MODIFY COLUMN `status` ENUM(
        'Received',
        'Washing',
        'Drying',
        'Folding',
        'Ready for Pick-Up',
        'Released',
        'Cancelled',
        'Dry Cleaning',
        'Comforter Cleaning'
    ) NOT NULL;
