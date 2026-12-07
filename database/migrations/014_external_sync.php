<?php
/**
 * 014 — external sync history (EduPortal initial synchronization). ADDITIVE ONLY: two new tables, nothing existing is altered, dropped or rewritten.
 *
 *   external_sync_runs      one row per import run (initial / incremental / retry): status, the page to continue from (resume), totals and the
 *                           fetched / created / linked / updated / unchanged / skipped / conflict / failed counters, the cursor it ended on, timing.
 *   external_sync_failures  one row per lead that could not be imported (open → resolved), with the error text and attempt count, so
 *                           "Retry failed" can re-fetch exactly those leads. UNIQUE (source, external_id): a lead has at most one failure row.
 *
 * Safe to run twice (CREATE TABLE IF NOT EXISTS). Old application code ignores both tables, so run this BEFORE uploading the new code.
 * ROLLBACK (manual): database/rollback/014_external_sync_down.sql   (back up the database first)
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `external_sync_runs` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `source` varchar(40) NOT NULL,
        `integration_name` varchar(60) DEFAULT NULL,
        `mode` varchar(12) NOT NULL DEFAULT 'initial',
        `status` varchar(12) NOT NULL DEFAULT 'running',
        `next_page` int(11) NOT NULL DEFAULT 1,
        `per_page` int(11) NOT NULL DEFAULT 100,
        `total_expected` int(11) DEFAULT NULL,
        `total_pages` int(11) DEFAULT NULL,
        `fetched` int(11) NOT NULL DEFAULT 0,
        `created` int(11) NOT NULL DEFAULT 0,
        `linked` int(11) NOT NULL DEFAULT 0,
        `updated` int(11) NOT NULL DEFAULT 0,
        `unchanged` int(11) NOT NULL DEFAULT 0,
        `skipped` int(11) NOT NULL DEFAULT 0,
        `conflicts` int(11) NOT NULL DEFAULT 0,
        `failed` int(11) NOT NULL DEFAULT 0,
        `newest_updated_at` datetime DEFAULT NULL,
        `cursor_at` datetime DEFAULT NULL,
        `started_by` int(11) DEFAULT NULL,
        `started_at` datetime NOT NULL,
        `last_heartbeat_at` datetime DEFAULT NULL,
        `finished_at` datetime DEFAULT NULL,
        `error_message` varchar(300) DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_sync_runs_source` (`source`,`id`),
        KEY `idx_sync_runs_status` (`source`,`mode`,`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `external_sync_failures` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `run_id` bigint(20) DEFAULT NULL,
        `source` varchar(40) NOT NULL,
        `external_id` varchar(64) NOT NULL,
        `page` int(11) DEFAULT NULL,
        `error` varchar(300) DEFAULT NULL,
        `attempts` int(11) NOT NULL DEFAULT 1,
        `status` varchar(10) NOT NULL DEFAULT 'open',
        `created_at` datetime NOT NULL,
        `updated_at` datetime NOT NULL,
        `resolved_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_sync_failure` (`source`,`external_id`),
        KEY `idx_sync_failure_status` (`source`,`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
