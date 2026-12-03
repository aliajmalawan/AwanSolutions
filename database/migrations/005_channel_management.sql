-- WhatsApp channel management: business details, default channel, API and webhook status tracking

ALTER TABLE channels
  ADD COLUMN business_name VARCHAR(150) NULL AFTER name,
  ADD COLUMN meta_business_id VARCHAR(50) NULL AFTER waba_id,
  ADD COLUMN description VARCHAR(500) NULL AFTER meta_business_id,
  ADD COLUMN token_hint VARCHAR(8) NULL AFTER access_token,
  ADD COLUMN is_default TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
  ADD COLUMN verified_name VARCHAR(150) NULL,
  ADD COLUMN quality_rating VARCHAR(20) NULL,
  ADD COLUMN api_status ENUM('unknown','connected','error') NOT NULL DEFAULT 'unknown',
  ADD COLUMN api_error VARCHAR(300) NULL,
  ADD COLUMN api_checked_at DATETIME NULL,
  ADD COLUMN webhook_status ENUM('unknown','subscribed','not_subscribed','error') NOT NULL DEFAULT 'unknown',
  ADD COLUMN webhook_error VARCHAR(300) NULL,
  ADD COLUMN webhook_checked_at DATETIME NULL,
  ADD COLUMN last_webhook_at DATETIME NULL,
  ADD INDEX idx_channels_waba (waba_id);

UPDATE channels SET is_default=1 WHERE status='active' ORDER BY id LIMIT 1;
