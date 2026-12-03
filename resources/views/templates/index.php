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
      <div class="sub">Created and approved in Meta Business Manager. Fetch them here to message customers after the 24-hour window. Only <b>Approved</b> templates can be sent.</div></div>
    <?php if (can('templates.manage')): ?>
    <form class="d-flex gap-2 flex-wrap" method="post" action="<?= url('/templates/sync') ?>"><?= csrf_field() ?>
      <select name="channel_id" class="form-select" style="width:200px" required aria-label="Number to sync">
        <?php if (count($channels) > 1): ?><option value="all">All active numbers</option><?php endif; ?>
        <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-success text-nowrap" <?= $channels ? '' : 'disabled' ?>><i class="fa-solid fa-rotate"></i> Fetch from Meta</button>
    </form>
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
(() => {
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
})();
</script>
<?php view('layout/footer'); ?>
