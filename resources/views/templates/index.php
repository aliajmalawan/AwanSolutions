<?php
use App\Models\Template;
/** @var array $channels @var array $templates @var array $f @var array $facets */
view('layout/header', compact('title', 'active'));
$catLabel = ['MARKETING' => 'Marketing', 'UTILITY' => 'Utility', 'AUTHENTICATION' => 'Authentication'];
$canSend = can('conversations.reply');
// data handed to the preview / send dialogs (plain text only; escaped by json_encode flags)
$js = array_map(fn($t) => ['id' => (int)$t['id'], 'channel_id' => (int)$t['channel_id'], 'channel' => $t['channel_name'], 'name' => $t['name'], 'language' => $t['language'],
    'category' => $t['category'], 'status' => $t['status'], 'body' => $t['body'], 'params' => (int)$t['param_count'], 'header' => $t['header'], 'footer' => $t['footer'],
    'buttons' => $t['buttons'], 'supported' => $t['supported'], 'reason' => $t['reason'], 'active' => (bool)$t['is_active']], $templates);
?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>Message Templates</h1>
      <div class="sub">Create a template here and it is submitted to WhatsApp (Meta) for approval. Fetch the result to message customers after the 24-hour window. Only <b>Approved</b> templates can be sent.</div></div>
    <?php if (can('templates.manage')): ?>
    <div class="d-flex gap-2 flex-wrap align-items-start"><button type="button" class="btn btn-primary text-nowrap" data-tpl-new <?= $channels ? '' : 'disabled' ?>><i class="fa-solid fa-plus"></i> Create template</button>
    <form class="d-flex gap-2 flex-wrap" method="post" action="<?= url('/templates/sync') ?>"><?= csrf_field() ?>
      <select name="channel_id" class="form-select" style="width:200px" required aria-label="Number to sync">
        <?php if (count($channels) > 1): ?><option value="all">All active numbers</option><?php endif; ?>
        <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-success text-nowrap" <?= $channels ? '' : 'disabled' ?>><i class="fa-solid fa-rotate"></i> Fetch from Meta</button>
    </form></div>
    <?php endif; ?>
  </div>

  <form class="row g-2 mb-3" method="get" data-no-loader>
    <div class="col-12 col-md-3"><input name="q" value="<?= e($f['q']) ?>" class="form-control" placeholder="Search name or text" aria-label="Search templates"></div>
    <div class="col-6 col-md-2"><select name="channel_id" class="form-select" aria-label="Number" onchange="this.form.submit()"><option value="0">All numbers</option>
      <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $f['channel_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><select name="status" class="form-select" aria-label="Status" onchange="this.form.submit()"><option value="">Any status</option>
      <?php foreach ($facets['status'] as $s): ?><option value="<?= e($s) ?>" <?= $f['status'] === $s ? 'selected' : '' ?>><?= e(ucwords(strtolower(str_replace('_', ' ', $s)))) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><select name="language" class="form-select" aria-label="Language" onchange="this.form.submit()"><option value="">Any language</option>
      <?php foreach ($facets['language'] as $s): ?><option value="<?= e($s) ?>" <?= $f['language'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><select name="category" class="form-select" aria-label="Category" onchange="this.form.submit()"><option value="">Any category</option>
      <?php foreach ($facets['category'] as $s): ?><option value="<?= e($s) ?>" <?= $f['category'] === $s ? 'selected' : '' ?>><?= e($catLabel[$s] ?? $s) ?></option><?php endforeach; ?></select></div>
    <div class="col-12 col-md-1"><button class="btn btn-outline-secondary w-100" aria-label="Search"><i class="fa-solid fa-magnifying-glass"></i></button></div>
  </form>

  <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Name</th><th>Language</th><th>Category</th><th>Approval status</th><th class="text-center">Variables</th><th class="hide-xs">Number</th><th class="hide-xs">Fetched</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($templates as $i => $t): ?>
      <tr>
        <td><code><?= e($t['name']) ?></code><div class="small text-muted text-truncate" style="max-width:340px"><?= e($t['body']) ?></div></td>
        <td><?= e($t['language']) ?></td>
        <td><?= e($catLabel[$t['category']] ?? ($t['category'] ?: '—')) ?></td>
        <td><span class="badge text-bg-<?= Template::STATUS_BADGE[$t['status']] ?? 'secondary' ?>"><?= e(ucwords(strtolower(str_replace('_', ' ', $t['status'])))) ?></span></td>
        <td class="text-center"><?= (int)$t['param_count'] ?></td>
        <td class="hide-xs"><span class="dot" style="background:<?= e($t['color']) ?>"></span><?= e($t['channel_name']) ?></td>
        <td class="hide-xs small text-muted text-nowrap"><?= e(fmt_datetime(($t['updated_at']))) ?></td>
        <td class="text-end text-nowrap">
          <button class="btn btn-sm btn-outline-secondary" data-tpl-view="<?= $i ?>" title="Preview"><i class="fa-solid fa-eye"></i></button>
          <?php if ($canSend && $t['status'] === 'APPROVED' && $t['supported'] && $t['is_active']): ?>
            <button class="btn btn-sm btn-success" data-tpl-send="<?= $i ?>" title="Send to a customer"><i class="fa-solid fa-paper-plane"></i> Send</button>
          <?php elseif ($t['status'] === 'APPROVED' && !$t['supported']): ?>
            <span class="badge text-bg-light border" title="<?= e($t['reason']) ?>">Not sendable here</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; if (!$templates): ?>
      <tr><td colspan="8"><?= empty_state('fa-file-lines', 'No templates found', $f['q'] !== '' || $f['status'] !== '' || $f['language'] !== '' || $f['category'] !== '' || $f['channel_id'] ? 'Try different filters.' : 'Pick a number and press “Fetch from Meta” to import its templates.') ?></td></tr>
    <?php endif; ?>
    </tbody></table></div></div>
</div>

<!-- preview -->
<div class="modal fade" id="tplView" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="tvTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div id="tvMeta" class="small text-muted mb-2"></div><div class="tpl-bubble" id="tvBubble"></div><div class="small text-warning mt-2" id="tvWarn"></div></div>
</div></div></div>

<!-- send -->
<div class="modal fade" id="tplSendModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Send template</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="small mb-3"><code id="tsName"></code> · <span id="tsLang"></span> · sent from <b id="tsChannel"></b></div>
    <div class="mb-2"><label class="form-label">Customer WhatsApp number <span class="text-danger">*</span></label><input id="tsPhone" class="form-control" placeholder="923001234567" inputmode="numeric"></div>
    <div class="mb-3"><label class="form-label">Customer name <span class="text-muted small">(optional)</span></label><input id="tsContact" class="form-control" maxlength="150"></div>
    <div id="tsParams"></div>
    <div class="tpl-bubble" id="tsBubble"></div>
    <div class="alert alert-danger py-2 mt-3 mb-0 d-none" id="tsError"></div>
    <div class="alert alert-success py-2 mt-3 mb-0 d-none" id="tsOk"></div>
  </div>
  <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Close</button><button class="btn btn-success" id="tsGo"><i class="fa-solid fa-paper-plane"></i> Send</button></div>
</div></div></div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const T = <?= json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  const $ = id => document.getElementById(id), esc = App.esc;
  const fill = (body, v) => body.replace(/\{\{(\d+)\}\}/g, (m, n) => v[n - 1] ? v[n - 1] : m);
  const bubble = (t, v) => (t.header ? `<div class="fw-bold">${esc(t.header)}</div>` : '') + `<div style="white-space:pre-wrap">${esc(fill(t.body, v))}</div>`
    + (t.footer ? `<div class="small text-muted mt-1">${esc(t.footer)}</div>` : '')
    + (t.buttons.length ? '<div class="mt-2 d-flex flex-column gap-1">' + t.buttons.map(b => `<div class="tpl-btn">${esc(b.text)}</div>`).join('') + '</div>' : '');
  const viewM = new bootstrap.Modal($('tplView')), sendM = new bootstrap.Modal($('tplSendModal'));

  document.addEventListener('click', e => {
    const v = e.target.closest('[data-tpl-view]'), s = e.target.closest('[data-tpl-send]');
    if (v) {
      const t = T[+v.dataset.tplView];
      $('tvTitle').textContent = t.name; $('tvMeta').textContent = `${t.language} · ${t.category || '—'} · ${t.status} · ${t.params} variable(s) · ${t.channel}`;
      $('tvBubble').innerHTML = bubble(t, []); $('tvWarn').textContent = t.supported ? '' : 'Not sendable from this inbox: ' + t.reason + '.';
      viewM.show();
    }
    if (s) {
      const t = T[+s.dataset.tplSend]; cur = t;
      $('tsName').textContent = t.name; $('tsLang').textContent = t.language; $('tsChannel').textContent = t.channel;
      $('tsParams').innerHTML = Array.from({ length: t.params }, (_, i) => `<div class="mb-2"><label class="form-label small">Variable {{${i + 1}}}</label><input class="form-control form-control-sm ts-param"></div>`).join('');
      $('tsPhone').value = ''; $('tsContact').value = ''; $('tsError').classList.add('d-none'); $('tsOk').classList.add('d-none'); $('tsGo').disabled = false;
      refresh(); sendM.show();
    }
  });
  let cur = null;
  const vals = () => [...document.querySelectorAll('.ts-param')].map(i => i.value);
  const refresh = () => { $('tsBubble').innerHTML = bubble(cur, vals()); };
  $('tsParams').addEventListener('input', refresh);

  $('tsGo').addEventListener('click', async () => {
    const err = $('tsError'), ok = $('tsOk'); err.classList.add('d-none'); ok.classList.add('d-none');
    $('tsGo').disabled = true;
    try {
      // 1) find or create the conversation for this customer on the template's number; 2) send through the same checked path as the inbox
      const c = await App.api('/api/start', { method: 'POST', json: { channel_id: cur.channel_id, phone: $('tsPhone').value, name: $('tsContact').value } });
      await App.api('/api/send-template', { method: 'POST', json: { conversation_id: c.id, template_id: cur.id, params: vals() } });
      ok.innerHTML = `Template sent. <a href="<?= url('/inbox') ?>?c=${+c.id}">Open the conversation</a>`;
      ok.classList.remove('d-none');
    } catch (e) { err.textContent = e.message; err.classList.remove('d-none'); $('tsGo').disabled = false; }
  });
});
</script>
<?php if (can('templates.manage')):
  $old = $_SESSION['_tpl_old'] ?? []; unset($_SESSION['_tpl_old']);
  $ov = fn($k, $d = '') => (string)($old[$k] ?? $d);
  $activeCh = array_values(array_filter($channels, fn($c) => $c['status'] === 'active' && !empty($c['waba_id'])));
?>
<!-- create template -->
<div class="modal fade" id="tplNew" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <form method="post" action="<?= url('/templates') ?>" id="tplNewForm" autocomplete="off"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title">Create message template</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-4">
    <div class="col-lg-7">
      <div class="alert alert-info py-2 small">The template is sent to WhatsApp (Meta) for review under the Business Account of the number you choose. It can be used only after Meta marks it <b>Approved</b> — usually minutes to a day. Press “Fetch from Meta” afterwards to update the status.</div>
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label">WhatsApp number <span class="text-danger">*</span></label>
          <select name="channel_id" class="form-select" required>
            <?php foreach ($activeCh as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $ov('channel_id') == $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-md-6"><label class="form-label">Template name <span class="text-danger">*</span></label>
          <input name="name" id="tnName" class="form-control" required maxlength="100" pattern="[a-z][a-z0-9_]*" placeholder="order_shipped" value="<?= e($ov('name')) ?>">
          <div class="form-text">Lowercase letters, numbers, underscores. Cannot be changed later.</div></div>
        <div class="col-md-6"><label class="form-label">Category <span class="text-danger">*</span></label>
          <select name="category" class="form-select" required>
            <?php foreach (Template::CREATE_CATEGORIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $ov('category', 'UTILITY') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-md-6"><label class="form-label">Language <span class="text-danger">*</span></label>
          <select name="language" class="form-select" required>
            <?php foreach (Template::CREATE_LANGUAGES as $k => $l): ?><option value="<?= e($k) ?>" <?= $ov('language', 'en_US') === $k ? 'selected' : '' ?>><?= e($l) ?> (<?= e($k) ?>)</option><?php endforeach; ?>
          </select></div>
        <div class="col-12"><label class="form-label">Header <span class="text-muted small">(optional, plain text, max 60)</span></label>
          <input name="header" id="tnHeader" class="form-control" maxlength="60" value="<?= e($ov('header')) ?>"></div>
        <div class="col-12"><label class="form-label">Message text <span class="text-danger">*</span> <span class="text-muted small">— use {{1}}, {{2}} for variables (e.g. customer name, order number)</span></label>
          <textarea name="body" id="tnBody" class="form-control" rows="5" required maxlength="1024"><?= e($ov('body')) ?></textarea>
          <div class="d-flex justify-content-between"><div class="form-text">Cannot start or end with a variable.</div><div class="form-text"><span id="tnCount">0</span>/1024</div></div></div>
        <div class="col-12 d-none" id="tnExWrap"><label class="form-label">Example values <span class="text-danger">*</span> <span class="text-muted small">— sample text Meta reviews, e.g. “Ali”, “A-1001”</span></label><div class="row g-2" id="tnEx"></div></div>
        <div class="col-12"><label class="form-label">Footer <span class="text-muted small">(optional, max 60)</span></label>
          <input name="footer" id="tnFooter" class="form-control" maxlength="60" value="<?= e($ov('footer')) ?>"></div>
        <div class="col-12"><label class="form-label">Buttons <span class="text-muted small">(optional)</span></label>
          <div id="tnBtns" class="d-flex flex-column gap-2"></div>
          <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="tnAddBtn"><i class="fa-solid fa-plus"></i> Add button</button></div>
      </div>
    </div>
    <div class="col-lg-5"><div class="small text-muted mb-1">Preview</div><div class="tpl-bubble" id="tnPrev"></div></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
    <button class="btn btn-success" id="tnSubmit"><i class="fa-solid fa-paper-plane"></i> Submit to WhatsApp for approval</button></div>
  </form>
</div></div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const $ = id => document.getElementById(id), esc = App.esc;
  const OLD = <?= json_encode(['examples' => array_values((array)($old['examples'] ?? [])), 'btn_type' => array_values((array)($old['btn_type'] ?? [])), 'btn_text' => array_values((array)($old['btn_text'] ?? [])), 'btn_value' => array_values((array)($old['btn_value'] ?? []))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  const modal = new bootstrap.Modal($('tplNew'));
  document.addEventListener('click', e => { if (e.target.closest('[data-tpl-new]')) modal.show(); });
  const nums = () => [...new Set(($('tnBody').value.match(/\{\{(\d+)\}\}/g) || []).map(s => +s.replace(/\D/g, '')))].sort((a, b) => a - b);
  const exVals = () => [...document.querySelectorAll('.tn-ex')].map(i => i.value);
  let exKey = '';
  const renderEx = () => {
    const n = nums(), key = n.join(','); if (key === exKey) return; const keep = exVals(); exKey = key;
    $('tnExWrap').classList.toggle('d-none', !n.length);
    $('tnEx').innerHTML = n.map((v, i) => `<div class="col-md-6"><div class="input-group input-group-sm"><span class="input-group-text">{{${v}}}</span><input name="examples[]" class="form-control tn-ex" maxlength="100" required value="${esc(keep[i] ?? OLD.examples[i] ?? '')}"></div></div>`).join('');
  };
  const btnRow = (t = 'QUICK_REPLY', tx = '', v = '') => {
    const d = document.createElement('div'); d.className = 'row g-2 align-items-center tn-btn';
    d.innerHTML = `<div class="col-md-3"><select name="btn_type[]" class="form-select form-select-sm"><option value="QUICK_REPLY">Quick reply</option><option value="URL">Website</option><option value="PHONE_NUMBER">Call</option></select></div>
      <div class="col-md-4"><input name="btn_text[]" class="form-control form-control-sm" maxlength="25" placeholder="Button text" required></div>
      <div class="col-md-4"><input name="btn_value[]" class="form-control form-control-sm" placeholder=""></div>
      <div class="col-md-1 text-end"><button type="button" class="btn btn-sm btn-outline-danger" aria-label="Remove button"><i class="fa-solid fa-xmark"></i></button></div>`;
    const [s, a, b] = d.querySelectorAll('select,input'); s.value = t; a.value = tx; b.value = v;
    const sync = () => { b.classList.toggle('d-none', s.value === 'QUICK_REPLY'); b.placeholder = s.value === 'URL' ? 'https://example.com/page' : '+923001234567'; b.required = s.value !== 'QUICK_REPLY'; if (s.value === 'QUICK_REPLY') b.value = ''; };
    s.onchange = () => { sync(); preview(); }; sync();
    d.querySelector('button').onclick = () => { d.remove(); preview(); };
    $('tnBtns').appendChild(d);
  };
  const preview = () => {
    renderEx(); const ex = exVals(), n = nums();
    $('tnCount').textContent = $('tnBody').value.length;
    const body = $('tnBody').value.replace(/\{\{(\d+)\}\}/g, (m, k) => ex[n.indexOf(+k)] || m);
    const btns = [...document.querySelectorAll('.tn-btn')].map(r => ({ t: r.querySelector('select').value, x: r.querySelectorAll('input')[0].value }));
    $('tnPrev').innerHTML = ($('tnHeader').value ? `<div class="fw-bold">${esc($('tnHeader').value)}</div>` : '') + `<div style="white-space:pre-wrap">${esc(body) || '<span class="text-muted">Your message…</span>'}</div>`
      + ($('tnFooter').value ? `<div class="small text-muted mt-1">${esc($('tnFooter').value)}</div>` : '')
      + (btns.length ? '<div class="mt-2 d-flex flex-column gap-1">' + btns.map(b => `<div class="tpl-btn">${b.t === 'URL' ? '↗ ' : b.t === 'PHONE_NUMBER' ? '☎ ' : ''}${esc(b.x || 'Button')}</div>`).join('') + '</div>' : '');
  };
  $('tnAddBtn').onclick = () => { if (document.querySelectorAll('.tn-btn').length < 10) { btnRow(); preview(); } };
  $('tplNewForm').addEventListener('input', preview);
  OLD.btn_type.forEach((t, i) => btnRow(t, OLD.btn_text[i] || '', OLD.btn_value[i] || ''));
  preview();
  $('tplNewForm').addEventListener('submit', () => { $('tnSubmit').disabled = true; });
  <?php if (input('new')): ?>modal.show();<?php endif; ?>
});
</script>
<?php endif; ?>
<?php view('layout/footer'); ?>
