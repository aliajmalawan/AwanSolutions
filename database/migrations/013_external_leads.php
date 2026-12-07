<?php
/**
 * 013 — external leads (EduPortal lead import). ADDITIVE ONLY: one new table, nothing existing is altered, dropped or rewritten.
 *
 *   external_leads   links one lead of an external system to ONE existing contact:
 *                      source        which system ('eduportal')
 *                      external_id   that system's lead id
 *                      contact_id    the contact in `contacts` (no second contact system)
 *                      + integration name, lead status, archived flag, content hash (change detection), timestamps
 *                    UNIQUE (source, external_id)  → importing the same lead twice can never create a second link or contact.
 *
 * Safe to run twice (CREATE TABLE IF NOT EXISTS). Old application code ignores the table, so run this migration BEFORE uploading the new code.
 * Contacts that an earlier version imported (a marked block in contacts.notes) are linked automatically by the next sync.
 *
 * ROLLBACK (manual): database/rollback/013_external_leads_down.sql   (back up the database first)
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `external_leads` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `source` varchar(40) NOT NULL,
        `external_id` varchar(64) NOT NULL,
        `contact_id` int(11) NOT NULL,
        `integration_name` varchar(60) DEFAULT NULL,
        `lead_status` varchar(30) DEFAULT NULL,
        `archived` tinyint(1) NOT NULL DEFAULT 0,
        `payload_hash` char(64) DEFAULT NULL,
        `external_updated_at` datetime DEFAULT NULL,
        `first_imported_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `last_synced_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_external_source_id` (`source`,`external_id`),
        KEY `idx_external_contact` (`contact_id`),
        CONSTRAINT `fk_external_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
