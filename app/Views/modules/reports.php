<?php use App\Core\Csrf; use App\Core\View; ?>
<p class="muted">The Daily Inbox Overview is created every day at <?= View::e($reportTime) ?> Dubai time. If something stopped it from seeing every email, it is marked incomplete and says why.</p>
<div class="toolbar">
  <form class="search-form" method="get" action="/reports"><input type="search" name="q" value="<?= View::e($q) ?>" placeholder="Search by date (2026-12) or text"><button class="btn" type="submit">Search</button></form>
  <?php if ($canManage): ?><form method="post" action="/reports/generate"><?= Csrf::field() ?><button class="btn primary" type="submit">Generate today's report now</button></form><?php endif; ?>
</div>
<?php if (!$rows): ?><div class="empty"><h2>No reports yet</h2><p class="muted">The first report appears after <?= View::e($reportTime) ?> today.</p></div><?php else: ?>
<ul class="list"><?php foreach ($rows as $r): ?>
  <li><a class="list-row" href="/reports/<?= View::e($r['report_date']) ?>">
    <div class="grow"><strong><?= View::e((new DateTimeImmutable($r['report_date']))->format('l j F Y')) ?></strong><div class="muted small"><?= View::e($r['summary_text']) ?></div></div>
    <span class="pill s-<?= $r['status'] === 'complete' ? 'connected' : 'error' ?>"><?= View::e($r['status']) ?></span>
  </a></li>
<?php endforeach; ?></ul>
<?php endif; ?>
