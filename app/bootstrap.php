<?php
/**
 * Single entry for every PHP entrypoint (front controller, webhook, cron, migrations).
 * Uses Composer's autoloader when `composer install` has been run, and otherwise a
 * PSR-4 fallback with identical behaviour, so the app works either way.
 */
$vendor = __DIR__ . '/../vendor/autoload.php';
if (is_file($vendor)) {
    require $vendor; // also loads app/helpers.php via composer.json "files"
} else {
    require_once __DIR__ . '/helpers.php';
    spl_autoload_register(function (string $class): void {
        if (!str_starts_with($class, 'App\\')) return;
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) require $file;
    });
}

apply_timezone(); // regional setting from System Settings (no-op until the database/settings exist)
