<?php
namespace App\Services;

/** Records every Graph API call and webhook delivery (metadata only: no tokens, no message content). */
class ApiLogService
{
    public static function record(string $direction, string $method, string $endpoint, ?int $status, ?int $ms, ?string $error = null, ?int $channelId = null): void
    {
        try {
            // Strip query strings: they can carry tokens or cursors.
            $endpoint = mb_substr(strtok($endpoint, '?'), 0, 255);
            db()->prepare('INSERT INTO api_logs (direction,channel_id,method,endpoint,http_status,duration_ms,response_summary) VALUES (?,?,?,?,?,?,?)')
                ->execute([$direction, $channelId, $method, $endpoint, $status, $ms, $error ? mb_substr(redact_secrets($error), 0, 500) : null]);
        } catch (\Throwable $e) {
            log_error('api log failed: ' . $e->getMessage());
        }
    }
}
