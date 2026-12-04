<?php
namespace App\Models;

/**
 * WhatsApp message templates, synced from Meta per number (templates belong to the WABA; each channel stores its own copy).
 * Only APPROVED templates can be sent. This inbox fills BODY variables ({{1}}, {{2}}…); templates that need more than that
 * (media headers, dynamic URL buttons, header variables) are shown but flagged as "send from Meta/other tool" — Meta would reject them.
 */
class Template
{
    private const SAMPLE_TEMPLATE_NAMES = ['hello_world', 'jaspers_market_order_confirmation_v1', 'jaspers_market_plain_text_v1'];

    public const STATUS_BADGE = ['APPROVED' => 'success', 'PENDING' => 'warning', 'IN_APPEAL' => 'warning', 'REJECTED' => 'danger', 'PAUSED' => 'secondary',
        'DISABLED' => 'dark', 'FLAGGED' => 'warning', 'PENDING_DELETION' => 'dark', 'DELETED' => 'dark'];

    /** Approved templates this inbox can actually send, for one number. */
    public static function forChannel(int $channelId): array
    {
        $st = db()->prepare('SELECT id,template_name AS name,language,category,body,param_count,components_json FROM message_templates WHERE channel_id=? AND is_hidden=0 AND status="APPROVED" ORDER BY template_name, language');
        $st->execute([$channelId]);
        $out = [];
        foreach ($st->fetchAll() as $t) {
            $a = self::analyse($t['components_json']);
            if (!$a['supported']) continue;
            unset($t['components_json']);
            $out[] = $t + ['header' => $a['header'], 'footer' => $a['footer'], 'buttons' => $a['buttons']];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        $st = db()->prepare('SELECT id,channel_id,template_name AS name,language,category,status,body,param_count,components_json,is_hidden FROM message_templates WHERE id=?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * Break Meta's components down for display and decide whether this inbox can send the template.
     * @return array{header:?string,header_format:?string,footer:?string,buttons:array,supported:bool,reason:?string}
     */
    public static function analyse(?string $componentsJson): array
    {
        $r = ['header' => null, 'header_format' => null, 'footer' => null, 'buttons' => [], 'supported' => true, 'reason' => null];
        $components = $componentsJson ? (json_decode($componentsJson, true) ?: []) : [];
        foreach ($components as $c) {
            switch (strtoupper((string)($c['type'] ?? ''))) {
                case 'HEADER':
                    $fmt = strtoupper((string)($c['format'] ?? 'TEXT'));
                    $r['header_format'] = $fmt;
                    if ($fmt === 'TEXT') {
                        $r['header'] = (string)($c['text'] ?? '');
                        if (preg_match('/\{\{/', $r['header'])) { $r['supported'] = false; $r['reason'] = 'The header has a variable'; }
                    } else {
                        $r['header'] = '[' . ucfirst(strtolower($fmt)) . ' header]';
                        if (in_array($fmt, ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true)) { $r['supported'] = false; $r['reason'] = ucfirst(strtolower($fmt)) . ' header needs a file at send time'; }
                    }
                    break;
                case 'FOOTER':
                    $r['footer'] = (string)($c['text'] ?? '');
                    break;
                case 'BUTTONS':
                    foreach ($c['buttons'] ?? [] as $b) {
                        $type = strtoupper((string)($b['type'] ?? ''));
                        $r['buttons'][] = ['type' => $type, 'text' => (string)($b['text'] ?? '')];
                        if (($type === 'URL' && preg_match('/\{\{/', (string)($b['url'] ?? ''))) || in_array($type, ['COPY_CODE', 'OTP', 'FLOW', 'CATALOG', 'MPM'], true)) {
                            $r['supported'] = false; $r['reason'] = 'A button needs a dynamic value or special type';
                        }
                    }
                    break;
            }
        }
        return $r;
    }

    /** Fill {{1}}, {{2}}… for display in the thread. */
    public static function render(string $body, array $params): string
    {
        return preg_replace_callback('/\{\{(\d+)\}\}/', fn($m) => $params[(int)$m[1] - 1] ?? $m[0], $body);
    }

    /**
     * Pull a number's templates from Meta and upsert them (all statuses, so the page can show approval state).
     * Templates that no longer exist at Meta are marked DELETED so they can never be sent.
     * @return int number of templates received from Meta
     */
    public static function sync(int $channelId, ?\App\Services\WhatsAppService $service = null): int
    {
        $list = ($service ?? Channel::service($channelId))->getMessageTemplates();
        $up = db()->prepare(
            'INSERT INTO message_templates (channel_id,template_name,language,category,status,body,param_count,components_json,is_hidden) VALUES (?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE category=VALUES(category),status=VALUES(status),body=VALUES(body),param_count=VALUES(param_count),components_json=VALUES(components_json),
                 is_hidden=IF(VALUES(is_hidden)=1,1,is_hidden)');
        $seen = [];
        db_transaction(function () use ($list, $up, $channelId, &$seen) {
            foreach ($list as $t) {
                $body = '';
                foreach ($t['components'] ?? [] as $c) if (strtoupper((string)($c['type'] ?? '')) === 'BODY') $body = $c['text'] ?? '';
                preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
                $up->execute([$channelId, $t['name'], $t['language'], $t['category'] ?? null, mb_substr((string)($t['status'] ?? 'PENDING'), 0, 20), $body,
                    $m[1] ? max(array_map('intval', $m[1])) : 0, json_encode($t['components'] ?? [], JSON_UNESCAPED_UNICODE),
                    in_array((string)$t['name'], self::SAMPLE_TEMPLATE_NAMES, true) ? 1 : 0]);
                $seen[$t['name'] . '|' . $t['language']] = true;
            }
            $st = db()->prepare("SELECT id,template_name,language FROM message_templates WHERE channel_id=? AND status<>'DELETED'");
            $st->execute([$channelId]);
            $del = db()->prepare("UPDATE message_templates SET status='DELETED' WHERE id=?");
            foreach ($st->fetchAll() as $row) if (!isset($seen[$row['template_name'] . '|' . $row['language']])) $del->execute([$row['id']]);
        });
        return count($list);
    }
}
