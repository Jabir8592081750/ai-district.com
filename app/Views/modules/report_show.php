<?php use App\Core\Csrf; use App\Core\View; use App\Services\DailyReport; ?>
<p><a href="/reports" class="muted">← Reports</a></p>
<section class="panel">
  <h3 class="section-title"><?= View::e((new DateTimeImmutable($r['report_date']))->format('l j F Y')) ?>
    <span class="pill s-<?= $r['status'] === 'complete' ? 'connected' : 'error' ?>"><?= View::e($r['status']) ?></span></h3>
  <p class="muted small">Generated <?= View::dt($r['generated_at']) ?> Dubai. <?= View::e($r['summary_text']) ?></p>
  <div class="row-actions">
    <a class="btn" href="/reports/<?= View::e($r['report_date']) ?>/pdf">Download PDF</a>
    <a class="btn" href="/reports/<?= View::e($r['report_date']) ?>/xlsx">Download Excel</a>
    <?php if ($canManage && $r['report_date'] === (new DateTimeImmutable('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d')): ?>
      <form method="post" action="/reports/generate"><?= Csrf::field() ?><button class="btn" type="submit">Refresh now</button></form>
    <?php endif; ?>
  </div>
  <?php if ($r['failures']): ?>
    <div class="alert error"><strong>This report is incomplete:</strong>
      <ul><?php foreach ($r['failures'] as $f): ?><li><?= View::e($f) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
</section>
<section>
  <div class="metric-grid">
  <?php foreach (DailyReport::TOTAL_LABELS as $k => $label): ?>
    <div class="metric ok"><span class="metric-label"><?= View::e($label) ?></span><span class="metric-value"><?= number_format((int) ($r['totals'][$k] ?? 0)) ?></span></div>
  <?php endforeach; ?>
  </div>
</section>
<section class="panel">
  <h3 class="section-title">Important emails (<?= count($r['items']) ?>)</h3>
  <?php if (!$r['items']): ?><p class="muted">None.</p><?php else: ?>
  <ul class="list"><?php foreach ($r['items'] as $i): ?>
    <li><a class="list-row email-row" href="/emails/<?= (int) $i['id'] ?>"><div class="grow">
      <div class="subject"><?= View::e($i['subject'] ?: '(no subject)') ?> <span class="tag"><?= View::e($i['priority']) ?></span></div>
      <div class="muted small"><?= View::e($i['sender']) ?><?= $i['client'] ? ' · ' . View::e($i['client']) : '' ?> · <?= View::e($i['category']) ?></div>
      <div class="small"><?= View::e($i['summary']) ?></div>
      <?php if ($i['action']): ?><div class="small"><strong>Action:</strong> <?= View::e($i['action']) ?></div><?php endif; ?>
      <?php if ($i['next_step']): ?><div class="small"><strong>Next step:</strong> <?= View::e($i['next_step']) ?></div><?php endif; ?>
    </div><span class="pill"><?= View::e($i['status']) ?></span></a></li>
  <?php endforeach; ?></ul>
  <?php endif; ?>
</section>
