<?php

declare(strict_types=1);

final class Environment
{
    private const ALLOWED_VARIABLES = [
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'APP_BASE_URL',
        'SMTP_HOST',
        'SMTP_PORT',
        'SMTP_USERNAME',
        'SMTP_PASSWORD',
        'SMTP_ENCRYPTION',
        'SMTP_FROM_EMAIL',
        'SMTP_FROM_NAME',
    ];

    private static bool $loaded = false;
    private static array $values = [];

    public static function get(string $name): string
    {
        if (!in_array($name, self::ALLOWED_VARIABLES, true)) {
            throw new InvalidArgumentException('Unsupported application configuration key.');
        }

        $processValue = getenv($name);
        if ($processValue !== false) {
            return $processValue;
        }

        self::load();
        return self::$values[$name] ?? '';
    }

    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
        if (!@file_exists($path)) {
            self::$loaded = true;
            return;
        }
        if (!@is_file($path) || !@is_readable($path)) {
            throw new RuntimeException('Application configuration is unavailable.');
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            throw new RuntimeException('Application configuration is unavailable.');
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            if (!in_array($name, self::ALLOWED_VARIABLES, true) || getenv($name) !== false) {
                continue;
            }

            $value = trim($value);
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = substr($value, -1);
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new RuntimeException('Application configuration is invalid.');
            }

            self::$values[$name] = $value;
        }

        self::$loaded = true;
    }
}
