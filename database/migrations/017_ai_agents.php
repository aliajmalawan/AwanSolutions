<?php
/**
 * 017 — AI Employees (dashboard for the AI team). ADDITIVE ONLY: three new tables, nothing existing is altered.
 *
 *   ai_agents        the AI team: name, role, responsibilities, model, platform (n8n / built-in), status.
 *                    `source` binds the three built-in agents to the inbox's own automations so their work is recorded automatically:
 *                      n8n_reply     → WhatsApp AI replies through n8n (/api/n8n/reply)
 *                      rules         → built-in greeting / keyword / away replies
 *                      lead_followup → EduPortal lead follow-up templates
 *                    Agents added by the owner (content planner, researcher …) report their work through POST /api/n8n/agent-task.
 *   ai_agent_tasks   every task an agent ran or is running: queued → running → (needs_approval →) completed | failed | cancelled.
 *                    UNIQUE (agent_id, external_id) → n8n can report the same task many times (progress updates) without duplicates.
 *                    parent_task_id records delegation (one agent handing work to another).
 *   ai_agent_events  activity feed: status changes, logs, hand-offs between agents, approvals.
 *
 * Safe to run twice (CREATE TABLE IF NOT EXISTS, INSERT IGNORE). Old application code ignores all three tables.
 * ROLLBACK (manual): database/rollback/017_ai_agents_down.sql   (back up the database first)
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_agents` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `slug` varchar(60) NOT NULL,
        `name` varchar(100) NOT NULL,
        `role` varchar(120) NOT NULL DEFAULT '',
        `description` varchar(500) DEFAULT NULL,
        `responsibilities` text DEFAULT NULL,
        `icon` varchar(40) NOT NULL DEFAULT 'fa-robot',
        `color` char(7) NOT NULL DEFAULT '#2563EB',
        `model` varchar(80) DEFAULT NULL,
        `platform` varchar(20) NOT NULL DEFAULT 'n8n',
        `workflow_url` varchar(300) DEFAULT NULL,
        `callback_url` varchar(300) DEFAULT NULL,
        `source` varchar(30) DEFAULT NULL,
        `status` varchar(10) NOT NULL DEFAULT 'active',
        `sort` int(11) NOT NULL DEFAULT 100,
        `last_seen_at` datetime DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ai_agent_slug` (`slug`),
        UNIQUE KEY `uq_ai_agent_source` (`source`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_agent_tasks` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `agent_id` int(11) NOT NULL,
        `external_id` varchar(100) DEFAULT NULL,
        `parent_task_id` bigint(20) DEFAULT NULL,
        `title` varchar(200) NOT NULL,
        `kind` varchar(40) DEFAULT NULL,
        `status` varchar(20) NOT NULL DEFAULT 'queued',
        `progress` tinyint(3) unsigned NOT NULL DEFAULT 0,
        `conversation_id` int(11) DEFAULT NULL,
        `input_summary` varchar(1000) DEFAULT NULL,
        `output` text DEFAULT NULL,
        `error` varchar(500) DEFAULT NULL,
        `decision` varchar(10) DEFAULT NULL,
        `decision_note` varchar(500) DEFAULT NULL,
        `decided_by` int(11) DEFAULT NULL,
        `decided_at` datetime DEFAULT NULL,
        `created_at` datetime NOT NULL,
        `started_at` datetime DEFAULT NULL,
        `finished_at` datetime DEFAULT NULL,
        `duration_ms` int(10) unsigned DEFAULT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_ai_task_ext` (`agent_id`,`external_id`),
        KEY `idx_ai_task_status` (`status`,`updated_at`),
        KEY `idx_ai_task_agent` (`agent_id`,`created_at`),
        KEY `idx_ai_task_conv` (`conversation_id`,`status`),
        CONSTRAINT `fk_ai_task_agent` FOREIGN KEY (`agent_id`) REFERENCES `ai_agents` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_agent_events` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `agent_id` int(11) NOT NULL,
        `task_id` bigint(20) DEFAULT NULL,
        `to_agent_id` int(11) DEFAULT NULL,
        `kind` varchar(20) NOT NULL DEFAULT 'log',
        `message` varchar(500) NOT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_ai_event_time` (`created_at`),
        KEY `idx_ai_event_agent` (`agent_id`,`created_at`),
        CONSTRAINT `fk_ai_event_agent` FOREIGN KEY (`agent_id`) REFERENCES `ai_agents` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // The three agents that already work inside the inbox. INSERT IGNORE: re-running never duplicates or overwrites owner edits.
    $seed = $pdo->prepare("INSERT IGNORE INTO ai_agents (slug,name,role,description,responsibilities,icon,color,model,platform,source,sort,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())");
    $seed->execute(['whatsapp-ai', 'WhatsApp AI Agent', 'Customer support & sales replies',
        'Answers customer messages on WhatsApp numbers set to "AI (n8n)", using your n8n workflow.',
        "Reply to new customer messages within seconds\nAnswer questions about courses, fees and admissions\nCollect lead details and hand over to a human when asked",
        'fa-comments', '#16A34A', null, 'n8n', 'n8n_reply', 10]);
    $seed->execute(['rules-assistant', 'Rules Assistant', 'Greetings, keywords & away messages',
        'Sends the built-in automatic replies configured under Automation Settings.',
        "Greet new customers\nAnswer keyword questions instantly\nSend the away message outside business hours",
        'fa-list-check', '#001C3E', 'Rule-based (no AI model)', 'builtin', 'rules', 20]);
    $seed->execute(['lead-followup', 'Lead Follow-up Agent', 'EduPortal lead follow-ups',
        'Contacts new EduPortal leads with approved templates and follows up on a schedule until they reply.',
        "Send the first message to every new lead\nFollow up on schedule until the lead replies\nStop on reply, opt-out or human takeover",
        'fa-user-plus', '#E7A410', 'Approved templates', 'builtin', 'lead_followup', 30]);
};
