<?php
// Admin diagnostics from the server shell: php bin/status.php [inspect|commands]
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../app/bootstrap.php';
use App\Core\DB;
$what = $argv[1] ?? 'status';
if ($what === 'inspect') {
    App\Services\Outlook::queue('inspect', ($argv[2] ?? '') === 'thread' ? ['mode' => 'thread'] : [], null, 'inspect-' . ($argv[2] ?? 'list'));
    echo "Queued inspect\n";
} elseif ($what === 'result') {
    echo DB::value("SELECT result_message FROM worker_commands WHERE type = 'inspect' ORDER BY id DESC LIMIT 1"), "\n";
    file_put_contents('/tmp/aid-inspect.txt', (string) DB::value("SELECT result_message FROM worker_commands WHERE type = 'inspect' ORDER BY id DESC LIMIT 1"));
} else {
    foreach (DB::all('SELECT integration_key, status, status_message FROM integrations') as $r) {
        echo str_pad($r['integration_key'], 20), str_pad($r['status'], 13), mb_substr((string) $r['status_message'], 0, 90), "\n";
    }
    $e = DB::one('SELECT COUNT(*) total, SUM(has_working_category) working, SUM(analysed_at IS NOT NULL) analysed, MAX(last_seen_at) last FROM emails');
    echo "emails total={$e['total']} working={$e['working']} analysed={$e['analysed']} last_seen={$e['last']}\n";
    foreach (DB::all('SELECT id, type, status, LEFT(result_message, 100) m, created_at FROM worker_commands ORDER BY id DESC LIMIT 6') as $c) {
        echo "cmd {$c['id']} {$c['type']} {$c['status']} {$c['created_at']} {$c['m']}\n";
    }
    foreach (DB::all('SELECT id, status, seen_count, new_count, LEFT(error_message, 100) err, started_at FROM email_sync_runs ORDER BY id DESC LIMIT 4') as $s) {
        echo "sync {$s['id']} {$s['status']} seen={$s['seen_count']} new={$s['new_count']} {$s['started_at']} {$s['err']}\n";
    }
}
