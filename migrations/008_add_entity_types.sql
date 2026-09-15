-- Migration 008: User-defined entity types (Sponsors / Contributors / etc.)
-- Replaces the hardcoded sponsors.type (0 = Sponsor, 1 = Contributor) with a
-- configurable registry of "entity types". Each entity type has a category
-- (fee = Fee Paying, general) and decides which project-history section it uses
-- (order history, articles tracking, or both).
--
-- Fee paying entity types define their own set of fee fields (replacing the
-- fixed article_price / link_price columns on sponsors). Values are stored per
-- entity in sponsor_fees.

CREATE TABLE IF NOT EXISTS `entity_types` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `name_plural` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `category` ENUM('fee','general') NOT NULL DEFAULT 'general',
    `tracks` ENUM('orders','articles','both') NOT NULL DEFAULT 'articles',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY `idx_et_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `entity_type_fees` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `entity_type_id` INT NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    KEY `idx_etf_type` (`entity_type_id`),
    CONSTRAINT `fk_etf_type` FOREIGN KEY (`entity_type_id`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_fees` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sponsor_id` INT NOT NULL,
    `fee_type_id` INT NOT NULL,
    `value` VARCHAR(50) DEFAULT NULL,
    UNIQUE KEY `uq_sf_pair` (`sponsor_id`, `fee_type_id`),
    CONSTRAINT `fk_sf_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sf_fee_type` FOREIGN KEY (`fee_type_id`) REFERENCES `entity_type_fees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the default entity types (guarded for safe re-run)
INSERT INTO `entity_types` (`name`, `name_plural`, `slug`, `category`, `tracks`, `sort_order`, `is_active`)
SELECT `name`, `name_plural`, `slug`, `category`, `tracks`, `sort_order`, `is_active`
FROM (
    SELECT 'Sponsor' AS `name`, 'Sponsors' AS `name_plural`, 'sponsor' AS `slug`, 'fee' AS `category`, 'orders' AS `tracks`, 1 AS `sort_order`, 1 AS `is_active`
    UNION ALL SELECT 'Contributor', 'Contributors', 'contributor', 'general', 'articles', 2, 1
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `entity_types`);

-- Default fee fields for the fee paying Sponsor type
INSERT INTO `entity_type_fees` (`entity_type_id`, `name`, `sort_order`)
SELECT et.`id`, f.`name`, f.`sort_order`
FROM `entity_types` et
JOIN (
    SELECT 'Article Price' AS `name`, 1 AS `sort_order`
    UNION ALL SELECT 'Link Price', 2
) AS f
WHERE et.`slug` = 'sponsor'
  AND NOT EXISTS (
      SELECT 1 FROM `entity_type_fees` ef
      WHERE ef.`entity_type_id` = et.`id` AND ef.`name` = f.`name`
  );

-- Existing sponsors: map old type (0 = Sponsor, 1 = Contributor) onto entity_type_id
ALTER TABLE `sponsors`
    ADD COLUMN IF NOT EXISTS `entity_type_id` INT DEFAULT NULL AFTER `type`;

UPDATE `sponsors` s
JOIN `entity_types` et
    ON et.`slug` = CASE s.`type` WHEN 0 THEN 'sponsor' ELSE 'contributor' END
SET s.`entity_type_id` = et.`id`
WHERE s.`entity_type_id` IS NULL;

-- Fall back to the general type for any row that did not resolve
UPDATE `sponsors` s
JOIN `entity_types` et ON et.`slug` = 'contributor'
SET s.`entity_type_id` = et.`id`
WHERE s.`entity_type_id` IS NULL;

-- Preserve legacy article_price / link_price values as fee entries
INSERT INTO `sponsor_fees` (`sponsor_id`, `fee_type_id`, `value`)
SELECT s.`id`, ef.`id`, s.`article_price`
FROM `sponsors` s
JOIN `entity_types` et ON et.`id` = s.`entity_type_id` AND et.`slug` = 'sponsor'
JOIN `entity_type_fees` ef ON ef.`entity_type_id` = et.`id` AND ef.`name` = 'Article Price'
WHERE s.`article_price` IS NOT NULL AND s.`article_price` <> ''
  AND NOT EXISTS (
      SELECT 1 FROM `sponsor_fees` sf
      WHERE sf.`sponsor_id` = s.`id` AND sf.`fee_type_id` = ef.`id`
  );

INSERT INTO `sponsor_fees` (`sponsor_id`, `fee_type_id`, `value`)
SELECT s.`id`, ef.`id`, s.`link_price`
FROM `sponsors` s
JOIN `entity_types` et ON et.`id` = s.`entity_type_id` AND et.`slug` = 'sponsor'
JOIN `entity_type_fees` ef ON ef.`entity_type_id` = et.`id` AND ef.`name` = 'Link Price'
WHERE s.`link_price` IS NOT NULL AND s.`link_price` <> ''
  AND NOT EXISTS (
      SELECT 1 FROM `sponsor_fees` sf
      WHERE sf.`sponsor_id` = s.`id` AND sf.`fee_type_id` = ef.`id`
  );

-- Remap order_type_sponsor_types from hardcoded types (0 = Sponsor, 1 = Contributor)
-- on to entity type ids. This block must not depend on migration 005 having fully
-- applied, so the order-types tables are (re)created here if absent. On a database
-- where 005 already created them these CREATE ... IF NOT EXISTS statements are no-ops.
CREATE TABLE IF NOT EXISTS `order_types` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY `idx_ot_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_type_sponsor_types` (
    `order_type_id` INT NOT NULL,
    `sponsor_type` TINYINT NOT NULL,
    PRIMARY KEY (`order_type_id`, `sponsor_type`),
    CONSTRAINT `fk_otst_order_type` FOREIGN KEY (`order_type_id`) REFERENCES `order_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The remap below is only meaningful while sponsor_type is still the legacy
-- TINYINT holding 0/1. Once it has been tightened to INT the file is a safe
-- no-op, so a failed or partial earlier attempt can simply be re-run.
SET @otst_legacy := (
    SELECT COUNT(*)
    FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE()
      AND `TABLE_NAME` = 'order_type_sponsor_types'
      AND `COLUMN_NAME` = 'sponsor_type'
      AND `DATA_TYPE` = 'tinyint'
);

-- 1. Map legacy 0/1 onto entity type ids (0 => Sponsor, 1 => Contributor)
SET @remap_sql := IF(@otst_legacy > 0,
    'UPDATE `order_type_sponsor_types` otst SET otst.`sponsor_type` = (SELECT `id` FROM `entity_types` WHERE `slug` = CASE otst.`sponsor_type` WHEN 0 THEN ''sponsor'' ELSE ''contributor'' END) WHERE otst.`sponsor_type` IN (0, 1)',
    'SELECT 1');
PREPARE remap_stmt FROM @remap_sql;
EXECUTE remap_stmt;
DEALLOCATE PREPARE remap_stmt;

-- 2. Clear any orphaned mappings before tightening the column
SET @clean_sql := IF(@otst_legacy > 0,
    'DELETE FROM `order_type_sponsor_types` WHERE `sponsor_type` NOT IN (SELECT `id` FROM `entity_types`)',
    'SELECT 1');
PREPARE clean_stmt FROM @clean_sql;
EXECUTE clean_stmt;
DEALLOCATE PREPARE clean_stmt;

-- 3. Tighten sponsor_type to INT (must happen before the FK can reference an INT id)
SET @tighten_sql := IF(@otst_legacy > 0,
    'ALTER TABLE `order_type_sponsor_types` MODIFY COLUMN `sponsor_type` INT NOT NULL',
    'SELECT 1');
PREPARE tighten_stmt FROM @tighten_sql;
EXECUTE tighten_stmt;
DEALLOCATE PREPARE tighten_stmt;

-- 4. Link sponsor_type to entity_types (kept separate from the MODIFY above —
--    combining DROP/MODIFY/ADD in one ALTER fails on MariaDB)
SET @otst_fk_sql := IF(@otst_legacy > 0,
    'ALTER TABLE `order_type_sponsor_types` ADD CONSTRAINT `fk_otst_entity_type` FOREIGN KEY (`sponsor_type`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE',
    'SELECT 1');
PREPARE otst_fk_stmt FROM @otst_fk_sql;
EXECUTE otst_fk_stmt;
DEALLOCATE PREPARE otst_fk_stmt;

-- Existing sponsors reference the entity types table (no cascade — deletes are
-- managed by the API). Drop-then-add keeps this re-runnable, but the DROP and ADD
-- must stay in separate ALTER statements (a combined statement fails on MariaDB).
ALTER TABLE `sponsors`
    DROP FOREIGN KEY IF EXISTS `fk_sponsors_entity_type`;
ALTER TABLE `sponsors`
    ADD CONSTRAINT `fk_sponsors_entity_type` FOREIGN KEY (`entity_type_id`) REFERENCES `entity_types` (`id`);