<?php

declare(strict_types=1);

namespace App\Config;

use PDO;
use PDOException;
use PDOStatement;

final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $host = Env::mysqlHost();
        $port = Env::mysqlPort();
        $dbName = Env::mysqlDatabase();
        $user = Env::mysqlUser();
        $pass = Env::mysqlPassword();

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $dbName);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            $pdo->exec("SET time_zone = '+00:00'");
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            self::$pdo = $pdo;
            return self::$pdo;
        } catch (PDOException $e) {
            throw new PDOException(
                sprintf('Failed to connect to local MySQL database (%s@%s:%d/%s): %s', $user, $host, $port, $dbName, $e->getMessage()),
                (int) $e->getCode(),
                $e
            );
        }
    }

    public static function close(): void
    {
        self::$pdo = null;
    }

    /**
     * Executes a prepared SQL statement safely.
     * Supports repeated named parameters (e.g. :id used multiple times) even with native prepares enabled.
     *
     * @param array<string, mixed> $params
     */
    public static function execute(string $sql, array $params = []): PDOStatement
    {
        $pdo = self::connection();
        [$rewrittenSql, $boundParams] = self::expandNamedParams($sql, $params);
        $stmt = $pdo->prepare($rewrittenSql);
        foreach ($boundParams as $key => $val) {
            $paramKey = str_starts_with($key, ':') ? $key : ':' . $key;
            if (is_bool($val)) {
                $stmt->bindValue($paramKey, $val ? 1 : 0, PDO::PARAM_INT);
            } elseif ($val === null) {
                $stmt->bindValue($paramKey, null, PDO::PARAM_NULL);
            } elseif (is_int($val)) {
                $stmt->bindValue($paramKey, $val, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($paramKey, (string) $val, PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public static function queryRows(string $sql, array $params = []): array
    {
        $stmt = self::execute($sql, $params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public static function queryOne(string $sql, array $params = []): ?array
    {
        $stmt = self::execute($sql, $params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function lastInsertId(): int
    {
        return (int) self::connection()->lastInsertId();
    }

    /**
     * Expands repeated :named placeholders outside quoted literals so native MySQL
     * prepared statements never fail with HY093.
     *
     * @param array<string, mixed> $params
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function expandNamedParams(string $sql, array $params): array
    {
        if ($params === []) {
            return [$sql, []];
        }

        $normalized = [];
        foreach ($params as $k => $v) {
            $clean = ltrim((string) $k, ':');
            $normalized[$clean] = $v;
        }

        $counts = [];
        $bound = [];
        $len = strlen($sql);
        $out = '';
        $inSingle = false;
        $inDouble = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($ch === "'" && !$inDouble) {
                $escaped = $i > 0 && $sql[$i - 1] === '\\';
                if (!$escaped) {
                    $inSingle = !$inSingle;
                }
                $out .= $ch;
                continue;
            }
            if ($ch === '"' && !$inSingle) {
                $escaped = $i > 0 && $sql[$i - 1] === '\\';
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
                $out .= $ch;
                continue;
            }

            if (!$inSingle && !$inDouble && $ch === ':' && $i + 1 < $len && (ctype_alpha($sql[$i + 1]) || $sql[$i + 1] === '_')) {
                $j = $i + 1;
                while ($j < $len && (ctype_alnum($sql[$j]) || $sql[$j] === '_')) {
                    $j++;
                }
                $name = substr($sql, $i + 1, $j - $i - 1);
                if (array_key_exists($name, $normalized)) {
                    $idx = $counts[$name] ?? 0;
                    $counts[$name] = $idx + 1;
                    $uniqueName = $idx === 0 ? $name : $name . '__' . $idx;
                    $bound[$uniqueName] = $normalized[$name];
                    $out .= ':' . $uniqueName;
                    $i = $j - 1;
                    continue;
                }
            }
            $out .= $ch;
        }

        return [$out, $bound];
    }
}
