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
            $j = DB::run("DELETE FROM job_runs WHERE job = 'scheduler.heartbeat' AND started_at < (UTC_TIMESTAMP() - INTERVAL 2 DAY)")->rowCount();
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
    // Phase 3 adds 'inbox.daily_report' due at 19:30 Asia/Dubai.
];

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
