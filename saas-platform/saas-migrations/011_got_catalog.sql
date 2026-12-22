-- TheraPano: GOT-Katalog (Masterplan Phase 5). Additiv, idempotent. Inhalte kommen ausschließlich per Import aus der amtlichen Quelle.

CREATE TABLE IF NOT EXISTS `got_versions` (
    `id`              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title`           VARCHAR(190) NOT NULL,
    `source_url`      VARCHAR(255) NOT NULL,
    `source_sha256`   CHAR(64)     NOT NULL,
    `source_builddate` VARCHAR(20) NULL,
    `ausfertigung`    DATE         NULL,
    `stand`           VARCHAR(255) NULL,
    `fundstelle`      VARCHAR(120) NULL,
    `item_count`      INT UNSIGNED NOT NULL DEFAULT 0,
    `amount_sum`      DECIMAL(12,2) NOT NULL DEFAULT 0,
    `status`          ENUM('draft','active','retired') NOT NULL DEFAULT 'draft',
    `report`          MEDIUMTEXT   NULL,
    `imported_by`     VARCHAR(190) NULL,
    `imported_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `activated_by`    VARCHAR(190) NULL,
    `activated_at`    DATETIME     NULL,
    UNIQUE KEY `uq_got_sha` (`source_sha256`),
    KEY `idx_got_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `got_items` (
    `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `version_id`  INT UNSIGNED NOT NULL,
    `number`      INT UNSIGNED NOT NULL,
    `part`        VARCHAR(20)  NOT NULL DEFAULT '',
    `section`     VARCHAR(255) NOT NULL DEFAULT '',
    `description` TEXT         NOT NULL,
    `base_amount` DECIMAL(10,2) NOT NULL,
    UNIQUE KEY `uq_got_item` (`version_id`, `number`),
    KEY `idx_got_item_version` (`version_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `got_notes` (
    `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `version_id`   INT UNSIGNED NOT NULL,
    `after_number` INT UNSIGNED NOT NULL DEFAULT 0,
    `section`      VARCHAR(255) NOT NULL DEFAULT '',
    `text`         TEXT         NOT NULL,
    KEY `idx_got_note_version` (`version_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

