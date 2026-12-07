<?php
/**
 * EduPortal webhook receiver — POST /api/webhooks/eduportal.php
 *
 *  1. size limit (256 KB) and JSON content type
 *  2. X-EduPortal-Signature  t=<unix>,v1=<hmac_sha256(secret, "<t>.<raw body>")>  verified over the RAW body, constant time
 *  3. timestamp within ±5 minutes (replay protection for captured requests)
 *  4. body must be a JSON object with an event id (evt_…), a type and data; the X-EduPortal-Event(-Id) headers must agree with it
 *  5. the event is STORED (event id is UNIQUE → a repeated delivery is acknowledged, never processed twice) and the worker handles it in the
 *     background (cron/process_webhooks.php). Nothing is sent to customers from this request — no WhatsApp, no AI.
 *
 * Responses: 200 queued | duplicate | ignored · 400 bad body · 401 bad/missing/stale signature · 405 · 413 · 415 · 429 · 503 not configured / database down
 * (EduPortal retries 5xx and 4xx alike with back-off, and keeps the same event id, so a 503 loses nothing).
 */
require __DIR__ . '/../../_app_root.php';
require APP_ROOT . '/app/bootstrap.php';

use App\Services\{ApiLogService, EduPortalWebhookService as Hook};

enforce_https();
send_security_headers();

const EP = 'webhooks/eduportal';
$reply = function (int $code, array $body, ?string $log = null) {
    ApiLogService::record('in', 'POST', EP, $code, null, $log);
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); http_response_code(405); exit; }

if (!rate_limit('edu-wh:' . client_ip(), 1200, 60, $wait)) too_many_requests($wait);        // a generous ceiling; real traffic is a few events a minute
if (!Hook::hasSecret()) $reply(503, ['ok' => false, 'error' => 'The webhook receiver is not configured.'], 'Rejected: no webhook signing secret saved in Integrations → EduPortal');

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > Hook::MAX_BYTES) $reply(413, ['ok' => false, 'error' => 'Payload too large.']);
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) $reply(415, ['ok' => false, 'error' => 'Content-Type must be application/json.']);
$raw = (string)file_get_contents('php://input', false, null, 0, Hook::MAX_BYTES + 1);
if (strlen($raw) > Hook::MAX_BYTES) $reply(413, ['ok' => false, 'error' => 'Payload too large.']);

$ver = Hook::verify($raw, $_SERVER['HTTP_X_EDUPORTAL_SIGNATURE'] ?? null);
if (!$ver['ok']) {
    if (!rate_limit('edu-wh-bad:' . client_ip(), 30, 60, $wait)) too_many_requests($wait);   // hammering with bad signatures
    log_error('eduportal webhook rejected: ' . $ver['reason']);
    $msg = ['stale' => 'Timestamp outside the allowed 5-minute window (check the clocks).', 'missing' => 'Missing signature.'][$ver['reason']] ?? 'Invalid signature.';
    $reply(401, ['ok' => false, 'error' => $msg], 'Rejected: ' . $ver['reason'] . ' signature');
}

$v = Hook::validate($raw, $_SERVER['HTTP_X_EDUPORTAL_EVENT_ID'] ?? null, $_SERVER['HTTP_X_EDUPORTAL_EVENT'] ?? null);
if (!$v['ok']) $reply(400, ['ok' => false, 'error' => $v['error']], 'Signed but invalid: ' . $v['error']);

try {
    $stored = Hook::store($raw, $v, isset($_SERVER['HTTP_X_EDUPORTAL_DELIVERY']) ? (string)$_SERVER['HTTP_X_EDUPORTAL_DELIVERY'] : null, $ver['t']);
} catch (\Throwable $e) {
    log_error('eduportal webhook store failed: ' . $e->getMessage());
    $reply(503, ['ok' => false, 'error' => 'Could not store the event; please retry.'], 'Could not store event');
}
$status = $stored['duplicate'] ? 'duplicate' : ($v['known'] ? 'queued' : 'ignored');

// answer first; when PHP-FPM allows it, handle this one event after the response has gone out (the cron worker handles the rest)
$after = $v['known'] && !$stored['duplicate'] && function_exists('fastcgi_finish_request');
ApiLogService::record('in', 'POST', EP, 200, null, $v['type'] . ' ' . $status);
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['ok' => true, 'status' => $status, 'event_id' => $v['id']]);
if ($after) {
    ignore_user_abort(true); set_time_limit(60);
    while (ob_get_level() > 0) ob_end_flush();
    flush(); fastcgi_finish_request();
    try { Hook::processEvent($stored['id']); } catch (\Throwable $e) { log_error('inline eduportal webhook processing: ' . $e->getMessage()); }
}
