<?php
namespace App\Services;

use App\Models\{Channel, Setting};

/**
 * Admin commands sent from an allow-listed personal WhatsApp number to a business number:
 *   #send 923001234567 Your message   → sends the message to that customer (template after 24 hours)
 *   #help                             → usage
 * The webhook is signed by Meta (App Secret), so the sender number cannot be forged. Commands never reach n8n or the rules.
 */
final class CommandService
{
    /** @return string[] digits-only admin numbers */
    public static function admins(): array
    {
        $list = preg_split('/[,;\r\n]+/', Setting::get('wa_command_numbers')) ?: [];
        return array_values(array_unique(array_filter(array_map(fn($s) => (string)preg_replace('/\D/', '', $s), $list), fn($s) => strlen($s) >= 8 && strlen($s) <= 15)));
    }

    public static function isCommand(string $from, string $type, ?string $body): bool
    {
        return $type === 'text' && $body !== null && preg_match('/^\s*[#\/](send|help)\b/i', $body) === 1
            && in_array((string)preg_replace('/\D/', '', $from), self::admins(), true);
    }

    /** Runs the command and answers the admin on WhatsApp. Never throws. */
    public static function run(array $channel, string $from, int $adminConvId, int $adminContactId, string $body): void
    {
        try { $reply = self::execute($channel, $from, $body); }
        catch (\Throwable $e) {
            $reply = '✗ Not sent: ' . mb_substr(redact_secrets($e->getMessage()), 0, 300);
            log_error('whatsapp command failed: ' . redact_secrets($e->getMessage()));
        }
        try {
            $pdo = db();
            $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,is_auto,sender_type) VALUES (?,?,?,?,?,?,?,1,?)')
                ->execute([$adminConvId, $channel['id'], $adminContactId, 'out', 'text', $reply, 'pending', 'automation']);
            $mid = (int)$pdo->lastInsertId();
            try { ConversationService::markSent($mid, Channel::service($channel)->sendTextMessage($from, $reply, date('Y-m-d H:i:s'))); }
            catch (\Throwable $e) { ConversationService::markFailed($mid, $e->getMessage()); }
            RealtimePublisher::publish("conversation.$adminConvId", ['event' => 'message.created', 'direction' => 'out']);
        } catch (\Throwable $e) { log_error('whatsapp command reply failed: ' . $e->getMessage()); }
    }

    private static function execute(array $channel, string $from, string $body): string
    {
        if (preg_match('/^\s*[#\/]help\b/i', $body)) {
            return "Commands:\n#send 923001234567 Your message\n\nThe message goes to that number from \"" . ($channel["name"] ?? "this number") . "\". After 24 hours without a reply from the customer it is sent with your approved template.";
        }
        if (!preg_match('/^\s*[#\/]send\s+(\+?[\d\-]{8,20})\s+(.+)$/isu', $body, $m)) return "✗ Format: #send 923001234567 Your message";
        if (!rate_limit('wa-cmd:' . preg_replace('/\D/', '', $from), 20, 60)) return '✗ Too many commands. Wait a minute and try again.';
        $to = (string)preg_replace('/\D/', '', $m[1]);
        if (strlen($to) < 8 || strlen($to) > 15) return '✗ Write the number in international format, e.g. 923001234567';
        if ($to === preg_replace('/\D/', '', $from)) return '✗ That is your own number.';
        $text = trim($m[2]);
        if (mb_strlen($text) > 4096) return '✗ The message is too long (max 4096 characters).';

        $svc = new ConversationService();
        $contactId = $svc->upsertContact($to, null);
        $convId = $svc->upsertConversation((int)$channel['id'], $contactId);
        $st = db()->prepare('SELECT cv.last_inbound_at, ct.name FROM conversations cv JOIN contacts ct ON ct.id=cv.contact_id WHERE cv.id=?');
        $st->execute([$convId]);
        $conv = $st->fetch() ?: [];

        $pdo = db();
        $pdo->prepare('INSERT INTO messages (conversation_id,channel_id,contact_id,direction,message_type,message_body,status,is_auto,sender_type) VALUES (?,?,?,?,?,?,?,0,?)')
            ->execute([$convId, $channel['id'], $contactId, 'out', 'text', $text, 'pending', 'agent']);
        $mid = (int)$pdo->lastInsertId();
        try {
            $out = OutboundService::sendText((int)$channel['id'], $to, $text, $conv['last_inbound_at'] ?? null, $conv['name'] ?? null);
        } catch (\Throwable $e) {
            ConversationService::markFailed($mid, $e->getMessage());
            RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'out']);
            throw $e;
        }
        ConversationService::markSent($mid, $out['wamid']);
        if ($out['type'] === 'template') $pdo->prepare('UPDATE messages SET message_type="template", message_body=? WHERE id=?')->execute([$out['body'], $mid]);
        $pdo->prepare('UPDATE conversations SET last_message_at=NOW(), last_message_preview=? WHERE id=?')->execute([ConversationService::preview($out['type'], $out['body']), $convId]);
        RealtimePublisher::publish("conversation.$convId", ['event' => 'message.created', 'direction' => 'out']);
        RealtimePublisher::publish('inbox', ['conversation_id' => $convId, 'channel_id' => (int)$channel['id']]);
        AuditService::log('whatsapp.command_send', 'conversation', $convId, "WhatsApp command from +$from sent to +$to" . ($out['template'] ? " as template {$out['template']}" : ''));
        return "✓ Sent to +$to" . ($out['template'] ? " using the template \"{$out['template']}\" (the 24-hour window was closed)." : '.');
    }
}
