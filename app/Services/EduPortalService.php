<?php
namespace App\Services;

use App\Models\Setting;

/**
 * EduPortal REST API client + lead sync (Integrations → EduPortal).
 *
 * - The API key lives ONLY in the `settings` table, encrypted with EncryptionService (APP_KEY). It is never rendered, logged or put in a URL;
 *   it is sent solely as the Authorization: Bearer header. Log rows carry the method, path and HTTP status only.
 * - The base URL must be https (http only when APP_ENV=testing), carry no credentials, and may not resolve to a private/loopback address (SSRF).
 * - Leads become ordinary rows in the existing `contacts` table (ConversationService::upsertContact, keyed by wa_id, so a lead can never duplicate a
 *   contact). Lead details go into a marked block inside contacts.notes; whatever the team wrote there is left untouched. No conversation is created.
 */
class EduPortalService
{
    public const PER_PAGE = 100;
    public const MAX_PAGES = 50;          // 5,000 leads per run; the next run continues from the cursor
    public const AUTO_EVERY = 300;        // seconds between automatic syncs (the cron worker runs every minute)

    // ---- configuration ---------------------------------------------------------------------------------------------------
    public static function name(): string { return Setting::get('eduportal_name') ?: 'EduPortal'; }
    public static function baseUrl(): string { return rtrim(Setting::get('eduportal_base_url'), '/'); }
    public static function hasKey(): bool { return Setting::get('eduportal_key_enc') !== ''; }
    public static function keyHint(): string { return Setting::get('eduportal_key_hint'); }
    public static function configured(): bool { return self::baseUrl() !== '' && self::hasKey(); }
    public static function autoSync(): bool { return Setting::get('eduportal_auto_sync') === '1'; }

    private static function apiKey(): ?string
    {
        $enc = Setting::get('eduportal_key_enc');
        return $enc !== '' ? EncryptionService::decrypt($enc) : null;
    }

    public static function storeKey(string $key): void
    {
        Setting::set(['eduportal_key_enc' => EncryptionService::encrypt($key), 'eduportal_key_hint' => substr($key, -4)]);
    }

    public static function validKeyFormat(string $key): bool { return EduPortalClient::validKeyFormat($key); }

    /** @throws \InvalidArgumentException with a user-facing message */
    public static function validateBaseUrl(string $url): string { return EduPortalClient::validateBaseUrl($url, self::testing()); }

    private static function testing(): bool { return env('APP_ENV') === 'testing'; }

    /**
     * The connector, built from the saved settings (or the unsaved $url / $key typed in the form).
     * Every HTTP exchange is written to API Logs as method + path + status only; the key never reaches a log line.
     * @throws \InvalidArgumentException|EduPortalException
     */
    public static function client(?string $url = null, ?string $key = null): EduPortalClient
    {
        $key ??= self::apiKey();
        if (!$key) throw new EduPortalException('No API key is saved. Enter the key and press Save Configuration.');
        return new EduPortalClient($url ?? self::baseUrl(), $key, [
            'allow_http' => self::testing(), 'max_wait' => 10,
            'logger' => fn(string $m, string $path, ?int $status, int $ms, ?string $err) => ApiLogService::record('out', $m, 'eduportal ' . $path, $status, $ms, $err),
        ]);
    }

    // ---- connection test -------------------------------------------------------------------------------------------------
    /**
     * GET /me. With $url/$key the posted (unsaved) values are tested and nothing is persisted; otherwise the saved configuration is tested and the
     * status shown on the page is updated.
     * @return array{ok:bool,message:string}
     */
    public static function test(?string $url = null, ?string $key = null): array
    {
        $persist = $url === null && $key === null;
        try {
            $me = self::client($url, $key)->me();
            $label = trim((string)($me['name'] ?? ''));
            $msg = 'Connected' . ($label !== '' ? ' — key “' . mb_substr($label, 0, 60) . '”' : '') . (!empty($me['expires_at']) ? ', expires ' . mb_substr((string)$me['expires_at'], 0, 10) : '')
                 . (!empty($me['rate_limit_per_minute']) ? ', ' . (int)$me['rate_limit_per_minute'] . ' requests/min' : '') . '.';
            $perms = $me['permissions'] ?? null;
            if (is_array($perms) && empty($perms['leads']['read'])) {
                $res = ['ok' => false, 'message' => 'The key works but has no “Leads: read” permission, so leads cannot be synced. Create the key with the Unified Inbox preset.'];
            } elseif (($me['status'] ?? 'active') !== 'active') {
                $res = ['ok' => false, 'message' => 'The key is ' . mb_substr((string)$me['status'], 0, 20) . '.'];
            } else {
                $res = ['ok' => true, 'message' => $msg];
            }
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'message' => $e->getMessage()];
        }
        if ($persist) {
            Setting::set(['eduportal_status' => $res['ok'] ? 'connected' : 'error', 'eduportal_status_msg' => mb_substr($res['message'], 0, 300), 'eduportal_checked_at' => date('Y-m-d H:i:s')]);
        }
        return $res;
    }

    // ---- lead sync -------------------------------------------------------------------------------------------------------
    /**
     * $full = initial synchronization: the resumable, paginated import (EduPortalImportService) run to completion — it continues an unfinished
     * import instead of starting a second one. Otherwise an incremental sync of what changed since the cursor. Both are recorded in the sync history.
     * @return array{ok:bool,message:string,created:int,linked:int,updated:int,unchanged:int,skipped:int,conflict:int,failed:int}
     */
    public static function syncLeads(bool $full, ?int $userId = null): array
    {
        $out = ['ok' => false, 'message' => '', 'created' => 0, 'linked' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
        if (!self::configured()) { $out['message'] = 'EduPortal is not connected yet.'; return $out; }
        if (!EduPortalImportService::acquire()) { $out['message'] = 'A sync is already running. Try again in a minute.'; return $out; }
        try {
            if (!$full) return EduPortalImportService::incremental($userId);
            $run = EduPortalImportService::drive(EduPortalImportService::start($userId), 110);
            $v = EduPortalImportService::view($run);
            $out = ['ok' => $v['status'] === 'completed', 'created' => $v['created'], 'linked' => $v['linked'], 'updated' => $v['updated'], 'unchanged' => $v['unchanged'],
                    'skipped' => $v['skipped'], 'conflict' => $v['conflicts'], 'failed' => $v['failed'], 'message' => ''];
            $out['message'] = $out['ok']
                ? EduPortalImportService::summary('Full sync', $v['created'], $v['linked'], $v['updated'], $v['unchanged'], $v['skipped'], $v['conflicts'], $v['failed'])
                : 'Import ' . ($v['status'] === 'running' ? 'is still running' : $v['status']) . ' at page ' . $v['page'] . ' (' . $v['fetched'] . ' leads so far)'
                  . ($v['error'] ? ': ' . $v['error'] : '') . '. Open Integrations → EduPortal and press Resume to continue.';
            return $out;
        } finally {
            EduPortalImportService::release();
        }
    }

    /** Called by the cron worker every minute: continues an unfinished initial import, otherwise runs an incremental sync when Auto Sync is due. */
    public static function autoRun(): int
    {
        if (!self::autoSync() || !self::configured()) return 0;
        $open = EduPortalImportService::unfinished('initial');
        if ($open && $open['status'] !== 'failed') {
            $beat = (int)strtotime((string)($open['last_heartbeat_at'] ?: $open['started_at']));
            if (time() - $beat < 55) return 0;                      // a browser (or the previous cron tick) is still driving it
            $v = EduPortalImportService::step((int)$open['id'], 40);
            return (int)($v['imported'] ?? 0);
        }
        $last = (int)strtotime(Setting::get('eduportal_last_sync_at') ?: '1970-01-01');
        $checked = (int)strtotime(Setting::get('eduportal_checked_at') ?: '1970-01-01');
        if (time() - max($last, $checked) < self::AUTO_EVERY) return 0;
        $r = self::syncLeads(false);
        return $r['created'] + $r['linked'] + $r['updated'];
    }
    public const SOURCE = 'eduportal';

    /**
     * Map one EduPortal lead (fields exactly as the OpenAPI "Lead" schema defines them) and import it through LeadImportService.
     * @return string created | linked | updated | unchanged | archived | skipped | conflict
     */
    private static function applyLead(array $lead): string
    {
        return self::importMapped($lead)['result'];
    }

    /** @return array{result:string,contact_id:?int} */
    public static function importMapped(array $lead, string $origin = 'sync'): array
    {
        if ((int)($lead['id'] ?? 0) <= 0) return ['result' => 'skipped', 'contact_id' => null];
        $res = LeadImportService::import(self::SOURCE, self::name(), self::mapLead($lead));
        LeadAutomationService::onImported($lead, $res, $origin);     // may schedule AI follow-ups for a NEW lead (never for initial / retry / historical)
        return $res;
    }

    /** EduPortal Lead (fields exactly as the OpenAPI "Lead" schema defines them) → the neutral shape LeadImportService understands. Shared by the real import and the dry run. */
    public static function mapLead(array $lead): array
    {
        $clean = fn($v, int $max) => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v)), 0, $max);
        $id = (int)($lead['id'] ?? 0);
        $lines = [];
        foreach ([['Institute', 'institute_name', 150], ['Contact', 'contact_name', 150], ['Designation', 'designation', 100], ['Students', 'student_count', 20],
                  ['Status', 'status', 30], ['Source', 'source', 100]] as [$label, $k, $max]) {
            $v = $clean($lead[$k] ?? '', $max);
            if ($v !== '') $lines[] = "$label: $v";
        }
        return [
            'external_id' => (string)$id,
            'phone' => LeadImportService::normalizePhone($lead['whatsapp_full'] ?? null, $lead['country_code'] ?? null, $lead['whatsapp'] ?? null),
            'email' => LeadImportService::normalizeEmail($lead['email'] ?? null),      // not part of the v1 Lead schema; used only if EduPortal ever sends it
            'name' => $clean($lead['contact_name'] ?? '', 150) ?: $clean($lead['institute_name'] ?? '', 150) ?: null,
            'country_code' => isset($lead['country_code']) ? (string)$lead['country_code'] : null,
            'status' => isset($lead['status']) ? (string)$lead['status'] : null,
            'archived' => !empty($lead['archived']),
            'external_updated_at' => isset($lead['updated_at']) ? (string)$lead['updated_at'] : null,
            'label' => 'EduPortal lead #' . $id,
            'block' => $lines,
        ];
    }

    /** Fetch ONE lead from EduPortal (GET /leads/{id}) and import it. @return array{ok:bool,message:string,result:?string,contact_id:?int} */
    public static function importLead(int $id): array
    {
        if (!self::configured()) return ['ok' => false, 'message' => 'EduPortal is not connected yet.', 'result' => null, 'contact_id' => null];
        try {
            $lead = self::client()->getLead($id);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'result' => null, 'contact_id' => null];
        }
        $r = self::importMapped($lead, 'single');
        $text = ['created' => 'imported as a new contact', 'linked' => 'matched an existing contact and linked to it', 'updated' => 'updated', 'unchanged' => 'already imported, nothing changed',
                 'archived' => 'is archived in EduPortal (not imported)', 'skipped' => 'was skipped (no valid WhatsApp number)', 'conflict' => 'matches more than one existing contact — merge them first'][$r['result']] ?? $r['result'];
        return ['ok' => !in_array($r['result'], ['skipped', 'conflict'], true), 'message' => "Lead #$id $text.", 'result' => $r['result'], 'contact_id' => $r['contact_id']];
    }

    public static function importedCount(): int { return LeadImportService::count(self::SOURCE); }

    // ---- disconnect ------------------------------------------------------------------------------------------------------
    public static function disconnect(): void
    {
        try { db()->prepare("UPDATE external_sync_runs SET status='cancelled', finished_at=?, error_message='Cancelled — EduPortal was disconnected.' WHERE source=? AND status IN ('running','paused','failed')")->execute([date('Y-m-d H:i:s'), self::SOURCE]); } catch (\Throwable) {}
        Setting::set(['eduportal_key_enc' => '', 'eduportal_key_hint' => '', 'eduportal_auto_sync' => '0', 'eduportal_status' => 'disconnected',
            'eduportal_status_msg' => '', 'eduportal_checked_at' => '', 'eduportal_sync_cursor' => '', 'eduportal_connected_at' => '', 'eduportal_connected_by' => '']);
        try { LeadAutomationService::cancelAll('integration_disconnected'); EduPortalImportService::dryCancel(); } catch (\Throwable) { }   // stop what is queued; imported leads and contacts stay
    }
}
