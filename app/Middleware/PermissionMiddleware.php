<?php
namespace App\Middleware;

/**
 * Route guard: [PermissionMiddleware::class, 'permission.key'] (role-based, see App\Models\Permissions).
 * Several keys separated by "|" mean "any of these".
 */
class PermissionMiddleware
{
    public function handle(?string $permission = null): void
    {
        foreach (explode('|', (string)$permission) as $p) {
            if ($p !== '' && can($p)) return;
        }
        abort(403);
    }
}
