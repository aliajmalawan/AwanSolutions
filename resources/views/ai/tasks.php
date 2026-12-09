<?php
/** AI Employees → all tasks, searchable. @var array $f @var array $tasks @var int $total @var int $page @var int $per @var array $agents @var array $departments @var bool $manage @var bool $any */
use App\Services\AiAgentService as AI;
require_once __DIR__ . '/_helpers.php';
view('layout/header', compact('title', 'active'));
$pages = max(1, (int)ceil($total / $per));
$qs = fn(array $over = []) => http_build_query(array_filter(array_merge([
    'q' => $f['q'] ?? '', 'status' => $f['status_key'] ?? '', 'agent' => $f['agent_id'] ?? '', 'department' => $f['department'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? '',
], $over), fn($v) => $v !== '' && $v !== null));
$filtered = (bool)array_diff_key($f, ['status' => 1]) || !empty($f['status_key']);
$statusOpts = ['' => 'All statuses', 'open' => 'Open (queued, running, approval)'] + array_combine(AI::STATUSES, array_map(fn($s) => ai_status_meta($s)[0], AI::STATUSES));
$bySource = array_column($agents, 'source', 'id');
?>
<div class="page-pad int-page ep-page ai-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-arrow-left"></i> AI Employees</a><span>/</span><span aria-current="page">Tasks</span></nav>

  <div class="ai-page-head">
    <div><h1 class="ai-h1">Tasks</h1><p class="text-muted mb-0">Every task your AI employees received — search, filter and open any of them.</p></div>
  </div>

  <form class="ai-filterbar" method="get" action="<?= url('/ai-employees/tasks') ?>" role="search" aria-label="Filter tasks">
    <div class="ai-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" name="q" value="<?= e($f['q'] ?? '') ?>" class="form-control" placeholder="Search title, customer, result, error or id…" aria-label="Search tasks" maxlength="100"></div>
    <select name="status" class="form-select" aria-label="Status"><?php foreach ($statusOpts as $k => $l): ?><option value="<?= e($k) ?>"<?= ($f['status_key'] ?? '') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    <select name="agent" class="form-select" aria-label="AI employee"><option value="">All AI employees</option><?php foreach ($agents as $a): ?><option value="<?= (int)$a['id'] ?>"<?= (int)($f['agent_id'] ?? 0) === (int)$a['id'] ? ' selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select>
    <select name="department" class="form-select" aria-label="Department"><option value="">All departments</option><?php foreach ($departments as $d): ?><option value="<?= e($d['name']) ?>"<?= ($f['department'] ?? '') === $d['name'] ? ' selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select>
    <div class="ai-dates"><input type="date" name="from" value="<?= e($f['from'] ?? '') ?>" class="form-control" aria-label="From date"><span>–</span><input type="date" name="to" value="<?= e($f['to'] ?? '') ?>" class="form-control" aria-label="To date"></div>
    <div class="ai-filter-actions"><button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button><?php if ($filtered): ?><a class="btn btn-outline-secondary" href="<?= url('/ai-employees/tasks') ?>">Clear</a><?php endif; ?></div>
  </form>

  <div class="card ep-card">
    <div class="card-header ep-ch">
      <span class="ep-ch-ic"><i class="fa-solid fa-list-check"></i></span>
      <div class="flex-grow-1"><div class="ep-ch-t"><?= number_format($total) ?> task<?= $total === 1 ? '' : 's' ?><?= $filtered ? ' match' . ($total === 1 ? 'es' : '') : '' ?></div><div class="ep-ch-s">Newest activity first · click a task for its details, timeline and references</div></div>
    </div>
    <?php if ($tasks): ?>
    <div class="table-responsive">
      <table class="table ai-tasktable mb-0">
        <thead><tr><th>Task</th><th>AI employee</th><th>Status</th><th>Execution</th><th>Customer</th><th class="text-end">Duration</th><th class="text-end">Updated</th></tr></thead>
        <tbody>
        <?php foreach ($tasks as $t): [$lbl, $tone, $ic] = ai_status_meta($t['status']); $pi = AI::progressInfo($t['status'], $t['progress'], $t['agent_source']); ?>
          <tr data-task="<?= (int)$t['id'] ?>" role="button" tabindex="0" aria-label="Open task <?= e($t['title']) ?>">
            <td data-label="Task" class="ai-tt-title"><div class="fw-semibold text-truncate"><?= e($t['title']) ?></div>
              <?php if ($manage && $t['error'] && in_array($t['status'], ['failed', 'cancelled'], true)): ?><div class="small text-danger text-truncate"><?= e($t['error']) ?></div>
              <?php elseif ($manage && $t['output']): ?><div class="small text-muted text-truncate"><?= e(mb_strimwidth((string)$t['output'], 0, 120, '…')) ?></div><?php endif; ?></td>
            <td data-label="AI employee"><span class="d-inline-flex align-items-center gap-2"><?= ai_avatar(['color' => $t['color'], 'icon' => $t['icon']], 'xs') ?><span class="text-nowrap"><?= e($t['agent_name']) ?></span></span></td>
            <td data-label="Status"><span class="ai-status tone-<?= $tone ?>"><i class="fa-solid <?= $ic ?>"></i> <?= $lbl ?></span></td>
            <td data-label="Execution" class="ai-tt-exec">
              <?php if ($pi['pct'] !== null): ?><div class="ai-rate"><div class="ai-bar slim"><span style="width:<?= max(3, $pi['pct']) ?>%"></span></div><b><?= $pi['pct'] ?>%</b></div>
              <?php elseif (in_array($t['status'], ['queued', 'running'], true)): ?><span class="small text-muted"><?= e($pi['text']) ?></span>
              <?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
            <td data-label="Customer"><?= $t['contact_name'] || $t['wa_id'] ? '<i class="fa-brands fa-whatsapp text-success me-1"></i>' . e($t['contact_name'] ?: '+' . $t['wa_id']) : '<span class="text-muted">—</span>' ?></td>
            <td data-label="Duration" class="text-end text-nowrap"><?= e(ai_dur($t['duration_ms'] !== null ? (int)$t['duration_ms'] : null)) ?></td>
            <td data-label="Updated" class="text-end text-nowrap" title="<?= e(fmt_datetime($t['updated_at'] ?? $t['created_at'])) ?>"><?= e(ai_ago($t['updated_at'] ?? $t['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="ai-pager" aria-label="Pages">
      <span class="small text-muted">Page <?= $page ?> of <?= $pages ?></span>
      <div class="d-flex gap-2">
        <?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/tasks?' . $qs(['page' => $page - 1])) ?>"><i class="fa-solid fa-chevron-left"></i> Newer</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('/ai-employees/tasks?' . $qs(['page' => $page + 1])) ?>">Older <i class="fa-solid fa-chevron-right"></i></a><?php endif; ?>
      </div>
    </nav>
    <?php endif; ?>
    <?php elseif (!$any): ?>
      <div class="card-body"><?= empty_state('fa-robot', 'No tasks yet', 'Tasks appear here as soon as an AI employee works: a customer message for the WhatsApp AI, a built-in automatic reply, or a report from an n8n workflow (POST /api/n8n/agent-task).',
        '<a class="btn btn-sm btn-outline-secondary" href="' . url('/ai-employees') . '">Back to AI Employees</a>') ?></div>
    <?php else: ?>
      <div class="card-body"><?= empty_state('fa-magnifying-glass', 'No tasks match these filters', 'Try a shorter search, another status or a wider date range.',
        '<a class="btn btn-sm btn-navy" href="' . url('/ai-employees/tasks') . '">Clear filters</a>') ?></div>
    <?php endif; ?>
  </div>
</div>
<?php view('ai/_shared', ['manage' => $manage]); ?>
<?php view('layout/footer'); ?>
