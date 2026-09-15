-- 011: Archive completed projects.
-- Adds an archived_at timestamp to projects (NULL = active). Archived
-- projects keep their status (usually the type's final status) but are
-- excluded from the status flow until restored. Re-runnable: guarded by
-- information_schema so it is a no-op once applied.
--
-- Note: this migration only alters the schema. The API enforces the
-- archive/restore behaviour (api/projects.php).

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'archived_at');

SET @sql := IF(@has_col = 0,
  'ALTER TABLE `projects` ADD COLUMN `archived_at` DATETIME DEFAULT NULL AFTER `sort_position`, ADD KEY `idx_projects_archived` (`archived_at`)',
  'SELECT 1');

PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;