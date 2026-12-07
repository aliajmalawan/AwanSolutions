<?php
namespace App\Controllers;

/** Admin-only read access to API logs (Graph calls + webhooks) and the audit trail. */
class LogController
{
    private const PER_PAGE = 50;

    public function api(): void
    {
        $where = []; $args = [];
        $dir = input('direction'); $res = input('result');
        if (in_array($dir, ['in', 'out'], true)) { $where[] = 'l.direction=?'; $args[] = $dir; }
        if ($res === 'errors') $where[] = 'l.http_status>=400';
        $ep = (string)input('endpoint');
        if (preg_match('/^[a-z0-9_\/ .-]{1,40}$/i', $ep)) { $where[] = 'l.endpoint LIKE ?'; $args[] = addcslashes($ep, '%_\\') . '%'; }
        if ($res === 'ok') $where[] = '(l.http_status IS NULL OR l.http_status<400)';
        if ($ch = (int)input('channel_id')) { $where[] = 'l.channel_id=?'; $args[] = $ch; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)input('date'))) { $where[] = 'DATE(l.created_at)=?'; $args[] = input('date'); }
        [$rows, $pages, $page, $total] = $this->paged('api_logs l LEFT JOIN whatsapp_channels c ON c.id=l.channel_id', 'l.*, c.channel_name', $where, $args, 'l.id');
        view('logs/api', [
            'title' => 'API Logs', 'active' => 'apilogs', 'rows' => $rows, 'pages' => $pages, 'page' => $page, 'total' => $total,
            'channels' => \App\Models\Channel::all(), 'f' => ['direction' => $dir, 'result' => $res, 'channel_id' => $ch, 'date' => input('date'), 'endpoint' => preg_match('/^[a-z0-9_\/ .-]{1,40}$/i', $ep) ? $ep : ''],
        ]);
    }

    /** Stored webhook events with their original payloads (for debugging). */
    public function webhooks(): void
    {
        $where = []; $args = [];
        $status = (string)input('status');
        if (in_array($status, ['pending', 'processing', 'processed', 'failed', 'ignored'], true)) { $where[] = 'e.processing_status=?'; $args[] = $status; }
        if ($ch = (int)input('channel_id')) { $where[] = 'e.channel_id=?'; $args[] = $ch; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)input('date'))) { $where[] = 'DATE(e.received_at)=?'; $args[] = input('date'); }
        [$rows, $pages, $page, $total] = $this->paged('webhook_events e LEFT JOIN whatsapp_channels c ON c.id=e.channel_id', 'e.*, c.channel_name', $where, $args, 'e.id');
        view('logs/webhooks', [
            'title' => 'Webhook Events', 'active' => 'apilogs', 'rows' => $rows, 'pages' => $pages, 'page' => $page, 'total' => $total,
            'channels' => \App\Models\Channel::all(), 'f' => ['status' => $status, 'channel_id' => $ch, 'date' => input('date')],
        ]);
    }

    public function retryWebhook(): void
    {
        $svc = new \App\Services\WebhookService();
        $id = (int)input('id');
        $ok = $svc->retryOne($id);
        if ($ok) { $svc->processPending(20); \App\Services\AuditService::log('webhook.retry', 'webhook_event', $id); }
        flash($ok ? 'success' : 'warning', $ok ? 'Event queued again and processed.' : 'Only failed or ignored events can be retried.');
        redirect('/logs/webhooks');
    }

    public function audit(): void
    {
        $where = []; $args = [];
        if ($a = trim((string)input('action'))) { $where[] = 'l.action LIKE ?'; $args[] = addcslashes($a, '%_\\') . '%'; }
        if ($u = (int)input('user_id')) { $where[] = 'l.user_id=?'; $args[] = $u; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)input('date'))) { $where[] = 'DATE(l.created_at)=?'; $args[] = input('date'); }
        [$rows, $pages, $page, $total] = $this->paged('audit_logs l', 'l.*', $where, $args, 'l.id');
        view('logs/audit', [
            'title' => 'Audit Logs', 'active' => 'auditlogs', 'rows' => $rows, 'pages' => $pages, 'page' => $page, 'total' => $total,
            'users' => db()->query('SELECT id,name FROM users ORDER BY name')->fetchAll(),
            'f' => ['action' => $a, 'user_id' => $u, 'date' => input('date')],
        ]);
    }

    /** @return array{0:array,1:int,2:int,3:int} rows, pages, page, total */
    private function paged(string $from, string $cols, array $where, array $args, string $order): array
    {
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $st = db()->prepare("SELECT COUNT(*) FROM $from$w"); $st->execute($args);
        $total = (int)$st->fetchColumn();
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int)input('page', 1)));
        $st = db()->prepare("SELECT $cols FROM $from$w ORDER BY $order DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $st->execute($args);
        return [$st->fetchAll(), $pages, $page, $total];
    }
}
