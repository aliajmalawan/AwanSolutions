<?php
/** One AI department. @var array $d @var array $agents @var bool $manage @var bool $social @var string $month @var array $calendar @var array $socialCounts @var array $bySlug */
use App\Services\SocialMediaService as SM;
require_once __DIR__ . '/_helpers.php';
view('layout/header', compact('title', 'active'));
[$stL, $stT, $stI] = ['active' => ['Active', 'ok', 'fa-circle-check'], 'planned' => ['Planned', 'plan', 'fa-calendar'], 'locked' => ['Planned department', 'plan', 'fa-lock']][$d['state']];
$who = fn(?string $slug) => $slug && isset($bySlug[$slug]) ? $bySlug[$slug] : null;
?>
<div class="page-pad int-page ep-page ai-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/ai-employees') ?>"><i class="fa-solid fa-arrow-left"></i> AI Employees</a><span>/</span><span aria-current="page"><?= e($d['name']) ?></span></nav>

  <section class="ep-hero ai-hero ai-profile" style="--c:<?= e($d['color']) ?>">
    <div class="ep-hero-main">
      <span class="ai-ava xl" style="--c:<?= e($d['color']) ?>"><i class="fa-solid <?= e($d['icon']) ?>"></i></span>
      <div class="min-w-0">
        <div class="ai-dept on-dark">Department</div>
        <div class="d-flex align-items-center flex-wrap gap-2"><h1><?= e($d['name']) ?></h1><span class="ai-state on-dark tone-<?= $stT ?>"><i class="fa-solid <?= $stI ?>"></i><?= $stL ?></span></div>
        <p class="mb-2"><?= e((string)$d['description']) ?></p>
        <div class="ep-hero-meta">
          <span><i class="fa-solid fa-users"></i><?= (int)$d['agents'] ?> AI employee<?= (int)$d['agents'] === 1 ? '' : 's' ?></span>
          <span><i class="fa-solid fa-circle-check"></i><?= (int)$d['active'] ?> active</span>
          <span><i class="fa-regular fa-calendar"></i><?= (int)$d['planned'] ?> planned</span>
        </div>
      </div>
    </div>
  </section>

  <?php if ($d['locked']): ?>
  <div class="ai-plan-note" role="note">
    <span class="ai-plan-note-ic"><i class="fa-solid fa-lock"></i></span>
    <div>
      <b>Planned department — architecture only.</b>
      No social media account is connected, no access token is stored, and nothing is scheduled, published or sent as a DM.
      Its AI employees stay <b>Planned</b> and cannot be activated until the Instagram, LinkedIn and TikTok integrations are built.
    </div>
  </div>
  <?php endif; ?>

  <div class="int-section-title mt-3"><span><?= $social ? 'Department team' : 'AI employees' ?></span><small><?= count($agents) ?></small></div>
  <?php if ($agents): ?>
  <div class="ai-team<?= $d['locked'] ? ' ai-team-planned' : '' ?>"><?php foreach ($agents as $a) echo ai_agent_card($a, $manage); ?></div>
  <?php else: ?>
  <div class="card ep-card"><div class="card-body"><?= empty_state('fa-user-astronaut', 'No AI employees in this department yet', $manage ? 'Use “Hire AI employee” on the AI Employees page and choose this department.' : '') ?></div></div>
  <?php endif; ?>

  <?php if ($social): ?>
  <!-- platforms -->
  <div class="int-section-title mt-4"><span>Platforms</span><small><?= count(SM::PLATFORMS) ?></small></div>
  <div class="ai-platforms">
    <?php foreach (SM::PLATFORMS as $k => [$pl, $pi, $pc, $caps]): ?>
    <article class="ai-platform" style="--c:<?= e($pc) ?>">
      <header><span class="ai-platform-ic"><i class="fa-brands <?= e($pi) ?>"></i></span><div class="min-w-0 flex-grow-1"><h3><?= e($pl) ?></h3></div>
        <span class="int-pill pill-off"><span class="dot"></span>Not connected</span></header>
      <ul class="ai-card-resp"><?php foreach ($caps as $c): ?><li><?= e($c) ?></li><?php endforeach; ?></ul>
      <button type="button" class="btn btn-sm btn-outline-secondary w-100" disabled aria-disabled="true"><i class="fa-solid fa-lock"></i> Connect — not available yet</button>
    </article>
    <?php endforeach; ?>
  </div>

  <!-- workflow -->
  <div class="int-section-title mt-4"><span>Content workflow</span><small>planned</small></div>
  <div class="card ep-card">
    <div class="card-body">
      <ol class="ai-flow">
        <?php foreach (SM::WORKFLOW as $i => [$wl, $wi, $wo, $wd]): $ag = $who($wo); ?>
        <li class="<?= $wo === null ? 'is-human' : '' ?>">
          <span class="ai-flow-ic"><i class="fa-solid <?= e($wi) ?>"></i></span>
          <b><?= $i + 1 ?>. <?= e($wl) ?></b>
          <small><?= e($wd) ?></small>
          <span class="ai-flow-who"><?= $ag ? ai_avatar($ag, 'xs') . ' ' . e($ag['name']) : '<i class="fa-solid fa-user"></i> You' ?></span>
        </li>
        <?php endforeach; ?>
      </ol>
      <p class="small text-muted mb-0 mt-3"><i class="fa-solid fa-shield-halved me-1"></i> Step 4 is always a person: content is published only after someone approves it (the same Approve / Reject flow AI employees already use).</p>
    </div>
  </div>

  <div class="row g-3 mt-1">
    <!-- capabilities -->
    <div class="col-12 col-xl-7">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-list-check"></i></span><div><div class="ep-ch-t">Capabilities roadmap</div><div class="ep-ch-s">What this department will do, who owns it and what it needs</div></div></div>
        <div class="table-responsive"><table class="table ai-perf mb-0">
          <thead><tr><th>Capability</th><th>Owner</th><th>Needs</th><th>Status</th></tr></thead>
          <tbody>
          <?php foreach (SM::CAPABILITIES as $k => [$cl, $cd, $co, $cn]): $ag = $who($co); ?>
            <tr><td><div class="fw-semibold" style="color:var(--navy)"><?= e($cl) ?></div><div class="small text-muted"><?= e($cd) ?></div></td>
              <td class="text-nowrap"><?= $ag ? ai_avatar($ag, 'xs') . ' <span class="small">' . e($ag['name']) . '</span>' : '—' ?></td>
              <td class="small text-muted"><?= e($cn) ?></td>
              <td><span class="ai-state tone-plan"><i class="fa-regular fa-calendar"></i>Planned</span></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
    </div>
    <!-- calendar -->
    <div class="col-12 col-xl-5">
      <?php $first = strtotime($month . '-01'); $days = (int)date('t', $first); $lead = ((int)date('N', $first)) - 1; ?>
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-calendar-days"></i></span>
          <div class="flex-grow-1"><div class="ep-ch-t">Content calendar</div><div class="ep-ch-s"><?= e(date('F Y', $first)) ?> · <?= (int)$socialCounts['posts'] ?> planned posts</div></div>
          <div class="btn-group btn-group-sm">
            <a class="btn btn-outline-secondary" href="<?= url('/ai-employees/department?slug=' . urlencode($d['slug']) . '&month=' . date('Y-m', strtotime('-1 month', $first))) ?>" aria-label="Previous month"><i class="fa-solid fa-chevron-left"></i></a>
            <a class="btn btn-outline-secondary" href="<?= url('/ai-employees/department?slug=' . urlencode($d['slug']) . '&month=' . date('Y-m', strtotime('+1 month', $first))) ?>" aria-label="Next month"><i class="fa-solid fa-chevron-right"></i></a>
          </div>
        </div>
        <div class="card-body">
          <div class="ai-cal" role="grid" aria-label="Content calendar <?= e(date('F Y', $first)) ?>">
            <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $wd): ?><span class="ai-cal-h"><?= $wd ?></span><?php endforeach; ?>
            <?php for ($i = 0; $i < $lead; $i++): ?><span class="ai-cal-d is-out"></span><?php endfor; ?>
            <?php for ($day = 1; $day <= $days; $day++): $key = $month . '-' . str_pad((string)$day, 2, '0', STR_PAD_LEFT); $items = $calendar[$key] ?? []; ?>
              <span class="ai-cal-d<?= $key === date('Y-m-d') ? ' is-today' : '' ?>"><i><?= $day ?></i><?php foreach (array_slice($items, 0, 2) as $p): ?><em class="st-<?= e($p['status']) ?>"><?= e($p['title']) ?></em><?php endforeach; ?></span>
            <?php endfor; ?>
          </div>
          <p class="small text-muted mb-0 mt-3"><i class="fa-solid fa-circle-info me-1"></i> Empty until the department is built: the Social Media Manager will fill it with the month's plan, and approved posts will show their time slot here.</p>
        </div>
      </div>
    </div>
  </div>

  <!-- architecture -->
  <div class="card ep-card mt-3">
    <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-diagram-project"></i></span><div><div class="ep-ch-t">How it will plug in</div><div class="ep-ch-s">Already in place vs. still to build</div></div></div>
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-6">
          <div class="ai-arch ok"><b><i class="fa-solid fa-circle-check"></i> Ready now</b><ul>
            <li>Department, its 4 planned AI employees and their responsibilities</li>
            <li>Task reporting from n8n (<code>/api/n8n/agent-task</code>), activity feed and dashboards</li>
            <li>Approve / Reject flow for content (<code>needs_approval</code>)</li>
            <li>Content calendar and account tables (<code>social_posts</code>, <code>social_accounts</code>) — empty</li>
          </ul></div>
        </div>
        <div class="col-md-6">
          <div class="ai-arch todo"><b><i class="fa-regular fa-calendar"></i> To build before it can go live</b><ul>
            <li>Instagram (Meta app review), LinkedIn and TikTok API access</li>
            <li>Encrypted account connection, token refresh and disconnect</li>
            <li>Scheduler + publisher worker with retries and audit log</li>
            <li>DM / comment webhooks with human handover</li>
          </ul></div>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php view('ai/_shared', ['manage' => $manage]); ?>
<?php view('layout/footer'); ?>
