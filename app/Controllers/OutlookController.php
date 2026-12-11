<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Services\Outlook;

/** Work Emails module: Outlook connection controls and the synced root Inbox. */
final class OutlookController
{
    public static function index(): void
    {
        $filter = Request::input('filter');
        $q = Request::input('q');
        $where = ['1=1'];
        $params = [];
        if ($filter === 'working') {
            $where[] = 'has_working_category = 1';
        } elseif ($filter === 'unread') {
            $where[] = 'is_unread = 1';
        } elseif ($filter === 'today') {
            $start = (new \DateTimeImmutable('today', new \DateTimeZone('Asia/Dubai')))->setTimezone(new \DateTimeZone('UTC'));
            $where[] = 'received_at >= ?';
            $params[] = $start->format('Y-m-d H:i:s');
        }
        if ($q !== '') {
            $where[] = '(subject LIKE ? OR sender_name LIKE ? OR sender_email LIKE ?)';
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
            array_push($params, $like, $like, $like);
        }
        $emails = DB::all('SELECT id, sender_name, sender_email, subject, preview, received_at, is_unread, has_attachments, categories, has_working_category, workflow_status FROM emails WHERE ' . implode(' AND ', $where) . ' ORDER BY received_at DESC, id DESC LIMIT 200', $params);

        $worker = DB::one('SELECT name, last_seen_at, version FROM workers WHERE revoked_at IS NULL ORDER BY last_seen_at DESC LIMIT 1');
        $screenUrl = \App\Core\Auth::can('work_emails', 'manage') ? Outlook::workerScreenUrl() : null;
        if ($screenUrl) {
            // Allow only the worker screen's own origin to be embedded on this page.
            $p = parse_url($screenUrl);
            $origin = 'https://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
            header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-src $origin; frame-ancestors 'none'; base-uri 'self'");
        }
        View::render('modules/emails', [
            'screenUrl' => $screenUrl,
            'title' => 'Work Emails',
            'session' => Outlook::integration('outlook_web'),
            'sync' => Outlook::integration('outlook_sync'),
            'worker' => $worker,
            'workerOnline' => $worker && $worker['last_seen_at'] && strtotime($worker['last_seen_at'] . ' UTC') > time() - 180,
            'pending' => DB::all("SELECT id, type, status, created_at FROM worker_commands WHERE status IN ('queued','claimed') ORDER BY id"),
            'recentCommands' => DB::all("SELECT id, type, status, result_message, created_at, finished_at FROM worker_commands ORDER BY id DESC LIMIT 8"),
            'runs' => DB::all('SELECT * FROM email_sync_runs ORDER BY id DESC LIMIT 5'),
            'emails' => $emails,
            'counts' => [
                'all' => (int) DB::value('SELECT COUNT(*) FROM emails'),
                'working' => (int) DB::value('SELECT COUNT(*) FROM emails WHERE has_working_category = 1'),
                'unread' => (int) DB::value('SELECT COUNT(*) FROM emails WHERE is_unread = 1'),
            ],
            'filter' => $filter,
            'q' => $q,
            'settings' => Outlook::workerSettings(),
        ]);
    }

    public static function show(array $p): void
    {
        $email = DB::one('SELECT * FROM emails WHERE id = ?', [(int) $p['id']]);
        if (!$email) {
            http_response_code(404);
            View::render('errors/404', ['title' => 'Not found']);
            return;
        }
        View::render('modules/email_show', [
            'title' => $email['subject'] ?: '(no subject)',
            'e' => $email,
            'events' => DB::all('SELECT event, details, created_at FROM email_events WHERE email_id = ? ORDER BY id DESC LIMIT 50', [$email['id']]),
            'a' => DB::tableExists('email_analyses') ? DB::one('SELECT * FROM email_analyses WHERE email_id = ?', [$email['id']]) : null,
            'reply' => DB::tableExists('email_replies') ? DB::one('SELECT id, status, version FROM email_replies WHERE email_id = ? ORDER BY version DESC LIMIT 1', [$email['id']]) : null,
            'canManage' => \App\Core\Auth::can('review_replies', 'manage'),
            'aiReady' => \App\Services\Ai::configured(),
        ]);
    }

    public static function command(string $type): void
    {
        $worker = DB::one('SELECT id, last_seen_at FROM workers WHERE revoked_at IS NULL ORDER BY last_seen_at DESC LIMIT 1');
        if (!$worker) {
            Session::flash('error', 'No browser worker is paired yet. An administrator must pair one in Settings → Outlook worker.');
            View::redirect('/emails');
        }
        $id = Outlook::queue($type, [], Auth::id());
        Audit::record('outlook.command_requested', 'worker_command', (string) $id, ['type' => $type]);
        $online = $worker['last_seen_at'] && strtotime($worker['last_seen_at'] . ' UTC') > time() - 180;
        $msg = match ($type) {
            'connect' => 'Opening Outlook Web in the worker browser. Open the worker screen and sign in with your Microsoft account and Authenticator.',
            'disconnect' => 'Disconnect requested. The worker will sign out of Outlook Web and clear its browser session.',
            'sync_inbox' => 'Inbox sync requested.',
            default => 'Requested.',
        };
        Session::flash($online ? 'success' : 'error', $online ? $msg : $msg . ' The worker is currently offline, so this will run when it reconnects.');
        View::redirect('/emails');
    }
}
