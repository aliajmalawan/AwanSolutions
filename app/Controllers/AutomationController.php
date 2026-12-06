<?php
namespace App\Controllers;

use App\Models\{Channel, Setting};
use App\Services\AuditService;

/** Admin-only: auto-replies, business hours, auto-assignment and keyword rules. */
class AutomationController
{
    public function index(): void
    {
        $rules = db()->query('SELECT r.*, c.channel_name FROM automation_rules r LEFT JOIN whatsapp_channels c ON c.id=r.channel_id ORDER BY r.id DESC')->fetchAll();
        view('automation/index', [
            'title' => 'Automation Settings', 'active' => 'automation',
            's' => Setting::all(), 'rules' => $rules, 'channels' => Channel::all(),
            'openNow' => \App\Services\AutomationService::withinBusinessHours(),
            'aiOn' => \App\Services\N8nService::aiSwitchOn(), 'aiReady' => \App\Services\N8nService::configured(),
        ]);
    }

    public function save(): void
    {
        $time = fn($v, $d) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) ? $v : $d;
        $days = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['days'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
        sort($days);
        $welcome = trim((string)input('auto_welcome_text'));
        $away = trim((string)input('auto_away_text'));
        $on = fn($k) => input($k) ? '1' : '0';

        if (($on('auto_welcome_enabled') === '1' && $welcome === '') || ($on('auto_away_enabled') === '1' && $away === '')) {
            flash('danger', 'Enter the message text for each auto-reply you enable.');
            redirect('/automation');
        }
        Setting::set([
            'automation_enabled' => $on('automation_enabled'), 'auto_followup_hours' => (string)max(0, min(720, (int)input('auto_followup_hours'))),
            'auto_welcome_enabled' => $on('auto_welcome_enabled'), 'auto_welcome_text' => mb_substr($welcome, 0, 1000),
            'auto_away_enabled' => $on('auto_away_enabled'), 'auto_away_text' => mb_substr($away, 0, 1000),
            'auto_assign_enabled' => $on('auto_assign_enabled'),
            'agent_see_unassigned' => $on('agent_see_unassigned'),
        ]);
        AuditService::log('automation.settings', 'settings', null, 'welcome=' . $on('auto_welcome_enabled') . ' away=' . $on('auto_away_enabled') . ' assign=' . $on('auto_assign_enabled'));
        flash('success', 'Automation settings saved.');
        redirect('/automation');
    }

    /** The AI (n8n) master switch: one click turns the AI auto-reply off for every chat, or back on for every chat. */
    public function aiSwitch(): void
    {
        $on = input('enabled') === '1';
        Setting::set(['ai_auto_reply_enabled' => $on ? '1' : '0']);
        AuditService::log('automation.ai_switch', 'settings', null, $on ? 'AI auto-replies switched ON for all chats' : 'AI auto-replies switched OFF for all chats');
        flash($on ? 'success' : 'warning', $on ? 'AI auto-replies are ON: the AI answers every eligible chat again (chats a human took over stay paused until resumed).'
                                              : 'AI auto-replies are OFF for all chats. Customers will not get AI answers until you switch it back on.');
        redirect('/automation');
    }

    public function ruleStore(): void
    {
        $kw = trim((string)input('keyword'));
        $reply = trim((string)input('reply'));
        $type = in_array(input('match_type'), ['contains', 'exact', 'starts_with'], true) ? input('match_type') : 'contains';
        $ch = (int)input('channel_id') ?: null;
        if ($kw === '' || $reply === '') { flash('danger', 'Keyword and reply are both required.'); redirect('/automation'); }
        if ($ch && !Channel::find($ch)) { flash('danger', 'Unknown number.'); redirect('/automation'); }
        db()->prepare('INSERT INTO automation_rules (channel_id,match_type,keyword,reply) VALUES (?,?,?,?)')
            ->execute([$ch, $type, mb_substr($kw, 0, 190), mb_substr($reply, 0, 1000)]);
        AuditService::log('automation.rule.create', 'rule', (int)db()->lastInsertId(), "$type: $kw");
        flash('success', 'Rule added.');
        redirect('/automation');
    }

    public function ruleToggle(): void
    {
        $id = (int)input('id');
        db()->prepare('UPDATE automation_rules SET active = 1 - active WHERE id=?')->execute([$id]);
        AuditService::log('automation.rule.toggle', 'rule', $id);
        redirect('/automation');
    }

    public function ruleDelete(): void
    {
        $id = (int)input('id');
        db()->prepare('DELETE FROM automation_rules WHERE id=?')->execute([$id]);
        AuditService::log('automation.rule.delete', 'rule', $id);
        flash('success', 'Rule deleted.');
        redirect('/automation');
    }
}
