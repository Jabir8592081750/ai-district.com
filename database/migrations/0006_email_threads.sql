-- Full conversation for Working emails, read from Outlook's reading pane by the helper.
ALTER TABLE emails ADD COLUMN thread_json MEDIUMTEXT NULL;
ALTER TABLE emails ADD COLUMN thread_read_at DATETIME NULL;
ALTER TABLE worker_commands MODIFY type ENUM('connect','disconnect','sync_inbox','check_session','save_draft','inspect','read_thread') NOT NULL;
