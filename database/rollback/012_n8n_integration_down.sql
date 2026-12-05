-- ROLLBACK for migration 012_n8n_integration.php  (run manually in phpMyAdmin / mysql; BACK UP THE DATABASE FIRST)
-- Effects: removes the n8n outbox and reply-guard tables and the five columns added by 012.
-- Messages, conversations and channels themselves are kept. Afterwards deploy the pre-012 application code.
-- (Old code does not need these objects, so if you only want to turn the integration OFF, set every channel's
--  automation_mode to 'rules' instead: UPDATE whatsapp_channels SET automation_mode='rules';)

DROP TABLE IF EXISTS n8n_outbox;
DROP TABLE IF EXISTS n8n_replies;
ALTER TABLE messages DROP COLUMN sender_type;
ALTER TABLE conversations DROP COLUMN ai_paused_at, DROP COLUMN ai_paused_reason, DROP COLUMN ai_paused;
ALTER TABLE whatsapp_channels DROP COLUMN automation_mode;
DELETE FROM migrations WHERE name = '012_n8n_integration.php';
