<?php use App\Core\Csrf; use App\Core\View; ?>
<p class="muted">Emails the assistant could not finish: analysis failures, unclear emails, and Outlook drafts that could not be saved. Each shows the real reason and what to do next.</p>
<?php if ($canManage && $rows): ?>
<form method="post" action="/unattended/retry-all" class="row-actions"><?= Csrf::field() ?><button class="btn" type="submit">Retry all analysis failures</button></form>
<?php endif; ?>
<?php if (!$rows): ?>
  <div class="empty"><h2>Nothing unattended</h2><p class="muted">Every email has been handled or is waiting in its normal place.</p></div>
<?php else: ?>
<ul class="list">
<?php foreach ($rows as $r): ?>
  <li class="list-row">
    <div class="grow">
      <a class="subject" href="/emails/<?= (int) $r['id'] ?>"><?= View::e($r['subject'] ?: '(no subject)') ?></a>
      <div class="muted small"><?= View::e($r['sender_name'] ?: $r['sender_email']) ?> · <?= View::dt($r['received_at']) ?></div>
      <div class="text-error small">Reason: <?= View::e($r['failure_reason'] ?: 'Not recorded') ?></div>
      <div class="small">Next step: <?= View::e($r['next_step']) ?></div>
    </div>
    <span class="pill s-error"><?= View::e($r['workflow_status']) ?></span>
    <?php if ($canManage): ?>
      <?php if ($r['reply_id']): ?><a class="btn sm" href="/replies/<?= (int) $r['reply_id'] ?>">Open reply</a><?php endif; ?>
      <form method="post" action="/unattended/<?= (int) $r['id'] ?>/retry"><?= Csrf::field() ?><button class="btn sm" type="submit">Retry</button></form>
      <form method="post" action="/unattended/<?= (int) $r['id'] ?>/dismiss"><?= Csrf::field() ?><button class="btn sm" type="submit">Mark handled</button></form>
    <?php endif; ?>
  </li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<?php if ($syncFailures): ?>
<section class="panel"><h3 class="section-title">Inbox sync problems (last 2 days)</h3>
<ul class="list compact"><?php foreach ($syncFailures as $s): ?>
  <li class="list-row"><span class="grow small"><?= View::e($s['error_message'] ?: 'No detail') ?></span><span class="pill s-error"><?= View::e($s['status']) ?></span><span class="muted small"><?= View::dt($s['started_at']) ?></span></li>
<?php endforeach; ?></ul></section>
<?php endif; ?>
