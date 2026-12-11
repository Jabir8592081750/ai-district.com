-- Diagnostics command: the helper reports the HTML of the first Inbox rows so Outlook selectors can be fixed.
ALTER TABLE worker_commands MODIFY type ENUM('connect','disconnect','sync_inbox','check_session','save_draft','inspect') NOT NULL;
