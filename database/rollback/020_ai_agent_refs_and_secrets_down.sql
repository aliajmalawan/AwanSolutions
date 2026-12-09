-- Rollback for 020_ai_agent_refs_and_secrets.php (back up the database first).
-- Encrypted approval callbacks are dropped: re-enter them on each AI employee after rolling back.
DROP TABLE IF EXISTS ai_agent_task_refs;
ALTER TABLE ai_agents DROP COLUMN callback_enc;
DELETE FROM migrations WHERE name = '020_ai_agent_refs_and_secrets.php';
