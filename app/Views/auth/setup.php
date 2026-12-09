<?php use App\Core\Csrf; use App\Core\View; ?>
<h1 class="auth-title">Set up AI District</h1>
<?php if ($state['error']): ?>
  <div class="alert error"><?= View::e($state['error']) ?></div>
  <p class="muted">Check the DB_* values in <code>.env</code>. They must point to the dedicated AI District database.</p>
<?php elseif ($state['locked']): ?>
  <p class="muted">Setup is complete or disabled. <a href="/login">Go to sign in</a>.</p>
<?php else: ?>
  <p class="muted">This runs the database migrations<?= $state['pending'] ? ' (' . count($state['pending']) . ' pending)' : '' ?> and creates the first administrator. You need the <code>SETUP_TOKEN</code> from <code>.env</code>.</p>
  <form method="post" action="/setup" class="form">
    <?= Csrf::field() ?>
    <label>Setup token<input type="password" name="setup_token" required autocomplete="off"></label>
    <label>Your name<input type="text" name="name" required maxlength="120"></label>
    <label>Email<input type="email" name="email" required></label>
    <label>Password<input type="password" name="password" required minlength="12" autocomplete="new-password"><small class="muted">At least 12 characters, with letters and numbers.</small></label>
    <label>Confirm password<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>
    <button class="btn primary block" type="submit">Create administrator</button>
  </form>
<?php endif; ?>
