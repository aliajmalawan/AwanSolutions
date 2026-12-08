<?php
/** @var array $items  Integrations, connected first (see IntegrationController::index). */
view('layout/header', compact('title', 'active'));
$connected = array_values(array_filter($items, fn($i) => $i['connected']));
$available = array_values(array_filter($items, fn($i) => !$i['connected']));
$attention = count(array_filter($connected, fn($i) => $i['state'] !== 'ok'));
$card = function (array $i): void {
    $ic = !empty($i['brand']) ? 'fa-brands ' . $i['icon'] : 'fa-solid ' . $i['icon'];
    $tag = $i['href'] ? 'a' : 'div';
    ?>
    <div class="col-12 col-md-6 col-xxl-4 int-item" data-search="<?= e(strtolower($i['name'] . ' ' . $i['vendor'] . ' ' . $i['category'])) ?>">
      <<?= $tag ?> class="int-card state-<?= e($i['state']) ?>"<?= $i['href'] ? ' href="' . e(url($i['href'])) . '"' : '' ?>>
        <div class="int-card-top">
          <span class="int-logo tone-<?= e($i['tone']) ?>"><i class="<?= e($ic) ?>"></i></span>
          <div class="min-w-0 flex-grow-1">
            <div class="int-name"><?= e($i['name']) ?></div>
            <div class="int-cat"><?= e($i['category']) ?> · <?= e($i['vendor']) ?></div>
          </div>
        </div>
        <p class="int-desc"><?= e($i['desc']) ?></p>
        <?php if (!empty($i['note'])): ?><div class="int-note"><i class="fa-solid fa-circle-info"></i> <?= e($i['note']) ?></div><?php endif; ?>
        <?php if ($i['meta']): ?>
          <ul class="int-meta">
            <?php foreach ($i['meta'] as [$mi, $mt]): ?><li><i class="fa-solid <?= e($mi) ?>"></i><span><?= e($mt) ?></span></li><?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <div class="int-foot">
          <span class="int-pill pill-<?= e($i['state']) ?>"><span class="dot"></span><?= e($i['label']) ?></span>
          <?php if ($i['href']): ?>
            <span class="int-cta"><?= $i['connected'] ? 'Manage' : 'Connect' ?> <i class="fa-solid fa-arrow-right"></i></span>
          <?php else: ?>
            <span class="text-muted small"><i class="fa-solid fa-lock"></i> Ask an administrator for access</span>
          <?php endif; ?>
        </div>
      </<?= $tag ?>>
    </div>
    <?php
};
?>
<div class="page-pad int-page">
  <div class="page-head">
    <div>
      <h1>Integrations</h1>
      <div class="sub">Every service connected to your inbox in one place. Open an integration to manage its credentials, sync and logs.</div>
    </div>
    <div class="int-search">
      <i class="fa-solid fa-magnifying-glass"></i>
      <input type="search" class="form-control" id="intFilter" placeholder="Filter integrations…" aria-label="Filter integrations">
    </div>
  </div>

  <div class="int-summary">
    <div><span class="int-sum-ic ok"><i class="fa-solid fa-plug-circle-check"></i></span><div><b><?= count($connected) ?></b><span>Connected</span></div></div>
    <div><span class="int-sum-ic <?= $attention ? 'warn' : 'ok' ?>"><i class="fa-solid fa-triangle-exclamation"></i></span><div><b><?= $attention ?></b><span>Need attention</span></div></div>
    <div><span class="int-sum-ic off"><i class="fa-solid fa-puzzle-piece"></i></span><div><b><?= count($available) ?></b><span>Available</span></div></div>
  </div>

  <div class="int-section-title"><span>Connected</span><small><?= count($connected) ?></small></div>
  <?php if ($connected): ?>
    <div class="row g-3 int-grid"><?php foreach ($connected as $i) $card($i); ?></div>
  <?php else: ?>
    <div class="int-empty"><i class="fa-solid fa-plug"></i><div><b>No integrations connected yet</b><span>Pick one below to get started.</span></div></div>
  <?php endif; ?>

  <?php if ($available): ?>
    <div class="int-section-title mt-4"><span>Available</span><small><?= count($available) ?></small></div>
    <div class="row g-3 int-grid"><?php foreach ($available as $i) $card($i); ?></div>
  <?php endif; ?>

  <div class="int-empty d-none mt-3" id="intNoMatch"><i class="fa-solid fa-magnifying-glass"></i><div><b>No integration matches your filter</b><span>Try another name.</span></div></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const f = document.getElementById('intFilter'); if (!f) return;
  const items = [...document.querySelectorAll('.int-item')];
  f.addEventListener('input', () => {
    const q = f.value.trim().toLowerCase(); let shown = 0;
    items.forEach(el => { const ok = !q || el.dataset.search.includes(q); el.classList.toggle('d-none', !ok); shown += ok; });
    document.getElementById('intNoMatch').classList.toggle('d-none', shown > 0);
  });
});
</script>
<?php view('layout/footer'); ?>
