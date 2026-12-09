<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Controllers\NotificationController;

$me = Auth::user();
$current = Request::path();
$unread = $me ? NotificationController::unreadCount() : 0;
$success = Session::flash('success');
$error = Session::flash('error');
?><!DOCTYPE html>
<html lang="en" data-theme="<?= View::e($me['theme'] ?? 'system') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= View::e(Csrf::token()) ?>">
<meta name="theme-color" content="#0a0a0a">
<title><?= View::e($title ?? 'AI District') ?> · AI District</title>
<link rel="stylesheet" href="/assets/app.css?v=1">
<link rel="icon" href="/assets/logo.svg" type="image/svg+xml">
<script src="/assets/app.js?v=1" defer></script>
</head>
<body class="app">
<aside class="sidebar" id="sidebar" aria-label="Main navigation">
  <a class="brand" href="/">
    <img src="/assets/logo.svg" alt="" width="28" height="28">
    <span>AI District</span>
  </a>
  <nav>
    <?php foreach (Modules::nav() as $group => $items): ?>
      <div class="nav-group">
        <div class="nav-label"><?= View::e($group) ?></div>
        <?php foreach ($items as $key => $m):
            $active = $m['path'] === '/' ? $current === '/' : ($current === $m['path'] || str_starts_with($current, $m['path'] . '/'));
            if ($key === 'meetings' && str_starts_with($current, '/meetings/history')) { $active = false; } ?>
          <a href="<?= View::e($m['path']) ?>" class="nav-item<?= $active ? ' active' : '' ?><?= Modules::built($key) ? '' : ' upcoming' ?>">
            <?= Icon::svg($m['icon']) ?>
            <span><?= View::e($m['label']) ?></span>
            <?php if ($key === 'notifications' && $unread): ?><span class="badge"><?= $unread ?></span><?php endif; ?>
            <?php if (!Modules::built($key)): ?><span class="phase">P<?= (int) $m['phase'] ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </nav>
</aside>
<div class="scrim" id="scrim" hidden></div>
<div class="main">
  <header class="topbar">
    <button class="icon-btn only-mobile" id="nav-toggle" type="button" aria-label="Open navigation" aria-controls="sidebar" aria-expanded="false"><?= Icon::svg('menu') ?></button>
    <h1 class="page-title"><?= View::e($title ?? '') ?></h1>
    <div class="topbar-actions">
      <button class="icon-btn" id="theme-toggle" type="button" aria-label="Switch colour theme" title="Switch theme"><?= Icon::svg('sun', 'icon i-sun') ?><?= Icon::svg('moon', 'icon i-moon') ?></button>
      <a class="icon-btn" href="/notifications" aria-label="Notifications<?= $unread ? " ({$unread} unread)" : '' ?>"><?= Icon::svg('bell') ?><?php if ($unread): ?><span class="dot"></span><?php endif; ?></a>
      <div class="user-chip">
        <span class="avatar" aria-hidden="true"><?= View::e(mb_strtoupper(mb_substr($me['name'] ?? '?', 0, 1))) ?></span>
        <span class="user-name only-desktop"><?= View::e($me['name'] ?? '') ?></span>
      </div>
      <form method="post" action="/logout"><?= Csrf::field() ?><button class="icon-btn" type="submit" aria-label="Sign out" title="Sign out"><?= Icon::svg('logout') ?></button></form>
    </div>
  </header>
  <main class="content">
    <?php if ($success): ?><div class="alert success" role="status"><?= View::e($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert error" role="alert"><?= View::e($error) ?></div><?php endif; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
