<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Audit trail. Store what happened and to which record, never secrets or message bodies.
 */
final class Audit
{
    public static function record(string $action, ?string $entityType = null, ?string $entityId = null, array $details = [], ?int $userId = null): void
    {
        foreach ($details as $k => $v) {
            if (preg_match('/pass|secret|token|key/i', (string) $k)) {
                $details[$k] = '[redacted]';
            }
        }
        try {
            DB::run(
                'INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, ip_address, user_agent, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                [
                    $userId ?? Auth::id(),
                    $action,
                    $entityType,
                    $entityId,
                    $details ? json_encode($details, JSON_UNESCAPED_SLASHES) : null,
                    Request::ip(),
                    substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                ]
            );
        } catch (\Throwable $e) {
            // Never break the user flow because of audit, but never hide it either.
            Log::error('Audit write failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
