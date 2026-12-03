<?php
use App\Controllers\ReportController as R;
/** @var array $summary @var array $series @var array $channels @var array $agents @var string $from @var string $to @var string $group */
view('layout/header', compact('title', 'active'));
$cards = [
    ['Total conversations', $summary['total_convs'], 'fa-comments', 'all that exist now'],
    ['New conversations', $summary['convs'], 'fa-comment-medical', 'started in this period'],
    ['Incoming messages', $summary['in'], 'fa-inbox', null],
    ['Outgoing messages', $summary['out'], 'fa-paper-plane', $summary['auto'] ? $summary['auto'] . ' automatic' : null],
    ['Unread conversations', $summary['unread'], 'fa-envelope', 'right now'],
    ['Resolved conversations', $summary['resolved'], 'fa-circle-check', 'in this period'],
    ['Open conversations', $summary['open_now'], 'fa-folder-open', 'right now'],
    ['First response time', R::humanDuration($summary['frt_seconds']), 'fa-stopwatch', 'average, human replies'],
    ['Response time', R::humanDuration($summary['resp_seconds']), 'fa-gauge-high', $summary['resp_turns'] . ' answered message(s)'],
    ['Failed sends', $summary['failed'], 'fa-triangle-exclamation', null],
];
$hasData = array_sum(array_map(fn($d) => $d['in'] + $d['out'] + $d['convs'], $series)) > 0;
$today = date('Y-m-d');
$presets = [
    ['Today', $today, $today, 'day'], ['Last 7 days', date('Y-m-d', strtotime('-6 days')), $today, 'day'], ['Last 30 days', date('Y-m-d', strtotime('-29 days')), $today, 'day'],
    ['This month', date('Y-m-01'), $today, 'day'], ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month')), 'day'],
    ['Last 12 months', date('Y-m-01', strtotime('-11 months')), $today, 'month'],
];
$qs = fn(array $o) => '?' . http_build_query(array_filter(array_merge(['from' => $from, 'to' => $to, 'group' => $group, 'channel_id' => $channelId ?: ''], $o), fn($v) => $v !== '' && $v !== null));
$label = fn($k) => $group === 'month' ? date('M Y', strtotime($k . '-01')) : date('D', strtotime($k)) . ', ' . fmt_date($k);
?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>Reports &amp; Analytics</h1>
      <div class="sub"><?= e(fmt_date(($from))) ?> → <?= e(fmt_date(($to))) ?> · <?= $group === 'month' ? 'monthly' : 'daily' ?><?= active_channel_id() && !$channelId ? ' · filtered to the active channel' : '' ?></div></div>
    <form class="d-flex gap-2 flex-wrap align-items-end" method="get" data-no-loader>
      <div><label class="form-label small mb-0">From</label><input type="date" name="from" value="<?= e($from) ?>" class="form-control form-control-sm" max="<?= $today ?>"></div>
      <div><label class="form-label small mb-0">To</label><input type="date" name="to" value="<?= e($to) ?>" class="form-control form-control-sm" max="<?= $today ?>"></div>
      <div><label class="form-label small mb-0">Report</label><select name="group" class="form-select form-select-sm"><option value="day" <?= $group === 'day' ? 'selected' : '' ?>>Daily</option><option value="month" <?= $group === 'month' ? 'selected' : '' ?>>Monthly</option></select></div>
      <div><label class="form-label small mb-0">Number</label><select name="channel_id" class="form-select form-select-sm"><option value="0">All numbers</option>
        <?php foreach ($channelList as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $channelId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <button class="btn btn-sm btn-primary">Apply</button>
      <a class="btn btn-sm btn-outline-secondary" href="<?= e($qs(['export' => 'csv'])) ?>"><i class="fa-solid fa-download"></i> CSV</a>
    </form>
  </div>
  <div class="mb-3 d-flex gap-2 flex-wrap small">
    <?php foreach ($presets as [$name, $f, $t, $g]): ?>
      <a class="badge rounded-pill text-bg-light border text-decoration-none" href="?from=<?= $f ?>&to=<?= $t ?>&group=<?= $g ?><?= $channelId ? '&channel_id=' . $channelId : '' ?>"><?= e($name) ?></a>
    <?php endforeach; ?>
  </div>

  <div class="row g-3 mb-4">
    <?php foreach ($cards as [$lbl, $val, $icon, $hint]): ?>
      <div class="col-6 col-md-4 col-xl"><div class="card stat-card h-100"><div class="card-body">
        <div class="d-flex justify-content-between align-items-start"><div class="text-muted small"><?= e($lbl) ?></div><span class="stat-ic"><i class="fa-solid <?= $icon ?>"></i></span></div>
        <div class="fs-2 fw-semibold mt-1"><?= e((string)$val) ?></div>
        <div class="small text-muted"><?= $hint ? e($hint) : '&nbsp;' ?></div>
      </div></div></div>
    <?php endforeach; ?>
  </div>

  <div class="card mb-4"><div class="card-header"><?= $group === 'month' ? 'Monthly' : 'Daily' ?> activity</div><div class="card-body">
    <?php if ($hasData): ?>
      <div style="height:300px"><canvas id="volChart"></canvas></div>
    <?php else: ?>
      <?= empty_state('fa-chart-column', 'No activity in this period', 'Try a wider date range, or wait for the first conversations to arrive.') ?>
    <?php endif; ?>
  </div>
  <div class="table-responsive"><table class="table table-sm mb-0 align-middle">
    <thead><tr><th><?= $group === 'month' ? 'Month' : 'Date' ?></th><th class="text-end">Incoming</th><th class="text-end">Outgoing</th><th class="text-end">New conversations</th><th class="text-end">Resolved</th></tr></thead>
    <tbody>
    <?php foreach (array_reverse($series, true) as $k => $r): ?>
      <tr><td><?= e($label($k)) ?></td><td class="text-end"><?= (int)$r['in'] ?></td><td class="text-end"><?= (int)$r['out'] ?></td><td class="text-end"><?= (int)$r['convs'] ?></td><td class="text-end"><?= (int)$r['resolved'] ?></td></tr>
    <?php endforeach; ?>
    <tr class="fw-semibold"><td>Total</td><td class="text-end"><?= array_sum(array_column($series, 'in')) ?></td><td class="text-end"><?= array_sum(array_column($series, 'out')) ?></td>
      <td class="text-end"><?= array_sum(array_column($series, 'convs')) ?></td><td class="text-end"><?= array_sum(array_column($series, 'resolved')) ?></td></tr>
    </tbody></table></div></div>

  <div class="row g-3">
    <div class="col-12"><div class="card"><div class="card-header">Channel-wise activity</div>
      <div class="table-responsive"><table class="table mb-0 align-middle"><thead><tr><th>Channel</th><th class="text-end">New chats</th><th class="text-end">Incoming</th><th class="text-end">Outgoing</th><th class="text-end">Resolved</th><th class="text-end">Unread now</th><th class="text-end">Avg response</th></tr></thead><tbody>
      <?php foreach ($channels as $c): ?>
        <tr><td><span class="dot" style="background:<?= e($c['color']) ?>"></span><?= e($c['name']) ?></td><td class="text-end"><?= (int)$c['convs'] ?></td><td class="text-end"><?= (int)$c['in_count'] ?></td><td class="text-end"><?= (int)$c['out_count'] ?></td><td class="text-end"><?= (int)$c['resolved'] ?></td><td class="text-end"><?= (int)$c['unread'] ?></td><td class="text-end"><?= e(R::humanDuration($c['resp_seconds'])) ?></td></tr>
      <?php endforeach; if (!$channels): ?><tr><td colspan="7"><?= empty_state('fa-mobile-screen', 'No channels') ?></td></tr><?php endif; ?>
      </tbody></table></div></div></div>
    <?php if (can('agents.monitor')): ?>
    <div class="col-12"><div class="card"><div class="card-header">Agent-wise performance</div>
      <div class="table-responsive"><table class="table mb-0 align-middle"><thead><tr><th>Agent</th><th class="text-end">Messages sent</th><th class="text-end">Chats handled</th><th class="text-end">Resolved</th><th class="text-end">Assigned open now</th><th class="text-end">Avg response</th></tr></thead><tbody>
      <?php foreach ($agents as $a): ?>
        <tr><td><?= e($a['name']) ?></td><td class="text-end"><?= (int)$a['sent'] ?></td><td class="text-end"><?= (int)$a['chats'] ?></td><td class="text-end"><?= (int)$a['resolved'] ?></td><td class="text-end"><?= (int)$a['open_now'] ?></td><td class="text-end"><?= e(R::humanDuration($a['resp_seconds'])) ?></td></tr>
      <?php endforeach; if (!$agents): ?><tr><td colspan="6"><?= empty_state('fa-user-tie', 'No agents') ?></td></tr><?php endif; ?>
      </tbody></table></div></div></div>
    <?php endif; ?>
  </div>
  <p class="small text-muted mt-3 mb-0">Response time = time from a customer's message to the next reply by a human agent (automatic replies don't count; unanswered messages are excluded). First response = a conversation's first customer message to the first human reply. Unread, open and total figures are as of now.</p>
</div>

<?php if ($hasData): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
(() => {
  const d = <?= json_encode($series, JSON_HEX_TAG) ?>, keys = Object.keys(d), month = <?= $group === 'month' ? 'true' : 'false' ?>;
  const lab = k => month ? new Date(k + '-01T00:00').toLocaleDateString([], { month: 'short', year: '2-digit' }) : new Date(k + 'T00:00').toLocaleDateString([], { day: 'numeric', month: 'short' });
  if (typeof Chart === 'undefined') return; // offline: the table below still has every number
  new Chart(document.getElementById('volChart'), {
    type: 'bar',
    data: { labels: keys.map(lab),
      datasets: [
        { label: 'Incoming', data: keys.map(x => d[x].in), backgroundColor: '#001C3E', borderRadius: 4 },
        { label: 'Outgoing', data: keys.map(x => d[x].out), backgroundColor: '#E7A410', borderRadius: 4 },
        { label: 'New conversations', data: keys.map(x => d[x].convs), type: 'line', borderColor: '#25D366', backgroundColor: '#25D366', tension: .3, pointRadius: 3 },
        { label: 'Resolved', data: keys.map(x => d[x].resolved), type: 'line', borderColor: '#6c757d', backgroundColor: '#6c757d', borderDash: [5, 4], tension: .3, pointRadius: 3 },
      ] },
    options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#EEF1F6' } } },
      plugins: { legend: { position: 'bottom' } } },
  });
})();
</script>
<?php endif; ?>
<?php view('layout/footer'); ?>
