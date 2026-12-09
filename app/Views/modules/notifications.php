<?php use App\Core\Csrf; use App\Core\View; ?>
<div class="toolbar">
  <div class="segmented">
    <a href="/notifications" class="<?= $filter === 'all' ? 'on' : '' ?>">All</a>
    <a href="/notifications?filter=unread" class="<?= $filter === 'unread' ? 'on' : '' ?>">Unread</a>
  </div>
  <?php if ($rows): ?>
  <form method="post" action="/notifications/read-all"><?= Csrf::field() ?><button class="btn" type="submit">Mark all as read</button></form>
  <?php endif; ?>
</div>
<?php if (!$rows): ?>
  <div class="empty"><h2>No notifications</h2><p class="muted">Alerts about emails, drafts, meetings, tasks and renewals will appear here as those modules come online.</p></div>
<?php else: ?>
  <ul class="list">
  <?php foreach ($rows as $n): ?>
    <li class="list-row<?= $n['read_at'] ? '' : ' unread' ?>">
      <span class="status-dot s-<?= View::e($n['severity']) ?>"></span>
      <div class="grow">
        <strong><?= View::e($n['title']) ?></strong>
        <?php if ($n['body']): ?><div class="muted small"><?= View::e($n['body']) ?></div><?php endif; ?>
        <div class="muted small"><?= View::dt($n['created_at']) ?></div>
      </div>
      <?php if ($n['link']): ?><a class="btn sm" href="<?= View::e($n['link']) ?>">Open</a><?php endif; ?>
      <?php if (!$n['read_at']): ?>
        <form method="post" action="/notifications/<?= (int) $n['id'] ?>/read"><?= Csrf::field() ?><button class="btn sm ghost" type="submit">Mark read</button></form>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
<?php endif; ?>
