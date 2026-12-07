<?php
namespace App\Services;

use App\Models\Setting;

/**
 * Read-only numbers and logs for the EduPortal integration dashboard.
 * Everything returned is safe to show: no credentials, no payloads, and customer details (phone numbers, e-mail addresses) are masked.
 */
class EduPortalDashboardService
{
    private const SRC = 'eduportal';
    public const KINDS = ['api' => 'API calls', 'webhook' => 'Webhook events', 'import' => 'Import failures', 'automation' => 'AI automation'];

    private static function n(string $sql, array $a = []): int { $st = db()->prepare($sql); $st->execute($a); return (int)$st->fetchColumn(); }
    private static function guard(callable $f, $default) { try { return $f(); } catch (\Throwable) { return $default; } }   // a table from a not-yet-applied migration must not break the page

    /** @return array<string,mixed> */
    public static function stats(): array
    {
        $s = self::SRC;
        $leads = self::guard(fn() => [
            'total' => self::n('SELECT COUNT(*) FROM external_leads WHERE source=?', [$s]),
            'archived' => self::n('SELECT COUNT(*) FROM external_leads WHERE source=? AND archived=1', [$s]),
            'new_today' => self::n('SELECT COUNT(*) FROM external_leads WHERE source=? AND first_imported_at>=CURDATE()', [$s]),
            'updated_today' => self::n('SELECT COUNT(*) FROM external_leads WHERE source=? AND last_synced_at>=CURDATE() AND first_imported_at<CURDATE()', [$s]),
        ], ['total' => 0, 'archived' => 0, 'new_today' => 0, 'updated_today' => 0]);

        $imp = self::guard(fn() => [
            'open' => self::n("SELECT COUNT(*) FROM external_sync_failures WHERE source=? AND status='open'", [$s]),
            'today' => self::n('SELECT COUNT(*) FROM external_sync_failures WHERE source=? AND created_at>=CURDATE()', [$s]),
            'last_ok' => (string)(db()->query("SELECT MAX(finished_at) FROM external_sync_runs WHERE source='$s' AND status IN ('done','completed','complete')")->fetchColumn() ?: ''),
            'last_run' => db()->query("SELECT mode,status,fetched,created,updated,failed,started_at,finished_at FROM external_sync_runs WHERE source='$s' ORDER BY id DESC LIMIT 1")->fetch() ?: null,
        ], ['open' => 0, 'today' => 0, 'last_ok' => '', 'last_run' => null]);

        $hook = self::guard(fn() => [
            'total' => self::n('SELECT COUNT(*) FROM external_webhook_events WHERE source=?', [$s]),
            'today' => self::n('SELECT COUNT(*) FROM external_webhook_events WHERE source=? AND received_at>=CURDATE()', [$s]),
            'failed' => self::n("SELECT COUNT(*) FROM external_webhook_events WHERE source=? AND status='failed'", [$s]),
            'failed_today' => self::n("SELECT COUNT(*) FROM external_webhook_events WHERE source=? AND status='failed' AND received_at>=CURDATE()", [$s]),
            'pending' => self::n("SELECT COUNT(*) FROM external_webhook_events WHERE source=? AND status IN ('pending','processing')", [$s]),
            'last_at' => (string)Setting::get('eduportal_last_webhook_at'), 'has_secret' => EduPortalWebhookService::hasSecret(),
        ], ['total' => 0, 'today' => 0, 'failed' => 0, 'failed_today' => 0, 'pending' => 0, 'last_at' => '', 'has_secret' => false]);

        $reason = LeadAutomationService::inactiveReason();
        $counts = LeadAutomationService::counts();
        $ai = ['active' => $reason === null, 'reason' => $reason, 'counts' => $counts,
               'sent_today' => self::guard(fn() => self::n("SELECT COUNT(*) FROM lead_followups WHERE source=? AND status='sent' AND sent_at>=CURDATE()", [$s]), 0),
               'failed' => (int)($counts['failed'] ?? 0)];

        return ['connection' => ['status' => Setting::get('eduportal_status'), 'message' => redact_secrets((string)Setting::get('eduportal_status_msg')), 'checked_at' => Setting::get('eduportal_checked_at'),
                    'configured' => EduPortalService::configured(), 'auto' => EduPortalService::autoSync()],
                'leads' => $leads, 'import' => $imp, 'hook' => $hook, 'ai' => $ai,
                'last_sync_at' => Setting::get('eduportal_last_sync_at'), 'last_sync_msg' => redact_secrets((string)Setting::get('eduportal_last_sync_msg'))];
    }

    /**
     * One merged, newest-first activity feed. $kind: '' (everything) or a key of KINDS; $onlyErrors keeps failures / HTTP ≥ 400.
     * Each source is read separately (different tables / collations) and merged here; a missing table only hides its own source.
     * @return array{rows:list<array>,total:int,pages:int,page:int}
     */
    public static function logs(string $kind = '', bool $onlyErrors = false, int $page = 1, int $per = 25): array
    {
        $s = self::SRC; $per = max(5, min(100, $per)); $page = max(1, min(40, $page)); $need = $page * $per;
        $q = [];   // kind => [from+where, columns]
        $q['api'] = ["api_logs WHERE endpoint LIKE 'eduportal%'" . ($onlyErrors ? ' AND http_status>=400' : ''), 'created_at AS at', "CONCAT(method,' ',endpoint) AS what", "IF(http_status>=400,'error','ok') AS level", "COALESCE(CAST(http_status AS CHAR),'') AS status_text", "CONCAT(COALESCE(duration_ms,0),' ms') AS ref", 'response_summary AS detail'];
        $q['webhook'] = ["external_webhook_events WHERE source='$s'" . ($onlyErrors ? " AND status='failed'" : ''), 'received_at AS at', 'event_type AS what', "IF(status='failed','error',IF(status='ignored','warn','ok')) AS level", 'status AS status_text', "CONCAT('#', COALESCE(resource_id,''), ' · tries ', attempts) AS ref", 'COALESCE(error_message, result) AS detail'];
        $q['import'] = ["external_sync_failures WHERE source='$s'" . ($onlyErrors ? " AND status='open'" : ''), 'updated_at AS at', "CONCAT('Lead #', external_id, IF(page IS NULL,'',CONCAT(' (page ',page,')'))) AS what", "IF(status='open','error','ok') AS level", 'status AS status_text', "CONCAT('tries ', attempts) AS ref", 'error AS detail'];
        $q['automation'] = ["lead_followups WHERE source='$s'" . ($onlyErrors ? " AND status='failed'" : ''), 'COALESCE(sent_at, cancelled_at, scheduled_at) AS at', "CONCAT('Lead #', external_id, ' · step ', step + 1) AS what", "IF(status='failed','error',IF(status IN ('skipped','cancelled'),'warn','ok')) AS level", 'status AS status_text', "COALESCE(template_name,'') AS ref", 'COALESCE(error_message, reason) AS detail'];
        $rows = []; $total = 0;
        foreach ($q as $k => $def) {
            if ($kind !== '' && $kind !== $k) continue;
            [$from, $cols] = [array_shift($def), implode(', ', $def)];
            try {
                $total += (int)db()->query("SELECT COUNT(*) FROM $from")->fetchColumn();
                foreach (db()->query("SELECT '$k' AS kind, $cols FROM $from ORDER BY at DESC LIMIT $need")->fetchAll() as $r) $rows[] = $r;
            } catch (\Throwable) { }
        }
        usort($rows, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
        $rows = array_slice($rows, ($page - 1) * $per, $per);
        foreach ($rows as &$r) { $r['detail'] = self::clean((string)$r['detail']); $r['what'] = self::clean((string)$r['what']); $r['ref'] = self::clean((string)$r['ref']); }
        $pages = max(1, min(40, (int)ceil($total / $per)));
        return ['rows' => $rows, 'total' => $total, 'pages' => $pages, 'page' => min($page, $pages)];
    }

    /** Last-resort scrub for anything shown: credentials out, phone numbers and e-mail addresses masked. */
    public static function clean(string $s): string
    {
        return mb_substr(mask_pii(redact_secrets($s)), 0, 300);
    }
}
