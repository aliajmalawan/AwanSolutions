<?php
namespace App\Models;

/**
 * Role-based access control. Defaults live here; a Super Admin can override them per role
 * (stored in `role_permissions`). Super Admin always has everything, and a few critical
 * permissions are LOCKED to Super Admin so they can never be delegated by mistake.
 */
class Permissions
{
    public const ROLES = ['super_admin' => 'Super Admin', 'admin' => 'Admin', 'manager' => 'Manager', 'agent' => 'Agent'];
    public const RANK  = ['super_admin' => 4, 'admin' => 3, 'manager' => 2, 'agent' => 1];

    /** key => [label, group] */
    public const ALL = [
        'conversations.view_all' => ['See every conversation on permitted numbers (otherwise only assigned ones)', 'Conversations'],
        'conversations.reply'    => ['Reply to customers and start chats', 'Conversations'],
        'conversations.attach'   => ['Send attachments', 'Conversations'],
        'conversations.note'     => ['Add internal notes', 'Conversations'],
        'conversations.resolve'  => ['Resolve / reopen conversations', 'Conversations'],
        'conversations.assign'   => ['Assign conversations to agents and teams', 'Conversations'],
        'contacts.edit'          => ['Edit contacts', 'Conversations'],
        'channels.view'          => ['View WhatsApp channels', 'Channels'],
        'channels.manage'        => ['Edit channels (label, colour, status, webhook subscription)', 'Channels'],
        'credentials.manage'     => ['Add/delete numbers and set API credentials (write-only)', 'Channels'],
        'templates.manage'       => ['Sync message templates', 'Templates'],
        'users.manage'           => ['Manage users below their own role', 'People'],
        'teams.manage'           => ['Manage teams', 'People'],
        'permissions.manage'     => ['Manage roles and permissions', 'People'],
        'reports.view'           => ['View reports and analytics', 'Insights'],
        'agents.monitor'         => ['Monitor agent performance', 'Insights'],
        'automation.manage'      => ['Manage automation settings', 'Configuration'],
        'logs.view'              => ['View API logs and audit logs', 'Configuration'],
        'system.manage'          => ['Manage system settings', 'Configuration'],
    ];

    /** Never grantable to anyone but Super Admin. */
    public const LOCKED = ['permissions.manage', 'system.manage'];

    private const DEFAULTS = [
        'admin' => ['conversations.view_all', 'conversations.reply', 'conversations.attach', 'conversations.note', 'conversations.resolve',
                    'conversations.assign', 'contacts.edit', 'channels.view', 'channels.manage', 'credentials.manage', 'templates.manage', 'users.manage',
                    'teams.manage', 'reports.view', 'agents.monitor', 'automation.manage'],
        'manager' => ['conversations.view_all', 'conversations.assign', 'conversations.note', 'contacts.edit', 'reports.view', 'agents.monitor'],
        'agent' => ['conversations.reply', 'conversations.attach', 'conversations.note', 'conversations.resolve', 'contacts.edit'],
    ];

    /** Built-in grants per role (what "Reset to defaults" restores). */
    public static function defaults(): array { return self::DEFAULTS; }

    /** Roles a given role may create/edit/disable. Super Admin: everyone. */
    public const MANAGES = ['super_admin' => ['super_admin', 'admin', 'manager', 'agent'], 'admin' => ['agent']];

    private static ?array $map = null;

    /**
     * @return array<string,array<string,bool>> role => [permission => allowed]
     * Source of truth: `role_permissions` (role_id, permission_id) = the set of GRANTED permissions.
     * Super Admin always holds everything; LOCKED permissions are never granted to anyone else, whatever the table says.
     */
    public static function matrix(): array
    {
        if (self::$map !== null) return self::$map;
        $granted = null;
        try {
            $granted = [];
            foreach (db()->query('SELECT r.name AS role, p.permission_key AS perm FROM role_permissions rp
                                  JOIN roles r ON r.id=rp.role_id JOIN permissions p ON p.id=rp.permission_id') as $r) $granted[$r['role']][$r['perm']] = true;
        } catch (\Throwable $e) { /* tables not migrated yet: fall back to built-in defaults */ }

        $map = [];
        foreach (array_keys(self::ROLES) as $role) {
            foreach (array_keys(self::ALL) as $p) {
                if ($role === 'super_admin') { $map[$role][$p] = true; continue; }
                if (in_array($p, self::LOCKED, true)) { $map[$role][$p] = false; continue; }
                $map[$role][$p] = $granted === null ? in_array($p, self::DEFAULTS[$role] ?? [], true) : isset($granted[$role][$p]);
            }
        }
        return self::$map = $map;
    }

    public static function can(string $role, string $permission): bool
    {
        return self::matrix()[$role][$permission] ?? false;
    }

    /** Roles that hold a permission (used for "who can be assigned a chat"). */
    public static function rolesWith(string $permission): array
    {
        return array_values(array_filter(array_keys(self::ROLES), fn($r) => self::can($r, $permission)));
    }

    public static function sqlRoles(string $permission): string
    {
        return "'" . implode("','", self::rolesWith($permission) ?: ['__none__']) . "'";
    }

    public static function canManageRole(string $actorRole, string $targetRole): bool
    {
        return in_array($targetRole, self::MANAGES[$actorRole] ?? [], true);
    }

    /** @param array<string,array<string,mixed>> $posted role => [permission => on]. Replaces the granted set atomically. */
    public static function save(array $posted): void
    {
        $roleId = db()->query('SELECT name, id FROM roles')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $permId = db()->query('SELECT permission_key, id FROM permissions')->fetchAll(\PDO::FETCH_KEY_PAIR);
        db_transaction(function () use ($posted, $roleId, $permId) {
            $del = db()->prepare('DELETE FROM role_permissions WHERE role_id=?');
            $add = db()->prepare('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
            foreach (['admin', 'manager', 'agent'] as $role) {
                $del->execute([$roleId[$role]]);
                foreach (array_keys(self::ALL) as $p) {
                    if (in_array($p, self::LOCKED, true) || empty($posted[$role][$p])) continue;
                    $add->execute([$roleId[$role], $permId[$p]]);
                }
            }
        });
        self::$map = null;
    }

    /** Restore the built-in grants for Admin, Manager and Agent. */
    public static function reset(): void
    {
        $roleId = db()->query('SELECT name, id FROM roles')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $permId = db()->query('SELECT permission_key, id FROM permissions')->fetchAll(\PDO::FETCH_KEY_PAIR);
        db_transaction(function () use ($roleId, $permId) {
            $del = db()->prepare('DELETE FROM role_permissions WHERE role_id=?');
            $add = db()->prepare('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
            foreach (['admin', 'manager', 'agent'] as $role) {
                $del->execute([$roleId[$role]]);
                foreach (self::DEFAULTS[$role] as $p) if (!in_array($p, self::LOCKED, true)) $add->execute([$roleId[$role], $permId[$p]]);
            }
        });
        self::$map = null;
    }
}
