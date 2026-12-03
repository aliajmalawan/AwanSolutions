<?php
namespace App\Controllers;

use App\Models\Channel;

/**
 * Reports. Everything is computed from live data and limited to the numbers (and, for agents, the chats) the user may see.
 *
 * Definitions
 *  - New conversations: created in the period. Total conversations: all that exist now.
 *  - Incoming / outgoing: messages by WhatsApp timestamp; outgoing excludes failed sends (automatic replies are included and also shown separately).
 *  - Unread conversations: right now (not period based). Resolved: conversations marked resolved in the period (conversations.resolved_at).
 *  - First response time: from a conversation's first customer message in the period to the first reply by a human agent.
 *  - Response time: for every "customer turn" (a customer message that follows our last human reply or starts the chat) until the next human reply.
 *    Turns nobody has answered yet are not counted; automatic replies never count as a response.
 */
class ReportController
{
    public function index(): void
    {
        $group = input('group') === 'month' ? 'month' : 'day';
        [$from, $to] = $this->range($group);
        $channelId = (int)input('channel_id', 0);
        $d = $this->compute($from, $to, $group, $channelId);

        if (input('export') === 'csv') { $this->csv($from, $to, $group, $d); }

        view('reports/index', ['title' => 'Reports & Analytics', 'active' => 'reports', 'from' => $from, 'to' => $to, 'group' => $group,
            'channelId' => $channelId, 'channelList' => Channel::all(allowed_channel_ids())] + $d);
    }

    private function csv(string $from, string $to, string $group, array $d): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="report-' . $group . '-' . $from . '_' . $to . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8
        $s = $d['summary'];
        fputcsv($o, ['Report', "$from to $to"]);
        foreach ([['Total conversations (now)', $s['total_convs']], ['New conversations', $s['convs']], ['Incoming messages', $s['in']], ['Outgoing messages', $s['out']],
                  ['Automatic replies', $s['auto']], ['Failed sends', $s['failed']], ['Unread conversations (now)', $s['unread']], ['Resolved conversations', $s['resolved']],
                  ['Open conversations (now)', $s['open_now']], ['Avg first response (s)', $s['frt_seconds']], ['Avg response time (s)', $s['resp_seconds']]] as $r) fputcsv($o, $r);
        fputcsv($o, []);
        fputcsv($o, [$group === 'month' ? 'Month' : 'Date', 'Incoming', 'Outgoing', 'New conversations', 'Resolved']);
        foreach ($d['series'] as $k => $r) fputcsv($o, [$k, $r['in'], $r['out'], $r['convs'], $r['resolved']]);
        fputcsv($o, []);
        fputcsv($o, ['Channel', 'New conversations', 'Incoming', 'Outgoing', 'Resolved', 'Unread conversations (now)', 'Avg response (s)']);
        foreach ($d['channels'] as $c) fputcsv($o, [$c['name'], $c['convs'], $c['in_count'], $c['out_count'], $c['resolved'], $c['unread'], $c['resp_seconds']]);
        if ($d['agents']) {
            fputcsv($o, []);
            fputcsv($o, ['Agent', 'Messages sent', 'Chats handled', 'Resolved', 'Assigned open now', 'Avg response (s)']);
            foreach ($d['agents'] as $a) fputcsv($o, [$a['name'], $a['sent'], $a['chats'], $a['resolved'], $a['open_now'], $a['resp_seconds']]);
        }
        exit;
    }

    /** @return array{0:string,1:string} validated Y-m-d range. Default: last 7 days (daily) or last 12 months (monthly). */
    private function range(string $group): array
    {
        $ok = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;
        $to = $ok(input('to')) ? input('to') : date('Y-m-d');
        if ($to > date('Y-m-d')) $to = date('Y-m-d');
        $default = $group === 'month' ? date('Y-m-01', strtotime("$to -11 months")) : date('Y-m-d', strtotime("$to -6 days"));
        $from = $ok(input('from')) ? input('from') : $default;
        if ($from > $to) [$from, $to] = [$to, $from];
        $max = $group === 'month' ? 731 : 366;
        if (strtotime($to) - strtotime($from) > $max * 86400) $from = date('Y-m-d', strtotime("$to -$max days"));
        return [$from, $to];
    }

    private function compute(string $from, string $to, string $group, int $channelId): array
    {
        $ids = scope_channel_ids();
        if ($channelId) { // explicit number filter, only within what the user may see
            $ids = ($ids === null || in_array($channelId, $ids, true)) ? [$channelId] : ($ids ?: []);
        }
        $idList = $ids === null ? null : ($ids ? implode(',', array_map('intval', $ids)) : '0');
        $scope = ($idList === null ? '' : " AND cv.channel_id IN ($idList)") . conv_scope('cv');
        $a = [$from . ' 00:00:00', $to . ' 23:59:59'];
        $pdo = db();
        $q = function (string $sql, array $args = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
        $msg = "FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE m.timestamp BETWEEN ? AND ?$scope";

        $summary = [
            'total_convs' => (int)$q("SELECT COUNT(*) FROM conversations cv WHERE 1=1$scope")->fetchColumn(),
            'convs'    => (int)$q("SELECT COUNT(*) FROM conversations cv WHERE cv.created_at BETWEEN ? AND ?$scope", $a)->fetchColumn(),
            'in'       => (int)$q("SELECT COUNT(*) $msg AND m.direction='in'", $a)->fetchColumn(),
            'out'      => (int)$q("SELECT COUNT(*) $msg AND m.direction='out' AND m.status<>'failed'", $a)->fetchColumn(),
            'auto'     => (int)$q("SELECT COUNT(*) $msg AND m.is_auto=1 AND m.status<>'failed'", $a)->fetchColumn(),
            'failed'   => (int)$q("SELECT COUNT(*) $msg AND m.status='failed'", $a)->fetchColumn(),
            'unread'   => (int)$q("SELECT COUNT(*) FROM conversations cv WHERE cv.unread_count>0$scope")->fetchColumn(),
            'resolved' => (int)$q("SELECT COUNT(*) FROM conversations cv WHERE cv.status='closed' AND cv.resolved_at BETWEEN ? AND ?$scope", $a)->fetchColumn(),
            'open_now' => (int)$q("SELECT COUNT(*) FROM conversations cv WHERE cv.status<>'closed'$scope")->fetchColumn(),
        ];

        // First response: first inbound message of a conversation (inside the period) → first reply by a human agent.
        $frt = $q("SELECT AVG(TIMESTAMPDIFF(SECOND, fi.t, fo.t)) FROM
                (SELECT conversation_id, MIN(timestamp) t FROM messages WHERE direction='in' GROUP BY conversation_id) fi
                JOIN (SELECT conversation_id, MIN(timestamp) t FROM messages
                      WHERE direction='out' AND is_auto=0 AND sent_by_user_id IS NOT NULL AND status<>'failed' GROUP BY conversation_id) fo
                  ON fo.conversation_id=fi.conversation_id AND fo.t>=fi.t
                JOIN conversations cv ON cv.id=fi.conversation_id
                WHERE fi.t BETWEEN ? AND ?$scope", $a)->fetchColumn();
        $summary['frt_seconds'] = ($frt === null || $frt === false) ? null : (int)round((float)$frt);

        // Response time per customer turn, grouped by number and replying agent so one query feeds every table.
        $human = "o.conversation_id=m.conversation_id AND o.direction='out' AND o.is_auto=0 AND o.sent_by_user_id IS NOT NULL AND o.status<>'failed'
                  AND (o.timestamp>m.timestamp OR (o.timestamp=m.timestamp AND o.id>m.id))";
        $turns = $q("SELECT x.channel_id, x.uid, COUNT(*) n, SUM(x.sec) s FROM (
                SELECT m.channel_id,
                  (SELECT o.sent_by_user_id FROM messages o WHERE $human ORDER BY o.timestamp, o.id LIMIT 1) AS uid,
                  TIMESTAMPDIFF(SECOND, m.timestamp, (SELECT o.timestamp FROM messages o WHERE $human ORDER BY o.timestamp, o.id LIMIT 1)) AS sec
                FROM messages m JOIN conversations cv ON cv.id=m.conversation_id
                WHERE m.direction='in' AND m.timestamp BETWEEN ? AND ?$scope
                  AND COALESCE((SELECT p.direction FROM messages p WHERE p.conversation_id=m.conversation_id AND p.is_auto=0 AND p.status<>'failed'
                                AND (p.timestamp<m.timestamp OR (p.timestamp=m.timestamp AND p.id<m.id)) ORDER BY p.timestamp DESC, p.id DESC LIMIT 1), 'out')='out'
            ) x WHERE x.uid IS NOT NULL GROUP BY x.channel_id, x.uid", $a)->fetchAll();
        $byChannel = []; $byAgent = []; $n = 0; $s = 0;
        foreach ($turns as $t) {
            $n += $t['n']; $s += $t['s'];
            $byChannel[$t['channel_id']][0] = ($byChannel[$t['channel_id']][0] ?? 0) + $t['n']; $byChannel[$t['channel_id']][1] = ($byChannel[$t['channel_id']][1] ?? 0) + $t['s'];
            $byAgent[$t['uid']][0] = ($byAgent[$t['uid']][0] ?? 0) + $t['n']; $byAgent[$t['uid']][1] = ($byAgent[$t['uid']][1] ?? 0) + $t['s'];
        }
        $avg = fn($p) => ($p && $p[0]) ? (int)round($p[1] / $p[0]) : null;
        $summary['resp_seconds'] = $n ? (int)round($s / $n) : null;
        $summary['resp_turns'] = $n;

        // Time series (daily or monthly) with gaps filled.
        $bucket = $group === 'month' ? "DATE_FORMAT(%s, '%%Y-%%m')" : 'DATE(%s)';
        $series = [];
        if ($group === 'month') {
            for ($t = strtotime(date('Y-m-01', strtotime($from))); $t <= strtotime($to); $t = strtotime('+1 month', $t)) $series[date('Y-m', $t)] = ['in' => 0, 'out' => 0, 'convs' => 0, 'resolved' => 0];
        } else {
            for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) $series[date('Y-m-d', $t)] = ['in' => 0, 'out' => 0, 'convs' => 0, 'resolved' => 0];
        }
        foreach ($q('SELECT ' . sprintf($bucket, 'm.timestamp') . " d, m.direction, COUNT(*) n $msg AND NOT (m.direction='out' AND m.status='failed') GROUP BY d, m.direction", $a)->fetchAll() as $r) {
            if (isset($series[$r['d']])) $series[$r['d']][$r['direction']] = (int)$r['n'];
        }
        foreach ($q('SELECT ' . sprintf($bucket, 'cv.created_at') . " d, COUNT(*) n FROM conversations cv WHERE cv.created_at BETWEEN ? AND ?$scope GROUP BY d", $a)->fetchAll() as $r) {
            if (isset($series[$r['d']])) $series[$r['d']]['convs'] = (int)$r['n'];
        }
        foreach ($q('SELECT ' . sprintf($bucket, 'cv.resolved_at') . " d, COUNT(*) n FROM conversations cv WHERE cv.status='closed' AND cv.resolved_at BETWEEN ? AND ?$scope GROUP BY d", $a)->fetchAll() as $r) {
            if (isset($series[$r['d']])) $series[$r['d']]['resolved'] = (int)$r['n'];
        }

        // Channel-wise activity (numbers the user may see; the filter above narrows it).
        $chanWhere = $idList === null ? '' : " WHERE ch.id IN ($idList)";
        $channels = $q("SELECT ch.id, ch.channel_name AS name, ch.color,
                (SELECT COUNT(*) FROM conversations x WHERE x.channel_id=ch.id AND x.created_at BETWEEN ? AND ?" . conv_scope('x') . ") AS convs,
                (SELECT COUNT(*) FROM messages m JOIN conversations x ON x.id=m.conversation_id WHERE x.channel_id=ch.id AND m.direction='in' AND m.timestamp BETWEEN ? AND ?" . conv_scope('x') . ") AS in_count,
                (SELECT COUNT(*) FROM messages m JOIN conversations x ON x.id=m.conversation_id WHERE x.channel_id=ch.id AND m.direction='out' AND m.status<>'failed' AND m.timestamp BETWEEN ? AND ?" . conv_scope('x') . ") AS out_count,
                (SELECT COUNT(*) FROM conversations x WHERE x.channel_id=ch.id AND x.status='closed' AND x.resolved_at BETWEEN ? AND ?" . conv_scope('x') . ") AS resolved,
                (SELECT COUNT(*) FROM conversations x WHERE x.channel_id=ch.id AND x.unread_count>0" . conv_scope('x') . ") AS unread
                FROM whatsapp_channels ch$chanWhere ORDER BY ch.channel_name", array_merge($a, $a, $a, $a))->fetchAll();
        foreach ($channels as &$c) $c['resp_seconds'] = $avg($byChannel[$c['id']] ?? null);
        unset($c);

        $agents = [];
        if (can('agents.monitor')) {
            $agents = $q("SELECT u.id, u.name,
                    (SELECT COUNT(*) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE m.sent_by_user_id=u.id AND m.is_auto=0 AND m.status<>'failed' AND m.timestamp BETWEEN ? AND ?$scope) AS sent,
                    (SELECT COUNT(DISTINCT m.conversation_id) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE m.sent_by_user_id=u.id AND m.is_auto=0 AND m.status<>'failed' AND m.timestamp BETWEEN ? AND ?$scope) AS chats,
                    (SELECT COUNT(*) FROM conversations cv WHERE cv.resolved_by_user_id=u.id AND cv.status='closed' AND cv.resolved_at BETWEEN ? AND ?$scope) AS resolved,
                    (SELECT COUNT(*) FROM conversations cv WHERE cv.assigned_agent_id=u.id AND cv.status<>'closed'$scope) AS open_now
                FROM users u WHERE u.status='active' ORDER BY sent DESC, u.name", array_merge($a, $a, $a))->fetchAll();
            foreach ($agents as &$g) $g['resp_seconds'] = $avg($byAgent[$g['id']] ?? null);
            unset($g);
        }
        return compact('summary', 'series', 'channels', 'agents');
    }

    public static function humanDuration(?int $s): string
    {
        if ($s === null) return '—';
        if ($s < 60) return $s . 's';
        if ($s < 3600) return floor($s / 60) . 'm ' . ($s % 60) . 's';
        if ($s < 86400) return floor($s / 3600) . 'h ' . floor(($s % 3600) / 60) . 'm';
        return floor($s / 86400) . 'd ' . floor(($s % 86400) / 3600) . 'h';
    }
}
