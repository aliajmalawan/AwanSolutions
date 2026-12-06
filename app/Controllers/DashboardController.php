<?php
namespace App\Controllers;

class DashboardController
{
    public function index(): void
    {
        $ids = scope_channel_ids(); // access list narrowed by the top-bar channel selector
        $list = $ids === null ? null : ($ids ? implode(',', array_map('intval', $ids)) : '0');
        $scope = ($list === null ? '' : " AND cv.channel_id IN ($list)") . conv_scope('cv'); // + "assigned to me" for roles without view_all
        $pdo = db();
        $one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();

        $stats = [
            'open'       => $one("SELECT COUNT(*) FROM conversations cv WHERE cv.status<>'closed'$scope"),
            'unassigned' => $one("SELECT COUNT(*) FROM conversations cv WHERE cv.status<>'closed' AND cv.assigned_agent_id IS NULL$scope"),
            'unread'     => $one("SELECT COALESCE(SUM(cv.unread_count),0) FROM conversations cv WHERE 1=1$scope"),
            'in_today'   => $one("SELECT COUNT(*) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE m.direction='in' AND m.timestamp>=CURDATE()$scope"),
            'out_today'  => $one("SELECT COUNT(*) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE m.direction='out' AND m.timestamp>=CURDATE()$scope"),
            'failed'     => $one("SELECT COUNT(*) FROM messages m JOIN conversations cv ON cv.id=m.conversation_id WHERE m.status='failed' AND m.timestamp>=NOW()-INTERVAL 1 DAY$scope"),
        ];

        $perChannel = $pdo->query(
            "SELECT ch.channel_name AS name, ch.color, ch.display_phone_number AS display_phone,
                    COALESCE(SUM(cv.status<>'closed'),0) AS open_count, COALESCE(SUM(cv.unread_count),0) AS unread
             FROM whatsapp_channels ch LEFT JOIN conversations cv ON cv.channel_id=ch.id" . conv_scope('cv')
             . ($list === null ? '' : " WHERE ch.id IN ($list)") . '
             GROUP BY ch.id ORDER BY ch.channel_name')->fetchAll();

        $perAgent = [];
        if (can('agents.monitor')) {
            $perAgent = $pdo->query(
                "SELECT u.name, COUNT(cv.id) AS open_count FROM users u
                 LEFT JOIN conversations cv ON cv.assigned_agent_id=u.id AND cv.status<>'closed'" . ($list === null ? '' : " AND cv.channel_id IN ($list)") . "
                 WHERE u.status='active' GROUP BY u.id ORDER BY open_count DESC, u.name")->fetchAll();
        }

        $n8n = null;
        if (can('system.manage')) { try { $n8n = \App\Services\N8nService::status(); } catch (\Throwable $e) { $n8n = null; } }
        view('dashboard/index', ['title' => 'Dashboard', 'active' => 'dashboard', 'stats' => $stats, 'perChannel' => $perChannel, 'perAgent' => $perAgent, 'n8n' => $n8n]);
    }
}
