-- Rollback for 019_social_media_department.php (back up the database first).
-- social_accounts / social_posts are empty in this phase; dropping them loses nothing.
DELETE a FROM ai_agents a LEFT JOIN ai_agent_tasks t ON t.agent_id = a.id
 WHERE a.slug IN ('content-repurposing-ai','dm-automation-agent') AND a.status = 'planned' AND t.id IS NULL;
UPDATE ai_agents SET department = 'Marketing' WHERE slug IN ('social-media-manager','ai-content-creator') AND department = 'Social Media';
DROP TABLE IF EXISTS social_posts;
DROP TABLE IF EXISTS social_accounts;
DROP TABLE IF EXISTS ai_departments;
DELETE FROM migrations WHERE name = '019_social_media_department.php';
