import { readFileSync, existsSync, mkdirSync } from 'node:fs';
import { Api } from './api.js';
import { Outlook } from './outlook.js';
import { startViewer } from './viewer.js';

const VERSION = '0.5.1';

loadEnv(process.env.AID_ENV_FILE || new URL('../.env', import.meta.url).pathname);
const cfg = {
  url: process.env.AID_URL,
  token: process.env.AID_WORKER_TOKEN,
  profileDir: process.env.PROFILE_DIR || './profile',
  headless: process.env.HEADLESS === 'true',
  poll: Math.max(5, Number(process.env.POLL_SECONDS || 15)),
  // Near-real-time: while signed in and idle, re-read the top of the Inbox this often.
  watch: Math.max(30, Number(process.env.WATCH_SECONDS || 60)),
  maxBodies: Number(process.env.MAX_BODIES_PER_SYNC || 40),
  maxItems: Number(process.env.MAX_ITEMS_PER_SYNC || 300),
  // Test-only: point at a mock Outlook page instead of the URL from AI District settings.
  outlookOverride: process.env.OUTLOOK_URL_OVERRIDE || null,
};

const log = (msg, extra) => console.log(`[${new Date().toISOString()}] ${msg}`, extra ? JSON.stringify(extra) : '');
if (!existsSync(cfg.profileDir)) mkdirSync(cfg.profileDir, { recursive: true, mode: 0o700 });

const api = new Api(cfg.url, cfg.token);
const outlook = new Outlook({ profileDir: cfg.profileDir, headless: cfg.headless, log });
let settings = null;
let sessionState = 'disconnected';
let stopping = false;
const knownBodies = new Set();
let workingKnown = new Set(); // item ids found by the last complete category search
let watchCount = 0;

const outlookUrl = () => cfg.outlookOverride || settings?.outlook_url || 'https://outlook.office.com';

async function setSession(state, message) {
  sessionState = state;
  await api.session(state, message).catch((e) => log('Could not report session', { error: e.message }));
}

async function handle(cmd) {
  log(`Command ${cmd.id}: ${cmd.type}`);
  settings = cmd.settings || settings;
  switch (cmd.type) {
    case 'connect': {
      const r = await outlook.connect(outlookUrl(), 10, () =>
        setSession('disconnected', 'Waiting for you to sign in on the worker screen (Microsoft password + Authenticator).'));
      await setSession(r.state, r.message);
      return { ok: r.state === 'connected', message: r.message };
    }
    case 'disconnect': {
      const r = await outlook.disconnect(outlookUrl());
      knownBodies.clear();
      await setSession(r.state, r.message);
      return { ok: true, message: r.message };
    }
    case 'check_session': {
      const r = await outlook.checkSession(outlookUrl());
      await setSession(r.state, r.message);
      return { ok: r.state === 'connected', message: r.message };
    }
    case 'sync_inbox':
      return syncInbox(cmd.id, { full: true });
    case 'read_thread': {
      const r = await outlook.readThread(outlookUrl(), cmd.payload?.item_id, settings?.working_category || 'Working', cmd.payload?.subject || '');
      if (!r.ok) return r;
      await api.thread(cmd.payload.item_id, r.messages);
      return { ok: true, message: `Read ${r.messages.length} message(s) in the conversation.` };
    }
    case 'inspect':
      return cmd.payload?.mode === 'thread'
        ? outlook.inspectThread(outlookUrl(), settings?.working_category || 'Working')
        : outlook.inspect(outlookUrl(), settings?.working_category || 'Working');
    case 'save_draft': {
      const s = await outlook.checkSession(outlookUrl());
      if (s.state !== 'connected') {
        await setSession(s.state, s.message);
        return { ok: false, message: `Outlook is not signed in: ${s.message}` };
      }
      return outlook.saveDraft(outlookUrl(), cmd.payload || {});
    }
    default:
      return { ok: false, message: `Unknown command ${cmd.type}` };
  }
}

async function syncInbox(commandId, { full = true } = {}) {
  // Watch runs reuse the open Inbox page instead of reloading Outlook every minute.
  const s = !full && (await outlook.onInbox()) ? { state: 'connected' } : await outlook.checkSession(outlookUrl());
  if (s.state !== 'connected') {
    await setSession(s.state, s.message);
    return { ok: false, message: `Not synced: ${s.message}` };
  }
  const runId = await api.syncStart(commandId);
  let status = 'success';
  let error = null;
  let workingIds = [];
  let workingComplete = false;
  try {
    const cat = settings?.working_category || 'Working';
    const { items } = await outlook.readList(full ? cfg.maxItems : 40, cat);
    const emails = items.map(Outlook.toEmail);
    // Keep items found by the last category search tagged, so a row whose chip we can't see
    // is not reported as "Working removed" between full scans.
    for (const e of emails) {
      if (workingKnown.has(e.item_id) && !(e.categories || []).some((c) => c.toLowerCase() === cat.toLowerCase())) {
        e.categories = [...(e.categories || []), cat];
      }
    }

    // Bodies: read new items first, capped per run so Outlook isn't hammered.
    let bodies = 0;
    for (const e of emails) {
      if (bodies >= cfg.maxBodies || knownBodies.has(e.item_id)) continue;
      try {
        const b = await outlook.readBody(e.item_id);
        if (b) {
          Object.assign(e, Object.fromEntries(Object.entries(b).filter(([, v]) => v)));
          knownBodies.add(e.item_id);
          bodies++;
        }
      } catch (err) {
        status = 'partial';
        error = `Some message bodies could not be read: ${clean(err)}`;
      }
    }
    for (let i = 0; i < emails.length; i += 100) {
      await api.syncItems(runId, emails.slice(i, i + 100));
    }

    // Working category: Outlook's own search gives the authoritative list (full syncs only).
    if (full) try {
      await outlook.gotoInbox(outlookUrl());
      const r = await outlook.searchCategory(settings?.working_category || 'Working', 500);
      workingIds = r.ids;
      workingComplete = r.complete;
      if (r.complete) workingKnown = new Set(r.ids);
      if (workingIds.length) {
        // Report Working items with the category so additions are registered. Items further down
        // the Inbox than the list read above come straight from the search results (Inbox only).
        const byId = new Map(emails.map((e) => [e.item_id, e]));
        const tagged = [];
        for (const raw of r.items) {
          const known = byId.get(raw.item_id);
          const e = known || Outlook.toEmail(raw);
          if (!known && !raw.lines.some((l) => l.toLowerCase() === 'inbox')) continue; // only root-Inbox hits (not Sent Items, 3CX, RMM...)
          tagged.push({ ...e, folder: 'Inbox', categories: [...new Set([...(e.categories || []), cat])] });
        }
        for (let i = 0; i < tagged.length; i += 100) await api.syncItems(runId, tagged.slice(i, i + 100));
      }
    } catch (err) {
      status = 'partial';
      error = `${error ? error + '; ' : ''}Working category scan failed: ${clean(err)}`;
    }
    await outlook.gotoInbox(outlookUrl()).catch(() => {});
    if (full) log(`Sync ${runId}: ${emails.length} items, ${bodies} bodies, ${workingIds.length} Working`);
  } catch (err) {
    status = 'failed';
    error = clean(err);
  }
  await api.syncFinish(runId, { status, error, working_scan_complete: workingComplete, working_item_ids: workingIds });
  return { ok: status !== 'failed', message: error || 'Inbox synced' };
}

async function loop() {
  log(`AI District Outlook worker ${VERSION} starting. Sending email is blocked by design.`);
  if (process.env.VIEWER_PORT) {
    startViewer({ port: Number(process.env.VIEWER_PORT), upstreamPort: Number(process.env.NOVNC_PORT || 6080), workerToken: cfg.token, log });
  }
  await outlook.start();
  // Learn the current session state after a restart instead of assuming signed out.
  try {
    const s = await outlook.checkSession(outlookUrl());
    await setSession(s.state === 'connected' ? 'connected' : s.state, s.message);
  } catch (e) {
    log('Initial session check failed', { error: e.message });
  }
  let lastBeat = 0;
  let lastWatch = Date.now();
  while (!stopping) {
    try {
      if (Date.now() - lastBeat > 60_000) {
        const hb = await api.heartbeat(VERSION, null, null);
        settings = hb.settings;
        lastBeat = Date.now();
      }
      const cmd = await api.claim();
      if (cmd) {
        let r;
        try {
          r = await handle(cmd);
        } catch (e) {
          r = { ok: false, message: clean(e) };
        }
        await api.finish(cmd.id, r.ok, r.message);
        log(`Command ${cmd.id} ${r.ok ? 'succeeded' : 'failed'}: ${r.message}`);
        if (cmd.type === 'sync_inbox') lastWatch = Date.now();
        continue; // look for more work immediately
      }
      if (sessionState === 'connected' && Date.now() - lastWatch > cfg.watch * 1000) {
        lastWatch = Date.now();
        watchCount++;
        // Every 10th watch also runs the full Working-category search (about every 10 minutes).
        const r = await syncInbox(null, { full: watchCount % 10 === 0 });
        if (!r.ok) log('Watch sync failed', { message: r.message });
        continue;
      }
    } catch (e) {
      log('Loop error', { error: e.message });
    }
    await sleep((sessionState === 'connected' ? Math.min(cfg.poll, 10) : cfg.poll) * 1000);
  }
}

function loadEnv(path) {
  if (!existsSync(path)) return;
  for (const line of readFileSync(path, 'utf8').split(/\r?\n/)) {
    const m = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/);
    if (m && !line.trim().startsWith('#') && process.env[m[1]] === undefined) {
      process.env[m[1]] = m[2].replace(/^(['"])(.*)\1$/, '$2');
    }
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
for (const sig of ['SIGINT', 'SIGTERM']) {
  process.on(sig, async () => {
    stopping = true;
    log('Stopping');
    await outlook.close();
    process.exit(0);
  });
}
loop();

// Short, readable error text for the app: first line only, no terminal colour codes.
function clean(err) {
  const msg = String(err?.message ?? err).replace(/\x1b\[[0-9;]*m/g, '');
  return msg.split('\n')[0].slice(0, 300);
}
