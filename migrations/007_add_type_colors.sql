-- Migration 007: Configurable project type colours
-- Project types gain a colour used to tint the type pill in the table
-- view and on kanban cards. Starts NULL — admin picks via the Types tab.

ALTER TABLE `project_types`
    ADD COLUMN IF NOT EXISTS `color` VARCHAR(7) DEFAULT NULL AFTER `is_active`;
