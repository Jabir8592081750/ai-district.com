// Gatekeeper for the worker screen (noVNC). Only someone who opened it from AI District → Work Emails
// gets in: AI District signs a short-lived link with the hash of this worker's pairing token, we check it,
// then hand out a session cookie. Everything else is proxied to websockify (noVNC) on localhost.
import http from 'node:http';
import net from 'node:net';
import crypto from 'node:crypto';

const COOKIE = 'aid_vs';
const SESSION_SECONDS = 4 * 3600;

export function startViewer({ port, upstreamPort, workerToken, log }) {
  const key = crypto.createHash('sha256').update(workerToken).digest('hex');
  const sign = (msg) => crypto.createHmac('sha256', key).update(msg).digest('hex');
  const valid = (kind, value) => {
    const m = /^(\d{9,12})\.([a-f0-9]{64})$/.exec(value || '');
    if (!m || Number(m[1]) < Date.now() / 1000) return false;
    const want = Buffer.from(sign(`${kind}|${m[1]}`), 'hex');
    const got = Buffer.from(m[2], 'hex');
    return got.length === want.length && crypto.timingSafeEqual(got, want);
  };
  const cookieOf = (req) => {
    const m = new RegExp(`(?:^|;\\s*)${COOKIE}=([^;]+)`).exec(req.headers.cookie || '');
    return m ? m[1] : '';
  };

  const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://x');
    const link = url.searchParams.get('aid_view');
    if (link) {
      if (!valid('view', link)) return deny(res, 'This link has expired. Reload the Work Emails page.');
      const exp = Math.floor(Date.now() / 1000) + SESSION_SECONDS;
      res.writeHead(302, {
        'Set-Cookie': `${COOKIE}=${exp}.${sign(`session|${exp}`)}; Max-Age=${SESSION_SECONDS}; Path=/; HttpOnly; Secure; SameSite=Lax`,
        Location: '/vnc.html?autoconnect=1&resize=scale&reconnect=1&path=websockify',
        'Cache-Control': 'no-store',
      });
      return res.end();
    }
    if (!valid('session', cookieOf(req))) return deny(res, 'Open this screen from AI District → Work Emails.');
    const up = http.request(
      { host: '127.0.0.1', port: upstreamPort, path: req.url, method: req.method, headers: { ...req.headers, host: `127.0.0.1:${upstreamPort}` } },
      (r) => {
        res.writeHead(r.statusCode || 502, r.headers);
        r.pipe(res);
      },
    );
    up.on('error', () => deny(res, 'The screen service is not running on the worker.', 502));
    req.pipe(up);
  });

  // WebSocket (the live screen) – same cookie check, then a raw TCP pipe to websockify.
  server.on('upgrade', (req, socket, head) => {
    if (!valid('session', cookieOf(req))) {
      socket.end('HTTP/1.1 401 Unauthorized\r\n\r\n');
      return;
    }
    const up = net.connect(upstreamPort, '127.0.0.1', () => {
      const lines = [`${req.method} ${req.url} HTTP/1.1`];
      for (let i = 0; i < req.rawHeaders.length; i += 2) lines.push(`${req.rawHeaders[i]}: ${req.rawHeaders[i + 1]}`);
      up.write(lines.join('\r\n') + '\r\n\r\n');
      if (head?.length) up.write(head);
      up.pipe(socket);
      socket.pipe(up);
    });
    up.on('error', () => socket.destroy());
    socket.on('error', () => up.destroy());
  });

  server.listen(port, '127.0.0.1', () => log(`Worker screen gate listening on 127.0.0.1:${port}`));
  return server;
}

function deny(res, msg, code = 401) {
  if (res.headersSent) return res.end();
  res.writeHead(code, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' });
  res.end(`<!doctype html><meta name="viewport" content="width=device-width"><body style="font:15px system-ui;padding:2rem;color:#ddd;background:#111">${msg}</body>`);
}
