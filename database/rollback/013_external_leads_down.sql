-- ROLLBACK for migration 013_external_leads.php  (run manually in phpMyAdmin / mysql; BACK UP THE DATABASE FIRST)
-- Effects: removes the link table only. Contacts, conversations and messages are NOT touched; imported contacts stay
-- (their EduPortal block in contacts.notes stays too). Afterwards deploy the pre-013 application code.
DROP TABLE IF EXISTS external_leads;
DELETE FROM migrations WHERE name = '013_external_leads.php';
