-- Migration 001: Add upgrade_log table
-- Tracks upgrade history for audit purposes
-- Safe to run multiple times (idempotent)

CREATE TABLE IF NOT EXISTS `upgrade_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `version_from` VARCHAR(20) NOT NULL,
    `version_to` VARCHAR(20) NOT NULL,
    `upgraded_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `backup_path` VARCHAR(500) DEFAULT NULL,
    `migrations_run` INT DEFAULT 0,
    `notes` TEXT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
