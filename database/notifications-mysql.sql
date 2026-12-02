-- =====================================================================================
-- AtlanticCustomerQueries: mobile notification tables (MySQL 8.0+ / MariaDB 10.4+)
-- Production import file for phpMyAdmin (Hostinger hPanel → Databases → phpMyAdmin → Import).
--
-- * Select the application's EXISTING database first. This file only ADDS notify_* tables;
--   it does not change or drop any existing table or row.
-- * Same content as database/migrations/003_notifications.sql. It also records the migration
--   in schema_migrations, so a later "php bin/migrate.php" will not try to create the tables again.
--   If you can use SSH, run "php bin/migrate.php" instead of importing this file.
-- * Safe to import twice (CREATE TABLE IF NOT EXISTS, INSERT IGNORE).
-- * Take a backup first (php bin/backup.php or hPanel → Backups).
--
-- Data migration from the former notification-service-php (PostgreSQL): no table data needs to be
-- copied. Phones re-register automatically when the updated app starts, and the queue only holds
-- short-lived alerts. Organizations are re-created on Notifications → Organizations, or imported
-- with: php bin/notifications.php organizations:import /path/to/old/organizations.json
-- =====================================================================================

SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(100) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Mobile notifications (Atlantic Chat): Whatomate organizations, registered phones, alert queue.
-- MySQL/MariaDB port of the former notification-service-php PostgreSQL schema (ac_* tables).
-- Target: MariaDB 10.4+ / MySQL 8.0+, InnoDB, utf8mb4. Adds new notify_* tables only; no existing table is changed.
-- Queue timestamps are Unix seconds (BIGINT) because the sender, retry and receipt logic works in seconds.
-- Never stores push tokens or secrets in logs; secrets are stored encrypted (NOTIFY_ENCRYPTION_KEY in .env).

-- One row per Whatomate organization whose WhatsApp messages should alert phones.
-- Whatomate's webhook payload has no organization id, so each organization gets its own webhook URL and secret.
CREATE TABLE IF NOT EXISTS notify_organizations (
    id                             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name                           VARCHAR(60)  NOT NULL,
    whatomate_org_id               CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    webhook_id                     VARCHAR(64)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    webhook_secret_enc             TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    webhook_secret_prev_enc        TEXT CHARACTER SET ascii COLLATE ascii_bin NULL,
    webhook_secret_prev_expires_at BIGINT UNSIGNED NULL,
    api_key_enc                    TEXT CHARACTER SET ascii COLLATE ascii_bin NULL,
    api_key_last4                  CHAR(4) NULL,
    preview                        ENUM('allow','never') NOT NULL DEFAULT 'allow',
    mask_phone_numbers             ENUM('auto','yes','no') NOT NULL DEFAULT 'auto',
    whatsapp_accounts              JSON NULL,
    status                         ENUM('active','inactive') NOT NULL DEFAULT 'active',
    last_test_at                   BIGINT UNSIGNED NULL,
    last_event_at                  BIGINT UNSIGNED NULL,
    last_rejected_at               BIGINT UNSIGNED NULL,
    last_rejected_reason           VARCHAR(64) NULL,
    created_by                     INT UNSIGNED NULL,
    created_at                     DATETIME NOT NULL,
    updated_at                     DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notify_org_whatomate (whatomate_org_id),
    UNIQUE KEY uq_notify_org_webhook (webhook_id),
    CONSTRAINT fk_notify_org_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per app installation. The user comes from Whatomate (GET /api/me), never from the phone.
-- active_token makes a push token unique among ACTIVE rows only (MySQL has no partial indexes).
CREATE TABLE IF NOT EXISTS notify_devices (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    installation_id     VARCHAR(64)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    whatomate_user_id   CHAR(36)     CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    whatomate_user_name VARCHAR(190) NULL,
    whatomate_user_email VARCHAR(190) NULL,
    platform            VARCHAR(16)  NOT NULL,
    expo_push_token     VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expo_project_id     VARCHAR(64)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    app_environment     VARCHAR(32)  NOT NULL,
    app_version         VARCHAR(64)  NULL,
    device_label        VARCHAR(120) NULL,
    preview_enabled     TINYINT(1)   NOT NULL DEFAULT 1,
    device_secret_hash  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    active              TINYINT(1)   NOT NULL DEFAULT 1,
    active_token        VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin AS (IF(active = 1, expo_push_token, NULL)) STORED,
    deactivated_reason  VARCHAR(64)  NULL,
    created_at          BIGINT UNSIGNED NOT NULL,
    updated_at          BIGINT UNSIGNED NOT NULL,
    last_registered_at  BIGINT UNSIGNED NOT NULL,
    deactivated_at      BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notify_devices_installation (installation_id),
    UNIQUE KEY uq_notify_devices_active_token (active_token),
    KEY idx_notify_devices_user (whatomate_user_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verified incoming-message webhooks waiting to be turned into per-phone deliveries.
CREATE TABLE IF NOT EXISTS notify_events (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id        CHAR(36)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    org_ref          INT UNSIGNED NOT NULL,
    organization_id  CHAR(36)     CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    event_type       VARCHAR(64)  NOT NULL,
    dedupe_key       CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message_id       VARCHAR(64)  CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    contact_id       CHAR(36)     CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    whatsapp_account VARCHAR(100) NOT NULL,
    message_type     VARCHAR(32)  NULL,
    preview_json     TEXT NULL,
    occurred_at      BIGINT NULL,
    received_at      BIGINT UNSIGNED NOT NULL,
    state            VARCHAR(24)  NOT NULL,
    attempts         INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at  BIGINT UNSIGNED NOT NULL,
    lease_owner      VARCHAR(64)  NULL,
    lease_until      BIGINT UNSIGNED NULL,
    recipients       INT UNSIGNED NULL,
    last_error       VARCHAR(255) NULL,
    processed_at     BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notify_events_dedupe (dedupe_key),
    UNIQUE KEY uq_notify_events_public (public_id),
    KEY idx_notify_events_due (state, next_attempt_at),
    KEY idx_notify_events_received (received_at),
    CONSTRAINT fk_notify_events_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per (event, installation): queued, retry, accepted_expo, accepted_platform, failed, suppressed, unknown.
CREATE TABLE IF NOT EXISTS notify_deliveries (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id              BIGINT UNSIGNED NOT NULL,
    device_id             BIGINT UNSIGNED NOT NULL,
    whatomate_user_id     CHAR(36)     CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    state                 VARCHAR(24)  NOT NULL,
    attempts              INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at       BIGINT UNSIGNED NOT NULL,
    lease_owner           VARCHAR(64)  NULL,
    lease_until           BIGINT UNSIGNED NULL,
    expo_ticket_id        VARCHAR(64)  NULL,
    error_code            VARCHAR(64)  NULL,
    error_detail          VARCHAR(255) NULL,
    created_at            BIGINT UNSIGNED NOT NULL,
    updated_at            BIGINT UNSIGNED NOT NULL,
    sent_at               BIGINT UNSIGNED NULL,
    receipt_next_check_at BIGINT UNSIGNED NULL,
    receipt_checked_at    BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notify_deliveries_event_device (event_id, device_id),
    KEY idx_notify_deliveries_due (state, next_attempt_at),
    KEY idx_notify_deliveries_receipt (state, receipt_next_check_at),
    KEY idx_notify_deliveries_device (device_id),
    KEY idx_notify_deliveries_updated (updated_at),
    CONSTRAINT fk_notify_deliveries_event  FOREIGN KEY (event_id)  REFERENCES notify_events (id)  ON DELETE CASCADE,
    CONSTRAINT fk_notify_deliveries_device FOREIGN KEY (device_id) REFERENCES notify_devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Account-level push problems (bad FCM credentials, wrong Expo access token), shown on the Notifications pages.
CREATE TABLE IF NOT EXISTS notify_provider_issues (
    code          VARCHAR(64)  NOT NULL,
    scope         VARCHAR(64)  NOT NULL,
    detail        VARCHAR(255) NULL,
    first_seen_at BIGINT UNSIGNED NOT NULL,
    last_seen_at  BIGINT UNSIGNED NOT NULL,
    occurrences   INT UNSIGNED NOT NULL DEFAULT 1,
    resolved_at   BIGINT UNSIGNED NULL,
    PRIMARY KEY (code, scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Short-lived copy of Whatomate members/roles so a burst of messages does not query Whatomate for each one.
-- Failures are never cached. Contains user ids and permission names only.
CREATE TABLE IF NOT EXISTS notify_directory_cache (
    cache_key  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload    MEDIUMTEXT NOT NULL,
    expires_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (cache_key),
    KEY idx_notify_cache_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Small key/value state: last cron run, last prune.
CREATE TABLE IF NOT EXISTS notify_runtime (
    name       VARCHAR(64)  NOT NULL,
    value      VARCHAR(255) NOT NULL,
    updated_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (version, applied_at) VALUES ('003_notifications', UTC_TIMESTAMP());
