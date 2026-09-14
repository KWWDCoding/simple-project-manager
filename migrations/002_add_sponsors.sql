-- Migration 002: Add sponsor / contributor tables
-- Consolidated sponsor & contributor management
-- type: 0 = Sponsor, 1 = Contributor

CREATE TABLE IF NOT EXISTS `sponsors` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL DEFAULT '',
    `contact_name` VARCHAR(255) DEFAULT NULL,
    `type` TINYINT NOT NULL DEFAULT 0,
    `status` ENUM('Pending','Active','Inactive','No Reply','Blacklist') NOT NULL DEFAULT 'Pending',
    `article_price` VARCHAR(50) DEFAULT NULL,
    `link_price` VARCHAR(50) DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_sponsors_type` (`type`),
    KEY `idx_sponsors_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_emails` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sponsor_id` INT NOT NULL,
    `email_address` VARCHAR(255) NOT NULL,
    KEY `idx_se_sponsor` (`sponsor_id`),
    CONSTRAINT `fk_se_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_notes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sponsor_id` INT NOT NULL,
    `note_date` DATE DEFAULT NULL,
    `note_content` TEXT DEFAULT NULL,
    KEY `idx_sn_sponsor` (`sponsor_id`),
    CONSTRAINT `fk_sn_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sponsor_id` INT NOT NULL,
    `order_date` DATE DEFAULT NULL,
    `order_reference` VARCHAR(255) DEFAULT NULL,
    `order_destination` VARCHAR(255) DEFAULT NULL,
    `order_article_url` VARCHAR(255) DEFAULT NULL,
    `order_content` TEXT DEFAULT NULL,
    KEY `idx_so_sponsor` (`sponsor_id`),
    CONSTRAINT `fk_so_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_articles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sponsor_id` INT NOT NULL,
    `date_received` DATE DEFAULT NULL,
    `date_live` DATE DEFAULT NULL,
    `article_title` VARCHAR(255) DEFAULT NULL,
    `article_url` VARCHAR(255) DEFAULT NULL,
    `article_status` TINYINT NOT NULL DEFAULT 0,
    KEY `idx_sa_sponsor` (`sponsor_id`),
    CONSTRAINT `fk_sa_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Link projects to a single sponsor / contributor
-- (IF NOT EXISTS keeps the migration safe to re-run after a partial manual apply)
ALTER TABLE `projects` ADD COLUMN IF NOT EXISTS `sponsor_id` INT DEFAULT NULL AFTER `status_id`;
ALTER TABLE `projects` ADD KEY IF NOT EXISTS `idx_projects_sponsor` (`sponsor_id`);
