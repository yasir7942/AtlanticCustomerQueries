
-- =====================================================================================
-- 004_mobile_unread: per-phone unread tracking (adds one new table; safe to import twice)
-- =====================================================================================
CREATE TABLE IF NOT EXISTS notify_mobile_reads (
    installation_id   VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    organization_id   CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    contact_id        CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    read_through_id   BIGINT UNSIGNED NOT NULL,
    read_through_at   BIGINT NOT NULL DEFAULT 0,
    updated_at        BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (installation_id, organization_id, contact_id),
    KEY idx_notify_mobile_reads_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO notify_mobile_reads (installation_id, organization_id, contact_id, read_through_id, read_through_at, updated_at)
SELECT d.installation_id, '', '', (SELECT COALESCE(MAX(e.id), 0) FROM notify_events e), 0, UNIX_TIMESTAMP() FROM notify_devices d;
INSERT IGNORE INTO schema_migrations (version, applied_at) VALUES ('004_mobile_unread', UTC_TIMESTAMP());
