<?php
use App\Models\Channel;

view('layout/header', compact('title', 'active'));
$creds = can('credentials.manage');
$manage = can('channels.manage');
$apiBadge = ['connected' => ['success', 'Connected'], 'error' => ['danger', 'Error'], 'unknown' => ['secondary', 'Not tested']];
$whBadge = ['subscribed' => ['success', 'Subscribed'], 'not_subscribed' => ['warning', 'Not subscribed'], 'error' => ['danger', 'Error'], 'unknown' => ['secondary', 'Not checked']];
$ago = fn(?string $t) => $t ? fmt_datetime(($t)) : null;
?>
<div class="page-pad">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h1 class="h4 mb-0">WhatsApp Channels</h1>
      <div class="text-muted small">Each channel is one WhatsApp number with its own Phone Number ID. Several channels can share a WABA, and you can connect several WABAs.</div></div>
    <div class="d-flex gap-2">
      <?php if ($manage && $wabas): ?>
      <form method="post" action="<?= url('/channels/subscribe-all') ?>" class="m-0"><?= csrf_field() ?>
        <button class="btn btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe all WABAs</button></form>
      <?php endif; ?>
      <?php if ($creds): ?>
      <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="new"><i class="fa-solid fa-plus"></i> Add channel</button>
      <?php endif; ?>
    </div>
  </div>

  <div class="row g-3 mb-3">
    <div class="col-lg-7"><div class="card h-100"><div class="card-body small">
      <strong>App-level webhook (set once in Meta → WhatsApp → Configuration)</strong>
      <div class="mt-2 mb-1 text-muted">Callback URL <span class="text-muted">(public HTTPS)</span></div>
      <div class="input-group input-group-sm mb-3">
        <input type="text" class="form-control font-monospace" id="whCbUrl" value="<?= e($webhookUrl) ?>" readonly aria-label="Callback URL" onclick="this.select()">
        <button type="button" class="btn btn-outline-secondary" id="whCbCopy" title="Copy callback URL"><i class="fa-regular fa-copy"></i> Copy</button>
      </div>
      <div class="mb-1 text-muted">Verify Token <span class="text-muted">(server setting <code>WEBHOOK_VERIFY_TOKEN</code>)</span></div>
      <?php if (!$verifyTokenSet): ?>
        <div class="input-group input-group-sm mb-2"><input type="text" class="form-control text-danger fw-semibold" value="Verify Token Not Configured" readonly aria-label="Verify token status"></div>
        <div class="text-muted">Add <code>WEBHOOK_VERIFY_TOKEN</code> to the server environment, then enter the same value in Meta.</div>
      <?php elseif ($isSuper): ?>
        <div class="input-group input-group-sm mb-2" id="whVt" data-url="<?= url('/channels/verify-token') ?>">
          <input type="password" class="form-control font-monospace" id="whVtInput" value="" placeholder="••••••••••••••••" readonly autocomplete="off" aria-label="Verify token">
          <button type="button" class="btn btn-outline-secondary" id="whVtToggle" title="Show / hide"><i class="fa-regular fa-eye"></i> <span>Show</span></button>
          <button type="button" class="btn btn-outline-secondary" id="whVtCopy" title="Copy verify token"><i class="fa-regular fa-copy"></i> Copy</button>
        </div>
        <div class="text-muted">Shown only to Super Admins, fetched on request and never part of the page source. Paste it in Meta’s “Verify token” field — do not add it to the URL.</div>
      <?php else: ?>
        <div class="input-group input-group-sm mb-2"><input type="password" class="form-control" value="••••••••••••••••" readonly aria-label="Verify token (hidden)"></div>
        <div class="text-muted">Configured. Only a Super Admin can view or copy it.</div>
      <?php endif; ?>
      <div class="mt-2"><span class="text-muted">One URL serves every number: incoming messages are routed to a channel by <code>metadata.phone_number_id</code>. Adding a channel never changes this URL.</span></div>
    </div></div></div>
    <div class="col-lg-5"><div class="card h-100"><div class="card-body small">
      <strong>Global Meta app settings <span class="text-muted fw-normal">(.env)</span></strong>
      <ul class="list-unstyled mb-0 mt-1">
        <li><i class="fa-solid fa-<?= $appCfg['secret'] ? 'circle-check text-success' : 'triangle-exclamation text-danger' ?>"></i> App Secret (webhook signature) — <?= $appCfg['secret'] ? 'configured' : '<strong>missing: webhooks are rejected until WHATSAPP_APP_SECRET is set</strong>' ?></li>
        <li><i class="fa-solid fa-<?= $appCfg['verify'] ? 'circle-check text-success' : 'triangle-exclamation text-danger' ?>"></i> Verify token — <?= $appCfg['verify'] ? 'configured' : 'missing' ?></li>
        <li><i class="fa-solid fa-circle-info text-muted"></i> Graph API version — <code><?= e($appCfg['graph']) ?></code></li>
        <li><i class="fa-solid fa-<?= $appCfg['appId'] ? 'circle-check text-success' : 'circle-info text-muted' ?>"></i> App ID <?= $appCfg['appId'] ? '— subscription checks match our app' : '(optional WHATSAPP_APP_ID) — without it, “subscribed” means any app is subscribed' ?></li>
      </ul>
    </div></div></div>
  </div>

  <?php if (can('credentials.manage')): ?>
  <div class="card mb-3" id="n8nCard" data-url="<?= url('/channels/n8n') ?>">
    <div class="card-header d-flex justify-content-between align-items-center">
      <span><i class="fa-solid fa-diagram-project text-muted me-1"></i> n8n connection <span class="text-muted fw-normal small">— webhook status, plus (optional) the Phone Number ID and credential your n8n workflows use</span></span>
      <button type="button" class="btn btn-sm btn-outline-secondary" id="n8nReload"><i class="fa-solid fa-rotate"></i> Refresh</button>
    </div>
    <?php if ((auth_user()['role'] ?? '') === 'super_admin'): $secretSet = \App\Services\N8nService::secret() !== ''; ?>
    <div class="px-3 pt-3 pb-2 border-bottom" id="n8nSecretRow" data-url="<?= url('/dashboard/n8n-secret') ?>">
      <div class="small mb-1">Header Auth secret <code>N8N_WEBHOOK_SECRET</code> <span class="text-muted">(header <code>X-Awan-Signature</code> — paste the same value into the n8n Header Auth credential)</span></div>
      <?php if ($secretSet): ?>
      <div class="input-group input-group-sm" style="max-width:560px">
        <input type="password" class="form-control font-monospace" id="n8nSecretInput" value="" placeholder="••••••••••••••••" readonly autocomplete="off" aria-label="n8n webhook secret">
        <button type="button" class="btn btn-outline-secondary" id="n8nSecretToggle"><i class="fa-regular fa-eye"></i> <span>Show</span></button>
        <button type="button" class="btn btn-outline-secondary" id="n8nSecretCopy"><i class="fa-regular fa-copy"></i> Copy</button>
      </div>
      <?php else: ?><div class="small fw-semibold">Not set</div><?php endif; ?>
    </div>
    <script>
    (function () {
      const row = document.getElementById('n8nSecretRow'), input = document.getElementById('n8nSecretInput');
      if (!row || !input) return;
      const tog = document.getElementById('n8nSecretToggle'), cp = document.getElementById('n8nSecretCopy'), csrf = <?= json_encode(csrf_token()) ?>;
      const get = () => fetch(row.dataset.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
        .then(r => r.json().then(j => { if (!j.ok) throw new Error(j.error || 'Not allowed'); return j.secret; }));
      const hide = () => { input.value = ''; input.type = 'password'; tog.querySelector('span').textContent = 'Show'; tog.querySelector('i').className = 'fa-regular fa-eye'; };
      const flash = (b, ok) => { const h = b.innerHTML; b.innerHTML = ok ? '<i class="fa-solid fa-check"></i> Copied' : '<i class="fa-solid fa-xmark"></i> Failed'; setTimeout(() => b.innerHTML = h, 1400); };
      tog.addEventListener('click', async () => {
        if (input.value) { hide(); return; }
        tog.disabled = true;
        try { input.value = await get(); input.type = 'text'; tog.querySelector('span').textContent = 'Hide'; tog.querySelector('i').className = 'fa-regular fa-eye-slash'; setTimeout(hide, 60000); }
        catch (e) { alert(e.message); } finally { tog.disabled = false; }
      });
      cp.addEventListener('click', async () => { try { await navigator.clipboard.writeText(input.value || await get()); flash(cp, true); } catch (e) { flash(cp, false); } });
      window.addEventListener('pagehide', hide);
    })();
    </script>
    <?php endif; ?>
    <div class="card-body" id="n8nBody"><div class="text-muted small"><span class="spinner-border spinner-border-sm me-1"></span> Checking n8n…</div></div>
  </div>
  <script>
  (function () {
    const card = document.getElementById('n8nCard'), body = document.getElementById('n8nBody');
    const channels = <?= json_encode(array_map(fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['name'], 'pn' => (string)$c['phone_number_id']], $channels), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const csrf = <?= json_encode(csrf_token()) ?>, syncUrl = <?= json_encode(url('/channels/n8n-sync')) ?>;
    const el = (t, a, ...kids) => { const n = document.createElement(t); for (const k in (a || {})) k === 'class' ? n.className = a[k] : n.setAttribute(k, a[k]); kids.flat().forEach(c => n.append(c instanceof Node ? c : document.createTextNode(c))); return n; };
    const chOf = pn => channels.find(c => c.pn === pn);
    function render(d) {
      body.replaceChildren();
      const w = d.webhook || {};
      const row = (ok, label, text) => el('div', { class: 'small mb-1' }, el('i', { class: 'fa-solid ' + (ok ? 'fa-circle-check text-success' : 'fa-triangle-exclamation text-warning') + ' me-2' }), el('strong', {}, label + ': '), text);
      body.append(el('div', { class: 'mb-3' },
        el('div', { class: 'fw-semibold mb-1' }, 'Webhook — inbox → n8n (AI messages)'),
        row(!!w.url_ok, 'N8N_WEBHOOK_URL', w.url_ok ? (w.host || 'host') + ' · ' + (w.production ? 'production URL' : 'TEST URL (use the Production URL)') : 'not set or not accepted (must be https://)'),
        row(!!w.path_ok, 'Workflow path', w.url_ok ? '“' + (w.path || '') + '”' + (w.path_ok ? ' — matches the Master workflow' : ' — differs from the Master workflow (“' + (w.expected_path || '') + '”)') : '—'),
        row(!!w.secret_ok, 'N8N_WEBHOOK_SECRET', w.secret_ok ? 'set (value is never shown)' : 'missing or shorter than 16 characters'),
        el('div', { class: 'small text-muted' }, 'Configuration check only — nothing is sent, so no n8n execution is used. Live delivery status is on the Dashboard and System Settings.')));
      if (!d.ok) {
        body.append(el('div', { class: 'border-top pt-3' }, el('div', { class: 'fw-semibold mb-1' }, 'Management API (optional)'),
          el('div', { class: 'alert alert-' + (d.configured ? 'danger' : 'info') + ' mb-0 small' }, d.error || 'n8n is not reachable.')));
        return;
      }
      body.append(el('div', { class: 'fw-semibold mb-1 border-top pt-3' }, 'Management API — workflows, Phone Number IDs, credentials'));
      const wfs = d.workflows;
      if (!wfs.length) { body.append(el('div', { class: 'text-muted small' }, 'Connected to n8n, but no workflow uses a WhatsApp node.')); return; }
      const t = el('table', { class: 'table table-sm align-middle mb-3' }, el('thead', {}, el('tr', {}, ['', 'Workflow', 'Phone Number ID(s) in n8n', 'n8n credential (token)', 'Inbox match'].map(h => el('th', {}, h)))));
      const tb = el('tbody'); const foundIds = new Set();
      wfs.forEach(w => {
        w.phone_number_ids.forEach(i => foundIds.add(i));
        const cb = el('input', { type: 'checkbox', name: 'workflow_ids[]', value: w.id, class: 'form-check-input' });
        if (w.blocked) { cb.disabled = true; }
        const match = w.phone_number_ids.map(i => { const c = chOf(i); return el('span', { class: 'badge text-bg-' + (c ? 'success' : 'warning') + ' me-1' }, c ? '✓ ' + c.name : '⚠ not in Inbox'); });
        tb.append(el('tr', {},
          el('td', {}, cb),
          el('td', {}, el('div', { class: 'fw-semibold' }, w.name), el('span', { class: 'badge text-bg-' + (w.active ? 'success' : 'secondary') }, w.active ? 'active' : 'inactive'), w.trigger_enabled ? el('span', { class: 'badge text-bg-warning ms-1', title: 'Enabled WhatsApp Trigger' }, 'trigger on') : '', w.blocked ? el('div', { class: 'small text-danger mt-1' }, w.blocked) : ''),
          el('td', {}, w.phone_number_ids.length ? w.phone_number_ids.map(i => el('code', { class: 'me-1' }, i)) : '—', w.nodes.some(n => n.dynamic) ? el('div', { class: 'small text-muted' }, 'some nodes use an expression') : ''),
          el('td', {}, w.credentials.length ? w.credentials.map(c => el('div', {}, el('span', { class: 'badge text-bg-secondary' }, c.name))) : '—', el('div', { class: 'small text-muted' }, 'token is hidden by n8n')),
          el('td', {}, match.length ? match : '—')));
      });
      t.append(tb); body.append(el('div', { class: 'table-responsive' }, t));

      const form = el('form', { method: 'post', action: syncUrl, class: 'row g-2 align-items-end border-top pt-3' });
      form.append(el('input', { type: 'hidden', name: '_csrf', value: csrf }));
      const chSel = el('select', { name: 'channel_id', class: 'form-select form-select-sm', required: '' }, channels.map(c => el('option', { value: c.id }, c.name + ' — ' + c.pn)));
      const fromSel = el('select', { name: 'from', class: 'form-select form-select-sm', required: '' }, [...foundIds].map(i => el('option', { value: i }, i + (chOf(i) ? ' (' + chOf(i).name + ')' : ' (unknown)'))));
      const tok = el('input', { type: 'checkbox', name: 'push_token', value: '1', class: 'form-check-input', checked: '' });
      form.append(
        el('div', { class: 'col-md-3' }, el('label', { class: 'form-label small mb-1' }, 'Push this channel'), chSel),
        el('div', { class: 'col-md-3' }, el('label', { class: 'form-label small mb-1' }, 'replacing this n8n ID'), fromSel),
        el('div', { class: 'col-md-3' }, el('div', { class: 'form-check' }, tok, el('label', { class: 'form-check-label small' }, 'also update the access token in the n8n credential'))),
        el('div', { class: 'col-md-3 text-md-end' }, el('button', { class: 'btn btn-success btn-sm' }, el('i', { class: 'fa-solid fa-cloud-arrow-up' }), ' Update n8n')),
        el('div', { class: 'col-12 small text-muted' }, 'Ticked workflows are backed up (storage/n8n-backups) and then saved in n8n; the Phone Number ID is replaced in every WhatsApp node that uses the chosen old ID. The token is sent to n8n over HTTPS and is never shown. Workflows with an active WhatsApp Trigger are blocked on purpose.'));
      form.addEventListener('submit', ev => {
        const n = body.querySelectorAll('input[name="workflow_ids[]"]:checked').length;
        if (!n) { ev.preventDefault(); alert('Tick at least one workflow.'); return; }
        // the workflow checkboxes live outside the form: copy them in
        form.querySelectorAll('input.copy').forEach(x => x.remove());
        body.querySelectorAll('input[name="workflow_ids[]"]:checked').forEach(c => form.append(el('input', { type: 'hidden', class: 'copy', name: 'workflow_ids[]', value: c.value })));
        if (!confirm('Update ' + n + ' n8n workflow(s)' + (tok.checked ? ' and the WhatsApp credential token' : '') + '? A backup is saved first.')) ev.preventDefault();
      });
      body.append(form);
    }
    function load() {
      body.replaceChildren(el('div', { class: 'text-muted small' }, 'Checking n8n…'));
      fetch(card.dataset.url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then(r => r.json().catch(() => ({ ok: false, error: 'Unexpected response (HTTP ' + r.status + ')' }))).then(render)
        .catch(() => render({ ok: false, configured: true, error: 'Could not reach the inbox server.' }));
    }
    document.getElementById('n8nReload').addEventListener('click', load); load();
  })();
  </script>
  <?php endif; ?>

  <?php if ($wabas): ?>
  <div class="card mb-3"><div class="card-header">WhatsApp Business Accounts <span class="text-muted fw-normal small">— the webhook subscription belongs to the WABA, not the number</span></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>WABA ID</th><th>Channels</th><th>Webhook subscription</th><th class="text-end"></th></tr></thead><tbody>
      <?php foreach ($wabas as $w): [$bc, $bl] = $whBadge[$w['webhook_status']] ?? $whBadge['unknown']; ?>
        <tr>
          <td><code><?= e($w['waba_id']) ?></code></td>
          <td><?= e(implode(', ', $w['channels'])) ?> <span class="text-muted small">(<?= count($w['channels']) ?>)</span></td>
          <td><span class="badge text-bg-<?= $bc ?>"><?= $bl ?></span>
            <?php if ($w['webhook_checked_at']): ?><span class="text-muted small ms-1"><?= e($ago($w['webhook_checked_at'])) ?></span><?php endif; ?>
            <?php if ($w['webhook_error']): ?><div class="small text-danger"><?= e($w['webhook_error']) ?></div><?php endif; ?></td>
          <td class="text-end"><?php if ($manage): ?>
            <form method="post" action="<?= url('/channels/subscribe') ?>" class="d-inline m-0"><?= csrf_field() ?><input type="hidden" name="waba_id" value="<?= e($w['waba_id']) ?>">
              <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div></div>
  <?php endif; ?>

  <div class="card"><div class="table-responsive">
  <table class="table align-middle mb-0">
    <thead><tr><th>Channel</th><th>Number</th><th>IDs</th><th>API</th><th>Webhook</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php foreach ($channels as $c):
        [$ac, $al] = $apiBadge[$c['api_status']] ?? $apiBadge['unknown'];
        [$wc, $wl] = $whBadge[$c['webhook_status']] ?? $whBadge['unknown']; ?>
      <tr data-id="<?= (int)$c['id'] ?>">
        <td>
          <span class="dot" style="background:<?= e($c['color']) ?>"></span> <strong><?= e($c['name']) ?></strong>
          <?php if ($c['is_default']): ?><span class="badge text-bg-warning ms-1" title="Preselected when starting new chats"><i class="fa-solid fa-star"></i> Default</span><?php endif; ?>
          <?php if ($c['business_name']): ?><div class="small text-muted"><?= e($c['business_name']) ?></div><?php endif; ?>
          <?php if ($c['description']): ?><div class="small text-muted"><?= e($c['description']) ?></div><?php endif; ?>
        </td>
        <td><?= e($c['display_phone'] ?: '—') ?>
          <?php if ($c['verified_name']): ?><div class="small text-muted"><?= e($c['verified_name']) ?><?= $c['quality_rating'] ? ' · ' . e($c['quality_rating']) : '' ?></div><?php endif; ?></td>
        <td class="small">
          <div>Phone ID <code><?= e($c['phone_number_id']) ?></code></div>
          <div>WABA <code><?= e($c['waba_id'] ?: '—') ?></code></div>
          <?php if ($c['meta_business_id']): ?><div>Business <code><?= e($c['meta_business_id']) ?></code></div><?php endif; ?>
          <div title="The token is stored encrypted and can never be displayed">Token <code><?= e(Channel::maskToken($c['token_hint'])) ?></code></div>
        </td>
        <td><span class="badge text-bg-<?= $ac ?>"><?= $al ?></span>
          <?php if ($c['api_checked_at']): ?><div class="small text-muted"><?= e($ago($c['api_checked_at'])) ?></div><?php endif; ?>
          <?php if ($c['api_error']): ?><div class="small text-danger" style="max-width:220px"><?= e($c['api_error']) ?></div><?php endif; ?></td>
        <td><span class="badge text-bg-<?= $wc ?>"><?= $wl ?></span>
          <div class="small text-muted"><?= $c['last_webhook_at'] ? 'Last message ' . e($ago($c['last_webhook_at'])) : 'No message received yet' ?></div>
          <?php if ($c['webhook_error']): ?><div class="small text-danger" style="max-width:220px"><?= e($c['webhook_error']) ?></div><?php endif; ?></td>
        <td><span class="badge text-bg-<?= $c['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e($c['status']) ?></span>
          <?php if (isset($modes[$c['id']]) && $manage): ?>
          <form class="d-flex gap-1 mt-1" method="post" action="<?= url('/channels/automation') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <select name="mode" class="form-select form-select-sm" style="width:auto" title="Who answers new customer messages on this number" aria-label="Automation mode">
              <?php foreach (['rules' => 'Rules (built-in)', 'ai' => 'AI (n8n)', 'off' => 'Off'] as $k => $label): ?><option value="<?= $k ?>"<?= $modes[$c['id']] === $k ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
            </select><button class="btn btn-sm btn-outline-secondary">Set</button></form>
          <?php endif; ?></td>
        <td class="text-end text-nowrap">
          <?php if ($manage): ?>
          <button class="btn btn-sm btn-outline-success js-test" title="Test connection"><i class="fa-solid fa-plug-circle-check"></i> Test</button>
          <?php if ($c['waba_id']): ?>
          <form class="d-inline" method="post" action="<?= url('/channels/subscribe') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary" title="Subscribe the app to this channel's WABA"><i class="fa-solid fa-tower-broadcast"></i></button></form>
          <?php endif; ?>
          <?php if (!$c['is_default'] && $c['status'] === 'active'): ?>
          <form class="d-inline" method="post" action="<?= url('/channels/default') ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-sm btn-outline-warning" title="Make default"><i class="fa-regular fa-star"></i></button></form>
          <?php endif; ?>
          <button class="btn btn-sm btn-outline-primary" title="Edit" data-bs-toggle="modal" data-bs-target="#chModal" data-mode="edit"
            data-channel='<?= e(json_encode($c)) ?>'><i class="fa-solid fa-pencil"></i></button>
          <?php endif; if ($creds): ?>
          <form class="d-inline" method="post" action="<?= url('/channels/delete') ?>" data-confirm="The channel is disconnected from the inbox. Channels with chats must be set to inactive instead." data-confirm-title="Remove channel?" data-confirm-ok="Remove"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="fa-solid fa-trash"></i></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; if (!$channels): ?>
      <tr><td colspan="7"><?= empty_state('fa-mobile-screen', 'No channels connected yet', 'Add your first WhatsApp Business number to start receiving chats.') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div></div>
</div>

<div class="modal fade" id="chModal" tabindex="-1"><div class="modal-dialog modal-lg"><form class="modal-content" method="post" id="chForm" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="id">
  <div class="modal-header"><h5 class="modal-title" id="chTitle">Add channel</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label">Channel name</label><input name="name" class="form-control" required maxlength="100" placeholder="e.g. Sales, Support"></div>
      <div class="col-md-6"><label class="form-label">Business name</label><input name="business_name" class="form-control" maxlength="150" placeholder="Legal / display business name"></div>
      <div class="col-12"><label class="form-label">Description</label><input name="description" class="form-control" maxlength="500" placeholder="What is this number used for?"></div>
      <?php if ($creds): ?>
      <div class="col-12"><hr class="my-1"><div class="small text-muted">Credentials come from Meta Business Manager → WhatsApp → API Setup.</div></div>
      <div class="col-md-6"><label class="form-label">Phone Number ID</label><input name="phone_number_id" class="form-control" required inputmode="numeric"></div>
      <div class="col-md-6"><label class="form-label">WhatsApp Business Account ID (WABA)</label><input name="waba_id" class="form-control" inputmode="numeric">
        <div class="form-text">Needed for templates and webhook subscription.</div></div>
      <div class="col-md-6"><label class="form-label">Meta Business ID <span class="text-muted">(optional)</span></label><input name="meta_business_id" class="form-control" inputmode="numeric"></div>
      <div class="col-md-6"><label class="form-label">Access token</label>
        <input name="access_token" type="password" class="form-control" autocomplete="new-password">
        <div class="form-text" id="tokHelp">Permanent system-user token. Stored encrypted; never shown again.</div></div>
      <div class="col-12"><button type="button" class="btn btn-sm btn-outline-secondary" id="btnValidate"><i class="fa-solid fa-shield-halved"></i> Validate credentials</button>
        <span class="small ms-2" id="valResult"></span></div>
      <?php else: ?>
      <div class="col-12"><div class="alert alert-light border small mb-0">API credentials can only be changed by users with the “credentials” permission.</div></div>
      <?php endif; ?>
      <div class="col-md-3"><label class="form-label">Colour</label><input name="color" type="color" class="form-control form-control-color" value="#25D366"></div>
      <div class="col-md-5 d-none" id="statusWrap"><label class="form-label">Status</label>
        <select name="status" class="form-select"><option value="active">Active</option><option value="inactive">Inactive (stops sending, keeps history)</option></select></div>
    </div>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Save &amp; verify</button></div>
</form></div></div>

<script>
(function () {
  const flash = (btn, ok) => { const h = btn.innerHTML; btn.innerHTML = ok ? '<i class="fa-solid fa-check"></i> Copied' : '<i class="fa-solid fa-xmark"></i> Failed'; setTimeout(() => btn.innerHTML = h, 1400); };
  const copy = async (text) => { try { await navigator.clipboard.writeText(text); return true; } catch (e) { return false; } };
  const cb = document.getElementById('whCbCopy');
  if (cb) cb.addEventListener('click', async () => flash(cb, await copy(document.getElementById('whCbUrl').value)));
  const box = document.getElementById('whVt');
  if (!box) return;
  const input = document.getElementById('whVtInput'), tog = document.getElementById('whVtToggle'), cp = document.getElementById('whVtCopy');
  const csrf = <?= json_encode(csrf_token()) ?>;
  // The token only ever exists in the input while it is visible and in the clipboard call; it is never stored in a variable outside these handlers.
  const fetchToken = () => fetch(box.dataset.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
    .then(r => r.json().then(j => { if (!j.ok) throw new Error(j.error || 'Not allowed'); return j.token; }));
  const hide = () => { input.value = ''; input.type = 'password'; tog.querySelector('span').textContent = 'Show'; tog.querySelector('i').className = 'fa-regular fa-eye'; };
  tog.addEventListener('click', async () => {
    if (input.value) { hide(); return; }
    tog.disabled = true;
    try { input.value = await fetchToken(); input.type = 'text'; tog.querySelector('span').textContent = 'Hide'; tog.querySelector('i').className = 'fa-regular fa-eye-slash'; setTimeout(hide, 60000); }
    catch (e) { alert(e.message); } finally { tog.disabled = false; }
  });
  cp.addEventListener('click', async () => {
    try { const ok = await copy(input.value || await fetchToken()); flash(cp, ok); } catch (e) { alert(e.message); }
  });
  window.addEventListener('pagehide', hide);
})();
</script>

<script>
const chModal = document.getElementById('chModal'), chForm = document.getElementById('chForm');
chModal.addEventListener('show.bs.modal', ev => {
  const b = ev.relatedTarget, edit = b.dataset.mode === 'edit';
  chForm.reset();
  chForm.action = '<?= url('/channels') ?>' + (edit ? '/update' : '');
  document.getElementById('chTitle').textContent = edit ? 'Edit channel' : 'Add channel';
  document.getElementById('statusWrap').classList.toggle('d-none', !edit);
  const vr = document.getElementById('valResult'); if (vr) vr.textContent = '';
  if (chForm.access_token) {
    chForm.access_token.required = !edit;
    document.getElementById('tokHelp').textContent = edit ? 'Stored token is hidden. Leave blank to keep it, or paste a new one to replace it.' : 'Permanent system-user token. Stored encrypted; never shown again.';
  }
  if (edit) { const c = JSON.parse(b.dataset.channel); for (const k of ['id','name','business_name','description','phone_number_id','waba_id','meta_business_id','color','status']) if (chForm[k]) chForm[k].value = c[k] ?? ''; }
});

// Validate the typed credentials without saving
document.getElementById('btnValidate')?.addEventListener('click', async () => {
  const out = document.getElementById('valResult');
  out.className = 'small ms-2 text-muted'; out.textContent = 'Checking with Meta…';
  try {
    const r = await App.api('/channels/validate', { method: 'POST', json: Object.fromEntries(['id','phone_number_id','waba_id','access_token'].map(k => [k, chForm[k].value])) });
    out.className = 'small ms-2 text-success'; out.textContent = '✓ ' + r.message + (r.warning ? ' (' + r.warning + ')' : '');
  } catch (e) { out.className = 'small ms-2 text-danger'; out.textContent = '✗ ' + e.message; }
});

// Test connection (uses the stored, encrypted token server-side)
document.querySelectorAll('.js-test').forEach(btn => btn.addEventListener('click', async () => {
  const id = btn.closest('tr').dataset.id, html = btn.innerHTML;
  btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Testing';
  try {
    const r = await App.api('/channels/test', { method: 'POST', json: { id } });
    App.toast(r.api, 'success', 8000);
    if (r.webhook) App.toast(r.webhook, /NOT|Could not|No WABA/.test(r.webhook) ? 'warning' : 'success', 8000);
    if (r.warning) App.toast(r.warning, 'warning', 8000);
  } catch (e) { App.toast('Connection failed: ' + e.message, 'danger', 9000); }
  setTimeout(() => location.reload(), 1200);
}));
</script>
<?php view('layout/footer'); ?>
