# AI District Outlook worker (Phase 2)

A small program that runs a **real, visible Chromium browser** with your Outlook Web session, on a machine you
control (a small VPS or an always-on PC). AI District on shared hosting cannot run a browser, so this worker
does the browser part and talks to `https://ai-district.com` over HTTPS with a pairing token.

## Safety rules built in

- **Never sends email.** Every non-GET request whose URL or body looks like an Outlook send action
  (`SendItem`, `SendAndSaveCopy`, `SendMessage`, ...) is aborted inside the browser. Tested by `npm run test:send-guard`.
- **You sign in yourself** in the visible browser (password, MFA, Conditional Access are all yours). The worker
  never sees, asks for or stores your Microsoft password.
- **Cookies and tokens never leave the browser profile.** Only email metadata, previews and body text of
  root-Inbox messages are sent to AI District. 3CX and RMM folders are skipped (configurable in Settings).
- **Pull model.** AI District never connects into the worker. The worker asks for work (connect, sync, sign out).
- **Sign-in happens inside AI District.** The worker's screen is shown on the Work Emails page. It only opens
  from a short-lived link that AI District signs with the hash of this worker's pairing token
  (`src/viewer.js`), and it can only be embedded in `https://ai-district.com`.
- **Disconnect** signs out of Outlook Web and wipes the browser's cookies and storage.

## Install on a VPS (Ubuntu 22.04/24.04)

1. Create a DNS A record, e.g. `worker.ai-district.com`, pointing at the VPS IP.
2. As root: `git clone <repo> /opt/ai-district-src && bash /opt/ai-district-src/worker/install/setup-vps.sh worker.ai-district.com`
3. Follow the three steps the script prints (pairing token, screen address, Connect).

## Install on a Windows/Mac PC

Install Node.js 20, then in this folder: `npm install`, `npx playwright install chromium`, copy `.env.example`
to `.env`, paste the token, set `PROFILE_DIR` to a private folder, and run `npm start`. The browser window
opens on that PC; keep it running.

## Configuration (`.env`)

See `.env.example`. Outlook page selectors live in `src/selectors.js`, in case Microsoft changes the page.

## How it works

| Command (from AI District) | What the worker does |
| --- | --- |
| connect | Opens Outlook Web, waits up to 10 minutes for you to sign in, reports Connected |
| sync_inbox | Reads the root Inbox list, opens up to 40 new messages to read the body, searches `category:"Working"`, uploads results |
| check_session | Reports whether the Outlook session is still signed in |
| disconnect | Signs out, clears cookies and storage |

Heartbeats every 60 seconds; AI District marks the worker offline after 5 minutes of silence.
