<?php
/**
 * Test double of the n8n webhook (php -S 127.0.0.1:8099 tests/mock_n8n.php). Used only by tests/acceptance.php.
 * Records every delivery (with signature validity) and can be told to fail: /__control/fail?n=2&code=500 makes the next 2 deliveries answer 500.
 *   POST /hook             the endpoint the inbox posts events to
 *   GET  /__control/log    all deliveries received      GET /__control/reset      forget everything
 *   GET  /__control/fail?n=N&code=C
 */
$dir = getenv('MOCK_STATE') ?: sys_get_temp_dir();
$logF = "$dir/n8n_log.jsonl"; $failF = "$dir/n8n_fail.json";
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$secret = (string)getenv('N8N_WEBHOOK_SECRET');
header('Content-Type: application/json');
if ($path === '/__control/log') { echo json_encode(array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)@file_get_contents($logF))))); exit; }
if ($path === '/__control/reset') { @unlink($logF); @unlink($failF); echo '{"ok":true}'; exit; }
if ($path === '/__control/fail') { file_put_contents($failF, json_encode(['n' => (int)($_GET['n'] ?? 1), 'code' => (int)($_GET['code'] ?? 500)])); echo '{"ok":true}'; exit; }
if ($path !== '/hook') { http_response_code(404); exit; }
$raw = file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_AWAN_TIMESTAMP'] ?? ''; $sig = $_SERVER['HTTP_X_AWAN_SIGNATURE'] ?? '';
$valid = $secret !== '' && hash_equals($secret, $sig);
$code = 200;
$fp = fopen($failF, 'c+'); flock($fp, LOCK_EX);
$f = json_decode((string)stream_get_contents($fp), true);
if ($f && $f['n'] > 0) { $code = $f['code']; $f['n']--; ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($f)); }
flock($fp, LOCK_UN); fclose($fp);
file_put_contents($logF, json_encode(['valid' => $valid, 'code' => $code, 'event_id' => $_SERVER['HTTP_X_AWAN_EVENT_ID'] ?? null, 'type' => $_SERVER['HTTP_X_AWAN_EVENT_TYPE'] ?? null,
    'attempt' => (int)($_SERVER['HTTP_X_AWAN_ATTEMPT'] ?? 0), 'body' => json_decode($raw, true)]) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($code); echo json_encode(['received' => true]);
