-- TheraPano Connect (Masterplan Phase 4) – zentrale Tabellen, additiv/idempotent.
-- Identisch mit App\Services\ConnectService::schemaSql() (die Praxis-App legt sie bei Bedarf ebenfalls an).

CREATE TABLE IF NOT EXISTS `connect_invites` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT UNSIGNED NOT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL,
    `used_by_tenant` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_connect_invite_code` (`code_hash`),
    KEY `idx_connect_invite_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `connect_links` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_low` INT UNSIGNED NOT NULL,
    `tenant_high` INT UNSIGNED NOT NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT 'active',
    `created_by_tenant` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ended_at` DATETIME NULL,
    `ended_by_tenant` INT UNSIGNED NULL,
    UNIQUE KEY `uq_connect_link_pair` (`tenant_low`, `tenant_high`),
    KEY `idx_connect_link_high` (`tenant_high`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `connect_cases` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `uuid` CHAR(32) NOT NULL,
    `link_id` INT UNSIGNED NOT NULL,
    `origin_tenant` INT UNSIGNED NOT NULL,
    `partner_tenant` INT UNSIGNED NOT NULL,
    `origin_patient_id` INT UNSIGNED NULL,
    `animal_name` VARCHAR(190) NOT NULL,
    `animal_species` VARCHAR(100) NULL,
    `owner_name` VARCHAR(190) NULL,
    `owner_email` VARCHAR(190) NULL,
    `purpose` VARCHAR(500) NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'awaiting_consent',
    `created_by_user` VARCHAR(190) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_at` DATETIME NULL,
    UNIQUE KEY `uq_connect_case_uuid` (`uuid`),
    KEY `idx_connect_case_origin` (`origin_tenant`),
    KEY `idx_connect_case_partner` (`partner_tenant`),
    KEY `idx_connect_case_link` (`link_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `connect_consents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `case_id` INT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
    `consent_version` VARCHAR(40) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `granted_at` DATETIME NULL,
    `revoked_at` DATETIME NULL,
    `ip_hash` CHAR(64) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_connect_consent_token` (`token_hash`),
    KEY `idx_connect_consent_case` (`case_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `connect_documents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `case_id` INT UNSIGNED NOT NULL,
    `from_tenant` INT UNSIGNED NOT NULL,
    `title` VARCHAR(190) NOT NULL,
    `filename` VARCHAR(190) NOT NULL,
    `mime` VARCHAR(100) NOT NULL,
    `size` INT UNSIGNED NOT NULL,
    `sha256` CHAR(64) NOT NULL,
    `storage_key` CHAR(40) NOT NULL,
    `created_by_user` VARCHAR(190) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `seen_by_partner_at` DATETIME NULL,
    UNIQUE KEY `uq_connect_doc_key` (`storage_key`),
    KEY `idx_connect_doc_case` (`case_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `connect_audit` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tenant_id` INT UNSIGNED NULL,
    `link_id` INT UNSIGNED NULL,
    `case_id` INT UNSIGNED NULL,
    `actor` VARCHAR(190) NOT NULL,
    `action` VARCHAR(60) NOT NULL,
    `detail` VARCHAR(500) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_connect_audit_case` (`case_id`),
    KEY `idx_connect_audit_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

