-- Per-phone unread tracking for the Atlantic Chat app. Independent of Whatomate's (web) read state.
-- Adds one new table; no existing table is changed.
-- contact_id = '' and organization_id = '' -> "mark all chats as read" baseline for the installation
-- contact_id = <id>                        -> chat opened on the phone
-- A message (notify_events row) is read on the phone when its id <= read_through_id, or when its
-- Whatomate timestamp <= read_through_at (covers a webhook that arrives after the chat was opened).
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

-- Phones registered before this update start with nothing unread (instead of every message since they registered).
INSERT IGNORE INTO notify_mobile_reads (installation_id, organization_id, contact_id, read_through_id, read_through_at, updated_at)
SELECT d.installation_id, '', '', (SELECT COALESCE(MAX(e.id), 0) FROM notify_events e), 0, UNIX_TIMESTAMP() FROM notify_devices d;
