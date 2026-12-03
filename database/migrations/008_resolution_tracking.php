<?php
/**
 * 008 — Resolution tracking for reports.
 *  conversations.resolved_at / resolved_by_user_id: set when a conversation is marked resolved, cleared when it is reopened,
 *  so "resolved in period" and per-agent resolutions can be reported accurately (status alone only says what it is NOW).
 * Idempotent; existing resolved (status = 'closed') conversations are back-filled with their last activity time.
 */
return function (PDO $pdo): void {
    $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
    $hasCol = fn(string $c) => (bool)$one('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=? AND table_name=? AND column_name=?', [$db, 'conversations', $c]);
    $hasIdx = fn(string $i) => (bool)$one('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=? AND table_name=? AND index_name=?', [$db, 'conversations', $i]);
    $hasFk = fn(string $f) => (bool)$one("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema=? AND table_name='conversations' AND constraint_name=? AND constraint_type='FOREIGN KEY'", [$db, $f]);

    if (!$hasCol('resolved_at')) $pdo->exec('ALTER TABLE conversations ADD COLUMN resolved_at TIMESTAMP NULL DEFAULT NULL');
    if (!$hasCol('resolved_by_user_id')) $pdo->exec('ALTER TABLE conversations ADD COLUMN resolved_by_user_id INT(11) NULL DEFAULT NULL');
    if (!$hasIdx('idx_conv_resolved')) $pdo->exec('ALTER TABLE conversations ADD INDEX idx_conv_resolved (resolved_at)');
    if (!$hasFk('fk_conv_resolver')) $pdo->exec('ALTER TABLE conversations ADD CONSTRAINT fk_conv_resolver FOREIGN KEY (resolved_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
    $pdo->exec("UPDATE conversations SET resolved_at = COALESCE(last_message_at, updated_at, created_at) WHERE status='closed' AND resolved_at IS NULL");
};
