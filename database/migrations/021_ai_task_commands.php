<?php
/**
 * 021 — AI Employee Command Center queue.
 *
 * Stores administrator instructions for a future AI Task Orchestrator. This
 * table is intentionally separate from ai_agent_tasks because the orchestrator
 * has not selected or routed the task to an employee yet.
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `ai_task_commands` (
        `id` bigint(20) NOT NULL AUTO_INCREMENT,
        `user_id` int(11) DEFAULT NULL,
        `instruction` varchar(3000) NOT NULL,
        `input_type` varchar(10) NOT NULL,
        `audio_path` varchar(300) DEFAULT NULL,
        `status` varchar(20) NOT NULL DEFAULT 'queued',
        `created_at` datetime NOT NULL,
        `updated_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_ai_command_user_time` (`user_id`,`created_at`),
        KEY `idx_ai_command_status` (`status`,`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
