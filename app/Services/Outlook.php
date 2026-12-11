<?php
declare(strict_types=1);

namespace App\Services;

use App\Controllers\NotificationController;
use App\Core\Audit;
use App\Core\DB;

/**
 * Outlook integration state, command queue and email ingest.
 * All Outlook access happens in the separately hosted browser worker; this class
 * only records what the worker reports and what the user asks it to do.
 */
final class Outlook
{
    public const SESSION_STATES = ['connected', 'disconnected', 'error', 'expired'];

    // ---- integration status -------------------------------------------------

    public static function setIntegration(string $key, string $status, ?string $message, bool $success = false): void
    {
        DB::run(
            'INSERT INTO integrations (integration_key, status, status_message, last_checked_at, last_success_at, updated_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), ' . ($success ? 'UTC_TIMESTAMP()' : 'NULL') . ', UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE status = VALUES(status), status_message = VALUES(status_message),
               last_checked_at = VALUES(last_checked_at), updated_at = VALUES(updated_at)'
               . ($success ? ', last_success_at = VALUES(last_success_at)' : ''),
            [$key, $status, $message !== null ? mb_substr($message, 0, 255) : null]
        );
    }

    public static function integration(string $key): ?array
    {
        return DB::one('SELECT * FROM integrations WHERE integration_key = ?', [$key]);
    }

    /** Called when the worker reports the Outlook Web session state. */
    public static function reportSession(string $state, ?string $message): void
    {
        if (!in_array($state, self::SESSION_STATES, true)) {
            throw new \InvalidArgumentException('Unknown session state');
        }
        $prev = self::integration('outlook_web');
        self::setIntegration('outlook_web', $state, $message, $state === 'connected');
        if (($prev['status'] ?? null) !== $state) {
            Audit::record('outlook.session_' . $state, 'integration', 'outlook_web', ['message' => $message], null);
            if (in_array($state, ['expired', 'error'], true) && ($prev['status'] ?? null) === 'connected') {
                self::notifyAdmins(
                    'outlook.session',
                    $state === 'expired' ? 'Outlook session expired' : 'Outlook connection problem',
                    ($message ?: 'The Outlook Web session is no longer usable.') . ' Open Work Emails and press Reconnect.',
                    '/emails',
                    'warning'
                );
            }
        }
    }

    // ---- command queue -------------------------------------------------------

    /** Queue a command unless an identical one is already waiting. Returns the command id. */
    public static function queue(string $type, array $payload = [], ?int $userId = null, ?string $dedupe = null): int
    {
        $dedupe ??= $type;
        $existing = DB::value(
            "SELECT id FROM worker_commands WHERE type = ? AND dedupe_key = ? AND status IN ('queued','claimed') LIMIT 1",
            [$type, $dedupe]
        );
        if ($existing) {
            return (int) $existing;
        }
        if ($type === 'disconnect') {
            // A disconnect supersedes queued work.
            DB::run("UPDATE worker_commands SET status = 'cancelled', finished_at = UTC_TIMESTAMP(), result_message = 'Cancelled by disconnect' WHERE status = 'queued'");
        }
        return DB::insert(
            "INSERT INTO worker_commands (type, payload, dedupe_key, status, requested_by, created_at) VALUES (?, ?, ?, 'queued', ?, UTC_TIMESTAMP())",
            [$type, $payload ? json_encode($payload) : null, $dedupe, $userId]
        );
    }

    /** Worker claims the oldest queued command. Stale claims (>15 min) are re-queued up to 3 attempts. */
    public static function claim(int $workerId): ?array
    {
        DB::run("UPDATE worker_commands SET status = 'queued' WHERE status = 'claimed' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND attempts < 3");
        DB::run("UPDATE worker_commands SET status = 'failed', finished_at = UTC_TIMESTAMP(), result_message = 'Worker did not finish after 3 attempts' WHERE status = 'claimed' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND attempts >= 3");
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        $cmd = DB::one("SELECT * FROM worker_commands WHERE status = 'queued' ORDER BY id LIMIT 1 FOR UPDATE");
        if (!$cmd) {
            $pdo->commit();
            return null;
        }
        DB::run("UPDATE worker_commands SET status = 'claimed', claimed_at = UTC_TIMESTAMP(), attempts = attempts + 1, worker_id = ? WHERE id = ?", [$workerId, $cmd['id']]);
        $pdo->commit();
        $cmd['payload'] = $cmd['payload'] ? json_decode($cmd['payload'], true) : new \stdClass();
        $cmd['settings'] = self::workerSettings();
        return $cmd;
    }

    public static function finish(int $commandId, int $workerId, bool $ok, ?string $message): void
    {
        DB::run(
            "UPDATE worker_commands SET status = ?, result_message = ?, finished_at = UTC_TIMESTAMP()
              WHERE id = ? AND worker_id = ? AND status = 'claimed'",
            [$ok ? 'succeeded' : 'failed', $message !== null ? mb_substr($message, 0, 20000) : null, $commandId, $workerId]
        );
        $cmd = DB::one('SELECT * FROM worker_commands WHERE id = ?', [$commandId]);
        if ($cmd && $cmd['type'] === 'save_draft' && in_array($cmd['status'], ['succeeded', 'failed'], true)) {
            EmailIntelligence::onDraftResult($cmd, $cmd['status'] === 'succeeded', $message);
        }
    }

    /** Commands that ran out of attempts must not leave a reply stuck in "Saving to Outlook". */
    public static function failStaleDrafts(): void
    {
        foreach (DB::all("SELECT r.id, c.id AS cid FROM email_replies r JOIN worker_commands c ON c.id = r.command_id WHERE r.status = 'Saving to Outlook' AND c.status IN ('failed','cancelled')") as $r) {
            $cmd = DB::one('SELECT * FROM worker_commands WHERE id = ?', [$r['cid']]);
            EmailIntelligence::onDraftResult($cmd, false, $cmd['result_message'] ?: 'The draft command was cancelled.');
        }
    }

    /** Settings the worker needs; nothing secret. */
    public static function workerSettings(): array
    {
        $s = [];
        foreach (DB::all("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('inbox_excluded_folders','working_category_name','inbox_scope','outlook_url')") as $r) {
            $s[$r['setting_key']] = $r['setting_value'];
        }
        return [
            'outlook_url' => $s['outlook_url'] ?? 'https://outlook.office.com',
            'inbox_scope' => $s['inbox_scope'] ?? 'root_only',
            'excluded_folders' => json_decode($s['inbox_excluded_folders'] ?? '[]', true) ?: [],
            'working_category' => $s['working_category_name'] ?? 'Working',
        ];
    }

    // ---- email ingest --------------------------------------------------------

    public static function startSync(?int $commandId, string $folder = 'Inbox'): int
    {
        return DB::insert("INSERT INTO email_sync_runs (command_id, status, folder, started_at) VALUES (?, 'running', ?, UTC_TIMESTAMP())", [$commandId, $folder]);
    }

    /**
     * Upsert a batch of emails reported by the worker for the ROOT Inbox.
     * Items from excluded folders are rejected here too, as a second line of defence.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{new:int, updated:int, skipped:int}
     */
    public static function ingest(int $runId, array $items): array
    {
        $settings = self::workerSettings();
        $excluded = array_map('mb_strtolower', $settings['excluded_folders']);
        $working = mb_strtolower($settings['working_category']);
        $new = $updated = $skipped = 0;

        foreach ($items as $it) {
            $folder = mb_substr(trim((string) ($it['folder'] ?? 'Inbox')), 0, 100) ?: 'Inbox';
            $itemId = isset($it['item_id']) ? mb_substr((string) $it['item_id'], 0, 255) : null;
            if (mb_strtolower($folder) !== 'inbox' || in_array(mb_strtolower($folder), $excluded, true) || !$itemId) {
                $skipped++;
                continue;
            }
            $key = hash('sha256', 'Inbox|' . $itemId);
            $categories = array_values(array_filter(array_map(fn($c) => mb_substr(trim((string) $c), 0, 60), (array) ($it['categories'] ?? []))));
            $hasWorking = in_array($working, array_map('mb_strtolower', $categories), true) ? 1 : 0;
            $received = self::parseTime($it['received_at'] ?? null);

            $row = DB::one('SELECT id, has_working_category, workflow_status FROM emails WHERE external_key = ?', [$key]);
            $fields = [
                'outlook_item_id' => $itemId,
                'conversation_id' => isset($it['conversation_id']) ? mb_substr((string) $it['conversation_id'], 0, 255) : null,
                'sender_name' => self::str($it['sender_name'] ?? null, 200),
                'sender_email' => self::str($it['sender_email'] ?? null, 255),
                'recipients' => isset($it['recipients']) ? self::str(is_array($it['recipients']) ? implode(', ', $it['recipients']) : (string) $it['recipients'], 5000) : null,
                'subject' => self::str($it['subject'] ?? null, 500),
                'preview' => self::str($it['preview'] ?? null, 2000),
                'received_at' => $received,
                'is_unread' => !empty($it['is_unread']) ? 1 : 0,
                'is_flagged' => !empty($it['is_flagged']) ? 1 : 0,
                'has_attachments' => !empty($it['has_attachments']) ? 1 : 0,
                'categories' => $categories ? implode(', ', $categories) : null,
                'has_working_category' => $hasWorking,
            ];
            if (isset($it['body_text']) && $it['body_text'] !== '') {
                $fields['body_text'] = self::str($it['body_text'], 1000000);
            }

            if (!$row) {
                $cols = array_keys($fields);
                $id = DB::insert(
                    'INSERT INTO emails (external_key, folder, ' . implode(', ', $cols) . ', working_detected_at, first_seen_at, last_seen_at)
                     VALUES (?, ?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ' . ($hasWorking ? 'UTC_TIMESTAMP()' : 'NULL') . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                    array_merge([$key, 'Inbox'], array_values($fields))
                );
                self::event($id, 'email.registered', ['run' => $runId]);
                if ($hasWorking) {
                    self::event($id, 'working.added', []);
                    EmailIntelligence::queueThreadRead($id, $itemId);
                }
                $new++;
                continue;
            }

            $sets = implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($fields)));
            $extra = '';
            if ($hasWorking && !(int) $row['has_working_category']) {
                $extra = ', working_detected_at = UTC_TIMESTAMP(), working_removed_at = NULL';
                self::event((int) $row['id'], 'working.added', []);
                EmailIntelligence::queueThreadRead((int) $row['id'], $itemId);
            } elseif (!$hasWorking && (int) $row['has_working_category']) {
                $extra = ', working_removed_at = UTC_TIMESTAMP()';
                self::event((int) $row['id'], 'working.removed', ['previous_status' => $row['workflow_status']]);
                // Stop further processing but keep history. Saved/completed items stay as they are.
                if (in_array($row['workflow_status'], ['New', 'Analysing', 'Action Required', 'Draft Generated', 'Ready for Review', 'Approved'], true)) {
                    $extra .= ", workflow_status = 'Paused'";
                }
            }
            DB::run("UPDATE emails SET {$sets}, last_seen_at = UTC_TIMESTAMP(){$extra} WHERE id = ?", array_merge(array_values($fields), [(int) $row['id']]));
            $updated++;
        }

        DB::run(
            'UPDATE email_sync_runs SET seen_count = seen_count + ?, new_count = new_count + ?, updated_count = updated_count + ?, skipped_count = skipped_count + ? WHERE id = ?',
            [count($items), $new, $updated, $skipped, $runId]
        );
        return ['new' => $new, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Items that had the Working category but were absent from a complete category scan
     * have lost it. Only call with complete=true when the worker read the whole result list.
     *
     * @param string[] $presentItemIds
     */
    public static function reconcileWorking(array $presentItemIds): int
    {
        $keys = array_map(fn($id) => hash('sha256', 'Inbox|' . $id), $presentItemIds);
        $rows = DB::all('SELECT id, external_key, workflow_status FROM emails WHERE has_working_category = 1');
        $n = 0;
        foreach ($rows as $r) {
            if (in_array($r['external_key'], $keys, true)) {
                continue;
            }
            $pause = in_array($r['workflow_status'], ['New', 'Analysing', 'Action Required', 'Draft Generated', 'Ready for Review', 'Approved'], true);
            DB::run(
                'UPDATE emails SET has_working_category = 0, working_removed_at = UTC_TIMESTAMP()' . ($pause ? ", workflow_status = 'Paused'" : '') . ' WHERE id = ?',
                [$r['id']]
            );
            self::event((int) $r['id'], 'working.removed', ['previous_status' => $r['workflow_status'], 'via' => 'category_scan']);
            $n++;
        }
        return $n;
    }

    public static function finishSync(int $runId, string $status, ?string $error): void
    {
        DB::run('UPDATE email_sync_runs SET status = ?, error_message = ?, finished_at = UTC_TIMESTAMP() WHERE id = ?', [$status, $error, $runId]);
        if ($status === 'success' || $status === 'partial') {
            $run = DB::one('SELECT * FROM email_sync_runs WHERE id = ?', [$runId]);
            self::setIntegration('outlook_sync', $status === 'success' ? 'connected' : 'error',
                sprintf('Last sync %s: %d seen, %d new%s', $status, $run['seen_count'], $run['new_count'], $error ? " ({$error})" : ''), true);
        } else {
            self::setIntegration('outlook_sync', 'error', 'Last sync failed: ' . ($error ?: 'unknown error'));
            self::notifyAdmins('outlook.sync_failed', 'Email sync failed', $error ?: 'The worker could not read the Inbox.', '/emails', 'error');
        }
    }

    // ---- helpers ------------------------------------------------------------

    private static function event(int $emailId, string $event, array $details): void
    {
        DB::run('INSERT INTO email_events (email_id, event, details, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$emailId, $event, $details ? json_encode($details) : null]);
    }

    private static function str(mixed $v, int $max): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = trim((string) $v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Accepts ISO-8601 with offset; stores UTC. Returns null if unparseable rather than guessing. */
    private static function parseTime(mixed $v): ?string
    {
        if (!is_string($v) || $v === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($v))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function notifyAdmins(string $type, string $title, string $body, string $link, string $severity): void
    {
        // One unread notification of a type at a time, so a flapping session doesn't spam.
        foreach (DB::all("SELECT id FROM users WHERE role = 'admin' AND status = 'active'") as $a) {
            $dup = DB::value('SELECT id FROM notifications WHERE user_id = ? AND type = ? AND read_at IS NULL LIMIT 1', [$a['id'], $type]);
            if (!$dup) {
                NotificationController::notify((int) $a['id'], $type, $title, $body, $link, $severity);
            }
        }
    }

    /**
     * Signed, short-lived address of the worker screen (noVNC), for embedding in Work Emails.
     * The worker verifies the signature with the hash of its own pairing token, so no secret is exposed.
     */
    public static function workerScreenUrl(int $ttl = 600): ?string
    {
        $base = (string) DB::value("SELECT setting_value FROM settings WHERE setting_key = 'worker_view_url'");
        if ($base === '' || !str_starts_with($base, 'https://')) {
            return null;
        }
        $key = DB::value('SELECT token_hash FROM workers WHERE revoked_at IS NULL ORDER BY last_seen_at DESC, id DESC LIMIT 1');
        if (!$key) {
            return null;
        }
        $exp = time() + $ttl;
        $sig = hash_hmac('sha256', 'view|' . $exp, (string) $key);
        return rtrim($base, '/') . '/?aid_view=' . $exp . '.' . $sig;
    }
}
