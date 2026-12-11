<?php use App\Core\View; ?>
<section class="hero-card">
  <div>
    <p class="eyebrow"><?= View::e((new DateTimeImmutable('now', new DateTimeZone('Asia/Dubai')))->format('l, j F Y · H:i')) ?> Dubai</p>
    <h2>Good <?php $h = (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Dubai')))->format('G'); echo $h < 12 ? 'morning' : ($h < 17 ? 'afternoon' : 'evening'); ?>, <?= View::e(explode(' ', $user['name'])[0]) ?>.</h2>
    <p class="muted">Every figure below comes from live AI District data. Modules that aren't built yet say so instead of showing a number.</p>
  </div>
</section>

<?php if (!empty($report)): $t = $report['totals']; ?>
<section class="panel">
  <h3 class="section-title">Daily Inbox Overview · <?= View::e((new DateTimeImmutable($report['report_date']))->format('j M Y')) ?>
    <span class="pill s-<?= $report['status'] === 'complete' ? 'connected' : 'error' ?>"><?= View::e($report['status']) ?></span></h3>
  <p><?= View::e($report['summary_text']) ?> <a href="/reports/<?= View::e($report['report_date']) ?>">Open report</a></p>
  <?php foreach (array_slice($report['failures'], 0, 3) as $f): ?><div class="text-error small"><?= View::e($f) ?></div><?php endforeach; ?>
</section>
<?php endif; ?>

<section class="panel">
  <h3 class="section-title">System health</h3>
  <div class="health-list">
    <?php foreach ($health as $h): ?>
      <div class="health-row">
        <span class="status-dot s-<?= View::e($h['status']) ?>" aria-hidden="true"></span>
        <div><strong><?= View::e($h['label']) ?></strong><div class="muted small"><?= View::e($h['detail']) ?></div></div>
        <span class="pill s-<?= View::e($h['status']) ?>"><?= View::e(str_replace('_', ' ', $h['status'])) ?></span>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<?php foreach ($sections as $name => $metrics): ?>
<section>
  <h3 class="section-title"><?= View::e($name) ?></h3>
  <div class="metric-grid">
    <?php foreach ($metrics as $m): $tag = $m['href'] ? 'a' : 'div'; ?>
      <<?= $tag ?> class="metric <?= View::e($m['state']) ?>"<?= $m['href'] ? ' href="' . View::e($m['href']) . '"' : '' ?>>
        <span class="metric-label"><?= View::e($m['label']) ?></span>
        <?php if ($m['state'] === 'ok'): ?>
          <span class="metric-value"><?= number_format($m['value']) ?></span>
        <?php else: ?>
          <span class="metric-value na">—</span>
          <span class="metric-note"><?= View::e($m['note']) ?></span>
        <?php endif; ?>
      </<?= $tag ?>>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
