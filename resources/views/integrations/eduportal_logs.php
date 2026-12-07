<?php /** @var array $rows @var int $total @var int $pages @var int $page @var array $f */
view('layout/header', compact('title', 'active'));
$kinds = \App\Services\EduPortalDashboardService::KINDS;
$qs = fn(array $o) => url('/integrations/eduportal/logs?' . http_build_query(array_filter($o + $f + ['page' => 1], fn($v) => $v !== '' && $v !== null && $v !== 0)));
?>
<div class="page-pad">
  <div class="page-head"><div><h1>EduPortal <span class="text-muted fw-normal">/ logs</span></h1>
    <div class="sub"><?= (int)$total ?> entr<?= $total === 1 ? 'y' : 'ies' ?>. Credentials are never logged; phone numbers and e-mail addresses are masked.</div></div>
    <a class="btn btn-outline-secondary" href="<?= url('/integrations/eduportal/dashboard') ?>"><i class="fa-solid fa-arrow-left"></i> Dashboard</a></div>
  <form class="row g-2 mb-3" method="get" action="<?= url('/integrations/eduportal/logs') ?>">
    <div class="col-auto"><select name="kind" class="form-select form-select-sm"><option value="">All types</option>
      <?php foreach ($kinds as $k => $n): ?><option value="<?= e($k) ?>" <?= $f['kind'] === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><select name="result" class="form-select form-select-sm"><option value="">Everything</option><option value="errors" <?= $f['result'] === 'errors' ? 'selected' : '' ?>>Errors only</option></select></div>
    <div class="col-auto"><button class="btn btn-sm btn-primary">Filter</button></div>
  </form>
  <div class="card"><?php view('integrations/_log_table', ['rows' => $rows]); ?></div>
  <?php if ($pages > 1): ?>
  <nav class="mt-3"><ul class="pagination pagination-sm mb-0 flex-wrap">
    <?php foreach (array_unique(array_filter([1, $page - 1, $page, $page + 1, $pages], fn($p) => $p >= 1 && $p <= $pages)) as $p): ?>
      <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="<?= $qs(['page' => $p]) ?>"><?= $p ?></a></li>
    <?php endforeach; ?></ul></nav>
  <?php endif; ?>
</div>
<?php view('layout/footer'); ?>
