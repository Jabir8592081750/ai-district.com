<?php use App\Core\Auth; use App\Core\Csrf; use App\Core\View; ?>
<?php if (Auth::can('user_management', 'manage')): ?>
<details class="panel">
  <summary class="btn primary">Add user</summary>
  <form method="post" action="/users" class="form two-col">
    <?= Csrf::field() ?>
    <label>Name<input type="text" name="name" required maxlength="120"></label>
    <label>Email<input type="email" name="email" required></label>
    <label>Temporary password<input type="password" name="password" required minlength="12" autocomplete="new-password"><small class="muted">Share it securely. They can change it in Settings.</small></label>
    <label>Role<select name="role"><option value="user">Standard user</option><option value="admin">Administrator</option></select></label>
    <div><button class="btn primary" type="submit">Create user</button></div>
  </form>
</details>
<?php endif; ?>
<div class="table-wrap">
<table class="table">
  <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last sign-in</th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr>
      <td><a href="/users/<?= (int) $u['id'] ?>"><?= View::e($u['name']) ?></a></td>
      <td><?= View::e($u['email']) ?><?php if (!$u['email_verified_at']): ?> <span class="pill s-warning">unverified</span><?php endif; ?></td>
      <td><?= $u['role'] === 'admin' ? 'Administrator' : 'Standard' ?></td>
      <td><span class="pill s-<?= $u['status'] === 'active' ? 'connected' : 'error' ?>"><?= View::e($u['status']) ?></span></td>
      <td><?= View::dt($u['last_login_at']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
