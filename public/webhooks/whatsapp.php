<?php
/**
 * Meta WhatsApp Cloud API webhook — ONE endpoint for every connected number and WABA.
 *
 *  GET   Meta's verification handshake (hub.mode / hub.verify_token / hub.challenge).
 *  POST  Event delivery. Verify X-Hub-Signature-256 over the RAW body → store the original payload in
 *        `webhook_events` → answer 200 immediately → process after the response is flushed.
 *        cron/process_webhooks.php picks up anything still pending or due for retry.
 *
 * Which channel an event belongs to is decided later by metadata.phone_number_id inside the payload.
 */
require __DIR__ . '/../_app_root.php';       // defines APP_ROOT (app may live outside the web root)
require APP_ROOT . '/app/bootstrap.php';

use App\Services\{ApiLogService, WebhookService};

enforce_https();
send_security_headers();

const WEBHOOK_MAX_BYTES = 3 * 1024 * 1024; // Meta's payloads are far smaller; refuse anything absurd

$method = $_SERVER['REQUEST_METHOD'] ?? '';

// ---- GET: verification ---------------------------------------------------------------
if ($method === 'GET') {
    // PHP rewrites the dots in "hub.mode" to underscores.
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';
    $expected = (string)env('WEBHOOK_VERIFY_TOKEN', '');
    if ($mode === 'subscribe' && $expected !== '' && is_string($token) && hash_equals($expected, $token) && is_string($challenge)) {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        http_response_code(200);
        echo $challenge;
        exit;
    }
    if (!rate_limit('wh-bad:' . client_ip(), 30, 60, $wait)) too_many_requests($wait);
    http_response_code(403);
    exit;
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}

// ---- POST: events ---------------------------------------------------------------------
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > WEBHOOK_MAX_BYTES) { http_response_code(413); exit; }
$raw = (string)file_get_contents('php://input', false, null, 0, WEBHOOK_MAX_BYTES + 1);
if (strlen($raw) > WEBHOOK_MAX_BYTES) { http_response_code(413); exit; }

$svc = new WebhookService();
if (!$svc->verifySignature($raw, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null)) {
    // Never process or store anything that fails the signature check.
    if (!rate_limit('wh-bad:' . client_ip(), 30, 60, $wait)) too_many_requests($wait); // hammering with bad signatures
    log_error('webhook rejected: bad or missing signature');
    ApiLogService::record('in', 'POST', 'webhooks/whatsapp', 401, null, 'Rejected: bad or missing X-Hub-Signature-256 (is META_APP_SECRET set?)');
    http_response_code(401);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    ApiLogService::record('in', 'POST', 'webhooks/whatsapp', 400, null, 'Signed but not valid JSON');
    http_response_code(400);
    exit;
}

try {
    $stored = $svc->store($raw, $data);
} catch (\Throwable $e) {
    // Could not persist (e.g. database down): answer 5xx so Meta redelivers instead of losing the event.
    log_error('webhook store failed: ' . $e->getMessage());
    ApiLogService::record('in', 'POST', 'webhooks/whatsapp', 503, null, 'Could not store event');
    http_response_code(503);
    exit;
}
ApiLogService::record('in', 'POST', 'webhooks/whatsapp', 200, null, $stored['duplicate'] ? 'Duplicate delivery (already stored)' : null);

// Answer Meta right away, keep working after the connection is closed.
ignore_user_abort(true);
set_time_limit(120);
header('Connection: close');
header('Content-Type: text/plain');
header('Content-Length: 2');
http_response_code(200);
echo 'OK';
while (ob_get_level() > 0) ob_end_flush();
flush();
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

try { $svc->processEvent($stored['id']); } catch (\Throwable $e) { log_error('inline webhook processing: ' . $e->getMessage()); }
try { App\Services\N8nService::dispatchDue(5); } catch (\Throwable $e) { log_error('inline n8n dispatch: ' . $e->getMessage()); } // no-op unless n8n is configured
