<?php
declare(strict_types=1);

// Usage: php bin/migrate.php [--status]
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

use App\Core\DB;
use App\Core\Migrator;

echo 'Database: ' . DB::value('SELECT DATABASE()') . PHP_EOL;

if (in_array('--status', $argv, true)) {
    $p = Migrator::pending();
    echo $p ? "Pending:\n  " . implode("\n  ", $p) . PHP_EOL : "No pending migrations.\n";
    exit(0);
}
$done = Migrator::migrate();
echo $done ? "Applied:\n  " . implode("\n  ", $done) . PHP_EOL : "Nothing to migrate.\n";
