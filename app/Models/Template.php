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

    public const CREATE_CATEGORIES = ['UTILITY' => 'Utility (order / account updates)', 'MARKETING' => 'Marketing (offers, promotions)'];
    public const CREATE_LANGUAGES = ['en_US' => 'English (US)', 'en_GB' => 'English (UK)', 'en' => 'English', 'ur' => 'Urdu', 'ar' => 'Arabic', 'hi' => 'Hindi'];

    /**
     * Validate the "create template" form against Meta's rules and build the Graph API payload.
     * Supports what this inbox can also send: text header (no variable), body with {{1}}… variables, footer, quick-reply / static-URL / phone buttons.
     * @return array{payload:array,body:string,param_count:int,components:array}
     * @throws \InvalidArgumentException with a user-facing message
     */
    public static function buildCreatePayload(array $in): array
    {
        $bad = fn(string $m) => throw new \InvalidArgumentException($m);
        $name = trim((string)($in['name'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{0,99}$/', $name)) $bad('Template name: use only lowercase letters, numbers and underscores (must start with a letter), e.g. order_shipped.');
        $lang = (string)($in['language'] ?? '');
        if (!isset(self::CREATE_LANGUAGES[$lang])) $bad('Choose a template language.');
        $cat = strtoupper((string)($in['category'] ?? ''));
        if (!isset(self::CREATE_CATEGORIES[$cat])) $bad('Choose a category (Utility or Marketing).');

        $body = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
        if ($body === '') $bad('The message text is required.');
        if (mb_strlen($body) > 1024) $bad('The message text can be at most 1024 characters.');
        if (preg_match('/\{\{(?!\d+\}\})|\{\{\d+\}(?!\})/', $body) || preg_match('/\{\{\s*0+\s*\}\}/', $body)) $bad('Variables must look like {{1}}, {{2}} … (numbers starting at 1).');
        preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
        $nums = array_values(array_unique(array_map('intval', $m[1])));
        sort($nums);
        if ($nums !== range(1, count($nums)) && $nums) $bad('Variables must be numbered in order without gaps: {{1}}, {{2}}, {{3}} …');
        if ($nums && (preg_match('/^\s*\{\{\d+\}\}/', $body) || preg_match('/\{\{\d+\}\}\s*$/', $body))) $bad('The message cannot start or end with a variable. Add some text before the first and after the last {{n}}.');
        if (preg_match('/\{\{\d+\}\}\s*\{\{\d+\}\}/', $body)) $bad('Two variables cannot sit next to each other; put text between them.');
        if (count($nums) > 0 && mb_strlen(preg_replace('/\{\{\d+\}\}/', '', $body)) < 2 * count($nums)) $bad('Add more text around the variables (too many variables for the message length).');
        if (preg_match('/\t| {5,}|\n{5,}/', $body)) $bad('The message cannot contain tabs, 5+ blank lines or 5+ spaces in a row.');

        $components = [];
        $header = trim((string)($in['header'] ?? ''));
        if ($header !== '') {
            if (mb_strlen($header) > 60) $bad('The header can be at most 60 characters.');
            if (str_contains($header, '{{')) $bad('The header cannot contain variables here.');
            $components[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $header];
        }
        $bodyComp = ['type' => 'BODY', 'text' => $body];
        if ($nums) {
            $ex = array_values((array)($in['examples'] ?? []));
            $row = [];
            foreach ($nums as $i => $n) {
                $v = trim((string)($ex[$i] ?? ''));
                if ($v === '') $bad('Give an example value for variable {{' . $n . '}} (Meta needs a sample to review the template).');
                if (mb_strlen($v) > 100) $bad('Example values can be at most 100 characters.');
                $row[] = $v;
            }
            $bodyComp['example'] = ['body_text' => [$row]];
        }
        $components[] = $bodyComp;
        $footer = trim((string)($in['footer'] ?? ''));
        if ($footer !== '') {
            if (mb_strlen($footer) > 60) $bad('The footer can be at most 60 characters.');
            if (str_contains($footer, '{{')) $bad('The footer cannot contain variables.');
            $components[] = ['type' => 'FOOTER', 'text' => $footer];
        }

        $buttons = []; $types = (array)($in['btn_type'] ?? []); $texts = (array)($in['btn_text'] ?? []); $vals = (array)($in['btn_value'] ?? []);
        foreach ($types as $i => $t) {
            $t = strtoupper(trim((string)$t)); $tx = trim((string)($texts[$i] ?? '')); $v = trim((string)($vals[$i] ?? ''));
            if ($t === '' && $tx === '' && $v === '') continue;
            if ($tx === '' || mb_strlen($tx) > 25) $bad('Every button needs text of 1–25 characters.');
            if ($t === 'QUICK_REPLY') $buttons[] = ['type' => 'QUICK_REPLY', 'text' => $tx];
            elseif ($t === 'URL') {
                if (!preg_match('~^https://[^\s{}]+\.[^\s{}]+$~i', $v) || mb_strlen($v) > 2000) $bad('A website button needs a full https:// link (no variables).');
                $buttons[] = ['type' => 'URL', 'text' => $tx, 'url' => $v];
            } elseif ($t === 'PHONE_NUMBER') {
                $p = preg_replace('/[\s\-()]/', '', $v);
                if (!preg_match('/^\+?\d{7,15}$/', $p)) $bad('A call button needs a phone number with country code, e.g. +923001234567.');
                $buttons[] = ['type' => 'PHONE_NUMBER', 'text' => $tx, 'phone_number' => str_starts_with($p, '+') ? $p : '+' . $p];
            } else $bad('Unknown button type.');
        }
        if (count($buttons) > 10) $bad('At most 10 buttons.');
        $kinds = array_count_values(array_column($buttons, 'type'));
        if (($kinds['URL'] ?? 0) > 2) $bad('At most 2 website buttons.');
        if (($kinds['PHONE_NUMBER'] ?? 0) > 1) $bad('At most 1 call button.');
        if ($buttons) $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];

        return ['payload' => ['name' => $name, 'language' => $lang, 'category' => $cat, 'components' => $components], 'body' => $body, 'param_count' => count($nums), 'components' => $components];
    }

    /** Store a just-submitted template locally (status as returned by Meta, normally PENDING) so it shows up before the next sync. */
    public static function saveSubmitted(int $channelId, array $built, string $status, ?string $category): void
    {
        $p = $built['payload'];
        db()->prepare(
            'INSERT INTO message_templates (channel_id,template_name,language,category,status,body,param_count,components_json,is_hidden) VALUES (?,?,?,?,?,?,?,?,0)
             ON DUPLICATE KEY UPDATE category=VALUES(category),status=VALUES(status),body=VALUES(body),param_count=VALUES(param_count),components_json=VALUES(components_json),is_hidden=0'
        )->execute([$channelId, $p['name'], $p['language'], $category ?: $p['category'], mb_substr($status ?: 'PENDING', 0, 20), $built['body'], $built['param_count'],
            json_encode($built['components'], JSON_UNESCAPED_UNICODE)]);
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
