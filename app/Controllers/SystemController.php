<?php
namespace App\Controllers;

use App\Models\Setting;
use App\Services\{AuditService, WebhookService};

/** Admin-only: general settings plus a live health check of the installation. */
class SystemController
{
    public function index(): void
    {
        view('system/index', ['title' => 'System Settings', 'active' => 'system', 's' => Setting::all(), 'health' => $this->health(),
            'channels' => array_values(array_filter(\App\Models\Channel::all(), fn($c) => $c['status'] === 'active')), 'hasLogo' => \App\Services\BrandingService::path() !== null]);
    }

    public function save(): void
    {
        $fail = function (string $m): never { flash('danger', $m); redirect('/system'); };
        $on = fn($k) => input($k) ? '1' : '0';
        $time = fn($v, $d) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) ? (string)$v : $d;

        $name = trim((string)input('company_name'));
        $email = trim((string)input('support_email'));
        if ($name === '') $fail('Company name is required.');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $fail('Invalid support email.');
        $tz = (string)input('timezone');
        if (!in_array($tz, timezone_identifiers_list(), true)) $fail('Choose a valid time zone.');
        $df = (string)input('date_format'); $tf = (string)input('time_format');
        if (!isset(Setting::DATE_FORMATS[$df]) || !isset(Setting::TIME_FORMATS[$tf])) $fail('Choose a valid date / time format.');
        $refresh = (int)input('refresh_interval');
        if ($refresh < 2 || $refresh > 60) $fail('Refresh interval must be between 2 and 60 seconds.');

        $limits = [];
        foreach (Setting::UPLOAD_MAX_MB as $kind => $cap) {
            $v = (int)input('upload_limit_' . $kind);
            if ($v < 1 || $v > $cap) $fail("The $kind upload limit must be between 1 and $cap MB (WhatsApp's maximum).");
            $limits['upload_limit_' . $kind] = (string)$v;
        }

        $channelId = (int)input('default_channel_id');
        if ($channelId) {
            $ch = \App\Models\Channel::find($channelId);
            if (!$ch || ($ch['status'] ?? '') !== 'active') $fail('The default channel must be an active number.');
        }

        $days = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['days'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
        sort($days);

        // logo (validated and re-encoded; failure keeps everything else unsaved so the user can fix it)
        $logoNote = '';
        $file = $_FILES['company_logo'] ?? null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try { \App\Services\BrandingService::store($file); $logoNote = ' logo updated.'; }
            catch (\RuntimeException $e) { $fail($e->getMessage()); }
        } elseif (input('remove_logo')) { \App\Services\BrandingService::remove(); $logoNote = ' logo removed.'; }

        Setting::set($limits + [
            'company_name' => mb_substr($name, 0, 100), 'support_email' => $email,
            'timezone' => $tz, 'date_format' => $df, 'time_format' => $tf, 'refresh_interval' => (string)$refresh,
            'auto_close_days' => (string)max(0, min(365, (int)input('auto_close_days'))),
            'log_retention_days' => (string)max(7, min(3650, (int)input('log_retention_days'))),
            'hours_start' => $time(input('hours_start'), '09:00'), 'hours_end' => $time(input('hours_end'), '18:00'), 'hours_days' => implode(',', $days),
            'notify_sound' => $on('notify_sound'), 'notify_desktop' => $on('notify_desktop'), 'notify_title_count' => $on('notify_title_count'),
        ]);
        if ($channelId && \App\Models\Channel::setDefault($channelId)) AuditService::log('channel.default', 'channel', $channelId, 'via system settings');
        AuditService::log('system.settings', 'settings', null, 'general settings updated' . $logoNote);
        flash('success', 'System settings saved.' . ($logoNote ? ' (' . trim($logoNote, ' .') . ')' : ''));
        redirect('/system');
    }

    /** Public (the login page shows it): serves the company logo; the file name is validated, never taken from the request. */
    public function logo(): void
    {
        $p = \App\Services\BrandingService::path();
        if (!$p) { http_response_code(404); exit; }
        header('Content-Type: image/png');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        header('Cache-Control: public, max-age=86400');
        header('Content-Length: ' . filesize($p));
        readfile($p); exit;
    }
    public function retryFailed(): void
    {
        $svc = new WebhookService();
        $n = $svc->retryFailed();
        $done = $svc->processPending();
        AuditService::log('system.retry_failed', 'queue', null, "requeued $n, processed $done");
        flash($n ? 'success' : 'info', $n ? "Requeued $n payload(s); $done processed." : 'No failed payloads to retry.');
        redirect('/system');
    }

    private function health(): array
    {
        $checks = [];
        $add = function (string $label, string $state, string $detail) use (&$checks) { $checks[] = compact('label', 'state', 'detail'); };

        $add('PHP version', version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'bad', PHP_VERSION);
        $missing = array_filter(['curl', 'pdo_mysql', 'openssl', 'mbstring', 'fileinfo', 'json'], fn($x) => !extension_loaded($x));
        $add('PHP extensions', $missing ? 'bad' : 'ok', $missing ? 'Missing: ' . implode(', ', $missing) : 'curl, pdo_mysql, openssl, mbstring, fileinfo, json');
        $add('Database', 'ok', (str_contains($v = (string)db()->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') ? 'MariaDB ' : 'MySQL ') . $v);
        foreach (['media', 'logs'] as $d) {
            $p = __DIR__ . "/../../storage/$d";
            $add("storage/$d writable", is_writable($p) ? 'ok' : 'bad', is_writable($p) ? 'Yes' : 'Not writable');
        }
        $add('META_APP_SECRET', env('META_APP_SECRET') ? 'ok' : 'bad', env('META_APP_SECRET') ? 'Set' : 'Missing — every webhook is rejected');
        $add('WEBHOOK_VERIFY_TOKEN', env('WEBHOOK_VERIFY_TOKEN') ? 'ok' : 'bad', env('WEBHOOK_VERIFY_TOKEN') ? 'Set' : 'Missing — Meta cannot verify the webhook');
        $weak = strlen((string)env('APP_KEY')) < 32 || str_starts_with((string)env('APP_KEY'), 'change-me');
        $add('APP_KEY', $weak ? 'bad' : 'ok', $weak ? 'Weak or default — tokens are poorly protected' : 'Strong');
        $add('APP_DEBUG', env('APP_DEBUG') === 'true' ? 'warn' : 'ok', env('APP_DEBUG') === 'true' ? 'On — turn off in production' : 'Off');
        $https = is_https();
        $add('HTTPS', $https ? 'ok' : 'warn', $https ? 'HTTPS enabled' : 'Not HTTPS — Meta requires HTTPS for the webhook');

        ['pending' => $pending, 'failed' => $failed] = WebhookService::counts();
        $add('Webhook events', $failed ? 'bad' : ($pending > 20 ? 'warn' : 'ok'), "$pending pending, $failed failed");
        try { // n8n integration: connected / active / what is wrong (never contacts n8n, never shows secrets)
            $n8n = \App\Services\N8nService::status();
            $add('n8n integration', $n8n['state'], $n8n['headline']);
            foreach ($n8n['rows'] as [$l, $st, $d]) $add('— ' . $l, $st, $d);
            foreach ($n8n['issues'] as $i) $add('— To fix', 'warn', $i);
        } catch (\Throwable $e) { $add('n8n integration', 'warn', 'Status unavailable: ' . redact_secrets($e->getMessage())); }
        $last = db()->query("SELECT created_at, http_status FROM api_logs WHERE direction='in' ORDER BY id DESC LIMIT 1")->fetch();
        $add('Last webhook received', $last ? ($last['http_status'] == 200 ? 'ok' : 'warn') : 'warn', $last ? $last['created_at'] . " (HTTP {$last['http_status']})" : 'Never');
        $cron = @file_get_contents(__DIR__ . '/../../storage/logs/cron_last.txt');
        $add('Cron worker', $cron && time() - (int)$cron < 900 ? 'ok' : 'warn', $cron ? 'Last run ' . date('Y-m-d H:i:s', (int)$cron) : 'Never ran — schedule cron/process_webhooks.php and cron/maintenance.php');
        return ['checks' => $checks, 'failed' => $failed];
    }
}
