<?php
declare(strict_types=1);

// Usage: php bin/check-isolation.php   (exit code 0 = isolated, 2 = problem)
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

$r = App\Core\Isolation::check();
echo "Connected database: {$r['database']}\n";
echo 'Databases visible to this user: ' . implode(', ', $r['visible']) . "\n";
echo "Grants:\n  " . implode("\n  ", $r['grants']) . "\n";
if ($r['ok']) {
    echo "PASS: the AI District user is confined to its own database.\n";
    exit(0);
}
echo "FAIL:\n  - " . implode("\n  - ", $r['problems']) . "\n";
exit(2);
