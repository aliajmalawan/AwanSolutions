<?php
namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

/**
 * Client for the WhatsApp Cloud API, bound to ONE channel (one Phone Number ID + its access token).
 * The token is stored encrypted in the DB, decrypted only here, and never logged or sent to the browser.
 *
 * Every outbound request goes through request(): PHP cURL, connect + total timeouts, HTTP validation,
 * Meta error parsing (MetaApiException with a plain-language message), retries for temporary failures,
 * and one api_logs row per call (endpoint/status/duration/error only).
 *
 * Policy: free-form methods REQUIRE the conversation's last inbound timestamp and refuse (before any
 * HTTP call) when the 24-hour customer service window is closed. Outside the window only
 * sendTemplateMessage() is possible, and its name / language / variables are validated first.
 */
class WhatsAppService
{
    private array $cfg;
    private string $token;
    private string $phoneNumberId;
    private ?string $wabaId;
    private ?int $channelId = null;

    /** @param array $channel row from `channels` (access_token still encrypted) */
    public function __construct(array $channel)
    {
        $this->channelId = isset($channel['id']) ? (int)$channel['id'] : null;
        $this->cfg = require __DIR__ . '/../../config/whatsapp.php';
        $token = EncryptionService::decrypt($channel['access_token']);
        if ($token === null) throw new RuntimeException('Cannot decrypt access token (APP_KEY changed?)');
        $this->token = $token;
        $this->phoneNumberId = $channel['phone_number_id'];
        $this->wabaId = $channel['waba_id'] ?? null;
    }

    /** Build a client from raw, not-yet-saved credentials (used to validate a channel before storing it). */
    private static function bare(string $phoneNumberId, ?string $wabaId, string $token): self
    {
        $svc = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $svc->cfg = require __DIR__ . '/../../config/whatsapp.php';
        $svc->token = $token;
        $svc->phoneNumberId = $phoneNumberId;
        $svc->wabaId = $wabaId ?: null;
        return $svc;
    }

    /** Check unsaved credentials, including the phone-number-to-WABA association. @see testConnection() */
    public static function validate(string $phoneNumberId, ?string $wabaId, string $token): array
    {
        return self::bare($phoneNumberId, $wabaId, $token)->testConnection();
    }

    // =====================================================================================
    //  Connection / account
    // =====================================================================================

    /**
     * Verify the token and Phone Number ID and (when a WABA is configured) that the number belongs to it.
     * Throws MetaApiException when Meta rejects the token or Phone Number ID.
     * @return array{phone:array,waba_name:?string,waba_match:?bool,warning:?string}
     *   waba_match: true = number is listed under the WABA, false = it is NOT, null = not checked / unknown
     */
    public function testConnection(): array
    {
        $out = [
            'phone' => $this->request('GET', $this->phoneNumberId, ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status']),
            'waba_name' => null, 'waba_match' => null, 'warning' => null,
        ];
        if (!$this->wabaId) return $out;
        try {
            $out['waba_name'] = $this->request('GET', $this->wabaId, ['fields' => 'id,name'])['name'] ?? null;
            $out['waba_match'] = false;
            foreach ($this->getPhoneNumbers() as $p) {
                if ((string)($p['id'] ?? '') === $this->phoneNumberId) { $out['waba_match'] = true; break; }
            }
        } catch (RuntimeException $e) {
            $out['waba_match'] = null;
            $out['warning'] = 'Could not confirm the WABA association: ' . $e->getMessage();
        }
        return $out;
    }

    /** All phone numbers registered under this channel's WABA (follows pagination). */
    public function getPhoneNumbers(): array
    {
        $this->requireWaba();
        $out = [];
        $params = ['fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status', 'limit' => 100];
        for ($page = 0; $page < 20; $page++) { // hard cap: never loop forever on a misbehaving cursor
            $res = $this->request('GET', "{$this->wabaId}/phone_numbers", $params);
            foreach ($res['data'] ?? [] as $p) $out[] = $p;
            $after = $res['paging']['cursors']['after'] ?? null;
            if (empty($res['paging']['next']) || !$after) break;
            $params['after'] = $after;
        }
        return $out;
    }

    /**
     * Subscribe the Meta app to this channel's WABA so webhooks are delivered.
     * Deliberately sends NO override_callback_uri: the app-level webhook URL is never replaced.
     */
    public function subscribeWabaWebhook(): void
    {
        $this->requireWaba();
        $res = $this->request('POST', "{$this->wabaId}/subscribed_apps");
        if (empty($res['success'])) throw new MetaApiException('Meta did not confirm the webhook subscription.');
    }

    /** Is our Meta app subscribed to this channel's WABA? (matches WHATSAPP_APP_ID when set, otherwise any app) */
    public function isSubscribed(): bool
    {
        $this->requireWaba();
        $apps = $this->request('GET', "{$this->wabaId}/subscribed_apps")['data'] ?? [];
        $appId = (string)$this->cfg['app_id'];
        if ($appId === '') return count($apps) > 0;
        foreach ($apps as $a) if ((string)($a['whatsapp_business_api_data']['id'] ?? $a['id'] ?? '') === $appId) return true;
        return false;
    }

    // =====================================================================================
    //  Sending
    // =====================================================================================

    /**
     * Free-form text. Only allowed inside the 24-hour window.
     * @param ?string $lastInboundAt the conversation's last inbound message time (null = customer never wrote)
     * @return string WhatsApp message id (wamid…)
     */
    public function sendTextMessage(string $to, string $body, ?string $lastInboundAt): string
    {
        $this->assertWindowOpen($lastInboundAt);
        $body = trim($body);
        if ($body === '') throw new InvalidArgumentException('The message is empty.');
        if (mb_strlen($body) > 4096) throw new InvalidArgumentException('The message is too long (WhatsApp allows 4096 characters).');
        return $this->send($to, 'text', ['text' => ['body' => $body, 'preview_url' => true]]);
    }

    /**
     * Template message — the only message type allowed outside the 24-hour window.
     * @param string[] $bodyParams values for {{1}}, {{2}}… of the BODY component
     * @param ?int $expectedParams number of variables the approved template declares (null = don't compare)
     */
    public function sendTemplateMessage(string $to, string $name, string $language, array $bodyParams = [], ?int $expectedParams = null): string
    {
        $bodyParams = self::validateTemplate($name, $language, $bodyParams, $expectedParams);
        $tpl = ['name' => $name, 'language' => ['code' => $language]];
        if ($bodyParams) {
            $tpl['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => $v], $bodyParams),
            ]];
        }
        return $this->send($to, 'template', ['template' => $tpl]);
    }

    /**
     * Check a template request before it is sent.
     * @return string[] the cleaned, re-indexed parameter list
     * @throws InvalidArgumentException with a message that tells the agent what to fix
     */
    public static function validateTemplate(string $name, string $language, array $params, ?int $expected = null): array
    {
        if (!preg_match('/^[a-z0-9_]{1,512}$/', $name)) throw new InvalidArgumentException('Invalid template name (lowercase letters, digits and underscores only).');
        if (!preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $language)) throw new InvalidArgumentException("Invalid template language code “{$language}” (e.g. en, en_US, ur).");
        $params = array_values(array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', $params));
        if ($expected !== null && count($params) !== $expected) {
            throw new InvalidArgumentException("This template needs exactly $expected variable(s), but " . count($params) . ' were provided.');
        }
        foreach ($params as $i => $v) {
            $n = $i + 1;
            if ($v === '') throw new InvalidArgumentException("Template variable {{{$n}}} is empty.");
            if (mb_strlen($v) > 1024) throw new InvalidArgumentException("Template variable {{{$n}}} is too long (max 1024 characters).");
            if (preg_match('/[\r\n\t]| {4,}/', $v)) throw new InvalidArgumentException("Template variable {{{$n}}} must not contain new lines, tabs or 4+ consecutive spaces.");
        }
        return $params;
    }

    /** @param string $media a media id from uploadMedia(), or an https:// link Meta can fetch */
    public function sendImageMessage(string $to, string $media, ?string $lastInboundAt, ?string $caption = null): string
    {
        return $this->sendMedia($to, 'image', $media, $lastInboundAt, $caption);
    }

    public function sendDocumentMessage(string $to, string $media, ?string $lastInboundAt, ?string $caption = null, ?string $filename = null): string
    {
        return $this->sendMedia($to, 'document', $media, $lastInboundAt, $caption, $filename);
    }

    /** Audio cannot carry a caption on WhatsApp. */
    public function sendAudioMessage(string $to, string $media, ?string $lastInboundAt): string
    {
        return $this->sendMedia($to, 'audio', $media, $lastInboundAt);
    }

    public function sendVideoMessage(string $to, string $media, ?string $lastInboundAt, ?string $caption = null): string
    {
        return $this->sendMedia($to, 'video', $media, $lastInboundAt, $caption);
    }

    private function sendMedia(string $to, string $kind, string $media, ?string $lastInboundAt, ?string $caption = null, ?string $filename = null): string
    {
        $this->assertWindowOpen($lastInboundAt);
        if ($media === '') throw new InvalidArgumentException('No media to send.');
        $obj = preg_match('#^https://#i', $media) ? ['link' => $media] : ['id' => $media];
        if ($caption !== null && $caption !== '' && $kind !== 'audio') {
            if (mb_strlen($caption) > 1024) throw new InvalidArgumentException('The caption is too long (max 1024 characters).');
            $obj['caption'] = $caption;
        }
        if ($kind === 'document' && $filename) $obj['filename'] = mb_substr($filename, 0, 240);
        return $this->send($to, $kind, [$kind => $obj]);
    }

    /** Mark an inbound message as read (blue ticks). Best-effort: failure is logged, never thrown. */
    public function markRead(string $waMessageId): void
    {
        try {
            $this->request('POST', "{$this->phoneNumberId}/messages", [], [
                'messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $waMessageId,
            ]);
        } catch (RuntimeException $e) {
            log_error('markRead failed: ' . $e->getMessage());
        }
    }

    // =====================================================================================
    //  Media
    // =====================================================================================

    /** Upload a local file to Meta (POST /{phone-number-id}/media). Returns the media id to use in a send call. */
    public function uploadMedia(string $path, string $mime): string
    {
        if (!is_file($path) || !is_readable($path)) throw new InvalidArgumentException('The file to upload could not be read.');
        $res = $this->request('POST', "{$this->phoneNumberId}/media", [], [
            'messaging_product' => 'whatsapp',
            'type' => $mime,
            'file' => new \CURLFile($path, $mime, basename($path)),
        ], true);
        if (empty($res['id'])) throw new MetaApiException('Meta accepted the upload but returned no media id.');
        return (string)$res['id'];
    }

    /**
     * Resolve a media id to its short-lived download URL (valid ~5 minutes) and metadata.
     * @return array{id:string,url:string,mime_type:string,sha256:?string,file_size:?int}
     */
    public function getMediaUrl(string $mediaId): array
    {
        if (!preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $mediaId)) throw new InvalidArgumentException('Invalid media id.');
        $m = $this->request('GET', $mediaId);
        if (empty($m['url'])) throw new MetaApiException('Meta returned no download URL for this media (it may have expired).');
        return ['id' => (string)($m['id'] ?? $mediaId), 'url' => $m['url'], 'mime_type' => $m['mime_type'] ?? 'application/octet-stream',
                'sha256' => $m['sha256'] ?? null, 'file_size' => isset($m['file_size']) ? (int)$m['file_size'] : null];
    }

    /** Download inbound media; returns [binary, mime]. The bytes are checked against Meta's SHA-256 when provided. */
    public function downloadMedia(string $mediaId, ?int $maxBytes = null): array
    {
        $meta = $this->getMediaUrl($mediaId);
        if ($maxBytes !== null && $meta['file_size'] !== null && $meta['file_size'] > $maxBytes) {
            throw new MetaApiException('The file is larger than the allowed size (' . round($maxBytes / 1048576) . ' MB) and was not downloaded.');
        }
        // The download URL is on a CDN host but still needs the bearer token.
        $r = $this->perform('GET', $meta['url'], ['Authorization: Bearer ' . $this->token], null, (int)$this->cfg['upload_timeout'], true);
        $failed = $r['raw'] === false || $r['code'] >= 400 || $r['raw'] === '';
        $err = $failed ? ($r['raw'] === false ? 'Network error downloading media: ' . $r['err'] : "Media download failed (HTTP {$r['code']})") : null;
        ApiLogService::record('out', 'GET', "media/$mediaId/download", $r['code'] ?: null, $r['ms'], $err, $this->channelId);
        if ($failed) throw new MetaApiException($err, null, null, $r['code'] ?: null);
        if ($meta['sha256'] && !hash_equals(strtolower($meta['sha256']), hash('sha256', $r['raw']))) {
            throw new MetaApiException('The downloaded media did not match its checksum and was discarded.');
        }
        if ($maxBytes !== null && strlen($r['raw']) > $maxBytes) throw new MetaApiException('The downloaded file is larger than the allowed size and was discarded.');
        return [$r['raw'], $meta['mime_type']];
    }

    // =====================================================================================
    //  Templates
    // =====================================================================================

    /** Every message template of this channel's WABA (follows pagination). */
    public function getMessageTemplates(): array
    {
        $this->requireWaba();
        $out = [];
        $params = ['fields' => 'name,language,status,category,components', 'limit' => 100];
        for ($page = 0; $page < 50; $page++) {
            $res = $this->request('GET', "{$this->wabaId}/message_templates", $params);
            foreach ($res['data'] ?? [] as $t) $out[] = $t;
            $after = $res['paging']['cursors']['after'] ?? null;
            if (empty($res['paging']['next']) || !$after) break;
            $params['after'] = $after;
        }
        return $out;
    }

    /**
     * Submit a new template to Meta for review (POST /{waba}/message_templates). Never retried after a timeout/5xx
     * (a POST may already have been accepted); Meta rejects duplicates of the same name+language anyway.
     * @param array $payload name, language, category, components (already validated by Template::buildCreatePayload)
     * @return array{id:string,status:string,category:?string}
     */
    public function createMessageTemplate(array $payload): array
    {
        $this->requireWaba();
        $res = $this->request('POST', "{$this->wabaId}/message_templates", [], $payload);
        return ['id' => (string)($res['id'] ?? ''), 'status' => strtoupper((string)($res['status'] ?? 'PENDING')), 'category' => isset($res['category']) ? strtoupper((string)$res['category']) : null];
    }

    // =====================================================================================
    //  Internals
    // =====================================================================================

    private function requireWaba(): void
    {
        if (!$this->wabaId) throw new RuntimeException('This channel has no WhatsApp Business Account ID configured');
    }

    /** WhatsApp policy: free-form messages are only allowed within 24h of the customer's last message. */
    private function assertWindowOpen(?string $lastInboundAt): void
    {
        if (!ConversationService::windowOpen($lastInboundAt)) throw new WindowClosedException();
    }

    /** POST /{phone-number-id}/messages and extract the message id. */
    private function send(string $to, string $type, array $extra): string
    {
        $to = preg_replace('/\D/', '', $to);
        if (strlen($to) < 8 || strlen($to) > 15) throw new InvalidArgumentException('The recipient phone number is invalid (use international format, digits only).');
        $res = $this->request('POST', "{$this->phoneNumberId}/messages", [], array_merge([
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => $type,
        ], $extra));
        return self::extractMessageId($res);
    }

    /** @throws MetaApiException when the response carries no message id */
    public static function extractMessageId(array $response): string
    {
        $id = $response['messages'][0]['id'] ?? null;
        if (!is_string($id) || $id === '') throw new MetaApiException('WhatsApp accepted the request but returned no message id.');
        return $id;
    }

    /**
     * Graph call with validation, Meta error parsing, retries and logging. Returns the decoded JSON.
     * @throws MetaApiException
     */
    private function request(string $method, string $path, array $query = [], ?array $body = null, bool $multipart = false): array
    {
        $url = $this->cfg['graph_url'] . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        $post = null;
        if ($body !== null) {
            if ($multipart) { $post = $body; }
            else { $headers[] = 'Content-Type: application/json'; $post = json_encode($body, JSON_UNESCAPED_UNICODE); }
        }
        $r = $this->perform($method, $url, $headers, $post, (int)($multipart ? $this->cfg['upload_timeout'] : $this->cfg['timeout']), $method === 'GET');

        $note = $r['attempts'] > 1 ? " [after {$r['attempts']} attempts]" : '';
        $fail = function (MetaApiException $e) use ($method, $path, $r, $note): never {
            ApiLogService::record('out', $method, $path, $r['code'] ?: null, $r['ms'], mb_substr(($e->metaCode ? "#{$e->metaCode} " : '') . $e->getMessage() . ($e->traceId ? " (trace {$e->traceId})" : '') . $note, 0, 480), $this->channelId);
            throw $e;
        };

        if ($r['raw'] === false) {
            $fail(new MetaApiException('Could not reach WhatsApp (' . $r['err'] . '). Check the server’s internet connection and try again.', null, null, null, null, true));
        }
        $data = json_decode($r['raw'], true);
        if (!is_array($data)) {
            $fail(new MetaApiException("WhatsApp returned an unexpected response (HTTP {$r['code']}).", null, null, $r['code'], null, $r['code'] >= 500));
        }
        if ($r['code'] >= 400 || isset($data['error'])) $fail(self::parseError($data, $r['code']));
        ApiLogService::record('out', $method, $path, $r['code'], $r['ms'], $note !== '' ? trim($note, ' []') : null, $this->channelId);
        return $data;
    }

    /** Turn Meta's {"error":{…}} payload into a MetaApiException with a helpful message. */
    private static function parseError(array $data, int $http): MetaApiException
    {
        $e = $data['error'] ?? [];
        $code = isset($e['code']) ? (int)$e['code'] : null;
        $sub = isset($e['error_subcode']) ? (int)$e['error_subcode'] : null;
        $details = (string)($e['error_data']['details'] ?? '');
        $msg = MetaApiException::explain($code, (string)($e['message'] ?? "HTTP $http"), $details);
        // Keep Meta's code visible so it can be looked up or quoted to support.
        if ($code) $msg .= " (Meta error #$code" . ($sub ? "/$sub" : '') . ')';
        $temporary = $http === 429 || $http >= 500 || in_array($code, MetaApiException::RATE_LIMIT_CODES, true) || in_array($code, MetaApiException::TEMPORARY_CODES, true);
        return new MetaApiException($msg, $code, $sub, $http, $e['fbtrace_id'] ?? null, $temporary);
    }

    /**
     * One HTTP exchange with PHP cURL, retried on temporary failures with exponential backoff.
     *
     * Retry policy (so a send is never duplicated):
     *  - connection never established (DNS / connect / TLS handshake failure): retry any method
     *  - HTTP 429 or a Meta rate-limit error code (request was rejected, not processed): retry any method, honouring Retry-After
     *  - HTTP 5xx, temporary Meta codes, timeouts, dropped connections: retry ONLY idempotent (GET) requests,
     *    because a POST that timed out may already have been delivered
     * @return array{raw:string|false,code:int,ms:int,attempts:int,err:string}
     */
    private function perform(string $method, string $url, array $headers, $postFields, int $timeout, bool $idempotent): array
    {
        $max = max(1, (int)$this->cfg['max_attempts']);
        $totalMs = 0;
        for ($attempt = 1; ; $attempt++) {
            $ch = curl_init($url);
            $retryAfter = null;
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => (int)$this->cfg['connect_timeout'],
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => $method === 'GET' && !str_contains($url, '/graph.facebook.com/') ? true : false,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => $this->cfg['allow_http'] ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$retryAfter) {
                    if (stripos($line, 'retry-after:') === 0) $retryAfter = (int)trim(substr($line, 12));
                    return strlen($line);
                },
            ]);
            if ($postFields !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
            $t0 = microtime(true);
            $raw = curl_exec($ch);
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $totalMs += $ms;
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            curl_close($ch);

            $retry = false;
            if ($raw === false) {
                $neverConnected = in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR], true);
                $retry = $neverConnected || $idempotent;
            } elseif ($code === 429) {
                $retry = true;
            } elseif ($code >= 400) {
                $err2 = json_decode($raw, true)['error']['code'] ?? null;
                if (in_array($err2, MetaApiException::RATE_LIMIT_CODES, true)) $retry = true;
                elseif ($idempotent && ($code >= 500 || in_array($err2, MetaApiException::TEMPORARY_CODES, true))) $retry = true;
            }
            if (!$retry || $attempt >= $max) {
                return ['raw' => $raw, 'code' => $code, 'ms' => $totalMs, 'attempts' => $attempt, 'err' => $err];
            }
            $delayMs = $retryAfter ? min(5000, $retryAfter * 1000) : (int)(400 * (2 ** ($attempt - 1)) + random_int(0, 250));
            usleep($delayMs * 1000);
        }
    }
}
