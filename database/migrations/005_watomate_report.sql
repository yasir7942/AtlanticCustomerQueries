-- Watomate Report: WhatsApp campaign and customer engagement analytics.
-- Adds new wr_* tables only; no existing table is changed. Rows belong to a Whatomate organization
-- configured on Mobile App Notification → Organizations (notify_organizations), whose encrypted
-- API key and webhook are reused. All times are UTC DATETIME, like the inquiry tables.
-- Data comes from the Whatomate API (campaigns, recipients, contacts, message history) and from the
-- existing per-organization webhook (message.incoming / message.outgoing / message.sent).

-- Report settings and sync state, one row per organization (created on first use).
CREATE TABLE wr_org_state (
    org_ref               INT UNSIGNED NOT NULL,
    enabled               TINYINT(1)   NOT NULL DEFAULT 1,
    attribution_hours     SMALLINT UNSIGNED NOT NULL DEFAULT 72,
    conversation_hours    SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    backfill_days         SMALLINT UNSIGNED NOT NULL DEFAULT 90,
    store_text            TINYINT(1)   NOT NULL DEFAULT 1,
    text_retention_days   SMALLINT UNSIGNED NOT NULL DEFAULT 365,
    sync_started_at       DATETIME NULL,
    sync_finished_at      DATETIME NULL,
    last_ok_at            DATETIME NULL,
    last_error            VARCHAR(500) NULL,
    last_error_at         DATETIME NULL,
    campaigns_synced_at   DATETIME NULL,
    contacts_watermark    DATETIME NULL,
    contacts_backfilled   TINYINT(1)   NOT NULL DEFAULT 0,
    contacts_resume_page  INT UNSIGNED NOT NULL DEFAULT 0,
    last_webhook_at       DATETIME NULL,
    last_webhook_event    VARCHAR(64) NULL,
    last_webhook_error    VARCHAR(255) NULL,
    last_webhook_error_at DATETIME NULL,
    webhook_check_json    TEXT NULL,
    webhook_check_at      DATETIME NULL,
    last_prune_at         DATETIME NULL,
    updated_at            DATETIME NOT NULL,
    PRIMARY KEY (org_ref),
    CONSTRAINT fk_wr_state_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Recent sync runs (kept short) for troubleshooting.
CREATE TABLE wr_sync_log (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    org_ref     INT UNSIGNED NOT NULL,
    trigger_by  VARCHAR(16) NOT NULL,
    started_at  DATETIME NOT NULL,
    finished_at DATETIME NULL,
    ok          TINYINT(1) NOT NULL DEFAULT 0,
    api_calls   INT UNSIGNED NOT NULL DEFAULT 0,
    detail_json TEXT NULL,
    error       VARCHAR(500) NULL,
    PRIMARY KEY (id),
    KEY idx_wr_sync_log_org (org_ref, started_at),
    CONSTRAINT fk_wr_sync_log_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Whatomate campaigns (GET /api/campaigns). Counters are Whatomate's own.
CREATE TABLE wr_campaigns (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    org_ref              INT UNSIGNED NOT NULL,
    campaign_id          CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    name                 VARCHAR(255) NOT NULL,
    whatsapp_account     VARCHAR(100) NOT NULL DEFAULT '',
    template_id          CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    template_name        VARCHAR(255) NOT NULL DEFAULT '',
    status               VARCHAR(20) NOT NULL DEFAULT '',
    total_recipients     INT UNSIGNED NOT NULL DEFAULT 0,
    sent_count           INT UNSIGNED NOT NULL DEFAULT 0,
    delivered_count      INT UNSIGNED NOT NULL DEFAULT 0,
    read_count           INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count         INT UNSIGNED NOT NULL DEFAULT 0,
    scheduled_at         DATETIME NULL,
    started_at           DATETIME NULL,
    completed_at         DATETIME NULL,
    wa_created_at        DATETIME NULL,
    wa_updated_at        DATETIME NULL,
    campaign_date        DATETIME NOT NULL,
    recipients_synced_at DATETIME NULL,
    recipients_signature VARCHAR(120) NULL,
    removed_in_whatomate TINYINT(1) NOT NULL DEFAULT 0,
    synced_at            DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wr_campaigns (org_ref, campaign_id),
    KEY idx_wr_campaigns_date (org_ref, campaign_date),
    KEY idx_wr_campaigns_template (org_ref, template_name),
    CONSTRAINT fk_wr_campaigns_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Campaign recipients (GET /api/campaigns/{id}/recipients) with the replies attributed to each send.
-- reply_source: reply_to = the customer quoted/answered the campaign message itself;
-- after_send = first message from the customer after the send, within the attribution window;
-- existing_conversation = the customer was already chatting shortly before the send (not counted
-- as a campaign response).
CREATE TABLE wr_recipients (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    org_ref            INT UNSIGNED NOT NULL,
    campaign_ref       INT UNSIGNED NOT NULL,
    recipient_id       CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    phone              VARCHAR(50) NOT NULL DEFAULT '',
    phone_key          VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    name               VARCHAR(255) NOT NULL DEFAULT '',
    status             VARCHAR(20) NOT NULL DEFAULT '',
    message_id         CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    error_message      VARCHAR(500) NULL,
    sent_at            DATETIME NULL,
    delivered_at       DATETIME NULL,
    read_at            DATETIME NULL,
    contact_id         CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    next_sent_at       DATETIME NULL,
    reply_count        INT UNSIGNED NOT NULL DEFAULT 0,
    first_reply_at     DATETIME NULL,
    last_reply_at      DATETIME NULL,
    response_seconds   INT UNSIGNED NULL,
    reply_source       VARCHAR(24) NULL,
    ongoing            TINYINT(1) NOT NULL DEFAULT 0,
    attributed_at      DATETIME NULL,
    synced_at          DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wr_recipients (org_ref, recipient_id),
    KEY idx_wr_recipients_campaign (campaign_ref, status),
    KEY idx_wr_recipients_contact (org_ref, contact_id, sent_at),
    KEY idx_wr_recipients_phone (org_ref, phone_key),
    KEY idx_wr_recipients_message (org_ref, message_id),
    KEY idx_wr_recipients_sent (org_ref, sent_at),
    CONSTRAINT fk_wr_recipients_campaign FOREIGN KEY (campaign_ref) REFERENCES wr_campaigns (id) ON DELETE CASCADE,
    CONSTRAINT fk_wr_recipients_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Whatomate contacts (GET /api/contacts), synced incrementally by last message time.
CREATE TABLE wr_contacts (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    org_ref             INT UNSIGNED NOT NULL,
    contact_id          CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    phone               VARCHAR(50) NOT NULL DEFAULT '',
    phone_key           VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    name                VARCHAR(255) NOT NULL DEFAULT '',
    whatsapp_account    VARCHAR(100) NOT NULL DEFAULT '',
    last_message_at     DATETIME NULL,
    last_inbound_at     DATETIME NULL,
    messages_synced_at  DATETIME NULL,
    messages_through_at DATETIME NULL,
    created_at          DATETIME NOT NULL,
    updated_at          DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wr_contacts (org_ref, contact_id),
    KEY idx_wr_contacts_phone (org_ref, phone_key),
    KEY idx_wr_contacts_last (org_ref, last_message_at),
    CONSTRAINT fk_wr_contacts_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WhatsApp messages (Whatomate message history API + webhooks), one row per Whatomate message id.
CREATE TABLE wr_messages (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    org_ref             INT UNSIGNED NOT NULL,
    message_id          CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    contact_id          CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    whatsapp_account    VARCHAR(100) NOT NULL DEFAULT '',
    direction           VARCHAR(10) NOT NULL,
    message_type        VARCHAR(32) NOT NULL DEFAULT '',
    content             TEXT NULL,
    status              VARCHAR(20) NOT NULL DEFAULT '',
    reply_to_message_id CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    created_at          DATETIME NOT NULL,
    source              VARCHAR(10) NOT NULL,
    synced_at           DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wr_messages (org_ref, message_id),
    KEY idx_wr_messages_contact (org_ref, contact_id, created_at),
    KEY idx_wr_messages_time (org_ref, direction, created_at),
    KEY idx_wr_messages_reply_to (org_ref, reply_to_message_id),
    CONSTRAINT fk_wr_messages_org FOREIGN KEY (org_ref) REFERENCES notify_organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
