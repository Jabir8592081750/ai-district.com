<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Verifies that the AI District DB user is confined to the AI District database.
 * It never opens, queries or names another project's database: it only reads
 * what the server reports for the current user (SHOW DATABASES / SHOW GRANTS).
 */
final class Isolation
{
    /** @return array{ok:bool, database:string, visible:string[], grants:string[], problems:string[]} */
    public static function check(): array
    {
        $db = (string) DB::value('SELECT DATABASE()');
        $visible = array_map(fn($r) => (string) array_values($r)[0], DB::all('SHOW DATABASES'));
        $grants = array_map(fn($r) => (string) array_values($r)[0], DB::all('SHOW GRANTS FOR CURRENT_USER()'));

        $problems = [];
        $suffix = (string) Env::get('DB_REQUIRED_SUFFIX', 'ai_district');
        if (!str_ends_with(strtolower($db), strtolower($suffix))) {
            $problems[] = "Connected database '{$db}' is not the AI District database.";
        }
        $others = array_values(array_diff($visible, [$db, 'information_schema', 'performance_schema']));
        if ($others) {
            $problems[] = 'The AI District user can see other databases: ' . implode(', ', $others);
        }
        foreach ($grants as $g) {
            if (preg_match('/ON \*\.\*/i', $g) && !preg_match('/GRANT USAGE ON \*\.\*/i', $g)) {
                $problems[] = 'The AI District user has global privileges: ' . preg_replace("/IDENTIFIED BY .*/i", '', $g);
            }
            if (preg_match('/WITH GRANT OPTION/i', $g)) {
                $problems[] = 'The AI District user can grant privileges to others.';
            }
        }
        return ['ok' => !$problems, 'database' => $db, 'visible' => $visible, 'grants' => array_map(fn($g) => preg_replace("/IDENTIFIED BY .*/i", 'IDENTIFIED BY [redacted]', $g), $grants), 'problems' => $problems];
    }
}
