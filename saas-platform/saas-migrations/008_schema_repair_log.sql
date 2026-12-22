-- Masterplan Phase 2: Protokoll aller Migrationen/Reparaturen je Mandant (ohne Patientendaten). Additiv.
CREATE TABLE IF NOT EXISTS schema_repair_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tenant_prefix VARCHAR(64) NOT NULL,
        source VARCHAR(20) NOT NULL,
        action VARCHAR(30) NOT NULL,
        status VARCHAR(20) NOT NULL,
        error_code INT NULL,
        fixed_count INT NOT NULL DEFAULT 0,
        version_from INT NULL,
        version_to INT NULL,
        message VARCHAR(500) NULL,
        actor VARCHAR(190) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_srl_prefix (tenant_prefix, id),
        KEY idx_srl_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
