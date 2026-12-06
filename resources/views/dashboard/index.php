<?php view('layout/header', compact('title', 'active')); ?>
<div class="page-pad">
  <h1 class="h4 mb-3">Dashboard</h1>
  <?php if (!empty($n8n) && !empty($n8n['in_use'])): $cls = ['ok' => 'success', 'warn' => 'warning', 'bad' => 'danger'][$n8n['state']] ?? 'secondary'; ?>
  <div class="alert alert-<?= $cls ?> d-flex flex-wrap align-items-start gap-2 py-2" role="status">
    <i class="fa-solid <?= $n8n['state'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?> mt-1"></i>
    <div class="flex-grow-1">
      <strong>n8n AI: <?= e($n8n['headline']) ?></strong>
      <?php foreach ($n8n['issues'] as $i): ?><div class="small">• <?= e($i) ?></div><?php endforeach; ?>
    </div>
    <a class="btn btn-sm btn-outline-secondary" href="<?= url('/system') ?>">Details</a>
  </div>
  <?php endif; ?>
  <div class="row g-3 mb-4">
    <?php foreach ([
        ['Open conversations', $stats['open'], 'fa-comments', '/inbox?filter=open'],
        ['Unassigned', $stats['unassigned'], 'fa-user-minus', '/inbox?filter=unassigned'],
        ['Unread messages', $stats['unread'], 'fa-envelope', '/inbox?filter=unread'],
        ['Received today', $stats['in_today'], 'fa-inbox', null],
        ['Sent today', $stats['out_today'], 'fa-arrow-up-from-bracket', null],
        ['Failed (24h)', $stats['failed'], 'fa-triangle-exclamation', null],
    ] as [$label, $val, $icon, $href]): ?>
      <div class="col-6 col-lg-4 col-xl-2"><div class="card stat-card h-100"><div class="card-body">
        <div class="text-muted small"><i class="fa-solid <?= $icon ?>"></i> <?= e($label) ?></div>
        <div class="display-6"><?= $href ? '<a class="text-decoration-none text-reset" href="' . url($href) . '">' . (int)$val . '</a>' : (int)$val ?></div>
      </div></div></div>
    <?php endforeach; ?>
  </div>
  <div class="row g-3">
    <div class="col-lg-7"><div class="card"><div class="card-header">By number</div>
      <div class="table-responsive"><table class="table mb-0 align-middle"><thead><tr><th>Number</th><th class="text-end">Open</th><th class="text-end">Unread</th></tr></thead><tbody>
      <?php foreach ($perChannel as $c): ?>
        <tr><td><span class="dot" style="background:<?= e($c['color']) ?>"></span> <?= e($c['name']) ?> <span class="text-muted small"><?= e($c['display_phone']) ?></span></td>
            <td class="text-end"><?= (int)$c['open_count'] ?></td><td class="text-end"><?= (int)$c['unread'] ?></td></tr>
      <?php endforeach; if (!$perChannel): ?><tr><td colspan="3"><?= empty_state('fa-mobile-screen', 'No numbers available', 'Connect a WhatsApp number or ask an admin to grant you access.') ?></td></tr><?php endif; ?>
      </tbody></table></div></div></div>
    <?php if ($perAgent): ?>
    <div class="col-lg-5"><div class="card"><div class="card-header">Open chats per agent</div>
      <div class="table-responsive"><table class="table mb-0"><tbody>
      <?php foreach ($perAgent as $a): ?><tr><td><?= e($a['name']) ?></td><td class="text-end"><?= (int)$a['open_count'] ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div></div>
    <?php endif; ?>
  </div>
</div>
<?php view('layout/footer'); ?>
