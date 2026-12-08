-- Non-destructive bootstrap: existing tables and data are not dropped or migrated.
CREATE DATABASE IF NOT EXISTS `hinlo_laundry_hub_db`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `hinlo_laundry_hub_db`;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(50) NOT NULL,
    `email` VARCHAR(191) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('Administrator', 'Staff', 'Customer') NOT NULL,
    `status` ENUM('Active', 'Inactive', 'Suspended') NOT NULL DEFAULT 'Active',
    `email_verified_at` DATETIME NULL,
    `terms_accepted_at` DATETIME NULL,
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_username` (`username`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `authentication_tokens` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `purpose` ENUM('verification', 'reset', 'remember') NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_authentication_tokens_hash` (`purpose`, `token_hash`),
    KEY `idx_authentication_tokens_lookup` (`user_id`, `purpose`, `expires_at`, `used_at`),
    CONSTRAINT `fk_authentication_tokens_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `identifier_hash` CHAR(64) NOT NULL,
    `ip_hash` CHAR(64) NOT NULL,
    `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_login_attempts_identifier_time` (`identifier_hash`, `attempted_at`),
    KEY `idx_login_attempts_ip_time` (`ip_hash`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_profiles` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(30) NULL,
    `address` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_customer_profiles_user` (`user_id`),
    CONSTRAINT `fk_customer_profiles_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_profiles` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `employee_number` VARCHAR(50) NOT NULL,
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(30) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_staff_profiles_user` (`user_id`),
    UNIQUE KEY `uq_staff_profiles_employee_number` (`employee_number`),
    CONSTRAINT `fk_staff_profiles_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `laundry_categories` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_laundry_categories_name` (`name`),
    CONSTRAINT `chk_laundry_categories_active` CHECK (`is_active` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `services` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL,
    `pricing_mode` ENUM('PerKilogram', 'PerPiece', 'Flat') NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_services_name` (`name`),
    CONSTRAINT `chk_services_active` CHECK (`is_active` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `service_prices` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `service_id` BIGINT UNSIGNED NOT NULL,
    `laundry_category_id` BIGINT UNSIGNED NULL,
    `category_scope_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `price` DECIMAL(10,2) NOT NULL,
    `effective_from` DATETIME NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_service_price_effective_start`
        (`service_id`, `category_scope_id`, `effective_from`),
    KEY `idx_service_prices_lookup`
        (`service_id`, `category_scope_id`, `effective_from`),
    KEY `idx_service_prices_category` (`laundry_category_id`),
    CONSTRAINT `chk_service_prices_positive` CHECK (`price` > 0),
    CONSTRAINT `chk_service_prices_active` CHECK (`is_active` IN (0, 1)),
    CONSTRAINT `fk_service_prices_service`
        FOREIGN KEY (`service_id`) REFERENCES `services` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_service_prices_category`
        FOREIGN KEY (`laundry_category_id`) REFERENCES `laundry_categories` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fragrances` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fragrances_name` (`name`),
    CONSTRAINT `chk_fragrances_active` CHECK (`is_active` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_slot_types` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slot_code` ENUM(
        '08:00-10:00',
        '10:00-12:00',
        '13:00-15:00',
        '15:00-17:00'
    ) NOT NULL,
    `start_time` TIME NOT NULL,
    `end_time` TIME NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_booking_slot_types_code` (`slot_code`),
    UNIQUE KEY `uq_booking_slot_types_times` (`start_time`, `end_time`),
    CONSTRAINT `chk_booking_slot_types_active` CHECK (`is_active` IN (0, 1)),
    CONSTRAINT `chk_booking_slot_types_hours` CHECK (
        (`slot_code` = '08:00-10:00' AND `start_time` = '08:00:00' AND `end_time` = '10:00:00')
        OR (`slot_code` = '10:00-12:00' AND `start_time` = '10:00:00' AND `end_time` = '12:00:00')
        OR (`slot_code` = '13:00-15:00' AND `start_time` = '13:00:00' AND `end_time` = '15:00:00')
        OR (`slot_code` = '15:00-17:00' AND `start_time` = '15:00:00' AND `end_time` = '17:00:00')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_slots` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slot_date` DATE NOT NULL,
    `slot_type_id` BIGINT UNSIGNED NOT NULL,
    `capacity` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `reserved_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_booking_slots_date_type` (`slot_date`, `slot_type_id`),
    KEY `idx_booking_slots_type_date` (`slot_type_id`, `slot_date`),
    CONSTRAINT `chk_booking_slots_capacity` CHECK (
        `capacity` BETWEEN 1 AND 5 AND `reserved_count` <= `capacity`
    ),
    CONSTRAINT `fk_booking_slots_type`
        FOREIGN KEY (`slot_type_id`) REFERENCES `booking_slot_types` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bookings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `booking_number` VARCHAR(30) NOT NULL,
    `customer_id` BIGINT UNSIGNED NOT NULL,
    `booking_slot_id` BIGINT UNSIGNED NOT NULL,
    `preferred_pickup_date` DATE NULL,
    `preferred_pickup_slot_type_id` BIGINT UNSIGNED NULL,
    `service_type` ENUM('Drop-off') NOT NULL DEFAULT 'Drop-off',
    `status` ENUM('Pending', 'Confirmed', 'Cancelled', 'Completed') NOT NULL DEFAULT 'Pending',
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bookings_number` (`booking_number`),
    KEY `idx_bookings_customer_status` (`customer_id`, `status`),
    KEY `idx_bookings_slot_status` (`booking_slot_id`, `status`),
    KEY `idx_bookings_preferred_pickup_slot_type` (`preferred_pickup_slot_type_id`),
    CONSTRAINT `fk_bookings_customer`
        FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_bookings_slot`
        FOREIGN KEY (`booking_slot_id`) REFERENCES `booking_slots` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `fk_bookings_preferred_pickup_slot_type`
        FOREIGN KEY (`preferred_pickup_slot_type_id`) REFERENCES `booking_slot_types` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `booking_id` BIGINT UNSIGNED NOT NULL,
    `service_id` BIGINT UNSIGNED NULL,
    `service_price_id` BIGINT UNSIGNED NULL,
    `service_name_snapshot` VARCHAR(100) NULL,
    `pricing_mode_snapshot` ENUM('PerKilogram', 'PerPiece', 'Flat') NULL,
    `unit_price_snapshot` DECIMAL(10,2) NULL,
    `estimated_total_snapshot` DECIMAL(10,2) NULL,
    `laundry_category_id` BIGINT UNSIGNED NULL,
    `fragrance_id` BIGINT UNSIGNED NULL,
    `fragrance_name_snapshot` VARCHAR(100) NULL,
    `estimated_weight` DECIMAL(10,2) NULL,
    `estimated_quantity` INT UNSIGNED NULL,
    `notes` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_booking_items_booking` (`booking_id`),
    KEY `idx_booking_items_service` (`service_id`),
    KEY `idx_booking_items_price` (`service_price_id`),
    KEY `idx_booking_items_category` (`laundry_category_id`),
    KEY `idx_booking_items_fragrance` (`fragrance_id`),
    CONSTRAINT `chk_booking_items_weight` CHECK (
        `estimated_weight` IS NULL OR `estimated_weight` > 0
    ),
    CONSTRAINT `chk_booking_items_quantity` CHECK (
        `estimated_quantity` IS NULL OR `estimated_quantity` > 0
    ),
    CONSTRAINT `chk_booking_items_measure` CHECK (
        (`estimated_weight` IS NOT NULL AND `estimated_weight` > 0)
        OR (`estimated_quantity` IS NOT NULL AND `estimated_quantity` > 0)
    ),
    CONSTRAINT `chk_booking_items_snapshot_fields` CHECK (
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
    CONSTRAINT `fk_booking_items_booking`
        FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_booking_items_service`
        FOREIGN KEY (`service_id`) REFERENCES `services` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_booking_items_price`
        FOREIGN KEY (`service_price_id`) REFERENCES `service_prices` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_booking_items_category`
        FOREIGN KEY (`laundry_category_id`) REFERENCES `laundry_categories` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_booking_items_fragrance`
        FOREIGN KEY (`fragrance_id`) REFERENCES `fragrances` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `laundry_orders` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `booking_id` BIGINT UNSIGNED NULL,
    `customer_id` BIGINT UNSIGNED NULL,
    `customer_name_snapshot` VARCHAR(201) NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `order_number` VARCHAR(30) NOT NULL,
    `status` ENUM(
        'Received',
        'Washing',
        'Drying',
        'Folding',
        'Ready for Pick-Up',
        'Released',
        'Cancelled',
        'Dry Cleaning',
        'Comforter Cleaning'
    ) NOT NULL DEFAULT 'Received',
    `total_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `payment_status` ENUM('Unpaid', 'Partial', 'Paid', 'Refunded') NOT NULL DEFAULT 'Unpaid',
    `received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `preferred_pickup_date` DATE NULL,
    `preferred_pickup_slot_type_id` BIGINT UNSIGNED NULL,
    `completed_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_laundry_orders_number` (`order_number`),
    KEY `idx_laundry_orders_booking` (`booking_id`),
    KEY `idx_laundry_orders_customer_status` (`customer_id`, `status`),
    KEY `idx_laundry_orders_status_received` (`status`, `received_at`),
    KEY `idx_laundry_orders_creator` (`created_by`),
    KEY `idx_laundry_orders_preferred_pickup_date` (`preferred_pickup_date`),
    KEY `idx_laundry_orders_preferred_pickup_slot_type` (`preferred_pickup_slot_type_id`),
    CONSTRAINT `chk_laundry_orders_total` CHECK (`total_amount` >= 0),
    CONSTRAINT `fk_laundry_orders_booking`
        FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_laundry_orders_customer`
        FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_laundry_orders_creator`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_laundry_orders_preferred_pickup_slot_type`
        FOREIGN KEY (`preferred_pickup_slot_type_id`) REFERENCES `booking_slot_types` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id` BIGINT UNSIGNED NOT NULL,
    `service_id` BIGINT UNSIGNED NULL,
    `laundry_category_id` BIGINT UNSIGNED NULL,
    `fragrance_id` BIGINT UNSIGNED NULL,
    `service_price_id` BIGINT UNSIGNED NULL,
    `service_name` VARCHAR(100) NOT NULL,
    `pricing_mode` ENUM('PerKilogram', 'PerPiece', 'Flat') NOT NULL,
    `category_name` VARCHAR(100) NULL,
    `fragrance_name` VARCHAR(100) NULL,
    `quantity` INT UNSIGNED NULL,
    `weight` DECIMAL(10,2) NULL,
    `unit_price` DECIMAL(10,2) NOT NULL,
    `line_total` DECIMAL(10,2) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_order_items_order` (`order_id`),
    KEY `idx_order_items_service` (`service_id`),
    KEY `idx_order_items_category` (`laundry_category_id`),
    KEY `idx_order_items_fragrance` (`fragrance_id`),
    KEY `idx_order_items_price` (`service_price_id`),
    CONSTRAINT `chk_order_items_quantity` CHECK (`quantity` IS NULL OR `quantity` > 0),
    CONSTRAINT `chk_order_items_weight` CHECK (`weight` IS NULL OR `weight` > 0),
    CONSTRAINT `chk_order_items_measure` CHECK (`quantity` IS NOT NULL OR `weight` IS NOT NULL),
    CONSTRAINT `chk_order_items_unit_price` CHECK (`unit_price` > 0),
    CONSTRAINT `chk_order_items_line_total` CHECK (`line_total` > 0),
    CONSTRAINT `fk_order_items_order`
        FOREIGN KEY (`order_id`) REFERENCES `laundry_orders` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_order_items_service`
        FOREIGN KEY (`service_id`) REFERENCES `services` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_order_items_category`
        FOREIGN KEY (`laundry_category_id`) REFERENCES `laundry_categories` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_order_items_fragrance`
        FOREIGN KEY (`fragrance_id`) REFERENCES `fragrances` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_order_items_price`
        FOREIGN KEY (`service_price_id`) REFERENCES `service_prices` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_status_history` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id` BIGINT UNSIGNED NOT NULL,
    `changed_by` BIGINT UNSIGNED NULL,
    `status` ENUM(
        'Received',
        'Washing',
        'Drying',
        'Folding',
        'Ready for Pick-Up',
        'Released',
        'Cancelled',
        'Dry Cleaning',
        'Comforter Cleaning'
    ) NOT NULL,
    `notes` VARCHAR(255) NULL,
    `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_order_status_history_order_changed` (`order_id`, `changed_at`),
    KEY `idx_order_status_history_user` (`changed_by`),
    CONSTRAINT `fk_order_status_history_order`
        FOREIGN KEY (`order_id`) REFERENCES `laundry_orders` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_order_status_history_user`
        FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payments` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id` BIGINT UNSIGNED NOT NULL,
    `recorded_by` BIGINT UNSIGNED NULL,
    `payment_number` VARCHAR(30) NOT NULL,
    `amount` DECIMAL(10,2) NOT NULL,
    `payment_method` ENUM('Cash', 'GCash', 'Bank Transfer', 'Card', 'Other') NOT NULL,
    `reference_number` VARCHAR(100) NULL,
    `paid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `notes` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_payments_number` (`payment_number`),
    KEY `idx_payments_order_paid` (`order_id`, `paid_at`),
    KEY `idx_payments_recorded_by` (`recorded_by`),
    CONSTRAINT `chk_payments_amount` CHECK (`amount` > 0),
    CONSTRAINT `fk_payments_order`
        FOREIGN KEY (`order_id`) REFERENCES `laundry_orders` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_payments_recorder`
        FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `order_id` BIGINT UNSIGNED NULL,
    `title` VARCHAR(150) NOT NULL,
    `message` TEXT NOT NULL,
    `type` VARCHAR(50) NOT NULL DEFAULT 'General',
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `read_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notifications_user_read_created` (`user_id`, `is_read`, `created_at`),
    KEY `idx_notifications_order` (`order_id`),
    UNIQUE KEY `uq_notifications_order_type` (`order_id`, `type`),
    CONSTRAINT `chk_notifications_is_read` CHECK (`is_read` IN (0, 1)),
    CONSTRAINT `fk_notifications_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_notifications_order`
        FOREIGN KEY (`order_id`) REFERENCES `laundry_orders` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `activity_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NULL,
    `action` VARCHAR(100) NOT NULL,
    `entity_type` VARCHAR(100) NULL,
    `entity_id` BIGINT UNSIGNED NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_activity_logs_user_created` (`user_id`, `created_at`),
    KEY `idx_activity_logs_entity` (`entity_type`, `entity_id`),
    CONSTRAINT `fk_activity_logs_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key` VARCHAR(100) NOT NULL,
    `setting_value` TEXT NULL,
    `setting_group` VARCHAR(100) NOT NULL DEFAULT 'General',
    `description` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_system_settings_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `laundry_categories` (`name`) VALUES
    ('Beddings'),
    ('Shirts'),
    ('Pants'),
    ('Suits / Formal Wear'),
    ('Uniforms'),
    ('Towels'),
    ('Jackets'),
    ('Curtains'),
    ('Blankets'),
    ('Others')
ON DUPLICATE KEY UPDATE `name` = `name`;

INSERT INTO `services` (`name`, `pricing_mode`) VALUES
    ('Wash-Dry-Fold', 'PerKilogram'),
    ('Dry Cleaning', 'PerPiece'),
    ('Ironing', 'PerKilogram'),
    ('Comforter Cleaning', 'PerPiece')
ON DUPLICATE KEY UPDATE `name` = `name`;

INSERT INTO `booking_slot_types` (`slot_code`, `start_time`, `end_time`) VALUES
    ('08:00-10:00', '08:00:00', '10:00:00'),
    ('10:00-12:00', '10:00:00', '12:00:00'),
    ('13:00-15:00', '13:00:00', '15:00:00'),
    ('15:00-17:00', '15:00:00', '17:00:00')
ON DUPLICATE KEY UPDATE `slot_code` = `slot_code`;

INSERT INTO `service_prices` (`service_id`, `laundry_category_id`, `price`, `effective_from`)
SELECT `s`.`id`, NULL, `seed`.`price`, CURRENT_TIMESTAMP
FROM (
    SELECT 'Wash-Dry-Fold' AS `service_name`, 60.00 AS `price`
    UNION ALL SELECT 'Dry Cleaning', 150.00
    UNION ALL SELECT 'Ironing', 40.00
    UNION ALL SELECT 'Comforter Cleaning', 200.00
) AS `seed`
INNER JOIN `services` AS `s` ON `s`.`name` = `seed`.`service_name`
WHERE NOT EXISTS (
    SELECT 1
    FROM `service_prices` AS `existing`
    WHERE `existing`.`service_id` = `s`.`id`
      AND `existing`.`category_scope_id` = 0
);

INSERT INTO `booking_slots` (`slot_date`, `slot_type_id`, `capacity`)
SELECT `day_list`.`slot_date`, `slot_type`.`id`, 5
FROM (
    SELECT CURRENT_DATE() AS `slot_date`
    UNION ALL SELECT DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY)
    UNION ALL SELECT DATE_ADD(CURRENT_DATE(), INTERVAL 2 DAY)
    UNION ALL SELECT DATE_ADD(CURRENT_DATE(), INTERVAL 3 DAY)
    UNION ALL SELECT DATE_ADD(CURRENT_DATE(), INTERVAL 4 DAY)
    UNION ALL SELECT DATE_ADD(CURRENT_DATE(), INTERVAL 5 DAY)
    UNION ALL SELECT DATE_ADD(CURRENT_DATE(), INTERVAL 6 DAY)
) AS `day_list`
CROSS JOIN `booking_slot_types` AS `slot_type`
WHERE `slot_type`.`is_active` = 1
  AND NOT EXISTS (
      SELECT 1
      FROM `booking_slots` AS `existing`
      WHERE `existing`.`slot_date` = `day_list`.`slot_date`
        AND `existing`.`slot_type_id` = `slot_type`.`id`
  );

DELIMITER $$

-- Slot-counter changes occur atomically with the booking row in InnoDB.
CREATE TRIGGER IF NOT EXISTS `trg_bookings_capacity_before_insert`
BEFORE INSERT ON `bookings`
FOR EACH ROW
BEGIN
    DECLARE v_slot_date DATE DEFAULT NULL;
    DECLARE v_slot_active TINYINT DEFAULT NULL;
    DECLARE CONTINUE HANDLER FOR NOT FOUND
        SET v_slot_date = NULL, v_slot_active = NULL;

    SELECT `bs`.`slot_date`, `bst`.`is_active`
      INTO v_slot_date, v_slot_active
      FROM `booking_slots` AS `bs`
      INNER JOIN `booking_slot_types` AS `bst` ON `bst`.`id` = `bs`.`slot_type_id`
     WHERE `bs`.`id` = NEW.`booking_slot_id`
     FOR UPDATE;

    IF v_slot_date IS NULL OR v_slot_active <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The selected booking slot is not available.';
    END IF;

    IF v_slot_date < CURRENT_DATE()
       OR v_slot_date > DATE_ADD(CURRENT_DATE(), INTERVAL 6 DAY) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bookings are limited to the next seven calendar days.';
    END IF;

    IF NEW.`status` IN ('Pending', 'Confirmed') THEN
        UPDATE `booking_slots`
           SET `reserved_count` = `reserved_count` + 1
         WHERE `id` = NEW.`booking_slot_id`
           AND `reserved_count` < `capacity`;

        IF ROW_COUNT() <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected booking slot has reached capacity.';
        END IF;
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_bookings_capacity_before_update`
BEFORE UPDATE ON `bookings`
FOR EACH ROW
BEGIN
    DECLARE v_slot_date DATE DEFAULT NULL;
    DECLARE v_slot_active TINYINT DEFAULT NULL;
    DECLARE CONTINUE HANDLER FOR NOT FOUND
        SET v_slot_date = NULL, v_slot_active = NULL;

    IF NEW.`booking_slot_id` <> OLD.`booking_slot_id`
       OR (
           NEW.`status` <> OLD.`status`
           AND NEW.`status` IN ('Pending', 'Confirmed')
       ) THEN
        SELECT `bs`.`slot_date`, `bst`.`is_active`
          INTO v_slot_date, v_slot_active
          FROM `booking_slots` AS `bs`
          INNER JOIN `booking_slot_types` AS `bst` ON `bst`.`id` = `bs`.`slot_type_id`
         WHERE `bs`.`id` = NEW.`booking_slot_id`
         FOR UPDATE;

        IF v_slot_date IS NULL OR v_slot_active <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected booking slot is not available.';
        END IF;

        IF v_slot_date < CURRENT_DATE()
           OR v_slot_date > DATE_ADD(CURRENT_DATE(), INTERVAL 6 DAY) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Bookings are limited to the next seven calendar days.';
        END IF;
    END IF;

    IF OLD.`status` IN ('Pending', 'Confirmed')
       AND (
           NEW.`status` NOT IN ('Pending', 'Confirmed')
           OR NEW.`booking_slot_id` <> OLD.`booking_slot_id`
       ) THEN
        UPDATE `booking_slots`
           SET `reserved_count` = `reserved_count` - 1
         WHERE `id` = OLD.`booking_slot_id`
           AND `reserved_count` > 0;

        IF ROW_COUNT() <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Booking slot reservation count is inconsistent.';
        END IF;
    END IF;

    IF NEW.`status` IN ('Pending', 'Confirmed')
       AND (
           OLD.`status` NOT IN ('Pending', 'Confirmed')
           OR NEW.`booking_slot_id` <> OLD.`booking_slot_id`
       ) THEN
        UPDATE `booking_slots`
           SET `reserved_count` = `reserved_count` + 1
         WHERE `id` = NEW.`booking_slot_id`
           AND `reserved_count` < `capacity`;

        IF ROW_COUNT() <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The selected booking slot has reached capacity.';
        END IF;
    END IF;
END$$

CREATE TRIGGER IF NOT EXISTS `trg_bookings_prevent_delete`
BEFORE DELETE ON `bookings`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Bookings cannot be deleted; cancel the booking instead.';
END$$

CREATE TRIGGER IF NOT EXISTS `trg_service_prices_scope_before_insert`
BEFORE INSERT ON `service_prices`
FOR EACH ROW
BEGIN
    SET NEW.`category_scope_id` = COALESCE(NEW.`laundry_category_id`, 0);
END$$

CREATE TRIGGER IF NOT EXISTS `trg_service_prices_scope_before_update`
BEFORE UPDATE ON `service_prices`
FOR EACH ROW
BEGIN
    SET NEW.`category_scope_id` = COALESCE(NEW.`laundry_category_id`, 0);
END$$

DELIMITER ;
