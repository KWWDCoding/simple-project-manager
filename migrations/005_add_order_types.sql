-- Migration 005: Configurable order types for sponsor orders
-- Orders can be tagged with a type (Article / Link / Other, plus any custom types).
-- Super admins AND admins can add / edit / delete order types.
-- Each order type can be restricted to one or more sponsor types
-- (0 = Sponsor, 1 = Contributor). An empty mapping means the order type
-- applies to all sponsor types.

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

-- Each order can now be tagged with an order type.
-- (No FK here so this migration is safe to run on databases that were
-- already created with the column in place. Deletes are handled by the API.)
ALTER TABLE `sponsor_orders`
    ADD COLUMN IF NOT EXISTS `order_type_id` INT DEFAULT NULL AFTER `order_article_url`;

-- Seed the default order types (guarded for safe re-run)
INSERT INTO `order_types` (`name`, `slug`, `sort_order`, `is_active`)
SELECT `name`, `slug`, `sort_order`, `is_active`
FROM (
    SELECT 'Article' AS `name`, 'article' AS `slug`, 1 AS `sort_order`, 1 AS `is_active`
    UNION ALL SELECT 'Link', 'link', 2, 1
    UNION ALL SELECT 'Other', 'other', 3, 1
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `order_types`);

-- Default: order types apply to Sponsor (type 0). Admins can change this later.
INSERT INTO `order_type_sponsor_types` (`order_type_id`, `sponsor_type`)
SELECT ot.`id`, 0 FROM `order_types` ot
WHERE ot.`slug` IN ('article', 'link', 'other')
  AND NOT EXISTS (
      SELECT 1 FROM `order_type_sponsor_types` m
      WHERE m.`order_type_id` = ot.`id`
  );
