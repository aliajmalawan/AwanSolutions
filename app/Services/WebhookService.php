<?php
namespace App\Services;

use App\Models\Channel;

/**
 * Durable webhook pipeline: verify → store in `webhook_events` → (after replying 200) process.
 *
 * - Every verified delivery is stored with its ORIGINAL payload first, so nothing is lost if processing fails.
 * - Meta retries identical bodies: `event_hash` (SHA-256 of the raw body) makes storing idempotent.
 *   Different payloads that carry the same message are still de-duplicated per message id in ConversationService.
 * - Workers (the request itself and cron) claim an event with an atomic UPDATE, so one event is never handled twice at once.
 * - Failures are retried automatically with growing delays; after MAX_ATTEMPTS the event stays `failed` for inspection/retry.
 */
class WebhookService
{
    public const MAX_ATTEMPTS = 5;
    private const STALE_LOCK_MINUTES = 5;

    public function verifySignature(string $payload, ?string $header): bool
    {
        $secret = env('META_APP_SECRET', '');
        if (!$header || !$secret) return false;
        return hash_equals('sha256=' . hash_hmac('sha256', $payload, $secret), $header);
    }

    /**
     * Store a verified payload.
     * @return array{id:int,duplicate:bool}
     * @throws \Throwable when the database is unavailable (the endpoint then answers 5xx so Meta retries)
     */
    public function store(string $raw, array $data): array
    {
        $key = hash('sha256', $raw);
        [$pnids, $types] = self::summarise($data);

        $channelId = null;
        $known = [];
        foreach ($pnids as $p) {
            if ($ch = Channel::findByPhoneNumberId($p)) $known[(int)$ch['id']] = true;
        }
        if (count($known) === 1) $channelId = (int)array_key_first($known);

        $st = db()->prepare('INSERT IGNORE INTO webhook_events (event_hash,channel_id,phone_number_ids,event_type,payload_json) VALUES (?,?,?,?,?)');
        $st->execute([$key, $channelId, $pnids ? mb_substr(implode(',', $pnids), 0, 255) : null, $types ? mb_substr(implode(', ', $types), 0, 255) : null, $raw]);
        if ($st->rowCount() === 1) return ['id' => (int)db()->lastInsertId(), 'duplicate' => false];

        $id = db()->prepare('SELECT id FROM webhook_events WHERE event_hash=?');
        $id->execute([$key]);
        return ['id' => (int)$id->fetchColumn(), 'duplicate' => true];
    }

    /** @return array{0:string[],1:string[]} distinct phone_number_ids and a short description of the event kinds */
    public static function summarise(array $data): array
    {
        $pnids = []; $types = [];
        foreach ($data['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $field = (string)($change['field'] ?? '?');
                $v = $change['value'] ?? [];
                if ($p = $v['metadata']['phone_number_id'] ?? null) $pnids[(string)$p] = true;
                if ($field !== 'messages') { $types[$field] = true; continue; }
                foreach ($v['messages'] ?? [] as $m) $types['message:' . ($m['type'] ?? '?')] = true;
                foreach ($v['statuses'] ?? [] as $s) $types['status:' . ($s['status'] ?? '?')] = true;
            }
        }
        return [array_keys($pnids), array_keys($types)];
    }

    /** Process one event now if it is due. Returns true when this call handled it. */
    public function processEvent(int $id): bool
    {
        if (!$this->claim($id)) return false; // another worker has it, or it is not due yet
        $st = db()->prepare('SELECT payload_json AS payload, retry_count AS attempts FROM webhook_events WHERE id=?');
        $st->execute([$id]);
        $row = $st->fetch();
        $attempts = (int)$row['attempts'];

        try {
            $data = json_decode($row['payload'], true);
            if (!is_array($data)) throw new \RuntimeException('Invalid JSON payload');
            $r = (new ConversationService())->handlePayload($data, $attempts >= 4); // last look: unknown outgoing messages were sent outside the inbox

            if ($r['deferred'] > 0 && $attempts < 4) {
                // e.g. a delivery status that raced ahead of our own "sent" bookkeeping: look again shortly
                $this->finish($id, 'pending', null, 20 * $attempts);
            } elseif ($r['known'] === 0 && $r['unknown'] > 0) {
                $this->finish($id, 'ignored', 'No connected channel matches this phone_number_id');
            } else {
                $this->finish($id, 'processed', $r['deferred'] ? "{$r['deferred']} status update(s) could not be matched to a customer and were ignored" : null);
            }
            return true;
        } catch (\Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 480);
            log_error("webhook event $id failed (attempt $attempts): $msg");
            ApiLogService::record('in', 'PROCESS', 'webhooks/whatsapp', 500, null, "event $id: $msg");
            if ($attempts >= self::MAX_ATTEMPTS) $this->finish($id, 'failed', $msg);
            else $this->finish($id, 'pending', $msg, 60 * $attempts * $attempts);
            return false;
        }
    }

    /** Process everything that is due (pending whose time has come, plus events abandoned by a crashed worker). */
    public function processPending(int $max = 200): int
    {
        $ids = db()->query(
            "SELECT id FROM webhook_events
             WHERE (processing_status='pending' AND next_attempt_at<=NOW())
                OR (processing_status='processing' AND locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . " MINUTE)
             ORDER BY id LIMIT " . (int)$max)->fetchAll(\PDO::FETCH_COLUMN);
        $n = 0;
        foreach ($ids as $id) if ($this->processEvent((int)$id)) $n++;
        return $n;
    }

    /** Put failed events back in line (e.g. after fixing a token or a bug). */
    public function retryFailed(): int
    {
        $st = db()->prepare("UPDATE webhook_events SET processing_status='pending', retry_count=0, next_attempt_at=NOW(), locked_at=NULL WHERE processing_status='failed'");
        $st->execute();
        return $st->rowCount();
    }

    public function retryOne(int $id): bool
    {
        $st = db()->prepare("UPDATE webhook_events SET processing_status='pending', retry_count=0, next_attempt_at=NOW(), locked_at=NULL WHERE id=? AND processing_status IN ('failed','ignored')");
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    /** @return array{pending:int,failed:int} */
    public static function counts(): array
    {
        $r = db()->query("SELECT SUM(processing_status IN ('pending','processing')) p, SUM(processing_status='failed') f FROM webhook_events")->fetch();
        return ['pending' => (int)$r['p'], 'failed' => (int)$r['f']];
    }

    /** Remove old events (they hold customer data): processed/ignored after $days, failed after twice that. */
    public static function purge(int $days): int
    {
        $st = db()->prepare("DELETE FROM webhook_events WHERE (processing_status IN ('processed','ignored') AND received_at < NOW() - INTERVAL ? DAY)
                                                          OR (processing_status='failed' AND received_at < NOW() - INTERVAL ? DAY)");
        $st->execute([$days, $days * 2]);
        return $st->rowCount();
    }

    // ---- internals -----------------------------------------------------------------
    /** Atomic claim: succeeds for exactly one worker. */
    private function claim(int $id): bool
    {
        $st = db()->prepare(
            "UPDATE webhook_events SET processing_status='processing', locked_at=NOW(), retry_count=retry_count+1
             WHERE id=? AND ((processing_status='pending' AND next_attempt_at<=NOW())
                          OR (processing_status='processing' AND locked_at < NOW() - INTERVAL " . self::STALE_LOCK_MINUTES . ' MINUTE))');
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    private function finish(int $id, string $status, ?string $error, int $delaySeconds = 0): void
    {
        db()->prepare("UPDATE webhook_events SET processing_status=?, error_message=?, locked_at=NULL, next_attempt_at=NOW() + INTERVAL ? SECOND,
                       processed_at=IF(? IN ('processed','ignored','failed'), NOW(), NULL) WHERE id=?")
            ->execute([$status, $error, $delaySeconds, $status, $id]);
    }
}
