-- Rollback for 017_ai_agents.php — removes the AI Employees tables and their history. Back up the database first.
DROP TABLE IF EXISTS `ai_agent_events`;
DROP TABLE IF EXISTS `ai_agent_tasks`;
DROP TABLE IF EXISTS `ai_agents`;
DELETE FROM `migrations` WHERE `name` = '017_ai_agents.php';
