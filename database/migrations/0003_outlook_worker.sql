-- Phase 2: Outlook Web integration through an approved browser worker.
-- The worker never gets database credentials; it talks to the app's HTTPS API
-- with a pairing token whose hash is stored here.

CREATE TABLE IF NOT EXISTS workers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  token_hint CHAR(4) NOT NULL,                 -- last 4 chars, for display only
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  last_seen_at DATETIME NULL,
  last_ip VARCHAR(45) NULL,
  version VARCHAR(40) NULL,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_worker_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Commands the app asks the worker to perform. Idempotent by (type, dedupe_key).
CREATE TABLE IF NOT EXISTS worker_commands (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  type ENUM('connect','disconnect','sync_inbox','check_session') NOT NULL,
  payload JSON NULL,
  dedupe_key VARCHAR(120) NULL,
  status ENUM('queued','claimed','succeeded','failed','cancelled') NOT NULL DEFAULT 'queued',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  result_message TEXT NULL,
  requested_by INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  claimed_at DATETIME NULL,
  finished_at DATETIME NULL,
  KEY idx_cmd_status (status, created_at),
  KEY idx_cmd_dedupe (type, dedupe_key, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per synchronisation attempt, so totals are never guessed.
CREATE TABLE IF NOT EXISTS email_sync_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  command_id BIGINT UNSIGNED NULL,
  status ENUM('running','success','partial','failed') NOT NULL,
  folder VARCHAR(100) NOT NULL DEFAULT 'Inbox',
  seen_count INT UNSIGNED NOT NULL DEFAULT 0,
  new_count INT UNSIGNED NOT NULL DEFAULT 0,
  updated_count INT UNSIGNED NOT NULL DEFAULT 0,
  skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
  error_message TEXT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  KEY idx_sync_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Root-Inbox emails as read from Outlook Web. External id is what Outlook Web exposes
-- for the item (conversation/item id from the page), hashed with folder for stability.
CREATE TABLE IF NOT EXISTS emails (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  external_key CHAR(64) NOT NULL,
  outlook_item_id VARCHAR(255) NULL,
  conversation_id VARCHAR(255) NULL,
  folder VARCHAR(100) NOT NULL DEFAULT 'Inbox',
  sender_name VARCHAR(200) NULL,
  sender_email VARCHAR(255) NULL,
  recipients TEXT NULL,
  subject VARCHAR(500) NULL,
  preview TEXT NULL,
  body_text MEDIUMTEXT NULL,
  received_at DATETIME NULL,
  is_unread TINYINT(1) NOT NULL DEFAULT 0,
  is_flagged TINYINT(1) NOT NULL DEFAULT 0,
  has_attachments TINYINT(1) NOT NULL DEFAULT 0,
  categories VARCHAR(500) NULL,
  has_working_category TINYINT(1) NOT NULL DEFAULT 0,
  working_detected_at DATETIME NULL,
  working_removed_at DATETIME NULL,
  is_important TINYINT(1) NOT NULL DEFAULT 0,
  analysed_at DATETIME NULL,
  workflow_status ENUM('New','Analysing','Action Required','Draft Generated','Ready for Review','Approved',
    'Saving to Outlook','Saved to Outlook Drafts','Draft Creation Failed','No Reply Required','Unattended',
    'Paused','Completed') NOT NULL DEFAULT 'New',
  failure_reason VARCHAR(500) NULL,
  first_seen_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL,
  UNIQUE KEY uq_email_external (external_key),
  KEY idx_email_received (received_at),
  KEY idx_email_working (has_working_category),
  KEY idx_email_status (workflow_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email_id BIGINT UNSIGNED NOT NULL,
  event VARCHAR(60) NOT NULL,
  details JSON NULL,
  created_at DATETIME NOT NULL,
  KEY idx_email_events (email_id, created_at),
  CONSTRAINT fk_email_events_email FOREIGN KEY (email_id) REFERENCES emails(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (setting_key, setting_value, updated_at) VALUES
('outlook_sync_interval_minutes', '10', UTC_TIMESTAMP()),
('outlook_url', 'https://outlook.office.com', UTC_TIMESTAMP());
