<?php
declare(strict_types=1);

// Manual backup of the AI District DB only. Usage: php bin/backup.php [--keep=14]
// The scheduler (bin/cron.php) also runs this nightly at 03:00 Dubai time.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

$keep = 14;
foreach ($argv as $a) {
    if (str_starts_with($a, '--keep=')) {
        $keep = max(1, (int) substr($a, 7));
    }
}
$r = App\Core\Backup::run($keep);
echo "Backup written: {$r['file']} ({$r['bytes']} bytes)\n";
foreach ($r['removed'] as $f) {
    echo "Removed old backup: {$f}\n";
}
