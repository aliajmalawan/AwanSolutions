-- Awan Solutions: multi-number WhatsApp inbox schema (builds on 001)

ALTER TABLE users
  ADD COLUMN status ENUM('active','disabled') NOT NULL DEFAULT 'active' AFTER role,
  ADD COLUMN last_login_at TIMESTAMP NULL AFTER status;

ALTER TABLE channels
  ADD COLUMN waba_id VARCHAR(50) NULL AFTER phone_number_id,
  ADD COLUMN display_phone VARCHAR(30) NULL AFTER waba_id,
  ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT '#25D366' AFTER display_phone,
  ADD COLUMN status ENUM('active','inactive') NOT NULL DEFAULT 'active' AFTER color,
  ADD UNIQUE KEY uq_channels_phone_number_id (phone_number_id);

CREATE TABLE IF NOT EXISTS agent_channels (
  user_id INT NOT NULL,
  channel_id INT NOT NULL,
  PRIMARY KEY (user_id, channel_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (channel_id) REFERENCES channels(id) ON DELETE CASCADE
);

ALTER TABLE contacts
  ADD COLUMN email VARCHAR(150) NULL AFTER name,
  ADD COLUMN notes TEXT NULL AFTER email,
  ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

ALTER TABLE conversations
  MODIFY status ENUM('open','pending','closed') NOT NULL DEFAULT 'open',
  ADD COLUMN unread_count INT NOT NULL DEFAULT 0,
  ADD COLUMN last_inbound_at TIMESTAMP NULL,
  ADD COLUMN last_message_preview VARCHAR(255) NULL,
  ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  ADD UNIQUE KEY uq_conv_channel_contact (channel_id, contact_id),
  ADD KEY idx_conv_last (last_message_at),
  ADD KEY idx_conv_agent (agent_id),
  ADD FOREIGN KEY fk_conv_agent (agent_id) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE messages
  ADD COLUMN sent_by INT NULL,
  ADD COLUMN is_internal TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN media_id VARCHAR(100) NULL,
  ADD COLUMN media_mime VARCHAR(100) NULL,
  ADD COLUMN media_filename VARCHAR(255) NULL,
  ADD COLUMN error TEXT NULL,
  ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  ADD KEY idx_msg_conv (conversation_id, id);

ALTER TABLE templates
  ADD COLUMN channel_id INT NULL AFTER id,
  ADD COLUMN category VARCHAR(30) NULL,
  ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'APPROVED',
  ADD COLUMN param_count INT NOT NULL DEFAULT 0,
  ADD UNIQUE KEY uq_tpl (channel_id, name, language),
  ADD FOREIGN KEY fk_tpl_channel (channel_id) REFERENCES channels(id) ON DELETE CASCADE;
