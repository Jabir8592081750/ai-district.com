<?php use App\Core\Csrf; use App\Core\View;
$editable = $canManage && in_array($r['status'], ['Ready for Review', 'Approved', 'Draft Creation Failed'], true);
$deadlines = $a ? (json_decode((string) $a['deadlines'], true) ?: []) : []; ?>
<p><a href="/replies" class="muted">← Review Replies</a> · <a href="/emails/<?= (int) $e['id'] ?>" class="muted">Open email</a></p>

<section class="panel">
  <h3 class="section-title">Original email</h3>
  <dl class="kv">
    <dt>Subject</dt><dd><?= View::e($e['subject'] ?: '(no subject)') ?></dd>
    <dt>From</dt><dd><?= View::e(trim(($e['sender_name'] ?? '') . ($e['sender_email'] ? ' <' . $e['sender_email'] . '>' : ''))) ?></dd>
    <dt>To / Cc</dt><dd><?= View::e($e['recipients'] ?? '—') ?></dd>
    <dt>Received</dt><dd><?= View::dt($e['received_at']) ?> (Dubai)</dd>
    <dt>Client</dt><dd><?= View::e($a['client'] ?? '') ?: '—' ?></dd>
    <dt>Working category</dt><dd><?= $e['has_working_category'] ? 'Yes' : '<span class="text-error">Removed in Outlook</span>' ?></dd>
  </dl>
  <details><summary>Show message</summary><div class="email-body"><?= View::e($e['body_text'] ?: $e['preview']) ?></div></details>
  <?php if ($conversation): ?>
  <h3 class="section-title">Full conversation <span class="muted small"><?= count($conversation) ?> message(s), oldest first<?= $e['thread_read_at'] ? ' · read from Outlook ' . View::dt($e['thread_read_at']) : '' ?></span></h3>
  <ol class="list compact conversation"><?php foreach ($conversation as $i => $m): $last = $i === count($conversation) - 1; ?>
    <li class="list-row"><div class="grow">
      <details<?= $last ? ' open' : '' ?>><summary><strong><?= View::e($m['from'] ?: 'Unknown sender') ?></strong> <span class="muted small"><?= View::e($m['date']) ?></span><?php if (!$last): ?><span class="muted small"> · <?= View::e(mb_substr(preg_replace('/\s+/u', ' ', $m['body']), 0, 140)) ?></span><?php endif; ?></summary>
        <?php if ($m['to'] || $m['cc']): ?><div class="muted small">To: <?= View::e($m['to']) ?><?= $m['cc'] ? ' · Cc: ' . View::e($m['cc']) : '' ?></div><?php endif; ?>
        <div class="email-body"><?= View::e($m['body']) ?></div>
      </details>
    </div></li>
  <?php endforeach; ?></ol>
  <?php elseif ($e['has_working_category']): ?>
  <p class="muted small">The helper has not read the whole conversation from Outlook yet. It does this automatically for Working emails.</p>
  <?php endif; ?>
  <?php if (!$conversation && $thread): ?>
  <h3 class="section-title">Earlier in this conversation</h3>
  <ul class="list compact"><?php foreach ($thread as $t): ?>
    <li class="list-row"><div class="grow"><strong><?= View::e($t['sender_name'] ?: $t['sender_email']) ?></strong> <span class="muted small"><?= View::dt($t['received_at']) ?></span><div class="muted small"><?= View::e(mb_substr((string) ($t['preview'] ?: $t['body_text']), 0, 300)) ?></div></div></li>
  <?php endforeach; ?></ul>
  <?php endif; ?>
<?php if ($canManage): ?>
  <form method="post" action="/emails/<?= (int) $e['id'] ?>/read-thread" class="row-actions"><?= Csrf::field() ?><button class="btn" type="submit">Refresh conversation from Outlook</button></form>
<?php endif; ?>
</section>

<?php if ($a): ?>
<section class="panel">
  <h3 class="section-title">Sheikha's understanding</h3>
  <dl class="kv">
    <dt>What the sender wants</dt><dd><?= View::e($r['understanding'] ?: $a['summary']) ?></dd>
    <dt>Required action</dt><dd><?= View::e($a['required_action'] ?: '—') ?></dd>
    <dt>Priority</dt><dd><?= View::e($a['priority']) ?> · <?= View::e($a['category']) ?></dd>
    <?php if ($deadlines): ?><dt>Deadlines</dt><dd><?php foreach ($deadlines as $d): ?><div><?= View::e($d['description']) ?><?= $d['due'] ? ' — ' . View::e($d['due']) : '' ?></div><?php endforeach; ?></dd><?php endif; ?>
    <?php if ($r['instructions']): ?><dt>Your instructions</dt><dd><?= View::e($r['instructions']) ?></dd><?php endif; ?>
  </dl>
</section>
<?php endif; ?>

<section class="panel">
  <h3 class="section-title">Suggested reply <span class="pill"><?= View::e($r['status']) ?></span> <span class="muted small">version <?= (int) $r['version'] ?> · <?= View::e($r['model'] ?? '') ?></span></h3>
  <?php if ($r['failure_reason']): ?><div class="alert error"><?= View::e($r['failure_reason']) ?></div><?php endif; ?>
  <?php if ($r['status'] === 'Saved to Outlook Drafts'): ?><div class="alert success">Saved in your Outlook Drafts folder and checked at <?= View::dt($r['outlook_draft_verified_at']) ?>. Open Outlook to review and send it yourself.</div><?php endif; ?>
  <?php if ($r['status'] === 'Saving to Outlook'): ?><div class="alert">The helper is creating the draft in Outlook now. Refresh in a minute.</div><?php endif; ?>
  <form method="post" action="/replies/<?= (int) $r['id'] ?>/save" class="form">
    <?= Csrf::field() ?>
    <label>Reply type
      <select name="reply_mode"<?= $editable ? '' : ' disabled' ?>>
        <option value="reply"<?= $r['reply_mode'] === 'reply' ? ' selected' : '' ?>>Reply</option>
        <option value="reply_all"<?= $r['reply_mode'] === 'reply_all' ? ' selected' : '' ?>>Reply all</option>
      </select></label>
    <label>To<input type="text" name="to" value="<?= View::e($r['to_recipients']) ?>"<?= $editable ? '' : ' disabled' ?>></label>
    <label>Cc<input type="text" name="cc" value="<?= View::e($r['cc_recipients']) ?>"<?= $editable ? '' : ' disabled' ?>></label>
    <label>Message<textarea name="body" rows="14"<?= $editable ? '' : ' disabled' ?>><?= View::e($r['body']) ?></textarea></label>
    <?php if ($editable): ?>
    <div class="row-actions">
      <button class="btn primary" type="submit" formaction="/replies/<?= (int) $r['id'] ?>/draft">Save to Outlook Drafts</button>
      <button class="btn" type="submit">Save edits</button>
      <button class="btn danger" type="submit" formaction="/replies/<?= (int) $r['id'] ?>/reject" formnovalidate>Reject</button>
    </div>
    <p class="muted small">"Save to Outlook Drafts" approves the text above and creates a draft reply in Outlook. It is never sent. You send it yourself from Outlook.</p>
    <h3 class="section-title">Ask Sheikha to change this reply</h3>
    <label>What should change?<textarea name="instructions" rows="3" maxlength="1000" placeholder="e.g. Make it shorter, confirm we will visit Monday at 10am, and ask for the site contact."></textarea></label>
    <div><button class="btn" type="submit" formaction="/replies/<?= (int) $r['id'] ?>/revise">Change reply</button></div>
    <?php endif; ?>
  </form>
</section>

<?php if ($canManage && !in_array($r['status'], ['Saving to Outlook', 'Saved to Outlook Drafts'], true)): ?>
<section class="panel">
  <h3 class="section-title">Start over</h3>
  <form method="post" action="/replies/<?= (int) $r['id'] ?>/regenerate" class="form">
    <?= Csrf::field() ?>
    <label>Instructions for a brand-new reply (optional)<textarea name="instructions" rows="3" maxlength="1000" placeholder="e.g. Confirm we will visit on Monday at 10am and ask for the site contact."></textarea></label>
    <div><button class="btn" type="submit">Write a new suggestion</button></div>
  </form>
</section>
<?php endif; ?>

<?php if (count($versions) > 1): ?>
<section class="panel"><h3 class="section-title">Versions</h3>
  <ul class="list compact"><?php foreach ($versions as $v): ?>
    <li class="list-row"><a class="grow" href="/replies/<?= (int) $v['id'] ?>">Version <?= (int) $v['version'] ?></a><span class="pill"><?= View::e($v['status']) ?></span><span class="muted small"><?= View::dt($v['created_at']) ?></span></li>
  <?php endforeach; ?></ul>
</section>
<?php endif; ?>
