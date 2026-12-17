<?php

declare(strict_types=1);

namespace App\Config;

final class Env
{
    private static bool $loaded = false;
    /** @var array<string, string> */
    private static array $values = [];

    public static function load(?string $baseDir = null): void
    {
        if (self::$loaded) {
            return;
        }

        $rootDir = $baseDir ?? dirname(__DIR__, 2);
        $candidates = [
            $rootDir . DIRECTORY_SEPARATOR . '.env',
            dirname($rootDir) . DIRECTORY_SEPARATOR . '.env',
        ];

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                $lines = file($path, FILE_IGNORE_NEW_LINES);
                if ($lines !== false) {
                    foreach ($lines as $line) {
                        $line = ltrim($line, "\xEF\xBB\xBF");
                        $trimmed = trim($line);
                        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                            continue;
                        }
                        $eqPos = strpos($trimmed, '=');
                        if ($eqPos === false || $eqPos === 0) {
                            continue;
                        }
                        $key = trim(substr($trimmed, 0, $eqPos));
                        $val = substr($trimmed, $eqPos + 1);
                        if (!in_array($key, ['MYSQL_PASSWORD', 'JWT_SECRET_KEY'], true)) {
                            $val = trim($val);
                        } else {
                            $val = rtrim($val, "\r\n");
                        }

                        // Strip inline comments for unquoted non-secret values
                        if ($val !== '' && $val[0] !== '"' && $val[0] !== "'" && !in_array($key, ['MYSQL_PASSWORD', 'JWT_SECRET_KEY'], true)) {
                            $hashPos = strpos($val, ' #');
                            if ($hashPos !== false) {
                                $val = trim(substr($val, 0, $hashPos));
                            }
                        }

                        // Strip surrounding quotes if present
                        if (
                            (str_starts_with($val, '"') && str_ends_with($val, '"') && strlen($val) >= 2) ||
                            (str_starts_with($val, "'") && str_ends_with($val, "'") && strlen($val) >= 2)
                        ) {
                            $val = substr($val, 1, -1);
                        }

                        self::$values[$key] = $val;
                    }
                }
                break;
            }
        }

        self::$loaded = true;
    }

    public static function get(string $key, string $default = ''): string
    {
        self::load();
        $envVal = getenv($key);
        if ($envVal !== false && $envVal !== '') {
            return (string) $envVal;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string) $_SERVER[$key];
        }
        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }
        return $default;
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $val = self::get($key, '');
        return is_numeric($val) ? (int) $val : $default;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $raw = strtolower(trim(self::get($key, $default ? 'true' : 'false')));
        return !in_array($raw, ['false', '0', 'no', 'off', ''], true);
    }

    public static function mysqlHost(): string
    {
        return self::get('MYSQL_HOST', '127.0.0.1');
    }

    public static function mysqlPort(): int
    {
        return self::getInt('MYSQL_PORT', 3306);
    }

    public static function mysqlUser(): string
    {
        return self::get('MYSQL_USER', 'root');
    }

    public static function mysqlPassword(): string
    {
        return self::get('MYSQL_PASSWORD', '');
    }

    public static function mysqlDatabase(): string
    {
        return self::get('MYSQL_DATABASE', 'gmu_fuel_management');
    }

    public static function jwtSecretKey(): string
    {
        return self::get('JWT_SECRET_KEY', 'jwt-college-fuel-auth-token-super-secure-key-2026');
    }

    public static function port(): int
    {
        return self::getInt('PORT', 5000);
    }

    public static function uploadFolder(): string
    {
        $raw = self::get('UPLOAD_FOLDER', 'uploads/bills');
        $rootDir = dirname(__DIR__, 2);
        $isAbsolute = preg_match('/^([A-Za-z]:[\\\\\\/]|\\/)/', $raw) === 1;
        $path = $isAbsolute ? $raw : $rootDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $raw);
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        return realpath($path) ?: $path;
    }

    public static function maxContentLength(): int
    {
        return self::getInt('MAX_CONTENT_LENGTH', 16777216);
    }

    /** @return list<string> */
    public static function allowedExtensions(): array
    {
        $raw = self::get('ALLOWED_EXTENSIONS', 'png,jpg,jpeg,webp,pdf');
        $parts = array_filter(array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $raw)));
        return array_values($parts);
    }
}
