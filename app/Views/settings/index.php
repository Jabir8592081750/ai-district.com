<?php use App\Core\Auth; use App\Core\Csrf; use App\Core\View;
$excluded = implode(', ', json_decode($settings['inbox_excluded_folders'] ?? '[]', true) ?: []);
?>
<div class="tabs" role="tablist">
  <a href="#profile" class="tab">Profile</a>
  <a href="#security" class="tab">Security</a>
  <a href="#inbox" class="tab">Inbox Intelligence</a>
  <?php if ($system): ?><a href="#ai" class="tab">AI providers</a><a href="#worker" class="tab">Outlook worker</a><a href="#system" class="tab">System</a><?php endif; ?>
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
  <p class="muted small">Only the main Inbox is read and analysed; the folders below are always excluded. The Daily Inbox Overview is created at the time below.</p>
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

<?php if ($system && $ai !== null): ?>
<section class="panel" id="ai">
  <h3 class="section-title">AI providers</h3>
  <p class="muted small">Sheikha uses these to analyse emails and suggest replies. Providers are tried in priority order (1 first); if one fails, the next one is used. Paste your API key yourself: it is stored encrypted and never shown again. Anthropic Claude is the default; <code>claude-opus-5-5</code> is the most capable, <code>claude-sonnet-5-5</code> and <code>claude-haiku-5-5</code> cost less.</p>
  <?php foreach (\App\Services\Ai::PROVIDERS as $key => $def): $row = $ai['providers'][$key] ?? null; ?>
  <form method="post" action="/settings/ai/<?= $key ?>" class="form two-col provider-form">
    <?= Csrf::field() ?>
    <div class="span-2"><strong><?= View::e($def['label']) ?></strong>
      <?php if ($row && $row['is_enabled']): ?><span class="pill s-connected">On</span><?php else: ?><span class="pill">Off</span><?php endif; ?>
      <?php if ($row && $row['has_key']): ?><span class="muted small">key …<?= View::e($row['key_hint'] ?? '????') ?></span><?php endif; ?>
      <?php if ($row && $row['last_ok_at']): ?><span class="muted small">· last worked <?= View::dt($row['last_ok_at']) ?></span><?php endif; ?>
      <?php if ($row && $row['last_error'] && (!$row['last_ok_at'] || $row['last_error_at'] > $row['last_ok_at'])): ?><div class="text-error small">Last error: <?= View::e($row['last_error']) ?></div><?php endif; ?>
    </div>
    <?php if (!empty($def['no_key'])): ?>
    <p class="muted small span-2">Free and private: the model runs on your own server, so emails never leave it. No key needed. Slower than Claude (a few minutes per email) and the replies are simpler.</p>
    <?php else: ?>
    <label>API key<input type="password" name="api_key" autocomplete="off" placeholder="<?= $row && $row['has_key'] ? 'Saved. Leave blank to keep it.' : 'Paste the key' ?>"></label>
    <?php endif; ?>
    <label>Model<input type="text" name="model" list="models-<?= $key ?>" value="<?= View::e($row['model'] ?? $def['default_model']) ?>" placeholder="Model name from the provider" maxlength="100">
      <datalist id="models-<?= $key ?>"><?php foreach ($def['models'] as $m): ?><option value="<?= View::e($m) ?>"><?php endforeach; ?></datalist></label>
    <label>Priority<input type="number" name="priority" min="1" max="99" value="<?= (int) ($row['priority'] ?? ($key === 'anthropic' ? 1 : 10)) ?>"></label>
    <label>Status<select name="enabled"><option value="1"<?= $row && $row['is_enabled'] ? ' selected' : '' ?>>On</option><option value="0"<?= !$row || !$row['is_enabled'] ? ' selected' : '' ?>>Off</option></select></label>
    <div class="row-actions span-2">
      <button class="btn primary" type="submit">Save</button>
      <?php if ($row && $row['has_key']): ?>
        <button class="btn" type="submit" formaction="/settings/ai/<?= $key ?>/test">Test connection</button>
        <?php if (empty($def['no_key'])): ?><label class="inline"><input type="checkbox" name="remove_key" value="1"> Remove saved key</label><?php endif; ?>
      <?php endif; ?>
    </div>
  </form>
  <?php endforeach; ?>

  <h3 class="section-title">Email analysis</h3>
  <form method="post" action="/settings/ai-options" class="form two-col">
    <?= Csrf::field() ?>
    <label>Analyse new emails automatically<select name="ai_analysis_enabled"><option value="1"<?= ($settings['ai_analysis_enabled'] ?? '1') === '1' ? ' selected' : '' ?>>Yes</option><option value="0"<?= ($settings['ai_analysis_enabled'] ?? '1') === '0' ? ' selected' : '' ?>>No (paused)</option></select></label>
    <label>Look back (days)<input type="number" name="ai_analysis_lookback_days" min="1" max="30" value="<?= (int) ($settings['ai_analysis_lookback_days'] ?? 3) ?>"><small class="muted">Older emails are not analysed automatically (saves cost). Working emails are always analysed.</small></label>
    <div><button class="btn primary" type="submit">Save</button></div>
  </form>

  <h3 class="section-title">Usage (last 30 days)</h3>
  <?php if (!$ai['usage']): ?><p class="muted">No AI calls yet.</p><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Provider</th><th>Model</th><th>Calls</th><th>Failed</th><th>Input tokens</th><th>Output tokens</th><th>Est. cost (USD)</th></tr></thead>
    <tbody><?php foreach ($ai['usage'] as $u): ?>
      <tr><td><?= View::e($u['provider']) ?></td><td><?= View::e($u['model']) ?></td><td><?= (int) $u['calls'] ?></td><td><?= (int) $u['failed'] ?></td>
        <td><?= number_format((int) $u['input_tokens']) ?></td><td><?= number_format((int) $u['output_tokens']) ?></td>
        <td><?= $u['cost'] !== null ? '$' . number_format((float) $u['cost'], 2) : '' ?><?= (int) $u['untracked'] ? ' <span class="muted small">(price not tracked for this model)</span>' : '' ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <p class="muted small">Costs are estimates from token counts and list prices; your provider's bill is authoritative.</p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($system): ?>
<section class="panel" id="worker">
  <h3 class="section-title">Outlook browser worker</h3>
  <p class="muted small">The worker is a separate machine that runs a visible Outlook Web browser you sign in to yourself. It reads your root Inbox and saves approved replies as drafts. It never clicks Send and never receives database credentials.</p>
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
