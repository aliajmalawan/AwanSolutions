<?php
/**
 * 007 — Normalised schema.
 *
 *  users.role (ENUM)            → roles + users.role_id (FK)
 *  role_permissions (role,key)  → permissions + role_permissions (role_id, permission_id) holding the GRANTED set
 *  channels                     → whatsapp_channels (channel_name, display_phone_number, business_id, encrypted_access_token, is_active)
 *  messages                     → channel_id/contact_id denormalised for fast queries, wamid, message_type, message_body,
 *                                 error_message, sent_by_user_id, timestamp; media moved to message_media; notes moved to internal_notes
 *  conversations.agent_id       → assigned_agent_id (+ priority, updated_at, composite indexes for the inbox queries)
 *  templates                    → message_templates (template_name, components_json)
 *  webhook_events / api_logs / audit_logs → spec column names, foreign keys
 *  new: message_media, message_status_logs, conversation_assignments, internal_notes
 *
 * Written as PHP (not plain SQL) so every step can check the live schema first: it is safe to re-run after a partial failure
 * and works on both MySQL 8 and MariaDB (no RENAME COLUMN / IF [NOT] EXISTS column clauses).
 */
return function (PDO $pdo): void {
    $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
    $hasTable = fn(string $t) => (bool)$one('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=? AND table_name=?', [$db, $t]);
    $hasCol   = fn(string $t, string $c) => (bool)$one('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=? AND table_name=? AND column_name=?', [$db, $t, $c]);
    $hasIdx   = fn(string $t, string $i) => (bool)$one('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=? AND table_name=? AND index_name=?', [$db, $t, $i]);
    $hasFk    = fn(string $t, string $f) => (bool)$one("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema=? AND table_name=? AND constraint_name=? AND constraint_type='FOREIGN KEY'", [$db, $t, $f]);
    $x = fn(string $sql) => $pdo->exec($sql);
    $addCol = function (string $t, string $c, string $def) use ($hasCol, $x) { if (!$hasCol($t, $c)) $x("ALTER TABLE `$t` ADD COLUMN `$c` $def"); };
    $dropCol = function (string $t, string $c) use ($hasCol, $x) { if ($hasCol($t, $c)) $x("ALTER TABLE `$t` DROP COLUMN `$c`"); };
    $rename = function (string $t, string $old, string $new, string $def) use ($hasCol, $x) { if ($hasCol($t, $old) && !$hasCol($t, $new)) $x("ALTER TABLE `$t` CHANGE COLUMN `$old` `$new` $def"); };
    $addIdx = function (string $t, string $name, string $cols, bool $unique = false) use ($hasIdx, $x) { if (!$hasIdx($t, $name)) $x('ALTER TABLE `' . $t . '` ADD ' . ($unique ? 'UNIQUE ' : '') . "INDEX `$name` ($cols)"); };
    $dropIdx = function (string $t, string $name) use ($hasIdx, $x) { if ($hasIdx($t, $name)) $x("ALTER TABLE `$t` DROP INDEX `$name`"); };
    $addFk = function (string $t, string $name, string $col, string $refTable, string $onDelete) use ($hasFk, $x) {
        if (!$hasFk($t, $name)) $x("ALTER TABLE `$t` ADD CONSTRAINT `$name` FOREIGN KEY (`$col`) REFERENCES `$refTable` (`id`) ON DELETE $onDelete");
    };
    $dropFk = function (string $t, string $name) use ($hasFk, $x) { if ($hasFk($t, $name)) $x("ALTER TABLE `$t` DROP FOREIGN KEY `$name`"); };
    $tail = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    // ---- 1. roles, permissions, role_permissions ------------------------------------------------
    $x("CREATE TABLE IF NOT EXISTS roles (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          name VARCHAR(30) NOT NULL,
          UNIQUE KEY uq_roles_name (name)) $tail");
    foreach (array_keys(App\Models\Permissions::ROLES) as $r) $pdo->prepare('INSERT IGNORE INTO roles (name) VALUES (?)')->execute([$r]);

    $x("CREATE TABLE IF NOT EXISTS permissions (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          permission_key VARCHAR(60) NOT NULL,
          description VARCHAR(255) NULL,
          UNIQUE KEY uq_permissions_key (permission_key)) $tail");
    $ins = $pdo->prepare('INSERT INTO permissions (permission_key, description) VALUES (?, ?) ON DUPLICATE KEY UPDATE description=VALUES(description)');
    foreach (App\Models\Permissions::ALL as $key => [$label]) $ins->execute([$key, $label]);

    if ($hasCol('role_permissions', 'role')) { // old shape: (role, permission, allowed) = overrides on top of code defaults
        $over = [];
        foreach ($pdo->query('SELECT role, permission, allowed FROM role_permissions') as $r) $over[$r['role']][$r['permission']] = (bool)$r['allowed'];
        $x('DROP TABLE role_permissions');
    } else {
        $over = null;
    }
    $x("CREATE TABLE IF NOT EXISTS role_permissions (
          role_id INT UNSIGNED NOT NULL,
          permission_id INT UNSIGNED NOT NULL,
          PRIMARY KEY (role_id, permission_id),
          KEY idx_rp_permission (permission_id),
          CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE,
          CONSTRAINT fk_rp_permission FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE) $tail");
    if ($over !== null || (int)$one('SELECT COUNT(*) FROM role_permissions') === 0) { // keep the effective grants, or seed the defaults
        $roleId = $pdo->query('SELECT name, id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
        $permId = $pdo->query('SELECT permission_key, id FROM permissions')->fetchAll(PDO::FETCH_KEY_PAIR);
        $grant = $pdo->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
        $defaults = App\Models\Permissions::defaults();
        foreach (array_keys(App\Models\Permissions::ROLES) as $role) {
            foreach (array_keys(App\Models\Permissions::ALL) as $p) {
                $on = $role === 'super_admin' ? true
                    : (in_array($p, App\Models\Permissions::LOCKED, true) ? false : ($over[$role][$p] ?? in_array($p, $defaults[$role] ?? [], true)));
                if ($on) $grant->execute([$roleId[$role], $permId[$p]]);
            }
        }
    }

    // ---- 2. users.role → role_id --------------------------------------------------------------------
    $addCol('users', 'role_id', 'INT UNSIGNED NULL AFTER password');
    if ($hasCol('users', 'role')) {
        $x('UPDATE users u JOIN roles r ON r.name = u.role SET u.role_id = r.id WHERE u.role_id IS NULL');
        $x("UPDATE users SET role_id = (SELECT id FROM roles WHERE name='agent') WHERE role_id IS NULL");
    }
    $x('ALTER TABLE users MODIFY role_id INT UNSIGNED NOT NULL');
    $addFk('users', 'fk_users_role', 'role_id', 'roles', 'RESTRICT');
    $dropCol('users', 'role');
    $rename('users', 'last_login_at', 'last_login', 'TIMESTAMP NULL DEFAULT NULL');
    $addCol('users', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    $addIdx('users', 'idx_users_role_status', 'role_id, status');

    // ---- 3. channels → whatsapp_channels -------------------------------------------------------------
    if ($hasTable('channels') && !$hasTable('whatsapp_channels')) $x('RENAME TABLE channels TO whatsapp_channels');
    $rename('whatsapp_channels', 'name', 'channel_name', 'VARCHAR(100) NOT NULL');
    $rename('whatsapp_channels', 'display_phone', 'display_phone_number', 'VARCHAR(30) NULL');
    $rename('whatsapp_channels', 'meta_business_id', 'business_id', 'VARCHAR(50) NULL');
    $rename('whatsapp_channels', 'access_token', 'encrypted_access_token', 'TEXT NOT NULL');
    $addCol('whatsapp_channels', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1');
    if ($hasCol('whatsapp_channels', 'status')) {
        $x("UPDATE whatsapp_channels SET is_active = (status='active')");
        $dropCol('whatsapp_channels', 'status');
    }
    $addCol('whatsapp_channels', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    $addIdx('whatsapp_channels', 'idx_wc_active', 'is_active');

    // ---- 4. contacts -------------------------------------------------------------------------------------
    $addCol('contacts', 'phone_number', 'VARCHAR(32) NULL AFTER wa_id');
    $addCol('contacts', 'profile_picture', 'VARCHAR(500) NULL AFTER phone_number');
    $x("UPDATE contacts SET phone_number = CONCAT('+', wa_id) WHERE phone_number IS NULL");

    // ---- 5. conversations ---------------------------------------------------------------------------------
    $dropFk('conversations', 'fk_conv_agent');
    $rename('conversations', 'agent_id', 'assigned_agent_id', 'INT NULL');
    $addFk('conversations', 'fk_conv_agent', 'assigned_agent_id', 'users', 'SET NULL');
    $addCol('conversations', 'priority', "ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal' AFTER status");
    $addCol('conversations', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    // Inbox queries: "my open chats", "chats on this number", "open/closed by recency", "unread on this number"
    $addIdx('conversations', 'idx_conv_agent_status', 'assigned_agent_id, status, last_message_at'); // also serves the FK
    $dropIdx('conversations', 'idx_conv_agent');
    $addIdx('conversations', 'idx_conv_channel_status', 'channel_id, status, last_message_at');
    $addIdx('conversations', 'idx_conv_status_last', 'status, last_message_at');
    $addIdx('conversations', 'idx_conv_channel_unread', 'channel_id, unread_count');
    $addIdx('conversations', 'idx_conv_team_status', 'team_id, status');

    // ---- 6. message_media, internal_notes, message_status_logs, conversation_assignments (new) ------------
    $x("CREATE TABLE IF NOT EXISTS internal_notes (
          id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          conversation_id INT NOT NULL,
          user_id INT NULL,
          note TEXT NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_notes_conv (conversation_id, id),
          KEY idx_notes_user (user_id),
          CONSTRAINT fk_notes_conv FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
          CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL) $tail");

    $x("CREATE TABLE IF NOT EXISTS conversation_assignments (
          id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          conversation_id INT NOT NULL,
          agent_id INT NULL,
          assigned_by INT NULL,
          assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_assign_conv (conversation_id, assigned_at),
          KEY idx_assign_agent (agent_id, assigned_at),
          KEY idx_assign_by (assigned_by),
          CONSTRAINT fk_assign_conv FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
          CONSTRAINT fk_assign_agent FOREIGN KEY (agent_id) REFERENCES users (id) ON DELETE SET NULL,
          CONSTRAINT fk_assign_by FOREIGN KEY (assigned_by) REFERENCES users (id) ON DELETE SET NULL) $tail");
    if ((int)$one('SELECT COUNT(*) FROM conversation_assignments') === 0) { // history starts from today's assignments
        $x('INSERT INTO conversation_assignments (conversation_id, agent_id, assigned_by, assigned_at)
            SELECT id, assigned_agent_id, NULL, COALESCE(last_message_at, created_at) FROM conversations WHERE assigned_agent_id IS NOT NULL');
    }

    // ---- 7. messages ------------------------------------------------------------------------------------------
    $addCol('messages', 'channel_id', 'INT NULL AFTER conversation_id');
    $addCol('messages', 'contact_id', 'INT NULL AFTER channel_id');
    $x('UPDATE messages m JOIN conversations c ON c.id = m.conversation_id SET m.channel_id = c.channel_id, m.contact_id = c.contact_id WHERE m.channel_id IS NULL OR m.contact_id IS NULL');
    $x('ALTER TABLE messages MODIFY channel_id INT NOT NULL, MODIFY contact_id INT NOT NULL');
    $rename('messages', 'wa_message_id', 'wamid', 'VARCHAR(100) NULL');
    $dropIdx('messages', 'wa_message_id');
    $addIdx('messages', 'uq_messages_wamid', 'wamid', true);
    $rename('messages', 'type', 'message_type', "VARCHAR(20) NOT NULL DEFAULT 'text'");
    $rename('messages', 'body', 'message_body', 'TEXT NULL');
    $rename('messages', 'error', 'error_message', 'TEXT NULL');
    $rename('messages', 'sent_by', 'sent_by_user_id', 'INT NULL');
    $addCol('messages', 'timestamp', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER sent_by_user_id');
    if ($hasCol('messages', 'is_internal')) $x('UPDATE messages SET `timestamp` = created_at'); // message time = what the old created_at held

    // message_media, then move media columns into it
    $x("CREATE TABLE IF NOT EXISTS message_media (
          id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          message_id BIGINT NOT NULL,
          media_id VARCHAR(100) NULL,
          file_name VARCHAR(255) NULL,
          mime_type VARCHAR(100) NULL,
          file_size BIGINT UNSIGNED NULL,
          storage_path VARCHAR(255) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_media_message (message_id),
          KEY idx_media_media_id (media_id),
          CONSTRAINT fk_media_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE) $tail");
    if ($hasCol('messages', 'media_path')) {
        $root = realpath(__DIR__ . '/../../storage/media') ?: '';
        $ins = $pdo->prepare('INSERT IGNORE INTO message_media (message_id, media_id, file_name, mime_type, file_size, storage_path) VALUES (?,?,?,?,?,?)');
        $rows = $pdo->query('SELECT id, media_id, media_filename, media_mime, media_path FROM messages
                             WHERE media_path IS NOT NULL OR media_id IS NOT NULL OR media_filename IS NOT NULL')->fetchAll();
        foreach ($rows as $m) {
            $size = ($m['media_path'] && $root && is_file("$root/{$m['media_path']}")) ? filesize("$root/{$m['media_path']}") : null;
            $ins->execute([$m['id'], $m['media_id'], $m['media_filename'], $m['media_mime'], $size, $m['media_path']]);
        }
        $dropCol('messages', 'media_path');
        $dropCol('messages', 'media_mime');
        $dropCol('messages', 'media_filename');
    }

    // internal notes were stored as messages with is_internal=1 → move them (oldest first), then delete from messages
    if ($hasCol('messages', 'is_internal')) {
        $x("INSERT INTO internal_notes (conversation_id, user_id, note, created_at)
            SELECT conversation_id, sent_by_user_id, COALESCE(message_body, ''), created_at FROM messages WHERE is_internal = 1 ORDER BY id");
        $x('DELETE FROM messages WHERE is_internal = 1');
        $dropCol('messages', 'is_internal');
    }
    $x("UPDATE messages SET message_type = 'text' WHERE message_type IS NULL OR message_type = ''");

    $addFk('messages', 'fk_messages_channel', 'channel_id', 'whatsapp_channels', 'RESTRICT');
    $addFk('messages', 'fk_messages_contact', 'contact_id', 'contacts', 'RESTRICT');
    $addFk('messages', 'fk_messages_sender', 'sent_by_user_id', 'users', 'SET NULL');
    // Thread paging (conversation_id,id) already exists; add the time-based indexes used by reports/dashboards
    $addIdx('messages', 'idx_msg_conv_ts', 'conversation_id, `timestamp`');
    $addIdx('messages', 'idx_msg_dir_ts', 'direction, `timestamp`');
    $addIdx('messages', 'idx_msg_channel_ts', 'channel_id, `timestamp`');
    $addIdx('messages', 'idx_msg_sender_ts', 'sent_by_user_id, `timestamp`');
    $addIdx('messages', 'idx_msg_contact', 'contact_id');
    $addIdx('messages', 'idx_msg_status', 'status');

    $x("CREATE TABLE IF NOT EXISTS message_status_logs (
          id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          message_id BIGINT NOT NULL,
          wamid VARCHAR(100) NOT NULL,
          status VARCHAR(20) NOT NULL,
          status_timestamp TIMESTAMP NULL DEFAULT NULL,
          error_code INT NULL,
          error_details VARCHAR(500) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_status_wamid_status (wamid, status),
          KEY idx_status_message (message_id, status_timestamp),
          CONSTRAINT fk_status_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE) $tail");

    // ---- 8. templates → message_templates --------------------------------------------------------------------
    if ($hasTable('templates') && !$hasTable('message_templates')) $x('RENAME TABLE templates TO message_templates');
    $rename('message_templates', 'name', 'template_name', 'VARCHAR(100) NOT NULL');
    $addCol('message_templates', 'components_json', 'MEDIUMTEXT NULL');
    $addCol('message_templates', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

    // ---- 9. webhook_events / api_logs / audit_logs -----------------------------------------------------------
    $rename('webhook_events', 'event_key', 'event_hash', 'CHAR(64) NOT NULL');
    $rename('webhook_events', 'event_types', 'event_type', 'VARCHAR(255) NULL');
    $rename('webhook_events', 'payload', 'payload_json', 'MEDIUMTEXT NOT NULL');
    $rename('webhook_events', 'status', 'processing_status', "ENUM('pending','processing','processed','failed','ignored') NOT NULL DEFAULT 'pending'");
    $rename('webhook_events', 'attempts', 'retry_count', 'TINYINT UNSIGNED NOT NULL DEFAULT 0');
    $rename('webhook_events', 'error', 'error_message', 'VARCHAR(500) NULL');
    $dropIdx('webhook_events', 'uq_event_key');
    $addIdx('webhook_events', 'uq_webhook_event_hash', 'event_hash', true);
    $x('UPDATE webhook_events SET channel_id = NULL WHERE channel_id IS NOT NULL AND channel_id NOT IN (SELECT id FROM whatsapp_channels)');
    $addFk('webhook_events', 'fk_webhook_channel', 'channel_id', 'whatsapp_channels', 'SET NULL');

    $rename('api_logs', 'error', 'response_summary', 'VARCHAR(500) NULL');
    $x('UPDATE api_logs SET channel_id = NULL WHERE channel_id IS NOT NULL AND channel_id NOT IN (SELECT id FROM whatsapp_channels)');
    $addFk('api_logs', 'fk_apilogs_channel', 'channel_id', 'whatsapp_channels', 'SET NULL');
    $addIdx('api_logs', 'idx_api_channel_created', 'channel_id, created_at');

    $rename('audit_logs', 'entity', 'entity_type', 'VARCHAR(40) NULL');
    $rename('audit_logs', 'ip', 'ip_address', 'VARCHAR(45) NULL');
    $x('UPDATE audit_logs SET user_id = NULL WHERE user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM users)'); // keeps user_name for the trail
    $addFk('audit_logs', 'fk_audit_user', 'user_id', 'users', 'SET NULL');
    $addIdx('audit_logs', 'idx_audit_entity', 'entity_type, entity_id');
    $addIdx('audit_logs', 'idx_audit_user_created', 'user_id, created_at');
};
