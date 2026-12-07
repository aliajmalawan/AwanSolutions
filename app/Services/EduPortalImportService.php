<?php
namespace App\Services;

use App\Models\Setting;

/**
 * EduPortal initial synchronization (Phase 5): a resumable, paginated lead import with progress, counters, history and "retry failed".
 *
 * How it stays small and safe
 *  - ONE page (≤100 leads) is held in memory at a time; the whole dataset is never loaded. Leads are processed and the page array is dropped.
 *  - Leads are read oldest-created-first (sort=created_at&order=asc): editing a lead never moves it between pages, so "continue at page N" stays
 *    valid after an interruption. The page pointer and every counter are committed together after each page (external_sync_runs), so a crash
 *    or a closed browser costs at most one page — and re-reading a page is harmless because the import itself is idempotent
 *    (UNIQUE(source, external_id) + payload hash: an already-imported lead comes back as "unchanged").
 *  - One bad lead never stops the run: its error is stored in external_sync_failures (open) and the import continues; "Retry failed" re-fetches
 *    exactly those leads (GET /leads/{id}). A temporary API/network problem (timeout, 429, 5xx) pauses the run; Resume continues at the same page.
 *  - The run is driven in short steps (default 15 s) by the browser (progress bar) or by the cron worker (Auto Sync), never by one long request.
 *    A DB lock (GET_LOCK) makes sure only one step runs at a time, whichever of them started it.
 *  - When an initial import completes, the sync cursor becomes min(newest lead change seen, run start − 2 min): the incremental sync (Sync Now /
 *    Auto Sync) then picks up everything that changed while the import was running.
 *
 * No credentials are ever stored in, or returned from, these tables; error texts pass through redact_secrets().
 */
final class EduPortalImportService
{
    public const SOURCE = 'eduportal';
    public const PER_PAGE = 100;
    public const STEP_BUDGET = 15;            // seconds of work per HTTP step (the browser calls again until done)
    public const STALE_AFTER = 120;           // a "running" run with no heartbeat for this long was interrupted
    public const MAX_PAGES = 10000;           // hard safety stop (1,000,000 leads)
    public const CURSOR_MARGIN = 120;         // seconds subtracted from the run start when setting the cursor
    private const LOCK = 'awan_eduportal_sync';
    private const COUNTERS = ['fetched', 'created', 'linked', 'updated', 'unchanged', 'skipped', 'conflicts', 'failed'];

    // ---- locking (one import step at a time) -------------------------------------------------------------------------------
    public static function acquire(): bool { return (int)db()->query("SELECT GET_LOCK('" . self::LOCK . "', 0)")->fetchColumn() === 1; }
    public static function release(): void { db()->query("SELECT RELEASE_LOCK('" . self::LOCK . "')"); }

    // ---- runs ------------------------------------------------------------------------------------------------------------
    /** The initial import (or retry run) that can still be continued: running, paused or failed. Newest first. */
    public static function unfinished(string $mode = 'initial'): ?array
    {
        $st = db()->prepare("SELECT * FROM external_sync_runs WHERE source=? AND mode=? AND status IN ('running','paused','failed') ORDER BY id DESC LIMIT 1");
        $st->execute([self::SOURCE, $mode]);
        return $st->fetch() ?: null;
    }

    public static function run(int $id): ?array
    {
        $st = db()->prepare('SELECT * FROM external_sync_runs WHERE id=? AND source=?'); $st->execute([$id, self::SOURCE]);
        return $st->fetch() ?: null;
    }

    /**
     * Begin an import, or continue the unfinished one (so a second click or a second admin never starts a parallel copy).
     * $restart cancels an unfinished initial run and starts from page 1 (already-imported leads simply come back "unchanged").
     * mode 'retry' starts a pass over the open failed records.
     */
    public static function start(?int $userId, string $mode = 'initial', bool $restart = false): array
    {
        $open = self::unfinished($mode);
        if ($open && $restart) {
            db()->prepare("UPDATE external_sync_runs SET status='cancelled', finished_at=?, error_message=? WHERE id=?")->execute([self::now(), 'Cancelled — a new import was started.', $open['id']]);
            $open = null;
        }
        if ($open) {
            db()->prepare("UPDATE external_sync_runs SET status='running', error_message=NULL, last_heartbeat_at=? WHERE id=?")->execute([self::now(), $open['id']]);
            return self::run((int)$open['id']);
        }
        $expected = $mode === 'retry' ? self::openFailureCount() : null;
        db()->prepare('INSERT INTO external_sync_runs (source, integration_name, mode, status, per_page, total_expected, started_by, started_at, last_heartbeat_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([self::SOURCE, EduPortalService::name(), $mode, 'running', self::PER_PAGE, $expected, $userId, self::now(), self::now()]);
        return self::run((int)db()->lastInsertId());
    }

    /** One locked step of a run (what the browser / cron calls). Returns the run state; 'busy' => true when another step holds the lock. */
    public static function step(int $runId, int $budget = self::STEP_BUDGET): array
    {
        $run = self::run($runId);
        if (!$run) return ['ok' => false, 'error' => 'Import run not found.'];
        if (!EduPortalService::configured()) return self::view($run) + ['ok' => false, 'error' => 'EduPortal is not connected.'];
        if (!in_array($run['status'], ['running', 'paused', 'failed'], true)) return self::view($run) + ['ok' => true];
        if (!self::acquire()) return self::view($run) + ['ok' => true, 'busy' => true];
        try {
            $run = self::drive($run, $budget);
        } finally {
            self::release();
        }
        return self::view($run) + ['ok' => true];
    }

    /** Work on a run until it is done, paused, failed, or the time budget is used up (at least one page / batch is always processed). Lock must be held. */
    public static function drive(array $run, int $budget): array
    {
        @set_time_limit(max(60, $budget + 45));
        $t0 = microtime(true);
        db()->prepare("UPDATE external_sync_runs SET status='running', error_message=NULL, last_heartbeat_at=? WHERE id=?")->execute([self::now(), $run['id']]);
        $run['status'] = 'running';
        try {
            $client = EduPortalService::client();
            do {
                $lap = microtime(true);
                $run = $run['mode'] === 'retry' ? self::retryBatch($client, $run) : self::importPage($client, $run);
                if ($run['status'] !== 'running') break;
                $spent = microtime(true) - $t0; $perLap = microtime(true) - $lap;
            } while ($spent + $perLap < $budget);
        } catch (EduPortalException $e) {
            $run = self::halt($run, $e->temporary ? 'paused' : 'failed', $e->getMessage());
        } catch (\Throwable $e) {
            $run = self::halt($run, 'failed', $e->getMessage());
        }
        return $run;
    }

    // ---- initial import: one page ------------------------------------------------------------------------------------------
    private static function importPage(EduPortalClient $client, array $run): array
    {
        $page = max(1, (int)$run['next_page']);
        if ($page > self::MAX_PAGES) return self::halt($run, 'failed', 'Stopped at the safety limit of ' . self::MAX_PAGES . ' pages.');
        $per = max(1, min(100, (int)$run['per_page']));
        $r = $client->listLeads(['page' => $page, 'per_page' => $per, 'sort' => 'created_at', 'order' => 'asc']);
        $rows = $r['data']; $meta = $r['meta'];
        $totalPages = isset($meta['total_pages']) ? (int)$meta['total_pages'] : null;
        $total = isset($meta['total']) ? (int)$meta['total'] : null;

        $c = array_fill_keys(self::COUNTERS, 0); $newest = 0; $okIds = [];
        foreach ($rows as $lead) {
            if (!is_array($lead)) continue;
            $c['fetched']++;
            $id = (int)($lead['id'] ?? 0);
            $ts = (int)strtotime((string)($lead['updated_at'] ?? $lead['created_at'] ?? ''));
            if ($ts > $newest) $newest = $ts;
            if ($id <= 0) { $c['skipped']++; continue; }
            try {
                $res = EduPortalService::importMapped($lead, 'initial')['result'];
                $c[['archived' => 'skipped', 'conflict' => 'conflicts'][$res] ?? $res]++;
                $okIds[] = (string)$id;
            } catch (\Throwable $e) {
                $c['failed']++;
                self::recordFailure((int)$run['id'], (string)$id, $page, $e->getMessage());
            }
        }
        $count = count($rows); unset($rows);
        self::resolveFailures($okIds);

        $last = $count === 0 || ($totalPages !== null && $totalPages > 0 ? $page >= $totalPages : $count < $per);
        db()->prepare('UPDATE external_sync_runs SET next_page=?, total_expected=COALESCE(?, total_expected), total_pages=COALESCE(?, total_pages),
              fetched=fetched+?, created=created+?, linked=linked+?, updated=updated+?, unchanged=unchanged+?, skipped=skipped+?, conflicts=conflicts+?, failed=failed+?,
              newest_updated_at=GREATEST(COALESCE(newest_updated_at, ?), ?), last_heartbeat_at=? WHERE id=?')
            ->execute([$page + 1, $total, $totalPages, $c['fetched'], $c['created'], $c['linked'], $c['updated'], $c['unchanged'], $c['skipped'], $c['conflicts'], $c['failed'],
                       $newest ? date('Y-m-d H:i:s', $newest) : '1970-01-01 00:00:01', $newest ? date('Y-m-d H:i:s', $newest) : '1970-01-01 00:00:01', self::now(), $run['id']]);
        $run = self::run((int)$run['id']);
        return $last ? self::complete($run) : $run;
    }

    private static function complete(array $run): array
    {
        $started = (int)strtotime((string)$run['started_at']);
        $newest = $run['newest_updated_at'] && $run['newest_updated_at'] > '1970-01-01 00:00:01' ? (int)strtotime((string)$run['newest_updated_at']) : 0;
        $cursor = $newest > 0 ? min($newest, $started - self::CURSOR_MARGIN) : $started - self::CURSOR_MARGIN;
        $old = (int)strtotime(Setting::get('eduportal_sync_cursor') ?: '1970-01-01');
        if ($run['mode'] === 'initial') Setting::set(['eduportal_sync_cursor' => date('c', max($cursor, $old))]);
        db()->prepare("UPDATE external_sync_runs SET status='completed', finished_at=?, cursor_at=?, error_message=NULL, last_heartbeat_at=? WHERE id=?")
            ->execute([self::now(), date('Y-m-d H:i:s', max($cursor, $old)), self::now(), $run['id']]);
        $run = self::run((int)$run['id']);
        self::publish($run, true);
        return $run;
    }

    // ---- retry failed records ----------------------------------------------------------------------------------------------
    /** Re-fetch up to 25 open failed leads (each one GET /leads/{id}) that this run has not looked at yet. */
    private static function retryBatch(EduPortalClient $client, array $run): array
    {
        $st = db()->prepare("SELECT external_id FROM external_sync_failures WHERE source=? AND status='open' AND (run_id IS NULL OR run_id<>?) ORDER BY id LIMIT 25");
        $st->execute([self::SOURCE, $run['id']]);
        $ids = $st->fetchAll(\PDO::FETCH_COLUMN);
        if (!$ids) return self::completeRetry($run);

        $c = array_fill_keys(self::COUNTERS, 0);
        foreach ($ids as $ext) {
            $c['fetched']++;
            try {
                $lead = $client->getLead((int)$ext);
                $res = self::importMappedOrSkip($lead, (string)$ext);
                self::resolveFailures([(string)$ext]);
                $c[['archived' => 'skipped', 'conflict' => 'conflicts'][$res] ?? $res]++;
            } catch (EduPortalException $e) {
                if ($e->status === 404) {      // the lead no longer exists in EduPortal: nothing left to import
                    self::resolveFailures([(string)$ext], 'Lead no longer exists in EduPortal.');
                    $c['skipped']++;
                } elseif ($e->temporary) {
                    self::touchRetry($run, $c);
                    throw $e;                  // network / rate limit: pause the whole pass, the rest stays open
                } else {
                    $c['failed']++; self::recordFailure((int)$run['id'], (string)$ext, null, $e->getMessage());
                }
            } catch (\Throwable $e) {
                $c['failed']++; self::recordFailure((int)$run['id'], (string)$ext, null, $e->getMessage());
            }
        }
        self::touchRetry($run, $c);
        return self::run((int)$run['id']);
    }

    private static function importMappedOrSkip(array $lead, string $ext): string
    {
        if ((int)($lead['id'] ?? 0) <= 0) $lead['id'] = (int)$ext;
        return EduPortalService::importMapped($lead, 'retry')['result'];
    }

    private static function touchRetry(array $run, array $c): void
    {
        db()->prepare('UPDATE external_sync_runs SET fetched=fetched+?, created=created+?, linked=linked+?, updated=updated+?, unchanged=unchanged+?, skipped=skipped+?, conflicts=conflicts+?, failed=failed+?, last_heartbeat_at=? WHERE id=?')
            ->execute([$c['fetched'], $c['created'], $c['linked'], $c['updated'], $c['unchanged'], $c['skipped'], $c['conflicts'], $c['failed'], self::now(), $run['id']]);
    }

    private static function completeRetry(array $run): array
    {
        db()->prepare("UPDATE external_sync_runs SET status='completed', finished_at=?, last_heartbeat_at=? WHERE id=?")->execute([self::now(), self::now(), $run['id']]);
        $run = self::run((int)$run['id']);
        self::publish($run, true);
        return $run;
    }

    // ---- incremental sync (Sync Now / Auto Sync) — recorded in the same history ---------------------------------------------------
    /**
     * Pull what changed since the saved cursor (newest change first, stops at the first lead already seen). Lock must be held.
     * A lead that cannot be imported is stored as a failed record and the sync goes on.
     * @return array{ok:bool,message:string,created:int,linked:int,updated:int,unchanged:int,skipped:int,conflict:int,failed:int}
     */
    public static function incremental(?int $userId = null): array
    {
        $out = ['ok' => false, 'message' => '', 'created' => 0, 'linked' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
        @set_time_limit(180);
        $now = self::now();
        db()->prepare('INSERT INTO external_sync_runs (source, integration_name, mode, status, per_page, started_by, started_at, last_heartbeat_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([self::SOURCE, EduPortalService::name(), 'incremental', 'running', self::PER_PAGE, $userId, $now, $now]);
        $runId = (int)db()->lastInsertId();
        $cursor = (int)strtotime(Setting::get('eduportal_sync_cursor') ?: '1970-01-01');
        $newest = 0; $seen = 0; $complete = true; $cap = EduPortalService::MAX_PAGES * self::PER_PAGE; $total = null;
        try {
            $client = EduPortalService::client();
            foreach ($client->eachLead(['sort' => 'updated_at', 'order' => 'desc', 'per_page' => self::PER_PAGE], EduPortalService::MAX_PAGES) as $lead) {
                if (!is_array($lead)) continue;
                $ts = (int)strtotime((string)($lead['updated_at'] ?? $lead['created_at'] ?? ''));
                if ($cursor && $ts && $ts <= $cursor) break;
                if (++$seen >= $cap) $complete = false;
                if ($ts > $newest) $newest = $ts;
                $id = (int)($lead['id'] ?? 0);
                try {
                    $res = EduPortalService::importMapped($lead, 'incremental')['result'];
                    $out[['archived' => 'skipped'][$res] ?? $res]++;
                    if ($id > 0) self::resolveFailures([(string)$id]);
                } catch (\Throwable $e) {
                    $out['failed']++; self::recordFailure($runId, (string)$id, null, $e->getMessage());
                }
                if (!$complete) break;
            }
            if ($complete && $newest > 0) Setting::set(['eduportal_sync_cursor' => date('c', max($newest, $cursor))]);
            $out['ok'] = true;
            $out['message'] = self::summary('Sync', $out['created'], $out['linked'], $out['updated'], $out['unchanged'], $out['skipped'], $out['conflict'], $out['failed'])
                . ($complete ? '' : ' (stopped at the limit of ' . $cap . ' leads per run; the next run continues)');
            db()->prepare("UPDATE external_sync_runs SET status='completed', finished_at=?, fetched=?, created=?, linked=?, updated=?, unchanged=?, skipped=?, conflicts=?, failed=?, newest_updated_at=?, cursor_at=?, last_heartbeat_at=? WHERE id=?")
                ->execute([self::now(), $seen, $out['created'], $out['linked'], $out['updated'], $out['unchanged'], $out['skipped'], $out['conflict'], $out['failed'],
                           $newest ? date('Y-m-d H:i:s', $newest) : null, $complete && $newest ? date('Y-m-d H:i:s', max($newest, $cursor)) : null, self::now(), $runId]);
            Setting::set(['eduportal_last_sync_at' => self::now(), 'eduportal_last_sync_msg' => $out['message'], 'eduportal_status' => 'connected', 'eduportal_checked_at' => self::now()]);
        } catch (\Throwable $e) {
            $out['message'] = redact_secrets($e->getMessage());
            db()->prepare("UPDATE external_sync_runs SET status='failed', finished_at=?, fetched=?, created=?, linked=?, updated=?, unchanged=?, skipped=?, conflicts=?, failed=?, error_message=? WHERE id=?")
                ->execute([self::now(), $seen, $out['created'], $out['linked'], $out['updated'], $out['unchanged'], $out['skipped'], $out['conflict'], $out['failed'], mb_substr($out['message'], 0, 300), $runId]);
            AuditService::log('integration.eduportal.sync_failed', 'settings', null, 'incremental sync failed: ' . mb_substr(mask_pii($out['message']), 0, 250));
            Setting::set(['eduportal_last_sync_msg' => 'Failed: ' . mb_substr($out['message'], 0, 250), 'eduportal_status' => 'error', 'eduportal_status_msg' => mb_substr($out['message'], 0, 300), 'eduportal_checked_at' => self::now()]);
        }
        return $out;
    }

    // ---- results / messages ----------------------------------------------------------------------------------------------------
    public static function summary(string $label, int $created, int $linked, int $updated, int $unchanged, int $skipped, int $conflicts, int $failed): string
    {
        return "$label: $created new contact(s), $linked matched to existing contacts, $updated updated, $unchanged unchanged, $skipped skipped"
            . ($conflicts ? ", $conflicts conflict(s) (matches several contacts)" : '') . ($failed ? ", $failed failed (see Failed records)" : '') . '.';
    }

    /** Record a finished run on the status card (last sync time + message). */
    private static function publish(array $run, bool $ok): void
    {
        $label = $run['mode'] === 'retry' ? 'Retry' : 'Full sync';
        $msg = self::summary($label, (int)$run['created'], (int)$run['linked'], (int)$run['updated'], (int)$run['unchanged'], (int)$run['skipped'], (int)$run['conflicts'], (int)$run['failed']);
        $pairs = ['eduportal_last_sync_at' => self::now(), 'eduportal_last_sync_msg' => $msg];
        if ($run['mode'] === 'initial') $pairs += ['eduportal_status' => 'connected', 'eduportal_checked_at' => self::now()];
        Setting::set($pairs);
        AuditService::log('integration.eduportal.import_done', 'settings', null, mb_substr("run #{$run['id']} ({$run['mode']}): " . $msg, 0, 300));
        if ((int)$run['failed'] > 0) AuditService::log('integration.eduportal.sync_failed', 'settings', null, "run #{$run['id']}: {$run['failed']} lead(s) could not be imported (see failed records)");
    }

    private static function halt(array $run, string $status, string $error): array
    {
        $error = mb_substr(redact_secrets($error), 0, 300);
        $at = (int)$run['next_page'];
        db()->prepare('UPDATE external_sync_runs SET status=?, error_message=?, finished_at=NULL, last_heartbeat_at=? WHERE id=?')->execute([$status, $error, self::now(), $run['id']]);
        AuditService::log('integration.eduportal.sync_failed', 'settings', null, mb_substr("run #{$run['id']} $status at page $at: " . mask_pii($error), 0, 300));
        if ($run['mode'] === 'initial') {
            Setting::set(['eduportal_last_sync_msg' => ($status === 'paused' ? 'Import paused at page ' . $at . ': ' : 'Import stopped at page ' . $at . ': ') . mb_substr($error, 0, 200)]);
            if ($status === 'failed') Setting::set(['eduportal_status' => 'error', 'eduportal_status_msg' => mb_substr($error, 0, 300), 'eduportal_checked_at' => self::now()]);
        }
        return self::run((int)$run['id']);
    }

    // ---- dry run (read-only preview of the initial import) -----------------------------------------------------------------------
    private const DRY_FILE = __DIR__ . '/../../storage/queue/eduportal_dryrun.json';
    private const DRY_KEYS = ['created', 'linked', 'updated', 'unchanged', 'skipped', 'archived', 'conflict', 'failed'];

    /**
     * Walk every EduPortal page (read-only GET requests) and report what the real import WOULD do — nothing is written to contacts, external_leads,
     * sync runs, cursors or automation, and no message is sent. Work is sliced by time so a browser can drive it; state lives in a private file.
     * @return array<string,mixed> progress / result (never contains names or full phone numbers)
     */
    public static function dryRun(bool $restart, float $budget = 12.0): array
    {
        $st = $restart ? null : self::dryLoad();
        if (!$st || ($st['status'] ?? '') === 'completed' || ($st['status'] ?? '') === 'cancelled') {
            if ($st && !$restart) return self::dryView($st);
            $st = ['status' => 'running', 'started_at' => date('c'), 'finished_at' => null, 'next_page' => 1, 'pages' => null, 'total' => null, 'fetched' => 0, 'recent_24h' => 0,
                   'counts' => array_fill_keys(self::DRY_KEYS, 0), 'pending' => [], 'samples' => [], 'error' => null];
        }
        $client = EduPortalService::client(); $t0 = microtime(true); $per = 100;
        while (true) {
            $page = (int)$st['next_page'];
            if ($page > self::MAX_PAGES) { $st['status'] = 'failed'; $st['error'] = 'Stopped at the safety limit of ' . self::MAX_PAGES . ' pages.'; break; }
            try {
                $r = $client->listLeads(['page' => $page, 'per_page' => $per, 'sort' => 'created_at', 'order' => 'asc']);
            } catch (\Throwable $e) {
                $st['status'] = 'failed'; $st['error'] = mb_substr(mask_pii(redact_secrets($e->getMessage())), 0, 300); break;
            }
            $rows = $r['data']; $meta = $r['meta'];
            $st['pages'] = isset($meta['total_pages']) ? (int)$meta['total_pages'] : $st['pages'];
            $st['total'] = isset($meta['total']) ? (int)$meta['total'] : $st['total'];
            foreach ($rows as $lead) {
                if (!is_array($lead)) continue;
                $st['fetched']++;
                $id = (int)($lead['id'] ?? 0);
                if ($id <= 0) { $st['counts']['skipped']++; continue; }
                if ((int)strtotime((string)($lead['created_at'] ?? '')) > time() - 86400) $st['recent_24h']++;
                try {
                    $m = EduPortalService::mapLead($lead);
                    $p = LeadImportService::preview(self::SOURCE, $m, $st['pending']);
                } catch (\Throwable) { $st['counts']['failed']++; self::drySample($st, 'failed', $id, null, $lead); continue; }
                $st['counts'][$p['result']]++;
                self::drySample($st, $p['result'], $id, $m['phone'], $lead);
            }
            $count = count($rows); $st['next_page'] = $page + 1;
            $last = $count === 0 || ($st['pages'] ? $page >= $st['pages'] : $count < $per);
            if ($last) { $st['status'] = 'completed'; $st['finished_at'] = date('c'); break; }
            if (microtime(true) - $t0 >= $budget) break;
        }
        if ($st['status'] === 'completed') { Setting::set(['eduportal_dryrun' => json_encode(self::dryView($st), JSON_UNESCAPED_UNICODE)]); self::dryCancel(); }   // the working file holds phone numbers: remove it as soon as it is not needed
        else self::drySave($st);
        return self::dryView($st);
    }

    private static function drySample(array &$st, string $kind, int $id, ?string $phone, array $lead): void
    {
        if (count($st['samples'][$kind] ?? []) >= 8) return;
        $st['samples'][$kind][] = ['id' => $id, 'status' => mb_substr((string)($lead['status'] ?? ''), 0, 30), 'phone' => $phone ? '…' . substr($phone, -3) : '—'];
    }

    public static function dryCancel(): void { @unlink(self::DRY_FILE); }
    private static function dryLoad(): ?array { $j = @file_get_contents(self::DRY_FILE); $a = $j ? json_decode($j, true) : null; return is_array($a) ? $a : null; }
    private static function drySave(array $st): void { @file_put_contents(self::DRY_FILE, json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX); }

    /** Last finished dry run (what the page shows after a reload), or null. */
    public static function dryLast(): ?array { $a = json_decode((string)Setting::get('eduportal_dryrun'), true); return is_array($a) ? $a : null; }

    public static function dryView(array $st): array
    {
        $pct = $st['status'] === 'completed' ? 100 : ($st['pages'] ? (int)min(99, floor(($st['next_page'] - 1) / max(1, $st['pages']) * 100)) : 0);
        return ['dry_run' => true, 'status' => $st['status'], 'done' => in_array($st['status'], ['completed', 'failed'], true), 'percent' => $pct, 'started_at' => $st['started_at'], 'finished_at' => $st['finished_at'],
                'page' => (int)$st['next_page'], 'pages' => $st['pages'], 'total' => $st['total'], 'fetched' => (int)$st['fetched'], 'counts' => $st['counts'], 'recent_24h' => (int)$st['recent_24h'],
                'samples' => $st['samples'], 'error' => $st['error'],
                'would_import' => (int)$st['counts']['created'] + (int)$st['counts']['linked'] + (int)$st['counts']['updated'],
                'messages_sent' => 0, 'ai_triggered' => 0, 'written' => 0];
    }

    // ---- failed records ----------------------------------------------------------------------------------------------------------
    private static function recordFailure(int $runId, string $externalId, ?int $page, string $error): void
    {
        try {
            $now = self::now(); $err = mb_substr(mask_pii(redact_secrets(trim(preg_replace('/\s+/', ' ', $error)))), 0, 300);
            db()->prepare("INSERT INTO external_sync_failures (run_id, source, external_id, page, error, attempts, status, created_at, updated_at) VALUES (?,?,?,?,?,1,'open',?,?)
                ON DUPLICATE KEY UPDATE run_id=VALUES(run_id), page=COALESCE(VALUES(page), page), error=VALUES(error), attempts=attempts+1, status='open', resolved_at=NULL, updated_at=VALUES(updated_at)")
                ->execute([$runId, self::SOURCE, $externalId, $page, $err, $now, $now]);
        } catch (\Throwable) { /* never let bookkeeping break the import */ }
    }

    /** @param string[] $externalIds leads that have just imported fine (or no longer exist) */
    private static function resolveFailures(array $externalIds, ?string $note = null): void
    {
        if (!$externalIds) return;
        try {
            $in = implode(',', array_fill(0, count($externalIds), '?'));
            db()->prepare("UPDATE external_sync_failures SET status='resolved', resolved_at=?, updated_at=?" . ($note !== null ? ', error=?' : '') . " WHERE source=? AND status='open' AND external_id IN ($in)")
                ->execute(array_merge([self::now(), self::now()], $note !== null ? [$note] : [], [self::SOURCE], $externalIds));
        } catch (\Throwable) { }
    }

    public static function openFailureCount(): int
    {
        $st = db()->prepare("SELECT COUNT(*) FROM external_sync_failures WHERE source=? AND status='open'"); $st->execute([self::SOURCE]);
        return (int)$st->fetchColumn();
    }

    public static function failures(int $limit = 20): array
    {
        $st = db()->prepare("SELECT external_id, page, error, attempts, updated_at FROM external_sync_failures WHERE source=? AND status='open' ORDER BY updated_at DESC, id DESC LIMIT " . max(1, min(200, $limit)));
        $st->execute([self::SOURCE]);
        return $st->fetchAll();
    }

    public static function history(int $limit = 10): array
    {
        $st = db()->prepare('SELECT * FROM external_sync_runs WHERE source=? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
        $st->execute([self::SOURCE]);
        return array_map([self::class, 'view'], $st->fetchAll());
    }

    // ---- presentation (never contains credentials) -------------------------------------------------------------------------------
    public static function view(array $r): array
    {
        $total = $r['total_expected'] !== null ? (int)$r['total_expected'] : null;
        $done = (int)$r['fetched'];
        $status = (string)$r['status'];
        $interrupted = $status === 'running' && time() - (int)strtotime((string)($r['last_heartbeat_at'] ?: $r['started_at'])) > self::STALE_AFTER;
        $pct = $status === 'completed' ? 100 : ($total ? min(99, (int)floor($done * 100 / max(1, $total))) : 0);
        if ($r['mode'] === 'initial' && $total && !$r['finished_at'] && $done > $total) $pct = 99;
        return [
            'id' => (int)$r['id'], 'mode' => $r['mode'], 'status' => $status, 'interrupted' => $interrupted,
            'resumable' => in_array($status, ['paused', 'failed'], true) || $interrupted,
            'done' => !in_array($status, ['running', 'paused', 'failed'], true),
            'fetched' => $done, 'created' => (int)$r['created'], 'linked' => (int)$r['linked'], 'imported' => (int)$r['created'] + (int)$r['linked'],
            'updated' => (int)$r['updated'], 'unchanged' => (int)$r['unchanged'], 'skipped' => (int)$r['skipped'], 'conflicts' => (int)$r['conflicts'], 'failed' => (int)$r['failed'],
            'total' => $total, 'page' => (int)$r['next_page'], 'pages' => $r['total_pages'] !== null ? (int)$r['total_pages'] : null, 'percent' => $pct,
            'cursor_at' => $r['cursor_at'], 'started_at' => $r['started_at'], 'finished_at' => $r['finished_at'], 'heartbeat_at' => $r['last_heartbeat_at'],
            'error' => $r['error_message'], 'open_failures' => self::openFailureCount(),
        ];
    }

    private static function now(): string { return date('Y-m-d H:i:s'); }
}
