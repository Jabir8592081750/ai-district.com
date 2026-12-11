<?php use App\Core\View;
$tabs = ['review' => 'Ready for review', 'approved' => 'Approved', 'saved' => 'Saved to Outlook Drafts', 'failed' => 'Draft failed', 'rejected' => 'Rejected']; ?>
<p class="muted">Suggested replies for emails you mark with the Working category in Outlook. Nothing is ever sent: an approved reply is saved as a draft in your Outlook Drafts folder, and you send it yourself.</p>
<div class="toolbar"><div class="segmented">
  <?php foreach ($tabs as $k => $l): ?><a href="/replies?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= View::e($l) ?> (<?= (int) $counts[$k] ?>)</a><?php endforeach; ?>
</div></div>
<?php if (!$rows): ?>
  <div class="empty"><h2>Nothing here</h2><p class="muted"><?= $tab === 'review' ? 'When an email with the Working category needs a reply, a suggestion appears here.' : 'No replies in this list.' ?></p></div>
<?php else: ?>
<ul class="list">
  <?php foreach ($rows as $r): ?>
  <li><a class="list-row email-row" href="/replies/<?= (int) $r['id'] ?>">
    <div class="grow">
      <div class="subject"><?= View::e($r['subject'] ?: '(no subject)') ?><?php if ($r['priority'] && in_array($r['priority'], ['High', 'Urgent'], true)): ?> <span class="tag"><?= View::e($r['priority']) ?></span><?php endif; ?></div>
      <div class="muted small"><?= View::e($r['sender_name'] ?: $r['sender_email']) ?><?= $r['client'] ? ' · ' . View::e($r['client']) : '' ?> · received <?= View::dt($r['received_at']) ?> · version <?= (int) $r['version'] ?></div>
      <div class="muted small preview"><?= View::e($r['excerpt']) ?></div>
      <?php if ($r['failure_reason']): ?><div class="text-error small"><?= View::e($r['failure_reason']) ?></div><?php endif; ?>
    </div>
    <span class="pill"><?= View::e($r['status']) ?></span>
  </a></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>
