<?php
view('layout/header', compact('title', 'active'));
$qs = fn(array $o = []) => '?' . http_build_query(array_filter(array_merge($f, ['page' => null], $o), fn($v) => $v !== null && $v !== '' && $v !== 0));
?>
<div class="page-pad">
  <div class="page-head"><div><h1>Audit Logs</h1>
    <div class="sub">Who changed what, and when. Secrets such as tokens and passwords are never recorded. <?= number_format($total) ?> entries.</div></div></div>

  <form class="card card-body mb-3" method="get" data-no-loader>
    <div class="row g-2 align-items-end">
      <div class="col-6 col-md-3"><label class="form-label small mb-0">User</label>
        <select name="user_id" class="form-select form-select-sm"><option value="0">Anyone</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>" <?= (int)$f['user_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-3"><label class="form-label small mb-0">Action starts with</label><input name="action" value="<?= e($f['action']) ?>" class="form-control form-control-sm" placeholder="e.g. channel, agent, login"></div>
      <div class="col-6 col-md-2"><label class="form-label small mb-0">Date</label><input type="date" name="date" value="<?= e($f['date']) ?>" class="form-control form-control-sm"></div>
      <div class="col-6 col-md-4 d-flex gap-2"><button class="btn btn-sm btn-primary">Filter</button><a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/audit') ?>">Reset</a></div>
    </div>
  </form>

  <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Target</th><th>Details</th><th class="hide-xs">IP</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="small text-nowrap"><?= e($r['created_at']) ?></td>
        <td><?= e($r['user_name'] ?? 'system') ?></td>
        <td><code><?= e($r['action']) ?></code></td>
        <td class="small text-muted"><?= e($r['entity_type'] ? $r['entity_type'] . ($r['entity_id'] ? " #{$r['entity_id']}" : '') : '') ?></td>
        <td class="small"><?= e($r['details']) ?></td>
        <td class="small text-muted hide-xs"><?= e($r['ip_address']) ?></td>
      </tr>
    <?php endforeach; if (!$rows): ?>
      <tr><td colspan="6"><?= empty_state('fa-clipboard-list', 'No audit entries match', 'Sign-ins and configuration changes are recorded here.') ?></td></tr>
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
