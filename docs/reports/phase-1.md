# Phase 1 report: Foundation and hosting

Date: 9 December 2026 (Asia/Dubai)
Live at: https://ai-district.com · Code: `Jabir8592081750/ai-district.com` (main, auto-deployed by Hostinger Git)

## What was implemented

- **Hosting inspection** (hPanel): Unlimited Web Hosting (shared), renews 2027-11-30. ai-district.com added as a
  separate PHP site on the same plan. feelme.store left untouched.
- **Dedicated database** `u464158444_ai_district` with its own user `u464158444_aidistrict`, remote connections off.
  It is the only database assigned to the ai-district.com site.
- **Isolation safeguards**: the app refuses any database not ending in `ai_district` (and any containing `feelme`);
  migrations refuse DROP/TRUNCATE/USE/GRANT and schema-qualified names; a daily scheduler check proves the DB user sees
  only its own database (SHOW DATABASES / SHOW GRANTS for itself) and alerts admins if not.
- **Separate config and storage**: `ai-district.env` and `ai-district-storage/` live next to `public_html`, so Git
  redeploys never overwrite settings, sessions, logs or backups.
- **Authentication**: sign-in, email verification, password reset, 12+ character passwords, lockout after 5 failures
  per IP and per email (15 min), DB-tracked sessions with 120 min absolute / 30 min idle expiry and remote sign-out.
- **First admin** created for jabir.aliek@outlook.com via an emailed one-time link (no password typed by anyone else).
- **Roles and permissions**: admin and standard user; per-module view/manage permissions with per-user overrides;
  activity history per user.
- **Security**: CSRF on every form, strict Content-Security-Policy, HSTS, frame denial, escaped output, prepared SQL,
  audit log with secret redaction. Code, config, migrations and storage return 403 from the web (verified live).
- **Scheduler**: Hostinger cron every 5 minutes runs `bin/cron.php`; jobs compute Asia/Dubai time themselves and are
  idempotent. Jobs: heartbeat, nightly prune, nightly backup (03:00 Dubai, 14 kept), daily isolation check.
- **UI**: black and white with gradient accents, light/dark themes, responsive mobile layout, all 21 navigation items.
  Modules from later phases show an honest "not built yet" page, never sample data.
- **Dashboard**: real counts only; health panel for isolation, Outlook, sync, AI providers, daily report and cron.

## Files and components

`app/Core/*` (Env, DB, Router, Auth, Session, Csrf, RateLimiter, Audit, Mailer, Migrator, Isolation, Backup, Modules,
View, Icon, Log), `app/Controllers/*`, `app/Views/*`, `public/` (front controller, CSS, JS, logo), `bin/*`
(migrate, check-isolation, cron, backup, keygen), `database/migrations/0001_foundation.sql`,
`0002_default_permissions.sql`, `docs/*`.

## Database changes

Tables: users, user_sessions, auth_tokens, rate_limits, role_permissions, user_permissions, audit_log, settings,
notifications, job_runs, integrations, schema_migrations. Default settings: Asia/Dubai, 19:30 report, excluded
folders 3CX and RMM, root-Inbox-only scope, "Working" category, renewal reminders 60/30/15/7.

## Configuration requirements

`/home/u464158444/domains/ai-district.com/ai-district.env` (DB password set by the owner). Cron:
`*/5 * * * * /usr/bin/php /home/u464158444/domains/ai-district.com/public_html/bin/cron.php`.

## Hosting limitations

Shared hosting cannot run a persistent browser, long-running workers or WebSockets. That blocks Outlook Web
automation (Phase 2) on this plan alone. See `docs/HOSTING.md` for the proposed small worker VPS. SSH exists but is off;
not needed so far.

## Testing performed

Locally against MariaDB 10.11: setup, login, lockout after 5 failures, CSRF rejection, verification token single use,
standard user blocked from admin modules (403), logout, cron idempotency, backup and restore into a scratch DB,
isolation PASS for a scoped user and FAIL for a global user and for a non-`ai_district` database name.
Live: setup ran migrations and created the admin; protected paths return 403; cron "Run now" succeeded.

## Outstanding

- Owner to set the password from the emailed link and confirm the dashboard shows Scheduler and Database isolation
  as connected (Settings → System also shows the isolation result).
- System email uses PHP mail() from ali@ai-district.com; switch to SMTP if messages land in spam.

## Next phase

Phase 2, Outlook Web integration. Needs approval for a small worker VPS (see `docs/HOSTING.md`).
