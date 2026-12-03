-- Four roles, DB-backed login throttling, editable role permissions, forced password change

ALTER TABLE users
  MODIFY role ENUM('super_admin','admin','manager','agent') NOT NULL DEFAULT 'agent',
  ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER password,
  ADD COLUMN password_changed_at TIMESTAMP NULL AFTER must_change_password,
  ADD COLUMN last_login_ip VARCHAR(45) NULL AFTER last_login_at;

UPDATE users SET role='super_admin', must_change_password=1 WHERE role='admin' ORDER BY id LIMIT 1;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  email VARCHAR(150) NOT NULL DEFAULT '',
  success TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_la_ip (ip, created_at),
  KEY idx_la_email (email, created_at)
);

CREATE TABLE IF NOT EXISTS role_permissions (
  role VARCHAR(20) NOT NULL,
  permission VARCHAR(60) NOT NULL,
  allowed TINYINT(1) NOT NULL,
  PRIMARY KEY (role, permission)
);

INSERT INTO settings (skey, svalue) VALUES ('agent_see_unassigned', '0') ON DUPLICATE KEY UPDATE skey=skey;
