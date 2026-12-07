<?php
/**
 * 015 — external webhook events (EduPortal real-time webhook receiver). ADDITIVE ONLY: one new table, nothing existing is altered.
 *
 *   external_webhook_events   every VERIFIED delivery, stored before anything is done with it (the background worker processes it later):
 *                               source + event_id   UNIQUE  → the same event can never be stored, or processed, twice (replay / retry protection)
 *                               event_type, resource_id, payload_json (the signed body), delivery id, signature timestamp
 *                               status pending → processing → processed | ignored | failed, attempts, next_attempt_at (retry back-off), error, times
 *
 * Safe to run twice (CREATE TABLE IF NOT EXISTS). Old application code ignores the table, so run this BEFORE uploading the new code.
 * ROLLBACK (manual): database/rollback/015_external_webhook_events_down.sql   (back up the database first)
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `external_webhook_events` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `source` varchar(40) NOT NULL,
        `event_id` varchar(64) NOT NULL,
        `event_type` varchar(60) NOT NULL,
        `resource_id` varchar(64) DEFAULT NULL,
        `delivery_id` varchar(40) DEFAULT NULL,
        `signed_at` datetime DEFAULT NULL,
        `payload_json` mediumtext NOT NULL,
        `status` varchar(12) NOT NULL DEFAULT 'pending',
        `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
        `next_attempt_at` datetime NOT NULL,
        `locked_at` datetime DEFAULT NULL,
        `result` varchar(300) DEFAULT NULL,
        `error_message` varchar(500) DEFAULT NULL,
        `received_at` datetime NOT NULL,
        `processed_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_external_event` (`source`,`event_id`),
        KEY `idx_external_event_queue` (`source`,`status`,`next_attempt_at`),
        KEY `idx_external_event_received` (`source`,`received_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
