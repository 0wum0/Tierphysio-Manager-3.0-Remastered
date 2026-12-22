-- ────────────────────────────────────────────────────────────────
-- Migration 007: Zentrale Praxisart (Masterplan Phase 2)
-- Additiv + idempotent. Der Wert wird beim ersten Zugriff aus den
-- Mandanten-Einstellungen übernommen (PracticeTypeService::backfillAll).
-- ────────────────────────────────────────────────────────────────
ALTER TABLE `tenants` ADD COLUMN `practice_type` VARCHAR(30) NULL DEFAULT NULL;
ALTER TABLE `tenants` ADD INDEX `idx_tenants_practice_type` (`practice_type`);
CREATE TABLE IF NOT EXISTS `practice_type_changes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT UNSIGNED NOT NULL,
    `old_type` VARCHAR(30) NULL,
    `new_type` VARCHAR(30) NOT NULL,
    `source` VARCHAR(20) NOT NULL DEFAULT 'admin',
    `actor` VARCHAR(190) NULL,
    `reason` VARCHAR(500) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_ptc_tenant` (`tenant_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
