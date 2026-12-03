<?php
namespace App\Services;

/** Append-only record of who changed what. Never stores secrets (tokens, passwords). */
class AuditService
{
    public static function log(string $action, ?string $entity = null, ?int $entityId = null, string $details = ''): void
    {
        try {
            $u = function_exists('auth_user') ? auth_user() : null;
            db()->prepare('INSERT INTO audit_logs (user_id,user_name,action,entity_type,entity_id,details,ip_address) VALUES (?,?,?,?,?,?,?)')
                ->execute([$u['id'] ?? null, $u['name'] ?? null, $action, $entity, $entityId, mb_substr($details, 0, 500), client_ip() ?? null]);
        } catch (\Throwable $e) {
            log_error('audit failed: ' . $e->getMessage()); // auditing must never break the action itself
        }
    }
}
