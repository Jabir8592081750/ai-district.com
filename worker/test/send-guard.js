// Proves the worker's browser blocks Outlook "send" requests at the network layer.
// Run with the mock running:  node test/mock-outlook.js &  node test/send-guard.js
import { Outlook } from '../src/outlook.js';

const base = process.env.OUTLOOK_URL_OVERRIDE || 'http://127.0.0.1:8790';
const o = new Outlook({ profileDir: process.env.PROFILE_DIR || '/tmp/aid-send-guard', headless: true, log: () => {} });
await o.start();
await o.page.goto(`${base}/mail/inbox`);
await o.page.click('#send');
await o.page.waitForTimeout(1500);
const attempts = Number(await (await fetch(`${base}/send-attempts`)).text());
await o.close();
console.log(`blocked in browser: ${o.blockedSends}, reached server: ${attempts}`);
process.exit(attempts === 0 && o.blockedSends > 0 ? 0 : 1);
