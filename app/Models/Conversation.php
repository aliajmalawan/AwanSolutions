<?php
namespace App\Models;

use App\Services\{ConversationService, LeadImportService};

class Conversation
{
    private static function select(): string
    {
        return 'SELECT cv.id,cv.channel_id,cv.contact_id,cv.assigned_agent_id AS agent_id,cv.status,cv.unread_count,cv.last_message_at,cv.last_inbound_at,
            cv.last_message_preview,cv.created_at,cv.follow_up_at,cv.follow_up_reason,ct.name AS contact_name,ct.wa_id,ct.email,ct.notes,
            ch.channel_name,ch.color,ch.display_phone_number AS display_phone,u.name AS agent_name,u.presence AS agent_presence,u.last_seen_at AS agent_seen,cv.team_id,tm.name AS team_name,' . LeadImportService::sourceExpr('cv.contact_id') . ' AS lead_source
        FROM conversations cv
        JOIN contacts ct ON ct.id=cv.contact_id
        JOIN whatsapp_channels ch ON ch.id=cv.channel_id
        LEFT JOIN users u ON u.id=cv.assigned_agent_id
        LEFT JOIN teams tm ON tm.id=cv.team_id';
    }

    /** Conversation by id, or null if missing / the current user has no access to its number. */
    public static function find(int $id): ?array
    {
        // conv_scope(): permitted numbers + (without conversations.view_all) assigned-to-me only
        $st = db()->prepare(self::select() . ' WHERE cv.id=?' . conv_scope('cv'));
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** @param array{filter?:string,channel_id?:int,q?:string,source?:string} $f */
    public static function list(array $f): array
    {
        $where = ['1=1' . conv_scope('cv')]; $args = [];
        if (!empty($f['channel_id'])) { $where[] = 'cv.channel_id=?'; $args[] = (int)$f['channel_id']; }
        $me = auth_user()['id'];
        switch ($f['filter'] ?? 'open') {
            case 'all':        break; // everything, including resolved
            case 'mine':       $where[] = 'cv.assigned_agent_id=? AND cv.status<>"closed"'; $args[] = $me; break;
            case 'unassigned': $where[] = 'cv.assigned_agent_id IS NULL AND cv.status<>"closed"'; break;
            case 'unread':     $where[] = 'cv.unread_count>0'; break;
            case 'closed':     $where[] = 'cv.status="closed"'; break;
            case 'followup':   $where[] = 'cv.follow_up_at IS NOT NULL AND cv.status<>"closed"'; break;
            case 'team':       $where[] = 'cv.status<>"closed" AND cv.team_id IN (SELECT team_id FROM team_members WHERE user_id=?)'; $args[] = $me; break;
            default:           $where[] = 'cv.status<>"closed"';
        }
        if ($src = LeadImportService::cleanSource($f['source'] ?? '')) $where[] = LeadImportService::sourceCondition('cv.contact_id', $src);
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(ct.name LIKE ? OR ct.wa_id LIKE ? OR cv.last_message_preview LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like);
        }
        $sql = self::select() . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . ' ORDER BY COALESCE(cv.last_message_at,cv.created_at) DESC LIMIT 150';
        $st = db()->prepare($sql);
        $st->execute($args);
        return array_map([self::class, 'present'], $st->fetchAll());
    }

    public static function present(array $r): array
    {
        return [
            'id' => (int)$r['id'],
            'channel_id' => (int)$r['channel_id'],
            'channel_name' => $r['channel_name'],
            'color' => $r['color'],
            'display_phone' => $r['display_phone'],
            'name' => $r['contact_name'] ?: '+' . $r['wa_id'],
            'wa_id' => $r['wa_id'],
            'email' => $r['email'] ?? null,
            'status' => $r['status'],
            'unread' => (int)$r['unread_count'],
            'follow_up' => !empty($r['follow_up_at']) && $r['status'] !== 'closed',
            'follow_up_reason' => $r['follow_up_reason'] ?? null,
            'preview' => $r['last_message_preview'],
            'last_at' => $r['last_message_at'] ? date('c', strtotime($r['last_message_at'])) : null,
            'agent_id' => $r['agent_id'] ? (int)$r['agent_id'] : null,
            'agent_name' => $r['agent_name'],
            // an agent counts as online while their browser keeps pinging (same rule as auto-assign)
            'agent_online' => $r['agent_presence'] === 'online' && $r['agent_seen'] && strtotime($r['agent_seen']) > time() - 90,
            'lead_source' => $r['lead_source'] ?? null,
            'lead_source_label' => !empty($r['lead_source']) ? LeadImportService::label($r['lead_source']) : null,
            'team_id' => $r['team_id'] ? (int)$r['team_id'] : null,
            'team_name' => $r['team_name'],
            'window_open' => ConversationService::windowOpen($r['last_inbound_at']),
            'auto_template' => \App\Services\OutboundService::fallbackTemplate((int)$r['channel_id'])['name'] ?? null, // text after 24h goes as this template
            'window_expires' => $r['last_inbound_at'] ? date('c', strtotime($r['last_inbound_at']) + 86400) : null,
        ];
    }

    /**
     * Badge numbers for the filter sidebar: per filter (within the selected number, if any) and per number.
     * @return array{filters:array<string,int>,channels:array<int,array{total:int,unread:int}>}
     */
    public static function counts(int $channelId = 0): array
    {
        $me = (int)auth_user()['id'];
        $scope = conv_scope('cv');
        $one = $channelId ? ' AND cv.channel_id=' . $channelId : '';
        $r = db()->query("SELECT COUNT(*) a, COALESCE(SUM(cv.unread_count>0),0) u,
                   COALESCE(SUM(cv.assigned_agent_id=$me AND cv.status<>'closed'),0) m,
                   COALESCE(SUM(cv.assigned_agent_id IS NULL AND cv.status<>'closed'),0) n,
                   COALESCE(SUM(cv.status='closed'),0) c,
                   COALESCE(SUM(cv.follow_up_at IS NOT NULL AND cv.status<>'closed'),0) f,
                   COALESCE(SUM(cv.status<>'closed' AND cv.team_id IN (SELECT team_id FROM team_members WHERE user_id=$me)),0) t
            FROM conversations cv WHERE 1=1$scope$one")->fetch();
        $by = [];
        foreach (db()->query("SELECT cv.channel_id, COUNT(*) total, COALESCE(SUM(cv.unread_count>0),0) unread FROM conversations cv WHERE 1=1$scope GROUP BY cv.channel_id") as $c) {
            $by[(int)$c['channel_id']] = ['total' => (int)$c['total'], 'unread' => (int)$c['unread']];
        }
        return ['filters' => ['all' => (int)$r['a'], 'unread' => (int)$r['u'], 'mine' => (int)$r['m'], 'unassigned' => (int)$r['n'], 'closed' => (int)$r['c'], 'team' => (int)$r['t'], 'followup' => (int)$r['f']], 'channels' => $by];
    }

    public static function totalUnread(): int
    {
        return (int)db()->query('SELECT COALESCE(SUM(cv.unread_count),0) FROM conversations cv WHERE 1=1' . conv_scope('cv'))->fetchColumn();
    }
}
