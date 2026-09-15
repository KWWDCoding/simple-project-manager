-- Migration 006: Configurable status colors
-- Project statuses get a color used to tint the status pill in the table
-- view and the column accent in the kanban view.
-- Sponsor/contributor statuses keep their fixed ENUM values, but their pill
-- colors become configurable through a new sponsor_statuses lookup table.

-- Project statuses: add a color column (defaults seeded by slug)
ALTER TABLE `statuses`
    ADD COLUMN IF NOT EXISTS `color` VARCHAR(7) DEFAULT NULL AFTER `is_active`;

UPDATE `statuses` SET `color` = '#fef3c7' WHERE `slug` = 'pending'   AND `color` IS NULL;
UPDATE `statuses` SET `color` = '#dbeafe' WHERE `slug` = 'draft'     AND `color` IS NULL;
UPDATE `statuses` SET `color` = '#dcfce7' WHERE `slug` = 'approved'  AND `color` IS NULL;
UPDATE `statuses` SET `color` = '#cffafe' WHERE `slug` = 'published' AND `color` IS NULL;
UPDATE `statuses` SET `color` = '#e2e8f0' WHERE `slug` = 'archived'  AND `color` IS NULL;

-- Sponsor/contributor status colors (names mirror the sponsor_contacts ENUM)
CREATE TABLE IF NOT EXISTS `sponsor_statuses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `color` VARCHAR(7) DEFAULT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    UNIQUE KEY `idx_sponsor_statuses_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed defaults (guarded for safe re-run)
INSERT INTO `sponsor_statuses` (`name`, `slug`, `color`, `sort_order`)
SELECT `name`, `slug`, `color`, `sort_order`
FROM (
    SELECT 'Pending' AS `name`, 'pending' AS `slug`, '#fef3c7' AS `color`, 1 AS `sort_order`
    UNION ALL SELECT 'Active', 'active', '#dcfce7', 2
    UNION ALL SELECT 'Inactive', 'inactive', '#e2e8f0', 3
    UNION ALL SELECT 'No Reply', 'no-reply', '#dbeafe', 4
    UNION ALL SELECT 'Blacklist', 'blacklist', '#fee2e2', 5
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `sponsor_statuses`);
