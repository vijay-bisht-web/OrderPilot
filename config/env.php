<?php

/**
 * Reads a setting from the real environment first (used by tests and servers),
 * then from the .env file. The file is read only once per request.
 */
function env(string $key, ?string $default = null): ?string
{
    static $file = null;

    if ($file === null) {
        $path = __DIR__ . '/../.env';
        $file = is_readable($path) ? (parse_ini_file($path, false, INI_SCANNER_RAW) ?: []) : [];
    }

    $fromEnvironment = getenv($key);

    if ($fromEnvironment !== false && $fromEnvironment !== '') {
        return $fromEnvironment;
    }

    $value = $file[$key] ?? null;

    return ($value === null || $value === '') ? $default : (string) $value;
}
