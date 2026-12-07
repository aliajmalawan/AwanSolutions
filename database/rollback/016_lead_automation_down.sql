-- ROLLBACK for migration 016_lead_automation.php  (run manually in phpMyAdmin / mysql; BACK UP THE DATABASE FIRST)
-- Effects: removes the follow-up schedule/history and the opt-out list only. Contacts, conversations and messages (including messages already sent) are NOT touched.
-- Before rolling back, turn "AI lead automation" off (Integrations → EduPortal → AI lead automation), then deploy the pre-016 application code.
-- NOTE: dropping contact_optouts forgets who asked not to be messaged; export it first if automation is ever used again.
DROP TABLE IF EXISTS lead_followups;
DROP TABLE IF EXISTS contact_optouts;
DELETE FROM migrations WHERE name = '016_lead_automation.php';
