<?php
/**
 * 012 — n8n integration (additive only; nothing is dropped, renamed or rewritten except the sender_type backfill).
 *
 *   whatsapp_channels.automation_mode   off | ai | rules   (default 'rules' = exactly the behaviour before this migration)
 *   conversations.ai_paused*            human takeover / pause switch for the AI
 *   messages.sender_type                customer | agent | automation | ai   (existing rows are back-filled)
 *   n8n_outbox                          reliable queue of events sent to n8n (same event_id on every retry)
 *   n8n_replies                         one row per reply_id: the idempotency guard for POST /api/n8n/reply
 *
 * Safe to run twice (every step checks first). Old application code keeps working on the migrated database,
 * so run this migration BEFORE uploading the new code.
 *
 * ROLLBACK (manual, deliberately not automatic): database/rollback/012_n8n_integration_down.sql
 *   Take a database backup first. It drops the two n8n_* tables and the five added columns and removes this migration's record.
 *   Rolling back deletes the AI-reply history flags (sender_type) and the outbox; messages themselves are kept.
 */
return static function (PDO $pdo): void {
    $hasCol = function (string $table, string $col) use ($pdo): bool {
        $st = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $st->execute([$col]);
        return (bool)$st->fetch();
    };

    if (!$hasCol('whatsapp_channels', 'automation_mode')) {
        $pdo->exec("ALTER TABLE whatsapp_channels ADD COLUMN automation_mode ENUM('off','ai','rules') NOT NULL DEFAULT 'rules' AFTER is_active");
    }

    if (!$hasCol('conversations', 'ai_paused')) {
        $pdo->exec('ALTER TABLE conversations
            ADD COLUMN ai_paused TINYINT(1) NOT NULL DEFAULT 0 AFTER follow_up_reason,
            ADD COLUMN ai_paused_reason VARCHAR(40) DEFAULT NULL AFTER ai_paused,
            ADD COLUMN ai_paused_at DATETIME DEFAULT NULL AFTER ai_paused_reason');
    }

    if (!$hasCol('messages', 'sender_type')) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN sender_type ENUM('customer','agent','automation','ai') DEFAULT NULL AFTER is_auto");
        // Back-fill history so reports and the thread can rely on the column (inbound = customer, rule automation = automation, everything else outbound = agent).
        $pdo->exec("UPDATE messages SET sender_type = CASE WHEN direction='in' THEN 'customer' WHEN is_auto=1 THEN 'automation' ELSE 'agent' END WHERE sender_type IS NULL");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS n8n_outbox (
        id BIGINT NOT NULL AUTO_INCREMENT,
        event_id CHAR(36) NOT NULL,
        event_type VARCHAR(40) NOT NULL,
        conversation_id INT NOT NULL,
        message_id BIGINT DEFAULT NULL,
        payload_json MEDIUMTEXT NOT NULL,
        status ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
        attempts INT NOT NULL DEFAULT 0,
        next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        locked_at DATETIME DEFAULT NULL,
        last_http_status SMALLINT DEFAULT NULL,
        last_error VARCHAR(500) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        sent_at DATETIME DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_n8n_outbox_event (event_id),
        KEY idx_n8n_outbox_due (status, next_attempt_at),
        KEY idx_n8n_outbox_conv (conversation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS n8n_replies (
        id BIGINT NOT NULL AUTO_INCREMENT,
        reply_id VARCHAR(100) NOT NULL,
        conversation_id INT NOT NULL,
        channel_id INT NOT NULL,
        message_id BIGINT DEFAULT NULL,
        request_hash CHAR(64) DEFAULT NULL,
        status ENUM('reserved','sent','failed','rejected') NOT NULL DEFAULT 'reserved',
        wamid VARCHAR(100) DEFAULT NULL,
        error VARCHAR(500) DEFAULT NULL,
        attempts INT NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_n8n_replies_reply (reply_id),
        KEY idx_n8n_replies_conv (conversation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if (!$hasCol('n8n_replies', 'request_hash')) {
        $pdo->exec('ALTER TABLE n8n_replies ADD COLUMN request_hash CHAR(64) DEFAULT NULL AFTER channel_id');
    }
};
