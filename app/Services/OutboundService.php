<?php
namespace App\Services;

use App\Models\{Channel, Setting, Template};

/**
 * Sends a free-text message, or — when the 24-hour customer service window is closed — the number's
 * "after 24 hours" template with the text in its LAST body variable (WhatsApp policy: outside the window only an
 * approved template may be sent). Other variables get the contact's name. Used by n8n replies, the inbox and admin commands.
 */
final class OutboundService
{
    private static array $cache = [];

    /** @return array<int,int> channel id => template id */
    public static function fallbackMap(): array
    {
        $m = json_decode(Setting::get('wa_fallback_templates'), true);
        $out = [];
        foreach (is_array($m) ? $m : [] as $ch => $tpl) if ((int)$ch > 0 && (int)$tpl > 0) $out[(int)$ch] = (int)$tpl;
        return $out;
    }

    /** Approved, sendable templates with at least one body variable (the message goes into the last one). */
    public static function candidates(int $channelId): array
    {
        try { return array_values(array_filter(Template::forChannel($channelId), fn($t) => (int)$t['param_count'] >= 1)); }
        catch (\Throwable) { return []; }
    }

    /** The template used for this number after 24 hours, or null when none is set or it is no longer usable. */
    public static function fallbackTemplate(int $channelId): ?array
    {
        if (array_key_exists($channelId, self::$cache)) return self::$cache[$channelId];
        $id = self::fallbackMap()[$channelId] ?? 0;
        $t = null;
        try { $t = $id ? Template::find($id) : null; } catch (\Throwable) {}
        if ($t && ((int)$t['channel_id'] !== $channelId || $t['status'] !== 'APPROVED' || (int)$t['is_hidden'] !== 0
            || (int)$t['param_count'] < 1 || !Template::analyse($t['components_json'] ?? null)['supported'])) $t = null;
        return self::$cache[$channelId] = $t;
    }

    /** Template variables: the message in the last one, the contact's name in any before it (Meta forbids new lines in variables). */
    public static function params(array $tpl, string $text, ?string $name): array
    {
        $clean = fn(string $s) => trim((string)preg_replace('/ {4,}/', '   ', (string)preg_replace('/\s*[\r\n\t]+\s*/u', ' ', $s)));
        $n = max(1, (int)$tpl['param_count']);
        $who = mb_substr($clean((string)$name), 0, 60);
        $p = array_fill(0, $n, $who !== '' && !preg_match('/^\+?\d+$/', $who) ? $who : 'Customer');
        $p[$n - 1] = mb_substr($clean($text), 0, 1024);
        return $p;
    }

    /**
     * @return array{wamid:string,type:string,body:string,template:?string}
     * @throws WindowClosedException when the window is closed and no usable template is set
     */
    public static function sendText(int $channelId, string $to, string $text, ?string $lastInboundAt, ?string $name): array
    {
        $svc = Channel::service($channelId);
        if (ConversationService::windowOpen($lastInboundAt)) {
            return ['wamid' => $svc->sendTextMessage($to, $text, $lastInboundAt), 'type' => 'text', 'body' => $text, 'template' => null];
        }
        $t = self::fallbackTemplate($channelId);
        if (!$t) throw new WindowClosedException(self::closedMessage());
        $p = self::params($t, $text, $name);
        $wamid = $svc->sendTemplateMessage($to, $t['name'], $t['language'], $p, (int)$t['param_count']);
        return ['wamid' => $wamid, 'type' => 'template', 'body' => Template::render((string)$t['body'], $p), 'template' => $t['name']];
    }

    public static function closedMessage(): string
    {
        return 'The 24-hour window is closed and no "after 24 hours" template is set for this number (Integrations → WhatsApp → 24-hour rule).';
    }
}
