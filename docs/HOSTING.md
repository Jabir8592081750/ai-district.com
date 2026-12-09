# Hosting capabilities and limitations

Status: **to be confirmed against the live Hostinger plan** (Phase 1 inspection pending).
Fill the "Actual" column from hPanel once inspected.

| Capability | Needed for | Typical Hostinger shared/cloud | Actual |
|---|---|---|---|
| PHP 8.1+ | Whole app | Yes, selectable 8.1–8.3 | |
| MySQL/MariaDB | Database | MariaDB 10.x / 11.x | |
| Databases allowed | `ai_district` | Plan dependent | |
| SSH | Migrations via CLI | Premium and above | |
| Cron jobs | Scheduler, 7:30 PM report, backups | Yes (min. interval 1–5 min) | |
| max_execution_time | Long AI calls | ~120–360 s, plan dependent | |
| memory_limit | Imports, exports | 512 MB–2 GB, plan dependent | |
| upload_max_filesize | Document/audio uploads | 128 MB+, plan dependent | |
| Persistent processes / daemons | Outlook Web browser session | **No** | |
| Headless Chrome / Playwright | Outlook Web automation | **No** | |
| WebSockets | Live transcription streaming | **No** (use HTTP chunk uploads) | |
| Node.js apps | Not required | Business/Cloud plans only | |
| SSL | HTTPS | Free SSL included | |
| Git deploy | Deploys | Yes (hPanel → Git) | |
| Backups | Restore | Daily/weekly, plan dependent | |

## What the current plan can run

Everything in Phases 1, 3 (analysis and reports), 4, 6, 7 and 8, plus the server side of 5 and 9:
the web app, database, auth, cron-driven schedules (in Asia/Dubai), AI provider calls over HTTPS,
document generation, exports, and chunked meeting-audio upload for transcription.

## What it cannot run, and the smallest fix

**Outlook Web browser automation (Phases 2 and 3, Send to Outlook Drafts, calendar read).**
Shared hosting kills long-running processes and has no browser runtime, so it cannot hold a signed-in,
user-visible Outlook Web session.

Proposed (needs your approval before anything is bought):

- One small Linux VPS (2 vCPU / 4 GB RAM class) running only the **AI District browser worker**:
  Playwright + Chromium, a noVNC view so you can watch and take over the browser, and a tiny HTTPS API.
- You sign in to Microsoft yourself in that visible browser (including Authenticator MFA). The worker never
  sees or stores your password and never exports cookies or tokens.
- The worker reads the root Inbox (excluding 3CX/RMM), detects the "Working" category, and saves replies to
  Outlook Drafts. It has **no code path that clicks Send**.
- It talks to the Hostinger app over HTTPS with a signed shared secret. It does **not** get database
  credentials: all writes go through the AI District API, so database isolation is unchanged.
- Hostinger's own VPS line or any provider works; it does not replace the current plan.

If you'd rather not add a VPS, the fallback is a worker on an always-on office PC with the same design,
which is less reliable (sleep, reboots, network).
