<?php use App\Core\Auth; use App\Core\Csrf; use App\Core\View; $canManage = Auth::can('user_management', 'manage'); ?>
<p><a href="/users" class="muted">← All users</a></p>
<section class="panel">
  <h3 class="section-title">Account</h3>
  <dl class="kv">
    <dt>Email</dt><dd><?= View::e($u['email']) ?></dd>
    <dt>Email verified</dt><dd><?= $u['email_verified_at'] ? View::dt($u['email_verified_at']) : 'Not yet' ?></dd>
    <dt>Created</dt><dd><?= View::dt($u['created_at']) ?></dd>
    <dt>Last sign-in</dt><dd><?= View::dt($u['last_login_at']) ?></dd>
  </dl>
  <?php if ($canManage): ?>
  <form method="post" action="/users/<?= (int) $u['id'] ?>" class="form two-col">
    <?= Csrf::field() ?>
    <label>Role<select name="role"><option value="user"<?= $u['role'] === 'user' ? ' selected' : '' ?>>Standard user</option><option value="admin"<?= $u['role'] === 'admin' ? ' selected' : '' ?>>Administrator</option></select></label>
    <label>Status<select name="status"><option value="active"<?= $u['status'] === 'active' ? ' selected' : '' ?>>Active</option><option value="disabled"<?= $u['status'] === 'disabled' ? ' selected' : '' ?>>Disabled</option></select></label>
    <div><button class="btn primary" type="submit">Save access</button></div>
  </form>
  <div class="row-actions">
    <?php if (!$u['email_verified_at']): ?>
      <form method="post" action="/users/<?= (int) $u['id'] ?>/resend"><?= Csrf::field() ?><button class="btn" type="submit">Resend verification</button></form>
      <form method="post" action="/users/<?= (int) $u['id'] ?>/verify"><?= Csrf::field() ?><button class="btn" type="submit">Mark verified</button></form>
    <?php endif; ?>
    <form method="post" action="/users/<?= (int) $u['id'] ?>/sessions/revoke"><?= Csrf::field() ?><button class="btn danger" type="submit">Sign out all sessions (<?= count($sessions) ?>)</button></form>
  </div>
  <?php endif; ?>
</section>

<section class="panel">
  <h3 class="section-title">Module permissions</h3>
  <?php if ($u['role'] === 'admin'): ?>
    <p class="muted">Administrators can use every module.</p>
  <?php else: ?>
  <form method="post" action="/users/<?= (int) $u['id'] ?>/permissions">
    <?= Csrf::field() ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Module</th><th>Role default</th><th>Override</th></tr></thead>
      <tbody>
      <?php foreach ($modules as $key => $m):
        $d = $roleDefaults[$key] ?? ['can_view' => 0, 'can_manage' => 0];
        $dl = $d['can_manage'] ? 'Manage' : ($d['can_view'] ? 'View' : 'No access');
        $o = $perms[$key] ?? null;
        $cur = $o === null ? 'default' : ($o['can_manage'] ? 'manage' : ($o['can_view'] ? 'view' : 'none')); ?>
        <tr>
          <td><?= View::e($m['label']) ?></td>
          <td class="muted"><?= $dl ?></td>
          <td><select name="perm[<?= View::e($key) ?>]"<?= $canManage ? '' : ' disabled' ?>>
            <?php foreach (['default' => 'Use role default', 'none' => 'No access', 'view' => 'View', 'manage' => 'Manage'] as $v => $l): ?>
              <option value="<?= $v ?>"<?= $cur === $v ? ' selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if ($canManage): ?><button class="btn primary" type="submit">Save permissions</button><?php endif; ?>
  </form>
  <?php endif; ?>
</section>

<section class="panel">
  <h3 class="section-title">Recent activity</h3>
  <?php if (!$activity): ?><p class="muted">No activity recorded yet.</p><?php else: ?>
  <ul class="list compact">
    <?php foreach ($activity as $a): ?>
      <li class="list-row"><code class="grow"><?= View::e($a['action']) ?></code><span class="muted small"><?= View::e($a['ip_address']) ?></span><span class="muted small"><?= View::dt($a['created_at']) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
