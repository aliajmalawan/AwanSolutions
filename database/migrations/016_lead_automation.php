<?php
/**
 * 016 — lead automation (AI follow-ups for imported EduPortal leads). ADDITIVE ONLY: two new tables, nothing existing is altered.
 *
 *   lead_followups   the schedule AND the history of every automated lead message: one row per (source, lead, step).
 *                    UNIQUE (source, external_id, step) → a step can never be scheduled, and therefore never sent, twice.
 *                    status: scheduled → sending → sent | failed;  or cancelled / skipped (with a reason, e.g. customer_replied, opted_out,
 *                    human_took_over, historical_lead, overdue). Nothing is ever deleted when a customer replies — the row stays as history.
 *   contact_optouts  contacts who asked not to be messaged automatically (STOP …). Checked before every automated lead message.
 *
 * Safe to run twice (CREATE TABLE IF NOT EXISTS). Old application code ignores both tables, so run this BEFORE uploading the new code.
 * ROLLBACK (manual): database/rollback/016_lead_automation_down.sql   (back up the database first)
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `lead_followups` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `source` varchar(40) NOT NULL,
        `external_id` varchar(64) NOT NULL,
        `contact_id` int(11) NOT NULL,
        `step` tinyint(3) unsigned NOT NULL DEFAULT 0,
        `kind` varchar(12) NOT NULL DEFAULT 'intro',
        `channel_id` int(11) DEFAULT NULL,
        `scheduled_at` datetime NOT NULL,
        `status` varchar(12) NOT NULL DEFAULT 'scheduled',
        `reason` varchar(60) DEFAULT NULL,
        `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
        `locked_at` datetime DEFAULT NULL,
        `message_id` bigint(20) DEFAULT NULL,
        `template_name` varchar(120) DEFAULT NULL,
        `language` varchar(10) DEFAULT NULL,
        `error_message` varchar(300) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `sent_at` datetime DEFAULT NULL,
        `cancelled_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_lead_followup` (`source`,`external_id`,`step`),
        KEY `idx_followup_due` (`source`,`status`,`scheduled_at`),
        KEY `idx_followup_contact` (`contact_id`,`status`),
        CONSTRAINT `fk_followup_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `contact_optouts` (
        `contact_id` int(11) NOT NULL,
        `reason` varchar(60) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`contact_id`),
        CONSTRAINT `fk_optout_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
