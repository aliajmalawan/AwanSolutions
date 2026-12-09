<?php
require __DIR__ . '/_app_root.php';          // defines APP_ROOT (app may live outside the web root)
require APP_ROOT . '/app/bootstrap.php';

enforce_https();
send_security_headers();
ini_set('session.use_strict_mode', '1');   // never accept a session id the server did not issue
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
session_name('AWANSESSID');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]); // true behind a trusted HTTPS proxy too
session_start();

$debug = env('APP_DEBUG', 'false') === 'true';
ini_set('display_errors', $debug ? '1' : '0');
set_exception_handler(function (Throwable $t) use ($debug) {
    log_error($t::class . ': ' . $t->getMessage() . ' @ ' . $t->getFile() . ':' . $t->getLine());
    abort(500, $debug ? $t->getMessage() : null);
});

$routes = require APP_ROOT . '/routes/web.php';
$path   = '/' . trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$base   = '/' . trim(dirname($_SERVER['SCRIPT_NAME']), '/');
$path   = rawurldecode($path);
$base   = rawurldecode($base);
// The app may be served from a sub-folder, and (single-folder installs) the URL may or may not contain the /public part.
// Strip the longest matching prefix, on a path-segment boundary.
foreach (array_unique([$base, preg_replace('#/public$#', '', $base)]) as $b) {
    if ($b !== '' && $b !== '/' && ($path === $b || str_starts_with($path, $b . '/'))) { $path = '/' . trim(substr($path, strlen($b)), '/'); break; }
}
$method = $_SERVER['REQUEST_METHOD'];

foreach ($routes as $r) {
    [$m, $uri, $handler] = $r;
    if ($m === $method && $uri === $path) {
        if ($method === 'POST' && !in_array($path, ['/api/n8n/reply', '/api/n8n/action', '/api/n8n/agent-task'], true) && !csrf_valid()) { // n8n machine endpoints are authenticated by Header Auth instead
            if (is_ajax()) json_out(['ok' => false, 'error' => 'Session expired. Reload the page.'], 403);
            abort(403, 'Your session expired or the form was invalid. Go back, reload the page and try again.');
        }
        $GLOBALS['route_path'] = $path;
        if (str_starts_with($path, '/api/')) {   // API rate limiting: generous for polling, tight for anything that sends
            $who = !empty($_SESSION['user_id']) ? 'u' . (int)$_SESSION['user_id'] : 'ip' . client_ip();
            $sends = in_array($path, ['/api/send', '/api/send-media', '/api/send-template', '/api/start', '/api/n8n/reply', '/api/n8n/action'], true);
            if (!rate_limit('api:' . $who, 900, 60, $wait) || ($sends && !rate_limit('send:' . $who, 60, 60, $wait))) too_many_requests($wait);
        }
        // middleware entries: 'Class' or ['Class', 'argument']
        foreach ($r[3] ?? [] as $mw) { [$cls, $arg] = is_array($mw) ? $mw : [$mw, null]; (new $cls)->handle($arg); }
        [$class, $action] = $handler;
        (new $class)->$action();
        exit;
    }
}
abort(404);
