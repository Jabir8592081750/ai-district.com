<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Modules;
use App\Core\View;

/**
 * Dashboard (spec section 5). Every number comes from the AI District database.
 * When the underlying module or integration does not exist yet, the card says so
 * instead of showing a zero that could be mistaken for real data.
 */
final class DashboardController
{
    public static function index(): void
    {
        $today = (new \DateTimeImmutable('today', new \DateTimeZone('Asia/Dubai')))->setTimezone(new \DateTimeZone('UTC'));
        $todayStart = $today->format('Y-m-d H:i:s');
        $todayEnd = $today->modify('+1 day')->format('Y-m-d H:i:s');

        $sections = [
            'Email' => [
                self::metric('Total emails received', 'emails', 'work_emails', 'SELECT COUNT(*) FROM emails'),
                self::metric('Emails analysed', 'emails', 'work_emails', "SELECT COUNT(*) FROM emails WHERE analysed_at IS NOT NULL"),
                self::metric('Important emails', 'emails', 'work_emails', "SELECT COUNT(*) FROM emails WHERE is_important = 1"),
                self::metric('Replies awaiting review', 'email_replies', 'review_replies', "SELECT COUNT(*) FROM email_replies WHERE status = 'Ready for Review'"),
                self::metric('Unattended emails', 'emails', 'unattended', "SELECT COUNT(*) FROM emails WHERE workflow_status IN ('Unattended','Draft Creation Failed')"),
                self::metric('Outlook drafts created', 'email_replies', 'review_replies', "SELECT COUNT(*) FROM email_replies WHERE status = 'Saved to Outlook Drafts'"),
            ],
            'Schedule' => [
                self::metric('Calendar events today', 'calendar_events', 'calendar', 'SELECT COUNT(*) FROM calendar_events WHERE starts_at >= ? AND starts_at < ?', [$todayStart, $todayEnd]),
                self::metric('Upcoming meetings (7 days)', 'calendar_events', 'calendar', 'SELECT COUNT(*) FROM calendar_events WHERE starts_at >= UTC_TIMESTAMP() AND starts_at < UTC_TIMESTAMP() + INTERVAL 7 DAY'),
                self::metric('Tasks due today', 'tasks', 'tasks', "SELECT COUNT(*) FROM tasks WHERE due_at >= ? AND due_at < ? AND status NOT IN ('Completed','Cancelled')", [$todayStart, $todayEnd]),
                self::metric('Overdue tasks', 'tasks', 'tasks', "SELECT COUNT(*) FROM tasks WHERE due_at < UTC_TIMESTAMP() AND status NOT IN ('Completed','Cancelled','Deferred')"),
            ],
            'Operations' => [
                self::metric('Upcoming renewals (60 days)', 'renewals', 'renewals', "SELECT COUNT(*) FROM renewals WHERE renewal_date BETWEEN CURRENT_DATE AND CURRENT_DATE + INTERVAL 60 DAY AND status <> 'Completed'"),
                self::metric('Active projects', 'projects', 'projects', "SELECT COUNT(*) FROM projects WHERE status = 'Active'"),
                self::metric('Pending approvals', 'meeting_actions', 'meetings', "SELECT COUNT(*) FROM meeting_actions WHERE decision IS NULL"),
                self::metric('Workflow failures (24h)', 'job_runs', 'dashboard', "SELECT COUNT(*) FROM job_runs WHERE status = 'failed' AND started_at > UTC_TIMESTAMP() - INTERVAL 1 DAY"),
            ],
        ];

        View::render('dashboard/index', [
            'title' => 'Dashboard',
            'sections' => $sections,
            'health' => self::health(),
            'user' => Auth::user(),
            'report' => DB::tableExists('daily_reports') && Auth::can('reports') ? \App\Services\DailyReport::get((string) DB::value('SELECT MAX(report_date) FROM daily_reports')) : null,
        ]);
    }

    /** @return array{label:string,value:?int,state:string,note:string,href:?string} */
    private static function metric(string $label, string $table, string $module, string $sql, array $params = []): array
    {
        $href = Modules::ALL[$module]['path'] ?? null;
        if (!DB::tableExists($table)) {
            $phase = Modules::ALL[$module]['phase'] ?? null;
            return ['label' => $label, 'value' => null, 'state' => 'not_built', 'note' => $phase ? "Arrives in Phase {$phase}" : 'Not available yet', 'href' => null];
        }
        try {
            return ['label' => $label, 'value' => (int) DB::value($sql, $params), 'state' => 'ok', 'note' => '', 'href' => $href];
        } catch (\Throwable $e) {
            return ['label' => $label, 'value' => null, 'state' => 'error', 'note' => 'Could not load', 'href' => $href];
        }
    }

    private static function health(): array
    {
        $integration = static function (string $key, string $label, string $notConfigured): array {
            $row = DB::one('SELECT * FROM integrations WHERE integration_key = ?', [$key]);
            if (!$row) {
                return ['label' => $label, 'status' => 'not_connected', 'detail' => $notConfigured];
            }
            return ['label' => $label, 'status' => $row['status'], 'detail' => $row['status_message'] ?: ('Last success: ' . View::dt($row['last_success_at']))];
        };

        $beat = DB::one("SELECT started_at FROM job_runs WHERE job = 'scheduler.heartbeat' AND status = 'success' ORDER BY id DESC LIMIT 1");
        if (!$beat) {
            $scheduler = ['label' => 'Scheduler (cron)', 'status' => 'not_connected', 'detail' => 'No cron run recorded yet. Add the cron job in hPanel.'];
        } else {
            $age = time() - strtotime($beat['started_at'] . ' UTC');
            $scheduler = ['label' => 'Scheduler (cron)', 'status' => $age < 900 ? 'connected' : 'error', 'detail' => 'Last run ' . View::dt($beat['started_at'])];
        }

        $iso = DB::one("SELECT status, message, started_at FROM job_runs WHERE job = 'security.isolation_check' AND status IN ('success','failed') ORDER BY id DESC LIMIT 1");
        $isolation = !$iso
            ? ['label' => 'Database isolation', 'status' => 'not_connected', 'detail' => 'Not checked yet. The scheduler checks daily.']
            : ['label' => 'Database isolation', 'status' => $iso['status'] === 'success' ? 'connected' : 'error', 'detail' => trim(preg_replace('/^\[[^\]]*\]\s*/', '', (string) $iso['message'])) . ' · ' . View::dt($iso['started_at'])];

        return [
            $isolation,
            $integration('outlook_web', 'Outlook connection', 'Not connected. Outlook Web integration arrives in Phase 2.'),
            $integration('outlook_sync', 'Last email sync', 'No synchronisation has run yet.'),
            $integration('ai_providers', 'AI providers', 'No AI provider set up yet. Add an API key in Settings → AI providers.'),
            $integration('daily_inbox_report', 'Daily 7:30 PM report', 'No report generated yet. It runs daily at the time set in Settings (default 7:30 PM Dubai).'),
            $scheduler,
        ];
    }
}
