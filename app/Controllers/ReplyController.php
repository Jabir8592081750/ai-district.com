<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Services\EmailIntelligence;

/** Review Replies: suggested replies for Working emails. Approve, then save to Outlook Drafts. Never sends. */
final class ReplyController
{
    public static function index(): void
    {
        $tab = in_array(Request::input('tab'), ['review', 'approved', 'saved', 'failed', 'rejected'], true) ? Request::input('tab') : 'review';
        $map = [
            'review' => "('Ready for Review')",
            'approved' => "('Approved','Saving to Outlook')",
            'saved' => "('Saved to Outlook Drafts')",
            'failed' => "('Draft Creation Failed')",
            'rejected' => "('Rejected')",
        ];
        $counts = [];
        foreach ($map as $k => $in) {
            $counts[$k] = (int) DB::value("SELECT COUNT(*) FROM email_replies WHERE status IN {$in}");
        }
        View::render('modules/replies', [
            'title' => 'Review Replies',
            'tab' => $tab,
            'counts' => $counts,
            'rows' => DB::all(
                "SELECT r.id, r.status, r.version, r.updated_at, r.failure_reason, LEFT(r.body, 220) AS excerpt, e.subject, e.sender_name, e.sender_email, e.received_at, a.client, a.priority
                   FROM email_replies r JOIN emails e ON e.id = r.email_id LEFT JOIN email_analyses a ON a.email_id = e.id
                  WHERE r.status IN {$map[$tab]} ORDER BY r.updated_at DESC LIMIT 200"
            ),
        ]);
    }

    public static function show(array $p): void
    {
        $r = DB::one('SELECT * FROM email_replies WHERE id = ?', [(int) $p['id']]);
        if (!$r) {
            http_response_code(404);
            View::render('errors/404', ['title' => 'Not found']);
            return;
        }
        $e = DB::one('SELECT * FROM emails WHERE id = ?', [$r['email_id']]);
        View::render('modules/reply_show', [
            'title' => 'Review reply',
            'r' => $r,
            'e' => $e,
            'a' => DB::one('SELECT * FROM email_analyses WHERE email_id = ?', [$e['id']]),
            'thread' => EmailIntelligence::thread($e, 10),
            'conversation' => \App\Services\EmailThread::forEmail($e),
            'versions' => DB::all('SELECT id, version, status, created_at FROM email_replies WHERE email_id = ? ORDER BY version DESC', [$e['id']]),
            'canManage' => Auth::can('review_replies', 'manage'),
        ]);
    }

    public static function action(array $p, string $action): void
    {
        $id = (int) $p['id'];
        $r = DB::one('SELECT * FROM email_replies WHERE id = ?', [$id]);
        if (!$r) {
            View::redirect('/replies');
        }
        $back = '/replies/' . $id;
        $editable = in_array($r['status'], ['Ready for Review', 'Approved', 'Draft Creation Failed'], true);

        switch ($action) {
            case 'revise':
                $instr = trim(mb_substr(Request::input('instructions'), 0, 1000));
                if ($instr === '') {
                    Session::flash('error', 'Type what you want changed, e.g. "make it shorter and confirm Monday 10am".');
                    View::redirect($back);
                }
                // Keep any edits typed in the box before asking for the change.
                if ($editable && Request::raw('body') !== '') {
                    DB::run('UPDATE email_replies SET body = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [trim(str_replace("\r\n", "\n", Request::raw('body'))), $id]);
                }
                try {
                    $new = EmailIntelligence::reviseReply($id, $instr, Auth::id());
                } catch (\Throwable $e) {
                    Session::flash('error', 'Could not change the reply: ' . $e->getMessage());
                    View::redirect($back);
                }
                Audit::record('reply.revised', 'email_reply', (string) $new);
                Session::flash('success', 'Reply updated with your instruction. Check it, then press "Save to Outlook Drafts".');
                View::redirect('/replies/' . $new);

            case 'save':
            case 'approve':
                if (!$editable) {
                    Session::flash('error', 'This reply can no longer be changed.');
                    View::redirect($back);
                }
                $body = trim(str_replace("\r\n", "\n", Request::raw('body')));
                $to = EmailIntelligence::emails(EmailIntelligence::split(Request::input('to')));
                $cc = EmailIntelligence::emails(EmailIntelligence::split(Request::input('cc')));
                $mode = Request::input('reply_mode') === 'reply_all' ? 'reply_all' : 'reply';
                if ($body === '' || mb_strlen($body) > 50000) {
                    Session::flash('error', 'The reply text is empty or too long.');
                    View::redirect($back);
                }
                if (!$to) {
                    Session::flash('error', 'Add at least one valid email address in To.');
                    View::redirect($back);
                }
                $changed = $body !== $r['body'] || implode(', ', $to) !== $r['to_recipients'] || implode(', ', $cc) !== (string) $r['cc_recipients'] || $mode !== $r['reply_mode'];
                $status = $action === 'approve' ? 'Approved' : ($r['status'] === 'Draft Creation Failed' ? 'Approved' : $r['status']);
                if ($action === 'save' && $changed && $r['status'] === 'Approved') {
                    $status = 'Ready for Review'; // an edit after approval needs approving again
                }
                DB::run(
                    'UPDATE email_replies SET body = ?, to_recipients = ?, cc_recipients = ?, reply_mode = ?, status = ?, edited_by = IF(?, ?, edited_by),
                       approved_by = IF(? = \'Approved\', ?, NULL), approved_at = IF(? = \'Approved\', COALESCE(approved_at, UTC_TIMESTAMP()), NULL), updated_at = UTC_TIMESTAMP() WHERE id = ?',
                    [$body, implode(', ', $to), implode(', ', $cc), $mode, $status, $changed ? 1 : 0, Auth::id(), $status, Auth::id(), $status, $id]
                );
                DB::run('UPDATE emails SET workflow_status = ? WHERE id = ?', [$status === 'Approved' ? 'Approved' : 'Ready for Review', $r['email_id']]);
                EmailIntelligence::event((int) $r['email_id'], $action === 'approve' ? 'reply.approved' : 'reply.edited', ['reply_id' => $id, 'by' => Auth::id()]);
                Audit::record('reply.' . ($action === 'approve' ? 'approved' : 'edited'), 'email_reply', (string) $id);
                Session::flash('success', $action === 'approve' ? 'Reply approved. Press "Save to Outlook Drafts" when you are ready.' : 'Changes saved.');
                View::redirect($back);

            case 'reject':
                if (!$editable) {
                    View::redirect($back);
                }
                DB::run("UPDATE email_replies SET status = 'Rejected', rejected_by = ?, rejected_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?", [Auth::id(), $id]);
                DB::run("UPDATE emails SET workflow_status = 'Action Required' WHERE id = ?", [$r['email_id']]);
                EmailIntelligence::event((int) $r['email_id'], 'reply.rejected', ['reply_id' => $id, 'by' => Auth::id()]);
                Audit::record('reply.rejected', 'email_reply', (string) $id);
                Session::flash('success', 'Reply rejected. Nothing was saved in Outlook. You can generate a new suggestion from the email page.');
                View::redirect('/replies');

            case 'regenerate':
                $instr = mb_substr(Request::input('instructions'), 0, 1000);
                try {
                    $new = EmailIntelligence::suggestReply((int) $r['email_id'], $instr ?: null, Auth::id(), true);
                } catch (\Throwable $e) {
                    Session::flash('error', 'Could not write a new suggestion: ' . $e->getMessage());
                    View::redirect($back);
                }
                Audit::record('reply.regenerated', 'email_reply', (string) $new);
                Session::flash('success', 'New suggestion ready.');
                View::redirect('/replies/' . $new);

            case 'draft':
                // Pressing "Save to Outlook Drafts" approves the text shown on screen.
                if ($editable && Request::raw('body') !== '') {
                    $body = trim(str_replace("\r\n", "\n", Request::raw('body')));
                    $to = EmailIntelligence::emails(EmailIntelligence::split(Request::input('to')));
                    $cc = EmailIntelligence::emails(EmailIntelligence::split(Request::input('cc')));
                    if ($body === '' || !$to) {
                        Session::flash('error', $body === '' ? 'The reply text is empty.' : 'Add at least one valid email address in To.');
                        View::redirect($back);
                    }
                    DB::run("UPDATE email_replies SET body = ?, to_recipients = ?, cc_recipients = ?, reply_mode = ?, status = 'Approved', approved_by = ?, approved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
                        [$body, implode(', ', $to), implode(', ', $cc), Request::input('reply_mode') === 'reply_all' ? 'reply_all' : 'reply', Auth::id(), $id]);
                    EmailIntelligence::event((int) $r['email_id'], 'reply.approved', ['reply_id' => $id, 'by' => Auth::id()]);
                }
                if ($err = EmailIntelligence::queueDraft($id, Auth::id())) {
                    Session::flash('error', $err);
                    View::redirect($back);
                }
                Audit::record('reply.draft_requested', 'email_reply', (string) $id);
                Session::flash('success', 'Saving to Outlook Drafts. The helper opens the email, creates the reply, saves it as a draft and checks the Drafts folder. It never presses Send.');
                View::redirect($back);
        }
        View::redirect($back);
    }

    /** From the email page: analyse again, or ask for a reply suggestion. */
    public static function emailAction(array $p, string $action): void
    {
        $id = (int) $p['id'];
        try {
            if ($action === 'analyse') {
                DB::run("UPDATE emails SET workflow_status = 'New', ai_attempts = 0, failure_reason = NULL WHERE id = ?", [$id]);
                EmailIntelligence::analyse($id);
                Session::flash('success', 'Analysis updated.');
            } elseif ($action === 'suggest') {
                $new = EmailIntelligence::suggestReply($id, mb_substr(Request::input('instructions'), 0, 1000) ?: null, Auth::id(), true);
                View::redirect('/replies/' . $new);
            } elseif ($action === 'manual') {
                $body = trim(str_replace("\r\n", "\n", Request::raw('body')));
                $to = EmailIntelligence::emails(EmailIntelligence::split(Request::input('to')));
                $cc = EmailIntelligence::emails(EmailIntelligence::split(Request::input('cc')));
                if ($body === '' || mb_strlen($body) > 50000 || !$to) {
                    throw new \RuntimeException($body === '' ? 'The reply text is empty.' : 'Add at least one valid email address in To.');
                }
                $new = EmailIntelligence::manualReply($id, $body, $to, $cc, Request::input('reply_mode') === 'reply_all' ? 'reply_all' : 'reply', Auth::id());
                Audit::record('reply.manual', 'email_reply', (string) $new);
                View::redirect('/replies/' . $new);
            } elseif ($action === 'thread') {
                $item = (string) DB::value('SELECT outlook_item_id FROM emails WHERE id = ?', [$id]);
                EmailIntelligence::queueThreadRead($id, $item, Auth::id());
                Session::flash('success', 'Reading the whole conversation from Outlook. Refresh in a minute.');
            } elseif ($action === 'complete') {
                DB::run("UPDATE emails SET workflow_status = 'Completed', failure_reason = NULL WHERE id = ?", [$id]);
                EmailIntelligence::event($id, 'email.completed', ['by' => Auth::id()]);
                Session::flash('success', 'Marked as completed.');
            }
        } catch (\Throwable $e) {
            Session::flash('error', $e->getMessage());
        }
        View::redirect('/emails/' . $id);
    }
}
