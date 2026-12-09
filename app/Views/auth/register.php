<?php use App\Core\Csrf; ?>
<h1 class="auth-title">Create account</h1>
<p class="muted">We'll send a link to verify your email.</p>
<form method="post" action="/register" class="form">
  <?= Csrf::field() ?>
  <label>Name<input type="text" name="name" required maxlength="120" autocomplete="name"></label>
  <label>Email<input type="email" name="email" required autocomplete="email"></label>
  <label>Password<input type="password" name="password" required minlength="12" autocomplete="new-password"><small class="muted">At least 12 characters, with letters and numbers.</small></label>
  <label>Confirm password<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>
  <button class="btn primary block" type="submit">Create account</button>
</form>
<div class="auth-links"><a href="/login">Back to sign in</a></div>
