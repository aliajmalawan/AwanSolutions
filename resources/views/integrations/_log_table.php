<?php /** @var array $rows */
$tone = ['error' => 'danger', 'warn' => 'warning', 'ok' => 'success'];
$kinds = \App\Services\EduPortalDashboardService::KINDS;
?>
<div class="table-responsive"><table class="table table-sm mb-0 align-middle">
  <thead><tr><th>Time</th><th>Type</th><th>Event</th><th>Status</th><th>Reference</th><th>Detail</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td class="small text-nowrap"><?= e(fmt_datetime($r['at'])) ?></td><td class="small"><?= e($kinds[$r['kind']] ?? $r['kind']) ?></td>
      <td class="small"><?= e($r['what']) ?></td>
      <td><span class="badge text-bg-<?= $tone[$r['level']] ?? 'secondary' ?>"><?= e($r['status_text']) ?></span></td>
      <td class="small text-muted"><?= e((string)$r['ref']) ?></td><td class="small text-muted"><?= e((string)$r['detail']) ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-3">Nothing to show.</td></tr><?php endif; ?>
</tbody></table></div>
