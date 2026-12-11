<?php
declare(strict_types=1);

// Pair an Outlook worker that runs on THIS server, without any person seeing the token.
// Usage (as root): php bin/pair-worker.php --env=/opt/aid-worker/.env [--name="VPS worker"] [--screen=https://worker.ai-district.com]
// Creates a worker record (only the SHA-256 hash is stored), writes the token straight into the worker's
// private .env (chmod 600), and optionally saves the worker screen address.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

use App\Core\Audit;
use App\Core\DB;

$opts = getopt('', ['env:', 'name::', 'screen::']);
$envPath = $opts['env'] ?? '';
if ($envPath === '' || !is_file($envPath) || !is_writable($envPath)) {
    fwrite(STDERR, "Worker .env not found or not writable: {$envPath}\n");
    exit(1);
}
$name = mb_substr((string) ($opts['name'] ?? 'VPS worker'), 0, 80);
$token = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
$id = DB::insert(
    'INSERT INTO workers (name, token_hash, token_hint, created_by, created_at) VALUES (?, ?, ?, NULL, UTC_TIMESTAMP())',
    [$name, hash('sha256', $token), substr($token, -4)]
);
Audit::record('outlook.worker_paired', 'worker', (string) $id, ['name' => $name, 'via' => 'server cli']);

$lines = array_filter(explode("\n", (string) file_get_contents($envPath)), fn($l) => !str_starts_with($l, 'AID_WORKER_TOKEN='));
$lines[] = 'AID_WORKER_TOKEN=' . $token;
file_put_contents($envPath, implode("\n", $lines) . "\n");
chmod($envPath, 0600);

if (!empty($opts['screen'])) {
    $url = (string) $opts['screen'];
    if (!str_starts_with($url, 'https://') || !filter_var($url, FILTER_VALIDATE_URL)) {
        fwrite(STDERR, "Screen address must start with https://\n");
        exit(1);
    }
    DB::run(
        "INSERT INTO settings (setting_key, setting_value, updated_by, updated_at) VALUES ('worker_view_url', ?, NULL, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)",
        [$url]
    );
}
echo "Worker #{$id} \"{$name}\" paired. Token written to {$envPath} (ending …" . substr($token, -4) . ").\n";
