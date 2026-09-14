-- Migration 004: Link sponsor order/article history to projects
-- Sponsor (type 0) projects populate Order History; Contributor (type 1)
-- populate Articles Tracking.
-- All statements are idempotent so the migration is safe to re-run after a
-- partial manual apply or if a previous run failed partway.

ALTER TABLE `sponsor_orders`
    ADD COLUMN IF NOT EXISTS `project_id` INT DEFAULT NULL,
    ADD UNIQUE KEY IF NOT EXISTS `uq_so_project` (`project_id`);

ALTER TABLE `sponsor_orders`
    DROP FOREIGN KEY IF EXISTS `fk_so_project`;
ALTER TABLE `sponsor_orders`
    ADD CONSTRAINT `fk_so_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE;

ALTER TABLE `sponsor_articles`
    ADD COLUMN IF NOT EXISTS `project_id` INT DEFAULT NULL,
    ADD UNIQUE KEY IF NOT EXISTS `uq_sa_project` (`project_id`);

ALTER TABLE `sponsor_articles`
    DROP FOREIGN KEY IF EXISTS `fk_sa_project`;
ALTER TABLE `sponsor_articles`
    ADD CONSTRAINT `fk_sa_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE;

ALTER TABLE `sponsor_articles`
    DROP COLUMN IF EXISTS `article_status`;

INSERT INTO `sponsor_orders` (`sponsor_id`, `project_id`, `order_date`, `order_reference`, `order_content`)
SELECT s.id, p.id, DATE(p.created_at), p.title, p.notes
FROM `projects` p
JOIN `sponsors` s ON s.id = p.sponsor_id
WHERE s.type = 0
  AND NOT EXISTS (SELECT 1 FROM `sponsor_orders` so WHERE so.project_id = p.id);

INSERT INTO `sponsor_articles` (`sponsor_id`, `project_id`, `date_received`, `article_title`, `date_live`)
SELECT s.id, p.id, DATE(p.created_at), p.title, p.planned_publish_date
FROM `projects` p
JOIN `sponsors` s ON s.id = p.sponsor_id
WHERE s.type = 1
  AND NOT EXISTS (SELECT 1 FROM `sponsor_articles` sa WHERE sa.project_id = p.id);
