<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Services\DailyReport;
use App\Services\EmailIntelligence;

/** Unattended Emails, Workflow History and Daily Reports (Phase 3). */
final class IntelligenceController
{
    // ---- Unattended -------------------------------------------------------------

    public static function unattended(): void
    {
        $rows = DB::all(
            "SELECT e.id, e.subject, e.sender_name, e.sender_email, e.received_at, e.workflow_status, e.failure_reason, e.ai_attempts,
                    (SELECT r.id FROM email_replies r WHERE r.email_id = e.id ORDER BY r.version DESC LIMIT 1) AS reply_id
               FROM emails e WHERE e.workflow_status IN ('Unattended','Draft Creation Failed') ORDER BY e.received_at DESC LIMIT 300"
        );
        foreach ($rows as &$r) {
            $r['next_step'] = self::nextStep((string) $r['failure_reason'], $r['workflow_status']);
        }
        View::render('modules/unattended', [
            'title' => 'Unattended Emails',
            'rows' => $rows,
            'syncFailures' => DB::all("SELECT id, status, error_message, started_at FROM email_sync_runs WHERE status IN ('failed','partial') AND started_at > UTC_TIMESTAMP() - INTERVAL 2 DAY ORDER BY id DESC LIMIT 10"),
            'canManage' => Auth::can('unattended', 'manage'),
        ]);
    }

    private static function nextStep(string $reason, string $status): string
    {
        $r = strtolower($reason);
        return match (true) {
            $status === 'Draft Creation Failed' && str_contains($r, 'not found') => 'The email could not be found in Outlook. Check it is still in the Inbox, then retry.',
            $status === 'Draft Creation Failed' && (str_contains($r, 'sign') || str_contains($r, 'session') || str_contains($r, 'expired')) => 'Reconnect Outlook in Work Emails, then retry.',
            $status === 'Draft Creation Failed' => 'Open the reply and press "Save to Outlook Drafts" again. Your reply text is kept.',
            str_contains($r, 'no ai provider') => 'Add an API key in Settings → AI providers, then retry.',
            str_contains($r, 'api key') || str_contains($r, '401') || str_contains($r, '403') => 'The AI key was refused. Check it in Settings → AI providers, then retry.',
            str_contains($r, 'rate limit') || str_contains($r, 'credit') || str_contains($r, '429') => 'The AI account hit a limit or ran out of credit. Top up or wait, then retry.',
            str_contains($r, 'unclear') || str_contains($r, 'could not tell') => 'Read the email and decide: mark it completed, or ask for a reply suggestion.',
            default => 'Retry. If it fails again, read the email and handle it manually.',
        };
    }

    public static function retry(array $p): void
    {
        $ids = isset($p['id']) ? [(int) $p['id']] : array_column(DB::all("SELECT id FROM emails WHERE workflow_status = 'Unattended' LIMIT 100"), 'id');
        $ok = $fail = 0;
        foreach ($ids as $id) {
            $e = DB::one('SELECT id, workflow_status FROM emails WHERE id = ?', [$id]);
            if (!$e) {
                continue;
            }
            if ($e['workflow_status'] === 'Draft Creation Failed') {
                $reply = DB::value("SELECT id FROM email_replies WHERE email_id = ? AND status = 'Draft Creation Failed' ORDER BY version DESC LIMIT 1", [$id]);
                $err = $reply ? EmailIntelligence::queueDraft((int) $reply, Auth::id()) : 'No failed reply found.';
                $err ? $fail++ : $ok++;
                continue;
            }
            DB::run("UPDATE emails SET workflow_status = 'New', analysed_at = NULL, ai_attempts = 0, failure_reason = NULL WHERE id = ?", [$id]);
            EmailIntelligence::event((int) $id, 'email.retry', ['by' => Auth::id()]);
            $ok++;
        }
        Audit::record('unattended.retry', 'email', isset($p['id']) ? (string) $p['id'] : 'all', ['count' => $ok]);
        Session::flash($fail ? 'error' : 'success', $ok . ' queued for retry. They are processed within 5 minutes.' . ($fail ? " {$fail} could not be retried." : ''));
        View::redirect('/unattended');
    }

    public static function dismiss(array $p): void
    {
        DB::run("UPDATE emails SET workflow_status = 'Completed' WHERE id = ? AND workflow_status IN ('Unattended','Draft Creation Failed')", [(int) $p['id']]);
        EmailIntelligence::event((int) $p['id'], 'email.completed', ['by' => Auth::id(), 'from' => 'unattended']);
        Session::flash('success', 'Marked as handled.');
        View::redirect('/unattended');
    }

    // ---- Workflow History ----------------------------------------------------------

    public static function workflows(): void
    {
        $type = in_array(Request::input('type'), ['email', 'worker', 'job'], true) ? Request::input('type') : '';
        $q = Request::input('q');
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $rows = [];
        $search = $q !== '' ? [$like, $like] : [];
        if ($type === '' || $type === 'email') {
            $rows = array_merge($rows, DB::all("SELECT 'email' AS kind, ev.created_at AS at, ev.event AS what, e.subject, ev.details AS detail, e.id AS link_id
                FROM email_events ev JOIN emails e ON e.id = ev.email_id" . ($q !== '' ? ' WHERE (e.subject LIKE ? OR ev.event LIKE ?)' : '') . ' ORDER BY ev.id DESC LIMIT 300', $search));
        }
        if ($type === '' || $type === 'worker') {
            $rows = array_merge($rows, DB::all("SELECT 'worker' AS kind, created_at AS at, CONCAT(type, ' ', status) AS what, NULL AS subject, result_message AS detail, NULL AS link_id
                FROM worker_commands" . ($q !== '' ? ' WHERE (type LIKE ? OR result_message LIKE ?)' : '') . ' ORDER BY id DESC LIMIT 300', $search));
        }
        if ($type === '' || $type === 'job') {
            $rows = array_merge($rows, DB::all("SELECT 'job' AS kind, started_at AS at, CONCAT(job, ' ', status) AS what, NULL AS subject, message AS detail, NULL AS link_id
                FROM job_runs WHERE job NOT IN ('scheduler.heartbeat','outlook.worker_watchdog')" . ($q !== '' ? ' AND (job LIKE ? OR message LIKE ?)' : '') . ' ORDER BY id DESC LIMIT 300', $search));
        }
        usort($rows, fn($x, $y) => strcmp((string) $y['at'], (string) $x['at']));
        $rows = array_slice($rows, 0, 300);
        View::render('modules/workflows', ['title' => 'Workflow History', 'rows' => $rows, 'type' => $type, 'q' => $q]);
    }

    // ---- Reports --------------------------------------------------------------------

    public static function reports(): void
    {
        $q = Request::input('q');
        $where = '1=1';
        $params = [];
        if ($q !== '') {
            if (preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $q)) {
                $where = 'report_date LIKE ?';
                $params[] = $q . '%';
            } else {
                $where = '(items LIKE ? OR failures LIKE ? OR summary_text LIKE ?)';
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
                $params = [$like, $like, $like];
            }
        }
        View::render('modules/reports', [
            'title' => 'Reports',
            'rows' => DB::all("SELECT report_date, status, summary_text, generated_at FROM daily_reports WHERE {$where} ORDER BY report_date DESC LIMIT 120", $params),
            'q' => $q,
            'reportTime' => DB::value("SELECT setting_value FROM settings WHERE setting_key = 'daily_inbox_report_time'") ?: '19:30',
            'canManage' => Auth::can('reports', 'manage'),
        ]);
    }

    public static function report(array $p): void
    {
        $r = self::load($p['date']);
        View::render('modules/report_show', ['title' => 'Daily Inbox Overview', 'r' => $r, 'canManage' => Auth::can('reports', 'manage')]);
    }

    public static function export(array $p, string $format): void
    {
        $r = self::load($p['date']);
        try {
            $data = $format === 'pdf' ? DailyReport::pdf($r) : DailyReport::xlsx($r);
        } catch (\Throwable $e) {
            Session::flash('error', 'Export failed: ' . $e->getMessage());
            View::redirect('/reports/' . $r['report_date']);
        }
        $name = 'inbox-overview-' . $r['report_date'] . '.' . ($format === 'pdf' ? 'pdf' : 'xlsx');
        header('Content-Type: ' . ($format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: private, no-store');
        echo $data;
    }

    public static function generate(): void
    {
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Dubai')))->format('Y-m-d');
        $r = DailyReport::generate($date, Auth::id());
        Audit::record('report.generated', 'daily_report', $date, ['status' => $r['status'], 'manual' => true]);
        Session::flash('success', "Today's report was generated now (" . $r['status'] . ').');
        View::redirect('/reports/' . $date);
    }

    private static function load(string $date): array
    {
        $r = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? DailyReport::get($date) : null;
        if (!$r) {
            http_response_code(404);
            View::render('errors/404', ['title' => 'Not found']);
            exit;
        }
        return $r;
    }
}
