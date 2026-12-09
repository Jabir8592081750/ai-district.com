<?php use App\Core\Csrf; use App\Core\Session; use App\Core\View; ?>
<h1 class="auth-title">Sign in</h1>
<p class="muted">Welcome back to AI District.</p>
<form method="post" action="/login" class="form">
  <?= Csrf::field() ?>
  <label>Email<input type="email" name="email" required autocomplete="username" value="<?= View::e(Session::flash('old_email') ?? '') ?>" autofocus></label>
  <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
  <button class="btn primary block" type="submit">Sign in</button>
</form>
<div class="auth-links">
  <a href="/forgot-password">Forgot password?</a>
  <?php if ($registration): ?><a href="/register">Create an account</a><?php endif; ?>
</div>
