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
  async readList(maxItems) {
    const list = await this.page.waitForSelector(S.messageList, { timeout: 30_000 }).catch(() => null);
    if (!list) throw new Error('Message list not found (Outlook layout may have changed).');
    const seen = new Map();
    let stable = 0;
    while (seen.size < maxItems && stable < 3) {
      const batch = await this.page.$$eval(S.messageItem, (nodes, catSel) => nodes.map((n) => {
        const id = n.getAttribute('data-convid') || n.getAttribute('data-item-id') || n.id || '';
        const label = n.getAttribute('aria-label') || '';
        const lines = (n.innerText || '').split('\n').map((s) => s.trim()).filter(Boolean);
        const cats = [...n.querySelectorAll(catSel)].map((c) => (c.getAttribute('title') || c.getAttribute('aria-label') || c.textContent || '').replace(/^Category:?\s*/i, '').trim()).filter(Boolean);
        const time = n.querySelector('time')?.getAttribute('datetime') || n.querySelector('[title*=":"]')?.getAttribute('title') || '';
        return {
          item_id: id,
          label,
          lines,
          categories: cats,
          time,
          unread: /\bunread\b/i.test(label),
          flagged: /flagged/i.test(label),
          attachment: /attachment/i.test(label),
        };
      }), S.categoryTag);
      const before = seen.size;
      for (const b of batch) if (b.item_id && !seen.has(b.item_id)) seen.set(b.item_id, b);
      stable = seen.size === before ? stable + 1 : 0;
      await list.evaluate((el) => { el.scrollTop = el.scrollHeight; });
      await this.page.waitForTimeout(900);
    }
    return { items: [...seen.values()].slice(0, maxItems), complete: stable >= 3 };
  }

  /** Turns raw list items into the API shape. Unknown fields stay null rather than guessed. */
  static toEmail(raw) {
    const [first, second, third] = raw.lines;
    return {
      item_id: raw.item_id,
      conversation_id: raw.item_id,
      folder: 'Inbox',
      sender_name: first || null,
      subject: second || null,
      preview: raw.lines.slice(2).join(' ').slice(0, 2000) || third || null,
      received_at: isIso(raw.time) ? raw.time : null,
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
    if (!(await box.count())) throw new Error('Search box not found.');
    await box.click();
    await box.fill(`category:"${category}"`);
    await box.press('Enter');
    await this.page.waitForTimeout(3000);
    const { items, complete } = await this.readList(maxItems);
    // Clearing the search is best effort; the caller returns to the Inbox afterwards anyway.
    await box.fill('', { timeout: 3000 }).catch(() => {});
    await box.press('Escape', { timeout: 3000 }).catch(() => {});
    return { ids: items.map((i) => i.item_id), complete };
  }

  async close() {
    await this.ctx?.close().catch(() => {});
  }
}

function isIso(s) {
  return typeof s === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(s);
}

function cssEscape(s) {
  return String(s).replace(/["\\]/g, '\\$&');
}
