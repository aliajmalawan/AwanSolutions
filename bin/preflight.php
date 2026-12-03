<?php
/**
 * Installation / health pre-flight. Run on the server after uploading and configuring:
 *
 *   php bin/preflight.php                              environment, database, storage, cron
 *   php bin/preflight.php --url=https://inbox.maliksolution.com     … plus live checks that private files are NOT reachable
 *
 * Exit code 0 = no failures (warnings allowed), 1 = at least one failure. Never prints secrets.
 */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../app/bootstrap.php';

$root = realpath(__DIR__ . '/..');
$url = null;
foreach ($argv as $a) if (str_starts_with($a, '--url=')) $url = rtrim(substr($a, 6), '/');
$fail = 0; $warn = 0;
$out = function (string $level, string $label, string $detail = '') use (&$fail, &$warn) {
    $mark = ['ok' => '[ OK ]', 'warn' => '[WARN]', 'fail' => '[FAIL]'][$level];
    if ($level === 'fail') $fail++; if ($level === 'warn') $warn++;
    printf("%s %s%s\n", $mark, $label, $detail !== '' ? " — $detail" : '');
};
$head = fn(string $t) => print("\n$t\n" . str_repeat('-', strlen($t)) . "\n");

$head('PHP');
version_compare(PHP_VERSION, '8.2.0', '>=') ? $out('ok', 'PHP ' . PHP_VERSION) : $out('fail', 'PHP ' . PHP_VERSION, 'PHP 8.2 or newer is required (cPanel → MultiPHP Manager)');
foreach (['pdo_mysql', 'curl', 'openssl', 'mbstring', 'fileinfo', 'json'] as $e) extension_loaded($e) ? $out('ok', "ext-$e") : $out('fail', "ext-$e", 'enable it in cPanel → Select PHP Version → Extensions');
extension_loaded('gd') ? $out('ok', 'ext-gd') : $out('warn', 'ext-gd', 'needed only for the company-logo upload');
$up = min(ini_bytes('upload_max_filesize'), ini_bytes('post_max_size'));
$up >= 16 * 1048576 ? $out('ok', 'PHP upload limit', round($up / 1048576) . ' MB') : $out('warn', 'PHP upload limit', round($up / 1048576) . ' MB — raise upload_max_filesize/post_max_size (≥ 16 MB; 100 MB for large documents)');

$head('Configuration (.env / environment)');
is_file($root . '/.env') ? $out('ok', '.env present') : $out('warn', '.env missing', 'fine only if every setting comes from real server environment variables');
$appUrl = (string)env('APP_URL', '');
if ($appUrl === '') $out('fail', 'APP_URL', 'not set');
elseif (str_starts_with($appUrl, 'https://')) $out('ok', 'APP_URL', $appUrl);
else $out('warn', 'APP_URL', "$appUrl — production must be https:// (Meta requires HTTPS for the webhook)");
$k = (string)env('APP_KEY', '');
(strlen($k) >= 32 && !str_starts_with($k, 'change-me')) ? $out('ok', 'APP_KEY', 'strong (' . strlen($k) . ' chars)') : $out('fail', 'APP_KEY', 'missing/weak — generate with: php database/generate_key.php');
env('META_APP_SECRET') ? $out('ok', 'META_APP_SECRET set') : $out('warn', 'META_APP_SECRET', 'not set — every webhook will be rejected until it is (Meta App → Settings → Basic)');
env('WEBHOOK_VERIFY_TOKEN') ? $out('ok', 'WEBHOOK_VERIFY_TOKEN set') : $out('warn', 'WEBHOOK_VERIFY_TOKEN', 'not set — Meta cannot verify the callback URL');
env('APP_DEBUG', 'false') === 'true' ? $out('warn', 'APP_DEBUG', 'is on — turn it off in production') : $out('ok', 'APP_DEBUG off');
env('APP_ENV') === 'testing' ? $out('fail', 'APP_ENV=testing', 'test mode must never be on in production — remove APP_ENV from .env') : $out('ok', 'APP_ENV not in test mode');
https_required() ? $out('ok', 'HTTPS enforced') : $out('warn', 'HTTPS not enforced', 'set FORCE_HTTPS=true (automatic when APP_URL is https://)');

$head('Database');
try {
    $pdo = db();
    $out('ok', 'connected', (string)$pdo->query('SELECT VERSION()')->fetchColumn());
    $have = $pdo->query('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    $want = array_map('basename', glob($root . '/database/migrations/*.{sql,php}', GLOB_BRACE));
    $missing = array_diff($want, $have);
    $missing ? $out('fail', 'migrations', count($missing) . ' pending: ' . implode(', ', $missing) . ' — run: php database/migrate.php') : $out('ok', 'migrations', count($want) . ' applied');
    $admin = (int)$pdo->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='super_admin'")->fetchColumn();
    if ($admin) $out('ok', 'Super Admin exists');
    else $out('warn', 'Super Admin not created yet', 'open ' . rtrim($appUrl, '/') . '/setup with the setup key');
    $ch = (int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels WHERE is_active=1')->fetchColumn();
    $ch ? $out('ok', 'WhatsApp channels', "$ch active") : $out('warn', 'WhatsApp channels', 'none yet — add one under Channels');
    if ($admin && is_file($root . '/storage/setup.key')) $out('warn', 'storage/setup.key still exists', 'delete it');
    $q = App\Services\WebhookService::counts();
    $q['failed'] ? $out('warn', 'webhook queue', "{$q['failed']} failed event(s) — see Logs → Webhooks") : $out('ok', 'webhook queue', "{$q['pending']} waiting");
} catch (Throwable $e) {
    $out('fail', 'database', redact_secrets($e->getMessage()) . ' — check DB_* in .env');
}

$head('Storage (must be writable, and private)');
foreach (['storage', 'storage/logs', 'storage/media', 'storage/branding', 'storage/queue'] as $d) {
    $p = $root . '/' . $d;
    if (!is_dir($p)) { @mkdir($p, 0775, true); }
    is_dir($p) && is_writable($p) ? $out('ok', $d) : $out('fail', $d, 'not writable — set permissions to 755/775 for your user');
}

$head('Cron');
$last = @file_get_contents($root . '/storage/logs/cron_last.txt');
if ($last === false) $out('warn', 'queue worker', 'has never run — add the cPanel cron job (docs/INSTALL.md §8)');
else { $age = time() - (int)$last; $age < 300 ? $out('ok', 'queue worker', "last run {$age}s ago") : $out('warn', 'queue worker', 'last run ' . round($age / 60) . ' min ago — is the every-minute cron job still scheduled?'); }

if ($url) {
    $head("Live checks against $url");
    if (!extension_loaded('curl')) $out('warn', 'skipped', 'curl extension missing');
    else {
        $get = function (string $path, array $opt = []) use ($url) {
            $ch = curl_init($url . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false] + $opt);
            $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch); curl_close($ch);
            return [$code, (string)$r, $err];
        };
        [$c, $h, $e] = $get('/login');
        if ($c === 0) $out('fail', 'site reachable', $e ?: 'no response');
        else {
            $c === 200 ? $out('ok', 'sign-in page', '200') : $out('warn', 'sign-in page', "HTTP $c (expected 200)");
            stripos($h, 'strict-transport-security') !== false ? $out('ok', 'HSTS header') : $out('warn', 'HSTS header', 'missing (sent when HTTPS is enforced and the request is HTTPS)');
        }
        foreach (['/.env', '/.env.example', '/storage/setup.key', '/storage/logs/app-' . date('Y-m-d') . '.log', '/app/bootstrap.php', '/config/database.php', '/database/schema.sql', '/composer.json', '/README.md', '/_app_root.php', '/cron/process_webhooks.php'] as $p) {
            [$c] = $get($p);
            in_array($c, [403, 404], true) ? $out('ok', "private: $p", "HTTP $c") : $out('fail', "EXPOSED: $p", "HTTP $c — fix server access restrictions NOW (docs/INSTALL.md §3)");
        }
        [$c] = $get('/webhooks/whatsapp.php?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=1');
        $c === 403 ? $out('ok', 'webhook rejects a wrong verify token', 'HTTP 403') : $out('warn', 'webhook verification', "HTTP $c (expected 403 for a wrong token)");
        if (str_starts_with($url, 'https://')) {
            [$c, $h] = $get('/login', [CURLOPT_URL => 'http://' . substr($url, 8) . '/login']);
            in_array($c, [301, 302, 308], true) && stripos($h, 'location: https://') !== false ? $out('ok', 'http → https redirect') : $out('warn', 'http → https redirect', "HTTP $c — enable FORCE_HTTPS / the cPanel “Force HTTPS Redirect”");
        }
    }
}

echo "\n" . ($fail ? "RESULT: $fail failure(s), $warn warning(s)" : "RESULT: ready ($warn warning(s))") . "\n";
exit($fail ? 1 : 0);
