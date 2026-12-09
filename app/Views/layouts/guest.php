<?php
use App\Core\Session;
use App\Core\View;

$success = Session::flash('success');
$error = Session::flash('error');
?><!DOCTYPE html>
<html lang="en" data-theme="system">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0a0a0a">
<title><?= View::e($title ?? 'AI District') ?> · AI District</title>
<link rel="stylesheet" href="/assets/app.css?v=1">
<link rel="icon" href="/assets/logo.svg" type="image/svg+xml">
<script src="/assets/app.js?v=1" defer></script>
</head>
<body class="guest">
<div class="guest-wrap">
  <div class="guest-hero" aria-hidden="true">
    <div class="glow"></div>
    <div class="hero-copy">
      <img src="/assets/logo.svg" alt="" width="44" height="44">
      <h2>AI District</h2>
      <p>MSP operations, with Sheikha as your AI assistant.</p>
    </div>
  </div>
  <div class="guest-panel">
    <div class="card auth-card">
      <?php if ($success): ?><div class="alert success" role="status"><?= View::e($success) ?></div><?php endif; ?>
      <?php if ($error): ?><div class="alert error" role="alert"><?= View::e($error) ?></div><?php endif; ?>
      <?= $content ?>
    </div>
  </div>
</div>
</body>
</html>
