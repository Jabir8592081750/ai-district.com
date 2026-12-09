<?php
declare(strict_types=1);

/**
 * Logical backup of the AI District database ONLY (the one in .env).
 * Writes backups/ai_district-YYYYmmdd-HHMMSS.sql.gz outside the web root.
 * Uses PDO so it works on shared hosting without mysqldump.
 * Usage: php bin/backup.php [--keep=14]
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

use App\Core\DB;

$keep = 14;
foreach ($argv as $a) {
    if (str_starts_with($a, '--keep=')) {
        $keep = max(1, (int) substr($a, 7));
    }
}
$dir = STORAGE_PATH . '/backups';
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$db = (string) DB::value('SELECT DATABASE()');
$file = $dir . '/ai_district-' . gmdate('Ymd-His') . '.sql.gz';
$gz = gzopen($file, 'wb6');
gzwrite($gz, "-- AI District backup of `{$db}` at " . gmdate('c') . " UTC\nSET FOREIGN_KEY_CHECKS=0;\n");

$pdo = DB::pdo();
foreach (DB::all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name") as $row) {
    $t = $row['t'];
    $create = DB::one("SHOW CREATE TABLE `{$t}`");
    gzwrite($gz, "\n-- Table {$t}\n" . str_replace('CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', $create['Create Table']) . ";\n");
    $stmt = $pdo->query("SELECT * FROM `{$t}`");
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r);
        gzwrite($gz, "INSERT IGNORE INTO `{$t}` (`" . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', $vals) . ");\n");
    }
}
gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
gzclose($gz);
chmod($file, 0600);
echo "Backup written: {$file} (" . filesize($file) . " bytes)\n";

$all = glob($dir . '/ai_district-*.sql.gz') ?: [];
rsort($all);
foreach (array_slice($all, $keep) as $old) {
    unlink($old);
    echo "Removed old backup: " . basename($old) . "\n";
}
