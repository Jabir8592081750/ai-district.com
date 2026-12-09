# Implementation phases

| Phase | Scope | Status |
|---|---|---|
| 1 | Foundation: hosting inspection, isolated DB, env config, auth, RBAC, migrations, branding, navigation, dashboard | Code done and tested locally; Hostinger deployment pending |
| 2 | Outlook Web connection via approved browser worker, session health, root Inbox monitoring, folder exclusions, Working category | Needs worker approval |
| 3 | Email analysis, 7:30 PM Dubai daily report, Review Replies, verified Outlook Drafts, Unattended, workflow history | |
| 4 | Calendar sync and views, tasks, reminders | |
| 5 | Meeting Assistant: user-started recording, STT, summaries, action approval | |
| 6 | Sheikha workspace, AI gateway, projects, skills, image generation | |
| 7 | Company/client knowledge, imports, conversational updates, exports | |
| 8 | Document Studio, renewals | |
| 9 | Mobile (PWA first) and push notifications | |
| 10 | Optional Microsoft Graph | |
| 11 | Full testing and deployment | |

## Phase 1 details

- Auth: login, optional registration (`REGISTRATION_ENABLED`), email verification, password reset,
  bcrypt/argon via `password_hash`, 12+ char passwords, session regeneration, absolute (120 min) and idle
  (30 min) expiry, DB-tracked sessions with revoke, IP+email lockout (5 attempts / 15 min), timing-safe login.
- Roles: admin and standard user; per-module view/manage permissions with per-user overrides.
- Security: CSRF on every POST, strict CSP, HSTS, X-Frame-Options, output escaping, prepared statements only,
  audit log with secret redaction, no secrets in code.
- Isolation: DB name guard (`*ai_district`, never `feelme`), migration guard (no DROP/TRUNCATE/USE/GRANT or
  schema-qualified names), `bin/check-isolation.php` and Settings → System check (SHOW DATABASES / SHOW GRANTS
  for the current user only).
- Scheduler: `bin/cron.php` with idempotent slots and `job_runs` records; heartbeat on the dashboard.
- Backups: `bin/backup.php` (AI District DB only, gzip, rotation).
- Dashboard: real counts only; modules from later phases are labelled "Arrives in Phase N".
