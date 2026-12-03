<?php
/**
 * 010 — Fixed-window rate limiter storage (API and webhook throttling; no Redis needed).
 * Idempotent. Old windows are purged opportunistically by rate_limit().
 */
return function (PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS rate_limits (
        bucket VARCHAR(120) NOT NULL,
        window_start INT UNSIGNED NOT NULL,
        hits INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (bucket, window_start),
        KEY idx_rl_window (window_start)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
};
