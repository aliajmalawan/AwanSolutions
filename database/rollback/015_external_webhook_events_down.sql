-- ROLLBACK for migration 015_external_webhook_events.php  (run manually in phpMyAdmin / mysql; BACK UP THE DATABASE FIRST)
-- Effects: removes the stored EduPortal webhook events only. Contacts, external_leads links, conversations and messages are NOT touched.
-- Afterwards deploy the pre-015 application code (and remove the webhook URL from EduPortal, or it will get 404s and keep retrying).
DROP TABLE IF EXISTS external_webhook_events;
DELETE FROM migrations WHERE name = '015_external_webhook_events.php';
