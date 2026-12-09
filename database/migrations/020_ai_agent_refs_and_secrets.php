<?php
/**
 * 020 — AI Employees: execution references + encrypted approval callbacks. ADDITIVE. Requires 017–019.
 *
 *   ai_agent_task_refs   every external id a task is linked to, so an execution can be traced end to end:
 *                          n8n_event        X-Awan-Event-Id of the message.received event sent to n8n (n8n_outbox.event_id)
 *                          n8n_execution    n8n's own execution id, when the workflow reports it ("execution_id")
 *                          n8n_workflow     n8n workflow id ("workflow_id")
 *                          n8n_reply        reply_id n8n used on /api/n8n/reply (n8n_replies.reply_id)
 *                          inbox_message    messages.id in the inbox (customer message / reply / automatic reply)
 *                          whatsapp_message Meta wamid of the WhatsApp message
 *                          lead_followup    lead_followups.id
 *                        UNIQUE (task_id, system, ref): reporting the same reference twice is harmless.
 *   ai_agents.callback_enc   the approval callback URL, encrypted with APP_KEY (AES-256-GCM, App\Services\EncryptionService) like
 *                            every other credential. An n8n webhook URL lets anyone trigger the workflow, so it is a secret:
 *                            it is never rendered in HTML / JS / API responses again. The old plain column `callback_url`
 *                            is emptied (kept, always NULL, so older code keeps working).
 *
 * ROLLBACK (manual): database/rollback/020_ai_agent_refs_and_secrets_down.sql (re-enter callbacks afterwards)
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_agent_task_refs` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `task_id` bigint(20) NOT NULL,
        `system` varchar(30) NOT NULL,
        `ref` varchar(150) NOT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ai_task_ref` (`task_id`,`system`,`ref`),
        KEY `idx_ai_ref_lookup` (`system`,`ref`),
        CONSTRAINT `fk_ai_ref_task` FOREIGN KEY (`task_id`) REFERENCES `ai_agent_tasks` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_agents' AND COLUMN_NAME='callback_enc'")->fetchColumn();
    if (!$has) $pdo->exec("ALTER TABLE ai_agents ADD COLUMN `callback_enc` text DEFAULT NULL AFTER `callback_url`");

    // move any plain callback URL into the encrypted column
    $rows = $pdo->query("SELECT id, callback_url FROM ai_agents WHERE callback_url IS NOT NULL AND callback_url <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $enc = \App\Services\EncryptionService::encrypt((string)$r['callback_url']); // throws with a clear message when APP_KEY is missing / weak
        $pdo->prepare('UPDATE ai_agents SET callback_enc=?, callback_url=NULL WHERE id=?')->execute([$enc, $r['id']]);
    }
};
