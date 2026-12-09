<?php use App\Core\Csrf; use App\Core\View; ?>
<h1 class="auth-title">Set up AI District</h1>
<?php if ($state['error']): ?>
  <div class="alert error"><?= View::e($state['error']) ?></div>
  <p class="muted">Check the DB_* values in <code>.env</code>. They must point to the dedicated AI District database.</p>
<?php elseif ($state['locked']): ?>
  <p class="muted">Setup is complete, or SETUP_ADMIN_EMAIL is not set in .env. <a href="/login">Go to sign in</a>.</p>
<?php else: ?>
  <p class="muted">This prepares the database<?= $state['pending'] ? ' (' . count($state['pending']) . ' pending migrations)' : '' ?> and creates the administrator account for <strong><?= View::e($state['email']) ?></strong>.</p>
  <p class="muted small">No password is entered here. A one-time link to choose your password is sent to that mailbox.</p>
  <form method="post" action="/setup" class="form">
    <?= Csrf::field() ?>
    <label>Your name<input type="text" name="name" required maxlength="120" autofocus></label>
    <button class="btn primary block" type="submit">Create administrator</button>
  </form>
<?php endif; ?>
