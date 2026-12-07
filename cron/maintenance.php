<?php
/**
 * Housekeeping — schedule hourly:  php cron/maintenance.php
 *  - closes conversations idle for "auto_close_days" (System Settings; 0 = disabled)
 *  - deletes api/audit log rows older than "log_retention_days"
 */
require __DIR__ . '/../app/bootstrap.php';

use App\Models\Setting;

$pdo = db();
$days = (int)Setting::get('auto_close_days');
if ($days > 0) {
    $st = $pdo->prepare("SELECT id FROM conversations WHERE status<>'closed' AND COALESCE(last_message_at,created_at) < NOW() - INTERVAL ? DAY");
    $st->execute([$days]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        db_transaction(function () use ($pdo, $id, $days) {
            $pdo->prepare("UPDATE conversations SET status='closed', resolved_at=NOW(), resolved_by_user_id=NULL, follow_up_at=NULL, follow_up_reason=NULL WHERE id=?")->execute([$id]);
            $pdo->prepare('INSERT INTO internal_notes (conversation_id,user_id,note) VALUES (?,NULL,?)')
                ->execute([$id, "Automatically closed after $days day(s) of inactivity"]);
        });
    }
    echo 'auto-closed ' . count($ids) . " conversation(s)\n";
}

// Messages stored but never accepted by WhatsApp (e.g. the request died mid-send) must not stay "pending" forever.
$st = $pdo->prepare("UPDATE messages SET status='failed', error_message='Sending was interrupted before WhatsApp accepted the message. Please send it again.'
                      WHERE direction='out' AND status='pending' AND wamid IS NULL AND created_at < NOW() - INTERVAL 15 MINUTE");
$st->execute();
echo "marked {$st->rowCount()} stuck pending message(s) as failed" . PHP_EOL;

$keep = max(7, (int)Setting::get('log_retention_days', '90'));
foreach (['api_logs', 'audit_logs'] as $t) {
    $st = $pdo->prepare("DELETE FROM $t WHERE created_at < NOW() - INTERVAL ? DAY");
    $st->execute([$keep]);
    echo "purged {$st->rowCount()} row(s) from $t\n";
}

// Login throttling records only matter for the 15-minute window; keep a week for review.
$pdo->exec("DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 7 DAY");

// Stored webhook payloads contain customer data: keep processed ones for the log-retention period only.
$n = App\Services\WebhookService::purge($keep);
echo "purged $n webhook event(s)" . PHP_EOL;
try { $n = App\Services\EduPortalWebhookService::purge($keep); echo "purged $n EduPortal webhook event(s)" . PHP_EOL; } catch (Throwable $e) { echo 'EduPortal webhook purge skipped: ' . $e->getMessage() . PHP_EOL; }
