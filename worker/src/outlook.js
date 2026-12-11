import { chromium } from 'playwright';
import { S, SEND_MARKERS } from './selectors.js';

/**
 * Drives a visible, persistent Outlook Web browser.
 * - The user signs in personally (password + Authenticator) in this browser.
 * - Cookies/tokens stay inside the browser profile; nothing is exported.
 * - Any send request is blocked at the network layer.
 */
export class Outlook {
  constructor({ profileDir, headless, log }) {
    this.profileDir = profileDir;
    this.headless = headless;
    this.log = log;
    this.ctx = null;
    this.page = null;
    this.blockedSends = 0;
  }

  async start() {
    if (this.ctx) return;
    this.ctx = await chromium.launchPersistentContext(this.profileDir, {
      headless: this.headless,
      ...(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {}),
      viewport: { width: 1366, height: 860 },
      args: ['--no-first-run', '--disable-features=Translate'],
    });
    await this.ctx.route('**/*', (route) => this.guardSend(route));
    this.ctx.on('close', () => {
      this.ctx = null;
      this.page = null;
    });
    this.page = this.ctx.pages()[0] || (await this.ctx.newPage());
  }

  async guardSend(route) {
    const req = route.request();
    if (req.method() !== 'GET') {
      const body = req.postData() || '';
      const url = req.url();
      if (SEND_MARKERS.some((m) => body.includes(m) || url.includes(m))) {
        this.blockedSends++;
        this.log('BLOCKED a send request. AI District never sends email.', { url: url.split('?')[0] });
        return route.abort('blockedbyclient');
      }
    }
    return route.continue();
  }

  onLoginPage() {
    try {
      const host = new URL(this.page.url()).host;
      return S.loginHosts.some((h) => host.endsWith(h));
    } catch {
      return false;
    }
  }

  async gotoInbox(baseUrl) {
    await this.start();
    // /mail/inbox is the ROOT Inbox only; subfolders such as 3CX and RMM are separate views.
    await this.page.goto(`${baseUrl.replace(/\/+$/, '')}/mail/inbox`, { waitUntil: 'domcontentloaded', timeout: 60_000 });
  }

  /** Returns 'connected' | 'expired' | 'error' with a message. Does not wait for sign-in. */
  async checkSession(baseUrl) {
    try {
      await this.gotoInbox(baseUrl);
      const state = await this.waitForMailboxOrLogin(30_000);
      return state;
    } catch (e) {
      return { state: 'error', message: `Could not open Outlook Web: ${e.message}` };
    }
  }

  async waitForMailboxOrLogin(timeoutMs) {
    const end = Date.now() + timeoutMs;
    while (Date.now() < end) {
      if (this.onLoginPage()) return { state: 'expired', message: 'Microsoft sign-in is required.' };
      if (await this.page.$(S.mailboxReady)) return { state: 'connected', message: 'Signed in to Outlook Web.' };
      await this.page.waitForTimeout(1000);
    }
    return { state: 'error', message: 'Outlook Web did not finish loading.' };
  }

  /**
   * Opens Outlook Web and waits (up to waitMinutes) for the user to sign in on the
   * worker screen. Never types credentials and never touches MFA prompts.
   */
  async connect(baseUrl, waitMinutes, onWaiting) {
    await this.gotoInbox(baseUrl);
    const end = Date.now() + waitMinutes * 60_000;
    let told = false;
    while (Date.now() < end) {
      if (!this.onLoginPage() && (await this.page.$(S.mailboxReady))) {
        return { state: 'connected', message: 'Signed in to Outlook Web.' };
      }
      if (!told) {
        told = true;
        await onWaiting?.();
      }
      await this.page.waitForTimeout(2000);
    }
    return { state: 'expired', message: `Sign-in was not completed within ${waitMinutes} minutes.` };
  }

  /** New Outlook virtualises the list: scroll with the mouse wheel over it, which works whatever element scrolls. */
  async scrollList(list) {
    const box = await list.boundingBox().catch(() => null);
    if (box) {
      await this.page.mouse.move(box.x + box.width / 2, box.y + Math.min(box.height - 10, 300));
      await this.page.mouse.wheel(0, Math.max(400, box.height * 0.8));
    } else {
      await list.evaluate((el) => { el.scrollTop += el.clientHeight; });
    }
    await this.page.waitForTimeout(900);
  }

  async onInbox() {
    try {
      return !this.onLoginPage() && /^\/mail\/(0\/)?(inbox\/?)?$/i.test(new URL(this.page.url()).pathname) && !!(await this.page.$(S.mailboxReady));
    } catch {
      return false;
    }
  }

  async disconnect(baseUrl) {
    await this.start();
    try {
      await this.page.goto(`${baseUrl.replace(/\/+$/, '')}/owa/logoff.owa`, { timeout: 30_000 });
    } catch {
      /* the logoff page may redirect several times; clearing below is what matters */
    }
    await this.ctx.clearCookies();
    await this.page.evaluate(() => {
      try { localStorage.clear(); sessionStorage.clear(); } catch {}
    }).catch(() => {});
    return { state: 'disconnected', message: 'Signed out and browser session cleared.' };
  }

  /** Reads visible message-list items, scrolling until maxItems or the end of the list. */
  async readList(maxItems, category = 'Working') {
    const list = await this.page.waitForSelector(S.messageList, { timeout: 30_000 }).catch(() => null);
    if (!list) throw new Error('Message list not found (Outlook layout may have changed).');
    const seen = new Map();
    let stable = 0;
    while (seen.size < maxItems && stable < 3) {
      const batch = await this.page.$$eval(S.messageItem, (nodes, [catSel, catName]) => nodes.map((n) => {
        const id = n.getAttribute('data-convid') || n.getAttribute('data-item-id') || n.id || '';
        const label = n.getAttribute('aria-label') || '';
        const lines = (n.innerText || '').split('\n').map((s) => s.trim()).filter(Boolean);
        const cats = [...n.querySelectorAll(catSel)].map((c) => (c.getAttribute('title') || c.getAttribute('aria-label') || c.textContent || '').replace(/^(Search for all messages with the category|Category:?)\s*/i, '').trim()).filter(Boolean);
        const senderEmail = [...n.querySelectorAll('span[title]')].map((e) => e.getAttribute('title')).find((t) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(t)) || null;
        const timeEl = [...n.querySelectorAll('span[title]')].find((e) => /\d{1,2}\/\d{1,2}\/\d{4}\s+\d{1,2}:\d{2}/.test(e.getAttribute('title')));
        const shownTime = timeEl ? timeEl.getAttribute('title') : null;
        // New Outlook row layout: [sender span title=address] / [subject + time] / [preview].
        const subjectEl = timeEl && timeEl.parentElement && timeEl.parentElement.firstElementChild !== timeEl ? timeEl.parentElement.firstElementChild : null;
        const previewEl = timeEl && timeEl.parentElement ? timeEl.parentElement.nextElementSibling : null;
        const senderEl = [...n.querySelectorAll('span[title]')].find((e) => e !== timeEl && !e.closest('button') && !/^Search for all messages/i.test(e.getAttribute('title')) && !/^\d+$/.test((e.innerText || '').trim()));
        const parsed = timeEl ? {
          sender: senderEl ? senderEl.innerText.trim() : null,
          subject: subjectEl ? subjectEl.innerText.trim() : null,
          preview: previewEl ? previewEl.innerText.replace(/[\u200c\s]+/g, ' ').trim() : null,
        } : null;
        // New Outlook shows category labels as plain text chips inside the row; a line that is
        // exactly the category name (or an element whose own text is exactly it) means the tag is on.
        const want = String(catName || '').trim().toLowerCase();
        if (want && !cats.some((c) => c.toLowerCase() === want)) {
          const chip = lines.some((l) => l.toLowerCase() === want)
            || [...n.querySelectorAll('span, div')].some((el) => el.children.length === 0 && (el.textContent || '').trim().toLowerCase() === want)
            || new RegExp('(^|[,;]\\s*)(categor(y|ies):?\\s*)?' + want.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(\\s*[,;]|$)', 'i').test(label.split(/\s{2,}|\n/).join(','));
          if (chip) cats.push(catName);
        }
        const time = n.querySelector('time')?.getAttribute('datetime') || n.querySelector('[title*=":"]')?.getAttribute('title') || '';
        return {
          item_id: id,
          label,
          senderEmail,
          shownTime,
          parsed,
          lines,
          categories: cats,
          time,
          unread: /\bunread\b/i.test(label),
          flagged: /flagged/i.test(label),
          attachment: /attachment/i.test(label),
        };
      }), [S.categoryTag, category]);
      const before = seen.size;
      for (const b of batch) if (b.item_id && !seen.has(b.item_id)) seen.set(b.item_id, b);
      stable = seen.size === before ? stable + 1 : 0;
      await this.scrollList(list);
    }
    return { items: [...seen.values()].slice(0, maxItems), complete: stable >= 3 };
  }

  /** Turns raw list items into the API shape. Unknown fields stay null rather than guessed. */
  static toEmail(raw) {
    const catSet = new Set((raw.categories || []).map((c) => c.toLowerCase()));
    // Drop chip lines, folder labels shown in search results, and the time line.
    const lines = raw.lines.filter((l) => !catSet.has(l.toLowerCase()) && !FOLDER_LABELS.has(l.toLowerCase()) && !/^(\d{1,2}:\d{2}\s?(AM|PM)?|(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b.*|\d{1,2}\/\d{1,2}\/\d{2,4})$/i.test(l));
    let [first, second, third] = lines;
    if (raw.parsed && (raw.parsed.subject || raw.parsed.sender)) {
      first = raw.parsed.sender || first;
      second = raw.parsed.subject ?? second;
    }
    return {
      item_id: raw.item_id,
      conversation_id: raw.item_id,
      folder: 'Inbox',
      sender_name: first || null,
      subject: second || null,
      preview: (raw.parsed && raw.parsed.preview) || lines.slice(2).join(' ').slice(0, 2000) || third || null,
      received_at: isIso(raw.time) ? raw.time : parseShown(raw.shownTime),
      sender_email: raw.senderEmail || null,
      folder_label: raw.lines.find((l) => FOLDER_LABELS.has(l.toLowerCase())) || null,
      is_unread: raw.unread,
      is_flagged: raw.flagged,
      has_attachments: raw.attachment,
      categories: raw.categories,
    };
  }

  /** Opens an item in the reading pane and returns its body text and header details. */
  async readBody(itemId) {
    const sel = `[role="option"][data-convid="${cssEscape(itemId)}"]`;
    const item = await this.page.$(sel);
    if (!item) return null;
    await item.click();
    const body = await this.page.waitForSelector(S.readingBody, { timeout: 15_000 }).catch(() => null);
    if (!body) return null;
    const text = (await body.innerText()).trim();
    const from = await this.page.$eval(S.readingHeaderFrom, (n) => n.getAttribute('aria-label') || n.textContent).catch(() => null);
    const to = await this.page.$eval(S.readingHeaderTo, (n) => n.getAttribute('aria-label') || n.textContent).catch(() => null);
    const email = from && from.match(/[\w.+-]+@[\w-]+\.[\w.-]+/);
    return {
      body_text: text,
      sender_email: email ? email[0] : null,
      recipients: to ? to.replace(/^To:\s*/i, '').trim() : null,
    };
  }

  /** Lists item ids carrying the category, via Outlook's own search ("category:Name"). */
  async searchCategory(category, maxItems) {
    // Locators re-resolve after Outlook re-renders the search box, unlike element handles.
    const box = this.page.locator(S.searchInput).first();
    await box.waitFor({ state: 'visible', timeout: 20_000 }).catch(() => {});
    if (!(await box.count())) throw new Error('Search box not found.');
    await box.click();
    await box.fill(/\s/.test(category) ? `category:"${category}"` : `category:${category}`);
    await box.press('Enter');
    await this.page.waitForTimeout(5000);
    const { items, complete } = await this.readList(maxItems, category);
    // Clearing the search is best effort; the caller returns to the Inbox afterwards anyway.
    await box.fill('', { timeout: 3000 }).catch(() => {});
    await box.press('Escape', { timeout: 3000 }).catch(() => {});
    // Trust only rows that visibly carry the category chip: if Outlook ignored the search
    // (or the results had not loaded yet) the plain Inbox list must not be taken as "Working".
    const want = category.toLowerCase();
    const tagged = items.filter((i) => (i.categories || []).some((c) => c.toLowerCase() === want));
    const looksLikeSearch = items.length === 0 || tagged.length >= Math.ceil(items.length * 0.5);
    return { ids: tagged.map((i) => i.item_id), items: tagged, complete: complete && looksLikeSearch };
  }

  /**
   * Phase 3: create a reply draft for an approved reply and verify it in Drafts.
   * Steps: dedupe check in Drafts -> open original -> recheck Working category ->
   * Reply / Reply all -> insert text -> add missing recipients -> save (Ctrl+S) -> verify.
   * Never clicks Send and never presses Ctrl+Enter; send requests are also blocked at the network layer.
   */
  async saveDraft(baseUrl, p) {
    const base = baseUrl.replace(/\/+$/, '');
    const subj = normSubject(p.subject || '');
    const marker = normText(p.marker || '').slice(0, 40);

    if (await this.findDraft(base, subj, marker)) {
      return { ok: true, message: 'A matching draft is already in Drafts, so no duplicate was created.' };
    }

    await this.gotoInbox(base);
    let item = await this.findItem(p.item_id);
    if (!item) return { ok: false, message: 'The original email was not found in the Inbox (moved or deleted?).' };

    // Recheck the Working category right before drafting.
    const cat = (p.working_category || 'Working').toLowerCase();
    const tags = await item.$$eval(S.categoryTag, (ns) => ns.map((c) => (c.getAttribute('title') || c.getAttribute('aria-label') || c.textContent || '').replace(/^Category:?\s*/i, '').trim().toLowerCase())).catch(() => []);
    if (!tags.includes(cat)) {
      const r = await this.searchCategory(p.working_category || 'Working', 500).catch(() => null);
      if (r && r.complete && !r.ids.includes(p.item_id)) {
        await this.gotoInbox(base).catch(() => {});
        return { ok: false, message: 'WORKING_REMOVED: the Working category is no longer on this email in Outlook.' };
      }
      await this.gotoInbox(base);
      item = await this.findItem(p.item_id);
      if (!item) return { ok: false, message: 'The original email was not found in the Inbox (moved or deleted?).' };
    }

    await item.click();
    await this.page.waitForSelector(S.readingBody, { timeout: 20_000 }).catch(() => null);
    const btn = this.page.locator(p.reply_mode === 'reply_all' ? S.replyAllButton : S.replyButton).first();
    if (!(await btn.count())) return { ok: false, message: `Could not find the ${p.reply_mode === 'reply_all' ? 'Reply all' : 'Reply'} button (Outlook layout may have changed).` };
    await btn.click();

    const body = this.page.locator(S.composeBody).first();
    await body.waitFor({ timeout: 20_000 }).catch(() => {});
    if (!(await body.count())) return { ok: false, message: 'The reply editor did not open.' };
    await body.click();
    await this.page.keyboard.press('Control+Home');
    const lines = String(p.body || '').replace(/\r\n/g, '\n').split('\n');
    for (let i = 0; i < lines.length; i++) {
      if (lines[i]) await this.page.keyboard.insertText(lines[i]);
      await this.page.keyboard.press('Enter'); // plain Enter = new line; never Ctrl+Enter
    }

    // Add approved recipients that Outlook's Reply / Reply all did not already include.
    await this.addMissing(S.toWell, p.to || []);
    if ((p.cc || []).length) {
      if (!(await this.page.locator(S.ccWell).count())) await this.page.locator(S.ccToggle).first().click().catch(() => {});
      await this.addMissing(S.ccWell, p.cc);
    }

    await body.click();
    await this.page.keyboard.press('Control+s'); // Outlook: save draft
    await this.page.waitForTimeout(4000);

    const found = await this.findDraft(base, subj, marker);
    await this.gotoInbox(base).catch(() => {});
    return found
      ? { ok: true, message: 'Draft saved and found in the Drafts folder.' }
      : { ok: false, message: 'Outlook did not show the draft in the Drafts folder after saving. Check Drafts before retrying.' };
  }

  /** Diagnostics: structure of the search box, list scrolling and category chips, so selectors can be fixed. */
  async inspect(baseUrl, category = 'Working') {
    await this.gotoInbox(baseUrl);
    const list = await this.page.waitForSelector(S.messageList, { timeout: 30_000 }).catch(() => null);
    if (!list) return { ok: false, message: 'Message list not found. URL: ' + this.page.url() };
    await this.page.waitForTimeout(2000);
    const info = await this.page.evaluate((cat) => {
      const strip = (h) => h.replace(/\s(style|class)="[^"]*"/g, '').replace(/<svg[\s\S]*?<\/svg>/g, '<svg/>').replace(/<i [^>]*><\/i>/g, '');
      const out = {};
      out.inputs = [...document.querySelectorAll('input, [role="combobox"], [role="search"], [role="searchbox"], [contenteditable="true"]')].slice(0, 15)
        .map((e) => `${e.tagName} id=${e.id} role=${e.getAttribute('role')} aria=${e.getAttribute('aria-label')} ph=${e.getAttribute('placeholder')} type=${e.getAttribute('type')}`);
      out.searchButtons = [...document.querySelectorAll('button')].filter((b) => /search/i.test((b.getAttribute('aria-label') || '') + (b.title || ''))).slice(0, 5).map((b) => strip(b.outerHTML).slice(0, 300));
      const lb = document.querySelector('[role="listbox"]');
      out.rows = document.querySelectorAll('[role="option"]').length;
      const scrollers = [];
      for (let e = lb; e; e = e.parentElement) if (e.scrollHeight > e.clientHeight + 20) scrollers.push(`${e.tagName}#${e.id} role=${e.getAttribute('role')} aria=${e.getAttribute('aria-label')} ${e.scrollHeight}/${e.clientHeight} overflowY=${getComputedStyle(e).overflowY}`);
      out.scrollers = scrollers.slice(0, 6);
      const want = cat.toLowerCase();
      const hits = [...document.querySelectorAll('body *')].filter((e) => e.children.length === 0 && (e.textContent || '').trim().toLowerCase() === want).slice(0, 5);
      out.categoryHits = hits.map((h) => { let a = h; for (let i = 0; i < 3 && a.parentElement; i++) a = a.parentElement; const row = h.closest('[role="option"]'); return `inRow=${!!row} ` + strip(a.outerHTML).slice(0, 1200); });
      const attrHits = [...document.querySelectorAll('[title], [aria-label]')].filter((e) => new RegExp('\\b' + want + '\\b', 'i').test((e.getAttribute('title') || '') + ' ' + (e.getAttribute('aria-label') || '')) && !e.matches('[role="option"]')).slice(0, 5);
      out.categoryAttrHits = attrHits.map((h) => strip(h.outerHTML).slice(0, 500));
      out.url = location.pathname;
      return out;
    }, category);
    let search = null;
    try {
      const r = await this.searchCategory(category, 30);
      const rowHtml = await this.page.$$eval(S.messageItem, (ns) => ns.slice(0, 2).map((n) => n.outerHTML.replace(/\s(style|class)="[^"]*"/g, '').replace(/<svg[\s\S]*?<\/svg>/g, '<svg/>').replace(/<i [^>]*><\/i>/g, '').slice(0, 3500)));
      search = { found: r.ids.length, complete: r.complete, url: new URL(this.page.url()).pathname, rows: rowHtml };
    } catch (e) {
      search = { error: e.message };
    }
    await this.gotoInbox(baseUrl).catch(() => {});
    return { ok: true, message: 'INSPECT3 ' + JSON.stringify({ ...info, search }, null, 1) };
  }

  /** Diagnostics: structure of the reading pane for a Working conversation. */
  async inspectThread(baseUrl, category = 'Working') {
    await this.gotoInbox(baseUrl);
    const r = await this.searchCategory(category, 20);
    if (!r.ids.length) return { ok: false, message: 'No Working email found to inspect.' };
    const row = await this.page.$(`[role="option"][data-convid="${cssEscape(r.ids[0])}"]`);
    await row.click();
    await this.page.waitForTimeout(4000);
    const info = await this.page.evaluate(() => {
      const strip = (h) => h.replace(/\s(style|class)="[^"]*"/g, '').replace(/<svg[\s\S]*?<\/svg>/g, '<svg/>').replace(/<i [^>]*><\/i>/g, '');
      const main = document.querySelector('[role="main"]') || document.body;
      const labelled = [...main.querySelectorAll('[aria-label], [role]')].filter((e) => !e.closest('[role="listbox"]'))
        .map((e) => `${e.tagName} role=${e.getAttribute('role')} aria=${(e.getAttribute('aria-label') || '').slice(0, 80)} kids=${e.children.length}`);
      const counts = {};
      for (const l of labelled) counts[l.replace(/aria=.*? kids/, 'aria=* kids')] = (counts[l.replace(/aria=.*? kids/, 'aria=* kids')] || 0) + 1;
      const bodies = [...document.querySelectorAll('[aria-label="Message body"]')];
      const first = bodies[0];
      let container = first;
      for (let i = 0; i < 6 && container && container.parentElement; i++) container = container.parentElement;
      const buttons = [...main.querySelectorAll('button[aria-label], [role="button"][aria-label]')].filter((b) => !b.closest('[role="listbox"]')).map((b) => b.getAttribute('aria-label')).slice(0, 60);
      return {
        url: location.pathname,
        bodies: bodies.length,
        labelled: labelled.filter((l) => !/role=null aria= /.test(l)).slice(0, 80),
        buttons,
        firstMessageHtml: container ? strip(container.outerHTML).replace(/>[^<]{120,}</g, (m) => m.slice(0, 120) + '…<').slice(0, 6000) : null,
      };
    });
    await this.gotoInbox(baseUrl).catch(() => {});
    return { ok: true, message: 'THREAD ' + JSON.stringify(info, null, 1) };
  }

  /**
   * Read the whole conversation of one email: every message shown in the reading pane, with
   * collapsed messages and hidden quoted history expanded. Only reads; never replies or sends.
   */
  async readThread(baseUrl, itemId, category = 'Working', subject = '') {
    await this.gotoInbox(baseUrl);
    let row = await this.page.$(`[role="option"][data-convid="${cssEscape(itemId)}"]`);
    if (!row) row = await this.findItem(itemId);
    // Older emails: search, then keep the results on screen while scrolling to the row.
    for (const q of [subject ? `"${String(subject).replace(/"/g, '').slice(0, 120)}"` : null, /\s/.test(category) ? `category:"${category}"` : `category:${category}`]) {
      if (row || !q) continue;
      await this.gotoInbox(baseUrl);
      row = await this.searchAndFind(q, itemId);
    }
    if (!row) return { ok: false, message: 'The email was not found in Outlook (moved or deleted?).' };
    await row.click();
    await this.page.waitForSelector(S.readingBody, { timeout: 20_000 }).catch(() => null);
    await this.page.waitForTimeout(1500);

    // Expand collapsed messages and "show message history" parts, a few rounds.
    for (let round = 0; round < 4; round++) {
      const clicked = await this.page.evaluate(() => {
        const pane = document.querySelector('[aria-label="Message body"]')?.closest('[role="main"]') || document.querySelector('[role="main"]');
        if (!pane) return 0;
        const isList = (e) => !!e.closest('[role="listbox"]');
        let n = 0;
        const words = /message history|original message|see more|show more|expand (all|conversation)|show (all|hidden) messages|more messages/i;
        for (const b of pane.querySelectorAll('button, [role="button"]')) {
          if (isList(b)) continue;
          const t = `${b.getAttribute('aria-label') || ''} ${b.getAttribute('title') || ''} ${(b.innerText || '').slice(0, 40)}`;
          if (words.test(t) && !/send|reply|forward|delete/i.test(t)) { b.click(); n++; }
        }
        // Collapsed conversation items: a message header (…_FROM) whose To line is not shown.
        for (const h of pane.querySelectorAll('[id^="MSG_"][id$="_FROM"]')) {
          const id = h.id.replace(/_FROM$/, '');
          if (document.getElementById(id + '_TO') || h.dataset.aidTried) continue;
          h.dataset.aidTried = '1';
          h.click();
          n++;
        }
        return n;
      });
      if (!clicked) break;
      await this.page.waitForTimeout(1500);
    }

    const data = await this.page.evaluate(() => {
      const bodies = [...document.querySelectorAll('[aria-label="Message body"]')].filter((b) => !b.closest('[role="listbox"]') && !b.isContentEditable);
      const label = (box, suf) => box.querySelector(`[id$="_${suf}"]`)?.getAttribute('aria-label') || box.querySelector(`[id$="_${suf}"]`)?.innerText || '';
      return bodies.map((b) => {
        let box = b;
        for (let i = 0; i < 12 && box.parentElement && !box.querySelector('[id$="_FROM"]'); i++) box = box.parentElement;
        const header = (box.innerText || '').slice(0, 600);
        const date = (header.match(/(Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*,?\s+\d{1,2}\/\d{1,2}\/\d{4}\s+\d{1,2}:\d{2}\s*(AM|PM)?/i) || header.match(/\d{1,2}\/\d{1,2}\/\d{4}\s+\d{1,2}:\d{2}\s*(AM|PM)?/i) || [''])[0];
        const text = (b.innerText && b.innerText.trim().length > 20 ? b.innerText : b.textContent || '').replace(/[\u200c\u00a0]/g, ' ').replace(/\n{3,}/g, '\n\n').trim();
        return {
          from: label(box, 'FROM').replace(/^From:\s*/i, ''),
          to: label(box, 'TO').replace(/^To:\s*/i, ''),
          cc: label(box, 'CC').replace(/^Cc:\s*/i, ''),
          date,
          body: text.slice(0, 60000),
        };
      });
    });
    await this.gotoInbox(baseUrl).catch(() => {});
    if (!data.length) return { ok: false, message: 'The conversation could not be read (no message body found).' };
    return { ok: true, messages: data };
  }

  async searchAndFind(query, itemId) {
    const box = this.page.locator(S.searchInput).first();
    await box.waitFor({ state: 'visible', timeout: 20_000 }).catch(() => {});
    if (!(await box.count())) return null;
    await box.click();
    await box.fill(query);
    await box.press('Enter');
    await this.page.waitForTimeout(5000);
    return this.findItem(itemId, 40);
  }

  async findItem(itemId, rounds = 25) {
    const sel = `[role="option"][data-convid="${cssEscape(itemId)}"]`;
    const list = await this.page.waitForSelector(S.messageList, { timeout: 30_000 }).catch(() => null);
    if (!list) return null;
    for (let i = 0; i < rounds; i++) {
      const el = await this.page.$(sel);
      if (el) return el;
      await this.scrollList(list);
    }
    return null;
  }

  async findDraft(base, subj, marker) {
    await this.start();
    await this.page.goto(`${base}/mail/drafts`, { waitUntil: 'domcontentloaded', timeout: 60_000 });
    const list = await this.page.waitForSelector(S.messageList, { timeout: 30_000 }).catch(() => null);
    if (!list) return false;
    await this.page.waitForTimeout(1500);
    const texts = await this.page.$$eval(S.messageItem, (ns) => ns.slice(0, 60).map((n) => `${n.getAttribute('aria-label') || ''} ${n.innerText || ''}`));
    return texts.map(normText).some((t) => t.includes(subj) && (!marker || t.includes(marker.slice(0, 30))));
  }

  async addMissing(wellSel, addresses) {
    const well = this.page.locator(wellSel).first();
    if (!(await well.count())) return;
    const present = ((await well.innerText().catch(() => '')) + ' ' + (await well.getAttribute('aria-label').catch(() => '') || '')).toLowerCase();
    for (const a of addresses) {
      if (present.includes(String(a).toLowerCase())) continue;
      const input = well.locator('input, [contenteditable="true"]').first();
      await ((await input.count()) ? input : well).click();
      await this.page.keyboard.insertText(String(a));
      await this.page.keyboard.press('Enter'); // resolves the address in the recipient box
      await this.page.waitForTimeout(500);
    }
  }

  async close() {
    await this.ctx?.close().catch(() => {});
  }
}

const FOLDER_LABELS = new Set(['inbox', 'sent items', 'drafts', 'deleted items', 'archive', 'junk email', 'outbox']);

// "Wed 12/9/2026 9:52 AM" as shown by Outlook, in the mailbox time zone (default Dubai, +04:00).
function parseShown(t) {
  const m = t && /(\d{1,2})\/(\d{1,2})\/(\d{4})\s+(\d{1,2}):(\d{2})\s*(AM|PM)?/i.exec(t);
  if (!m) return null;
  let h = Number(m[4]);
  if (m[6]) h = (h % 12) + (/pm/i.test(m[6]) ? 12 : 0);
  const p = (n) => String(n).padStart(2, '0');
  return `${m[3]}-${p(m[1])}-${p(m[2])}T${p(h)}:${m[5]}:00${process.env.OUTLOOK_TZ_OFFSET || '+04:00'}`;
}

function normText(s) {
  return String(s).replace(/\s+/g, ' ').trim().toLowerCase();
}

function normSubject(s) {
  let t = String(s).trim();
  while (/^(re|fw|fwd|aw|wg|tr)\s*:\s*/i.test(t)) t = t.replace(/^(re|fw|fwd|aw|wg|tr)\s*:\s*/i, '');
  return normText(t);
}

function isIso(s) {
  return typeof s === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(s);
}

function cssEscape(s) {
  return String(s).replace(/["\\]/g, '\\$&');
}
