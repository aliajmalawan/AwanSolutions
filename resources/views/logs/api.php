<?php
view('layout/header', compact('title', 'active'));
$qs = fn(array $o = []) => '?' . http_build_query(array_filter(array_merge($f, ['page' => null], $o), fn($v) => $v !== null && $v !== '' && $v !== 0));
?>
<div class="page-pad">
  <div class="page-head"><div><h1>API Logs</h1>
    <div class="sub">Every call to the WhatsApp Cloud API and every webhook delivery. Request contents and tokens are never stored. <?= number_format($total) ?> entries.</div></div><a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/webhooks') ?>"><i class="fa-solid fa-satellite-dish"></i> Webhook events</a></div>

  <form class="card card-body mb-3" method="get" data-no-loader>
    <div class="row g-2 align-items-end">
      <div class="col-6 col-md-2"><label class="form-label small mb-0">Direction</label>
        <select name="direction" class="form-select form-select-sm"><option value="">All</option><option value="out" <?= $f['direction'] === 'out' ? 'selected' : '' ?>>Outgoing (Graph API)</option><option value="in" <?= $f['direction'] === 'in' ? 'selected' : '' ?>>Incoming (webhook)</option></select></div>
      <div class="col-6 col-md-2"><label class="form-label small mb-0">Result</label>
        <select name="result" class="form-select form-select-sm"><option value="">All</option><option value="ok" <?= $f['result'] === 'ok' ? 'selected' : '' ?>>Success</option><option value="errors" <?= $f['result'] === 'errors' ? 'selected' : '' ?>>Errors only</option></select></div>
      <div class="col-6 col-md-3"><label class="form-label small mb-0">Channel</label>
        <select name="channel_id" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$f['channel_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-2"><label class="form-label small mb-0">Date</label><input type="date" name="date" value="<?= e($f['date']) ?>" class="form-control form-control-sm"></div>
      <div class="col-12 col-md-3 d-flex gap-2"><button class="btn btn-sm btn-primary">Filter</button><a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/api') ?>">Reset</a></div>
    </div>
  </form>

  <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Time</th><th>Dir</th><th>Channel</th><th>Request</th><th>Status</th><th class="text-end">ms</th><th>Error</th></tr></thead><tbody>
    <?php foreach ($rows as $r): $bad = ($r['http_status'] && $r['http_status'] >= 400); ?>
      <tr>
        <td class="small text-nowrap"><?= e($r['created_at']) ?></td>
        <td><span class="badge text-bg-<?= $r['direction'] === 'out' ? 'primary' : 'warning' ?>"><?= $r['direction'] === 'out' ? 'OUT' : 'IN' ?></span></td>
        <td class="small"><?= e($r['channel_name'] ?? '—') ?></td>
        <td class="small"><code><?= e($r['method']) ?></code> <?= e($r['endpoint']) ?></td>
        <td><span class="badge text-bg-<?= $bad ? 'danger' : 'success' ?>"><?= e($r['http_status'] ?? '—') ?></span></td>
        <td class="text-end small text-muted"><?= e($r['duration_ms'] ?? '') ?></td>
        <td class="small text-danger" style="max-width:420px"><?= e($r['response_summary']) ?></td>
      </tr>
    <?php endforeach; if (!$rows): ?>
      <tr><td colspan="7"><?= empty_state('fa-plug', 'No API activity matches', 'Calls appear here as soon as messages are sent or webhooks arrive.') ?></td></tr>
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
