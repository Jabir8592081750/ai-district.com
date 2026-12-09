<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;

/**
 * Single connection to the dedicated AI District database.
 *
 * Isolation guards:
 *  - Refuses to connect unless DB_DATABASE ends with DB_REQUIRED_SUFFIX (default "ai_district").
 *  - Refuses any database name containing "feelme".
 *  - All queries are unqualified (no db.table), so they can only hit the selected schema.
 */
final class DB
{
    private static ?PDO $pdo = null;

    public static function assertIsolatedName(string $name, string $suffix): void
    {
        if ($name === '' || !str_ends_with(strtolower($name), strtolower($suffix))) {
            throw new RuntimeException("Refusing to connect: DB_DATABASE must end with '{$suffix}'.");
        }
        if (str_contains(strtolower($name), 'feelme')) {
            throw new RuntimeException('Refusing to connect: database name is not an AI District database.');
        }
    }

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $name = (string) Env::get('DB_DATABASE', '');
        self::assertIsolatedName($name, (string) Env::get('DB_REQUIRED_SUFFIX', 'ai_district'));

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            Env::get('DB_HOST', 'localhost'),
            Env::int('DB_PORT', 3306),
            $name
        );
        $pdo = new PDO($dsn, (string) Env::get('DB_USERNAME', ''), (string) Env::get('DB_PASSWORD', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        self::$pdo = $pdo;
        return $pdo;
    }

    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function insert(string $sql, array $params = []): int
    {
        self::run($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    public static function tableExists(string $table): bool
    {
        return (bool) self::value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
