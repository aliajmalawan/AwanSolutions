<?php
/** n8n connection card (webhook check, Header Auth secret, workflow sync). Needs $channels; optional $back = page to return to after a sync. */
$back = $back ?? '/channels';
?>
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
      if (d.read_only || !wfs.some(w => !w.blocked)) {
        body.append(el('div', { class: 'alert alert-info small mb-0' }, el('i', { class: 'fa-solid fa-lock me-1' }),
          d.read_only ? 'Read-only: this server never changes n8n workflows or credentials. Active and protected workflows (Master, Workflow A, Workflow B) are never touched.'
                      : 'Nothing can be updated here: every workflow is active or protected (Master, Workflow A, Workflow B), and those are never touched.'));
        return;
      }

      const form = el('form', { method: 'post', action: syncUrl, class: 'row g-2 align-items-end border-top pt-3' });
      form.append(el('input', { type: 'hidden', name: '_csrf', value: csrf }));
      form.append(el('input', { type: 'hidden', name: 'back', value: <?= json_encode($back) ?> }));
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

