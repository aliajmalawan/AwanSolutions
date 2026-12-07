<?php
/** Router for PHP's built-in server (tests/acceptance.php only): serves public/ like Apache + public/.htaccess would. */
$public = realpath(__DIR__ . '/../public');
$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$file = realpath($public . $path);
if ($file !== false && str_starts_with($file, $public) && is_file($file) && !str_ends_with($file, '.php')) {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream')); readfile($file); return true;
}
if (preg_match('#^/webhooks/whatsapp\.php#', $path)) { $_SERVER['SCRIPT_NAME'] = '/webhooks/whatsapp.php'; require $public . '/webhooks/whatsapp.php'; return true; }
if (preg_match('#^/api/webhooks/eduportal\.php#', $path)) { $_SERVER['SCRIPT_NAME'] = '/api/webhooks/eduportal.php'; require $public . '/api/webhooks/eduportal.php'; return true; }
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $public . '/index.php';
return true;
