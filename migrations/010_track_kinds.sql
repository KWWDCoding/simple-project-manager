-- 010: Pluggable track kinds + generic catalogs.
-- Replaces the hardcoded orders/articles "tracks" model with user-defined
-- track kinds (with configurable fields) and a generic catalog mechanism
-- (replacing order_types). Migrates existing history rows into the new
-- storage, then drops the legacy tables/columns.
--
-- Self-contained and re-runnable: legacy-dependent steps are guarded via
-- information_schema checks and NOT EXISTS guards.

-- ── 1. Track kind catalog ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `track_kinds` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `slug` VARCHAR(100) NOT NULL,
    `name_singular` VARCHAR(100) NOT NULL,
    `name_plural` VARCHAR(100) NOT NULL,
    `link_to_project` TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_tk_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `track_kind_fields` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `track_kind_id` INT NOT NULL,
    `field_key` VARCHAR(100) NOT NULL,
    `label` VARCHAR(100) NOT NULL,
    `field_type` ENUM('date','text','textarea','url','number','select','catalog') NOT NULL DEFAULT 'text',
    `options` TEXT DEFAULT NULL,
    `catalog_id` INT DEFAULT NULL,
    `sync_from` VARCHAR(40) DEFAULT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_tkf_kind_key` (`track_kind_id`,`field_key`),
    KEY `idx_tkf_catalog` (`catalog_id`),
    CONSTRAINT `fk_tkf_kind` FOREIGN KEY (`track_kind_id`) REFERENCES `track_kinds` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `entity_type_track_kinds` (
    `entity_type_id` INT NOT NULL,
    `track_kind_id` INT NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`entity_type_id`,`track_kind_id`),
    KEY `idx_ettk_kind` (`track_kind_id`),
    CONSTRAINT `fk_ettk_entity_type` FOREIGN KEY (`entity_type_id`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ettk_kind` FOREIGN KEY (`track_kind_id`) REFERENCES `track_kinds` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sponsor_kind_records` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `sponsor_id` INT NOT NULL,
    `track_kind_id` INT NOT NULL,
    `project_id` INT DEFAULT NULL,
    `data` LONGTEXT NOT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_skr_sponsor_kind` (`sponsor_id`,`track_kind_id`),
    KEY `idx_skr_project` (`project_id`),
    CONSTRAINT `fk_skr_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_skr_kind` FOREIGN KEY (`track_kind_id`) REFERENCES `track_kinds` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_skr_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 2. Generic catalogs (replaces order_types) ────────────────────
CREATE TABLE IF NOT EXISTS `catalogs` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_cat_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `catalog_options` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `catalog_id` INT NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_co_catalog` (`catalog_id`),
    CONSTRAINT `fk_co_catalog` FOREIGN KEY (`catalog_id`) REFERENCES `catalogs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `catalog_option_sponsor_types` (
    `catalog_option_id` INT NOT NULL,
    `sponsor_type` INT NOT NULL,
    PRIMARY KEY (`catalog_option_id`,`sponsor_type`),
    KEY `idx_cost_sponsor_type` (`sponsor_type`),
    CONSTRAINT `fk_cost_option` FOREIGN KEY (`catalog_option_id`) REFERENCES `catalog_options` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cost_sponsor_type` FOREIGN KEY (`sponsor_type`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the legacy "Order Types" catalog (options are copied from the
-- legacy order_types table below when it exists).
INSERT INTO `catalogs` (`name`, `slug`, `sort_order`, `is_active`)
SELECT 'Order Types', 'order-types', 1, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `catalogs` WHERE `slug` = 'order-types');

-- ── 3. Seed default track kinds ───────────────────────────────────
INSERT INTO `track_kinds` (`slug`, `name_singular`, `name_plural`, `link_to_project`, `sort_order`, `is_active`)
SELECT 'order', 'Order', 'Orders', 1, 1, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `track_kinds` WHERE `slug` = 'order');

INSERT INTO `track_kinds` (`slug`, `name_singular`, `name_plural`, `link_to_project`, `sort_order`, `is_active`)
SELECT 'article', 'Article', 'Articles', 1, 2, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `track_kinds` WHERE `slug` = 'article');

-- ── 4. Seed fields for the default kinds ──────────────────────────
-- order: date / reference (synced from project title) / type (catalog) / destination / article_url / content (synced from project notes)
INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'date', 'Order Date', 'date', NULL, NULL, 1 FROM `track_kinds` tk WHERE tk.`slug` = 'order'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'date');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'reference', 'Reference', 'text', NULL, 'project_title', 2 FROM `track_kinds` tk WHERE tk.`slug` = 'order'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'reference');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'order_type', 'Type', 'catalog', c.`id`, NULL, 3 FROM `track_kinds` tk
  JOIN `catalogs` c ON c.`slug` = 'order-types' WHERE tk.`slug` = 'order'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'order_type');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'destination', 'Destination URL', 'url', NULL, NULL, 4 FROM `track_kinds` tk WHERE tk.`slug` = 'order'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'destination');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'article_url', 'Article URL', 'url', NULL, NULL, 5 FROM `track_kinds` tk WHERE tk.`slug` = 'order'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'article_url');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'content', 'Details', 'textarea', NULL, 'project_notes', 6 FROM `track_kinds` tk WHERE tk.`slug` = 'order'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'content');

-- article: received / live_date (synced from project publish date) / title (synced from project title) / url
INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'received', 'Received', 'date', NULL, NULL, 1 FROM `track_kinds` tk WHERE tk.`slug` = 'article'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'received');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'live_date', 'Live Date', 'date', NULL, 'project_publish_date', 2 FROM `track_kinds` tk WHERE tk.`slug` = 'article'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'live_date');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'title', 'Title', 'text', NULL, 'project_title', 3 FROM `track_kinds` tk WHERE tk.`slug` = 'article'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'title');

INSERT INTO `track_kind_fields` (`track_kind_id`, `field_key`, `label`, `field_type`, `catalog_id`, `sync_from`, `sort_order`)
SELECT tk.`id`, 'url', 'URL', 'url', NULL, NULL, 4 FROM `track_kinds` tk WHERE tk.`slug` = 'article'
  AND NOT EXISTS (SELECT 1 FROM `track_kind_fields` f WHERE f.`track_kind_id` = tk.`id` AND f.`field_key` = 'url');

-- ── 5. Backfill entity_type_track_kinds from the legacy tracks enum ─
INSERT INTO `entity_type_track_kinds` (`entity_type_id`, `track_kind_id`, `sort_order`)
SELECT et.`id`, tk.`id`, 1 FROM `entity_types` et
  JOIN `track_kinds` tk ON tk.`slug` = 'order'
  WHERE et.`tracks` IN ('orders','both')
  AND NOT EXISTS (SELECT 1 FROM `entity_type_track_kinds` x WHERE x.`entity_type_id` = et.`id` AND x.`track_kind_id` = tk.`id`);

INSERT INTO `entity_type_track_kinds` (`entity_type_id`, `track_kind_id`, `sort_order`)
SELECT et.`id`, tk.`id`, 2 FROM `entity_types` et
  JOIN `track_kinds` tk ON tk.`slug` = 'article'
  WHERE et.`tracks` IN ('articles','both')
  AND NOT EXISTS (SELECT 1 FROM `entity_type_track_kinds` x WHERE x.`entity_type_id` = et.`id` AND x.`track_kind_id` = tk.`id`);

-- ── 6. Migrate legacy history rows (only if the legacy tables exist) ─
SET @legacy := (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('sponsor_orders','sponsor_articles'));

SET @sql := IF(@legacy > 0 AND (SELECT COUNT(*) FROM `sponsor_kind_records`) = 0,
  'INSERT INTO `sponsor_kind_records` (`sponsor_id`, `track_kind_id`, `project_id`, `data`)
   SELECT so.`sponsor_id`, tk.`id`, so.`project_id`,
     JSON_OBJECT(''date'', CAST(so.`order_date` AS CHAR), ''reference'', CAST(so.`order_reference` AS CHAR),
                 ''order_type'', CAST(so.`order_type_id` AS CHAR), ''destination'', CAST(so.`order_destination` AS CHAR),
                 ''article_url'', CAST(so.`order_article_url` AS CHAR), ''content'', CAST(so.`order_content` AS CHAR))
   FROM `sponsor_orders` so JOIN `track_kinds` tk ON tk.`slug` = ''order''',
  'SELECT 1');
PREPARE s1 FROM @sql; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @sql := IF(@legacy > 0 AND NOT EXISTS (
    SELECT 1 FROM `sponsor_kind_records` r JOIN `track_kinds` tk ON tk.`id` = r.`track_kind_id` WHERE tk.`slug` = 'article'),
  'INSERT INTO `sponsor_kind_records` (`sponsor_id`, `track_kind_id`, `project_id`, `data`)
   SELECT sa.`sponsor_id`, tk.`id`, sa.`project_id`,
     JSON_OBJECT(''received'', CAST(sa.`date_received` AS CHAR), ''live_date'', CAST(sa.`date_live` AS CHAR),
                 ''title'', CAST(sa.`article_title` AS CHAR), ''url'', CAST(sa.`article_url` AS CHAR))
   FROM `sponsor_articles` sa JOIN `track_kinds` tk ON tk.`slug` = ''article''',
  'SELECT 1');
PREPARE s2 FROM @sql; EXECUTE s2; DEALLOCATE PREPARE s2;

-- ── 7. Copy legacy order types into the generic catalog ───────────
SET @legacy_ot := (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'order_types');

SET @sql := IF(@legacy_ot > 0 AND (SELECT COUNT(*) FROM `catalog_options`) = 0,
  'INSERT INTO `catalog_options` (`catalog_id`, `name`, `slug`, `sort_order`, `is_active`)
   SELECT c.`id`, ot.`name`, ot.`slug`, ot.`sort_order`, ot.`is_active`
   FROM `order_types` ot JOIN `catalogs` c ON c.`slug` = ''order-types''
   WHERE NOT EXISTS (SELECT 1 FROM `catalog_options` x WHERE x.`catalog_id` = c.`id` AND x.`slug` = ot.`slug`)',
  'SELECT 1');
PREPARE s3 FROM @sql; EXECUTE s3; DEALLOCATE PREPARE s3;

SET @legacy_otst := (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'order_type_sponsor_types');

SET @sql := IF(@legacy_otst > 0 AND (SELECT COUNT(*) FROM `catalog_option_sponsor_types`) = 0,
  'INSERT INTO `catalog_option_sponsor_types` (`catalog_option_id`, `sponsor_type`)
   SELECT co.`id`, otst.`sponsor_type`
   FROM `order_type_sponsor_types` otst
   JOIN `order_types` ot ON ot.`id` = otst.`order_type_id`
   JOIN `catalogs` c ON c.`slug` = ''order-types''
   JOIN `catalog_options` co ON co.`catalog_id` = c.`id` AND co.`slug` = ot.`slug`',
  'SELECT 1');
PREPARE s4 FROM @sql; EXECUTE s4; DEALLOCATE PREPARE s4;

-- ── 8. Drop legacy tables and dead columns ─────────────────────────
DROP TABLE IF EXISTS `sponsor_orders`;
DROP TABLE IF EXISTS `sponsor_articles`;
DROP TABLE IF EXISTS `order_type_sponsor_types`;
DROP TABLE IF EXISTS `order_types`;
ALTER TABLE `sponsors` DROP COLUMN IF EXISTS `article_price`, DROP COLUMN IF EXISTS `link_price`;