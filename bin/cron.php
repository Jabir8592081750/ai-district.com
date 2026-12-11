<?php
declare(strict_types=1);

/**
 * Scheduler entry point. Hostinger cron runs this every 5 minutes:
 *   /usr/bin/php /home/<user>/ai-district/bin/cron.php
 *
 * Schedules are evaluated in Asia/Dubai regardless of the server timezone.
 * Each job records a job_runs row so the dashboard shows real scheduler health.
 * A job is skipped if a successful run already exists for its slot (idempotent).
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

use App\Controllers\NotificationController;
use App\Core\Backup;
use App\Core\DB;
use App\Core\Isolation;
use App\Core\Log;
use App\Core\RateLimiter;
use App\Services\Outlook;

// Apply pending migrations after a deploy. Migrator::guard() only allows additive,
// AI-District-only statements, so this can never drop data or touch another database.
try {
    $applied = App\Core\Migrator::migrate();
    if ($applied) {
        App\Core\Audit::record('system.migrations_applied', 'database', null, ['migrations' => $applied, 'via' => 'cron']);
    }
} catch (Throwable $e) {
    Log::error('Auto-migration failed', ['error' => $e->getMessage()]);
}

$tz = new DateTimeZone('Asia/Dubai');
$now = new DateTimeImmutable('now', $tz);

/** @var array<string, array{due: callable(DateTimeImmutable): ?string, run: callable(): array{status:string,message:string}}> $jobs */
$jobs = [
    // Proves cron is alive; the dashboard reads the latest heartbeat.
    'scheduler.heartbeat' => [
        'due' => fn(DateTimeImmutable $n) => $n->format('Y-m-d H:') . str_pad((string) (intdiv((int) $n->format('i'), 5) * 5), 2, '0', STR_PAD_LEFT),
        'run' => fn() => ['status' => 'success', 'message' => 'Scheduler alive'],
    ],
    'maintenance.prune' => [
        'due' => fn(DateTimeImmutable $n) => $n->format('H') === '03' ? $n->format('Y-m-d') : null,
        'run' => function (): array {
            $rl = RateLimiter::prune();
            $s = DB::run('DELETE FROM user_sessions WHERE expires_at < (UTC_TIMESTAMP() - INTERVAL 7 DAY)')->rowCount();
            $t = DB::run('DELETE FROM auth_tokens WHERE expires_at < (UTC_TIMESTAMP() - INTERVAL 7 DAY)')->rowCount();
            $j = DB::run("DELETE FROM job_runs WHERE job IN ('scheduler.heartbeat','outlook.worker_watchdog','outlook.schedule_sync') AND status = 'success' AND started_at < (UTC_TIMESTAMP() - INTERVAL 2 DAY)")->rowCount();
            return ['status' => 'success', 'message' => "Pruned rate_limits={$rl} sessions={$s} tokens={$t} heartbeats={$j}"];
        },
    ],
    // Nightly backup of the AI District DB only, kept 14 days.
    'maintenance.backup' => [
        'due' => fn(DateTimeImmutable $n) => $n->format('H') === '03' ? $n->format('Y-m-d') : null,
        'run' => function (): array {
            $r = Backup::run(14);
            return ['status' => 'success', 'message' => basename($r['file']) . ' (' . $r['bytes'] . ' bytes)'];
        },
    ],
    // Daily proof that the DB user can only see the AI District database.
    'security.isolation_check' => [
        'due' => fn(DateTimeImmutable $n) => $n->format('Y-m-d'),
        'run' => function (): array {
            $r = Isolation::check();
            if ($r['ok']) {
                return ['status' => 'success', 'message' => 'Isolated: user sees only ' . $r['database']];
            }
            foreach (DB::all("SELECT id FROM users WHERE role = 'admin' AND status = 'active'") as $a) {
                NotificationController::notify((int) $a['id'], 'security.isolation', 'Database isolation check failed', implode(' ', $r['problems']), '/settings#system', 'error');
            }
            return ['status' => 'failed', 'message' => implode(' ', $r['problems'])];
        },
    ],
    // Phase 2: ask the worker to sync the root Inbox on the configured interval while connected.
    'outlook.schedule_sync' => [
        'due' => function (DateTimeImmutable $n): ?string {
            if (!DB::tableExists('workers')) {
                return null;
            }
            $every = max(5, (int) (DB::value("SELECT setting_value FROM settings WHERE setting_key = 'outlook_sync_interval_minutes'") ?: 10));
            $slot = intdiv((int) $n->format('H') * 60 + (int) $n->format('i'), $every);
            return $n->format('Y-m-d') . '#' . $slot;
        },
        'run' => function (): array {
            $s = Outlook::integration('outlook_web');
            if (($s['status'] ?? null) !== 'connected') {
                return ['status' => 'success', 'message' => 'Skipped: Outlook not connected'];
            }
            $id = Outlook::queue('sync_inbox');
            return ['status' => 'success', 'message' => "Queued sync command {$id}"];
        },
    ],
    // Phase 2: mark the worker offline honestly if it stops checking in.
    'outlook.worker_watchdog' => [
        'due' => fn(DateTimeImmutable $n) => DB::tableExists('workers') ? $n->format('Y-m-d H:i') : null,
        'run' => function (): array {
            $w = DB::one('SELECT name, last_seen_at FROM workers WHERE revoked_at IS NULL ORDER BY last_seen_at DESC LIMIT 1');
            if (!$w) {
                return ['status' => 'success', 'message' => 'No worker paired'];
            }
            $age = $w['last_seen_at'] ? time() - strtotime($w['last_seen_at'] . ' UTC') : PHP_INT_MAX;
            if ($age <= 300) {
                return ['status' => 'success', 'message' => 'Worker online'];
            }
            $prev = Outlook::integration('outlook_worker');
            Outlook::setIntegration('outlook_worker', 'error', 'Worker offline since ' . ($w['last_seen_at'] ?: 'never') . ' UTC');
            if (($prev['status'] ?? null) === 'connected') {
                Outlook::reportSession('error', 'Browser worker is offline, so Outlook is not being read.');
            }
            return ['status' => 'success', 'message' => 'Worker offline'];
        },
    ],
    // Phase 3: analyse new emails and suggest replies for Working emails.
    'email.ai_queue' => [
        'due' => fn(DateTimeImmutable $n) => DB::tableExists('email_analyses') ? $n->format('Y-m-d H:') . str_pad((string) (intdiv((int) $n->format('i'), 5) * 5), 2, '0', STR_PAD_LEFT) : null,
        'run' => function (): array {
            Outlook::failStaleDrafts();
            return App\Services\EmailIntelligence::runQueue(230);
        },
    ],
    // Phase 3: fresh sync shortly before the daily report, so its totals are current.
    'inbox.pre_report_sync' => [
        'due' => function (DateTimeImmutable $n): ?string {
            [$h, $m] = array_map('intval', explode(':', reportTime()));
            $at = $n->setTime($h, $m)->modify('-20 minutes');
            return $n >= $at && $n < $at->modify('+20 minutes') ? $n->format('Y-m-d') : null;
        },
        'run' => function (): array {
            if ((Outlook::integration('outlook_web')['status'] ?? null) !== 'connected') {
                return ['status' => 'success', 'message' => 'Skipped: Outlook not connected (the report will say so)'];
            }
            return ['status' => 'success', 'message' => 'Queued sync command ' . Outlook::queue('sync_inbox')];
        },
    ],
    // Phase 3: Daily Inbox Overview at the configured time (default 19:30 Asia/Dubai).
    'inbox.daily_report' => [
        'due' => function (DateTimeImmutable $n): ?string {
            if (!DB::tableExists('daily_reports')) {
                return null;
            }
            [$h, $m] = array_map('intval', explode(':', reportTime()));
            return $n >= $n->setTime($h, $m) ? $n->format('Y-m-d') : null;
        },
        'run' => function () use ($now): array {
            // Give the pre-report sync and analysis a last chance to finish.
            App\Services\EmailIntelligence::runQueue(150);
            $date = $now->format('Y-m-d');
            $r = App\Services\DailyReport::generate($date);
            foreach (DB::all("SELECT id FROM users WHERE status = 'active'") as $u) {
                if (App\Core\Auth::userCan((int) $u['id'], 'reports')) {
                    NotificationController::notify((int) $u['id'], 'report.daily', 'Daily Inbox Overview ready' . ($r['status'] === 'incomplete' ? ' (incomplete)' : ''), (string) $r['summary_text'], '/reports/' . $date, $r['status'] === 'complete' ? 'info' : 'warning');
                }
            }
            return ['status' => 'success', 'message' => "Report {$date}: {$r['status']}"];
        },
    ],
];

function reportTime(): string
{
    $t = (string) DB::value("SELECT setting_value FROM settings WHERE setting_key = 'daily_inbox_report_time'");
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '19:30';
}

foreach ($jobs as $name => $job) {
    $slot = ($job['due'])($now);
    if ($slot === null) {
        continue;
    }
    $key = $name . '@' . $slot;
    $already = DB::value("SELECT COUNT(*) FROM job_runs WHERE job = ? AND status IN ('success','running') AND message LIKE ?", [$name, '%[' . $key . ']%']);
    if ($already) {
        continue;
    }
    $id = DB::insert("INSERT INTO job_runs (job, status, message, started_at) VALUES (?, 'running', ?, UTC_TIMESTAMP())", [$name, '[' . $key . ']']);
    try {
        $r = ($job['run'])();
        DB::run('UPDATE job_runs SET status = ?, message = ?, finished_at = UTC_TIMESTAMP() WHERE id = ?', [$r['status'], '[' . $key . '] ' . $r['message'], $id]);
    } catch (Throwable $e) {
        Log::error('Job failed', ['job' => $name, 'error' => $e->getMessage()]);
        DB::run("UPDATE job_runs SET status = 'failed', message = ?, finished_at = UTC_TIMESTAMP() WHERE id = ?", ['[' . $key . '] ' . $e->getMessage(), $id]);
    }
}
