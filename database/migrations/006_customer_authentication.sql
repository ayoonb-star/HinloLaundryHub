-- Customer authentication enhancement: email verification, password recovery, and secure remember-me.
-- Safe to run once against an existing database. Backup the database before migration.

ALTER TABLE `users`
    ADD COLUMN IF NOT EXISTS `email_verified_at` DATETIME NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `terms_accepted_at` DATETIME NULL AFTER `email_verified_at`;

-- Existing accounts remain usable after upgrade; only new customer registrations require verification.
UPDATE `users`
SET `email_verified_at` = COALESCE(`email_verified_at`, `created_at`)
WHERE `email_verified_at` IS NULL;

UPDATE `users`
SET `terms_accepted_at` = COALESCE(`terms_accepted_at`, `created_at`)
WHERE `terms_accepted_at` IS NULL;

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
