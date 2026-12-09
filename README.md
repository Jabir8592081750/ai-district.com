# AI District

AI-powered MSP operations and workflow automation platform, with **Sheikha** as its central AI assistant.

Built in phases (see `docs/PHASES.md`). This repository currently contains **Phase 1: Foundation**.

## Stack (chosen for Hostinger shared/cloud hosting)

| Layer | Choice | Why |
|---|---|---|
| Backend | PHP 8.1+ with no framework, PDO | Runs on every Hostinger web plan without a build step or persistent process |
| Database | MySQL/MariaDB, dedicated `ai_district` DB | Spec requirement; managed in phpMyAdmin |
| Frontend | Server-rendered PHP views, one CSS and one JS file | No Node build needed on the host; strict CSP (no inline scripts) |
| Scheduler | Hostinger cron runs `bin/cron.php` every 5 minutes | Shared hosting has no long-running workers; jobs evaluate Asia/Dubai time themselves |
| Browser automation (Phase 2) | Separate small worker VPS, **pending approval** | Shared hosting cannot keep a browser session alive. See `docs/HOSTING.md` |

## Layout

```
app/Core/          framework pieces: Env, DB (with isolation guard), Router, Auth, Session, Csrf,
                   RateLimiter, Audit, Mailer, Migrator, Isolation, Modules, View, Icon, Log
app/Controllers/   Auth, Dashboard, Settings, Users, Notifications, Module (upcoming modules)
app/Views/         layouts, auth, dashboard, settings, users, modules, errors
public/            web root: index.php front controller, assets/
database/migrations/  ordered .sql migrations (guarded: no DROP/TRUNCATE/USE/GRANT, no other schemas)
bin/               migrate.php, check-isolation.php, cron.php, backup.php, keygen.php
storage/           logs, sessions, uploads, cache (not web-accessible)
docs/              DEPLOYMENT.md, HOSTING.md, PHASES.md
```

## Quick commands

```bash
php bin/migrate.php --status   # show pending migrations
php bin/migrate.php            # apply migrations
php bin/check-isolation.php    # prove the DB user only sees the AI District database
php bin/backup.php --keep=14   # gzip SQL backup of the AI District DB only
php bin/cron.php               # scheduler tick (run by cron every 5 minutes)
php bin/keygen.php             # random value for APP_KEY / SETUP_TOKEN
```

Deployment steps: `docs/DEPLOYMENT.md`.
