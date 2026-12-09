<?php use App\Core\Csrf; ?>
<h1 class="auth-title">Reset password</h1>
<p class="muted">Enter your email and we'll send a reset link.</p>
<form method="post" action="/forgot-password" class="form">
  <?= Csrf::field() ?>
  <label>Email<input type="email" name="email" required autocomplete="email" autofocus></label>
  <button class="btn primary block" type="submit">Send reset link</button>
</form>
<div class="auth-links"><a href="/login">Back to sign in</a></div>
