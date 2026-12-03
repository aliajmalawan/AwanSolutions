<?php
/**
 * 009 — Conversation follow-up flag (automation module).
 *  conversations.follow_up_at / follow_up_reason: set by an agent ("mark for follow-up") or by the scheduled automation
 *  (customer waiting too long without a human reply); cleared manually or when the conversation is resolved.
 * Idempotent.
 */
return function (PDO $pdo): void {
    $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
    $hasCol = fn(string $c) => (bool)$one('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=? AND table_name=? AND column_name=?', [$db, 'conversations', $c]);
    $hasIdx = fn(string $i) => (bool)$one('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=? AND table_name=? AND index_name=?', [$db, 'conversations', $i]);
    if (!$hasCol('follow_up_at')) $pdo->exec('ALTER TABLE conversations ADD COLUMN follow_up_at TIMESTAMP NULL DEFAULT NULL');
    if (!$hasCol('follow_up_reason')) $pdo->exec('ALTER TABLE conversations ADD COLUMN follow_up_reason VARCHAR(160) NULL DEFAULT NULL');
    if (!$hasIdx('idx_conv_followup')) $pdo->exec('ALTER TABLE conversations ADD INDEX idx_conv_followup (follow_up_at)');
};
