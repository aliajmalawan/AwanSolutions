<?php
view('layout/header', compact('title', 'active'));
$qs = fn(array $o = []) => '?' . http_build_query(array_filter(array_merge($f, ['page' => null], $o), fn($v) => $v !== null && $v !== '' && $v !== 0));
$badge = ['pending' => 'warning', 'processing' => 'info', 'processed' => 'success', 'failed' => 'danger', 'ignored' => 'secondary'];
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Webhook Events</h1>
    <div class="sub">Every signature-verified delivery from Meta, stored with its original payload. <?= number_format($total) ?> events.</div></div>
    <div class="d-flex gap-2"><a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/api') ?>">API calls</a>
      <?php if (can('system.manage')): ?><form method="post" action="<?= url('/system/retry-failed') ?>" class="m-0"><?= csrf_field() ?><button class="btn btn-sm btn-outline-danger">Retry all failed</button></form><?php endif; ?></div></div>

  <form class="card card-body mb-3" method="get" data-no-loader>
    <div class="row g-2 align-items-end">
      <div class="col-6 col-md-3"><label class="form-label small mb-0">Status</label>
        <select name="status" class="form-select form-select-sm"><option value="">Any</option><?php foreach (array_keys($badge) as $s): ?><option value="<?= $s ?>" <?= $f['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-3"><label class="form-label small mb-0">Channel</label>
        <select name="channel_id" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$f['channel_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-2"><label class="form-label small mb-0">Date</label><input type="date" name="date" value="<?= e($f['date']) ?>" class="form-control form-control-sm"></div>
      <div class="col-6 col-md-4 d-flex gap-2"><button class="btn btn-sm btn-primary">Filter</button><a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/webhooks') ?>">Reset</a></div>
    </div>
  </form>

  <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>#</th><th>Received</th><th>Channel</th><th>Events</th><th>Status</th><th>Tries</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="small text-muted"><?= (int)$r['id'] ?></td>
        <td class="small text-nowrap"><?= e($r['received_at']) ?></td>
        <td><?= e($r['channel_name'] ?? ($r['phone_number_ids'] ? 'unknown (' . $r['phone_number_ids'] . ')' : '—')) ?></td>
        <td class="small"><?= e($r['event_types'] ?: '—') ?></td>
        <td><span class="badge text-bg-<?= $badge[$r['processing_status']] ?? 'secondary' ?>"><?= e($r['processing_status']) ?></span>
          <?php if ($r['error_message']): ?><div class="small text-danger" style="max-width:320px"><?= e($r['error_message']) ?></div><?php endif; ?></td>
        <td class="small"><?= (int)$r['attempts'] ?></td>
        <td class="text-end text-nowrap">
          <?php if (can('system.manage') && in_array($r['processing_status'], ['failed', 'ignored'], true)): ?>
          <form method="post" action="<?= url('/logs/webhooks/retry') ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-secondary">Retry</button></form><?php endif; ?>
          <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#p<?= (int)$r['id'] ?>">Payload</button></td>
      </tr>
      <tr class="collapse" id="p<?= (int)$r['id'] ?>"><td colspan="7"><pre class="small mb-0" style="max-height:320px;overflow:auto"><?php
          $j = json_decode($r['payload'], true);
          $txt = is_array($j) ? json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $r['payload'];
          echo e(mb_strlen($txt) > 20000 ? mb_substr($txt, 0, 20000) . "\n… (truncated)" : $txt); ?></pre></td></tr>
    <?php endforeach; if (!$rows): ?>
      <tr><td colspan="7"><?= empty_state('fa-satellite-dish', 'No webhook events yet', 'Events appear here as soon as Meta delivers them to the webhook URL.') ?></td></tr>
    <?php endif; ?>
    </tbody></table></div></div>

  <?php if ($pages > 1): ?>
  <nav class="mt-3"><ul class="pagination pagination-sm mb-0 flex-wrap">
    <?php foreach (array_unique(array_filter([1, $page - 1, $page, $page + 1, $pages], fn($p) => $p >= 1 && $p <= $pages)) as $p): ?>
      <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="<?= $qs(['page' => $p]) ?>"><?= $p ?></a></li>
    <?php endforeach; ?></ul></nav>
  <?php endif; ?>
</div>
<?php view('layout/footer'); ?>
