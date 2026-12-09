<?php use App\Core\Auth; use App\Core\Csrf; use App\Core\View;
$excluded = implode(', ', json_decode($settings['inbox_excluded_folders'] ?? '[]', true) ?: []);
?>
<div class="tabs" role="tablist">
  <a href="#profile" class="tab">Profile</a>
  <a href="#security" class="tab">Security</a>
  <a href="#inbox" class="tab">Inbox Intelligence</a>
  <?php if ($system): ?><a href="#worker" class="tab">Outlook worker</a><a href="#system" class="tab">System</a><?php endif; ?>
</div>

<section class="panel" id="profile">
  <h3 class="section-title">Profile</h3>
  <form method="post" action="/settings/profile" class="form two-col">
    <?= Csrf::field() ?>
    <label>Name<input type="text" name="name" value="<?= View::e($u['name']) ?>" required maxlength="120"></label>
    <label>Email<input type="email" value="<?= View::e($u['email']) ?>" disabled></label>
    <label>Theme
      <select name="theme">
        <?php foreach (['system' => 'Match system', 'light' => 'Light', 'dark' => 'Dark'] as $v => $l): ?>
          <option value="<?= $v ?>"<?= $u['theme'] === $v ? ' selected' : '' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Time zone<input type="text" value="Asia/Dubai (UAE)" disabled></label>
    <div><button class="btn primary" type="submit">Save profile</button></div>
  </form>
</section>

<section class="panel" id="security">
  <h3 class="section-title">Change password</h3>
  <form method="post" action="/settings/password" class="form two-col">
    <?= Csrf::field() ?>
    <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <span></span>
    <label>New password<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>
    <label>Confirm new password<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>
    <div><button class="btn primary" type="submit">Change password</button></div>
  </form>

  <h3 class="section-title">Active sessions</h3>
  <ul class="list">
    <?php foreach ($sessions as $s): ?>
      <li class="list-row">
        <div class="grow">
          <strong><?= View::e(substr((string) $s['user_agent'], 0, 80) ?: 'Unknown device') ?></strong>
          <div class="muted small">IP <?= View::e($s['ip_address']) ?> · signed in <?= View::dt($s['created_at']) ?> · last active <?= View::dt($s['last_seen_at']) ?></div>
        </div>
        <?php if ($s['id'] === $currentSession): ?>
          <span class="pill s-connected">This device</span>
        <?php else: ?>
          <form method="post" action="/settings/sessions/revoke"><?= Csrf::field() ?><input type="hidden" name="session" value="<?= View::e($s['id']) ?>"><button class="btn sm" type="submit">Sign out</button></form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>

<section class="panel" id="inbox">
  <h3 class="section-title">Inbox Intelligence</h3>
  <p class="muted small">These settings are stored now and used when the Outlook integration arrives in Phases 2 and 3. Only the main Inbox is analysed; the folders below are always excluded.</p>
  <?php if (Auth::can('settings', 'manage')): ?>
  <form method="post" action="/settings/inbox" class="form two-col">
    <?= Csrf::field() ?>
    <label>Excluded Inbox subfolders<input type="text" name="excluded_folders" value="<?= View::e($excluded) ?>"><small class="muted">Comma separated, e.g. 3CX, RMM</small></label>
    <label>Daily report time (Asia/Dubai)<input type="time" name="report_time" value="<?= View::e($settings['daily_inbox_report_time'] ?? '19:30') ?>" required></label>
    <label>Outlook category to monitor<input type="text" name="working_category" value="<?= View::e($settings['working_category_name'] ?? 'Working') ?>" maxlength="60"></label>
    <span></span>
    <div><button class="btn primary" type="submit">Save inbox settings</button></div>
  </form>
  <?php else: ?>
  <dl class="kv">
    <dt>Excluded subfolders</dt><dd><?= View::e($excluded ?: 'None') ?></dd>
    <dt>Daily report time</dt><dd><?= View::e($settings['daily_inbox_report_time'] ?? '19:30') ?> Dubai</dd>
    <dt>Monitored category</dt><dd><?= View::e($settings['working_category_name'] ?? 'Working') ?></dd>
  </dl>
  <?php endif; ?>
</section>

<?php if ($system): ?>
<section class="panel" id="worker">
  <h3 class="section-title">Outlook browser worker</h3>
  <p class="muted small">The worker is a separate machine that runs a visible Outlook Web browser you sign in to yourself. It reads your root Inbox and, from Phase 3, saves drafts. It never clicks Send and never receives database credentials.</p>
  <?php if ($newWorkerToken): ?>
    <div class="alert success">
      <strong>Pairing token (shown once):</strong>
      <div><code class="token"><?= View::e($newWorkerToken) ?></code></div>
      <div class="small">Put this in the worker's <code>AID_WORKER_TOKEN</code> setting. Store it like a password. If it's lost, revoke it and pair again.</div>
    </div>
  <?php endif; ?>
  <?php if ($workers): ?>
  <ul class="list compact">
    <?php foreach ($workers as $w): $online = !$w['revoked_at'] && $w['last_seen_at'] && strtotime($w['last_seen_at'] . ' UTC') > time() - 180; ?>
      <li class="list-row">
        <span class="status-dot s-<?= $w['revoked_at'] ? 'error' : ($online ? 'connected' : 'disconnected') ?>"></span>
        <div class="grow"><strong><?= View::e($w['name']) ?></strong> <span class="muted small">token …<?= View::e($w['token_hint']) ?></span>
          <div class="muted small"><?= $w['revoked_at'] ? 'Revoked ' . View::dt($w['revoked_at']) : ($w['last_seen_at'] ? 'Last seen ' . View::dt($w['last_seen_at']) . ($w['version'] ? ' · v' . View::e($w['version']) : '') : 'Never connected') ?></div></div>
        <?php if (!$w['revoked_at']): ?>
          <form method="post" action="/settings/workers/revoke"><?= Csrf::field() ?><input type="hidden" name="worker_id" value="<?= (int) $w['id'] ?>"><button class="btn sm danger" type="submit">Revoke</button></form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <form method="post" action="/settings/workers" class="form two-col">
    <?= Csrf::field() ?>
    <label>Worker name<input type="text" name="worker_name" value="Outlook worker" maxlength="80"></label>
    <div class="align-end"><button class="btn primary" type="submit">Pair a new worker</button></div>
  </form>
  <form method="post" action="/settings/worker-view" class="form two-col">
    <?= Csrf::field() ?>
    <label>Worker screen address<input type="url" name="worker_view_url" placeholder="https://worker.ai-district.com" value="<?= View::e($settings['worker_view_url'] ?? '') ?>"><small class="muted">Where you watch and use the worker's browser to sign in to Microsoft.</small></label>
    <div class="align-end"><button class="btn" type="submit">Save address</button></div>
  </form>
</section>
<?php endif; ?>

<?php if ($system): $iso = $system['isolation']; ?>
<section class="panel" id="system">
  <h3 class="section-title">System</h3>
  <dl class="kv">
    <dt>PHP</dt><dd><?= View::e($system['php']) ?></dd>
    <dt>Database server</dt><dd><?= View::e($system['db_version']) ?></dd>
    <dt>App time zone</dt><dd><?= View::e($system['app_tz']) ?> (server default: <?= View::e($system['server_tz']) ?>)</dd>
    <dt>Memory limit</dt><dd><?= View::e($system['memory_limit']) ?></dd>
    <dt>Max execution time</dt><dd><?= View::e($system['max_execution_time']) ?>s</dd>
    <dt>Upload limit</dt><dd><?= View::e($system['upload_max_filesize']) ?> (post <?= View::e($system['post_max_size']) ?>)</dd>
  </dl>
  <h3 class="section-title">Database isolation</h3>
  <div class="health-row">
    <span class="status-dot s-<?= $iso['ok'] ? 'connected' : 'error' ?>"></span>
    <div><strong><?= $iso['ok'] ? 'Isolated' : 'Problem found' ?></strong>
      <div class="muted small">Connected to <code><?= View::e($iso['database']) ?></code>. Databases this user can see: <?= View::e(implode(', ', $iso['visible'])) ?></div>
      <?php foreach ($iso['problems'] as $p): ?><div class="text-error small"><?= View::e($p) ?></div><?php endforeach; ?>
    </div>
  </div>
  <h3 class="section-title">Applied migrations</h3>
  <ul class="list compact">
    <?php foreach ($system['migrations'] as $m): ?><li class="list-row"><code class="grow"><?= View::e($m['migration']) ?></code><span class="muted small"><?= View::dt($m['applied_at']) ?></span></li><?php endforeach; ?>
  </ul>
  <?php if ($system['pending']): ?>
    <p class="muted small"><?= count($system['pending']) ?> pending: <?= View::e(implode(', ', $system['pending'])) ?></p>
    <form method="post" action="/settings/migrate"><?= Csrf::field() ?><button class="btn primary" type="submit">Run pending migrations</button></form>
  <?php else: ?>
    <p class="muted small">Database schema is up to date.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
