<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\DB;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Services\Outlook;

/**
 * HTTPS API used by the separately hosted Outlook browser worker.
 * Auth: "Authorization: Bearer <pairing token>" (only its SHA-256 is stored).
 * The worker pulls work; the app never needs to reach the worker.
 */
final class WorkerApiController
{
    private static array $worker;

    public static function handle(string $action, array $params = []): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        try {
            self::authenticate();
            $body = self::body();
            $out = match ($action) {
                'heartbeat' => self::heartbeat($body),
                'session' => self::session($body),
                'claim' => ['command' => Outlook::claim((int) self::$worker['id'])],
                'finish' => self::finish((int) $params['id'], $body),
                'sync_start' => ['run_id' => Outlook::startSync(isset($body['command_id']) ? (int) $body['command_id'] : null)],
                'sync_items' => self::syncItems((int) $params['id'], $body),
                'sync_finish' => self::syncFinish((int) $params['id'], $body),
                'thread' => ['messages' => \App\Services\EmailThread::store((string) ($body['item_id'] ?? ''), is_array($body['messages'] ?? null) ? array_slice($body['messages'], 0, 100) : [])],
                default => throw new \DomainException('Unknown action', 404),
            };
            echo json_encode(['ok' => true] + $out);
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            http_response_code($code >= 400 && $code < 600 ? $code : 500);
            echo json_encode(['ok' => false, 'error' => $code >= 400 && $code < 500 ? $e->getMessage() : 'Server error']);
            if ($code < 400 || $code >= 500) {
                \App\Core\Log::error('Worker API error', ['action' => $action, 'error' => $e->getMessage()]);
            }
        }
    }

    private static function authenticate(): void
    {
        $bucket = 'worker-auth:' . Request::ip();
        if (RateLimiter::tooMany($bucket, 20, 15)) {
            throw new \DomainException('Too many failed attempts', 429);
        }
        $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($hdr === '' && !empty($_SERVER['HTTP_X_WORKER_TOKEN'])) {
            $hdr = 'Bearer ' . $_SERVER['HTTP_X_WORKER_TOKEN']; // some hosts strip Authorization
        }
        if (!preg_match('/^Bearer\s+([A-Za-z0-9_\-]{40,128})$/', $hdr, $m)) {
            RateLimiter::hit($bucket);
            throw new \DomainException('Missing or malformed token', 401);
        }
        $w = DB::one('SELECT * FROM workers WHERE token_hash = ? AND revoked_at IS NULL', [hash('sha256', $m[1])]);
        if (!$w) {
            RateLimiter::hit($bucket);
            throw new \DomainException('Invalid token', 401);
        }
        self::$worker = $w;
    }

    private static function body(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        if (strlen($raw) > 20_000_000) {
            throw new \DomainException('Payload too large', 413);
        }
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \DomainException('Body must be JSON', 400);
        }
        return $data;
    }

    private static function heartbeat(array $b): array
    {
        DB::run('UPDATE workers SET last_seen_at = UTC_TIMESTAMP(), last_ip = ?, version = ? WHERE id = ?', [
            Request::ip(), mb_substr((string) ($b['version'] ?? ''), 0, 40), self::$worker['id'],
        ]);
        Outlook::setIntegration('outlook_worker', 'connected', 'Worker "' . self::$worker['name'] . '" online', true);
        if (isset($b['session_state'])) {
            Outlook::reportSession((string) $b['session_state'], isset($b['message']) ? (string) $b['message'] : null);
        }
        return ['settings' => Outlook::workerSettings(), 'server_time' => gmdate('c')];
    }

    private static function session(array $b): array
    {
        Outlook::reportSession((string) ($b['state'] ?? ''), isset($b['message']) ? (string) $b['message'] : null);
        return [];
    }

    private static function finish(int $id, array $b): array
    {
        Outlook::finish($id, (int) self::$worker['id'], (bool) ($b['ok'] ?? false), isset($b['message']) ? (string) $b['message'] : null);
        $cmd = DB::one('SELECT type, status FROM worker_commands WHERE id = ?', [$id]);
        Audit::record('outlook.command_' . ($cmd['status'] ?? 'unknown'), 'worker_command', (string) $id, ['type' => $cmd['type'] ?? null]);
        return [];
    }

    private static function syncItems(int $runId, array $b): array
    {
        $items = $b['items'] ?? null;
        if (!is_array($items) || count($items) > 200) {
            throw new \DomainException('items must be an array of at most 200 emails', 422);
        }
        if (!DB::value("SELECT id FROM email_sync_runs WHERE id = ? AND status = 'running'", [$runId])) {
            throw new \DomainException('Sync run is not running', 409);
        }
        return Outlook::ingest($runId, $items);
    }

    private static function syncFinish(int $runId, array $b): array
    {
        $status = in_array($b['status'] ?? '', ['success', 'partial', 'failed'], true) ? $b['status'] : 'failed';
        $removed = 0;
        // Only reconcile when the worker confirms it read the complete Working-category list.
        if (!empty($b['working_scan_complete']) && isset($b['working_item_ids']) && is_array($b['working_item_ids'])) {
            $removed = Outlook::reconcileWorking(array_map('strval', $b['working_item_ids']));
        }
        Outlook::finishSync($runId, $status, isset($b['error']) ? mb_substr((string) $b['error'], 0, 2000) : null);
        Audit::record('outlook.sync_' . $status, 'email_sync_run', (string) $runId, ['working_removed' => $removed]);
        return ['working_removed' => $removed];
    }
}
