<?php
namespace App\Services;

use App\Models\{Channel, Setting};

/**
 * Runs after an inbound message is stored. Automation replies are real WhatsApp messages
 * (flagged is_auto) and are only sent while the 24h window is open, which an inbound message guarantees.
 * Automation never triggers on its own output, so loops are impossible.
 */
class AutomationService
{
    /**
     * @param array $before conversation row as it was BEFORE this message: last_inbound_at, agent_id, last_auto_away_at
     */
    public static function onInbound(array $channel, int $convId, string $waId, array $before, string $type, ?string $body): void
    {
        if (Setting::get('automation_enabled') !== '1') return;
        if (N8nService::channelMode((int)$channel['id']) !== 'rules') return; // 'off' = no automation, 'ai' = n8n answers instead of the rules (default 'rules' = legacy behaviour)
        try {
            $first = empty($before['last_inbound_at']);

            if (Setting::get('auto_assign_enabled') === '1' && empty($before['agent_id'])) {
                self::autoAssign((int)$channel['id'], $convId);
            }

            $outside = !self::withinBusinessHours();
            $awayDue = $outside && Setting::get('auto_away_enabled') === '1'
                && (empty($before['last_auto_away_at']) || time() - strtotime($before['last_auto_away_at']) > 12 * 3600);

            if ($awayDue) {
                self::reply($channel, $convId, $waId, Setting::get('auto_away_text'));
                db()->prepare('UPDATE conversations SET last_auto_away_at=NOW() WHERE id=?')->execute([$convId]);
            } elseif ($first && !$outside && Setting::get('auto_welcome_enabled') === '1') {
                self::reply($channel, $convId, $waId, Setting::get('auto_welcome_text'));
            }

            if ($type === 'text' && trim((string)$body) !== '') {
                if ($rule = self::matchRule((int)$channel['id'], (string)$body)) {
                    self::reply($channel, $convId, $waId, $rule['reply']);
                }
            }
        } catch (\Throwable $e) {
            log_error("automation failed (conv $convId): " . $e->getMessage());
        }
    }

    /**
     * Time-based automation, run by cron/process_webhooks.php: flags open chats where the customer has been waiting for a human
     * reply longer than "auto_followup_hours". Idempotent (only chats not already flagged) and safe to run every minute.
     * @return int conversations newly flagged
     */
    public static function runScheduled(): int
    {
        $hours = (int)Setting::get('auto_followup_hours');
        if (Setting::get('automation_enabled') !== '1' || $hours < 1) return 0;
        $st = db()->prepare(
            "SELECT cv.id FROM conversations cv
             WHERE cv.status<>'closed' AND cv.follow_up_at IS NULL AND cv.last_inbound_at IS NOT NULL AND cv.last_inbound_at < NOW() - INTERVAL ? HOUR
               AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id=cv.id AND m.direction='out' AND m.is_auto=0 AND m.created_at >= cv.last_inbound_at)
             LIMIT 500");
        $st->execute([$hours]);
        $n = 0;
        $up = db()->prepare('UPDATE conversations SET follow_up_at=NOW(), follow_up_reason=? WHERE id=? AND follow_up_at IS NULL');
        $note = db()->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)');
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $reason = "Customer waiting over $hours hour(s) without a reply";
            $up->execute([$reason, $id]);
            if ($up->rowCount()) { $note->execute([$id, "Automatically marked for follow-up: $reason"]); $n++; }
        }
        return $n;
    }

    public static function withinBusinessHours(?int $ts = null): bool
    {
        $ts ??= time();
        $days = array_filter(array_map('intval', explode(',', Setting::get('hours_days'))));
        if (!in_array((int)date('N', $ts), $days, true)) return false;
        $now = date('H:i', $ts);
        $s = Setting::get('hours_start'); $e = Setting::get('hours_end');
        return $s <= $e ? ($now >= $s && $now < $e) : ($now >= $s || $now < $e); // supports overnight shifts
    }

    private static function matchRule(int $channelId, string $text): ?array
    {
        $st = db()->prepare('SELECT * FROM automation_rules WHERE active=1 AND (channel_id IS NULL OR channel_id=?) ORDER BY channel_id IS NULL, id');
        $st->execute([$channelId]);
        $t = mb_strtolower(trim($text));
        foreach ($st->fetchAll() as $r) {
            $k = mb_strtolower(trim($r['keyword']));
            $hit = match ($r['match_type']) {
                'exact' => $t === $k,
                'starts_with' => str_starts_with($t, $k),
                default => str_contains($t, $k),
            };
            if ($hit) return $r;
        }
        return null;
    }

    /** Give the chat to the online agent (with access to this number) who has the fewest open chats. */
    private static function autoAssign(int $channelId, int $convId): void
    {
        $st = db()->prepare(
            'SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
             LEFT JOIN agent_channels ac ON ac.user_id=u.id AND ac.channel_id=?
             LEFT JOIN conversations c ON c.assigned_agent_id=u.id AND c.status<>"closed"
             WHERE u.status="active" AND u.presence="online" AND u.last_seen_at > NOW() - INTERVAL 90 SECOND
               AND r.name IN (' . \App\Models\Permissions::sqlRoles('conversations.reply') . ')
               AND (r.name IN ("super_admin","admin") OR ac.channel_id IS NOT NULL)
             GROUP BY u.id ORDER BY COUNT(c.id), u.id LIMIT 1');
        $st->execute([$channelId]);
        if ($uid = $st->fetchColumn()) {
            ConversationService::assign($convId, (int)$uid, null, true); // assigned_by NULL = the system
        }
    }

    private static function reply(array $channel, int $convId, string $waId, string $text): void
    {
        $text = trim($text);
        if ($text === '') return;
        $pdo = db();
        $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,is_auto,sender_type)
                       SELECT id,channel_id,contact_id,"out","text",?,"pending",1,"automation" FROM conversations WHERE id=?')
            ->execute([$text, $convId]);
        $mid = (int)$pdo->lastInsertId();
        try {
            $li = $pdo->prepare('SELECT last_inbound_at FROM conversations WHERE id=?'); $li->execute([$convId]);
            $wamid = Channel::service($channel)->sendTextMessage($waId, $text, $li->fetchColumn() ?: null);
            ConversationService::markSent($mid, $wamid);
            $pdo->prepare('UPDATE conversations SET last_message_at=NOW(), last_message_preview=? WHERE id=?')
                ->execute([ConversationService::preview('text', $text), $convId]);
            AiAgentService::recordFromSource('rules', 'auto:' . $mid, ['title' => 'Automatic reply to +' . $waId, 'kind' => 'auto_reply', 'status' => 'completed', 'conversation_id' => $convId, 'output' => $text, 'duration_ms' => 0, 'refs' => [['inbox_message', $mid], ['whatsapp_message', $wamid]]]);
        } catch (\Throwable $e) {
            ConversationService::markFailed($mid, $e->getMessage());
            log_error("auto-reply failed (conv $convId): " . $e->getMessage());
            AiAgentService::recordFromSource('rules', 'auto:' . $mid, ['title' => 'Automatic reply to +' . $waId, 'kind' => 'auto_reply', 'status' => 'failed', 'conversation_id' => $convId, 'output' => $text, 'error' => $e->getMessage(), 'refs' => [['inbox_message', $mid]]]);
        }
    }
}
