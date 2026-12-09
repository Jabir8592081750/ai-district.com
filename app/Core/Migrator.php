<?php
declare(strict_types=1);

namespace App\Core;

final class Migrator
{
    public static function ensureTable(): void
    {
        DB::pdo()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
               migration VARCHAR(190) NOT NULL PRIMARY KEY,
               applied_at DATETIME NOT NULL
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /** @return string[] pending migration file names */
    public static function pending(): array
    {
        self::ensureTable();
        $applied = array_column(DB::all('SELECT migration FROM schema_migrations'), 'migration');
        $files = array_map('basename', glob(BASE_PATH . '/database/migrations/*.sql') ?: []);
        sort($files);
        return array_values(array_diff($files, $applied));
    }

    /** @return string[] applied in this run */
    public static function migrate(): array
    {
        $done = [];
        foreach (self::pending() as $file) {
            $sql = file_get_contents(BASE_PATH . '/database/migrations/' . $file);
            self::guard($file, $sql);
            foreach (self::split($sql) as $stmt) {
                DB::pdo()->exec($stmt);
            }
            DB::run('INSERT INTO schema_migrations (migration, applied_at) VALUES (?, UTC_TIMESTAMP())', [$file]);
            $done[] = $file;
        }
        return $done;
    }

    /**
     * Refuse migrations that reference another schema or contain destructive
     * statements. Destructive changes need explicit approval and a reviewed script.
     */
    public static function guard(string $file, string $sql): void
    {
        $code = preg_replace('/--[^\n]*/', '', $sql);
        if (preg_match('/\b(DROP\s+(DATABASE|SCHEMA|TABLE)|TRUNCATE|CREATE\s+(DATABASE|SCHEMA)|USE\s+\w|GRANT|REVOKE)\b/i', $code)) {
            throw new \RuntimeException("Migration {$file} contains a statement that is not allowed in automatic migrations.");
        }
        if (preg_match('/feelme/i', $code)) {
            throw new \RuntimeException("Migration {$file} references another project's database.");
        }
        if (preg_match('/\b(FROM|INTO|UPDATE|JOIN|TABLE|EXISTS|REFERENCES)\s+`?\w+`?\s*\.\s*`?\w+/i', $code)) {
            throw new \RuntimeException("Migration {$file} uses a schema-qualified table name.");
        }
    }

    /** Split on semicolons at end of line (our migrations never embed ';\n' in strings). */
    private static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--[^\n]*$/m', '', $sql);
        return array_values(array_filter(array_map('trim', preg_split('/;\s*\n/', $sql . "\n")), fn($s) => $s !== ''));
    }
}
