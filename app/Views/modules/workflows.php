<?php use App\Core\View; ?>
<div class="toolbar">
  <div class="segmented">
    <?php foreach (['' => 'All', 'email' => 'Emails', 'worker' => 'Outlook helper', 'job' => 'Scheduled jobs'] as $k => $l): ?>
      <a href="/workflows<?= $k ? '?type=' . $k : '' ?>" class="<?= $type === $k ? 'on' : '' ?>"><?= View::e($l) ?></a>
    <?php endforeach; ?>
  </div>
  <form class="search-form" method="get" action="/workflows">
    <?php if ($type): ?><input type="hidden" name="type" value="<?= View::e($type) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= View::e($q) ?>" placeholder="Search subject or step"><button class="btn" type="submit">Search</button>
  </form>
</div>
<?php if (!$rows): ?><div class="empty"><h2>No history yet</h2></div><?php else: ?>
<div class="table-wrap"><table class="table">
  <thead><tr><th>When (Dubai)</th><th>Type</th><th>Step</th><th>Email</th><th>Detail</th></tr></thead>
  <tbody><?php foreach ($rows as $r): ?>
    <tr><td><?= View::dt($r['at']) ?></td><td><?= View::e($r['kind']) ?></td><td><code><?= View::e($r['what']) ?></code></td>
      <td><?= $r['link_id'] ? '<a href="/emails/' . (int) $r['link_id'] . '">' . View::e(mb_substr((string) $r['subject'], 0, 60) ?: '(no subject)') . '</a>' : '' ?></td>
      <td class="muted small wrap"><?= View::e(mb_substr((string) $r['detail'], 0, 200)) ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
