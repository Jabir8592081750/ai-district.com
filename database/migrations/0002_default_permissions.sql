-- Default module permissions for standard users. Admins bypass these checks.
-- Standard users can view operational modules but not admin areas.
INSERT IGNORE INTO role_permissions (role, module, can_view, can_manage) VALUES
('user','dashboard',1,0),
('user','sheikha',1,1),
('user','projects',1,1),
('user','skills',1,1),
('user','work_emails',1,1),
('user','review_replies',1,1),
('user','unattended',1,1),
('user','calendar',1,1),
('user','tasks',1,1),
('user','meetings',1,1),
('user','meeting_history',1,0),
('user','clients',1,0),
('user','company_profile',1,0),
('user','renewals',1,0),
('user','document_studio',1,1),
('user','image_generation',1,1),
('user','reports',1,0),
('user','notifications',1,1),
('user','workflow_history',1,0),
('user','settings',1,0),
('user','user_management',0,0);

INSERT IGNORE INTO settings (setting_key, setting_value, updated_at) VALUES
('timezone', 'Asia/Dubai', UTC_TIMESTAMP()),
('daily_inbox_report_time', '19:30', UTC_TIMESTAMP()),
('inbox_excluded_folders', '["3CX","RMM"]', UTC_TIMESTAMP()),
('inbox_scope', 'root_only', UTC_TIMESTAMP()),
('working_category_name', 'Working', UTC_TIMESTAMP()),
('renewal_reminder_days', '[60,30,15,7]', UTC_TIMESTAMP());
