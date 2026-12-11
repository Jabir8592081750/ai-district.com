-- Phase 3: Email Intelligence.
-- AI provider gateway, per-email analysis, suggested replies, daily inbox reports.
-- API keys are stored encrypted (AES-256-GCM with the app key); they are never shown again.

CREATE TABLE IF NOT EXISTS ai_providers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(20) NOT NULL,
  label VARCHAR(60) NOT NULL,
  api_key_enc TEXT NULL,
  key_hint CHAR(4) NULL,
  model VARCHAR(100) NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  priority TINYINT UNSIGNED NOT NULL DEFAULT 10,
  last_ok_at DATETIME NULL,
  last_error VARCHAR(500) NULL,
  last_error_at DATETIME NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_ai_provider (provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(20) NOT NULL,
  model VARCHAR(100) NOT NULL,
  purpose VARCHAR(40) NOT NULL,
  input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  cost_usd DECIMAL(10,5) NULL,
  ok TINYINT(1) NOT NULL,
  error VARCHAR(500) NULL,
  duration_ms INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_ai_usage_created (created_at),
  KEY idx_ai_usage_provider (provider, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_analyses (
  email_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  category ENUM('Action Required','Information Only','Waiting for Someone Else','Follow-up Required','Meeting/Schedule Update','Unclear - Needs Review') NOT NULL,
  priority ENUM('Low','Normal','High','Urgent') NOT NULL DEFAULT 'Normal',
  client VARCHAR(200) NULL,
  summary TEXT NOT NULL,
  important_info TEXT NULL,
  required_action TEXT NULL,
  deadlines JSON NULL,
  commitments JSON NULL,
  needs_reply TINYINT(1) NOT NULL DEFAULT 0,
  reply_reason VARCHAR(500) NULL,
  follow_up_required TINYINT(1) NOT NULL DEFAULT 0,
  meeting_change VARCHAR(500) NULL,
  is_important TINYINT(1) NOT NULL DEFAULT 0,
  recommended_next_step VARCHAR(500) NULL,
  confidence ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
  provider VARCHAR(20) NOT NULL,
  model VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_analysis_category (category),
  CONSTRAINT fk_analysis_email FOREIGN KEY (email_id) REFERENCES emails(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_replies (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email_id BIGINT UNSIGNED NOT NULL,
  version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  status ENUM('Ready for Review','Approved','Rejected','Saving to Outlook','Saved to Outlook Drafts','Draft Creation Failed','Superseded') NOT NULL DEFAULT 'Ready for Review',
  reply_mode ENUM('reply','reply_all') NOT NULL DEFAULT 'reply',
  to_recipients TEXT NULL,
  cc_recipients TEXT NULL,
  body MEDIUMTEXT NOT NULL,
  understanding TEXT NULL,
  instructions VARCHAR(1000) NULL,
  edited_by INT UNSIGNED NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  rejected_by INT UNSIGNED NULL,
  rejected_at DATETIME NULL,
  command_id BIGINT UNSIGNED NULL,
  outlook_draft_verified_at DATETIME NULL,
  failure_reason VARCHAR(500) NULL,
  provider VARCHAR(20) NULL,
  model VARCHAR(100) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_reply_status (status),
  KEY idx_reply_email (email_id),
  CONSTRAINT fk_reply_email FOREIGN KEY (email_id) REFERENCES emails(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS daily_reports (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  report_date DATE NOT NULL,
  status ENUM('complete','incomplete') NOT NULL,
  totals JSON NOT NULL,
  items JSON NOT NULL,
  failures JSON NOT NULL,
  summary_text TEXT NULL,
  generated_at DATETIME NOT NULL,
  generated_by INT UNSIGNED NULL,
  UNIQUE KEY uq_report_date (report_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE worker_commands MODIFY type ENUM('connect','disconnect','sync_inbox','check_session','save_draft') NOT NULL;

ALTER TABLE emails ADD COLUMN ai_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0;

INSERT IGNORE INTO settings (setting_key, setting_value, updated_at) VALUES
('ai_analysis_enabled', '1', UTC_TIMESTAMP()),
('ai_analysis_lookback_days', '3', UTC_TIMESTAMP());
