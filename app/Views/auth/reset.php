<?php use App\Core\Csrf; use App\Core\View; ?>
<h1 class="auth-title">Choose a new password</h1>
<form method="post" action="/reset-password" class="form">
  <?= Csrf::field() ?>
  <input type="hidden" name="token" value="<?= View::e($token) ?>">
  <label>New password<input type="password" name="password" required minlength="12" autocomplete="new-password" autofocus><small class="muted">At least 12 characters, with letters and numbers.</small></label>
  <label>Confirm password<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>
  <button class="btn primary block" type="submit">Update password</button>
</form>
