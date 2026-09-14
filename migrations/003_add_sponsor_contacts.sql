-- Migration 003: Contacts model for sponsors / contributors
-- A record (sponsors) is a company grouping; type stays on the record.
-- Contacts (people) hang off a record, each with its own status and emails.
-- Blacklisting a record applies to everyone in it.

CREATE TABLE IF NOT EXISTS `sponsor_contacts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sponsor_id` INT NOT NULL,
    `contact_name` VARCHAR(255) NOT NULL,
    `status` ENUM('Pending','Active','Inactive','No Reply','Blacklist') NOT NULL DEFAULT 'Pending',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_sc_sponsor` (`sponsor_id`),
    CONSTRAINT `fk_sc_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_contact_emails` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `contact_id` INT NOT NULL,
    `email_address` VARCHAR(255) NOT NULL,
    KEY `idx_sce_contact` (`contact_id`),
    CONSTRAINT `fk_sce_contact` FOREIGN KEY (`contact_id`) REFERENCES `sponsor_contacts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Company name is now optional; add a company-wide blacklist flag
ALTER TABLE `sponsors` ADD COLUMN IF NOT EXISTS `blacklisted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `type`;
ALTER TABLE `sponsors` MODIFY `name` VARCHAR(255) DEFAULT NULL;

-- Backfill: one contact per existing record (guarded for safe re-run)
INSERT INTO `sponsor_contacts` (`sponsor_id`, `contact_name`, `status`, `created_at`, `updated_at`)
SELECT s.`id`, COALESCE(NULLIF(s.`contact_name`, ''), NULLIF(s.`name`, ''), 'Unknown'),
       s.`status`, s.`created_at`, s.`updated_at`
FROM `sponsors` s
WHERE NOT EXISTS (SELECT 1 FROM `sponsor_contacts` c WHERE c.`sponsor_id` = s.`id`);

-- Backfill: move emails onto the new contacts
INSERT INTO `sponsor_contact_emails` (`contact_id`, `email_address`)
SELECT c.`id`, e.`email_address`
FROM `sponsor_emails` e
JOIN `sponsor_contacts` c ON c.`sponsor_id` = e.`sponsor_id`
WHERE NOT EXISTS (
    SELECT 1 FROM `sponsor_contact_emails` ce
    WHERE ce.`email_address` = e.`email_address` AND ce.`contact_id` = c.`id`
);

-- Blacklist flag for previously blacklisted records
UPDATE `sponsors` SET `blacklisted` = 1 WHERE `status` = 'Blacklist';

-- Drop the legacy single-contact / record-status model
ALTER TABLE `sponsors` DROP COLUMN IF EXISTS `contact_name`;
ALTER TABLE `sponsors` DROP COLUMN IF EXISTS `status`;
DROP TABLE IF EXISTS `sponsor_emails`;
