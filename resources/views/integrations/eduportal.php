<?php
/** @var array $c @var array $logs @var array $sync @var array $hook @var bool $pm */
view('layout/header', compact('title', 'active'));
$st = $c['status'];
$badge = ['connected' => ['success', 'Connected', 'fa-circle-check'], 'error' => ['danger', 'Connection problem', 'fa-triangle-exclamation'],
          'unknown' => ['warning', 'Not verified', 'fa-circle-question'], 'disconnected' => ['secondary', 'Disconnected', 'fa-plug-circle-xmark']][$st] ?? ['secondary', 'Disconnected', 'fa-plug-circle-xmark'];
$when = fn($t) => $t !== '' ? fmt_datetime($t) : '—';
$failN = (int)$sync['open_failures'] + (int)$hook['counts']['failed'];
$host = (string)(parse_url((string)$c['base_url'], PHP_URL_HOST) ?: '');
$pill = ['success' => 'ok', 'danger' => 'bad', 'warning' => 'warn'][$badge[0]] ?? 'off';
$autoOn = $c['auto'] && $c['configured'];
?>
<div class="page-pad int-page ep-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/integrations') ?>"><i class="fa-solid fa-arrow-left"></i> Integrations</a><span>/</span><span aria-current="page"><?= e($c['name']) ?></span></nav>

  <section class="ep-hero">
    <div class="ep-hero-main">
      <span class="int-logo tone-gold lg"><i class="fa-solid fa-graduation-cap"></i></span>
      <div class="min-w-0">
        <div class="d-flex align-items-center flex-wrap gap-2">
          <h1><?= e($c['name']) ?></h1>
          <span class="int-pill pill-<?= $pill ?> on-dark"><span class="dot"></span><?= $badge[1] ?></span>
        </div>
        <p>Pull EduPortal leads into Contacts. Credentials are stored encrypted and are never shown again after saving.</p>
        <div class="ep-hero-meta">
          <?php if ($host !== ''): ?><span><i class="fa-solid fa-link"></i><?= e($host) ?></span><?php endif; ?>
          <span><i class="fa-regular fa-clock"></i>Checked <?= e($when($c['checked_at'])) ?></span>
          <span><i class="fa-solid fa-rotate"></i>Auto sync <?= $autoOn ? 'on · every 5 min' : 'off' ?></span>
        </div>
      </div>
    </div>
    <div class="ep-hero-actions">
      <a class="btn btn-hero" href="<?= url('/integrations/eduportal/dashboard') ?>"><i class="fa-solid fa-gauge"></i> Dashboard</a>
      <?php if (can('automation.manage')): ?><a class="btn btn-hero" href="<?= url('/integrations/eduportal/automation') ?>"><i class="fa-solid fa-robot"></i> AI automation</a><?php endif; ?>
      <a class="btn btn-hero" href="<?= url('/logs/api?endpoint=eduportal') ?>"><i class="fa-solid fa-list"></i> Logs</a>
    </div>
  </section>

  <div class="ep-kpis">
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-users"></i></span><div><b><?= number_format((int)$c['imported']) ?></b><span>Imported leads</span></div>
      <?php if ($c['imported']): ?><a href="<?= url('/contacts?source=eduportal') ?>" class="stretched-link" aria-label="View imported leads in Contacts"></a><?php endif; ?></div>
    <div class="ep-kpi"><span class="ic green"><i class="fa-solid fa-user-plus"></i></span><div><b><?= number_format((int)($hook['counts']['created'] ?? 0)) ?></b><span>New via webhook</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $failN ? 'red' : 'green' ?>"><i class="fa-solid fa-<?= $failN ? 'circle-exclamation' : 'shield-halved' ?>"></i></span><div><b><?= $failN ?></b><span>Failed syncs</span></div></div>
    <div class="ep-kpi"><span class="ic gold"><i class="fa-solid fa-clock-rotate-left"></i></span><div><b class="sm"><?= e($when($c['last_sync_at'])) ?></b><span>Last sync</span></div></div>
  </div>

  <?php if ($pm): ?>
  <div class="alert alert-warning small ep-alert"><div class="fw-semibold mb-1"><i class="fa-solid fa-database"></i> Database update pending</div>
    You can already enter the API Base URL and API Key, press <b>Test Connection</b> and <b>Connect EduPortal</b> — these only use the existing settings. Importing leads, the dry run, webhooks and AI automation appear after migrations 013–016 are applied (take a database backup, then run <code>php database/migrate.php</code> on the server).</div>
  <?php endif; ?>

  <div class="row g-3 ep-grid">
    <!-- configuration -->
    <div class="col-12 col-xl-8 order-2 order-xl-1">
      <form class="card ep-card" method="post" action="<?= url('/integrations/eduportal') ?>" autocomplete="off" id="eduForm"><?= csrf_field() ?>
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-sliders"></i></span><div><div class="ep-ch-t">Configuration</div><div class="ep-ch-s">API connection, webhook and sync schedule</div></div></div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-12"><label class="form-label" for="edName">Integration Name</label>
              <input id="edName" name="name" class="form-control" required maxlength="60" value="<?= e($c['name']) ?>"></div>
            <div class="col-12"><label class="form-label" for="edUrl">API Base URL</label>
              <input id="edUrl" name="base_url" type="url" class="form-control" required maxlength="255" placeholder="https://eduportal.pk/api/v1" value="<?= e($c['base_url']) ?>" inputmode="url">
              <div class="form-text">Must start with <code>https://</code> and include the API version path.</div></div>
            <div class="col-12"><label class="form-label" for="edKey">API Key</label>
              <input id="edKey" name="api_key" type="password" class="form-control" maxlength="300" autocomplete="new-password" spellcheck="false"
                     placeholder="<?= $c['has_key'] ? 'Saved (ends in ' . e($c['key_hint']) . ') — leave blank to keep it' : 'ep_live_…' ?>">
              <div class="form-text"><i class="fa-solid fa-lock"></i> Stored encrypted. It is never displayed again, logged, or included in page source. Create it in EduPortal → Integrations · API (Unified Inbox preset).</div></div>
            <div class="col-12"><label class="form-label" for="edHook">Webhook Signing Secret <span class="text-muted fw-normal">(optional — for real-time events)</span></label>
              <input id="edHook" name="webhook_secret" type="password" class="form-control" maxlength="200" autocomplete="new-password" spellcheck="false"
                     placeholder="<?= $hook['has_secret'] ? 'Saved (ends in ' . e($hook['hint']) . ') — leave blank to keep it' : 'Secret shown once when you create the webhook in EduPortal' ?>">
              <div class="form-text"><i class="fa-solid fa-lock"></i> Stored encrypted, never shown again. In EduPortal → Webhooks add this URL, subscribe the events you want, and paste its secret here:</div>
              <div class="input-group input-group-sm mt-1"><input class="form-control font-monospace" readonly value="<?= e($hook['url']) ?>" id="edHookUrl" aria-label="Webhook URL">
                <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(document.getElementById('edHookUrl').value);App.toast('Webhook URL copied','success',1800)"><i class="fa-regular fa-copy"></i> Copy</button></div></div>
            <div class="col-12"><div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" id="edAuto" name="auto_sync" value="1" <?= $c['auto'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="edAuto">Auto Sync</label>
              <div class="form-text">Checks EduPortal for new or changed leads about every 5 minutes (needs the cron worker to run every minute).</div></div></div>
          </div>
        </div>
        <div class="card-footer ep-foot">
          <button class="btn btn-outline-primary" type="submit" formaction="<?= url('/integrations/eduportal/test') ?>"><i class="fa-solid fa-plug-circle-bolt"></i> Test Connection</button>
          <button class="btn btn-success" type="submit"><i class="fa-solid fa-plug-circle-check"></i> <?= $c['configured'] ? 'Save &amp; Reconnect' : 'Connect EduPortal' ?></button>
        </div>
      </form>

      <?php if (!$pm): ?>
      <!-- dry run -->
      <div class="card ep-card mt-3" id="edDry" data-url="<?= e(url('/integrations/eduportal/dryrun')) ?>">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-flask"></i></span><div><div class="ep-ch-t">Dry run</div><div class="ep-ch-s">Preview only, imports nothing</div></div><span class="badge text-bg-secondary" id="edyBadge">Not run</span></div>
        <div class="card-body">
          <p class="small text-muted mb-2">Reads every EduPortal lead and shows what the import <b>would</b> do: new contacts, matches with existing contacts, updates, conflicts and skipped records. It writes <b>no</b> contacts, leads or conversations and sends <b>no</b> WhatsApp message; AI automation is not involved.</p>
          <div class="progress mb-1" style="height:14px" role="progressbar" aria-label="Dry run progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="progress-bar" id="edyBar" style="width:0%"></div></div>
          <div class="small text-muted mb-3" id="edyLine">No dry run yet.</div>
          <div class="edi-grid mb-3" id="edyGrid"></div>
          <div class="alert alert-warning py-2 small d-none" id="edyError"></div>
          <div class="small d-none mb-3" id="edySamples"></div>
          <button type="button" class="btn btn-outline-primary" id="edyRun" <?= $c['configured'] ? '' : 'disabled' ?>><i class="fa-solid fa-magnifying-glass-chart"></i> <span>Run dry run</span></button>
        </div>
      </div>
      <script type="application/json" id="edDryLast"><?= json_encode($dry, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
      <script>
      document.addEventListener('DOMContentLoaded', () => {
        const root = document.getElementById('edDry'); if (!root || !window.App) return;
        const $ = id => document.getElementById(id), n = v => v == null ? '—' : Number(v).toLocaleString();
        const LBL = { created: 'Would create', linked: 'Match existing', updated: 'Would update', unchanged: 'Unchanged', skipped: 'Skipped', archived: 'Archived', conflict: 'Conflicts', failed: 'Errors' };
        let busy = false;
        function render(r, live) {
          const b = $('edyBadge'); const cls = live ? 'primary' : (!r ? 'secondary' : r.status === 'completed' ? 'success' : r.status === 'failed' ? 'danger' : 'warning');
          b.className = 'badge text-bg-' + cls; b.textContent = live ? 'Running' : (!r ? 'Not run' : r.status === 'completed' ? 'Finished' : r.status === 'failed' ? 'Stopped' : 'Partial');
          $('edyBar').style.width = (r ? r.percent : 0) + '%'; $('edyBar').className = 'progress-bar' + (live ? ' progress-bar-striped progress-bar-animated' : '') + (r && r.status === 'completed' ? ' bg-success' : '');
          $('edyLine').textContent = !r ? 'No dry run yet.' : n(r.fetched) + (r.total != null ? ' of ' + n(r.total) : '') + ' leads checked' + (r.pages ? ' — page ' + Math.min(r.page, r.pages) + ' of ' + r.pages : '') + (r.status === 'completed' ? '. Nothing was written, nothing was sent.' : '');
          const g = $('edyGrid'); g.replaceChildren(...(r ? Object.keys(LBL).map(k => { const d = document.createElement('div'); const bb = document.createElement('b'); bb.textContent = n(r.counts[k]); const sp = document.createElement('span'); sp.textContent = LBL[k]; d.append(bb, sp); return d; }) : []));
          const er = $('edyError'); er.classList.toggle('d-none', !(r && r.error)); er.textContent = r && r.error ? r.error : '';
          const sm = $('edySamples'); sm.replaceChildren();
          if (r && r.status === 'completed') {
            const p = document.createElement('div'); p.className = 'text-muted'; p.textContent = 'Would import ' + n(r.would_import) + ' lead(s) · ' + n(r.recent_24h) + ' created in the last 24 h · messages sent: 0 · AI triggered: 0 · records written: 0.'; sm.append(p);
            for (const k of ['conflict', 'skipped', 'created', 'linked']) { const s = (r.samples || {})[k]; if (!s || !s.length) continue; const d = document.createElement('div'); d.className = 'mt-1'; d.textContent = LBL[k] + ' (examples): ' + s.map(x => '#' + x.id + (x.status ? ' ' + x.status : '') + ' ' + x.phone).join(', '); sm.append(d); }
          }
          sm.classList.toggle('d-none', !(r && r.status === 'completed'));
          $('edyRun').disabled = busy; $('edyRun').querySelector('span').textContent = busy ? 'Running…' : (r && r.status === 'completed' ? 'Run dry run again' : 'Run dry run');
        }
        async function run() {
          busy = true; let restart = 1, r = null;
          try {
            for (let i = 0; i < 5000; i++) {
              const res = await App.api(root.dataset.url, { method: 'POST', json: { restart }, quiet: true }); restart = 0; r = res.run; render(r, true);
              if (r.done) break;
            }
            if (r && r.status === 'completed') App.toast('Dry run finished — nothing was imported.', 'success');
            else if (r && r.error) App.toast(r.error, 'warning');
          } catch (e) { App.toast(e.message, 'danger'); }
          busy = false; render(r, false);
        }
        $('edyRun').addEventListener('click', run);
        render(JSON.parse($('edDryLast').textContent), false);
      });
      </script>

      <!-- initial synchronization -->
      <div class="card ep-card mt-3" id="edImport" data-base="<?= e(url('/integrations/eduportal/import')) ?>">
        <div class="card-header ep-ch">
          <span class="ep-ch-ic"><i class="fa-solid fa-cloud-arrow-down"></i></span><div><div class="ep-ch-t">Initial import</div><div class="ep-ch-s">Bring every existing lead into Contacts</div></div><span class="badge text-bg-secondary" id="ediBadge">Not started</span></div>
        <div class="card-body">
          <p class="small text-muted mb-2">Imports every EduPortal lead into Contacts, one page of 100 at a time. You can close this page — the import is saved after every page and continues from where it stopped (here, or automatically when Auto Sync is on).</p>
          <div class="progress mb-1" style="height:14px" role="progressbar" aria-label="Import progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="ediBarWrap"><div class="progress-bar" id="ediBar" style="width:0%"></div></div>
          <div class="small text-muted mb-3" id="ediLine">No import has been run yet.</div>
          <div class="edi-grid mb-3">
            <div><b id="ediFetched">0</b><span>Fetched</span></div>
            <div><b id="ediImported">0</b><span>Imported</span></div>
            <div><b id="ediUpdated">0</b><span>Updated</span></div>
            <div><b id="ediUnchanged">0</b><span>Unchanged</span></div>
            <div><b id="ediSkipped">0</b><span>Skipped</span></div>
            <div><b id="ediFailed">0</b><span>Failed</span></div>
          </div>
          <div class="small text-muted mb-3" id="ediMeta"></div>
          <div class="alert alert-warning py-2 small d-none" id="ediError"></div>
          <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary" id="ediStart" <?= $c['configured'] ? '' : 'disabled' ?>><i class="fa-solid fa-cloud-arrow-down"></i> <span>Start import</span></button>
            <button type="button" class="btn btn-outline-secondary d-none" id="ediRestart"><i class="fa-solid fa-rotate-left"></i> Start over</button>
            <button type="button" class="btn btn-outline-warning d-none" id="ediRetry"><i class="fa-solid fa-arrow-rotate-right"></i> <span>Retry failed</span></button>
          </div>
        </div>
        <div class="d-none" id="ediFailBox">
          <div class="px-3 pb-1 fw-semibold small">Failed records <span class="text-muted fw-normal">(the rest of the import was not affected)</span></div>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Lead ID</th><th>Page</th><th>Error</th><th class="text-end">Tries</th></tr></thead><tbody id="ediFailRows"></tbody></table></div>
        </div>
        <div class="ep-subhead">Sync history</div>
        <div class="table-responsive"><table class="table table-sm small align-middle mb-0 edi-hist">
          <thead><tr><th>Started</th><th>Type</th><th>Status</th><th class="text-end">Fetched</th><th class="text-end" title="New contacts / matched to existing">New/Linked</th><th class="text-end">Upd.</th><th class="text-end">Fail</th></tr></thead>
          <tbody id="ediHist"><tr><td colspan="7" class="text-muted small p-3">No runs yet.</td></tr></tbody></table></div>
      </div>
      <script type="application/json" id="edSync"><?= json_encode($sync + ['configured' => $c['configured']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>

      <?php endif; /* !$pm: dry run + initial import */ ?>

      <?php if ($hook['recent']): ?>
      <div class="card ep-card mt-3" id="webhookEvents">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-satellite-dish"></i></span><div><div class="ep-ch-t">Recent webhook events</div><div class="ep-ch-s">Real-time events pushed by EduPortal</div></div></div>
        <div class="table-responsive"><table class="table table-sm small align-middle mb-0">
          <thead><tr><th>Received</th><th>Event</th><th>Status</th><th>Result</th></tr></thead><tbody>
          <?php foreach ($hook['recent'] as $w): $cls = ['processed' => 'success', 'failed' => 'danger', 'ignored' => 'secondary'][$w['status']] ?? 'warning'; ?>
            <tr><td class="text-nowrap"><?= e(fmt_datetime($w['received_at'])) ?></td><td><code><?= e($w['event_type']) ?></code><?= $w['resource_id'] ? ' #' . e($w['resource_id']) : '' ?></td>
              <td><span class="badge text-bg-<?= $cls ?>"><?= e($w['status']) ?></span></td><td class="text-muted"><?= e($w['error_message'] ?: $w['result']) ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
      </div>
      <?php endif; ?>

      <div class="card ep-card mt-3" id="logs">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-wave-square"></i></span><div><div class="ep-ch-t">Recent activity</div><div class="ep-ch-s">Latest API calls to EduPortal</div></div><a class="ms-auto small fw-semibold" href="<?= url('/logs/api?endpoint=eduportal') ?>">View all <i class="fa-solid fa-arrow-right"></i></a></div>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
          <thead><tr><th>Time</th><th>Request</th><th>Status</th><th class="text-end">ms</th></tr></thead><tbody>
          <?php foreach ($logs as $l): $bad = $l['http_status'] === null || (int)$l['http_status'] >= 400; ?>
            <tr><td class="small text-nowrap"><?= e(fmt_datetime($l['created_at'])) ?></td>
              <td class="small"><code><?= e($l['method']) ?></code> <?= e(preg_replace('/^eduportal\s*/', '', $l['endpoint'])) ?>
                <?php if ($l['response_summary']): ?><div class="text-danger"><?= e($l['response_summary']) ?></div><?php endif; ?></td>
              <td><span class="badge text-bg-<?= $bad ? 'danger' : 'success' ?>"><?= e($l['http_status'] ?? '—') ?></span></td>
              <td class="text-end small text-muted"><?= e($l['duration_ms'] ?? '') ?></td></tr>
          <?php endforeach; if (!$logs): ?>
            <tr><td colspan="4" class="text-muted small p-3">No EduPortal activity yet.</td></tr>
          <?php endif; ?>
          </tbody></table></div>
      </div>
    </div>

    <!-- status + actions -->
    <div class="col-12 col-xl-4 order-1 order-xl-2">
     <div class="ep-side row g-3">
      <div class="col-12 col-md-6 col-xl-12 order-md-2 order-xl-2">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-heart-pulse"></i></span><div><div class="ep-ch-t">Status</div><div class="ep-ch-s">Live health of this integration</div></div></div>
        <div class="card-body">
          <dl class="edu-status mb-0">
            <dt>Connection Status</dt>
            <dd><span class="badge text-bg-<?= $badge[0] ?>"><i class="fa-solid <?= $badge[2] ?>"></i> <?= $badge[1] ?></span>
              <?php if ($c['status_msg']): ?><div class="small text-muted mt-1"><?= e($c['status_msg']) ?></div><?php endif; ?>
              <div class="small text-muted">Checked: <?= e($when($c['checked_at'])) ?></div></dd>
            <dt>Last Sync Time</dt>
            <dd><?= e($when($c['last_sync_at'])) ?><?php if ($c['last_sync_msg']): ?><div class="small text-muted"><?= e($c['last_sync_msg']) ?></div><?php endif; ?></dd>
            <dt>Imported Leads</dt>
            <dd><?= (int)$c['imported'] ?> <span class="small text-muted">linked to contacts</span><?php if ($c['imported']): ?> · <a class="small" href="<?= url('/contacts?source=eduportal') ?>">View in Contacts</a> · <a class="small" href="<?= url('/inbox?source=eduportal&filter=all') ?>">Inbox</a><?php endif; ?></dd>
            <dt>Total New Leads Received</dt>
            <dd><?= (int)($hook['counts']['created'] ?? 0) ?> <span class="small text-muted">via webhook (lead.created)</span></dd>
            <dt>Failed Sync Count</dt>
            <dd><span class="badge text-bg-<?= $failN ? 'danger' : 'success' ?>"><?= $failN ?></span> <span class="small text-muted"><?= (int)$sync['open_failures'] ?> import · <?= (int)$hook['counts']['failed'] ?> webhook</span></dd>
            <dt>Auto Sync</dt>
            <dd><span class="badge text-bg-<?= $c['auto'] && $c['configured'] ? 'success' : 'secondary' ?>"><?= $c['auto'] && $c['configured'] ? 'On — every 5 min' : 'Off' ?></span></dd>
            <dt>Webhook Status</dt>
            <dd><?php if ($hook['has_secret'] && $hook['ready']): ?><span class="badge text-bg-success"><i class="fa-solid fa-satellite-dish"></i> Receiving</span>
                <?php else: ?><span class="badge text-bg-secondary"><?= $hook['ready'] ? 'Not configured' : 'Migration needed' ?></span><?php endif; ?>
              <div class="small text-muted">Last event: <?= e($when($hook['last_at'])) ?> · queued <?= (int)$hook['counts']['pending'] ?> · processed <?= (int)$hook['counts']['processed'] ?> · failed <?= (int)$hook['counts']['failed'] ?></div>
              <?php if ($hook['counts']['failed'] > 0): ?>
              <form method="post" action="<?= url('/integrations/eduportal/webhook/retry') ?>" class="mt-1"><?= csrf_field() ?><button class="btn btn-sm btn-outline-warning"><i class="fa-solid fa-arrow-rotate-right"></i> Retry failed events</button></form>
              <?php endif; ?></dd>
          </dl>
        </div>
      </div>

      </div>
      <div class="col-12 col-md-6 col-xl-12 order-md-1 order-xl-1">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-bolt"></i></span><div><div class="ep-ch-t">Quick actions</div><div class="ep-ch-s">Sync, import and manage</div></div></div>
        <div class="card-body d-grid gap-2 ep-actions">
          <?php if (!$pm): ?>
          <form method="post" action="<?= url('/integrations/eduportal/sync') ?>" class="m-0" data-confirm="Import every lead from EduPortal into Contacts? Existing contacts are matched by WhatsApp number and never duplicated." data-confirm-title="Sync existing leads" data-confirm-ok="Start sync"><?= csrf_field() ?>
            <input type="hidden" name="mode" value="full">
            <button class="btn btn-outline-primary w-100" <?= $c['configured'] ? '' : 'disabled' ?>><i class="fa-solid fa-cloud-arrow-down"></i> Import Existing Leads</button></form>
          <form method="post" action="<?= url('/integrations/eduportal/sync') ?>" class="m-0"><?= csrf_field() ?>
            <input type="hidden" name="mode" value="now">
            <button class="btn btn-primary w-100" <?= $c['configured'] ? '' : 'disabled' ?>><i class="fa-solid fa-rotate"></i> Sync Now</button></form>
          <form method="post" action="<?= url('/integrations/eduportal/lead') ?>" class="m-0"><?= csrf_field() ?>
            <label class="form-label small mb-1" for="edLead">Fetch one lead</label>
            <div class="input-group"><input id="edLead" name="lead_id" class="form-control" inputmode="numeric" pattern="[0-9]*" placeholder="EduPortal lead ID, e.g. 57" required <?= $c['configured'] ? '' : 'disabled' ?>>
              <button class="btn btn-outline-primary" <?= $c['configured'] ? '' : 'disabled' ?>><i class="fa-solid fa-user-plus"></i> Import</button></div></form>
          <?php endif; ?>
          <a class="btn btn-outline-secondary" href="<?= url('/logs/api?endpoint=eduportal') ?>"><i class="fa-solid fa-list"></i> View Logs</a>
          <form method="post" action="<?= url('/integrations/eduportal/disconnect') ?>" class="m-0" data-confirm="This deletes the saved API key and turns Auto Sync off. Contacts that were already imported stay." data-confirm-title="Disconnect EduPortal" data-confirm-ok="Disconnect"><?= csrf_field() ?>
            <button class="btn btn-outline-danger w-100" <?= $c['has_key'] ? '' : 'disabled' ?>><i class="fa-solid fa-link-slash"></i> Disconnect</button></form>
        </div>
      </div>
      </div>
      <div class="col-12 order-3">
      <p class="ep-hint mb-0"><i class="fa-solid fa-circle-info"></i> Leads become Contacts (matched by WhatsApp number). Lead details are added to the contact’s notes; no chat is started and no message is sent.</p>
      </div>
     </div>
    </div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const root = document.getElementById('edImport'); if (!root || !window.App) return;
  const base = root.dataset.base, $ = id => document.getElementById(id);
  let st = JSON.parse($('edSync').textContent), busy = false, stopped = false;
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const n = v => v == null ? '—' : Number(v).toLocaleString();
  const when = t => t ? t.replace('T', ' ').slice(0, 16) : '—';
  const short = t => t ? t.replace('T', ' ').slice(5, 16) : '—';
  const LABEL = { running: ['primary', 'Running'], paused: ['warning', 'Paused'], failed: ['danger', 'Stopped'], completed: ['success', 'Completed'], cancelled: ['secondary', 'Cancelled'] };
  const TYPE = { initial: 'Initial import', incremental: 'Sync', retry: 'Retry failed' };
  function label(r) { return r.interrupted ? ['warning', 'Interrupted'] : (LABEL[r.status] || ['secondary', r.status]); }
  function render() {
    const r = st.current, b = $('ediBadge');
    const [cls, txt] = busy ? ['primary', 'Running'] : (r ? label(r) : ['secondary', 'Not started']);
    b.className = 'badge text-bg-' + cls; b.textContent = txt;
    const pct = r ? r.percent : 0; $('ediBar').style.width = pct + '%'; $('ediBar').className = 'progress-bar' + (busy ? ' progress-bar-striped progress-bar-animated' : '') + (r && r.status === 'completed' ? ' bg-success' : '');
    $('ediBarWrap').setAttribute('aria-valuenow', pct);
    $('ediLine').textContent = !r ? 'No import has been run yet.' : (n(r.fetched) + (r.total != null ? ' of ' + n(r.total) : '') + ' leads fetched' + (r.pages ? ' — page ' + Math.min(r.page, r.pages) + ' of ' + r.pages : '') + ' (' + pct + '%)');
    const g = k => r ? r[k] : 0;
    $('ediFetched').textContent = n(g('fetched')); $('ediImported').textContent = n(g('imported')); $('ediUpdated').textContent = n(g('updated'));
    $('ediUnchanged').textContent = n(g('unchanged')); $('ediSkipped').textContent = n(g('skipped')); $('ediFailed').textContent = n(st.open_failures);
    $('ediImported').title = r ? r.created + ' new contacts + ' + r.linked + ' matched to existing contacts' : '';
    const meta = [];
    if (r) { meta.push('Started ' + when(r.started_at)); if (r.finished_at) meta.push('finished ' + when(r.finished_at)); if (r.conflicts) meta.push(r.conflicts + ' conflict(s) — number matches several contacts'); }
    meta.push('Last sync cursor: ' + when(root.dataset.cursor || ''));
    $('ediMeta').textContent = meta.join(' · ');
    const er = $('ediError'); const msg = r && !busy && (r.status === 'paused' || r.status === 'failed') ? r.error : (r && r.interrupted && !busy ? 'The import was interrupted. Press Resume to continue.' : '');
    er.classList.toggle('d-none', !msg); er.textContent = msg ? (r.status === 'paused' ? 'Paused: ' + msg : msg) : '';
    const resumable = r && !busy && (r.resumable);
    const s = $('ediStart'); s.disabled = busy || !st.configured; s.querySelector('span').textContent = resumable ? 'Resume import' : (r && r.status === 'completed' ? 'Run again' : 'Start import');
    $('ediRestart').classList.toggle('d-none', !(resumable)); $('ediRestart').disabled = busy;
    const rt = $('ediRetry'); rt.classList.toggle('d-none', !(st.open_failures > 0)); rt.disabled = busy || !st.configured; rt.querySelector('span').textContent = 'Retry failed (' + st.open_failures + ')';
    $('ediFailBox').classList.toggle('d-none', !(st.failures && st.failures.length));
    $('ediFailRows').replaceChildren(...(st.failures || []).map(f => row([f.external_id, f.page || '—', f.error || '', f.attempts], [3])));
    $('ediHist').replaceChildren(...((st.history || []).length ? st.history.map(h => { const [c, t] = label(h);
      const tr = row([short(h.started_at), TYPE[h.mode] || h.mode, null, n(h.fetched), n(h.created) + ' / ' + n(h.linked), n(h.updated), n(h.failed)], [3, 4, 5, 6]);
      const sp = document.createElement('span'); sp.className = 'badge text-bg-' + c; sp.textContent = t; tr.children[2].append(sp); if (h.error) tr.children[2].title = h.error; return tr; })
      : [row(['No runs yet.'], [])]));
  }
  function row(cells, right) { const tr = document.createElement('tr'); cells.forEach((v, i) => { const td = document.createElement('td'); if (v != null) td.textContent = v; if (right.includes(i)) td.className = 'text-end'; if (i === 2 && cells.length === 4) td.className = 'small'; tr.append(td); }); return tr; }
  async function loop(runId) {
    busy = true; stopped = false; render(); let pauses = 0;
    try {
      while (!stopped) {
        const r = await App.api(base + '/step', { method: 'POST', json: { run_id: runId }, quiet: true });
        st = Object.assign(st, r, { current: r.run.mode === 'initial' ? r.run : st.current });
        render();
        if (r.run.done) { App.toast(r.run.status === 'completed' ? 'Import finished.' : 'Import ' + r.run.status + '.', r.run.status === 'completed' ? 'success' : 'warning'); break; }
        if (r.run.busy) { await sleep(3000); continue; }
        if (r.run.status === 'failed') break;
        if (r.run.status === 'paused') { if (++pauses > 3) break; await sleep(5000); } else pauses = 0;
      }
    } catch (e) { App.toast(e.message, 'danger'); }
    finally { busy = false; await refresh(); }
  }
  async function refresh() { try { const r = await App.api(base + '/status', { quiet: true }); st = Object.assign(st, r); } catch (_) {} render(); }
  async function begin(body) {
    try { const r = await App.api(base + '/start', { method: 'POST', json: body }); await loop(r.run.id); }
    catch (e) { App.toast(e.message, 'danger'); }
  }
  $('ediStart').addEventListener('click', () => begin({ mode: 'initial' }));
  $('ediRetry').addEventListener('click', () => begin({ mode: 'retry' }));
  $('ediRestart').addEventListener('click', async () => {
    if (await App.confirm({ title: 'Start over?', text: 'The import begins again at page 1. Leads already imported are matched again and will simply show as unchanged — nothing is duplicated.', ok: 'Start over', danger: false })) begin({ mode: 'initial', restart: 1 });
  });
  window.addEventListener('beforeunload', () => { stopped = true; });
  root.dataset.cursor = <?= json_encode((string)$c['cursor']) ?>;
  render();
  if (st.current && st.current.status === 'running' && !st.current.interrupted) loop(st.current.id);   // a run that is still alive (another tab / the cron worker): keep it moving
});
</script>
<?php view('layout/footer'); ?>
