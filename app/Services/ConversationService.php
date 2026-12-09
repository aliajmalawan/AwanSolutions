<?php
namespace App\Services;

use App\Models\Channel;

/**
 * Turns WhatsApp webhook payloads into contacts / conversations / messages, and holds the
 * conversation rules shared with the inbox (24-hour window, previews).
 */
class ConversationService
{
    /** Message lifecycle: pending (stored, not yet accepted by WhatsApp) → sent → delivered → read, or failed. Only webhooks move it past `sent`. */
    private const STATUS_RANK = ['failed' => 0, 'pending' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];
    private const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    // ---- webhook payload ------------------------------------------------------
    /**
     * Process EVERY entry, change, message and status in a webhook payload. One bad message never blocks the rest:
     * errors are collected and thrown at the end, and because every step is idempotent the whole event can be retried safely.
     * @return array{known:int,unknown:int,messages:int,statuses:int,templates:int,deferred:int}
     */
    public function handlePayload(array $payload, bool $finalTry = false): array
    {
        $r = ['known' => 0, 'unknown' => 0, 'messages' => 0, 'statuses' => 0, 'templates' => 0, 'deferred' => 0];
        $errors = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            $wabaId = (string)($entry['id'] ?? '');
            foreach ($entry['changes'] ?? [] as $change) {
                $field = (string)($change['field'] ?? '');
                $v = $change['value'] ?? [];
                if ($field === 'message_template_status_update') {
                    try { if ($this->handleTemplateStatus($wabaId, $v)) $r['templates']++; }
                    catch (\Throwable $e) { $errors[] = "template update: " . $e->getMessage(); }
                    continue;
                }
                if ($field === 'smb_message_echoes') { // messages a person sent from the WhatsApp Business app on the phone (coexistence numbers)
                    $ch = ($p = $v['metadata']['phone_number_id'] ?? null) ? Channel::findByPhoneNumberId((string)$p) : null;
                    if (!$ch) { $r['unknown']++; continue; }
                    $r['known']++;
                    foreach ($v['message_echoes'] ?? [] as $e) {
                        try { $this->handleEcho($ch, $e); $r['messages']++; }
                        catch (\Throwable $ex) { $errors[] = 'echo ' . ($e['id'] ?? '?') . ': ' . $ex->getMessage(); }
                    }
                    continue;
                }
                if ($field !== 'messages') continue; // other fields are stored for debugging but need no action

                // Route by metadata.phone_number_id: one endpoint serves every connected number.
                $pnid = $v['metadata']['phone_number_id'] ?? null;
                $channel = $pnid ? Channel::findByPhoneNumberId((string)$pnid) : null;
                if (!$channel) { $r['unknown']++; log_error('webhook for unknown phone_number_id ' . var_export($pnid, true)); continue; }
                $r['known']++;
                db()->prepare('UPDATE whatsapp_channels SET last_webhook_at=NOW() WHERE id=?')->execute([$channel['id']]);

                $names = [];
                foreach ($v['contacts'] ?? [] as $c) $names[$c['wa_id'] ?? ''] = $c['profile']['name'] ?? null;

                foreach ($v['messages'] ?? [] as $m) {
                    try { $this->handleInbound($channel, $m, $names[$m['from'] ?? ''] ?? null); $r['messages']++; }
                    catch (\Throwable $e) { $errors[] = 'message ' . ($m['id'] ?? '?') . ': ' . $e->getMessage(); }
                }
                foreach ($v['statuses'] ?? [] as $s) {
                    try { if ($this->handleStatus($s, $channel, $finalTry)) $r['statuses']++; else $r['deferred']++; }
                    catch (\Throwable $e) { $errors[] = 'status ' . ($s['id'] ?? '?') . ': ' . $e->getMessage(); }
                }
            }
        }
        if ($errors) throw new \RuntimeException(implode(' | ', array_slice($errors, 0, 3)) . (count($errors) > 3 ? ' (+' . (count($errors) - 3) . ' more)' : ''));
        return $r;
    }

    /** Template approval changes pushed by Meta (message_template_status_update). True when a stored template changed. */
    private function handleTemplateStatus(string $wabaId, array $v): bool
    {
        $name = (string)($v['message_template_name'] ?? '');
        $lang = (string)($v['message_template_language'] ?? '');
        $event = strtoupper((string)($v['event'] ?? ''));
        if ($wabaId === '' || $name === '' || $event === '') return false;
        $status = $event === 'REINSTATED' ? 'APPROVED' : $event; // APPROVED, REJECTED, PENDING, PAUSED, DISABLED, FLAGGED, IN_APPEAL, PENDING_DELETION, DELETED
        $st = db()->prepare('UPDATE message_templates t JOIN whatsapp_channels c ON c.id=t.channel_id SET t.status=? WHERE c.waba_id=? AND t.template_name=?' . ($lang !== '' ? ' AND t.language=?' : ''));
        $st->execute(array_merge([mb_substr($status, 0, 20), $wabaId, $name], $lang !== '' ? [$lang] : []));
        return $st->rowCount() > 0; // 0 = template not synced yet; the next sync picks it up
    }

    private function handleInbound(array $channel, array $m, ?string $profileName): void
    {
        $waId = (string)($m['from'] ?? '');
        $waMsgId = (string)($m['id'] ?? '');
        if ($waId === '' || $waMsgId === '') return;
        if ($this->messageExists($waMsgId)) return; // Meta retries deliveries

        $type = (string)($m['type'] ?? 'unknown');
        if ($type === 'reaction') return; // not shown as a message

        [$body, $mediaId, $mime, $filename] = $this->extract($m, $type);
        $ts = isset($m['timestamp']) ? date('Y-m-d H:i:s', (int)$m['timestamp']) : date('Y-m-d H:i:s');

        $contactId = $this->upsertContact($waId, $profileName);
        $convId = $this->upsertConversation((int)$channel['id'], $contactId);

        $mediaPath = null; $mediaSize = null;
        if ($mediaId && in_array($type, self::MEDIA_TYPES, true)) {
            try {
                [$bin, $dlMime] = Channel::service($channel)->downloadMedia($mediaId, MediaService::limitBytes($type));
                // content-checked, safe random name in private storage; a refused file is NOT stored
                [$mediaPath, $mime, $mediaSize] = MediaService::storeInbound($bin, $dlMime, (int)$channel['id'], $type, $filename);
            } catch (\Throwable $e) {
                log_error("inbound media not stored ($waMsgId): " . $e->getMessage());
                if ($e instanceof \RuntimeException && !($e instanceof MetaApiException)) {
                    // refused (type/size): tell the agent, and don't keep a media id that would be re-downloaded on every view
                    $body = trim((string)$body . "\n⚠ Attachment not stored: " . $e->getMessage());
                    $mediaId = null;
                }
                // otherwise (network/Meta error) the message is saved and MediaService::ensureLocal() retries when it is viewed
            }
        }
        if ($filename) $filename = MediaService::safeName($filename, (string)$mime);

        $isCmd = CommandService::isCommand($waId, $type, $body); // admin command from an allow-listed number: run it, never send it to n8n or the rules

        $bst = db()->prepare('SELECT last_inbound_at, assigned_agent_id AS agent_id, last_auto_away_at FROM conversations WHERE id=?');
        $bst->execute([$convId]);
        $before = $bst->fetch() ?: [];

        // Message + media row + conversation counters are one unit: all stored, or none (a retry then starts clean).
        $stored = db_transaction(function () use ($convId, $channel, $contactId, $waMsgId, $type, $body, $mediaId, $mime, $filename, $mediaPath, $mediaSize, $ts, $isCmd) {
            $ins = db()->prepare(
                'INSERT IGNORE INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,media_id,status,timestamp,sender_type)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $ins->execute([$convId, $channel['id'], $contactId, $waMsgId, 'in', $type, $body, $mediaId, 'received', $ts, 'customer']);
            if ($ins->rowCount() === 0) return false; // lost a race with a concurrent delivery (wamid is unique)
            $mid = (int)db()->lastInsertId();
            if ($mediaId || $mediaPath) {
                db()->prepare('INSERT INTO message_media (message_id,media_id,file_name,mime_type,file_size,storage_path) VALUES (?,?,?,?,?,?)')
                    ->execute([$mid, $mediaId, $filename ? mb_substr($filename, 0, 255) : null, $mime, $mediaSize, $mediaPath]);
            }
            db()->prepare(
                'UPDATE conversations SET unread_count=unread_count+1, last_inbound_at=?, last_message_at=?, last_message_preview=?,
                        resolved_at=IF(status="closed",NULL,resolved_at), resolved_by_user_id=IF(status="closed",NULL,resolved_by_user_id), status=IF(status="closed","open",status) WHERE id=?')
                ->execute([$ts, $ts, self::preview($type, $body), $convId]);
            if (!$isCmd) N8nService::enqueueInbound($mid); // no-op unless n8n is configured AND this channel's automation_mode is 'ai'; never throws
            return true;
        });
        if (!$stored) return;

        RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'in']);
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'channel_id' => (int)$channel['id']]);

        if ($isCmd) { CommandService::run($channel, $waId, $convId, $contactId, (string)$body); return; }
        AutomationService::onInbound($channel, $convId, $waId, $before, $type, $body);
    }

    /** @return array [body, mediaId, mime, filename] */
    private function extract(array $m, string $type): array
    {
        $body = null; $mediaId = null; $mime = null; $filename = null;
        switch ($type) {
            case 'text': $body = $m['text']['body'] ?? ''; break;
            case 'image': case 'video': case 'audio': case 'document': case 'sticker':
                $o = $m[$type] ?? [];
                $mediaId = $o['id'] ?? null; $mime = $o['mime_type'] ?? null; $body = $o['caption'] ?? null; $filename = $o['filename'] ?? null;
                break;
            case 'location':
                $l = $m['location'] ?? [];
                $body = trim(($l['name'] ?? '') . ' ' . ($l['address'] ?? '')) ?: '';
                $body = trim($body . "\nhttps://maps.google.com/?q=" . ($l['latitude'] ?? '') . ',' . ($l['longitude'] ?? ''));
                break;
            case 'contacts':
                $lines = [];
                foreach ($m['contacts'] ?? [] as $c) {
                    $phones = implode(', ', array_filter(array_map(fn($p) => $p['phone'] ?? $p['wa_id'] ?? '', $c['phones'] ?? [])));
                    $lines[] = ($c['name']['formatted_name'] ?? '?') . ($phones !== '' ? " ($phones)" : '');
                }
                $body = 'Shared contact: ' . implode('; ', $lines);
                break;
            case 'button': $body = $m['button']['text'] ?? ''; break;
            case 'interactive':
                $i = $m['interactive'] ?? [];
                $body = $i['button_reply']['title'] ?? $i['list_reply']['title'] ?? (isset($i['nfm_reply']) ? 'Submitted a form' : '');
                break;
            default: $body = null; // unsupported / system / order etc.
        }
        return [$body, $mediaId, $mime, $filename];
    }

    /**
     * Apply a sent / delivered / read / failed status.
     * @return bool false when the message is not (yet) known, so the caller can look again shortly
     *              (a status can arrive before our own send call has stored the message id)
     * When it is still unknown on the last try ($finalTry) the message was sent OUTSIDE this inbox (n8n's own WhatsApp node,
     * the WhatsApp Business app, another tool): it is recorded in the customer's chat so the thread is complete.
     */
    private function handleStatus(array $s, ?array $channel = null, bool $finalTry = false): bool
    {
        $id = $s['id'] ?? null;
        $new = $s['status'] ?? null;
        if (!$id || !isset(self::STATUS_RANK[$new])) return true; // e.g. "deleted"/"warning": nothing to show
        $st = db()->prepare('SELECT id,status FROM messages WHERE wamid=?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            if (!$finalTry || !$channel) return false;
            $this->recordExternal($channel, $s);
            return true;
        }
        $err = null; $code = null;
        if ($new === 'failed') {
            $e = $s['errors'][0] ?? [];
            $code = isset($e['code']) ? (int)$e['code'] : null; // plain-language explanation of Meta's delivery error
            $err = trim(MetaApiException::explain($code, (string)($e['title'] ?? $e['message'] ?? 'Delivery failed'), (string)($e['error_data']['details'] ?? '')) . ($code ? " (Meta error #$code)" : ''));
        }
        $when = isset($s['timestamp']) && ctype_digit((string)$s['timestamp']) ? date('Y-m-d H:i:s', (int)$s['timestamp']) : null;
        // Webhooks can arrive out of order: the history keeps every status, the message only ever moves forward
        // (e.g. never read → delivered), except to record a failure.
        $cur = self::STATUS_RANK[$row['status']] ?? 1;
        // A late "failed" must not undo a delivered/read message; anything else only moves forward.
        $advance = $new === 'failed' ? $cur <= self::STATUS_RANK['sent'] : self::STATUS_RANK[$new] > $cur;
        db_transaction(function () use ($row, $id, $new, $when, $code, $err, $advance) {
            self::logStatus((int)$row['id'], (string)$id, $new, $when, $code, $err);
            if ($advance) db()->prepare('UPDATE messages SET status=?, error_message=? WHERE id=?')->execute([$new, $err, $row['id']]);
        });
        if (!$advance) return true;
        RealtimePublisher::publish('message.status', ['message_id' => (int)$row['id'], 'status' => $new]);
        return true;
    }

    /**
     * A message sent to the customer from outside the inbox, known only from Meta's status webhook: Meta does not include the text
     * of messages another tool sent, so the thread shows that a message went out, when, and whether it was delivered / read.
     */
    private function recordExternal(array $channel, array $s): void
    {
        $wamid = (string)($s['id'] ?? ''); $to = preg_replace('/\D/', '', (string)($s['recipient_id'] ?? ''));
        if ($wamid === '' || strlen($to) < 8) return;
        $status = (string)$s['status'];
        $when = isset($s['timestamp']) && ctype_digit((string)$s['timestamp']) ? date('Y-m-d H:i:s', (int)$s['timestamp']) : date('Y-m-d H:i:s');
        $contactId = $this->upsertContact($to);
        $convId = $this->upsertConversation((int)$channel['id'], $contactId);
        $err = null;
        if ($status === 'failed') { $e = $s['errors'][0] ?? []; $err = MetaApiException::explain(isset($e['code']) ? (int)$e['code'] : null, (string)($e['title'] ?? 'Delivery failed'), (string)($e['error_data']['details'] ?? '')); }
        $pdo = db();
        $ins = $pdo->prepare('INSERT IGNORE INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,error_message,timestamp,created_at,is_auto,sender_type)
                              VALUES (?,?,?,?,"out","external",NULL,?,?,?,?,0,NULL)');
        $ins->execute([$convId, $channel['id'], $contactId, $wamid, $status, $err, $when, $when]);
        $st = $pdo->prepare('SELECT id, status FROM messages WHERE wamid=?'); $st->execute([$wamid]);
        $row = $st->fetch(); if (!$row) return;
        self::logStatus((int)$row['id'], $wamid, $status, $when);
        if ($ins->rowCount() === 0) { $this->handleStatus($s); return; } // created a moment ago by another status of the same message
        $pdo->prepare('UPDATE conversations SET last_message_at=?, last_message_preview=? WHERE id=? AND (last_message_at IS NULL OR last_message_at<=?)')
            ->execute([$when, self::preview('external', null), $convId, $when]);
        RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'out']);
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'channel_id' => (int)$channel['id']]);
    }

    /** A message a person sent from the WhatsApp Business app on the phone (Meta "smb_message_echoes"): stored with its text. */
    private function handleEcho(array $channel, array $e): void
    {
        $wamid = (string)($e['id'] ?? ''); $to = preg_replace('/\D/', '', (string)($e['to'] ?? ''));
        if ($wamid === '' || strlen($to) < 8) return;
        $type = preg_match('/^[a-z_]{2,20}$/', (string)($e['type'] ?? '')) ? (string)$e['type'] : 'text';
        $body = $type === 'text' ? (string)($e['text']['body'] ?? '') : (string)($e[$type]['caption'] ?? '');
        $when = isset($e['timestamp']) && ctype_digit((string)$e['timestamp']) ? date('Y-m-d H:i:s', (int)$e['timestamp']) : date('Y-m-d H:i:s');
        $pdo = db();
        $st = $pdo->prepare('SELECT id, message_type FROM messages WHERE wamid=?'); $st->execute([$wamid]);
        if ($cur = $st->fetch()) { // already known from its status: fill in the text now
            if ($cur['message_type'] === 'external') $pdo->prepare('UPDATE messages SET message_type=?, message_body=?, sender_type="agent" WHERE id=?')->execute([$type, $body !== '' ? $body : null, $cur['id']]);
            return;
        }
        $contactId = $this->upsertContact($to);
        $convId = $this->upsertConversation((int)$channel['id'], $contactId);
        $pdo->prepare('INSERT IGNORE INTO messages (conversation_id,channel_id,contact_id,wamid,direction,message_type,message_body,status,timestamp,created_at,is_auto,sender_type,sent_by_user_id)
                       VALUES (?,?,?,?,"out",?,?,"sent",?,?,0,"agent",NULL)')->execute([$convId, $channel['id'], $contactId, $wamid, $type, $body !== '' ? $body : null, $when, $when]);
        $st->execute([$wamid]); if ($id = $st->fetchColumn()) self::logStatus((int)$id, $wamid, 'sent', $when);
        $pdo->prepare('UPDATE conversations SET last_message_at=?, last_message_preview=? WHERE id=? AND (last_message_at IS NULL OR last_message_at<=?)')
            ->execute([$when, self::preview($type, $body), $convId, $when]);
        RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'out']);
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'channel_id' => (int)$channel['id']]);
    }

    // ---- shared helpers -------------------------------------------------------
    public function upsertContact(string $waId, ?string $name = null): int
    {
        $pdo = db();
        $pdo->prepare('INSERT INTO contacts (wa_id,name) VALUES (?,?) ON DUPLICATE KEY UPDATE name=COALESCE(NULLIF(name,""), VALUES(name)), id=LAST_INSERT_ID(id)')
            ->execute([$waId, $name]);
        return (int)$pdo->lastInsertId();
    }

    public function upsertConversation(int $channelId, int $contactId): int
    {
        $pdo = db();
        $pdo->prepare('INSERT INTO conversations (channel_id,contact_id) VALUES (?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')
            ->execute([$channelId, $contactId]);
        return (int)$pdo->lastInsertId();
    }

    /** Status history row; (wamid,status) is unique, so a replayed webhook never duplicates it. */
    public static function logStatus(int $messageId, string $wamid, string $status, ?string $when = null, ?int $code = null, ?string $details = null): void
    {
        db()->prepare('INSERT IGNORE INTO message_status_logs (message_id,wamid,status,status_timestamp,error_code,error_details) VALUES (?,?,?,?,?,?)')
            ->execute([$messageId, $wamid, $status, $when ?? date('Y-m-d H:i:s'), $code, $details !== null ? mb_substr($details, 0, 500) : null]);
    }

    /** Outbound message accepted by Meta: store its wamid + status and the history row together. */
    public static function markSent(int $messageId, string $wamid): void
    {
        db_transaction(function () use ($messageId, $wamid) {
            // a very late send call whose status was already recorded as "sent outside the inbox": keep our own message, drop the placeholder
            $x = db()->prepare('SELECT id FROM messages WHERE wamid=? AND id<>? AND message_type="external"'); $x->execute([$wamid, $messageId]);
            if ($ext = (int)$x->fetchColumn()) {
                db()->prepare('UPDATE IGNORE message_status_logs SET message_id=? WHERE message_id=?')->execute([$messageId, $ext]);
                db()->prepare('DELETE FROM messages WHERE id=?')->execute([$ext]);
            }
            db()->prepare('UPDATE messages SET wamid=?, status="sent", error_message=NULL WHERE id=?')->execute([$wamid, $messageId]);
            self::logStatus($messageId, $wamid, 'sent');
        });
    }

    public static function markFailed(int $messageId, string $error): void
    {
        // never downgrade a message that WhatsApp already confirmed
        db()->prepare('UPDATE messages SET status="failed", error_message=? WHERE id=? AND status IN ("pending","sent","failed")')->execute([mb_substr($error, 0, 2000), $messageId]);
    }

    /**
     * Assign (or unassign with null) a conversation and keep the assignment history.
     * With $onlyIfUnassigned the change is applied only when nobody holds the chat (used for auto-assign / reply-to-claim).
     */
    public static function assign(int $convId, ?int $agentId, ?int $by, bool $onlyIfUnassigned = false): bool
    {
        return (bool)db_transaction(function () use ($convId, $agentId, $by, $onlyIfUnassigned) {
            $st = db()->prepare('UPDATE conversations SET assigned_agent_id=? WHERE id=?' . ($onlyIfUnassigned ? ' AND assigned_agent_id IS NULL' : ''));
            $st->execute([$agentId, $convId]);
            if ($st->rowCount() === 0) return false;
            db()->prepare('INSERT INTO conversation_assignments (conversation_id,agent_id,assigned_by) VALUES (?,?,?)')->execute([$convId, $agentId, $by]);
            return true;
        });
    }

    private function messageExists(string $waMsgId): bool
    {
        $st = db()->prepare('SELECT 1 FROM messages WHERE wamid=?');
        $st->execute([$waMsgId]);
        return (bool)$st->fetchColumn();
    }

    /** WhatsApp only allows free-form messages within 24h of the customer's last message. */
    public static function windowOpen(?string $lastInboundAt): bool
    {
        return $lastInboundAt && (time() - strtotime($lastInboundAt)) < 24 * 3600;
    }

    public static function preview(string $type, ?string $body): string
    {
        $icons = ['image' => '📷 Photo', 'video' => '🎥 Video', 'audio' => '🎤 Audio', 'document' => '📄 Document', 'sticker' => 'Sticker', 'template' => '📋 Template'];
        if ($type === 'external') return '↗ Message sent outside the inbox';
        $b = trim((string)$body);
        if (isset($icons[$type])) return $b !== '' ? "{$icons[$type]}: " . mb_substr($b, 0, 120) : $icons[$type];
        return $b !== '' ? mb_substr($b, 0, 160) : 'Unsupported message';
    }
}
