<?php
/** Live part of AI Employees (re-rendered every few seconds). @var array $agents @var array $board @var array $events @var array $daily @var array $counts @var array $summary @var array $commands @var bool $manage */
require_once __DIR__ . '/_helpers.php';
$cols = [
    'running' => ['Running', 'fa-bolt', 'run', $counts['running']],
    'needs_approval' => ['Needs approval', 'fa-user-check', 'warn', $counts['approval']],
    'queued' => ['Queued', 'fa-hourglass-half', 'off', $counts['queued']],
    'completed' => ['Completed', 'fa-circle-check', 'ok', null],
    'failed' => ['Failed / cancelled', 'fa-triangle-exclamation', 'bad', null],
];
?>
<?php $S = $summary; $n = fn(int $v) => number_format($v); ?>
<section class="ai-command-center" id="aiCommandCenter" aria-labelledby="aiCommandCenterTitle">
  <header class="ai-command-head">
    <div>
      <span class="ai-command-eyebrow"><i class="fa-solid fa-tower-broadcast"></i> AI Employee Command Center</span>
      <h2 id="aiCommandCenterTitle">Live operations overview</h2>
      <p>One place to see what your AI team is doing and what needs your decision.</p>
    </div>
    <span class="ai-command-live"><span class="ai-live-dot"></span> Live</span>
  </header>
  <?php
    if ($S['approval'] > 0) {
      $attention = ['tone-warn', 'fa-user-check', 'Review required', $S['approval'] . ' task' . ($S['approval'] === 1 ? '' : 's') . ' waiting for approval', url('/ai-employees/tasks?status=needs_approval'), 'Review approvals'];
    } elseif ($S['failed'] > 0) {
      $attention = ['tone-bad', 'fa-triangle-exclamation', 'Failures need attention', $S['failed'] . ' task' . ($S['failed'] === 1 ? '' : 's') . ' failed or was cancelled', url('/ai-employees/tasks?status=failed'), 'Review failures'];
    } elseif ($S['running'] > 0) {
      $attention = ['tone-run', 'fa-bolt', 'AI team is working', $S['running'] . ' task' . ($S['running'] === 1 ? '' : 's') . ' running now', url('/ai-employees/tasks?status=running'), 'View running tasks'];
    } else {
      $attention = ['tone-ok', 'fa-circle-check', 'All clear', 'No approvals, failures or running tasks need attention', url('/ai-employees/tasks'), 'View all tasks'];
    }
  ?>
  <div class="ai-command-grid">
    <div class="ai-command-attention <?= $attention[0] ?>">
      <span class="ai-command-attention-ic"><i class="fa-solid <?= $attention[1] ?>"></i></span>
      <div class="min-w-0">
        <span>Current focus</span>
        <strong><?= e($attention[2]) ?></strong>
        <p><?= e($attention[3]) ?></p>
      </div>
      <a href="<?= $attention[4] ?>"><?= e($attention[5]) ?> <i class="fa-solid fa-arrow-right"></i></a>
    </div>
    <div class="ai-command-metrics" aria-label="Live AI team counts">
      <a href="<?= url('/ai-employees/tasks?status=running') ?>" class="ai-command-metric">
        <i class="fa-solid fa-bolt tone-run"></i><div><b><?= $n($S['running']) ?></b><span>Running now</span></div>
      </a>
      <a href="<?= url('/ai-employees/tasks?status=needs_approval') ?>" class="ai-command-metric">
        <i class="fa-solid fa-user-check tone-warn"></i><div><b><?= $n($S['approval']) ?></b><span>Needs approval</span></div>
      </a>
      <a href="<?= url('/ai-employees/tasks?status=queued') ?>" class="ai-command-metric">
        <i class="fa-solid fa-hourglass-half tone-off"></i><div><b><?= $n($S['queued']) ?></b><span>Queued</span></div>
      </a>
      <a href="<?= url('/ai-employees/tasks') ?>" class="ai-command-metric">
        <i class="fa-solid fa-circle-check tone-ok"></i><div><b><?= $n($S['completed_today']) ?></b><span>Done today</span></div>
      </a>
    </div>
  </div>
  <div class="ai-command-work">
    <?php if ($manage): ?>
    <form class="ai-command-composer" id="aiCommandForm" novalidate>
      <div class="ai-command-composer-head">
        <div><span><i class="fa-solid fa-wand-magic-sparkles"></i> New task</span><p>Write it or record a voice instruction. The future AI Task Orchestrator will route it to the right employee.</p></div>
        <span class="ai-command-ready"><i class="fa-solid fa-circle-check"></i> Orchestrator-ready queue</span>
      </div>
      <label for="aiCommandInstruction" class="visually-hidden">Task instruction</label>
      <div class="ai-command-input-wrap">
        <textarea id="aiCommandInstruction" name="instruction" class="form-control" rows="3" maxlength="3000" placeholder="Example: Prepare next week's social media plan for the Marketing department…" data-command-instruction></textarea>
        <button type="button" class="ai-command-mic" data-command-mic aria-label="Record a voice instruction" title="Record a voice instruction"><i class="fa-solid fa-microphone"></i></button>
      </div>
      <div class="ai-command-recording" data-command-recording hidden>
        <span class="ai-command-recording-dot"></span>
        <span><b data-command-recording-label>Recording</b> <time data-command-time>00:00</time></span>
        <button type="button" class="btn btn-sm btn-light" data-command-stop><i class="fa-solid fa-stop"></i> Stop</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-command-cancel><i class="fa-solid fa-xmark"></i> Cancel</button>
      </div>
      <div class="ai-command-preview" data-command-preview hidden>
        <audio controls preload="metadata" data-command-audio></audio>
        <span><i class="fa-solid fa-file-waveform"></i> Voice instruction ready</span>
        <button type="button" class="btn btn-sm btn-outline-danger" data-command-delete><i class="fa-solid fa-trash-can"></i> Delete</button>
      </div>
      <div class="ai-command-footer">
        <div class="ai-command-hint"><span data-command-count>0 / 3000</span><span data-command-status role="status" aria-live="polite">Text or voice can be submitted.</span></div>
        <button type="submit" class="btn btn-primary" id="aiCommandSend" data-command-send><i class="fa-solid fa-paper-plane"></i> Send Task</button>
      </div>
    </form>
    <?php else: ?>
    <div class="ai-command-readonly"><i class="fa-solid fa-lock"></i><div><b>Command submission is restricted</b><p>Ask an automation manager to submit instructions to the AI Task Orchestrator.</p></div></div>
    <?php endif; ?>
    <section class="ai-command-activity" aria-labelledby="aiCommandActivityTitle">
      <header><div><span>Recent task activity</span><h3 id="aiCommandActivityTitle">Your latest submissions</h3></div><a href="<?= url('/ai-employees/tasks') ?>">View task board <i class="fa-solid fa-arrow-right"></i></a></header>
      <ol data-command-activity>
        <?php foreach ($commands as $command): ?>
          <li data-command-row="<?= (int)$command['id'] ?>">
            <span class="ai-command-activity-ic"><i class="fa-solid <?= $command['input_type'] === 'text' ? 'fa-align-left' : 'fa-microphone-lines' ?>"></i></span>
            <div><p><?= e($command['instruction'] !== '' ? $command['instruction'] : 'Voice instruction') ?></p><span><?= e(ucfirst($command['input_type'])) ?> · <?= e(ai_ago($command['created_at'])) ?></span></div>
            <b class="ai-command-status tone-queued"><i class="fa-solid fa-hourglass-half"></i> Queued</b>
          </li>
        <?php endforeach; ?>
        <?php if (!$commands): ?>
          <li class="ai-command-empty" data-command-empty><i class="fa-regular fa-paper-plane"></i><span>No tasks submitted yet. Your next instruction will appear here.</span></li>
        <?php endif; ?>
      </ol>
    </section>
  </div>
</section>

<div class="ep-kpis ai-kpis" aria-label="AI Employees overview">
  <div class="ep-kpi ai-kpi"><span class="ic navy"><i class="fa-solid fa-robot"></i></span><div><b><?= $n($S['agents']) ?></b><span>Total AI agents</span><em><?= $S['planned'] ?> planned · <?= $S['paused'] ?> paused</em></div></div>
  <div class="ep-kpi ai-kpi"><span class="ic green"><i class="fa-solid fa-user-check"></i></span><div><b><?= $n($S['active']) ?></b><span>Active agents</span><em><?= $S['working_agents'] ?> working right now</em></div></div>
  <div class="ep-kpi ai-kpi"><span class="ic <?= $S['running'] ? 'blue' : 'navy' ?>"><i class="fa-solid fa-bolt"></i></span><div><b><?= $n($S['running']) ?></b><span>Running tasks</span><em><?= $S['running'] ? 'In progress now' : 'Nothing running' ?></em></div></div>
  <div class="ep-kpi ai-kpi"><span class="ic green"><i class="fa-solid fa-circle-check"></i></span><div><b><?= $n($S['completed']) ?></b><span>Completed tasks</span><em><?= $n($S['completed_today']) ?> today<?= $S['rate7'] !== null ? ' · ' . $S['rate7'] . '% success (7 d)' : '' ?></em></div></div>
  <div class="ep-kpi ai-kpi"><span class="ic <?= $S['approval'] ? 'gold' : 'navy' ?>"><i class="fa-solid fa-hourglass-half"></i></span><div><b><?= $n($S['pending']) ?></b><span>Pending tasks</span><em><?= $n($S['queued']) ?> queued · <?= $n($S['approval']) ?> to approve</em></div></div>
  <div class="ep-kpi ai-kpi"><span class="ic <?= $S['failed'] ? 'red' : 'navy' ?>"><i class="fa-solid fa-triangle-exclamation"></i></span><div><b<?= $S['failed'] ? ' class="text-danger"' : '' ?>><?= $n($S['failed']) ?></b><span>Failed tasks</span><em><?= $n($S['failed_today']) ?> today</em></div></div>
</div>

<!-- departments -->
<div class="int-section-title"><span>Departments</span><small><?= count($departments) ?></small></div>
<div class="ai-depts">
  <?php foreach ($departments as $dp): [$dl, $dt, $di] = ['active' => ['Active', 'ok', 'fa-circle-check'], 'planned' => ['Planned', 'plan', 'fa-calendar'], 'locked' => ['Planned', 'plan', 'fa-lock']][$dp['state']]; ?>
  <a class="ai-dept-card state-<?= e($dp['state']) ?>" href="<?= url('/ai-employees/department?slug=' . urlencode($dp['slug'])) ?>" style="--c:<?= e($dp['color']) ?>">
    <span class="ai-dept-ic"><i class="fa-solid <?= e($dp['icon']) ?>"></i></span>
    <span class="min-w-0 flex-grow-1">
      <b><?= e($dp['name']) ?></b>
      <span class="ai-dept-meta"><span class="ai-state tone-<?= $dt ?>"<?= $dp['locked'] ? ' title="Needs integrations that are not built yet"' : '' ?>><i class="fa-solid <?= $di ?>"></i><?= $dl ?></span><small><?= (int)$dp['agents'] ?> agent<?= (int)$dp['agents'] === 1 ? '' : 's' ?> · <?= (int)$dp['active'] ?> active</small></span>
    </span>
  </a>
  <?php endforeach; ?>
</div>

<!-- the team -->
<?php $team = array_values(array_filter($agents, fn($x) => $x['status'] !== 'planned')); $planned = array_values(array_filter($agents, fn($x) => $x['status'] === 'planned'));
$stateCount = array_count_values(array_column($agents, 'state'));
$chips = ['' => ['All', count($agents)], 'working' => ['Working', $stateCount['working'] ?? 0], 'approval' => ['Needs approval', $stateCount['approval'] ?? 0], 'queued' => ['Queued', $stateCount['queued'] ?? 0],
    'idle' => ['Idle', $stateCount['idle'] ?? 0], 'error' => ['Last task failed', $stateCount['error'] ?? 0], 'paused' => ['Paused', $stateCount['paused'] ?? 0], 'planned' => ['Planned', $stateCount['planned'] ?? 0]]; ?>
<div class="ai-agent-filter" role="search" aria-label="Find AI employees">
  <div class="ai-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input type="search" class="form-control" id="aiAgentQ" placeholder="Search AI employees by name, role, department or model…" aria-label="Search AI employees"></div>
  <select class="form-select" id="aiAgentDept" aria-label="Department"><option value="">All departments</option><?php foreach ($departments as $dp): ?><option value="<?= e($dp['name']) ?>"><?= e($dp['name']) ?></option><?php endforeach; ?></select>
  <div class="ai-ev-filters ai-state-chips" role="toolbar" aria-label="Status">
    <?php foreach ($chips as $k => [$l, $n]): if ($k !== '' && !$n) continue; ?><button type="button" class="ai-ev-chip<?= $k === '' ? ' active' : '' ?>" data-agent-state="<?= e($k) ?>" aria-pressed="<?= $k === '' ? 'true' : 'false' ?>"><?= e($l) ?><b><?= (int)$n ?></b></button><?php endforeach; ?>
  </div>
</div>
<div class="ai-agent-none card ep-card" hidden><div class="card-body"><?= empty_state('fa-magnifying-glass', 'No AI employee matches', 'Try another name, department or status.', '<button type="button" class="btn btn-sm btn-primary" data-agent-clear>Show everyone</button>') ?></div></div>
<div class="int-section-title" data-agent-section><span>Your AI team</span><small><?= count($team) ?></small></div>
<div class="ai-team" data-agent-section>
  <?php foreach ($team as $a) echo ai_agent_card($a, $manage); ?>
  <?php if ($manage): ?>
  <button type="button" class="ai-agent ai-agent-add" data-bs-toggle="modal" data-bs-target="#aiAgentModal" data-mode="new">
    <span class="ai-add-ic"><i class="fa-solid fa-plus"></i></span>
    <b>Hire an AI employee</b>
    <small>Content planner, social media manager, researcher… any n8n workflow can report its work here.</small>
  </button>
  <?php endif; ?>
</div>

<?php if ($planned): ?>
<details class="ai-planned" open data-agent-section>
  <summary class="int-section-title mt-4"><span>Planned AI employees</span><small><?= count($planned) ?></small><em>Not active or connected yet — activate one when its workflow is ready</em><i class="fa-solid fa-chevron-down"></i></summary>
  <div class="ai-team ai-team-planned">
    <?php foreach ($planned as $a) echo ai_agent_card($a, $manage); ?>
  </div>
</details>
<?php endif; ?>

<!-- task board -->
<div class="int-section-title mt-4"><span>Task board</span><small class="ai-live-tag"><span class="ai-live-dot"></span>Live</small><a class="ai-section-link" href="<?= url('/ai-employees/tasks') ?>">Search all tasks <i class="fa-solid fa-arrow-right"></i></a></div>
<div class="ai-board">
  <?php foreach ($cols as $k => [$lbl, $ic, $tone, $n]): $items = $board[$k]; ?>
  <section class="ai-col tone-<?= $tone ?>" aria-label="<?= e($lbl) ?>">
    <header><i class="fa-solid <?= $ic ?>"></i><span><?= $lbl ?></span><b><?= $n ?? count($items) ?></b></header>
    <div class="ai-col-body">
      <?php foreach ($items as $t) echo ai_task_card($t, $manage); ?>
      <?php if (!$items): ?><div class="ai-col-empty"><?= ['running' => 'Nobody is working right now', 'needs_approval' => 'Nothing waiting for you', 'queued' => 'Queue is empty', 'completed' => 'No finished tasks yet', 'failed' => 'No failures 🎉'][$k] ?></div><?php endif; ?>
    </div>
  </section>
  <?php endforeach; ?>
</div>

<?php
$groups = ['all' => ['All', null], 'received' => ['Received', ['received']], 'started' => ['Started', ['started']], 'response' => ['Responses', ['response']],
    'completed' => ['Completed', ['completed']], 'escalated' => ['Escalations', ['escalated']], 'error' => ['Errors', ['error']]];
$kindCount = array_count_values(array_column($events, 'kind'));
?>
<!-- activity -->
<div class="int-section-title mt-4"><span>Agent activity</span><small class="ai-live-tag"><span class="ai-live-dot"></span>Live</small></div>
<div class="card ep-card ai-activity">
  <div class="card-header ep-ch">
    <span class="ep-ch-ic"><i class="fa-solid fa-wave-square"></i></span>
    <div class="min-w-0"><div class="ep-ch-t">What your AI team is doing</div><div class="ep-ch-s">Real events from n8n and the inbox — newest first, with time and execution status</div></div>
  </div>
  <div class="ai-ev-filters" role="toolbar" aria-label="Filter activity">
    <?php foreach ($groups as $g => [$gl, $kinds]): $n = $kinds === null ? count($events) : array_sum(array_map(fn($k) => $kindCount[$k] ?? 0, $kinds)); ?>
      <button type="button" class="ai-ev-chip<?= $g === 'all' ? ' active' : '' ?>" data-filter="<?= $g ?>" aria-pressed="<?= $g === 'all' ? 'true' : 'false' ?>"><?= $gl ?><b><?= $n ?></b></button>
    <?php endforeach; ?>
  </div>
  <ol class="ai-evs">
    <?php foreach ($events as $ev) echo ai_event_row($ev, true, $manage); ?>
    <li class="ai-ev-empty"<?= $events ? ' hidden' : '' ?>><i class="fa-regular fa-moon"></i> <span data-all="Activity appears here as soon as an AI employee receives its first task." data-none="No events of this type in the latest <?= count($events) ?>."><?= $events ? '' : 'Activity appears here as soon as an AI employee receives its first task.' ?></span></li>
  </ol>
</div>

<!-- performance -->
<div class="card ep-card mt-3">
  <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-chart-column"></i></span><div><div class="ep-ch-t">Team performance</div><div class="ep-ch-s">Finished tasks per day, last 7 days</div></div></div>
  <div class="card-body">
    <div class="row g-4 align-items-center">
      <div class="col-12 col-xl-6"><?php if (array_sum(array_column($daily, 'ok')) + array_sum(array_column($daily, 'fail')) > 0): ?><div class="ai-chart-wrap"><canvas id="aiChart" data-days='<?= e(json_encode(array_map(fn($d) => date('D j', strtotime($d)), array_keys($daily)))) ?>' data-ok='<?= e(json_encode(array_column(array_values($daily), 'ok'))) ?>' data-fail='<?= e(json_encode(array_column(array_values($daily), 'fail'))) ?>' aria-label="Completed and failed tasks per day"></canvas></div><?php else: ?><?= empty_state('fa-chart-column', 'No finished tasks in the last 7 days', 'The chart fills in as AI employees complete or fail tasks.') ?><?php endif; ?></div>
      <div class="col-12 col-xl-6"><div class="table-responsive"><table class="table ai-perf mb-0">
          <thead><tr><th>AI employee</th><th class="text-end">Done · 7d</th><th class="text-end">Failed · 7d</th><th>Success</th><th class="text-end">Avg. time</th></tr></thead><tbody>
          <?php foreach ($agents as $a): if ($a['status'] === 'planned') continue; $s = $a['stats']; ?>
            <tr><td><a href="<?= url('/ai-employees/view?id=' . (int)$a['id']) ?>" class="d-flex align-items-center gap-2 text-decoration-none"><?= ai_avatar($a, 'xs') ?><span class="text-truncate fw-semibold" style="color:var(--navy)"><?= e($a['name']) ?></span></a></td>
              <td class="text-end"><?= $s['ok7'] ?></td><td class="text-end <?= $s['fail7'] ? 'text-danger' : '' ?>"><?= $s['fail7'] ?></td>
              <td><?php if ($s['rate'] !== null): ?><div class="ai-rate"><div class="ai-bar slim"><span style="width:<?= $s['rate'] ?>%;background:<?= $s['rate'] >= 90 ? '#16A34A' : ($s['rate'] >= 70 ? '#E7A410' : '#DC2626') ?>"></span></div><b><?= $s['rate'] ?>%</b></div><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
              <td class="text-end"><?= e(ai_dur($s['avg_ms'])) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
  </div>
</div>
