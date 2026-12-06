<?php
namespace App\Controllers;

use App\Models\Channel;
use App\Models\Template;
use App\Services\AuditService;

/** Message templates: create/submit them to Meta here (or in Business Manager), fetch their approval status, browse and send approved ones. */
class TemplateController
{
    public function index(): void
    {
        $channels = Channel::all(allowed_channel_ids());
        $ids = array_map('intval', array_column($channels, 'id'));
        $f = [
            'channel_id' => (int)input('channel_id', 0), 'status' => strtoupper((string)input('status', '')),
            'language' => (string)input('language', ''), 'category' => strtoupper((string)input('category', '')), 'q' => trim((string)input('q', '')),
        ];
        $templates = []; $facets = ['language' => [], 'category' => [], 'status' => []];
        if ($ids) {
            $in = implode(',', $ids);
            foreach (['language', 'category', 'status'] as $col) {
                $facets[$col] = db()->query("
                    SELECT DISTINCT t.$col
                    FROM message_templates t
                    WHERE t.channel_id IN ($in)
                      AND t.is_hidden = 0
                      AND t.status <> 'DELETED'
                      AND t.$col IS NOT NULL
                      AND t.$col <> ''
                    ORDER BY t.$col
                ")->fetchAll(\PDO::FETCH_COLUMN);
            }
            $where = ["t.channel_id IN ($in)", 't.is_hidden = 0']; $args = [];
            if ($f['channel_id'] && in_array($f['channel_id'], $ids, true)) { $where[] = 't.channel_id=?'; $args[] = $f['channel_id']; }
            if ($f['status'] !== '') { $where[] = 't.status=?'; $args[] = $f['status']; }
            if ($f['language'] !== '') { $where[] = 't.language=?'; $args[] = $f['language']; }
            if ($f['category'] !== '') { $where[] = 't.category=?'; $args[] = $f['category']; }
            if ($f['q'] !== '') { $where[] = '(t.template_name LIKE ? OR t.body LIKE ?)'; $like = '%' . addcslashes($f['q'], '%_\\') . '%'; array_push($args, $like, $like); }
            $st = db()->prepare('SELECT t.id,t.channel_id,t.template_name AS name,t.language,t.category,t.status,t.body,t.param_count,t.components_json,t.updated_at,
                                        c.channel_name, c.color, c.is_active
                                 FROM message_templates t JOIN whatsapp_channels c ON c.id=t.channel_id
                                 WHERE ' . implode(' AND ', $where) . ' ORDER BY c.channel_name, t.template_name, t.language');
            $st->execute($args);
            foreach ($st->fetchAll() as $t) {
                $a = Template::analyse($t['components_json']);
                unset($t['components_json']);
                $templates[] = $t + ['header' => $a['header'], 'footer' => $a['footer'], 'buttons' => $a['buttons'], 'supported' => $a['supported'], 'reason' => $a['reason']];
            }
        }
        view('templates/index', ['title' => 'Templates', 'active' => 'templates', 'channels' => $channels, 'templates' => $templates, 'f' => $f, 'facets' => $facets]);
    }

    /** Submit a new template to Meta (for the WABA of the chosen number). Meta reviews it; press "Fetch from Meta" later to see Approved / Rejected. */
    public function store(): void
    {
        $channelId = (int)input('channel_id');
        $allowed = allowed_channel_ids();
        if ($allowed !== null && !in_array($channelId, $allowed, true)) abort(403);
        $ch = Channel::find($channelId);
        $_SESSION['_tpl_old'] = array_intersect_key($_POST, array_flip(['channel_id', 'name', 'language', 'category', 'header', 'body', 'footer', 'examples', 'btn_type', 'btn_text', 'btn_value']));
        if (!$ch || ($ch['status'] ?? '') !== 'active' || !(int)($ch['is_active'] ?? 1)) { flash('danger', 'Choose an active WhatsApp number.'); redirect('/templates?new=1'); }
        if (empty($ch['waba_id'])) { flash('danger', 'This number has no WhatsApp Business Account ID. Add it on the Channels page first.'); redirect('/templates?new=1'); }
        $wait = 0;
        if (!rate_limit('tpl-create:' . (auth_user()['id'] ?? 0), 10, 3600, $wait)) { flash('danger', "Too many template submissions. Try again in $wait seconds."); redirect('/templates?new=1'); }
        try {
            $built = Template::buildCreatePayload($_POST);
        } catch (\InvalidArgumentException $e) { flash('danger', $e->getMessage()); redirect('/templates?new=1'); }
        $exists = db()->prepare("SELECT status FROM message_templates WHERE channel_id=? AND template_name=? AND language=? AND status NOT IN ('DELETED','REJECTED')");
        $exists->execute([$channelId, $built['payload']['name'], $built['payload']['language']]);
        if ($exists->fetchColumn()) { flash('danger', 'A template with this name and language already exists for this number.'); redirect('/templates?new=1'); }
        try {
            $res = Channel::service($ch)->createMessageTemplate($built['payload']);
        } catch (\Throwable $e) { flash('danger', 'WhatsApp did not accept the template — ' . $e->getMessage()); redirect('/templates?new=1'); }
        Template::saveSubmitted($channelId, $built, $res['status'], $res['category']);
        unset($_SESSION['_tpl_old']);
        AuditService::log('template.create', 'channel', $channelId, $built['payload']['name'] . ' (' . $built['payload']['language'] . ') → ' . $res['status']);
        flash('success', 'Template “' . $built['payload']['name'] . '” was sent to WhatsApp for review (status: ' . ucwords(strtolower($res['status'])) . '). Approval usually takes minutes to a day — press “Fetch from Meta” to update the status.');
        redirect('/templates');
    }

    /** Fetch templates from Meta for one number, or for every number the user may manage ("all"). */
    public function sync(): void
    {
        $allowed = allowed_channel_ids();
        $raw = input('channel_id');
        $targets = $raw === 'all'
            ? array_map(fn($c) => (int)$c['id'], array_filter(Channel::all($allowed), fn($c) => $c['status'] === 'active'))
            : [(int)$raw];
        foreach ($targets as $channelId) {
            if ($allowed !== null && !in_array($channelId, $allowed, true)) abort(403);
        }
        // Several numbers can share one WABA (and therefore the same templates): sync each WABA once, then copy is unnecessary because
        // every channel keeps its own rows; Meta returns the same list for each.
        $ok = 0; $errors = [];
        foreach ($targets as $channelId) {
            $ch = Channel::find($channelId);
            try {
                $n = Template::sync($channelId);
                AuditService::log('template.sync', 'channel', $channelId, "$n templates");
                $ok++;
                if (count($targets) === 1) flash('success', "Fetched $n template(s) from WhatsApp for “{$ch['name']}”.");
            } catch (\Throwable $e) {
                $errors[] = ($ch['name'] ?? "#$channelId") . ': ' . $e->getMessage();
            }
        }
        if (count($targets) > 1 && $ok) flash('success', "Templates synced for $ok number(s).");
        foreach ($errors as $e) flash('danger', 'Sync failed — ' . $e);
        if (!$targets) flash('warning', 'No active number to sync.');
        redirect('/templates');
    }
}
