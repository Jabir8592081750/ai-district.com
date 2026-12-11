<?php use App\Core\Auth; use App\Core\Csrf; use App\Core\DB; use App\Core\View;
$state = $session['status'] ?? 'not_connected';
$canManage = Auth::can('work_emails', 'manage');
$labels = ['connected' => 'Connected', 'disconnected' => 'Disconnected', 'error' => 'Error', 'expired' => 'Session expired', 'not_connected' => 'Not connected'];
?>
<section class="panel">
  <h3 class="section-title">Outlook connection</h3>
  <div class="conn-grid">
    <div class="conn-card"><div class="label">Mailbox session</div>
      <div class="value"><span class="status-dot s-<?= View::e($state) ?>"></span><?= View::e($labels[$state] ?? $state) ?></div>
      <div class="muted small"><?= View::e($session['status_message'] ?? 'Press Connect Work Email to start.') ?></div></div>
    <div class="conn-card"><div class="label">Browser worker</div>
      <div class="value"><span class="status-dot s-<?= $worker ? ($workerOnline ? 'connected' : 'error') : 'not_connected' ?>"></span><?= $worker ? ($workerOnline ? 'Online' : 'Offline') : 'Not paired' ?></div>
      <div class="muted small"><?= $worker ? ($worker['last_seen_at'] ? 'Last seen ' . View::dt($worker['last_seen_at']) : 'Never connected') : 'An administrator pairs it in Settings → Outlook worker.' ?></div></div>
    <div class="conn-card"><div class="label">Last successful sync</div>
      <div class="value"><?= $sync && $sync['last_success_at'] ? View::dt($sync['last_success_at']) : 'Never' ?></div>
      <div class="muted small"><?= View::e($sync['status_message'] ?? 'No synchronisation has run yet.') ?></div></div>
  </div>
  <p class="muted small">While signed in, the helper re-reads the main Inbox about every minute, and runs a full check (including the Working category) about every 10 minutes. Subfolders (<?= View::e(implode(', ', $settings['excluded_folders']) ?: 'none') ?>) are never read. AI District never stores your Microsoft password and never sends email.</p>
  <?php if ($canManage): ?>
  <div class="row-actions">
    <?php if ($state !== 'connected'): ?>
      <form method="post" action="/emails/connect"><?= Csrf::field() ?><button class="btn primary" type="submit"><?= $state === 'not_connected' ? 'Connect Work Email' : 'Reconnect' ?></button></form>
    <?php else: ?>
      <form method="post" action="/emails/sync"><?= Csrf::field() ?><button class="btn primary" type="submit">Sync now</button></form>
      <form method="post" action="/emails/connect"><?= Csrf::field() ?><button class="btn" type="submit">Reconnect</button></form>
      <form method="post" action="/emails/disconnect"><?= Csrf::field() ?><button class="btn danger" type="submit">Disconnect</button></form>
    <?php endif; ?>
    <?php if ($screenUrl): ?><a class="btn" href="<?= View::e($screenUrl) ?>" target="_blank" rel="noopener">Open sign-in screen in new tab</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($pending): ?>
    <p class="muted small">Waiting for the worker: <?= View::e(implode(', ', array_map(fn($c) => str_replace('_', ' ', $c['type']) . ' (' . $c['status'] . ')', $pending))) ?></p>
  <?php endif; ?>
</section>

<?php if ($canManage && $state !== 'connected'): ?>
<section class="panel">
  <h3 class="section-title">Outlook sign-in</h3>
  <?php if ($screenUrl && $workerOnline): ?>
    <p class="muted small">This is the Outlook browser running for AI District. Sign in with your Microsoft account and Authenticator here. Your password goes straight to Microsoft; AI District never sees or stores it.</p>
    <iframe class="worker-screen" src="<?= View::e($screenUrl) ?>" title="Outlook sign-in screen" referrerpolicy="no-referrer"></iframe>
  <?php elseif ($screenUrl): ?>
    <p class="muted">The sign-in screen appears here once the Outlook worker is online.</p>
  <?php else: ?>
    <p class="muted">The sign-in screen appears here once the Outlook worker is installed and paired (Settings → Outlook worker).</p>
  <?php endif; ?>
</section>
<?php endif; ?>

<section>
  <div class="toolbar">
    <div class="segmented">
      <a href="/emails" class="<?= $filter === '' ? 'on' : '' ?>">All (<?= $counts['all'] ?>)</a>
      <a href="/emails?filter=today" class="<?= $filter === 'today' ? 'on' : '' ?>">Today</a>
      <a href="/emails?filter=unread" class="<?= $filter === 'unread' ? 'on' : '' ?>">Unread (<?= $counts['unread'] ?>)</a>
      <a href="/emails?filter=working" class="<?= $filter === 'working' ? 'on' : '' ?>"><?= View::e($settings['working_category']) ?> (<?= $counts['working'] ?>)</a>
    </div>
    <form class="search-form" method="get" action="/emails">
      <?php if ($filter): ?><input type="hidden" name="filter" value="<?= View::e($filter) ?>"><?php endif; ?>
      <input type="search" name="q" value="<?= View::e($q) ?>" placeholder="Search subject or sender">
      <button class="btn" type="submit">Search</button>
    </form>
  </div>
</section>

<?php if (!$emails): ?>
  <div class="empty"><h2>No emails yet</h2><p class="muted"><?= $counts['all'] ? 'Nothing matches this filter.' : 'Emails from your main Inbox appear here after the first successful sync.' ?></p></div>
<?php else: ?>
  <ul class="list">
  <?php foreach ($emails as $e): ?>
    <li><a class="list-row email-row<?= $e['is_unread'] ? ' unread' : '' ?>" href="/emails/<?= (int) $e['id'] ?>">
      <div class="grow">
        <div class="subject"><?= View::e($e['subject'] ?: '(no subject)') ?>
          <?php if ($e['has_working_category']): ?><span class="tag working"><?= View::e($settings['working_category']) ?></span><?php endif; ?>
          <?php if ($e['has_attachments']): ?><span class="tag">attachment</span><?php endif; ?>
        </div>
        <div class="muted small"><?= View::e($e['sender_name'] ?: $e['sender_email'] ?: 'Unknown sender') ?> · <?= View::dt($e['received_at']) ?></div>
        <div class="muted small preview"><?= View::e($e['preview'] ?? '') ?></div>
      </div>
      <span class="pill"><?= View::e($e['workflow_status']) ?></span>
    </a></li>
  <?php endforeach; ?>
  </ul>
<?php endif; ?>

<section class="panel">
  <h3 class="section-title">Recent sync runs</h3>
  <?php if (!$runs): ?><p class="muted">None yet.</p><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Started</th><th>Status</th><th>Seen</th><th>New</th><th>Updated</th><th>Skipped</th><th>Error</th></tr></thead>
    <tbody><?php foreach ($runs as $r): ?>
      <tr><td><?= View::dt($r['started_at']) ?></td><td><span class="pill s-<?= $r['status'] === 'success' ? 'connected' : ($r['status'] === 'running' ? 'info' : 'error') ?>"><?= View::e($r['status']) ?></span></td>
      <td><?= (int) $r['seen_count'] ?></td><td><?= (int) $r['new_count'] ?></td><td><?= (int) $r['updated_count'] ?></td><td><?= (int) $r['skipped_count'] ?></td><td class="muted small"><?= View::e($r['error_message'] ?? '') ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
  <h3 class="section-title">Worker activity</h3>
  <?php if (!$recentCommands): ?><p class="muted">No commands yet.</p><?php else: ?>
  <ul class="list compact"><?php foreach ($recentCommands as $c): ?>
    <li class="list-row"><code class="grow"><?= View::e(str_replace('_', ' ', $c['type'])) ?></code><span class="muted small"><?= View::e(mb_substr((string) ($c['result_message'] ?? ''), 0, 160)) ?></span><span class="pill s-<?= $c['status'] === 'succeeded' ? 'connected' : (in_array($c['status'], ['failed']) ? 'error' : 'info') ?>"><?= View::e($c['status']) ?></span><span class="muted small"><?= View::dt($c['created_at']) ?></span></li>
  <?php endforeach; ?></ul>
  <?php endif; ?>
</section>
