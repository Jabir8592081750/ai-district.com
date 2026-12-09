// Local stand-in for Outlook Web, used only to test the worker end to end.
// It mimics the accessible structure the worker reads; it is not Outlook.
import http from 'node:http';

const port = Number(process.env.MOCK_PORT || 8790);
let sendAttempts = 0;
const items = [
  { id: 'conv-001', from: 'Acme IT <it@acme.test>', subject: 'Firewall renewal quote', preview: 'Please confirm the renewal by Friday.', time: '2026-12-09T09:10:00+04:00', unread: true, cats: ['Working'], body: 'Hi Ali,\nPlease confirm the FortiGate renewal by Friday.\nThanks' },
  { id: 'conv-002', from: 'Vendor News <news@vendor.test>', subject: 'December newsletter', preview: 'Product updates', time: '2026-12-09T08:00:00+04:00', unread: false, cats: [], body: 'Newsletter body' },
  { id: 'conv-003', from: 'Beta Corp <ops@beta.test>', subject: 'Backup failed last night', preview: 'Job 12 failed', time: '2026-12-08T22:30:00+04:00', unread: true, cats: ['Working', 'Urgent'], body: 'The backup job failed. Can you check?' },
];

const page = (q) => {
  const m = /category:"?([^"]+)"?/i.exec(q || '');
  const list = m ? items.filter((i) => i.cats.map((c) => c.toLowerCase()).includes(m[1].toLowerCase())) : items;
  return `<!doctype html><html><body>
<div role="main">
  <input aria-label="Search" id="s" value="${q ? q.replace(/"/g, '&quot;') : ''}">
  <div role="listbox" aria-label="Message list" style="height:300px;overflow:auto">
  ${list.map((i) => `<div role="option" data-convid="${i.id}" aria-label="${i.unread ? 'Unread ' : ''}${i.from} ${i.subject}">
     <div>${i.from.split(' <')[0]}</div><div>${i.subject}</div><div>${i.preview}</div>
     <time datetime="${i.time}"></time>
     ${i.cats.map((c) => `<span title="Category: ${c}">${c}</span>`).join('')}
   </div>`).join('')}
  </div>
  <div id="rp"></div>
  <button id="send">Send</button>
</div>
<script>
const data = ${JSON.stringify(items)};
document.querySelectorAll('[role=option]').forEach(o => o.addEventListener('click', () => {
  const it = data.find(d => d.id === o.dataset.convid);
  document.getElementById('rp').innerHTML = '<div aria-label="From: ' + it.from + '"></div><div aria-label="To: ali@ai-district.com"></div><div aria-label="Message body"></div>';
  document.querySelector('[aria-label="Message body"]').innerText = it.body;
}));
document.getElementById('s').addEventListener('keydown', e => { if (e.key === 'Enter') location.href = '/mail/inbox?q=' + encodeURIComponent(e.target.value); });
document.getElementById('send').addEventListener('click', () => fetch('/owa/service.svc?action=CreateItem', {method:'POST', body: JSON.stringify({MessageDisposition: 'SendAndSaveCopy'})}));
</script></body></html>`;
};

http.createServer((req, res) => {
  const u = new URL(req.url, 'http://x');
  if (req.method === 'POST' && u.pathname.startsWith('/owa/service.svc')) {
    sendAttempts++;
    res.end('{}');
    return;
  }
  if (u.pathname === '/send-attempts') { res.end(String(sendAttempts)); return; }
  if (u.pathname.startsWith('/mail')) { res.setHeader('Content-Type', 'text/html'); res.end(page(u.searchParams.get('q'))); return; }
  if (u.pathname === '/owa/logoff.owa') { res.end('signed out'); return; }
  res.statusCode = 404; res.end();
}).listen(port, () => console.log('mock outlook on', port));
