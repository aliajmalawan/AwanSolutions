-- Durable webhook inbox: every verified delivery is stored first (original payload kept for debugging), then processed

CREATE TABLE IF NOT EXISTS webhook_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_key CHAR(64) NOT NULL,
  channel_id INT NULL,
  phone_number_ids VARCHAR(255) NULL,
  event_types VARCHAR(255) NULL,
  payload MEDIUMTEXT NOT NULL,
  status ENUM('pending','processing','processed','failed','ignored') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at DATETIME NULL,
  error VARCHAR(500) NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  UNIQUE KEY uq_event_key (event_key),
  KEY idx_events_status (status, next_attempt_at),
  KEY idx_events_channel (channel_id, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
