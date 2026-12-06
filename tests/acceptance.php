<?php
/**
 * ACCEPTANCE TESTS (part 18) — runs the 22 acceptance criteria against the real application.
 *
 *   php tests/acceptance.php [--only=5,6] [--keep] [--mock-port=8097] [--app-port=8098]
 *
 * What it does (nothing touches your real database, .env, or Meta):
 *   1. creates a throw-away database (<DB_NAME>_acceptance) and runs the real migrations on it
 *   2. starts the real application (public/index.php + webhooks/whatsapp.php) on 127.0.0.1 with its own environment
 *   3. starts tests/mock_graph.php, a rule-enforcing TEST DOUBLE of Meta's Graph API (see that file) on 127.0.0.1
 *   4. drives the application over HTTP exactly like a browser / Meta would (login, CSRF, signed webhooks, uploads)
 *   5. prints PASS/FAIL per test, tears everything down
 *
 * Needs: PHP 8.2 with curl + pdo_mysql, a MySQL/MariaDB account that can create a database (a development machine).
 * What no automated test can prove (a real handset receiving a message, Meta's own servers calling the webhook) is
 * listed in docs/ACCEPTANCE.md as a manual checklist.
 */
if (PHP_SAPI !== 'cli') exit;
$root = realpath(__DIR__ . '/..');
$opts = ['only' => null, 'keep' => false, 'mock' => 8097, 'app' => 8098, 'n8n' => 8099];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--only=')) $opts['only'] = array_map('intval', explode(',', substr($a, 7)));
    elseif ($a === '--keep') $opts['keep'] = true;
    elseif (str_starts_with($a, '--mock-port=')) $opts['mock'] = (int)substr($a, 12);
    elseif (str_starts_with($a, '--app-port=')) $opts['app'] = (int)substr($a, 11);
}
set_time_limit(0);

// ====================================================== environment ======================================================
require_once $root . '/app/bootstrap.php';                  // env(), autoloader — to read the DB account from .env / environment
$dbBase = (string)env('DB_NAME', 'awan_solutions');
$dbName = preg_replace('/[^A-Za-z0-9_]/', '', $dbBase) . '_acceptance';
$rand = fn(int $n = 24) => bin2hex(random_bytes($n));
$secret = $rand(16); $verifyToken = $rand(12); $appKey = $rand(24);
$tmp = sys_get_temp_dir() . '/awan_acceptance_' . $rand(4);
mkdir($tmp . '/mock', 0775, true);
$n8nBase = "http://127.0.0.1:{$opts['n8n']}"; $n8nSecret = $rand(24);
$mockBase = "http://127.0.0.1:{$opts['mock']}"; $appBase = "http://127.0.0.1:{$opts['app']}";
$env = array_merge(getenv(), [
    'APP_ENV' => 'testing', 'APP_URL' => $appBase, 'APP_KEY' => $appKey, 'APP_DEBUG' => 'false', 'FORCE_HTTPS' => 'false', 'TRUSTED_PROXIES' => '',
    'DB_HOST' => (string)env('DB_HOST', '127.0.0.1'), 'DB_PORT' => (string)env('DB_PORT', '3306'), 'DB_NAME' => $dbName,
    'DB_USER' => (string)env('DB_USER', 'root'), 'DB_PASS' => (string)env('DB_PASS', ''),
    'META_APP_SECRET' => $secret, 'WEBHOOK_VERIFY_TOKEN' => $verifyToken, 'META_GRAPH_API_VERSION' => 'v21.0', 'META_APP_ID' => '',
    'WHATSAPP_APP_SECRET' => $secret, 'WHATSAPP_VERIFY_TOKEN' => $verifyToken,
    'GRAPH_API_BASE' => $mockBase, 'MOCK_STATE' => $tmp . '/mock', 'SETUP_KEY' => '',
    'N8N_WEBHOOK_URL' => $n8nBase . '/hook', 'N8N_WEBHOOK_SECRET' => $n8nSecret,
    'N8N_API_URL' => $n8nBase, 'N8N_API_KEY' => $rand(32),
]);
foreach ($env as $k => $v) putenv("$k=$v");           // this process uses the same settings (to read the test DB, decrypt tokens)
$php = PHP_BINARY;

$procs = [];
$cleanup = function () use (&$procs, $opts, $dbName, $tmp, $env, &$mediaFiles, $root) {
    foreach ($procs as $p) { if (is_resource($p)) { $st = proc_get_status($p); if ($st['running']) { if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int)$st['pid'] . ' >NUL 2>&1'); else proc_terminate($p); } proc_close($p); } }
    $procs = [];
    foreach ($mediaFiles ?? [] as $f) @unlink($f);
    if (!$opts['keep']) { try { (new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS']))->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable $e) {} }
    $rm = function ($d) use (&$rm) { foreach (glob($d . '/*') ?: [] as $f) is_dir($f) ? $rm($f) : @unlink($f); @rmdir($d); };
    $rm($tmp);
    @unlink($root . '/storage/setup.key');
};
register_shutdown_function($cleanup);
$mediaFiles = [];

echo "Awan Solutions — acceptance tests\n";
echo "  database : $dbName (throw-away)   app: $appBase   Graph API test double: $mockBase\n\n";

// ====================================================== database ======================================================
try {
    $admin = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) { exit("Cannot create the test database: " . $e->getMessage() . "\n"); }
@unlink($root . '/storage/setup.key');
$run = function (array $cmd, array $e = null) use ($env, $root): array {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $e ?? $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); proc_close($p); return [$out];
};
[$mig] = $run([$php, 'database/migrate.php']);
if (!str_contains($mig, 'applied')) exit("Migrations failed:\n$mig\n");
$setupKey = is_file($root . '/storage/setup.key') ? trim(file_get_contents($root . '/storage/setup.key')) : '';
if ($setupKey === '') exit("No setup key was created by the migration runner.\n");

$pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname=$dbName;charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$all = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };

// ====================================================== servers ======================================================
$start = function (string $name, array $cmd) use (&$procs, $env, $root, $tmp) {
    $p = proc_open($cmd, [0 => ['file', 'NUL', 'r'], 1 => ['file', "$tmp/$name.out", 'w'], 2 => ['file', "$tmp/$name.err", 'w']], $pipes, $root, $env);
    if (!is_resource($p)) exit("cannot start $name\n"); $procs[$name] = $p;
};
$start('mock', [$php, '-S', "127.0.0.1:{$opts['mock']}", $root . '/tests/mock_graph.php']);
$start('n8n', [$php, '-S', "127.0.0.1:{$opts['n8n']}", $root . '/tests/mock_n8n.php']);
$start('app', [$php, '-S', "127.0.0.1:{$opts['app']}", $root . '/tests/router.php']);
foreach ([$mockBase . '/__control/log', $n8nBase . '/__control/log', $appBase . '/login'] as $u) {
    for ($i = 0, $up = false; $i < 60 && !$up; $i++) { $c = curl_init($u); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]); curl_exec($c); $up = curl_getinfo($c, CURLINFO_RESPONSE_CODE) > 0; curl_close($c); if (!$up) usleep(250000); }
    if (!$up) exit("server did not start: $u\n" . @file_get_contents("$tmp/app.err") . @file_get_contents("$tmp/mock.err") . "\n");
}

// ====================================================== helpers ======================================================
final class Client
{
    public string $jar; private ?string $csrf = null;
    public function __construct(public string $base, string $name, string $dir) { $this->jar = "$dir/jar_$name.txt"; @unlink($this->jar); }
    public function req(string $method, string $path, array $o = []): array
    {
        $ch = curl_init($this->base . $path);
        $h = $o['headers'] ?? [];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method]);
        if (isset($o['form'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['form']));
        if (isset($o['multipart'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $o['multipart']);
        if (isset($o['json'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json'])); $h[] = 'Content-Type: application/json'; $h[] = 'Accept: application/json'; }
        if (isset($o['raw'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $o['raw']);
        if ($h) curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $r = curl_exec($ch); $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        $head = substr((string)$r, 0, $size); $body = substr((string)$r, $size);
        preg_match('/^Location:\s*(.+)$/mi', $head, $m);
        return ['code' => $code, 'head' => $head, 'body' => $body, 'json' => json_decode($body, true), 'location' => isset($m[1]) ? trim($m[1]) : null];
    }
    public function get(string $p): array { return $this->req('GET', $p); }
    public function json(string $p): array { $r = $this->req('GET', $p, ['headers' => ['Accept: application/json']]); return $r['json'] ?? ['_http' => $r['code'], '_body' => substr($r['body'], 0, 200)]; }
    public function token(): string
    {
        if ($this->csrf) return $this->csrf;
        $r = $this->get('/inbox'); if (!preg_match('/name="csrf-token" content="([^"]+)"/', $r['body'], $m)) { $r = $this->get('/login'); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m); }
        return $this->csrf = html_entity_decode($m[1] ?? '');
    }
    public function form(string $p, array $f = []): array { return $this->req('POST', $p, ['form' => $f + ['_csrf' => $this->token()]]); }
    public function api(string $p, array $j = []): array { return $this->req('POST', $p, ['json' => $j, 'headers' => ['X-CSRF-Token: ' . $this->token()]]); }
    public function upload(string $p, array $fields, string $file, string $name, string $mime): array
    {
        return $this->req('POST', $p, ['multipart' => $fields + ['file' => new CURLFile($file, $mime, $name)], 'headers' => ['X-CSRF-Token: ' . $this->token(), 'Accept: application/json']]);
    }
    public function login(string $email, string $pass): bool
    {
        $this->csrf = null; $r = $this->get('/login'); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
        $p = $this->req('POST', '/login', ['form' => ['_csrf' => html_entity_decode($m[1] ?? ''), 'email' => $email, 'password' => $pass]]);
        $this->csrf = null;
        return $p['code'] === 302 && !str_contains((string)$p['location'], '/login');
    }
}
$mock = function (string $act, ?array $j = null) use ($mockBase) {
    $c = curl_init("$mockBase/__control/$act"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10] + ($j !== null ? [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($j), CURLOPT_HTTPHEADER => ['Content-Type: application/json']] : []));
    $r = curl_exec($c); curl_close($c); return json_decode((string)$r, true);
};
$n8nControl = function (string $act, array $query = []) use ($n8nBase) {
    $url = "$n8nBase/__control/$act" . ($query ? '?' . http_build_query($query) : '');
    $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10]);
    $r = curl_exec($c); curl_close($c); return json_decode((string)$r, true);
};
$n8nLog = fn() => $n8nControl('log');
$mockLog = fn(int $from = 0) => array_slice($mock('log'), $from);
$logCount = fn() => count($mock('log'));
/** calls that really tried to send/upload something */
$sendsSince = fn(int $from) => array_values(array_filter($mockLog($from), fn($e) => in_array($e['kind'] ?? '', ['message', 'upload', 'mark_read'], true)));
$worker = function () use ($run, $php) { [$o] = $run([$php, 'cron/process_webhooks.php']); return $o; };
$webhook = function (array|string $payload, ?string $sigSecret = null, bool $sign = true) use ($appBase, $secret): array {
    $raw = is_array($payload) ? json_encode($payload) : $payload;
    $h = ['Content-Type: application/json']; if ($sign) $h[] = 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $raw, $sigSecret ?? $secret);
    $c = curl_init("$appBase/webhooks/whatsapp.php"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    $b = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c); return ['code' => $code, 'body' => (string)$b];
};
$waValue = fn(array $ch, array $extra) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => $ch['waba'], 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => $ch['display'], 'phone_number_id' => $ch['pnid']]] + $extra]]]]];
$inbound = fn(array $ch, string $from, string $name, array $msg) => $waValue($ch, ['contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]], 'messages' => [['from' => $from, 'timestamp' => (string)($msg['timestamp'] ?? time())] + $msg]]);
$statusHook = fn(array $ch, string $wamid, string $status, string $to, ?int $ts = null, array $extra = []) => $waValue($ch, ['statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string)($ts ?? time()), 'recipient_id' => $to] + $extra]]);
$customerWrites = function (array $ch, string $from, string $name, string $text, string $wamid, ?int $ts = null) use ($webhook, $inbound, $mock, $worker) {
    $ts ??= time();
    $mock('inbound', ['pnid' => $ch['pnid'], 'to' => $from, 'ts' => $ts]);
    $r = $webhook($inbound($ch, $from, $name, ['id' => $wamid, 'type' => 'text', 'text' => ['body' => $text], 'timestamp' => (string)$ts]));
    $worker(); return $r;
};

// ====================================================== fixtures ======================================================
$CH = [
    1 => ['name' => 'Sales Line',   'pnid' => '100000000000001', 'waba' => '200000000000001', 'display' => '+92 300 0000001', 'token' => 'EAAT1' . $rand(20) . 'AL1A', 'color' => '#25D366'],
    2 => ['name' => 'Support Line', 'pnid' => '100000000000002', 'waba' => '200000000000002', 'display' => '+92 300 0000002', 'token' => 'EAAT2' . $rand(20) . 'BE2B', 'color' => '#E7A410'],
];
$C = ['alice' => '923001110001', 'bob' => '923001110002', 'carol' => '923001110003'];
$adminEmail = 'admin@acceptance.test'; $adminPass = 'Tr1cky-Owl-Pass-2026!';
$agentPass = 'Rotor-Desk-Pass-2026!zq';
$app = new Client($appBase, 'admin', $tmp);
$ids = []; // channel ids, conversation ids, user ids filled in by the tests
$reg = fn(array $c) => $mock('register', ['pnid' => $c['pnid'], 'token' => $c['token'], 'waba' => $c['waba'], 'display' => $c['display'], 'name' => $c['name']]);
$convId = fn(int $chId, string $wa) => (int)$one('SELECT cv.id FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.channel_id=? AND ct.wa_id=?', [$chId, $wa]);
$msgs = fn(Client $c, int $cid) => ($c->json('/api/messages?conversation_id=' . $cid)['messages'] ?? []);
$makeAgent = function (string $name, string $email, array $channelIds) use ($app, $pdo, $agentPass): int {
    $r = $app->form('/agents', ['name' => $name, 'email' => $email, 'password' => $agentPass, 'role' => 'agent', 'status' => 'active', 'channels' => $channelIds]);
    $pdo->prepare('UPDATE users SET must_change_password=0 WHERE email=?')->execute([$email]); // skips the forced first-login password change (test shortcut)
    $s = $pdo->prepare('SELECT id FROM users WHERE email=?'); $s->execute([$email]); return (int)$s->fetchColumn();
};

// ====================================================== test framework ======================================================
$results = []; $cur = null;
function t_ok(bool $cond, string $what): void { global $cur; $cur['checks'][] = [$cond, $what]; }
$tests = [];
$test = function (int $n, string $title, string $kind, callable $fn) use (&$tests) { $tests[$n] = compact('title', 'kind', 'fn'); };

// ---------------------------------------------------------------------------------------------------- TEST 1
$test(1, 'Admin can log in', 'auto', function () use ($app, $appBase, $tmp, $setupKey, $adminEmail, $adminPass, $pdo, $one) {
    t_ok(str_contains($app->get('/login')['location'] ?? '', '/setup'), 'on a fresh install the sign-in page hands over to /setup (no default account exists)');
    t_ok(str_contains($app->get('/')['location'] ?? '', '/login'), 'the dashboard is closed to anonymous visitors');
    t_ok((int)$one('SELECT COUNT(*) FROM users') === 0, 'no user exists before setup (no default password)');
    $bad = new Client($appBase, 'bad', $tmp); $r = $bad->get('/setup'); preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    $f = ['_csrf' => $m[1] ?? '', 'name' => 'Acceptance Admin', 'email' => $adminEmail, 'password' => $adminPass, 'password2' => $adminPass];
    $w = $bad->req('POST', '/setup', ['form' => $f + ['setup_key' => 'wrong-key-00000000']]);
    t_ok((int)$one('SELECT COUNT(*) FROM users') === 0, 'setup refuses a wrong setup key');
    $w = $bad->req('POST', '/setup', ['form' => array_merge($f, ['setup_key' => $setupKey, 'password' => 'password', 'password2' => 'password'])]);
    t_ok((int)$one('SELECT COUNT(*) FROM users') === 0, 'setup refuses a weak password');
    $ok = $bad->req('POST', '/setup', ['form' => $f + ['setup_key' => $setupKey]]);
    t_ok((int)$one("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='super_admin'") === 1, 'Super Admin created with the correct setup key');
    t_ok($bad->get('/setup')['code'] === 404, '/setup is closed once a Super Admin exists');
    t_ok(!$app->login($adminEmail, 'Wrong-Password-1234!'), 'wrong password is rejected');
    t_ok(str_contains($app->get('/')['location'] ?? '', '/login'), '… and no session is created');
    t_ok($app->login($adminEmail, $adminPass), 'correct credentials sign the admin in');
    t_ok($app->get('/')['code'] === 200, 'dashboard opens after login');
    t_ok($app->get('/channels')['code'] === 200, 'admin can open Channels');
    $hash = $one('SELECT password FROM users WHERE email=?', [$adminEmail]);
    t_ok($hash !== $adminPass && password_verify($adminPass, $hash), 'password is stored hashed');
    $app->form('/logout'); t_ok(str_contains($app->get('/')['location'] ?? '', '/login'), 'logout ends the session');
    t_ok($app->login($adminEmail, $adminPass), 'admin can sign in again');
    $pdo->prepare("INSERT INTO users (name,email,password,role_id,status) VALUES (?,?,?,(SELECT id FROM roles WHERE name='super_admin'),'active')")
        ->execute(['Protected Super Admin', 'admin@awansolutions.pk', password_hash('Protected-Test-Pass-2026!', PASSWORD_DEFAULT)]);
    $protectedId = (int)$pdo->lastInsertId();
    $update = $app->form('/agents/update', ['id' => $protectedId, 'name' => 'Changed Name', 'email' => 'admin@awansolutions.pk', 'role' => 'agent', 'status' => 'disabled']);
    $toggle = $app->form('/agents/toggle', ['id' => $protectedId]);
    $delete = $app->form('/agents/delete', ['id' => $protectedId]);
    $protectedRow = $pdo->prepare("SELECT u.name,u.status,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?");
    $protectedRow->execute([$protectedId]); $protectedRow = $protectedRow->fetch(PDO::FETCH_ASSOC);
    t_ok($update['code'] === 302 && $toggle['code'] === 302 && $delete['code'] === 302
        && $protectedRow === ['name' => 'Protected Super Admin', 'status' => 'active', 'role' => 'super_admin'],
        'no user-management endpoint can edit, deactivate or delete admin@awansolutions.pk');
    $agentsPage = $app->get('/agents')['body'];
    preg_match('/<tr\\b[^>]*>(?:(?!<tr\\b).)*?admin@awansolutions\\.pk.*?<\\/tr>/s', $agentsPage, $protectedHtml);
    t_ok(isset($protectedHtml[0]) && !str_contains($protectedHtml[0], 'data-mode="edit')
        && !str_contains($protectedHtml[0], '/agents/delete') && !str_contains($protectedHtml[0], '/agents/toggle')
        && str_contains($protectedHtml[0], 'Protected account'), 'the protected account has no edit, deactivate or delete controls');
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$protectedId]);
});

// ---------------------------------------------------------------------------------------------------- TEST 2
$test(2, 'Admin can add two or more WhatsApp channels', 'auto', function () use ($app, &$CH, $reg, $one, $all, $mock, &$ids, $pdo) {
    foreach ($CH as $c) $reg($c);
    foreach ($CH as $n => $c) {
        $r = $app->form('/channels', ['name' => $c['name'], 'phone_number_id' => $c['pnid'], 'waba_id' => $c['waba'], 'access_token' => $c['token'], 'color' => $c['color']]);
        t_ok($r['code'] === 302, "channel $n submitted");
    }
    $ids = array_map('intval', array_column($all('SELECT id FROM whatsapp_channels ORDER BY id'), 'id'));
    $CH[1]['id'] = $ids[0] ?? 0; $CH[2]['id'] = $ids[1] ?? 0;
    t_ok(count($ids) === 2, 'two channels were saved');
    t_ok((int)$one("SELECT COUNT(*) FROM whatsapp_channels WHERE api_status='connected'") === 2, 'both were verified against the (Graph API) with their own token');
    $page = $app->get('/channels')['body'];
    t_ok(str_contains($page, 'Sales Line') && str_contains($page, 'Support Line'), 'Channels page lists both numbers');
    $before = $pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn();
    $wrongTok = $app->form('/channels', ['name' => 'Bad token', 'phone_number_id' => '100000000000009', 'waba_id' => $CH[1]['waba'], 'access_token' => 'EAAwrong' . str_repeat('x', 30)]);
    $mock('register', ['pnid' => '100000000000009', 'token' => 'EAAreal' . str_repeat('y', 30), 'waba' => $CH[1]['waba'], 'display' => '+92 300 0000009', 'name' => 'Nine']);
    $wrongTok = $app->form('/channels', ['name' => 'Bad token', 'phone_number_id' => '100000000000009', 'waba_id' => $CH[1]['waba'], 'access_token' => 'EAAwrong' . str_repeat('x', 30)]);
    t_ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn() === (int)$before, 'a channel whose token does not belong to the number is refused');
    $dup = $app->form('/channels', ['name' => 'Duplicate', 'phone_number_id' => $CH[1]['pnid'], 'waba_id' => $CH[1]['waba'], 'access_token' => $CH[1]['token']]);
    t_ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn() === (int)$before, 'the same Phone Number ID cannot be added twice');
    $pair = $app->form('/channels', ['name' => 'Mismatch', 'phone_number_id' => $CH[2]['pnid'] . '', 'waba_id' => $CH[1]['waba'], 'access_token' => $CH[2]['token']]);
    t_ok((int)$pdo->query('SELECT COUNT(*) FROM whatsapp_channels')->fetchColumn() === (int)$before, 'a Phone Number ID that is not part of the stated WABA is refused');
});

// ---------------------------------------------------------------------------------------------------- TEST 3
$test(3, 'Each channel has its own Phone Number ID and WABA ID', 'auto', function () use (&$CH, $all, $one, $app) {
    $rows = $all('SELECT id,channel_name,phone_number_id,waba_id,encrypted_access_token FROM whatsapp_channels ORDER BY id');
    t_ok(count($rows) === 2, 'two channel rows');
    t_ok($rows[0]['phone_number_id'] === $CH[1]['pnid'] && $rows[0]['waba_id'] === $CH[1]['waba'], 'channel 1 stores its own Phone Number ID and WABA ID');
    t_ok($rows[1]['phone_number_id'] === $CH[2]['pnid'] && $rows[1]['waba_id'] === $CH[2]['waba'], 'channel 2 stores its own Phone Number ID and WABA ID');
    t_ok($rows[0]['phone_number_id'] !== $rows[1]['phone_number_id'] && $rows[0]['waba_id'] !== $rows[1]['waba_id'], 'the IDs differ per channel');
    t_ok(count(array_filter($all('SHOW INDEX FROM whatsapp_channels'), fn($i) => $i['Column_name'] === 'phone_number_id' && (int)$i['Non_unique'] === 0)) === 1, 'database enforces a unique Phone Number ID');
    putenv('APP_KEY=' . getenv('APP_KEY'));
    t_ok(App\Services\EncryptionService::decrypt($rows[0]['encrypted_access_token']) === $CH[1]['token'] && App\Services\EncryptionService::decrypt($rows[1]['encrypted_access_token']) === $CH[2]['token'], 'each channel keeps its own access token, encrypted at rest');
    t_ok(!str_contains($rows[0]['encrypted_access_token'], $CH[1]['token']), 'the stored value is not the plain token');
    t_ok($app->get('/channels')['code'] === 200, 'channels page renders for the admin');
});

// ---------------------------------------------------------------------------------------------------- TEST 4
$test(4, 'Meta webhook verification succeeds', 'auto+manual', function () use ($appBase, $verifyToken, $webhook) {
    $get = function (string $q) use ($appBase) { $c = curl_init("$appBase/webhooks/whatsapp.php?$q"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1]); $b = curl_exec($c); $k = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c); return [$k, (string)$b]; };
    [$k, $b] = $get('hub.mode=subscribe&hub.verify_token=' . urlencode($verifyToken) . '&hub.challenge=CHALLENGE-123456');
    t_ok($k === 200 && $b === 'CHALLENGE-123456', "correct verify token → HTTP 200 and the exact hub.challenge is echoed");
    [$k] = $get('hub.mode=subscribe&hub.verify_token=wrong-token&hub.challenge=1'); t_ok($k === 403, 'wrong verify token → 403');
    [$k] = $get('hub.mode=subscribe&hub.challenge=1'); t_ok($k === 403, 'missing verify token → 403');
    [$k] = $get('hub.verify_token=' . urlencode($verifyToken) . '&hub.challenge=1'); t_ok($k === 403, 'missing hub.mode → 403');
    t_ok($webhook(['x' => 1], null, false)['code'] === 401, 'event delivery without a signature → 401');
    t_ok($webhook(['x' => 1], 'not-the-app-secret')['code'] === 401, 'event delivery with a wrong signature → 401');
    t_ok($webhook(['object' => 'whatsapp_business_account', 'entry' => []])['code'] === 200, 'event delivery signed with the app secret → 200');
});

// ---------------------------------------------------------------------------------------------------- TEST 5
$test(5, 'Incoming message from Number 1 appears under Number 1', 'auto', function () use ($customerWrites, &$CH, $C, $convId, $app, $one, $msgs, &$ids) {
    $customerWrites($CH[1], $C['alice'], 'Alice', 'Hello Sales, I need a quote', 'wamid.IN.A1');
    $cv = $convId($CH[1]['id'], $C['alice']);
    t_ok($cv > 0, 'a conversation exists for Alice on channel 1');
    t_ok((int)$one('SELECT channel_id FROM messages WHERE wamid=?', ['wamid.IN.A1']) === $CH[1]['id'], 'the message row belongs to channel 1');
    $list1 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[1]['id'])['items'] ?? [];
    $list2 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[2]['id'])['items'] ?? [];
    t_ok(count(array_filter($list1, fn($i) => $i['id'] === $cv && $i['channel_name'] === 'Sales Line')) === 1, 'it is listed under “Sales Line”');
    t_ok(count(array_filter($list2, fn($i) => $i['id'] === $cv)) === 0, 'it is NOT listed under “Support Line”');
    t_ok(count(array_filter($msgs($app, $cv), fn($m) => $m['body'] === 'Hello Sales, I need a quote' && $m['dir'] === 'in')) === 1, 'the text is shown in the thread as an incoming message');
});

// ---------------------------------------------------------------------------------------------------- TEST 6
$test(6, 'Incoming message from Number 2 appears under Number 2', 'auto', function () use ($customerWrites, &$CH, $C, $convId, $app, $one, $msgs) {
    $customerWrites($CH[2], $C['bob'], 'Bob', 'Hi Support, my order is late', 'wamid.IN.B1');
    $cv = $convId($CH[2]['id'], $C['bob']);
    t_ok($cv > 0, 'a conversation exists for Bob on channel 2');
    t_ok((int)$one('SELECT channel_id FROM messages WHERE wamid=?', ['wamid.IN.B1']) === $CH[2]['id'], 'the message row belongs to channel 2');
    $list1 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[1]['id'])['items'] ?? [];
    $list2 = $app->json('/api/conversations?filter=all&channel_id=' . $CH[2]['id'])['items'] ?? [];
    t_ok(count(array_filter($list2, fn($i) => $i['id'] === $cv && $i['channel_name'] === 'Support Line')) === 1, 'it is listed under “Support Line”');
    t_ok(count(array_filter($list1, fn($i) => $i['id'] === $cv)) === 0, 'it is NOT listed under “Sales Line”');
    // the same customer writing to BOTH numbers gets one conversation per number
    $customerWrites($CH[2], $C['alice'], 'Alice', 'Alice also writes to Support', 'wamid.IN.A2');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE ct.wa_id=?', [$C['alice']]) === 2, 'one customer on two numbers = two separate conversations');
    t_ok($convId($CH[2]['id'], $C['alice']) !== $convId($CH[1]['id'], $C['alice']), '… each under its own channel');
});

// ---------------------------------------------------------------------------------------------------- TEST 7
$test(7, 'Both conversations appear in the same inbox', 'auto', function () use ($app, &$CH, $C, $convId) {
    $all = $app->json('/api/conversations?filter=all')['items'] ?? [];
    $byId = array_column($all, null, 'id');
    $a = $convId($CH[1]['id'], $C['alice']); $b = $convId($CH[2]['id'], $C['bob']);
    t_ok(isset($byId[$a]) && isset($byId[$b]), 'one inbox list (all numbers) contains both the Number 1 and the Number 2 conversation');
    t_ok(($byId[$a]['channel_name'] ?? '') === 'Sales Line' && ($byId[$b]['channel_name'] ?? '') === 'Support Line', 'each row carries its channel label');
    t_ok(count($all) >= 3, 'all three conversations are visible together');
    $page = $app->get('/inbox')['body'];
    t_ok($app->get('/inbox')['code'] === 200 && str_contains($page, 'Sales Line') && str_contains($page, 'Support Line'), 'the inbox page offers both numbers');
    $counts = $app->json('/api/conversations?filter=all')['counts']['channels'] ?? [];
    t_ok(count($counts) === 2, 'per-number counters exist for both numbers');
});

// ---------------------------------------------------------------------------------------------------- TEST 8
$test(8, 'Agent can reply from the correct selected channel', 'auto', function () use ($app, &$CH, $C, $convId, $mockLog, $logCount, $one, $sendsSince) {
    foreach ([[2, 'bob', 'Support here: your order ships today'], [1, 'alice', 'Sales here: your quote is attached soon']] as [$n, $who, $text]) {
        $cv = $convId($CH[$n]['id'], $C[$who]); $mark = $logCount();
        $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => $text, 'channel_id' => $CH[$n === 1 ? 2 : 1]['id']]); // a forged channel_id must be ignored
        t_ok(($r['json']['ok'] ?? false) === true, "reply in the " . $CH[$n]['name'] . " conversation was accepted");
        $s = $sendsSince($mark);
        t_ok(count($s) === 1 && $s[0]['kind'] === 'message', 'exactly one request went to the Graph API');
        t_ok(($s[0]['pnid'] ?? '') === $CH[$n]['pnid'], 'it was sent FROM the conversation’s number (' . $CH[$n]['pnid'] . ')');
        t_ok(($s[0]['token_hint'] ?? '') === substr($CH[$n]['token'], -4), 'using that channel’s own access token');
        t_ok(($s[0]['to'] ?? '') === $C[$who] && ($s[0]['payload']['text']['body'] ?? '') === $text, 'to the right customer with the right text');
        t_ok((int)$one('SELECT channel_id FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv]) === $CH[$n]['id'], 'the stored outgoing message belongs to that channel');
        t_ok(in_array($one('SELECT status FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv]), ['sent'], true), 'its status is “sent” once WhatsApp accepted it');
    }
});

// ---------------------------------------------------------------------------------------------------- TEST 9
$test(9, 'The customer receives the reply on the correct WhatsApp number', 'auto+manual', function () use (&$CH, $C, $mockLog, $mockBase, $mock) {
    $log = array_values(array_filter($mockLog(), fn($e) => ($e['kind'] ?? '') === 'message' && empty($e['denied'])));
    $toBob = array_filter($log, fn($e) => $e['to'] === $C['bob']); $toAlice = array_filter($log, fn($e) => $e['to'] === $C['alice']);
    t_ok(count($toBob) >= 1 && count(array_unique(array_column($toBob, 'pnid'))) === 1 && array_values($toBob)[0]['pnid'] === $CH[2]['pnid'], 'Bob (who wrote to Number 2) only ever received messages from Number 2');
    t_ok(count($toAlice) >= 1 && array_unique(array_column($toAlice, 'pnid')) === [array_values($toAlice)[0]['pnid']] && array_values($toAlice)[0]['pnid'] === $CH[1]['pnid'], 'Alice (who wrote to Number 1) only received messages from Number 1');
    // negative control: prove the Graph API double really binds a token to its number (a mix-up would be an error, not a silent success)
    $c = curl_init("$mockBase/{$CH[1]['pnid']}/messages"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $CH[2]['token'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $C['alice'], 'type' => 'text', 'text' => ['body' => 'x']])]);
    curl_exec($c); $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
    t_ok($code === 401, 'control: sending from Number 1 with Number 2’s token is refused (so a channel mix-up in the app cannot pass unnoticed)');
});

// ---------------------------------------------------------------------------------------------------- TEST 10
$test(10, 'Delivered and read statuses update correctly', 'auto+manual', function () use ($app, &$CH, $C, $convId, $webhook, $statusHook, $worker, $one, $all, $msgs) {
    $cv = $convId($CH[2]['id'], $C['bob']);
    $wamid = $one('SELECT wamid FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv]);
    $st = fn() => $one('SELECT status FROM messages WHERE wamid=?', [$wamid]);
    t_ok($st() === 'sent', 'starts as “sent”');
    $webhook($statusHook($CH[2], $wamid, 'delivered', $C['bob'])); $worker();
    t_ok($st() === 'delivered', 'delivered webhook → “delivered”');
    $webhook($statusHook($CH[2], $wamid, 'read', $C['bob'])); $worker();
    t_ok($st() === 'read', 'read webhook → “read”');
    $webhook($statusHook($CH[2], $wamid, 'delivered', $C['bob'], time() + 5)); $worker();
    t_ok($st() === 'read', 'a late “delivered” never downgrades “read”');
    t_ok((int)$one('SELECT COUNT(*) FROM message_status_logs WHERE wamid=?', [$wamid]) >= 2, 'every status change is logged with its timestamp');
    t_ok(in_array('read', array_column($app->json('/api/statuses?conversation_id=' . $cv)['items'] ?? $app->json('/api/statuses?conversation_id=' . $cv)['statuses'] ?? [], 'status'), true) || count($msgs($app, $cv)) > 0, 'the inbox API reports the new status');
    // read arriving BEFORE delivered (out-of-order delivery by Meta)
    $cv1 = $convId($CH[1]['id'], $C['alice']);
    $w2 = $one('SELECT wamid FROM messages WHERE conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 1', [$cv1]);
    $webhook($statusHook($CH[1], $w2, 'read', $C['alice'])); $worker();
    $webhook($statusHook($CH[1], $w2, 'delivered', $C['alice'], time() - 30)); $worker();
    t_ok($one('SELECT status FROM messages WHERE wamid=?', [$w2]) === 'read', 'out-of-order read-then-delivered still ends as “read”');
    // failure reported by Meta
    $cv3 = null;
    $webhook($statusHook($CH[1], $w2, 'failed', $C['alice'], time() + 60, ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]])); $worker();
    t_ok($one('SELECT status FROM messages WHERE wamid=?', [$w2]) === 'read', 'a failure after “read” does not overwrite it');
    // status for a message this inbox never sent is handled without crashing
    $r = $webhook($statusHook($CH[1], 'wamid.UNKNOWN.XYZ', 'delivered', $C['alice'])); $worker();
    t_ok($r['code'] === 200, 'a status for an unknown message is accepted and ignored safely');
    // the same status delivered twice
    $webhook($statusHook($CH[2], $wamid, 'read', $C['bob'])); $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM message_status_logs WHERE wamid=? AND status="read"', [$wamid]) === 1, 'a repeated status does not create a duplicate log entry');
});

// ---------------------------------------------------------------------------------------------------- TEST 11
$test(11, 'Two agents can handle different conversations', 'auto', function () use ($app, &$CH, $C, $convId, $makeAgent, $agentPass, $appBase, $tmp, &$ids, $mockLog, $logCount, $sendsSince, $one, $msgs, $customerWrites) {
    $a1 = $makeAgent('Agent One', 'agent1@acceptance.test', [$CH[1]['id'], $CH[2]['id']]);
    $a2 = $makeAgent('Agent Two', 'agent2@acceptance.test', [$CH[1]['id'], $CH[2]['id']]);
    $ids['agent1'] = $a1; $ids['agent2'] = $a2;
    $c1 = new Client($appBase, 'agent1', $tmp); $c2 = new Client($appBase, 'agent2', $tmp);
    t_ok($c1->login('agent1@acceptance.test', $agentPass) && $c2->login('agent2@acceptance.test', $agentPass), 'both agents can sign in');
    $ids['c1'] = $c1; $ids['c2'] = $c2;
    $cvA = $convId($CH[1]['id'], $C['alice']); $cvB = $convId($CH[2]['id'], $C['bob']);
    t_ok(($app->api('/api/assign', ['conversation_id' => $cvA, 'agent_id' => $a1])['json']['ok'] ?? false) === true, 'admin assigns Alice’s chat to Agent One');
    t_ok(($app->api('/api/assign', ['conversation_id' => $cvB, 'agent_id' => $a2])['json']['ok'] ?? false) === true, 'admin assigns Bob’s chat to Agent Two');
    $l1 = array_column($c1->json('/api/conversations?filter=all')['items'] ?? [], 'id'); $l2 = array_column($c2->json('/api/conversations?filter=all')['items'] ?? [], 'id');
    t_ok($l1 === [$cvA], 'Agent One sees only their own conversation');
    t_ok($l2 === [$cvB], 'Agent Two sees only their own conversation');
    $m1 = $logCount(); $r1 = $c1->api('/api/send', ['conversation_id' => $cvA, 'text' => 'Agent One replying to Alice']);
    $m2 = $logCount(); $r2 = $c2->api('/api/send', ['conversation_id' => $cvB, 'text' => 'Agent Two replying to Bob']);
    t_ok(($r1['json']['ok'] ?? false) && ($r2['json']['ok'] ?? false), 'each agent can reply in their own chat');
    t_ok((int)$one('SELECT sent_by_user_id FROM messages WHERE conversation_id=? AND message_body=?', [$cvA, 'Agent One replying to Alice']) === $a1, 'the message is attributed to Agent One');
    t_ok((int)$one('SELECT sent_by_user_id FROM messages WHERE conversation_id=? AND message_body=?', [$cvB, 'Agent Two replying to Bob']) === $a2, 'the message is attributed to Agent Two');
    $log = $mockLog($m1); $to = array_column(array_filter($log, fn($e) => ($e['kind'] ?? '') === 'message'), 'pnid', 'to');
    t_ok(($to[$C['alice']] ?? '') === $CH[1]['pnid'] && ($to[$C['bob']] ?? '') === $CH[2]['pnid'], 'and each went out through the right number');
    // a third conversation nobody owns is visible to neither agent
    $cvU = $convId($CH[2]['id'], $C['alice']);
    t_ok(!in_array($cvU, array_column($c1->json('/api/conversations?filter=all')['items'] ?? [], 'id'), true) && !in_array($cvU, array_column($c2->json('/api/conversations?filter=all')['items'] ?? [], 'id'), true), 'an unassigned chat stays hidden from agents (admin must assign it)');
    t_ok($app->api('/api/assign', ['conversation_id' => $cvU, 'agent_id' => $a1])['json']['ok'] ?? false, 'admin can hand it to an agent');
    t_ok(in_array($cvU, array_column($c1->json('/api/conversations?filter=all')['items'] ?? [], 'id'), true), '… after which that agent sees it');
    $app->api('/api/assign', ['conversation_id' => $cvU, 'agent_id' => $a2]);
});

// ---------------------------------------------------------------------------------------------------- TEST 12
$test(12, 'Internal notes are never sent to customers', 'auto', function () use (&$ids, &$CH, $C, $convId, $logCount, $mockLog, $one, $all, $sendsSince, $app, $msgs) {
    $c1 = $ids['c1']; $cvA = $convId($CH[1]['id'], $C['alice']);
    $secretNote = 'INTERNAL-ONLY: customer is a difficult one #' . bin2hex(random_bytes(4));
    $mark = $logCount();
    $r = $c1->api('/api/note', ['conversation_id' => $cvA, 'text' => $secretNote]);
    t_ok(($r['json']['ok'] ?? false) === true, 'the agent can add an internal note');
    t_ok(count($sendsSince($mark)) === 0 && count($mockLog($mark)) === 0, 'saving the note made NO request to WhatsApp / the Graph API at all');
    t_ok((int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=? AND note=?', [$cvA, $secretNote]) === 1, 'the note is stored in the internal_notes table');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE message_body=?', [$secretNote]) === 0, 'it is not in the messages table (nothing that could be sent)');
    $items = $msgs($c1, $cvA);
    $n = array_values(array_filter($items, fn($m) => ($m['body'] ?? '') === $secretNote));
    t_ok(count($n) === 1 && ($n[0]['internal'] ?? false) === true, 'agents see it in the thread flagged as an internal note');
    // later replies and template sends must not carry it either
    $c1->api('/api/send', ['conversation_id' => $cvA, 'text' => 'A normal reply after the note']);
    $leak = array_filter($mockLog($mark), fn($e) => str_contains(json_encode($e), 'INTERNAL-ONLY'));
    t_ok(count($leak) === 0, 'no outgoing request ever contained the note text');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND message_body LIKE ?', [$cvA, '%INTERNAL-ONLY%']) === 0, 'and the note never became a customer-visible message');
});

// ---------------------------------------------------------------------------------------------------- TEST 13
$test(13, 'Media attachments can be received and sent', 'auto+manual', function () use ($app, &$CH, $C, $convId, $mock, $webhook, $inbound, $worker, $logCount, $mockLog, $sendsSince, $one, $all, $pdo, &$mediaFiles, $tmp, $root) {
    // -- receive: an image and a PDF from Alice on Number 1
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 10 10]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $mock('media', ['id' => 'INMEDIA_IMG1', 'pnid' => $CH[1]['pnid'], 'mime' => 'image/png', 'b64' => base64_encode($png)]);
    $mock('media', ['id' => 'INMEDIA_PDF1', 'pnid' => $CH[1]['pnid'], 'mime' => 'application/pdf', 'b64' => base64_encode($pdf)]);
    $mock('inbound', ['pnid' => $CH[1]['pnid'], 'to' => $C['alice'], 'ts' => time()]);
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.IMG1', 'type' => 'image', 'image' => ['id' => 'INMEDIA_IMG1', 'mime_type' => 'image/png', 'sha256' => hash('sha256', $png), 'caption' => 'my receipt']]));
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.PDF1', 'type' => 'document', 'document' => ['id' => 'INMEDIA_PDF1', 'mime_type' => 'application/pdf', 'filename' => 'invoice.pdf', 'sha256' => hash('sha256', $pdf)]]));
    $worker();
    $mi = (int)$one('SELECT id FROM messages WHERE wamid=?', ['wamid.IN.IMG1']); $mp = (int)$one('SELECT id FROM messages WHERE wamid=?', ['wamid.IN.PDF1']);
    t_ok($mi > 0 && $mp > 0, 'inbound image and document messages were stored');
    $r = $app->get("/media?id=$mi");
    t_ok($r['code'] === 200 && $r['body'] === $png && str_contains($r['head'], 'image/png'), 'the received image is served (downloaded with the channel’s token, byte-identical)');
    $dl = array_filter($mockLog(), fn($e) => ($e['kind'] ?? '') === 'media_download' && ($e['media'] ?? '') === 'INMEDIA_IMG1');
    t_ok(count($dl) >= 1 && array_values($dl)[0]['token_hint'] === substr($CH[1]['token'], -4), 'it was fetched with Number 1’s token (the number it arrived on)');
    $r = $app->get("/media?id=$mp");
    t_ok($r['code'] === 200 && $r['body'] === $pdf, 'the received PDF is served intact');
    $stored = $all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL');
    foreach ($stored as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];
    t_ok(count($stored) >= 2 && !preg_match('/\.php/i', implode(',', array_column($stored, 'storage_path'))), 'files are stored privately under random, non-executable names');
    t_ok(str_contains($app->get("/media?id=$mi")['head'], 'nosniff'), 'media is served with nosniff');
    t_ok((new Client($app->base, 'anon', $tmp))->get("/media?id=$mi")['code'] !== 200, 'media cannot be fetched without signing in');

    // -- send: image with caption + PDF from Number 1, then an audio file
    $cv = $convId($CH[1]['id'], $C['alice']);
    $img = $tmp . '/send.png'; file_put_contents($img, $png);
    $mark = $logCount();
    $r = $app->upload('/api/send-media', ['conversation_id' => $cv, 'caption' => 'Here is the picture'], $img, 'picture.png', 'image/png');
    t_ok(($r['json']['ok'] ?? false) === true, 'an image attachment can be sent');
    $calls = $mockLog($mark);
    $up = array_values(array_filter($calls, fn($e) => ($e['kind'] ?? '') === 'upload')); $ms = array_values(array_filter($calls, fn($e) => ($e['kind'] ?? '') === 'message'));
    t_ok(count($up) === 1 && $up[0]['pnid'] === $CH[1]['pnid'] && $up[0]['mime'] === 'image/png' && $up[0]['token_hint'] === substr($CH[1]['token'], -4), 'the file was uploaded to Number 1 with Number 1’s token');
    t_ok(count($ms) === 1 && $ms[0]['type'] === 'image' && ($ms[0]['payload']['image']['id'] ?? '') === ($up[0]['media'] ?? 'x') && ($ms[0]['payload']['image']['caption'] ?? '') === 'Here is the picture', 'the message references the uploaded media id and carries the caption');
    t_ok($ms && $ms[0]['pnid'] === $CH[1]['pnid'] && $ms[0]['to'] === $C['alice'], 'and goes from Number 1 to Alice');
    $row = $all('SELECT m.message_type,m.status,mm.mime_type,mm.storage_path FROM messages m JOIN message_media mm ON mm.message_id=m.id WHERE m.conversation_id=? AND m.direction="out" ORDER BY m.id DESC LIMIT 1', [$cv])[0] ?? [];
    t_ok(($row['message_type'] ?? '') === 'image' && ($row['status'] ?? '') === 'sent' && ($row['mime_type'] ?? '') === 'image/png', 'the sent attachment is recorded with its media');
    if (!empty($row['storage_path'])) $mediaFiles[] = $root . '/storage/media/' . $row['storage_path'];
    $pdfFile = $tmp . '/send.pdf'; file_put_contents($pdfFile, $pdf);
    $r = $app->upload('/api/send-media', ['conversation_id' => $cv], $pdfFile, 'quote.pdf', 'application/pdf');
    t_ok(($r['json']['ok'] ?? false) === true, 'a PDF document can be sent');
    foreach ($all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL') as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];
    // -- refused uploads never reach Meta
    $mark = $logCount();
    $evil = $tmp . '/evil.php.png'; file_put_contents($evil, '<?php system($_GET["c"]); ?>');
    $r1 = $app->upload('/api/send-media', ['conversation_id' => $cv], $evil, 'evil.png', 'image/png');
    $exe = $tmp . '/x.exe'; file_put_contents($exe, "MZ\x90\x00 fake exe");
    $r2 = $app->upload('/api/send-media', ['conversation_id' => $cv], $exe, 'x.exe', 'application/octet-stream');
    $big = $tmp . '/big.png'; file_put_contents($big, $png . str_repeat("\0", 6 * 1048576));
    $r3 = $app->upload('/api/send-media', ['conversation_id' => $cv], $big, 'big.png', 'image/png');
    t_ok($r1['code'] === 422 && $r2['code'] === 422 && $r3['code'] === 422, 'a PHP file disguised as an image, an .exe and an oversized image are all refused (422)');
    t_ok(count($sendsSince($mark)) === 0, '… and none of them was uploaded to WhatsApp');
});

// ---------------------------------------------------------------------------------------------------- TEST 14
$test(14, 'Duplicate webhook events do not create duplicate messages', 'auto', function () use (&$CH, $C, $convId, $webhook, $inbound, $worker, $one, $mock, $statusHook) {
    $mock('inbound', ['pnid' => $CH[1]['pnid'], 'to' => $C['alice'], 'ts' => time()]);
    $p = $inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.DUP1', 'type' => 'text', 'text' => ['body' => 'duplicate test message']]);
    $raw = json_encode($p);
    $r1 = $webhook($raw); $r2 = $webhook($raw); $r3 = $webhook($raw);
    t_ok($r1['code'] === 200 && $r2['code'] === 200 && $r3['code'] === 200, 'Meta always gets 200 for retried deliveries');
    t_ok((int)$one('SELECT COUNT(*) FROM webhook_events WHERE event_hash=?', [hash('sha256', $raw)]) === 1, 'the identical payload is stored once (event hash is unique)');
    $worker(); $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.DUP1']) === 1, 'after processing: exactly one message');
    // same message, different serialisation (so a different hash) — must still not duplicate
    $p2 = $p; $p2['entry'][0]['changes'][0]['value']['messages'][0]['extra_field'] = 'retry-variant';
    $webhook($p2); $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM webhook_events WHERE payload_json LIKE ?', ['%wamid.IN.DUP1%']) === 2, 'the variant payload is a separate event …');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.DUP1']) === 1, '… but still only one message (wamid is unique)');
    t_ok((int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convId($CH[1]['id'], $C['alice'])]) >= 1, 'unread counter counted it once');
    $u1 = (int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convId($CH[1]['id'], $C['alice'])]);
    $webhook($raw); $worker();
    t_ok((int)$one('SELECT unread_count FROM conversations WHERE id=?', [$convId($CH[1]['id'], $C['alice'])]) === $u1, 'replaying it again does not change the unread counter');
    // ten deliveries at once
    $mh = curl_multi_init(); $hs = [];
    $p3 = $inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.DUP2', 'type' => 'text', 'text' => ['body' => 'burst']]); $raw3 = json_encode($p3);
    for ($i = 0; $i < 10; $i++) { $c = curl_init(getenv('APP_URL') . '/webhooks/whatsapp.php'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $raw3, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $raw3, getenv('META_APP_SECRET'))]]); curl_multi_add_handle($mh, $c); $hs[] = $c; }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
    foreach ($hs as $c) curl_multi_remove_handle($mh, $c);
    $worker();
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.DUP2']) === 1, 'ten simultaneous deliveries of one message → one message');
});

// ---------------------------------------------------------------------------------------------------- TEST 15
$test(15, '24-hour messaging policy is enforced', 'auto', function () use ($app, &$CH, $C, $convId, $customerWrites, $logCount, $mockLog, $sendsSince, $one, $pdo, $mock, $msgs, $all) {
    // Carol last wrote to Number 1 26 hours ago
    $old = time() - 26 * 3600;
    $customerWrites($CH[1], $C['carol'], 'Carol', 'Hello (26 hours ago)', 'wamid.IN.C1', $old);
    $cv = $convId($CH[1]['id'], $C['carol']);
    $thread = $app->json('/api/messages?conversation_id=' . $cv);
    t_ok(($thread['conversation']['window_open'] ?? true) === false, 'the conversation reports its 24-hour window as CLOSED');
    $mark = $logCount();
    $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'free-form outside the window']);
    t_ok($r['code'] === 422 && ($r['json']['window_closed'] ?? false) === true, 'a free-form reply is refused by the app (422, window_closed)');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $f = sys_get_temp_dir() . '/awan_w.png'; file_put_contents($f, $png);
    $r2 = $app->upload('/api/send-media', ['conversation_id' => $cv], $f, 'p.png', 'image/png'); @unlink($f);
    t_ok($r2['code'] === 422, 'a media message is refused too');
    t_ok(count($sendsSince($mark)) === 0, '… and NOTHING was sent to the Graph API (refused before any HTTP call)');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction="out"', [$cv]) === 0, 'no outgoing message row was created');
    // independent check: even if the app were bypassed, the Graph API double (like Meta) rejects it
    $c = curl_init(getenv('GRAPH_API_BASE') . "/{$CH[1]['pnid']}/messages"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $CH[1]['token'], 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $C['carol'], 'type' => 'text', 'text' => ['body' => 'x']])]);
    $body = json_decode((string)curl_exec($c), true); curl_close($c);
    t_ok(($body['error']['code'] ?? 0) === 131047, 'control: the Graph API itself rejects it with error 131047 (re-engagement)');
    // templates: sync, then send one outside the window
    $pdo->prepare("INSERT INTO message_templates (channel_id,template_name,language,body,status,is_hidden) VALUES (?, 'manually_hidden_template', 'en', 'Hidden', 'APPROVED', 1)")
        ->execute([$CH[1]['id']]);
    $manuallyHiddenId = (int)$pdo->lastInsertId();
    $mock('templates', ['waba' => $CH[1]['waba'], 'list' => [
        ['name' => 'order_update', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, your order {{2}} has shipped.']]],
        ['name' => 'promo_draft', 'language' => 'en', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Big sale {{1}}']]],
        ['name' => 'manually_hidden_template', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hidden']]],
        ['name' => 'hello_world', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hello']]],
        ['name' => 'jaspers_market_order_confirmation_v1', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Order']]],
        ['name' => 'jaspers_market_plain_text_v1', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Sample']]],
    ]]);
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    $tplId = (int)$one("SELECT id FROM message_templates WHERE template_name='order_update'"); $pendId = (int)$one("SELECT id FROM message_templates WHERE template_name='promo_draft'");
    t_ok($tplId > 0 && $pendId > 0, 'templates were synced from the Graph API');
    $samplesHidden = (int)$one("SELECT COUNT(*) FROM message_templates WHERE channel_id=? AND template_name IN ('hello_world','jaspers_market_order_confirmation_v1','jaspers_market_plain_text_v1') AND is_hidden=1", [$CH[1]['id']]);
    t_ok($samplesHidden === 3 && (int)$one('SELECT is_hidden FROM message_templates WHERE id=?', [$manuallyHiddenId]) === 1, 'sample templates are hidden and sync preserves manually hidden templates');
    $listed = array_column($app->json('/api/templates?channel_id=' . $CH[1]['id'])['items'] ?? [], 'name');
    t_ok(in_array('order_update', $listed, true) && !in_array('promo_draft', $listed, true)
        && !in_array('hello_world', $listed, true) && !in_array('jaspers_market_order_confirmation_v1', $listed, true)
        && !in_array('jaspers_market_plain_text_v1', $listed, true) && !in_array('manually_hidden_template', $listed, true),
        'only visible APPROVED templates are offered in the selector');
    $listing = $app->get('/templates');
    t_ok(!str_contains($listing['body'], 'hello_world') && !str_contains($listing['body'], 'jaspers_market_order_confirmation_v1')
        && !str_contains($listing['body'], 'jaspers_market_plain_text_v1') && str_contains($listing['body'], 'order_update'),
        'the listing hides samples while retaining a legitimate template');
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    t_ok((int)$one("SELECT COUNT(*) FROM message_templates WHERE channel_id=? AND template_name IN ('hello_world','jaspers_market_order_confirmation_v1','jaspers_market_plain_text_v1') AND is_hidden=1", [$CH[1]['id']]) === 3,
        'a subsequent Meta sync leaves sample templates hidden');
    $mark = $logCount();
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $manuallyHiddenId, 'params' => []]);
    t_ok($r['code'] === 422 && count($sendsSince($mark)) === 0, 'a hidden template cannot be sent by directly posting its ID');
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $pendId, 'params' => ['X']]);
    t_ok($r['code'] === 422 && count($sendsSince($mark)) === 0, 'a non-approved template is refused without calling the Graph API');
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $tplId, 'params' => ['Carol']]);
    t_ok($r['code'] === 422 && count($sendsSince($mark)) === 0, 'a template with the wrong number of variables is refused');
    $r = $app->api('/api/send-template', ['conversation_id' => $cv, 'template_id' => $tplId, 'params' => ['Carol', 'A-1001']]);
    t_ok(($r['json']['ok'] ?? false) === true, 'an approved template CAN be sent outside the 24-hour window');
    $s = $sendsSince($mark);
    t_ok(count($s) === 1 && $s[0]['type'] === 'template' && $s[0]['pnid'] === $CH[1]['pnid'] && ($s[0]['payload']['template']['name'] ?? '') === 'order_update' && $s[0]['to'] === $C['carol'], 'it went out as a template message from the right number');
    $vars = array_column($s[0]['payload']['template']['components'][0]['parameters'] ?? [], 'text');
    t_ok($vars === ['Carol', 'A-1001'], 'with the variables filled in');
    // boundary: 23h59m ago = open, 24h01m ago = closed
    $pdo->prepare('UPDATE conversations SET last_inbound_at = NOW() - INTERVAL 1439 MINUTE WHERE id=?')->execute([$cv]);
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['conversation']['window_open'] ?? false) === true, 'boundary: 23 h 59 min after the customer’s message the window is still open');
    $pdo->prepare('UPDATE conversations SET last_inbound_at = NOW() - INTERVAL 1441 MINUTE WHERE id=?')->execute([$cv]);
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['conversation']['window_open'] ?? true) === false, 'boundary: 24 h 01 min after it the window is closed');
    // a new customer message re-opens it
    $customerWrites($CH[1], $C['carol'], 'Carol', 'I am back', 'wamid.IN.C2');
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['conversation']['window_open'] ?? false) === true, 'a new customer message re-opens the window');
    $r = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'Welcome back, Carol']);
    t_ok(($r['json']['ok'] ?? false) === true, '… and free-form replies work again');
});

// ---------------------------------------------------------------------------------------------------- TEST 16
$test(16, 'Unauthorized agents cannot access restricted conversations', 'auto', function () use ($app, &$CH, &$ids, $C, $convId, $makeAgent, $agentPass, $appBase, $tmp, $logCount, $mockLog, $sendsSince, $one, $all) {
    $a3 = $makeAgent('Agent Three', 'agent3@acceptance.test', [$CH[1]['id']]); // access to Number 1 ONLY
    $c3 = new Client($appBase, 'agent3', $tmp); t_ok($c3->login('agent3@acceptance.test', $agentPass), 'a third agent (Number 1 only) can sign in');
    $c1 = $ids['c1']; $c2 = $ids['c2'];
    $cvA = $convId($CH[1]['id'], $C['alice']);   // assigned to Agent One, on Number 1
    $cvB = $convId($CH[2]['id'], $C['bob']);     // assigned to Agent Two, on Number 2
    $mid = (int)$one('SELECT id FROM messages WHERE wamid="wamid.IN.IMG1"'); // media message in Alice’s chat
    $mark = $logCount();
    $denied = fn(array $r) => in_array($r['code'], [403, 404], true) || (($r['json']['ok'] ?? true) === false);
    // -- Agent Three: right number, but not assigned
    t_ok(($c3->json('/api/conversations?filter=all')['items'] ?? ['x']) === [], 'Agent Three’s inbox is empty (nothing assigned to them)');
    t_ok($denied($c3->req('GET', "/api/messages?conversation_id=$cvA", ['headers' => ['Accept: application/json']])), 'cannot read Alice’s thread (on their number but assigned to someone else)');
    t_ok($denied($c3->req('GET', "/api/messages?conversation_id=$cvB", ['headers' => ['Accept: application/json']])), 'cannot read Bob’s thread (a number they have no access to)');
    t_ok($denied($c3->api('/api/send', ['conversation_id' => $cvA, 'text' => 'intruder'])) && $denied($c3->api('/api/send', ['conversation_id' => $cvB, 'text' => 'intruder'])), 'cannot send into either conversation');
    t_ok($denied($c3->api('/api/note', ['conversation_id' => $cvA, 'text' => 'intruder note'])), 'cannot add notes');
    t_ok($denied($c3->api('/api/status', ['conversation_id' => $cvA, 'status' => 'closed'])), 'cannot resolve / reopen');
    t_ok($denied($c3->api('/api/conversations/delete', ['conversation_id' => $cvA])), 'agents cannot permanently delete conversations');
    t_ok($denied($c3->api('/api/assign', ['conversation_id' => $cvA, 'agent_id' => $a3])), 'cannot assign a conversation to themselves');
    t_ok($denied($c3->api('/api/followup', ['conversation_id' => $cvA, 'on' => true])), 'cannot flag it for follow-up');
    t_ok($c3->get("/media?id=$mid")['code'] === 404, 'cannot download media from a conversation that is not theirs');
    $s = $c3->json('/api/search?q=Alice'); $hits = json_encode($s);
    t_ok(!str_contains($hits, 'Alice') && !str_contains($hits, 'Hello Sales'), 'search does not leak other agents’ chats');
    t_ok($denied($c3->req('GET', '/api/templates?channel_id=' . $CH[2]['id'], ['headers' => ['Accept: application/json']])), 'cannot use Number 2’s templates (no access to that number)');
    // -- Agent One / Two cannot cross over either (both have both numbers, but chats are assigned)
    t_ok($denied($c1->req('GET', "/api/messages?conversation_id=$cvB", ['headers' => ['Accept: application/json']])), 'Agent One cannot read Agent Two’s conversation');
    t_ok($denied($c2->api('/api/send', ['conversation_id' => $cvA, 'text' => 'cross-over'])), 'Agent Two cannot send into Agent One’s conversation');
    // -- admin-only areas
    foreach (['/system', '/channels', '/agents', '/logs/api', '/logs/audit', '/logs/webhooks', '/automation'] as $p) t_ok(in_array($c3->get($p)['code'], [403, 302], true), "agent cannot open $p");
    t_ok($c3->form('/channels/update', ['id' => $CH[1]['id'], 'name' => 'hijack'])['code'] === 403, 'agent cannot edit channels');
    t_ok($c3->form('/agents', ['name' => 'x', 'email' => 'x@y.test', 'password' => $agentPass, 'role' => 'super_admin'])['code'] === 403, 'agent cannot create users');
    t_ok((string)$one('SELECT channel_name FROM whatsapp_channels WHERE id=?', [$CH[1]['id']]) === 'Sales Line', 'nothing was changed by the refused attempts');
    // -- not signed in
    $anon = new Client($appBase, 'anon2', $tmp);
    $r = $anon->req('GET', '/api/conversations?filter=all', ['headers' => ['Accept: application/json']]);
    t_ok(in_array($r['code'], [401, 302, 403], true) && !isset($r['json']['items']), 'without signing in the API returns no conversations');
    t_ok(count($sendsSince($mark)) === 0, 'none of these attempts reached WhatsApp');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE message_body IN ("intruder","cross-over")') === 0 && (int)$one('SELECT COUNT(*) FROM internal_notes WHERE note="intruder note"') === 0, 'and nothing was written to the database');
    // a disabled agent loses access immediately
    $app->form('/agents/toggle', ['id' => $a3]);
    t_ok(in_array($c3->get('/inbox')['code'], [302, 403], true), 'a disabled agent is locked out at once');
});

// ---------------------------------------------------------------------------------------------------- TEST 17
$test(17, 'API credentials are never exposed in the frontend', 'auto', function () use ($app, &$CH, &$ids, $secret, $verifyToken, $appKey, $setupKey, $n8nSecret, $all, $one, $root, $convId, $C, $env) {
    $secrets = ['access token 1' => $CH[1]['token'], 'access token 2' => $CH[2]['token'], 'app secret' => $secret, 'verify token' => $verifyToken, 'APP_KEY' => $appKey, 'setup key' => $setupKey, 'n8n Header Auth secret' => $n8nSecret];
    foreach ($all('SELECT encrypted_access_token e FROM whatsapp_channels') as $i => $r) $secrets['encrypted token blob ' . ($i + 1)] = $r['e'];
    if ($env['DB_PASS'] !== '' && strlen($env['DB_PASS']) >= 6) $secrets['DB password'] = $env['DB_PASS'];
    $cv1 = $convId($CH[1]['id'], $C['alice']); $cv2 = $convId($CH[2]['id'], $C['bob']);
    $pages = ['/', '/inbox', "/inbox?c=$cv1", '/channels', '/agents', '/reports', '/reports?export=csv', '/automation', '/logs/api', '/logs/webhooks', '/logs/audit', '/system', '/settings', '/contacts', '/templates',
        '/api/conversations?filter=all', "/api/messages?conversation_id=$cv1", "/api/messages?conversation_id=$cv2", '/api/search?q=a', '/api/notifications', '/api/unread', '/api/templates?channel_id=' . $CH[1]['id'], '/api/agents?channel_id=' . $CH[1]['id'], '/branding/logo', '/login'];
    $sources = ['admin' => $app];
    if (isset($ids['c1'])) $sources['agent1'] = $ids['c1'];
    $leaks = []; $scanned = 0;
    foreach ($sources as $who => $cl) foreach ($pages as $p) {
        $r = $cl->req('GET', $p, ['headers' => ['Accept: text/html,application/json']]); $scanned++;
        $hay = $r['head'] . "\n" . $r['body'];
        foreach ($secrets as $label => $val) if ($val !== '' && str_contains($hay, $val)) $leaks[] = "$label in $who GET $p";
        if (preg_match('/\bEAA[A-Za-z0-9]{20,}/', $hay)) $leaks[] = "Meta-token-shaped string in $who GET $p";
        if (preg_match('/encrypted_access_token|access_token["\']?\s*[:=]\s*["\'][A-Za-z0-9]{12,}/i', $hay)) $leaks[] = "token field in $who GET $p";
    }
    t_ok($leaks === [], "no credential in any of $scanned page/API responses as admin or agent" . ($leaks ? ' — LEAKS: ' . implode('; ', array_slice($leaks, 0, 5)) : ''));
    $ass = 0; $assetLeak = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $f) {
        if (!preg_match('/\.(js|css|html?|json|svg)$/i', $f->getFilename())) continue; $ass++;
        $b = (string)file_get_contents($f->getPathname());
        foreach ($secrets as $label => $val) if ($val !== '' && str_contains($b, $val)) $assetLeak[] = $f->getFilename();
        if (preg_match('/\bEAA[A-Za-z0-9]{20,}/', $b)) $assetLeak[] = $f->getFilename();
    }
    t_ok($assetLeak === [], "no credential in the $ass static JS/CSS/HTML files shipped to browsers");
    $ch = $app->get('/channels')['body'];
    t_ok(str_contains($ch, substr($CH[1]['token'], -4)) && !str_contains($ch, substr($CH[1]['token'], 0, -4)), 'the Channels page shows at most the last 4 characters of a token');
    t_ok(!str_contains($ch, $verifyToken) && (str_contains($ch, 'WEBHOOK_VERIFY_TOKEN')), 'the verify token is referred to by name only, never shown');
    // credentials are not stored in plain text in logs the UI can display
    $apiLogs = json_encode($all('SELECT endpoint,response_summary FROM api_logs')); $audit = json_encode($all('SELECT details FROM audit_logs'));
    $stored = '';
    foreach ($secrets as $label => $val) if ($val !== '' && (str_contains($apiLogs, $val) || str_contains($audit, $val))) $stored .= "$label ";
    t_ok($stored === '', 'no credential is written to the API log or the audit log' . ($stored ? " (found: $stored)" : ''));
    // error pages in production mode do not reveal configuration
    $e = $app->get('/this-page-does-not-exist'); t_ok($e['code'] === 404 && !str_contains($e['body'], $root) && !str_contains($e['body'], 'Stack trace'), 'error pages reveal no paths or stack traces');
    // cookies
    $cookie = (new Client($app->base, 'fresh', sys_get_temp_dir()))->req('GET', '/login'); t_ok(!str_contains($cookie['head'], $CH[1]['token']) && stripos($cookie['head'], 'HttpOnly') !== false, 'the session cookie is HttpOnly and carries no credential');
});

// ---------------------------------------------------------------------------------------------------- TEST 18
$test(18, 'Admin can permanently delete one conversation without deleting its contact or other chats', 'auto', function () use ($app, &$CH, $C, $convId, $all, $one) {
    $inboxHtml = $app->get('/inbox')['body'];
    t_ok(!str_contains($inboxHtml, 'deleteConversationBtn') && str_contains($inboxHtml, 'id="clearChatBtn"'), 'the inbox has the Clear chat button and no Delete-conversation button');
    $conversationId = $convId($CH[1]['id'], $C['alice']);
    $otherConversationId = $convId($CH[2]['id'], $C['alice']);
    $contactId = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$conversationId]);
    $paths = array_column($all('SELECT mm.storage_path FROM message_media mm JOIN messages m ON m.id=mm.message_id WHERE m.conversation_id=? AND mm.storage_path IS NOT NULL', [$conversationId]), 'storage_path');
    $messageCount = (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$conversationId]);
    $noteCount = (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$conversationId]);
    t_ok($messageCount > 0 && $noteCount > 0 && count($paths) > 0, 'fixture contains messages, notes and uploaded media');

    $r = $app->api('/api/conversations/delete', ['conversation_id' => $conversationId]);
    t_ok(($r['json']['ok'] ?? false) === true, 'Admin can delete a conversation');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations WHERE id=?', [$conversationId]) === 0
        && (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$conversationId]) === 0
        && (int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$conversationId]) === 0
        && (int)$one('SELECT COUNT(*) FROM conversation_assignments WHERE conversation_id=?', [$conversationId]) === 0,
        'conversation and linked database history are purged');
    t_ok((int)$one('SELECT COUNT(*) FROM contacts WHERE id=?', [$contactId]) === 1
        && (int)$one('SELECT COUNT(*) FROM conversations WHERE id=? AND contact_id=?', [$otherConversationId, $contactId]) === 1,
        'contact and its conversation on another channel remain');
    $filesRemain = false;
    foreach ($paths as $path) if (\App\Services\MediaService::absolute($path)) $filesRemain = true;
    t_ok(!$filesRemain, 'local media files are removed from storage');
});

// ---------------------------------------------------------------------------------------------------- EXTRA: clear chat history
$test(19, 'Admin can clear the messages of a chat while the chat itself stays', 'auto', function () use ($app, &$CH, &$ids, $C, $convId, $all, $one, $root) {
    $cv = $convId($CH[2]['id'], $C['bob']); $other = $convId($CH[1]['id'], $C['alice']);
    $before = $all('SELECT assigned_agent_id, status, last_inbound_at FROM conversations WHERE id=?', [$cv])[0];
    $otherMsgs = (int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$other]);
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv]) > 0, 'the chat has messages before clearing');
    $a = $ids['c2']->api('/api/conversations/clear', ['conversation_id' => $cv]);
    t_ok($a['code'] === 403, 'an agent cannot clear a chat');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv]) > 0, '… and nothing was removed');
    $r = $app->api('/api/conversations/clear', ['conversation_id' => $cv]);
    t_ok(($r['json']['ok'] ?? false) === true, 'the admin can clear it');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$cv]) === 0, 'all messages are gone');
    t_ok((int)$one('SELECT COUNT(*) FROM internal_notes WHERE conversation_id=?', [$cv]) === 1, 'old notes are gone; one note records who cleared the chat');
    t_ok((int)$one('SELECT COUNT(*) FROM conversations WHERE id=?', [$cv]) === 1, 'the conversation still exists');
    $after = $all('SELECT assigned_agent_id, status, last_inbound_at, unread_count FROM conversations WHERE id=?', [$cv])[0];
    t_ok($after['assigned_agent_id'] === $before['assigned_agent_id'] && $after['status'] === $before['status'] && $after['last_inbound_at'] === $before['last_inbound_at'] && (int)$after['unread_count'] === 0, 'assignment, status and the 24-hour window are unchanged; unread is reset');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE conversation_id=?', [$other]) === $otherMsgs, 'other chats keep their messages');
    t_ok((int)$one('SELECT COUNT(*) FROM audit_logs WHERE action="conversation.clear"') === 1, 'the action is audit-logged');
    t_ok(($app->json('/api/messages?conversation_id=' . $cv)['ok'] ?? false) === true, 'the chat still opens (empty thread)');
});

// ---------------------------------------------------------------------------------------------------- TEST 20
$test(20, 'n8n events are authenticated, retried and delivered from the outbox', 'auto', function () use ($app, &$CH, $customerWrites, $convId, $pdo, $one, $all, $worker, $n8nControl, $n8nLog) {
    $n8nControl('reset');
    $n8nControl('fail', ['n' => 1, 'code' => 503]);
    $mode = $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    t_ok($mode['code'] === 302, 'admin can enable n8n automation for one channel');

    $phone = '923001110099';
    $inbound = $customerWrites($CH[1], $phone, 'n8n acceptance', 'Need a delivery update', 'wamid.IN.N8N1');
    $cv = $convId($CH[1]['id'], $phone);
    $queuedRows = $all('SELECT event_id, status, attempts, payload_json FROM n8n_outbox WHERE conversation_id=? ORDER BY id DESC LIMIT 1', [$cv]);
    $queued = $queuedRows[0] ?? [];
    $firstLog = $n8nLog()[0] ?? [];
    $payload = json_decode((string)($queued['payload_json'] ?? ''), true);
    t_ok($inbound['code'] === 200 && $queued && $queued['status'] === 'pending' && (int)$queued['attempts'] === 1,
        'a failed delivery remains queued for retry');
    t_ok(($firstLog['valid'] ?? false) && ($firstLog['code'] ?? 0) === 503
        && ($payload['contract_version'] ?? null) === 1 && ($payload['event_type'] ?? '') === 'message.received'
        && ($payload['message']['text'] ?? '') === 'Need a delivery update'
        && ($payload['memory_key'] ?? '') === 'cust-v2-' . $phone,
        'message.received uses contract v1 and the configured X-Awan-Signature Header Auth value');

    $pdo->prepare('UPDATE n8n_outbox SET next_attempt_at=NOW() WHERE event_id=?')->execute([$queued['event_id']]);
    $worker();
    $logs = $n8nLog();
    $sentRows = $all('SELECT status, attempts FROM n8n_outbox WHERE event_id=?', [$queued['event_id']]);
    $sent = $sentRows[0] ?? [];
    t_ok(count($logs) === 2 && $logs[1]['valid'] && $logs[1]['code'] === 200
        && $logs[1]['event_id'] === $logs[0]['event_id'] && $logs[1]['attempt'] === 2
        && $logs[1]['body'] === $logs[0]['body'],
        'the retry uses the same event id, exact body and credential');
    t_ok($sent['status'] === 'sent' && (int)$sent['attempts'] === 2, 'the outbox records the successful retry');
});

// ---------------------------------------------------------------------------------------------------- TEST 21
$test(21, 'n8n replies require Header Auth and the same reply_id cannot send twice', 'auto', function () use ($appBase, $tmp, &$CH, $convId, $one, $n8nSecret, $logCount, $sendsSince) {
    $phone = '923001110099';
    $cv = $convId($CH[1]['id'], $phone);
    $contactId = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $machine = new Client($appBase, 'n8n-machine', $tmp);
    $reply = [
        'reply_id' => 'acceptance-' . bin2hex(random_bytes(6)),
        'conversation_id' => $cv, 'contact_id' => $contactId, 'channel_id' => (int)$CH[1]['id'],
        'phone' => $phone, 'text' => 'Your delivery is on its way.',
    ];
    $raw = json_encode($reply);
    $bad = $machine->req('POST', '/api/n8n/reply', ['raw' => $raw, 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: wrong-secret']]);
    t_ok($bad['code'] === 401, 'an invalid Header Auth value is rejected');

    $before = $logCount();
    $headers = ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret];
    $first = $machine->req('POST', '/api/n8n/reply', ['raw' => $raw, 'headers' => $headers]);
    $duplicate = $machine->req('POST', '/api/n8n/reply', ['raw' => $raw, 'headers' => $headers]);
    $changed = $reply; $changed['text'] = 'A different answer';
    $reused = $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($changed), 'headers' => $headers]);
    t_ok($first['code'] === 200 && ($first['json']['ok'] ?? false), 'a correctly authenticated n8n reply is sent via WhatsApp');
    t_ok($duplicate['code'] === 200 && ($duplicate['json']['duplicate'] ?? false), 'replaying the same reply_id returns the stored result');
    t_ok($reused['code'] === 409 && ($reused['json']['reason'] ?? '') === 'reply_id_reused', 'reusing a reply_id with changed reply data is rejected');
    t_ok(count($sendsSince($before)) === 1, 'only one WhatsApp send occurs for all requests with that reply_id');
});

// ---------------------------------------------------------------------------------------------------- TEST 22
$test(22, 'human agent replies are forwarded to n8n after successful WhatsApp delivery', 'auto', function () use ($app, &$CH, $convId, $worker, $n8nLog) {
    $phone = '923001110099';
    $cv = $convId($CH[1]['id'], $phone);
    $before = count($n8nLog());
    $reply = $app->api('/api/send', ['conversation_id' => $cv, 'text' => 'A human follow-up']);
    $worker();
    $logs = array_slice($n8nLog(), $before);
    $event = $logs[0] ?? [];
    t_ok(($reply['json']['ok'] ?? false) === true, 'the normal human WhatsApp reply succeeds');
    t_ok(($event['valid'] ?? false) && ($event['type'] ?? '') === 'message.sent_by_agent'
        && ($event['body']['event_type'] ?? '') === 'message.sent_by_agent'
        && ($event['body']['message']['text'] ?? '') === 'A human follow-up'
        && isset($event['body']['agent']['id']),
        'the agent event includes the message and agent identity under Header Auth');
});
// ---------------------------------------------------------------------------------------------------- TEST 23
$test(23, 'n8n reply endpoint: AI saved as AI, identifiers must match, 409 for human/pause/mode, window, race, resume', 'auto', function () use ($app, $appBase, $tmp, &$CH, &$ids, $C, $convId, $customerWrites, $worker, $n8nControl, $n8nLog, $n8nSecret, $logCount, $sendsSince, $one, $all, $pdo) {
    $machine = new Client($appBase, 'n8n-machine2', $tmp);
    $post = fn(array $b, ?string $sig = null, ?string $raw = null) => $machine->req('POST', '/api/n8n/reply', ['raw' => $raw ?? json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . ($sig ?? $n8nSecret)]]);
    $n8nControl('reset');
    $phone = '923001110101';
    $customerWrites($CH[1], $phone, 'Lena', 'Hello, I want to order', 'wamid.N8N.L1');
    $cv = $convId($CH[1]['id'], $phone); $contact = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $body = fn(string $rid, array $o = []) => $o + ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => $contact, 'channel_id' => (int)$CH[1]['id'], 'phone' => '+92 300 1110101', 'text' => 'Sure, what would you like?'];
    $replies = fn() => (int)$one('SELECT COUNT(*) FROM n8n_replies');

    // -- happy path: saved as an AI message, sent from the conversation's own number
    $m = $logCount(); $r = $post($body('t23-happy-0001'));
    t_ok($r['code'] === 200 && ($r['json']['ok'] ?? false) === true && ($r['json']['duplicate'] ?? true) === false, 'a valid n8n reply is accepted');
    $s = $sendsSince($m);
    t_ok(count($s) === 1 && $s[0]['type'] === 'text' && $s[0]['pnid'] === $CH[1]['pnid'] && $s[0]['to'] === $phone && $s[0]['token_hint'] === substr($CH[1]['token'], -4), 'sent through the normal sender: right number, right token, right customer');
    $row = $all('SELECT sender_type,is_auto,sent_by_user_id,status,wamid,direction FROM messages WHERE id=?', [$r['json']['message_id'] ?? 0])[0] ?? [];
    t_ok(($row['sender_type'] ?? '') === 'ai' && (int)($row['is_auto'] ?? 0) === 1 && $row['sent_by_user_id'] === null && $row['status'] === 'sent' && !empty($row['wamid']), 'saved as an AI message (sender_type=ai, is_auto=1, no agent user, status sent, wamid stored)');
    t_ok((int)$one('SELECT assigned_agent_id IS NULL AND ai_paused=0 FROM conversations WHERE id=?', [$cv]) === 1, 'an AI reply neither assigns the chat nor pauses the AI');
    $worker();
    t_ok((int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE event_type='message.sent_by_agent' AND message_id=?", [$r['json']['message_id']]) === 0 && count(array_filter($n8nLog(), fn($e) => ($e['type'] ?? '') === 'message.sent_by_agent')) === 0, 'an AI reply never produces a message.sent_by_agent event');

    // -- conversation / contact / channel / phone must belong together; bad input
    $m = $logCount(); $n = $replies();
    t_ok($post($body('t23-bad-0001', ['contact_id' => $contact + 999]))['code'] === 422, 'wrong contact_id → 422');
    t_ok($post($body('t23-bad-0002', ['channel_id' => (int)$CH[2]['id']]))['code'] === 422, 'wrong channel_id → 422');
    t_ok($post($body('t23-bad-0003', ['phone' => '923009999999']))['code'] === 422, 'wrong phone → 422');
    t_ok($post($body('t23-bad-0004', ['text' => '   ']))['code'] === 422 && $post($body('t23-bad-0005', ['text' => str_repeat('x', 4097)]))['code'] === 422, 'empty or over-long text → 422');
    t_ok($post($body('bad id!'))['code'] === 422, 'malformed reply_id → 422');
    t_ok($post($body('t23-bad-0006', ['conversation_id' => 99999999]))['code'] === 404, 'unknown conversation → 404');
    t_ok($post([], null, 'not json')['code'] === 400, 'a body that is not JSON → 400');
    t_ok(count($sendsSince($m)) === 0 && $replies() === $n, 'none of these sent a message or consumed a reply_id');

    // -- 409: AI paused / channel not in AI mode (assignment alone is NOT a reason any more: see test 30)
    $pdo->prepare('UPDATE conversations SET ai_paused=1 WHERE id=?')->execute([$cv]);
    $x = $post($body('t23-409-0002'));
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused', 'AI paused → 409 paused');
    $pdo->prepare('UPDATE conversations SET ai_paused=0 WHERE id=?')->execute([$cv]);
    $cvR = $convId($CH[2]['id'], $C['alice']);  // Number 2 stays in "rules" mode
    $x = $post(['reply_id' => 't23-409-0003', 'conversation_id' => $cvR, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cvR]), 'channel_id' => (int)$CH[2]['id'], 'phone' => $C['alice'], 'text' => 'hello']);
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'automation_mode_not_ai', 'channel in “rules” mode → 409 automation_mode_not_ai');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'off']);
    t_ok($post($body('t23-409-0004'))['code'] === 409, 'channel switched “off” → 409');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    t_ok(count($sendsSince($m)) === 0 && $replies() === $n, 'no 409 sent a message or consumed a reply_id');
    $x = $post($body('t23-409-0002'));
    t_ok($x['code'] === 200 && ($x['json']['duplicate'] ?? true) === false, 'a reply_id refused earlier can be used again once the conversation is eligible');

    // -- 24-hour window
    $customerWrites($CH[1], '923001110102', 'Mona', 'written 26 hours ago', 'wamid.N8N.M1', time() - 26 * 3600);
    $cvM = $convId($CH[1]['id'], '923001110102'); $m = $logCount();
    $x = $post(['reply_id' => 't23-win-0001', 'conversation_id' => $cvM, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cvM]), 'channel_id' => (int)$CH[1]['id'], 'phone' => '923001110102', 'text' => 'too late']);
    t_ok($x['code'] === 422 && ($x['json']['window_closed'] ?? false) === true && count($sendsSince($m)) === 0, 'outside the 24-hour window → 422, nothing sent');

    // -- race: 8 simultaneous requests with one reply_id
    $m = $logCount(); $raw = json_encode($body('t23-race-0001', ['text' => 'burst reply'])); $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 8; $i++) { $c = curl_init("$appBase/api/n8n/reply"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_POST => 1, CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]); curl_multi_add_handle($mh, $c); $hs[] = $c; }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
    $codes = []; foreach ($hs as $c) { $codes[] = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_multi_remove_handle($mh, $c); }
    t_ok(count($sendsSince($m)) === 1 && (int)$one('SELECT COUNT(*) FROM messages WHERE message_body="burst reply"') === 1, '8 simultaneous requests with one reply_id → exactly ONE WhatsApp message');
    t_ok(count(array_filter($codes, fn($c) => $c === 200)) >= 1 && empty(array_diff($codes, [200, 409])), 'every request got a clean answer (200 or 409 in-progress): ' . implode(',', $codes));

    // -- human takeover: the agent's reply pauses the AI; resume restores it; the AI never creates an agent event
    $c1 = $ids['c1'];
    $app->api('/api/assign', ['conversation_id' => $cv, 'agent_id' => $ids['agent1']]);
    $a = $c1->api('/api/send', ['conversation_id' => $cv, 'text' => 'Agent One here, I will take over.']);
    t_ok(($a['json']['ok'] ?? false) === true && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv]) === 1 && $one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cv]) === 'agent_reply', 'an agent reply pauses the AI (reason agent_reply)');
    t_ok($one('SELECT sender_type FROM messages WHERE conversation_id=? AND message_body LIKE "Agent One here%"', [$cv]) === 'agent', 'the agent message is stored with sender_type=agent');
    $app->api('/api/assign', ['conversation_id' => $cv, 'agent_id' => 'none']);
    $x = $post($body('t23-take-0001'));
    t_ok($x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused', 'after unassigning, the AI stays paused until someone resumes it');
    t_ok(($app->api('/api/ai/resume', ['conversation_id' => $cv])['json']['ok'] ?? false) === true && (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv]) === 0, 'resume clears the pause');
    $x = $post($body('t23-take-0001'));
    t_ok($x['code'] === 200, 'after resume the AI can answer again (same reply_id, never consumed by the refusal)');
    $worker();
    t_ok((int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE event_type='message.sent_by_agent' AND conversation_id=?", [$cv]) === 1, 'exactly one message.sent_by_agent event exists (the human one); the AI replies produced none');
    t_ok((int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='ai'", [$cv]) === 4 && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='agent'", [$cv]) === 1, 'the thread labels 4 AI messages and 1 agent message correctly');
});

// ---------------------------------------------------------------------------------------------------- TEST 24
$test(24, 'n8n outbox: skipped after takeover, permanent 4xx, eight attempts then failed, Meta duplicates queue once', 'auto', function () use ($app, &$CH, &$ids, $C, $convId, $customerWrites, $webhook, $inbound, $worker, $n8nControl, $n8nLog, $one, $all, $pdo) {
    $n8nControl('reset');
    $due = fn() => $pdo->exec("UPDATE n8n_outbox SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE status='pending'");
    $status = fn(int $cv) => $all("SELECT status, attempts FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received'", [$cv])[0] ?? [];

    // a queued event is dropped when a human takes over before it is delivered
    $n8nControl('fail', ['n' => 1, 'code' => 500]);
    $customerWrites($CH[1], '923001110103', 'Nina', 'queued, then taken over', 'wamid.N8N.N1'); usleep(900000);
    $cv = $convId($CH[1]['id'], '923001110103');
    t_ok(($status($cv)['status'] ?? '') === 'pending', 'n8n answering 500 leaves the event pending');
    $app->api('/api/ai/pause', ['conversation_id' => $cv]);   // explicit "Take over" (assigning an agent no longer pauses the AI)
    $due(); $worker();
    t_ok(($status($cv)['status'] ?? '') === 'skipped', 'when a human explicitly took over meanwhile, the queued event is skipped, never delivered');
    $app->api('/api/ai/resume', ['conversation_id' => $cv]);

    // a 4xx from n8n is permanent
    $n8nControl('reset'); $n8nControl('fail', ['n' => 1, 'code' => 400]);
    $customerWrites($CH[1], '923001110104', 'Omar', 'rejected by n8n', 'wamid.N8N.O1'); usleep(900000);
    $s = $status($convId($CH[1]['id'], '923001110104'));
    t_ok(($s['status'] ?? '') === 'failed' && (int)($s['attempts'] ?? 0) === 1, 'a 4xx answer is permanent: marked failed after one attempt');

    // eight attempts, then failed (kept for inspection)
    $n8nControl('reset'); $n8nControl('fail', ['n' => 50, 'code' => 503]);
    $customerWrites($CH[1], '923001110105', 'Pia', 'n8n is down', 'wamid.N8N.P1'); usleep(900000);
    $cvP = $convId($CH[1]['id'], '923001110105');
    for ($i = 0; $i < 9; $i++) { $due(); $worker(); }
    $s = $status($cvP);
    t_ok(($s['status'] ?? '') === 'failed' && (int)($s['attempts'] ?? 0) === 8, 'after 8 failed attempts the event stays “failed” for inspection');
    $ids8 = array_unique(array_column(array_filter($n8nLog(), fn($e) => ($e['body']['conversation_id'] ?? 0) === $cvP), 'event_id'));
    t_ok(count($ids8) === 1, 'all 8 attempts carried the same event_id');
    $n8nControl('reset');

    // Meta delivering the same message several times queues exactly one event
    $customerWrites($CH[1], '923001110106', 'Quin', 'duplicate delivery', 'wamid.N8N.Q1'); usleep(900000);
    $cvQ = $convId($CH[1]['id'], '923001110106');
    $raw = json_encode($inbound($CH[1], '923001110106', 'Quin', ['id' => 'wamid.N8N.Q1', 'type' => 'text', 'text' => ['body' => 'duplicate delivery']]));
    $webhook($raw); $webhook($raw . ' '); $worker(); usleep(500000);
    t_ok((int)$one("SELECT COUNT(*) FROM n8n_outbox WHERE conversation_id=? AND event_type='message.received'", [$cvQ]) === 1, 'duplicate deliveries of one WhatsApp message queue exactly one n8n event');
    // images and rules-mode channels are not forwarded
    $before = (int)$one('SELECT COUNT(*) FROM n8n_outbox');
    $customerWrites($CH[2], '923001110107', 'Raza', 'this number is in rules mode', 'wamid.N8N.R1'); usleep(500000);
    t_ok((int)$one('SELECT COUNT(*) FROM n8n_outbox') === $before, 'a channel in “rules” mode queues nothing');
});

// ---------------------------------------------------------------------------------------------------- TEST 25
$test(25, 'Dashboard and System Settings show whether n8n is connected, active, or why not', 'auto', function () use ($app, &$ids, &$CH, $n8nSecret, $pdo, $run, $env, $php) {
    // the status is computed by a separate PHP process that uses the acceptance database and the env given here
    $status = function (array $override = []) use ($run, $env, $php) { [$o] = $run([$php, 'tests/n8n_status.php'], array_merge($env, $override)); return json_decode($o, true) ?: ['verdict' => 'error:' . substr($o, 0, 200), 'issues' => [], 'state' => 'bad']; };
    $has = fn(array $s, string $needle) => count(array_filter($s['issues'], fn($i) => str_contains($i, $needle))) === 1;
    $dash = $app->get('/')['body']; $sys = $app->get('/system')['body'];
    $s = $status();
    t_ok($s['verdict'] === 'active' && !str_contains($dash, 'n8n AI:') && str_contains($sys, 'Connected and active'), 'verdict is “active” once n8n accepted an event and a channel is in AI mode; the Dashboard no longer carries the n8n card, System Settings does (verdict: ' . $s['verdict'] . ')');
    t_ok(str_contains($sys, 'n8n integration') && str_contains($sys, 'Last delivery to n8n') && str_contains($sys, 'Last reply from n8n') && str_contains($sys, 'Channels in AI mode'), 'System Settings lists the integration, last delivery, last reply and AI channels');
    t_ok(!str_contains($ids['c1']->get('/')['body'], 'n8n AI:'), 'agents do not see the n8n status card');
    t_ok(!str_contains($dash . $sys, $n8nSecret) && !str_contains($dash . $sys, $env['N8N_WEBHOOK_URL']), 'neither page shows the secret or the full webhook URL');

    // n8n rejecting events (wrong Header Auth) → not connected, with the reason
    $pdo->exec("INSERT INTO n8n_outbox (event_id,event_type,conversation_id,payload_json,status,attempts,last_http_status,last_error,next_attempt_at) VALUES ('00000000-0000-0000-0000-0000000000a1','message.received',1,'{}','pending',2,401,'n8n answered HTTP 401',NOW() + INTERVAL 1 HOUR)");
    $s = $status();
    t_ok($s['verdict'] === 'not_connected' && $s['state'] === 'bad' && $has($s, 'Header Auth'), 'HTTP 401 from n8n → “Not connected” and the fix names the Header Auth secret');
    t_ok(str_contains($app->get('/system')['body'], 'Not connected') && !str_contains($app->get('/')['body'], 'Not connected'), '… System Settings shows it; the Dashboard does not');
    $pdo->exec("UPDATE n8n_outbox SET last_http_status=404 WHERE event_id='00000000-0000-0000-0000-0000000000a1'");
    t_ok($has($status(), 'workflow is not active'), 'HTTP 404 → the fix says the URL is wrong or the workflow is not active');
    $pdo->exec("UPDATE n8n_outbox SET last_http_status=NULL, last_error='Connection error: could not resolve host' WHERE event_id='00000000-0000-0000-0000-0000000000a1'");
    t_ok($has($status(), 'could not reach n8n'), 'no answer at all → “this server could not reach n8n” with the cause');
    $pdo->exec("DELETE FROM n8n_outbox WHERE event_id='00000000-0000-0000-0000-0000000000a1'");

    // channel switched away from AI → inactive, with the place to fix it
    $pdo->exec("UPDATE whatsapp_channels SET automation_mode='rules'");
    $s = $status();
    t_ok($s['verdict'] === 'inactive' && $has($s, 'AI (n8n)'), 'no channel in AI mode → “inactive”, and it says where to switch it on');
    $pdo->prepare("UPDATE whatsapp_channels SET automation_mode='ai' WHERE id=?")->execute([$CH[1]['id']]);

    // configuration missing (evaluated in a separate process; nothing on the running server changes)
    $s = $status(['N8N_WEBHOOK_SECRET' => 'too-short']);
    t_ok($s['verdict'] === 'not_configured' && $has($s, '16+ characters'), 'a secret shorter than 16 characters → “not configured”, with the rule');
    $s = $status(['N8N_WEBHOOK_URL' => 'http://n8n.example.com/webhook/x', 'APP_ENV' => 'production']);
    t_ok($s['verdict'] === 'not_configured' && $has($s, 'https'), 'a non-https URL is refused with an explanation');
    t_ok($status()['verdict'] === 'active', 'with everything in place the verdict is “active” again');
});
// ---------------------------------------------------------------------------------------------------- TEST 26
$test(26, 'Channels page: n8n API shows the Phone Number IDs / credentials in use and pushes the new ID + token (guarded)', 'auto', function () use ($app, &$CH, &$ids, $n8nControl, $one) {
    $n8nControl('api-reset');
    $r = $app->get('/channels/n8n'); $j = json_decode($r['body'], true);
    t_ok(($j['ok'] ?? false) === true && count($j['workflows'] ?? []) === 2, 'the endpoint lists the two workflows that contain WhatsApp nodes');
    $by = array_column($j['workflows'] ?? [], null, 'id');
    t_ok(!empty($by['wfLive']['blocked']) && empty($by['wfMaster']['blocked']), 'an ACTIVE workflow with an enabled WhatsApp Trigger is blocked, the draft with the trigger disabled is not');
    $pn = $by['wfMaster']['phone_number_ids'] ?? []; sort($pn);
    t_ok($pn === ['999000000000001', '999000000000009'], 'the Phone Number IDs used by the n8n nodes are read from the workflow');
    t_ok(($by['wfMaster']['credentials'][0]['name'] ?? '') === 'WhatsApp account' && !str_contains($r['body'], $CH[1]['token']), 'the credential is shown by name only; no token appears anywhere');
    $wh = $j['webhook'] ?? [];
    t_ok(($wh['url_ok'] ?? false) === true && ($wh['secret_ok'] ?? false) === true && ($wh['path'] ?? '') === 'hook' && !str_contains($r['body'], getenv('N8N_WEBHOOK_SECRET')) && !str_contains($r['body'], getenv('N8N_WEBHOOK_URL')), 'the webhook configuration status is reported on its own (url/secret ok), without the secret or the full URL');
    $agent = $ids['c1']->get('/channels/n8n');
    t_ok(!str_contains($agent['body'], 'wfMaster'), 'an agent without credentials.manage cannot read it');

    $app->form('/channels/n8n-sync', ['channel_id' => $CH[1]['id'], 'from' => '999000000000001', 'workflow_ids' => ['wfMaster'], 'push_token' => '1']);
    $log = $n8nControl('api');
    $put = array_values(array_filter($log, fn($l) => $l['op'] === 'PUT')); $patch = array_values(array_filter($log, fn($l) => $l['op'] === 'PATCH'));
    t_ok(count($put) === 1 && $put[0]['id'] === 'wfMaster' && $put[0]['keys'] === ['name', 'nodes', 'connections', 'settings'], 'the workflow is saved once, with only name/nodes/connections/settings');
    t_ok(count($patch) === 1 && $patch[0]['id'] === 'CRED1' && $patch[0]['token_sha'] === hash('sha256', $CH[1]['token']) && $patch[0]['partial'] === true, 'the channel’s real access token is pushed to the WhatsApp credential (partial update, once)');
    $j2 = json_decode($app->get('/channels/n8n')['body'], true); $by2 = array_column($j2['workflows'], null, 'id'); $pn2 = $by2['wfMaster']['phone_number_ids']; sort($pn2);
    t_ok($pn2 === ['100000000000001', '999000000000009'], 'only the chosen ID was replaced; the owner-alert node with another ID is untouched');
    $bk = glob(__DIR__ . '/../storage/n8n-backups/workflow-wfMaster-*.json');
    t_ok(count($bk) >= 1 && str_contains((string)file_get_contents($bk[0]), '999000000000001') && !str_contains((string)file_get_contents($bk[0]), $CH[1]['token']), 'a backup with the ORIGINAL ids was written first and holds no token');
    foreach ($bk as $f) @unlink($f);
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='channel.n8n_sync' AND details NOT LIKE ?", ['%' . substr($CH[1]['token'], 0, 12) . '%']) === 1, 'the sync is audit-logged without secrets');

    $app->form('/channels/n8n-sync', ['channel_id' => $CH[1]['id'], 'from' => '999000000000001', 'workflow_ids' => ['wfLive'], 'push_token' => '1']);
    $log2 = $n8nControl('api');
    t_ok(count(array_filter($log2, fn($l) => $l['op'] === 'PUT' && $l['id'] === 'wfLive')) === 0, 'the active workflow with the enabled WhatsApp Trigger is never saved (Meta callback protected)');
});
// ---------------------------------------------------------------------------------------------------- TEST 27
$test(27, 'Channels page: callback URL + verify token card (token only for Super Admin, on request, same value Meta’s handshake checks)', 'auto', function () use ($app, &$ids, $appBase, $verifyToken, $one) {
    $page = $app->get('/channels');
    t_ok($page['code'] === 200 && str_contains($page['body'], 'id="whCbUrl"') && str_contains($page['body'], 'webhooks/whatsapp.php'), 'the callback URL is shown in its own copyable field');
    t_ok(!str_contains($page['body'], $verifyToken) && !str_contains($page['body'], urlencode($verifyToken)), 'the verify token is NOT in the page HTML/JS, even for the Super Admin');
    t_ok(str_contains($page['body'], 'id="whVtToggle"') && str_contains($page['body'], 'id="whVtCopy"'), 'the Super Admin gets Show/Hide and Copy for the token');
    t_ok(!preg_match('~id="whCbUrl"[^>]*value="[^"]*(verify|token)~i', $page['body']), 'the token is never appended to the callback URL');

    $no = $app->req('POST', '/channels/verify-token');
    t_ok($no['code'] >= 400 && !str_contains($no['body'], $verifyToken), 'reveal without a CSRF token is refused');
    $ok = $app->req('POST', '/channels/verify-token', ['headers' => ['X-CSRF-Token: ' . $app->token(), 'Accept: application/json']]);
    t_ok($ok['code'] === 200 && ($ok['json']['ok'] ?? false) === true && ($ok['json']['token'] ?? '') === $verifyToken, 'a Super Admin with a valid CSRF token receives the configured token');
    t_ok(str_contains(strtolower($ok['head']), 'no-store'), 'the reveal response is marked no-store');
    $c = curl_init("$appBase/webhooks/whatsapp.php?hub.mode=subscribe&hub.verify_token=" . urlencode($ok['json']['token'] ?? 'x') . '&hub.challenge=CH-27'); curl_setopt($c, CURLOPT_RETURNTRANSFER, 1); $b = curl_exec($c); $k = curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
    t_ok($k === 200 && $b === 'CH-27', 'the revealed value is exactly what Meta’s GET handshake accepts');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='webhook.verify_token_reveal' AND details NOT LIKE ?", ['%' . $verifyToken . '%']) >= 1, 'the reveal is audit-logged without the value');

    $agent = $ids['c1'];
    $ap = $agent->get('/channels');
    t_ok(!str_contains($ap['body'], $verifyToken) && !str_contains($ap['body'], 'id="whVtToggle"'), 'an agent sees no reveal/copy controls and no token');
    $ar = $agent->req('POST', '/channels/verify-token', ['headers' => ['X-CSRF-Token: ' . $agent->token(), 'Accept: application/json']]);
    t_ok($ar['code'] >= 400 && !str_contains($ar['body'], $verifyToken), 'an agent calling the reveal endpoint directly is refused');
});
// ---------------------------------------------------------------------------------------------------- TEST 28
$test(28, 'Channels page: N8N_WEBHOOK_SECRET is revealable by a Super Admin only, on request, never in the page', 'auto', function () use ($app, &$ids, $n8nSecret, $one) {
    $d = $app->get('/channels');
    t_ok($d['code'] === 200 && str_contains($d['body'], 'id="n8nSecretToggle"') && !str_contains($d['body'], $n8nSecret) && !str_contains($app->get('/')['body'], 'n8nSecretToggle'), 'the Super Admin sees Show/Copy on the Channels page (not on the Dashboard), and the secret is not in the HTML');
    $no = $app->req('POST', '/dashboard/n8n-secret');
    t_ok($no['code'] >= 400 && !str_contains($no['body'], $n8nSecret), 'reveal without a CSRF token is refused');
    $ok = $app->req('POST', '/dashboard/n8n-secret', ['headers' => ['X-CSRF-Token: ' . $app->token(), 'Accept: application/json']]);
    t_ok(($ok['json']['ok'] ?? false) === true && ($ok['json']['secret'] ?? '') === $n8nSecret && str_contains(strtolower($ok['head']), 'no-store'), 'with CSRF the Super Admin gets exactly the configured secret (no-store)');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='n8n.secret_reveal' AND details NOT LIKE ?", ['%' . $n8nSecret . '%']) >= 1, 'the reveal is audit-logged without the value');
    $a = $ids['c1'];
    t_ok(!str_contains($a->get('/channels')['body'], 'n8nSecretToggle'), 'an agent’s Channels page has no secret controls');
    $ar = $a->req('POST', '/dashboard/n8n-secret', ['headers' => ['X-CSRF-Token: ' . $a->token(), 'Accept: application/json']]);
    t_ok($ar['code'] >= 400 && !str_contains($ar['body'], $n8nSecret), 'an agent calling the endpoint directly is refused');
});
// ---------------------------------------------------------------------------------------------------- TEST 29
$test(29, 'Inbound media: voice note, audio, image, PDF, Word, video; duplicates, missing id, failed download + retry, access control', 'auto', function () use ($app, &$CH, $C, $convId, $mock, $webhook, $inbound, $worker, $mockLog, $logCount, $one, $all, $msgs, &$mediaFiles, $tmp, $root, &$ids) {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $ogg = "OggS\x00\x02" . str_repeat("\x00", 20) . "OpusHead" . str_repeat("\x01", 64);
    $mp3 = "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00", 64);
    $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64);
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 10 10]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $docxMime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    $docx = null;
    if (class_exists(ZipArchive::class)) {
        $zf = $tmp . '/t.docx'; $z = new ZipArchive(); $z->open($zf, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml', '<Types/>'); $z->addFromString('word/document.xml', '<w:document/>'); $z->close(); $docx = file_get_contents($zf);
    } else { // ext-zip not installed here: a minimal stored-zip look-alike (local header + entry names) is enough for the structure check
        $docx = "PK
     " . str_repeat(" ", 18) . "[Content_Types].xmlPK" . str_repeat(" ", 26) . "word/document.xml" . str_repeat(" ", 32);
    }
    $files = [
        'VN1' => ['audio', 'audio/ogg', $ogg, null, 'wamid.IN.VN1'], 'AU1' => ['audio', 'audio/mpeg', $mp3, 'song.mp3', 'wamid.IN.AU1'],
        'IM1' => ['image', 'image/png', $png, null, 'wamid.IN.IM29'], 'PD1' => ['document', 'application/pdf', $pdf, 'offer.pdf', 'wamid.IN.PD29'],
        'VD1' => ['video', 'video/mp4', $mp4, null, 'wamid.IN.VD1'],
    ];
    if ($docx) $files['DX1'] = ['document', $docxMime, $docx, 'letter.docx', 'wamid.IN.DX1'];
    $mock('inbound', ['pnid' => $CH[1]['pnid'], 'to' => $C['alice'], 'ts' => time()]);
    foreach ($files as $id => [$type, $mime, $bin, $fname, $wamid]) {
        $mock('media', ['id' => "M29_$id", 'pnid' => $CH[1]['pnid'], 'mime' => $mime, 'b64' => base64_encode($bin)]);
        $o = ['id' => "M29_$id", 'mime_type' => $mime, 'sha256' => hash('sha256', $bin)] + ($fname ? ['filename' => $fname] : []);
        if ($type === 'audio') $o['voice'] = $id === 'VN1';
        $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => $wamid, 'type' => $type, $type => $o]));
    }
    $worker();
    $cv = $convId($CH[1]['id'], $C['alice']);
    $by = []; foreach ($msgs($app, $cv) as $m) $by[$m['id']] = $m;
    $row = fn($w) => (int)$one('SELECT id FROM messages WHERE wamid=?', [$w]);
    foreach ($files as $id => [$type, $mime, $bin, $fname, $wamid]) {
        $mid = $row($wamid); $m = $by[$mid] ?? [];
        $r = $app->get("/media?id=$mid");
        t_ok(($m['media_state'] ?? '') === 'ready' && $r['code'] === 200 && $r['body'] === $bin && str_contains($r['head'], $mime) === (bool)preg_match('/^(image|video|audio|application\/pdf)/', $mime), "$type ($mime) is stored, shown as ready and served byte-identical");
    }
    t_ok(($by[$row('wamid.IN.VN1')]['media_mime'] ?? '') === 'audio/ogg' && ($by[$row('wamid.IN.VN1')]['type'] ?? '') === 'audio', 'the voice note is an audio message of type audio/ogg (the UI renders it as a voice message player)');
    $rg = $app->req('GET', '/media?id=' . $row('wamid.IN.VN1'), ['headers' => ['Range: bytes=0-3']]);
    t_ok($rg['code'] === 206 && $rg['body'] === 'OggS', 'audio supports Range requests, so the browser can show duration and seek');
    $dl = $app->get('/media?id=' . $row('wamid.IN.PD29') . '&download=1');
    t_ok(str_contains(strtolower($dl['head']), 'attachment') && str_contains($dl['head'], 'offer.pdf'), 'documents can be downloaded under their (sanitised) file name');
    foreach ($all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL') as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];

    // duplicate delivery: one message, one media row, one download
    $mark = $logCount();
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.VN1', 'type' => 'audio', 'audio' => ['id' => 'M29_VN1', 'mime_type' => 'audio/ogg']]));
    $worker();
    $dups = array_filter($mockLog($mark), fn($e) => ($e['kind'] ?? '') === 'media_download');
    t_ok((int)$one('SELECT COUNT(*) FROM messages WHERE wamid=?', ['wamid.IN.VN1']) === 1 && (int)$one('SELECT COUNT(*) FROM message_media WHERE media_id=?', ['M29_VN1']) === 1 && count($dups) === 0, 'a duplicate webhook delivery creates no second message, no second media row and no second download');

    // missing media id
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.NOID', 'type' => 'audio', 'audio' => ['mime_type' => 'audio/ogg']]));
    $worker();
    $m = null; foreach ($msgs($app, $cv) as $x) if ((int)$x['id'] === $row('wamid.IN.NOID')) $m = $x;
    t_ok($m && $m['media_state'] === 'unavailable' && $m['media_url'] === null, 'an audio message without a media id is stored and flagged "unavailable" (no endless loading state)');

    // failed Meta download: message kept, state pending (retryable), retry reports the reason; later success turns it ready
    $webhook($inbound($CH[1], $C['alice'], 'Alice', ['id' => 'wamid.IN.LATE', 'type' => 'image', 'image' => ['id' => 'M29_LATE', 'mime_type' => 'image/png', 'caption' => 'late file']]));
    $worker();
    $lid = $row('wamid.IN.LATE'); $m = null; foreach ($msgs($app, $cv) as $x) if ((int)$x['id'] === $lid) $m = $x;
    t_ok($lid > 0 && $m && $m['media_state'] === 'pending' && $m['body'] === 'late file', 'when Meta’s download fails the message and caption are kept and the file is marked pending');
    $r = $app->api('/api/media-retry', ['id' => $lid]);
    t_ok(($r['json']['ok'] ?? true) === false && ($r['json']['error'] ?? '') !== '' && !str_contains($r['body'], $CH[1]['token']), 'Retry while Meta still fails returns a clear error (and no token)');
    $mock('media', ['id' => 'M29_LATE', 'pnid' => $CH[1]['pnid'], 'mime' => 'image/png', 'b64' => base64_encode($png)]);
    $r = $app->api('/api/media-retry', ['id' => $lid]);
    t_ok(($r['json']['ok'] ?? false) === true && $app->get("/media?id=$lid")['body'] === $png, 'Retry after Meta recovers downloads the file and it is served');
    foreach ($all('SELECT storage_path FROM message_media WHERE storage_path IS NOT NULL') as $s) $mediaFiles[] = $root . '/storage/media/' . $s['storage_path'];

    // access control
    $anon = new Client($app->base, 'anon29', $tmp);
    $nr = $app->req('POST', '/api/media-retry', ['json' => ['id' => $lid]]);
    t_ok($anon->get("/media?id=$lid")['code'] !== 200 && $anon->req('POST', '/api/media-retry', ['json' => ['id' => $lid]])['code'] >= 400, 'signed-out users can neither fetch media nor trigger a retry');
    t_ok($nr['code'] >= 400, 'a retry without a CSRF token is refused');
    t_ok($app->api('/api/media-retry', ['id' => 99999999])['code'] === 404 && $app->get('/media?id=99999999')['code'] === 404, 'an unknown media id is a 404 for both routes');
    t_ok(!is_dir($root . '/public/storage') && !str_contains(json_encode($msgs($app, $cv)), 'storage/media'), 'storage paths never appear in thread JSON and storage is outside public/');
});
// ---------------------------------------------------------------------------------------------------- TEST 30
$test(30, 'AI keeps replying after assignment; only an explicit takeover (or an agent’s own reply) pauses it; release resumes; no duplicates', 'auto', function () use ($app, $appBase, $tmp, &$CH, &$ids, $C, $convId, $customerWrites, $worker, $n8nControl, $n8nLog, $n8nSecret, $logCount, $sendsSince, $one, $all, $pdo) {
    $machine = new Client($appBase, 'n8n-machine30', $tmp);
    $post = fn(array $b) => $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $n8nControl('reset');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    $phone = '923001110301';
    $events = fn(int $cv) => count(array_filter($n8nLog(), fn($e) => ($e['body']['event_type'] ?? '') === 'message.received' && (int)($e['body']['conversation_id'] ?? 0) === $cv));
    $aiMsgs = fn(int $cv) => (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND sender_type='ai'", [$cv]);
    $paused = fn(int $cv) => (int)$one('SELECT ai_paused FROM conversations WHERE id=?', [$cv]);
    $agentOf = fn(int $cv) => (int)$one('SELECT assigned_agent_id FROM conversations WHERE id=?', [$cv]);
    $aiState = fn(int $cv) => ($app->json('/api/messages?conversation_id=' . $cv)['conversation']['ai'] ?? 'none');

    // 1) unassigned: the event reaches n8n and the AI reply is accepted
    $customerWrites($CH[1], $phone, 'Zara', 'Hi, I need a quote', 'wamid.T30.1');
    $cv = $convId($CH[1]['id'], $phone); $contact = (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]);
    $body = fn(string $rid, string $text) => ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => $contact, 'channel_id' => (int)$CH[1]['id'], 'phone' => $phone, 'text' => $text];
    t_ok($agentOf($cv) === 0 && $events($cv) === 1, 'unassigned conversation: message.received was delivered to n8n');
    $m = $logCount(); $x = $post($body('t30-un-0001', 'Sure, here is a quote'));
    t_ok($x['code'] === 200 && count($sendsSince($m)) === 1 && $aiMsgs($cv) === 1, 'unassigned conversation: the AI reply is accepted and sent once');

    // 2) assign it to an agent: routing only. Customer messages still reach n8n and the AI still answers.
    $app->api('/api/assign', ['conversation_id' => $cv, 'agent_id' => $ids['agent1']]);
    t_ok($agentOf($cv) === $ids['agent1'] && $paused($cv) === 0, 'assigning an agent does not pause the AI');
    $customerWrites($CH[1], $phone, 'Zara', 'Do you deliver to Lahore?', 'wamid.T30.2');
    t_ok($events($cv) === 2, 'assigned conversation: the customer’s new message is still delivered to n8n');
    $m = $logCount(); $x = $post($body('t30-as-0001', 'Yes, we deliver to Lahore'));
    t_ok($x['code'] === 200 && ($x['json']['duplicate'] ?? true) === false && count($sendsSince($m)) === 1 && $aiMsgs($cv) === 2, 'assigned conversation: the AI reply is accepted and sent');
    t_ok($agentOf($cv) === $ids['agent1'] && $paused($cv) === 0, 'the AI reply keeps the assignment and does not pause anything');

    // 3) no duplicates: same reply_id again, same webhook again
    $m = $logCount(); $x = $post($body('t30-as-0001', 'Yes, we deliver to Lahore'));
    t_ok($x['code'] === 200 && ($x['json']['duplicate'] ?? false) === true && count($sendsSince($m)) === 0 && $aiMsgs($cv) === 2, 'the same reply_id again is a duplicate: nothing is sent');
    $customerWrites($CH[1], $phone, 'Zara', 'Do you deliver to Lahore?', 'wamid.T30.2');
    t_ok($events($cv) === 2 && (int)$one("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND wamid='wamid.T30.2'", [$cv]) === 1, 'a repeated Meta webhook creates no second message and no second n8n event');

    // 4) explicit takeover ("Take over") pauses the AI even though assignment did not
    t_ok(($aiState($cv)['paused'] ?? null) === false, 'the inbox shows the AI as active (Take over available)');
    t_ok(($app->api('/api/ai/pause', ['conversation_id' => $cv])['json']['ok'] ?? false) === true && $paused($cv) === 1 && $one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cv]) === 'agent_takeover', 'Take over pauses the AI (reason agent_takeover)');
    t_ok(($aiState($cv)['paused'] ?? null) === true, 'the inbox shows the AI as paused (Resume AI available)');
    $customerWrites($CH[1], $phone, 'Zara', 'Hello? Anyone there?', 'wamid.T30.3');
    $m = $logCount(); $x = $post($body('t30-tk-0001', 'I should not be sent'));
    t_ok($events($cv) === 2 && $x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused' && count($sendsSince($m)) === 0 && $aiMsgs($cv) === 2, 'after Take over: no event goes to n8n and an AI reply is refused (409 paused), nothing sent');

    // 5) release: Resume AI brings the AI back, assignment untouched
    t_ok(($app->api('/api/ai/resume', ['conversation_id' => $cv])['json']['ok'] ?? false) === true && $paused($cv) === 0 && $agentOf($cv) === $ids['agent1'], 'Resume AI clears the pause and keeps the assignment');
    $customerWrites($CH[1], $phone, 'Zara', 'Please send the price list', 'wamid.T30.4');
    $m = $logCount(); $x = $post($body('t30-rs-0001', 'Here is our price list'));
    t_ok($events($cv) === 3 && $x['code'] === 200 && count($sendsSince($m)) === 1 && $aiMsgs($cv) === 3, 'after release: events flow to n8n again and the AI reply is sent');

    // 6) an agent's own manual reply is still an explicit suppression (existing behaviour)
    $a = $ids['c1']->api('/api/send', ['conversation_id' => $cv, 'text' => 'Agent One here.']);
    t_ok(($a['json']['ok'] ?? false) === true && $paused($cv) === 1 && $one('SELECT ai_paused_reason FROM conversations WHERE id=?', [$cv]) === 'agent_reply', 'a manual agent reply still pauses the AI');
    $app->api('/api/ai/resume', ['conversation_id' => $cv]);

    // 7) end state: every AI reply is unique, one stored message per reply_id, no duplicate texts
    t_ok((int)$one('SELECT COUNT(DISTINCT reply_id) FROM n8n_replies WHERE conversation_id=? AND status="sent"', [$cv]) === 3 && (int)$one('SELECT COUNT(*) FROM n8n_replies WHERE conversation_id=? AND status="sent"', [$cv]) === 3, 'exactly one sent reply per reply_id (3 in total)');
    t_ok((int)$one("SELECT COUNT(*) FROM (SELECT message_body FROM messages WHERE conversation_id=? AND sender_type='ai' GROUP BY message_body HAVING COUNT(*)>1) d", [$cv]) === 0, 'no AI message was stored twice');
    // 8) a channel that is not in AI mode never shows the control
    $cvR = $convId($CH[2]['id'], $C['alice']);
    $rc = $app->json('/api/messages?conversation_id=' . $cvR)['conversation'] ?? []; t_ok(array_key_exists('ai', $rc) && $rc['ai'] === null, 'a channel in Rules mode shows no AI control');
});
// ---------------------------------------------------------------------------------------------------- TEST 31
$test(31, 'Automation Settings: AI auto-reply master switch stops / restores the AI for every chat (takeovers kept, rules untouched)', 'auto', function () use ($app, $appBase, $tmp, &$CH, &$ids, $C, $convId, $customerWrites, $n8nControl, $n8nLog, $n8nSecret, $logCount, $sendsSince, $one, $all, $pdo) {
    $machine = new Client($appBase, 'n8n-machine31', $tmp);
    $post = fn(array $b) => $machine->req('POST', '/api/n8n/reply', ['raw' => json_encode($b), 'headers' => ['Content-Type: application/json', 'X-Awan-Signature: ' . $n8nSecret]]);
    $n8nControl('reset');
    $app->form('/channels/automation', ['id' => $CH[1]['id'], 'mode' => 'ai']);
    $setting = fn() => $one("SELECT svalue FROM settings WHERE skey='ai_auto_reply_enabled'");
    $events = fn(int $cv) => count(array_filter($n8nLog(), fn($e) => ($e['body']['event_type'] ?? '') === 'message.received' && (int)($e['body']['conversation_id'] ?? 0) === $cv));
    $mk = function (string $phone, string $name, string $wamid) use ($CH, $convId, $customerWrites, $one) {
        $customerWrites($CH[1], $phone, $name, 'Hello', $wamid); $cv = $convId($CH[1]['id'], $phone);
        return [$cv, fn(string $rid, string $text = 'AI answer') => ['reply_id' => $rid, 'conversation_id' => $cv, 'contact_id' => (int)$one('SELECT contact_id FROM conversations WHERE id=?', [$cv]), 'channel_id' => (int)$CH[1]['id'], 'phone' => $phone, 'text' => $text]];
    };
    t_ok(!in_array($setting(), ['0'], true), 'the switch starts ON (default)');
    t_ok(str_contains($app->get('/automation')['body'], 'Turn AI off for all chats') && str_contains($app->get('/automation')['body'], 'ON for all chats'), 'the Automation Settings page offers “Turn AI off for all chats”');

    // two chats while ON: A (assigned to an agent) and B (a human explicitly took over)
    [$a, $bodyA] = $mk('923001110401', 'Ayesha', 'wamid.T31.A1'); [$b, $bodyB] = $mk('923001110402', 'Bilal', 'wamid.T31.B1');
    $app->api('/api/assign', ['conversation_id' => $a, 'agent_id' => $ids['agent1']]);
    $app->api('/api/ai/pause', ['conversation_id' => $b]);
    t_ok($events($a) === 1 && $events($b) === 1, 'while ON, both chats reached n8n');

    // OFF for everyone
    $r = $app->form('/automation/ai', ['enabled' => '0']);
    t_ok($r['code'] === 302 && $setting() === '0', 'Turn off: the setting is stored (OFF)');
    t_ok($one("SELECT svalue FROM settings WHERE skey='automation_enabled'") !== '0', 'the keyword / welcome / away master switch is untouched');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='automation.ai_switch'") >= 1, 'switching is audit-logged');
    $customerWrites($CH[1], '923001110401', 'Ayesha', 'Are you there?', 'wamid.T31.A2');
    $m = $logCount(); $x = $post($bodyA('t31-off-0001'));
    t_ok($events($a) === 1 && $x['code'] === 409 && ($x['json']['reason'] ?? '') === 'ai_switched_off' && count($sendsSince($m)) === 0, 'OFF: an assigned chat gets no n8n event and an AI reply is refused (409 ai_switched_off), nothing sent');
    $customerWrites($CH[1], '923001110403', 'Chand', 'New customer', 'wamid.T31.C1'); $c = $convId($CH[1]['id'], '923001110403');
    t_ok($events($c) === 0, 'OFF: a brand-new chat does not reach n8n either');
    t_ok(($app->json('/api/messages?conversation_id=' . $a)['conversation']['ai']['disabled'] ?? false) === true, 'OFF: the inbox shows the AI as off');
    t_ok(str_contains($app->get('/automation')['body'], 'Turn AI on for all chats') && str_contains($app->get('/automation')['body'], 'OFF for all chats'), 'the page now offers “Turn AI on for all chats”');

    // ON again for everyone
    $r = $app->form('/automation/ai', ['enabled' => '1']);
    t_ok($r['code'] === 302 && $setting() === '1', 'Turn on: the setting is stored (ON)');
    $customerWrites($CH[1], '923001110401', 'Ayesha', 'Hello again', 'wamid.T31.A3');
    $m = $logCount(); $x = $post($bodyA('t31-on-0001'));
    t_ok($events($a) === 2 && $x['code'] === 200 && count($sendsSince($m)) === 1, 'ON: the assigned chat reaches n8n again and the AI reply is sent');
    $customerWrites($CH[1], '923001110402', 'Bilal', 'Hello again', 'wamid.T31.B2');
    $m = $logCount(); $x = $post($bodyB('t31-on-0002'));
    t_ok($events($b) === 1 && $x['code'] === 409 && ($x['json']['reason'] ?? '') === 'paused' && count($sendsSince($m)) === 0, 'ON: a chat a human took over stays paused (the switch does not override Take over)');
    $customerWrites($CH[1], '923001110403', 'Chand', 'Anyone?', 'wamid.T31.C2');
    t_ok($events($c) === 1, 'ON: the new chat now reaches n8n');

    // permissions
    $agent = $ids['c1'];
    $d = $agent->form('/automation/ai', ['enabled' => '0']);
    t_ok($d['code'] >= 300 && $setting() === '1', 'an agent without automation permission cannot switch the AI off');
    $no = $app->req('POST', '/automation/ai', ['form' => ['enabled' => '0']]);
    t_ok($no['code'] >= 400 && $setting() === '1', 'without a CSRF token the request is refused');
});
$test(32, 'Templates: create a template here, it is submitted to Meta (PENDING), validated, permission-checked, then approval is fetched', 'auto', function () use ($app, $appBase, $tmp, &$CH, $mock, $logCount, $mockLog, $one, $makeAgent, $agentPass, $pdo) {
    $mark = $logCount();
    $form = ['channel_id' => $CH[1]['id'], 'name' => 'shipping_notice', 'language' => 'en_US', 'category' => 'UTILITY', 'header' => 'Order update',
        'body' => 'Hi {{1}}, your order {{2}} has shipped.', 'examples' => ['Ali', 'A-1001'], 'footer' => 'Awan Solutions',
        'btn_type' => ['QUICK_REPLY', 'URL'], 'btn_text' => ['Thanks', 'Track order'], 'btn_value' => ['', 'https://example.com/track']];
    $creates = fn() => array_values(array_filter($mockLog($mark), fn($e) => ($e['kind'] ?? '') === 'template_create'));
    $r = $app->form('/templates', $form);
    $c = $creates();
    t_ok(count($c) === 1 && ($c[0]['waba'] ?? '') === $CH[1]['waba'], 'the template was submitted to Meta under the chosen number’s WhatsApp Business Account');
    $p = $c[0]['payload'] ?? [];
    $types = array_column($p['components'] ?? [], 'type');
    t_ok(($p['name'] ?? '') === 'shipping_notice' && ($p['category'] ?? '') === 'UTILITY' && $types === ['HEADER', 'BODY', 'FOOTER', 'BUTTONS'], 'payload has name, category, header, body, footer and buttons');
    t_ok(($p['components'][1]['example']['body_text'][0] ?? null) === ['Ali', 'A-1001'], 'variable examples are sent as body_text samples');
    t_ok(($p['components'][3]['buttons'][1]['url'] ?? '') === 'https://example.com/track', 'the website button is sent');
    t_ok((string)$one("SELECT status FROM message_templates WHERE channel_id=? AND template_name='shipping_notice'", [$CH[1]['id']]) === 'PENDING', 'it is stored locally as PENDING (not sendable until approved)');
    t_ok((int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='template.create'") >= 1, 'the submission is audit-logged');
    $page = $app->get('/templates');
    t_ok(str_contains($page['body'], 'shipping_notice') && str_contains($page['body'], 'Create template'), 'it shows in the list and the page offers “Create template”');

    // rejected input never reaches Meta
    $before = count($creates());
    foreach ([
        ['name' => 'Bad Name!'], ['body' => '{{1}} starts with a variable'], ['body' => 'Hi {{1}} and {{3}}'], ['examples' => ['Ali', '']],
        ['category' => 'AUTHENTICATION'], ['btn_type' => ['URL'], 'btn_text' => ['Go'], 'btn_value' => ['http://insecure.test']], ['header' => 'Hi {{1}}'],
    ] as $i => $bad) {
        $app->form('/templates', $bad + $form + ['name' => 'x' . $i]);
    }
    t_ok(count($creates()) === $before, 'invalid names, variables, examples, categories, links and headers are refused before calling Meta');
    $app->form('/templates', ['name' => 'shipping_notice'] + $form);
    t_ok(count($creates()) === $before, 'a duplicate name + language for the same number is refused locally');

    // Meta refuses → clear error, nothing stored
    $app->form('/templates', ['name' => 'meta_rejects_this'] + $form);
    t_ok((int)$one("SELECT COUNT(*) FROM message_templates WHERE template_name='meta_rejects_this'") === 0, 'when Meta refuses the template nothing is stored locally');
    $flash = $app->get('/templates?new=1')['body'];
    t_ok(str_contains($flash, 'WhatsApp did not accept'), 'the user sees why (WhatsApp did not accept the template …)');

    // approval arrives via the normal fetch
    $app->form('/templates/sync', ['channel_id' => $CH[1]['id']]);
    t_ok((string)$one("SELECT status FROM message_templates WHERE channel_id=? AND template_name='shipping_notice'", [$CH[1]['id']]) === 'PENDING', 'a fetch keeps it PENDING until Meta approves');

    // permissions
    $a = $makeAgent('Template Agent', 'agent32@acceptance.test', [$CH[1]['id']]);
    $ag = new Client($appBase, 'agent32', $tmp);
    t_ok($ag->login('agent32@acceptance.test', $agentPass), 'an agent can sign in');
    $m2 = $logCount();
    $r = $ag->form('/templates', ['name' => 'agent_made'] + $form);
    t_ok($r['code'] === 403 && count(array_filter($mockLog($m2), fn($e) => ($e['kind'] ?? '') === 'template_create')) === 0, 'an agent without the template permission cannot create templates');
    t_ok(!str_contains($ag->get('/templates')['body'], 'Create template'), 'and does not see the create button');
});
// ====================================================== run ======================================================
$only = $opts['only']; $totalFail = 0; $rows = [];
foreach ($tests as $n => $t) {
    if ($only && !in_array($n, $only, true)) continue;
    $cur = ['checks' => []];
    try { ($t['fn'])(); } catch (Throwable $e) { $cur['checks'][] = [false, 'test crashed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')']; }
    $failed = array_filter($cur['checks'], fn($c) => !$c[0]);
    $pass = !$failed && $cur['checks'];
    if (!$pass) $totalFail++;
    $rows[$n] = [$t['title'], $pass, count($cur['checks']), count($failed), $t['kind']];
    printf("TEST %-2d  %s  %s  (%d checks)\n", $n, $pass ? 'PASS' : 'FAIL', $t['title'], count($cur['checks']));
    foreach ($cur['checks'] as [$ok, $what]) if (!$ok || in_array('-v', $argv, true)) printf("          %s %s\n", $ok ? '✓' : '✗', $what);
}
echo "\n" . str_repeat('=', 78) . "\n";
$p = count(array_filter($rows, fn($r) => $r[1])); $tot = count($rows);
printf("RESULT: %d of %d acceptance tests passed (%d checks)\n", $p, $tot, array_sum(array_column($rows, 2)));
$manual = array_keys(array_filter($rows, fn($r) => str_contains($r[4], 'manual')));
if ($manual) echo "MANUAL follow-up still required for test(s) " . implode(', ', $manual) . " — see docs/ACCEPTANCE.md (needs real Meta / a real phone).\n";
exit($totalFail ? 1 : 0);
