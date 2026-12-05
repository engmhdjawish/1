<?php

declare(strict_types=1);

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "missing config.php — copy config.example.php to config.php\n";
    exit;
}

/** @var array<string, mixed> $LIGHT_PORTAL_CONFIG */
$LIGHT_PORTAL_CONFIG = require $configPath;

spl_autoload_register(static function (string $class): void {
    $prefix = 'LightPortal\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $path = __DIR__ . '/src/' . $relative . '.php';
    if (is_file($path)) {
        require $path;
    }
});

function light_config(string $key, mixed $default = null): mixed
{
    global $LIGHT_PORTAL_CONFIG;
    $cfg = is_array($LIGHT_PORTAL_CONFIG ?? null) ? $LIGHT_PORTAL_CONFIG : [];

    return $cfg[$key] ?? $default;
}

function light_storage_path(string $relative = ''): string
{
    $base = __DIR__ . '/storage';
    if (!is_dir($base)) {
        mkdir($base, 0775, true);
    }
    $relative = ltrim(str_replace(['\\', '..'], ['/', ''], $relative), '/');

    return $relative === '' ? $base : $base . '/' . $relative;
}
