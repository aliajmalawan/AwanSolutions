-- Rollback for 018_ai_agent_roster.php (back up the database first).
-- Removes the planned roles that never received a task, and the department column. Renamed built-in agents keep their new names.
DELETE a FROM ai_agents a LEFT JOIN ai_agent_tasks t ON t.agent_id = a.id
 WHERE a.status = 'planned' AND a.source IS NULL AND t.id IS NULL
   AND a.slug IN ('sales-agent','social-media-manager','ai-content-creator','software-developer','qa-engineer','security-reviewer','software-architect');
ALTER TABLE ai_agents DROP COLUMN department;
ALTER TABLE ai_agent_events DROP COLUMN status;
UPDATE ai_agent_tasks SET progress = 0 WHERE progress IS NULL;
ALTER TABLE ai_agent_tasks MODIFY progress tinyint(3) unsigned NOT NULL DEFAULT 0;
DELETE FROM migrations WHERE name = '018_ai_agent_roster.php';
