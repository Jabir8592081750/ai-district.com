<?php use App\Core\View; ?>
<p><a href="/emails" class="muted">← Work Emails</a></p>
<section class="panel">
  <dl class="kv">
    <dt>From</dt><dd><?= View::e(trim(($e['sender_name'] ?? '') . ($e['sender_email'] ? ' <' . $e['sender_email'] . '>' : '')) ?: 'Unknown') ?></dd>
    <dt>To</dt><dd><?= View::e($e['recipients'] ?? '—') ?></dd>
    <dt>Received</dt><dd><?= View::dt($e['received_at']) ?> (Dubai)</dd>
    <dt>Folder</dt><dd><?= View::e($e['folder']) ?></dd>
    <dt>Categories</dt><dd><?= View::e($e['categories'] ?? 'None') ?></dd>
    <dt>Status</dt><dd><span class="pill"><?= View::e($e['workflow_status']) ?></span><?php if ($e['failure_reason']): ?> <span class="text-error small"><?= View::e($e['failure_reason']) ?></span><?php endif; ?></dd>
    <dt>First seen</dt><dd><?= View::dt($e['first_seen_at']) ?> · last seen <?= View::dt($e['last_seen_at']) ?></dd>
  </dl>
  <h3 class="section-title">Message</h3>
  <?php if ($e['body_text']): ?>
    <div class="email-body"><?= View::e($e['body_text']) ?></div>
  <?php else: ?>
    <p class="muted">Only the preview has been read so far: <?= View::e($e['preview'] ?? '') ?></p>
  <?php endif; ?>
</section>
<section class="panel">
  <h3 class="section-title">History</h3>
  <?php if (!$events): ?><p class="muted">No events.</p><?php else: ?>
  <ul class="list compact"><?php foreach ($events as $ev): ?>
    <li class="list-row"><code class="grow"><?= View::e($ev['event']) ?></code><span class="muted small"><?= View::dt($ev['created_at']) ?></span></li>
  <?php endforeach; ?></ul>
  <?php endif; ?>
</section>
