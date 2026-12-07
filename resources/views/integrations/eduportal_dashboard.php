<?php
/** @var array $d @var array $recent */
view('layout/header', compact('title', 'active'));
$c = $d['connection']; $l = $d['leads']; $i = $d['import']; $h = $d['hook']; $ai = $d['ai'];
$conn = ['connected' => ['green', 'Connected', 'fa-circle-check'], 'error' => ['red', 'Connection problem', 'fa-triangle-exclamation'], 'unknown' => ['gold', 'Not verified', 'fa-circle-question']][$c['status']] ?? ['navy', $c['configured'] ? 'Not verified' : 'Not connected', 'fa-plug-circle-xmark'];
$when = fn($t) => $t ? fmt_datetime($t) : '—';
$aiReasons = ['migration_missing' => 'Migration 016 not applied', 'disabled' => 'Switched off', 'no_consent' => 'Opt-in not confirmed', 'no_start_time' => 'Not started', 'no_steps' => 'No steps configured', 'channel_unavailable' => 'Number unavailable'];
$cards = [
    ['Connection', $conn[1], $conn[2], $conn[0], '/integrations/eduportal', true],
    ['Imported leads', $l['total'], 'fa-users', 'navy', '/contacts?source=eduportal', false],
    ['New leads today', $l['new_today'], 'fa-user-plus', 'green', '/contacts?source=eduportal', false],
    ['Updated leads today', $l['updated_today'], 'fa-pen-to-square', 'navy', null, false],
    ['Failed imports (open)', $i['open'], 'fa-triangle-exclamation', $i['open'] ? 'red' : 'green', '/integrations/eduportal/logs?kind=import&result=errors', false],
    ['Webhook events received', $h['total'], 'fa-bolt', 'navy', '/integrations/eduportal/logs?kind=webhook', false],
    ['Webhook failures', $h['failed'], 'fa-circle-exclamation', $h['failed'] ? 'red' : 'green', '/integrations/eduportal/logs?kind=webhook&result=errors', false],
    ['AI automation', $ai['active'] ? 'Active' : 'Off', 'fa-robot', $ai['active'] ? 'green' : 'gold', '/integrations/eduportal/automation', true],
];
?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>Integrations <span class="text-muted fw-normal">/ EduPortal dashboard</span></h1>
      <div class="sub">Health and activity of the EduPortal integration. Customer numbers and e-mail addresses are masked; credentials are never shown.</div></div>
    <div class="d-flex gap-2"><a class="btn btn-outline-secondary" href="<?= url('/integrations/eduportal') ?>"><i class="fa-solid fa-gear"></i> Settings</a>
      <a class="btn btn-outline-secondary" href="<?= url('/integrations/eduportal/logs') ?>"><i class="fa-solid fa-list"></i> All logs</a></div>
  </div>

  <div class="row g-3 mb-3">
    <?php foreach ($cards as [$label, $val, $icon, $tone, $href, $text]): ?>
      <div class="col-6 col-md-4 col-xl-3"><?= $href ? '<a class="stat-link" href="' . url($href) . '">' : '<div class="stat-link">' ?>
        <div class="card stat-card tone-<?= $tone ?> h-100"><div class="card-body">
          <span class="stat-ic"><i class="fa-solid <?= $icon ?>"></i></span>
          <div class="<?= $text ? 'h5 mb-1' : 'stat-num' ?>"><?= $text ? e((string)$val) : (int)$val ?></div>
          <div class="stat-label"><?= e($label) ?></div>
        </div></div><?= $href ? '</a>' : '</div>' ?></div>
    <?php endforeach; ?>
  </div>

  <div class="row g-3">
    <div class="col-lg-6"><div class="card h-100"><div class="card-header fw-semibold">Synchronization</div><div class="card-body small">
      <div class="d-flex justify-content-between"><span class="text-muted">Last successful synchronization</span><span><?= e($when($d['last_sync_at'] ?: $i['last_ok'])) ?></span></div>
      <?php if ($d['last_sync_msg']): ?><div class="text-muted mb-1"><?= e($d['last_sync_msg']) ?></div><?php endif; ?>
      <div class="d-flex justify-content-between"><span class="text-muted">Auto sync</span><span><?= $c['auto'] ? 'On' : 'Off' ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Connection checked</span><span><?= e($when($c['checked_at'])) ?></span></div>
      <?php if ($c['status'] === 'error' && $c['message']): ?><div class="text-danger mt-1"><?= e($c['message']) ?></div><?php endif; ?>
      <div class="d-flex justify-content-between"><span class="text-muted">Failed imports today / open</span><span><?= (int)$i['today'] ?> / <?= (int)$i['open'] ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Archived in EduPortal</span><span><?= (int)$l['archived'] ?></span></div>
      <?php if ($i['last_run']): $r = $i['last_run']; ?>
      <hr class="my-2"><div class="text-muted">Last run: <?= e($r['mode']) ?> · <?= e($r['status']) ?> · <?= e($when($r['started_at'])) ?> — fetched <?= (int)$r['fetched'] ?>, new <?= (int)$r['created'] ?>, updated <?= (int)$r['updated'] ?>, failed <?= (int)$r['failed'] ?></div>
      <?php endif; ?>
    </div></div></div>

    <div class="col-lg-6"><div class="card h-100"><div class="card-header fw-semibold">Webhooks &amp; AI automation</div><div class="card-body small">
      <div class="d-flex justify-content-between"><span class="text-muted">Receiver</span><span><?= $h['has_secret'] ? 'Secret saved' : 'Not configured' ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Last event</span><span><?= e($when($h['last_at'])) ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Received today / total</span><span><?= (int)$h['today'] ?> / <?= (int)$h['total'] ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Waiting in queue</span><span><?= (int)$h['pending'] ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Failed (today / all)</span><span><?= (int)$h['failed_today'] ?> / <?= (int)$h['failed'] ?></span></div>
      <hr class="my-2">
      <div class="d-flex justify-content-between"><span class="text-muted">AI automation</span><span><?= $ai['active'] ? 'Active' : e($aiReasons[$ai['reason']] ?? 'Off') ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Messages sent today</span><span><?= (int)$ai['sent_today'] ?></span></div>
      <div class="d-flex justify-content-between"><span class="text-muted">Scheduled / sent / failed</span><span><?= (int)($ai['counts']['scheduled'] ?? 0) ?> / <?= (int)($ai['counts']['sent'] ?? 0) ?> / <?= (int)($ai['counts']['failed'] ?? 0) ?></span></div>
    </div></div></div>

    <div class="col-12"><div class="card"><div class="card-header d-flex justify-content-between"><span class="fw-semibold">Recent problems</span>
        <a class="small" href="<?= url('/integrations/eduportal/logs?result=errors') ?>">All errors</a></div>
      <?php view('integrations/_log_table', ['rows' => $recent['rows']]); ?></div></div>
  </div>
</div>
<?php view('layout/footer'); ?>
