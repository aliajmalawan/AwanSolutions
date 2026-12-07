-- ROLLBACK for migration 014_external_sync.php  (run manually in phpMyAdmin / mysql; BACK UP THE DATABASE FIRST)
-- Effects: removes the sync history + failed-record tables only. Contacts, external_leads links, conversations and messages are NOT touched.
-- Afterwards deploy the pre-014 application code.
DROP TABLE IF EXISTS external_sync_failures;
DROP TABLE IF EXISTS external_sync_runs;
DELETE FROM migrations WHERE name = '014_external_sync.php';
