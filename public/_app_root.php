<?php
/**
 * Locates the application folder (the one that contains app/bootstrap.php) and defines APP_ROOT.
 *
 * Supported layouts, tried in this order:
 *   1. APP_ROOT set in the web server (cPanel .htaccess:  SetEnv APP_ROOT /home/USER/awan-inbox)
 *   2. the project folder that contains this public/ folder (local development, single-folder installs)
 *   3. a sibling folder named "awan-inbox" next to the web root (recommended cPanel layout: app kept OUTSIDE the web root)
 */
(function (): void {
    $candidates = [];
    foreach (['APP_ROOT', 'REDIRECT_APP_ROOT'] as $k) {
        $v = getenv($k) ?: ($_SERVER[$k] ?? '');
        if (is_string($v) && $v !== '') $candidates[] = $v;
    }
    $candidates[] = dirname(__DIR__);
    $candidates[] = dirname(__DIR__) . '/awan-inbox';
    foreach ($candidates as $c) {
        $real = realpath($c);
        if ($real !== false && is_file($real . '/app/bootstrap.php')) { define('APP_ROOT', $real); return; }
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Application folder not found.\nPlace it next to this web root as \"awan-inbox\", or set APP_ROOT (see docs/INSTALL.md).";
    exit;
})();
