<?php

declare(strict_types=1);

namespace B24Migrator\Support;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

final class Env
{
    private static bool $loaded = false;

    /** @var array<string, string> */
    private static array $values = [];

    public static function load(?string $envFile = null): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        $path = $envFile ?? (dirname(__DIR__, 2) . '/.env');
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            [$key, $val] = explode('=', $trimmed, 2);
            $key = trim($key);
            $val = trim($val);

            if (
                (str_starts_with($val, '"') && str_ends_with($val, '"'))
                || (str_starts_with($val, "'") && str_ends_with($val, "'"))
            ) {
                $val = substr($val, 1, -1);
            }

            if ($key !== '') {
                self::$values[$key] = $val;
                if (getenv($key) === false) {
                    @putenv("{$key}={$val}");
                }
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        $envVal = getenv($key);
        if ($envVal !== false && $envVal !== '') {
            return (string)$envVal;
        }
        if (isset(self::$values[$key]) && self::$values[$key] !== '') {
            return self::$values[$key];
        }
        return $default;
    }

    public static function getInt(string $key, int $default): int
    {
        $raw = self::get($key);
        return ($raw !== null && is_numeric($raw)) ? (int)$raw : $default;
    }

    public static function getBool(string $key, bool $default): bool
    {
        $raw = self::get($key);
        if ($raw === null) {
            return $default;
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'y', 'on'], true);
    }
}
