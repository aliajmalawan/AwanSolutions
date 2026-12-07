<?php
namespace App\Services;

use App\Models\Setting;

/**
 * EduPortal real-time webhooks: verify → store → (background) process.
 *
 * Receiver (public/api/webhooks/eduportal.php) only verifies and stores; this class does the rest from the cron worker (or right after the HTTP
 * response has been sent). Nothing here sends a WhatsApp / AI message: a lead event only creates or updates a CONTACT (LeadImportService, the same
 * duplicate-safe path as the sync), so the AI never replies from inside a webhook request.
 *
 * Signature (EduPortal docs): X-EduPortal-Signature: t=<unix>,v1=<hex hmac_sha256(secret, "<t>.<raw body>")>. The secret is stored encrypted
 * (settings.eduportal_webhook_secret_enc, APP_KEY) and never rendered or logged.
 * Replay protection: |now − t| ≤ 300 s AND the event id (evt_…) is UNIQUE in external_webhook_events.
 */
final class EduPortalWebhookService
{
    public const SOURCE = 'eduportal';
    public const MAX_BYTES = 262144;          // 256 KB — real payloads are a few KB
    public const TOLERANCE = 300;             // seconds
    public const MAX_ATTEMPTS = 5;
    private const STALE_LOCK_MINUTES = 5;

    /** event type → what Awan Solutions does with it */
    public const EVENTS = [
        'lead.created' => 'lead', 'lead.updated' => 'lead', 'lead.deleted' => 'lead',
        'blog.created' => 'record', 'blog.updated' => 'record',
        'job.created' => 'record', 'job.updated' => 'record',
        'job_application.created' => 'record', 'job_application.updated' => 'record',
    ];
    /** EduPortal also sends these; they are acknowledged (so it stops retrying) but not stored as work. */
    private const KNOWN_OTHER = ['blog.deleted', 'job.deleted', 'job_application.deleted'];

    // ---- secret ------------------------------------------------------------------------------------------------------------
    public static function hasSecret(): bool { return Setting::get('eduportal_webhook_secret_enc') !== ''; }
    public static function secretHint(): string { return Setting::get('eduportal_webhook_secret_hint'); }
    public static function validSecret(string $s): bool { return (bool)preg_match('/^[\x21-\x7E]{16,200}\z/', $s); }

    public static function storeSecret(string $secret): void
    {
        Setting::set(['eduportal_webhook_secret_enc' => EncryptionService::encrypt($secret), 'eduportal_webhook_secret_hint' => substr($secret, -4)]);
    }

    public static function clearSecret(): void { Setting::set(['eduportal_webhook_secret_enc' => '', 'eduportal_webhook_secret_hint' => '']); }

    private static function secret(): ?string
    {
        $enc = Setting::get('eduportal_webhook_secret_enc');
        return $enc !== '' ? EncryptionService::decrypt($enc) : null;
    }

    public static function receiverUrl(): string { return rtrim((string)env('APP_URL', ''), '/') . '/api/webhooks/eduportal.php'; }

    // ---- verification --------------------------------------------------------------------------------------------------------
    /**
     * @return array{ok:bool,reason:string,t:?int}  reason: '' | no_secret | missing | malformed | stale | mismatch
     */
    public static function verify(string $raw, ?string $header, ?int $now = null): array
    {
        $secret = self::secret();
        if ($secret === null || $secret === '') return ['ok' => false, 'reason' => 'no_secret', 't' => null];
        if ($header === null || $header === '') return ['ok' => false, 'reason' => 'missing', 't' => null];
        if (strlen($header) > 512) return ['ok' => false, 'reason' => 'malformed', 't' => null];
        $t = null; $sigs = [];
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) continue;
            if ($kv[0] === 't' && ctype_digit($kv[1]) && strlen($kv[1]) <= 11) $t = (int)$kv[1];
            elseif ($kv[0] === 'v1' && preg_match('/^[0-9a-f]{64}\z/i', $kv[1])) $sigs[] = strtolower($kv[1]);   // several v1= are allowed (secret rotation)
        }
        if ($t === null || !$sigs) return ['ok' => false, 'reason' => 'malformed', 't' => null];
        if (abs(($now ?? time()) - $t) > self::TOLERANCE) return ['ok' => false, 'reason' => 'stale', 't' => $t];
        $expected = hash_hmac('sha256', $t . '.' . $raw, $secret);
        foreach ($sigs as $s) if (hash_equals($expected, $s)) return ['ok' => true, 'reason' => '', 't' => $t];
        return ['ok' => false, 'reason' => 'mismatch', 't' => $t];
    }

    /**
     * Validate the (already signature-checked) body.
     * @return array{ok:bool,error:string,id:string,type:string,data:array,known:bool}
     */
    public static function validate(string $raw, ?string $hdrId, ?string $hdrType): array
    {
        $bad = fn(string $e) => ['ok' => false, 'error' => $e, 'id' => '', 'type' => '', 'data' => [], 'known' => false];
        $j = json_decode($raw, true, 32);
        if (!is_array($j) || array_is_list($j)) return $bad('Body must be a JSON object.');
        $id = $j['id'] ?? null; $type = $j['type'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_.:-]{8,64}\z/', $id)) return $bad('Missing or invalid event id.');
        if (!is_string($type) || !preg_match('/^[a-z_]{2,30}\.[a-z_]{2,30}\z/', $type)) return $bad('Missing or invalid event type.');
        if ($hdrId !== null && $hdrId !== '' && $hdrId !== $id) return $bad('X-EduPortal-Event-Id does not match the body.');
        if ($hdrType !== null && $hdrType !== '' && $hdrType !== $type) return $bad('X-EduPortal-Event does not match the body.');
        if (!isset($j['data']) || !is_array($j['data'])) return $bad('Missing event data.');
        return ['ok' => true, 'error' => '', 'id' => $id, 'type' => $type, 'data' => $j['data'], 'known' => isset(self::EVENTS[$type])];
    }

    // ---- storage -----------------------------------------------------------------------------------------------------------------
    /** @return array{id:int,duplicate:bool} @throws \Throwable when the database is unavailable (the receiver then answers 503 → EduPortal retries) */
    public static function store(string $raw, array $v, ?string $deliveryId, ?int $signedAt): array
    {
        $now = date('Y-m-d H:i:s');
        $known = $v['known'];
        $rid = $v['data']['id'] ?? null;
        $st = db()->prepare('INSERT IGNORE INTO external_webhook_events (source,event_id,event_type,resource_id,delivery_id,signed_at,payload_json,status,next_attempt_at,received_at,processed_at,result)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([self::SOURCE, $v['id'], mb_substr($v['type'], 0, 60), is_scalar($rid) ? mb_substr((string)$rid, 0, 64) : null, $deliveryId !== null ? mb_substr($deliveryId, 0, 40) : null,
            $signedAt ? date('Y-m-d H:i:s', $signedAt) : null, $raw, $known ? 'pending' : 'ignored', $now, $now, $known ? null : $now,
            $known ? null : (in_array($v['type'], self::KNOWN_OTHER, true) ? 'Acknowledged — deletions of this kind are not mirrored here.' : 'Acknowledged — event type not used by Awan Solutions.')]);
        if ($st->rowCount() === 1) {
            Setting::set(['eduportal_last_webhook_at' => $now]);
            return ['id' => (int)db()->lastInsertId(), 'duplicate' => false];
        }
        $q = db()->prepare('SELECT id FROM external_webhook_events WHERE source=? AND event_id=?'); $q->execute([self::SOURCE, $v['id']]);
        return ['id' => (int)$q->fetchColumn(), 'duplicate' => true];
    }

    // ---- background processing ----------------------------------------------------------------------------------------------------
    public static function processEvent(int $id): bool
    {
        if (!self::claim($id)) return false;
        $st = db()->prepare('SELECT event_type, payload_json, attempts FROM external_webhook_events WHERE id=?'); $st->execute([$id]);
        $row = $st->fetch();
        $attempts = (int)$row['attempts'];
        try {
            $j = json_decode($row['payload_json'], true);
            if (!is_array($j) || !is_array($j['data'] ?? null)) throw new \RuntimeException('Stored payload is not valid.');
            [$status, $result] = self::handle((string)$row['event_type'], $j['data']);
            self::finish($id, $status, $result, null);
            return true;
        } catch (\Throwable $e) {
            $msg = mb_substr(redact_secrets($e->getMessage()), 0, 480);
            log_error("eduportal webhook event $id failed (attempt $attempts): $msg");
            if ($attempts >= self::MAX_ATTEMPTS) { self::finish($id, 'failed', null, $msg); AuditService::log('integration.eduportal.webhook_failed', 'settings', null, mb_substr("event #$id gave up after $attempts attempts: " . mask_pii($msg), 0, 300)); }
            else self::finish($id, 'pending', null, $msg, 60 * $attempts * $attempts);
            return false;
        }
    }

    /** Process everything that is due (plus events abandoned by a crashed worker). */
    public static function processPending(int $max = 100): int
    {
        $ids = db()->query("SELECT id FROM external_webhook_events WHERE source='" . self::SOURCE . "'
              AND ((status='pending' AND next_attempt_at<=NOW()) OR (status='processing' AND locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . " MINUTE))
              ORDER BY id LIMIT " . max(1, (int)$max))->fetchAll(\PDO::FETCH_COLUMN);
        $n = 0;
        foreach ($ids as $id) if (self::processEvent((int)$id)) $n++;
        return $n;
    }

    /** @return array{0:string,1:string} [status, result text] */
    private static function handle(string $type, array $data): array
    {
        $kind = self::EVENTS[$type] ?? null;
        if ($kind === 'record') return ['ignored', 'Stored for reference — Awan Solutions has no ' . explode('.', $type)[0] . ' module, so nothing was changed.'];
        if ($kind !== 'lead') return ['ignored', 'Event type not used by Awan Solutions.'];

        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) return ['ignored', 'Lead event without a lead id.'];
        if ($type === 'lead.deleted') $data['archived'] = true;       // "Lead archived": reversible in EduPortal, so we only flag the link and never delete the contact

        // events can arrive out of order: never let an older version overwrite a newer one we already have
        $ts = isset($data['updated_at']) ? (int)strtotime((string)$data['updated_at']) : 0;
        if ($ts > 0 && $type !== 'lead.deleted') {
            $q = db()->prepare('SELECT external_updated_at FROM external_leads WHERE source=? AND external_id=?'); $q->execute([self::SOURCE, (string)$id]);
            $have = $q->fetchColumn();
            if ($have && (int)strtotime((string)$have) > $ts) return ['ignored', "Lead #$id: a newer version was already received."];
        }
        $r = EduPortalService::importMapped($data, $type === 'lead.created' ? 'webhook' : 'webhook_update');
        $text = ['created' => 'new contact created', 'linked' => 'matched an existing contact and linked', 'updated' => 'contact updated', 'unchanged' => 'no change',
                 'archived' => 'lead archived in EduPortal (flag set, contact kept)', 'skipped' => 'skipped (no valid WhatsApp number or archived)', 'conflict' => 'matches several contacts — needs a person to merge them'][$r['result']] ?? $r['result'];
        return [$r['result'] === 'conflict' ? 'failed' : 'processed', "Lead #$id: $text."];
    }

    private static function claim(int $id): bool
    {
        $st = db()->prepare("UPDATE external_webhook_events SET status='processing', locked_at=NOW(), attempts=attempts+1
             WHERE id=? AND ((status='pending' AND next_attempt_at<=NOW()) OR (status='processing' AND locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . ' MINUTE))');
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    private static function finish(int $id, string $status, ?string $result, ?string $error, int $delay = 0): void
    {
        db()->prepare("UPDATE external_webhook_events SET status=?, result=?, error_message=?, locked_at=NULL, next_attempt_at=NOW() + INTERVAL ? SECOND,
                       processed_at=IF(? IN ('processed','ignored','failed'), NOW(), NULL) WHERE id=?")->execute([$status, $result !== null ? mask_pii(redact_secrets($result)) : null, $error !== null ? mb_substr(mask_pii(redact_secrets($error)), 0, 500) : null, $delay, $status, $id]);
    }

    // ---- status / maintenance -----------------------------------------------------------------------------------------------------
    public static function tablesReady(): bool
    {
        try { return (int)db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('external_webhook_events','external_sync_runs','external_sync_failures')")->fetchColumn() === 3; }
        catch (\Throwable) { return false; }
    }

    /** @return array{pending:int,failed:int,processed:int,total:int} */
    public static function counts(): array
    {
        $r = db()->query("SELECT COUNT(*) t, SUM(status IN ('pending','processing')) p, SUM(status='failed') f, SUM(status='processed') d FROM external_webhook_events WHERE source='" . self::SOURCE . "'")->fetch();
        $n = db()->query("SELECT COUNT(*) FROM external_webhook_events WHERE source='" . self::SOURCE . "' AND event_type='lead.created' AND status='processed'")->fetchColumn();
        return ['pending' => (int)$r['p'], 'failed' => (int)$r['f'], 'processed' => (int)$r['d'], 'total' => (int)$r['t'], 'created' => (int)$n];
    }

    public static function recent(int $limit = 10): array
    {
        return db()->query("SELECT event_type, resource_id, status, attempts, result, error_message, received_at FROM external_webhook_events WHERE source='" . self::SOURCE
            . "' ORDER BY id DESC LIMIT " . max(1, min(50, $limit)))->fetchAll();
    }

    /** Put failed events back in line (after the cause was fixed). */
    public static function retryFailed(): int
    {
        $st = db()->prepare("UPDATE external_webhook_events SET status='pending', attempts=0, next_attempt_at=NOW(), locked_at=NULL, error_message=NULL WHERE source=? AND status='failed'");
        $st->execute([self::SOURCE]);
        return $st->rowCount();
    }

    public static function purge(int $days): int
    {
        $st = db()->prepare("DELETE FROM external_webhook_events WHERE source=? AND ((status IN ('processed','ignored') AND received_at < NOW() - INTERVAL ? DAY) OR (status='failed' AND received_at < NOW() - INTERVAL ? DAY))");
        $st->execute([self::SOURCE, $days, $days * 2]);
        return $st->rowCount();
    }
}
