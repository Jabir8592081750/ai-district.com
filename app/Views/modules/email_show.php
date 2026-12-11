<?php use App\Core\Csrf; use App\Core\View; $deadlines = $a ? (json_decode((string) $a['deadlines'], true) ?: []) : []; $commitments = $a ? (json_decode((string) $a['commitments'], true) ?: []) : []; ?>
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
  <?php $conversation = \App\Services\EmailThread::forEmail($e); ?>
  <?php if ($conversation): ?>
  <h3 class="section-title">Full conversation <span class="muted small"><?= count($conversation) ?> message(s), oldest first · read from Outlook <?= View::dt($e['thread_read_at']) ?></span></h3>
  <ol class="list compact conversation"><?php foreach ($conversation as $i => $m): $last = $i === count($conversation) - 1; ?>
    <li class="list-row"><div class="grow">
      <details<?= $last ? ' open' : '' ?>><summary><strong><?= View::e($m['from'] ?: 'Unknown sender') ?></strong> <span class="muted small"><?= View::e($m['date']) ?></span><?php if (!$last): ?><span class="muted small"> · <?= View::e(mb_substr(preg_replace('/\s+/u', ' ', $m['body']), 0, 140)) ?></span><?php endif; ?></summary>
        <?php if ($m['to'] || $m['cc']): ?><div class="muted small">To: <?= View::e($m['to']) ?><?= $m['cc'] ? ' · Cc: ' . View::e($m['cc']) : '' ?></div><?php endif; ?>
        <div class="email-body"><?= View::e($m['body']) ?></div>
      </details>
    </div></li>
  <?php endforeach; ?></ol>
  <?php else: ?>
  <h3 class="section-title">Message</h3>
  <?php if ($e['body_text']): ?>
    <div class="email-body"><?= View::e($e['body_text']) ?></div>
  <?php else: ?>
    <p class="muted">Only the preview has been read so far: <?= View::e($e['preview'] ?? '') ?></p>
  <?php endif; ?>
  <?php endif; ?>
  <?php if ($canManage): ?>
  <form method="post" action="/emails/<?= (int) $e['id'] ?>/read-thread" class="row-actions"><?= Csrf::field() ?><button class="btn" type="submit"><?= $conversation ? 'Refresh conversation from Outlook' : 'Read whole conversation from Outlook' ?></button></form>
  <?php endif; ?>
</section>
<section class="panel">
  <h3 class="section-title">Sheikha's analysis</h3>
  <?php if (!$a): ?>
    <p class="muted"><?= $aiReady ? 'Not analysed yet. New emails are analysed within a few minutes.' : 'Not analysed: no AI provider is set up yet (Settings → AI providers).' ?></p>
  <?php else: ?>
  <dl class="kv">
    <dt>Category</dt><dd><span class="pill"><?= View::e($a['category']) ?></span> · priority <?= View::e($a['priority']) ?><?= $a['is_important'] ? ' · <strong>important</strong>' : '' ?></dd>
    <dt>Client</dt><dd><?= View::e($a['client'] ?: '—') ?></dd>
    <dt>Summary</dt><dd><?= View::e($a['summary']) ?></dd>
    <?php if ($a['important_info']): ?><dt>Important information</dt><dd><?= View::e($a['important_info']) ?></dd><?php endif; ?>
    <dt>Required action</dt><dd><?= View::e($a['required_action'] ?: 'None') ?></dd>
    <dt>Reply needed</dt><dd><?= $a['needs_reply'] ? 'Yes' : 'No' ?><?= $a['reply_reason'] ? ' — ' . View::e($a['reply_reason']) : '' ?></dd>
    <?php if ($a['follow_up_required']): ?><dt>Follow-up</dt><dd>Required</dd><?php endif; ?>
    <?php if ($deadlines): ?><dt>Deadlines</dt><dd><?php foreach ($deadlines as $d): ?><div><?= View::e($d['description']) ?><?= $d['due'] ? ' — ' . View::e($d['due']) : '' ?></div><?php endforeach; ?></dd><?php endif; ?>
    <?php if ($commitments): ?><dt>Commitments</dt><dd><?php foreach ($commitments as $c): ?><div><?= View::e($c) ?></div><?php endforeach; ?></dd><?php endif; ?>
    <?php if ($a['meeting_change']): ?><dt>Meeting change</dt><dd><?= View::e($a['meeting_change']) ?></dd><?php endif; ?>
    <dt>Next step</dt><dd><?= View::e($a['recommended_next_step'] ?: '—') ?></dd>
    <dt>Analysed by</dt><dd class="muted small"><?= View::e($a['model']) ?> · confidence <?= View::e($a['confidence']) ?> · <?= View::dt($a['updated_at']) ?></dd>
  </dl>
  <?php endif; ?>
  <?php if ($reply): ?><p>Suggested reply: <a href="/replies/<?= (int) $reply['id'] ?>">version <?= (int) $reply['version'] ?> (<?= View::e($reply['status']) ?>)</a></p><?php endif; ?>
  <?php if ($canManage && $aiReady): ?>
  <div class="row-actions">
    <form method="post" action="/emails/<?= (int) $e['id'] ?>/analyse"><?= Csrf::field() ?><button class="btn" type="submit"><?= $a ? 'Analyse again' : 'Analyse now' ?></button></form>
    <?php if (!$reply || in_array($reply['status'], ['Rejected', 'Superseded'], true)): ?>
    <form method="post" action="/emails/<?= (int) $e['id'] ?>/suggest-reply"><?= Csrf::field() ?><button class="btn" type="submit">Suggest a reply</button></form>
    <?php endif; ?>
    <?php if (!in_array($e['workflow_status'], ['Completed', 'Saved to Outlook Drafts'], true)): ?>
    <form method="post" action="/emails/<?= (int) $e['id'] ?>/complete"><?= Csrf::field() ?><button class="btn" type="submit">Mark completed</button></form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>

<?php if ($canManage && (!$reply || in_array($reply['status'], ['Rejected', 'Superseded', 'Ready for Review', 'Draft Creation Failed'], true))): ?>
<section class="panel">
  <h3 class="section-title">Write a reply yourself</h3>
  <form method="post" action="/emails/<?= (int) $e['id'] ?>/manual-reply" class="form" id="manual-reply"><?= Csrf::field() ?>
    <label>Reply type<select name="reply_mode"><option value="reply">Reply</option><option value="reply_all">Reply all</option></select></label>
    <label>To<input type="text" name="to" value="<?= View::e($e['sender_email'] ?? '') ?>"></label>
    <label>Cc<input type="text" name="cc" value=""></label>
    <label>Message<textarea name="body" rows="10"></textarea></label>
    <div><button class="btn" type="submit">Add to Review Replies</button> <span class="muted small">It goes to the review page first. Nothing is saved in Outlook until you press Save to Outlook Drafts there.</span></div>
  </form>
</section>
<?php endif; ?>

<section class="panel">
  <h3 class="section-title">History</h3>
  <?php if (!$events): ?><p class="muted">No events.</p><?php else: ?>
  <ul class="list compact"><?php foreach ($events as $ev): ?>
    <li class="list-row"><code class="grow"><?= View::e($ev['event']) ?></code><span class="muted small"><?= View::dt($ev['created_at']) ?></span></li>
  <?php endforeach; ?></ul>
  <?php endif; ?>
</section>
