<?php
namespace App\Services;

/**
 * Reusable client for the EduPortal REST API v1 (spec: eduportal.pk/api/v1/openapi.json).
 *
 * Contract it follows (taken from the OpenAPI document, not assumed):
 *  - Auth: `Authorization: Bearer ep_live_<prefix>_<secret>`; never in the URL (EduPortal rejects that with CREDENTIALS_IN_QUERY).
 *  - Success: {success:true, message, data, meta}; list responses carry meta.page / per_page / total / total_pages.
 *  - Error: {success:false, message, error_code, errors?, request_id}; 429 adds Retry-After; every response carries X-RateLimit-Limit/Remaining/Reset.
 *  - POST bodies are JSON; `Idempotency-Key` (8–64 chars of A-Za-z0-9_.:-) makes a POST safe to repeat.
 *
 * Behaviour:
 *  - Timeouts: separate connect and total timeouts.
 *  - Retries (exponential back-off, jittered, default 3 attempts): connection failures, timeouts and 5xx for GET (and for POST only when an
 *    Idempotency-Key is sent, so nothing is created twice); 429 for any method (the request was refused, not processed), after Retry-After
 *    when that is short enough, otherwise an EduPortalException with ->retryAfter so the caller can come back later.
 *  - Rate limit: when the previous answer said 0 requests remain, the next call waits for the window to reset if that is short enough.
 *  - Pagination: each() walks every page lazily (Generator), honouring meta.total_pages and a page cap.
 *  - Credentials: held only in a private property, only ever put in the Authorization header, and scrubbed from every message / log line.
 */
class EduPortalClient
{
    public const STATUSES = ['new', 'contacted', 'qualified', 'closed', 'spam'];
    private const LEAD_SORTS = ['created_at', 'updated_at', 'institute_name', 'status'];

    private string $baseUrl;
    private string $apiKey;
    /** @var array{limit:?int,remaining:?int,reset:?int} last rate-limit headers seen */
    private array $rate = ['limit' => null, 'remaining' => null, 'reset' => null];
    /** @var callable */ private $sleeper;
    /** @var ?callable */ private $logger;

    /**
     * @param array{connect_timeout?:int,timeout?:int,max_attempts?:int,max_wait?:int,per_page?:int,allow_http?:bool,sleeper?:callable,logger?:callable} $o
     *   logger(method, path, ?status, ms, ?error) is called once per HTTP exchange (path without query string).
     */
    public function __construct(string $baseUrl, #[\SensitiveParameter] string $apiKey, private array $o = [])
    {
        $this->o += ['connect_timeout' => 8, 'timeout' => 20, 'max_attempts' => 3, 'max_wait' => 15, 'per_page' => 100, 'allow_http' => false];
        $this->baseUrl = self::validateBaseUrl($baseUrl, (bool)$this->o['allow_http']);
        if ($apiKey === '' || preg_match('/[\r\n\0]/', $apiKey)) throw new \InvalidArgumentException('The API key is missing or invalid.');
        $this->apiKey = $apiKey;
        $this->sleeper = $o['sleeper'] ?? static fn(float $s) => usleep((int)($s * 1_000_000));
        $this->logger = $o['logger'] ?? null;
    }

    /** Never print the key, even in var_dump()/stack traces. */
    public function __debugInfo(): array { return ['baseUrl' => $this->baseUrl, 'apiKey' => '[hidden]']; }

    // ---- validation ------------------------------------------------------------------------------------------------------
    /** @throws \InvalidArgumentException with a user-facing message */
    public static function validateBaseUrl(string $url, bool $allowHttp = false): string
    {
        $url = rtrim(trim($url), '/');
        $p = parse_url($url);
        if ($url === '' || !$p || empty($p['host']) || !isset($p['scheme'])) throw new \InvalidArgumentException('Enter the API Base URL, e.g. https://eduportal.pk/api/v1');
        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) throw new \InvalidArgumentException('The Base URL must not contain a username, password, query string or fragment.');
        if (!in_array(strtolower($p['scheme']), $allowHttp ? ['http', 'https'] : ['https'], true)) throw new \InvalidArgumentException('The Base URL must start with https://');
        if (strlen($url) > 255) throw new \InvalidArgumentException('The Base URL is too long.');
        if (!$allowHttp) {   // SSRF guard: never talk to private / loopback / reserved addresses
            $host = $p['host'];
            $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
            if (!$ips) throw new \InvalidArgumentException('The host “' . $host . '” could not be resolved.');
            foreach ($ips as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new \InvalidArgumentException('The Base URL points to a private or reserved address, which is not allowed.');
            }
        }
        return $url;
    }

    public static function validKeyFormat(string $key): bool
    {
        return (bool)preg_match('/^ep_[a-z]+_[A-Za-z0-9]{6,16}_[A-Za-z0-9]{32,128}\z/', $key);
    }

    // ---- endpoints (only what the OpenAPI document defines) --------------------------------------------------------------
    /** GET /health — no authentication. */
    public function health(): array { return $this->request('GET', '/health', [], null, null, false); }

    /** GET /me — key name, status, expiry, rate limit and permissions ({leads:{read,create,update,delete},…}). */
    public function me(): array { return $this->request('GET', '/me')['data'] ?? []; }

    /** GET /leads — one page. $q: page, per_page, sort, order, status, source, institute, assigned_to, created_from, created_to, q, archived. @return array{data:array,meta:array} */
    public function listLeads(array $q = []): array
    {
        $r = $this->request('GET', '/leads', $this->leadQuery($q));
        return ['data' => is_array($r['data'] ?? null) ? $r['data'] : [], 'meta' => $r['meta'] ?? []];
    }

    /** Every lead matching $q, page after page (lazy). */
    public function eachLead(array $q = [], int $maxPages = 50): \Generator { yield from $this->each('/leads', $this->leadQuery($q), $maxPages); }

    public function getLead(int $id): array { return $this->request('GET', '/leads/' . $this->id($id))['data'] ?? []; }
    public function leadHistory(int $id): array { return $this->request('GET', '/leads/' . $this->id($id) . '/history')['data'] ?? []; }

    /** POST /leads. Required by the spec: institute_name, contact_name, whatsapp_full. Pass an $idempotencyKey to make retries safe. */
    public function createLead(array $lead, ?string $idempotencyKey = null): array { return $this->request('POST', '/leads', [], $lead, $idempotencyKey)['data'] ?? []; }
    /** PATCH /leads/{id} — partial update (status, admin_notes, …). */
    public function updateLead(int $id, array $fields): array { return $this->request('PATCH', '/leads/' . $this->id($id), [], $fields)['data'] ?? []; }
    /** POST /leads/{id}/assign — admin user id/email, or null to unassign. */
    public function assignLead(int $id, int|string|null $assignedTo, ?string $idempotencyKey = null): array { return $this->request('POST', '/leads/' . $this->id($id) . '/assign', [], ['assigned_to' => $assignedTo], $idempotencyKey)['data'] ?? []; }
    /** DELETE /leads/{id} — archives (reversible). */
    public function archiveLead(int $id): array { return $this->request('DELETE', '/leads/' . $this->id($id))['data'] ?? []; }
    public function restoreLead(int $id, ?string $idempotencyKey = null): array { return $this->request('POST', '/leads/' . $this->id($id) . '/restore', [], null, $idempotencyKey)['data'] ?? []; }

    public function lastRateLimit(): array { return $this->rate; }

    // ---- pagination ------------------------------------------------------------------------------------------------------
    /** Lazily yields every item of a list endpoint, following meta.total_pages (stops at $maxPages or an empty page). */
    public function each(string $path, array $query = [], int $maxPages = 50): \Generator
    {
        $query['per_page'] = max(1, min(100, (int)($query['per_page'] ?? $this->o['per_page'])));
        for ($page = 1; $page <= $maxPages; $page++) {
            $r = $this->request('GET', $path, ['page' => $page] + $query);
            $rows = is_array($r['data'] ?? null) ? $r['data'] : [];
            foreach ($rows as $row) yield $row;
            $total = (int)($r['meta']['total_pages'] ?? 0);
            if (!$rows || $page >= $total) return;
        }
    }

    // ---- HTTP core -------------------------------------------------------------------------------------------------------
    /**
     * One API call with retries. @return array the decoded success envelope {success,message,data,meta}
     * @throws EduPortalException
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null, ?string $idempotencyKey = null, bool $auth = true): array
    {
        foreach (array_keys($query) as $k) {
            if (preg_match('/^(api_?key|token|key|secret|access_token|authorization)$/i', (string)$k)) throw new \InvalidArgumentException('Credentials must never be sent in the query string.');
        }
        if ($idempotencyKey !== null && !preg_match('/^[A-Za-z0-9_.:\-]{8,64}$/', $idempotencyKey)) throw new \InvalidArgumentException('Idempotency-Key must be 8–64 characters of A-Z a-z 0-9 _ . : -');
        $url = $this->baseUrl . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '');
        $safeToRepeat = $method === 'GET' || $method === 'HEAD' || $idempotencyKey !== null;
        $max = max(1, (int)$this->o['max_attempts']);
        $this->waitForQuota();

        for ($attempt = 1; ; $attempt++) {
            $x = $this->exchange($method, $url, $body, $idempotencyKey, $auth);
            $this->readRateHeaders($x['headers']);
            $status = $x['status'];
            $this->log($method, $path, $status ?: null, $x['ms'], $x['error'] ?? ($status >= 400 ? $this->summary($x) : null));

            if ($status >= 200 && $status < 300 && is_array($x['json'])) return $x['json'];
            if ($status === 204) return ['success' => true, 'data' => null, 'meta' => []];

            $ex = $this->toException($x);
            if ($attempt < $max) {
                if ($ex->isRateLimit()) {                                   // refused, not processed: safe to repeat for any method
                    $wait = $ex->retryAfter ?? 1;
                    if ($wait <= (int)$this->o['max_wait']) { $this->sleep($wait); continue; }
                } elseif ($ex->temporary && $safeToRepeat) {               // network failure / timeout / 5xx
                    $this->sleep(min(8, 0.5 * (2 ** ($attempt - 1))) + mt_rand(0, 250) / 1000);
                    continue;
                }
            }
            throw $ex;
        }
    }

    /** @return array{status:int,headers:array,json:mixed,raw:?string,error:?string,ms:int,errno:int} */
    private function exchange(string $method, string $url, ?array $body, ?string $idem, bool $auth): array
    {
        $headers = ['Accept: application/json', 'User-Agent: AwanInbox-EduPortalClient/1.0'];
        if ($auth) $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        if ($idem !== null) $headers[] = 'Idempotency-Key: ' . $idem;
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, // a redirect must never carry the key elsewhere
            CURLOPT_CONNECTTIMEOUT => (int)$this->o['connect_timeout'], CURLOPT_TIMEOUT => (int)$this->o['timeout'],
            CURLOPT_PROTOCOLS => $this->o['allow_http'] ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($body !== null) { $headers[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); }
        $resp = [];
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $opts[CURLOPT_HEADERFUNCTION] = function ($c, $line) use (&$resp) {
            if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $resp[strtolower(trim($k))] = trim($v); }
            return strlen($line);
        };
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $t0 = microtime(true);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch); $err = $errno ? curl_error($ch) : null;
        curl_close($ch);
        return ['status' => $status, 'headers' => $resp, 'json' => is_string($raw) ? json_decode($raw, true) : null, 'raw' => is_string($raw) ? $raw : null,
                'error' => $err, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'errno' => $errno];
    }

    private function toException(array $x): EduPortalException
    {
        $s = $x['status']; $j = is_array($x['json']) ? $x['json'] : [];
        $code = isset($j['error_code']) ? (string)$j['error_code'] : null;
        $rid = isset($j['request_id']) ? (string)$j['request_id'] : (isset($j['meta']['request_id']) ? (string)$j['meta']['request_id'] : null);
        $detail = isset($j['message']) ? trim((string)$j['message']) : '';
        $tag = ($code ? " [$code]" : '') . ($rid ? " (request $rid)" : '');
        $errors = is_array($j['errors'] ?? null) ? $j['errors'] : [];
        if ($s === 0) {
            $why = $x['errno'] === 28 ? 'the request timed out' : ($x['error'] ?: 'network error');
            return new EduPortalException('Could not reach EduPortal (' . $this->scrub($why) . '). Check the Base URL and that this server can connect out.', null, null, null, [], null, true);
        }
        $retry = isset($x['headers']['retry-after']) && ctype_digit($x['headers']['retry-after']) ? (int)$x['headers']['retry-after'] : null;
        $msg = match (true) {
            $s === 401 => 'EduPortal rejected the API key' . ($detail ? ': ' . $detail : '') . $tag . ' Check the key, its expiry and any IP allow-list.',
            $s === 403 => 'EduPortal refused this request' . ($detail ? ': ' . $detail : '') . $tag . ' The key may lack the needed permission, or this server’s IP is not allowed.',
            $s === 404 => ($detail ?: 'Not found') . $tag,
            $s === 422 => 'EduPortal rejected the data' . ($errors ? ' — ' . $this->fieldErrors($errors) : ($detail ? ': ' . $detail : '')) . $tag,
            $s === 429 => 'EduPortal says too many requests' . ($retry ? " — retry in {$retry}s" : '') . $tag,
            $s >= 500 => 'EduPortal had a server problem (HTTP ' . $s . ')' . $tag,
            default => 'EduPortal returned an unexpected answer (HTTP ' . $s . ')' . ($detail ? ': ' . $detail : '') . $tag,
        };
        return new EduPortalException($this->scrub($msg), $s, $code, $rid, $errors, $retry, $s === 429 || $s >= 500);
    }

    private function fieldErrors(array $e): string
    {
        $out = [];
        foreach (array_slice($e, 0, 5, true) as $f => $r) $out[] = $f . ': ' . (is_scalar($r) ? $r : json_encode($r));
        return implode('; ', $out);
    }

    private function summary(array $x): string
    {
        $j = is_array($x['json']) ? $x['json'] : [];
        return $this->scrub(trim(($j['error_code'] ?? '') . ' ' . ($j['message'] ?? ('HTTP ' . $x['status']))));
    }

    /** Remove the API key (and anything shaped like one) from text. */
    private function scrub(string $s): string
    {
        $s = str_replace($this->apiKey, '[redacted]', $s);
        return preg_replace('/\bep_[a-z]+_[A-Za-z0-9]{6,16}_[A-Za-z0-9]{16,}\b/', '[redacted]', $s) ?? $s;
    }

    // ---- rate limit ------------------------------------------------------------------------------------------------------
    private function readRateHeaders(array $h): void
    {
        foreach (['limit' => 'x-ratelimit-limit', 'remaining' => 'x-ratelimit-remaining', 'reset' => 'x-ratelimit-reset'] as $k => $name) {
            if (isset($h[$name]) && is_numeric($h[$name])) $this->rate[$k] = (int)$h[$name];
        }
    }

    /** If the last answer said "0 remaining", wait for the window to reset when that is short; otherwise let the call through (EduPortal will answer 429). */
    private function waitForQuota(): void
    {
        if ($this->rate['remaining'] !== null && $this->rate['remaining'] <= 0 && $this->rate['reset']) {
            $wait = $this->rate['reset'] - time();
            if ($wait > 0 && $wait <= (int)$this->o['max_wait']) { $this->sleep($wait); $this->rate['remaining'] = null; }
        }
    }

    private function sleep(float $s): void { ($this->sleeper)(max(0.0, $s)); }
    private function log(string $m, string $path, ?int $status, int $ms, ?string $err): void { if ($this->logger) ($this->logger)($m, strtok($path, '?'), $status, $ms, $err); }

    // ---- helpers ---------------------------------------------------------------------------------------------------------
    private function id(int $id): int { if ($id < 1) throw new \InvalidArgumentException('Invalid id.'); return $id; }

    private function leadQuery(array $q): array
    {
        if (isset($q['sort']) && !in_array($q['sort'], self::LEAD_SORTS, true)) throw new \InvalidArgumentException('sort must be one of: ' . implode(', ', self::LEAD_SORTS));
        if (isset($q['order']) && !in_array($q['order'], ['asc', 'desc'], true)) throw new \InvalidArgumentException('order must be asc or desc');
        if (isset($q['archived']) && !in_array($q['archived'], ['include', 'only'], true)) throw new \InvalidArgumentException('archived must be include or only');
        if (isset($q['per_page'])) $q['per_page'] = max(1, min(100, (int)$q['per_page']));
        return $q;
    }
}
