# Phase 2 report: Outlook Web integration

Date: 9 December 2026 (Asia/Dubai)
Status: **built and tested; waiting for a worker host** to connect your real mailbox.

## What was implemented

- **Work Emails page** (`/emails`): connection cards (worker, Outlook session, last sync), Connect / Sync now /
  Disconnect buttons, filters (All, Today, Unread, Working), search, email detail with its event history.
- **Worker pairing** (Settings → Outlook worker): create a worker token (shown once, stored only as a SHA-256 hash),
  revoke it, and save the viewer URL where you watch the worker's browser.
- **Secure worker API** (`/api/worker/*`): bearer-token auth, rate limited, heartbeat, session state, command claim
  and finish, sync start / items / finish.
- **Sync rules**: root Inbox only; 3CX and RMM skipped; each message keyed by a hash of its Outlook item id, so no
  duplicates. The "Working" category is tracked: added → event recorded; removed → the email's workflow is paused.
- **Scheduler jobs**: `outlook.schedule_sync` queues an Inbox sync every 10 minutes while Outlook is connected;
  `outlook.worker_watchdog` marks the worker offline after 5 minutes of silence and alerts admins.
  Session expiry and sync failures create notifications for admins.
- **Outlook browser worker** (`worker/`): Node 20 + Playwright, a real visible Chromium profile. You sign in
  yourself; the worker reads the Inbox list, message bodies and the Working category search, and uploads them.
  **Send is blocked at the browser network layer**, and Disconnect signs out and wipes the browser session.
- **Sign-in inside AI District**: the worker's browser screen is embedded in the Work Emails page, so you sign in
  to Microsoft without leaving the platform. Access uses short-lived signed links checked by the worker.
- **VPS installer** (`worker/install/setup-vps.sh`): Node, Chromium, virtual screen, noVNC viewer behind HTTPS
  with a login, firewall, auto-restart services.

## Files

App: `app/Services/Outlook.php`, `app/Controllers/OutlookController.php`, `app/Controllers/WorkerApiController.php`,
`app/Views/modules/emails.php`, `email_show.php`, Settings worker section, `bin/cron.php` (new jobs + automatic
migrations), `public/index.php` routes. Worker: `worker/src/{index,outlook,api,selectors}.js`,
`worker/test/{mock-outlook,send-guard}.js`, `worker/install/setup-vps.sh`, `worker/README.md`.

## Database changes

Migration `0003_outlook_worker.sql`: tables `workers`, `worker_commands`, `email_sync_runs`, `emails`,
`email_events`; settings `outlook_sync_interval_minutes = 10`, `outlook_url`. Applied automatically by the
scheduler. No existing table was changed or dropped.

## Configuration

No change to `ai-district.env`. The worker has its own `.env` on the worker machine (AI District address, pairing
token, profile folder). Web access to `worker/` on the hosting is blocked (403).

## Hosting limitations

Shared hosting cannot run the browser, so the worker needs an always-on machine: a small VPS (recommended) or an
office PC. Nothing has been purchased.

## Testing performed

- API: pairing, wrong token rejected, heartbeat, duplicate Connect requests merged, claim/finish, ingest
  (3CX skipped), Working removed → Paused, scheduler queues sync only while connected, watchdog.
- Worker end to end against a local Outlook look-alike page: Connect → Connected; Sync → 3 emails with bodies and
  2 Working; re-sync → 0 new, 0 duplicates; Disconnect → session cleared.
- Sign-in screen gate: no link → refused; forged link → refused; valid link → screen opens; live-screen
  connection refused without the session.
- Send guard: clicking Send in the test page → 1 request blocked in the browser, 0 reached the server.
- Not yet tested against your real Outlook Web. Microsoft's page layout may need small selector adjustments
  (`worker/src/selectors.js`) on first connection; failures are reported on the Work Emails page, never hidden.

## Outstanding

1. Choose and approve the worker host (VPS or PC).
2. Install the worker, pair it with a token you copy from Settings, sign in to Outlook yourself in the viewer.
3. First real sync and selector check.

## Next phase

Phase 3, email intelligence: AI analysis of each synced email (summary, priority, action needed) and the
7:30 PM daily Inbox report.
