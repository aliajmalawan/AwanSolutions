<?php
/** @var array $channels @var array $wabas @var array $modes @var string $webhookUrl @var bool $verifyTokenSet @var bool $isSuper @var array $appCfg */
use App\Models\Channel;

view('layout/header', compact('title', 'active'));
$manage = can('channels.manage');
$apiBadge = ['connected' => ['ok', 'API connected'], 'error' => ['bad', 'API error'], 'unknown' => ['off', 'API not tested']];
$whBadge = ['subscribed' => ['ok', 'Webhook subscribed'], 'not_subscribed' => ['warn', 'Webhook not subscribed'], 'error' => ['bad', 'Webhook error'], 'unknown' => ['off', 'Webhook not checked']];
$active = array_values(array_filter($channels, fn($c) => $c['status'] === 'active'));
$apiOk = count(array_filter($active, fn($c) => $c['api_status'] === 'connected'));
$whOk = count(array_filter($active, fn($c) => $c['webhook_status'] === 'subscribed'));
$bad = count(array_filter($active, fn($c) => $c['api_status'] === 'error' || in_array($c['webhook_status'], ['error', 'not_subscribed'], true)));
$pill = !$active ? 'off' : ($bad ? 'warn' : 'ok');
$pillLabel = !$active ? 'Not connected' : ($bad ? $bad . ' number(s) need attention' : 'Connected');
$appOk = $appCfg['secret'] && $appCfg['verify'];
$copyBtn = fn(string $v, string $what) => '<button type="button" class="wa-icon-btn" data-copy="' . e($v) . '" data-what="' . e($what) . '" title="Copy ' . e($what) . '" aria-label="Copy ' . e($what) . '"><i class="fa-regular fa-copy"></i></button>';
?>
<div class="page-pad int-page ep-page wa-page">
  <nav class="int-crumb" aria-label="Breadcrumb"><a href="<?= url('/integrations') ?>"><i class="fa-solid fa-arrow-left"></i> Integrations</a><span>/</span><span aria-current="page">WhatsApp Cloud API</span></nav>

  <section class="ep-hero">
    <div class="ep-hero-main">
      <span class="int-logo tone-green lg"><i class="fa-brands fa-whatsapp"></i></span>
      <div class="min-w-0">
        <div class="d-flex align-items-center flex-wrap gap-2">
          <h1>WhatsApp Cloud API</h1>
          <span class="int-pill pill-<?= $pill ?> on-dark"><span class="dot"></span><?= e($pillLabel) ?></span>
        </div>
        <p>Meta's official API sends and receives messages for every business number connected to the inbox. One webhook URL serves all numbers.</p>
        <div class="ep-hero-meta">
          <span><i class="fa-solid fa-code-branch"></i>Graph API <?= e($appCfg['graph']) ?></span>
          <span><i class="fa-solid fa-signature"></i>App Secret <?= $appCfg['secret'] ? 'set' : 'missing' ?></span>
          <span><i class="fa-solid fa-key"></i>Verify token <?= $appCfg['verify'] ? 'set' : 'missing' ?></span>
        </div>
      </div>
    </div>
    <div class="ep-hero-actions">
      <?php if ($manage && $wabas): ?>
      <form method="post" action="<?= url('/channels/subscribe-all') ?>" class="m-0"><?= csrf_field() ?><input type="hidden" name="back" value="/integrations/whatsapp">
        <button class="btn btn-hero"><i class="fa-solid fa-tower-broadcast"></i> Subscribe all WABAs</button></form>
      <?php endif; ?>
      <a class="btn btn-hero" href="<?= url('/channels') ?>"><i class="fa-solid fa-mobile-screen"></i> Add or edit numbers</a>
    </div>
  </section>

  <div class="ep-kpis">
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-mobile-screen"></i></span><div><b><?= count($active) ?></b><span>Active numbers</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $active && $apiOk === count($active) ? 'green' : 'gold' ?>"><i class="fa-solid fa-plug-circle-check"></i></span><div><b><?= $apiOk ?>/<?= count($active) ?></b><span>API connected</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $active && $whOk === count($active) ? 'green' : 'gold' ?>"><i class="fa-solid fa-satellite-dish"></i></span><div><b><?= $whOk ?>/<?= count($active) ?></b><span>Webhook subscribed</span></div></div>
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-building"></i></span><div><b><?= count($wabas) ?></b><span>Business accounts</span></div></div>
  </div>

  <!-- numbers: one wide card per number -->
  <div class="int-section-title"><span>Connected numbers</span><small><?= count($channels) ?></small></div>
  <?php if (!$channels): ?>
    <div class="int-empty mb-4"><i class="fa-solid fa-mobile-screen"></i><div><b>No number connected yet</b><span>Add your first WhatsApp Business number on the <a href="<?= url('/channels') ?>">Channels</a> page.</span></div></div>
  <?php endif; ?>
  <div class="wa-list">
    <?php foreach ($channels as $c):
        [$ac, $al] = $apiBadge[$c['api_status']] ?? $apiBadge['unknown'];
        [$wc, $wl] = $whBadge[$c['webhook_status']] ?? $whBadge['unknown'];
        $mode = $modes[$c['id']] ?? null;
        $health = $c['status'] !== 'active' ? 'off' : (($c['api_status'] === 'error' || $c['webhook_status'] === 'error') ? 'bad' : (($c['api_status'] === 'connected' && $c['webhook_status'] === 'subscribed') ? 'ok' : 'warn')); ?>
    <article class="wa-card state-<?= $health ?>" data-id="<?= (int)$c['id'] ?>">
      <header class="wa-card-head">
        <span class="wa-avatar" style="--c:<?= e($c['color'] ?: '#25D366') ?>"><i class="fa-brands fa-whatsapp"></i></span>
        <div class="min-w-0 flex-grow-1">
          <div class="wa-title">
            <span class="text-truncate"><?= e($c['name']) ?></span>
            <?php if ($c['is_default']): ?><span class="badge text-bg-warning"><i class="fa-solid fa-star"></i> Default</span><?php endif; ?>
            <?php if ($c['status'] !== 'active'): ?><span class="badge text-bg-secondary">Inactive</span><?php endif; ?>
          </div>
          <div class="wa-phone"><i class="fa-solid fa-phone"></i> <?= e($c['display_phone'] ?: '—') ?><?php if ($c['verified_name']): ?><span class="wa-verified"><i class="fa-solid fa-circle-check"></i> <?= e($c['verified_name']) ?></span><?php endif; ?></div>
        </div>
        <?php if ($manage): ?>
        <div class="wa-head-actions">
          <button type="button" class="btn btn-sm btn-primary js-test"><i class="fa-solid fa-plug-circle-check"></i> Test connection</button>
          <?php if ($c['waba_id']): ?>
          <form method="post" action="<?= url('/channels/subscribe') ?>" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
            <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </header>

      <div class="wa-pills">
        <span class="int-pill pill-<?= $ac ?>"><span class="dot"></span><?= $al ?></span>
        <span class="int-pill pill-<?= $wc ?>"><span class="dot"></span><?= $wl ?></span>
        <?php if ($mode): ?><span class="int-pill pill-<?= $mode === 'ai' ? 'ok' : 'off' ?>"><i class="fa-solid fa-robot"></i><?= $mode === 'ai' ? 'AI (n8n)' : ($mode === 'rules' ? 'Rules' : 'Automation off') ?></span><?php endif; ?>
        <?php if ($c['quality_rating']): ?><span class="int-pill pill-<?= strtoupper((string)$c['quality_rating']) === 'GREEN' ? 'ok' : (strtoupper((string)$c['quality_rating']) === 'RED' ? 'bad' : 'warn') ?>"><i class="fa-solid fa-gauge-high"></i>Quality <?= e($c['quality_rating']) ?></span><?php endif; ?>
      </div>

      <div class="wa-fields">
        <div class="wa-field">
          <label>Phone Number ID</label>
          <div class="wa-val"><code><?= e($c['phone_number_id']) ?></code><?= $copyBtn((string)$c['phone_number_id'], 'Phone Number ID') ?></div>
        </div>
        <div class="wa-field">
          <label>WABA ID</label>
          <div class="wa-val"><?php if ($c['waba_id']): ?><code><?= e($c['waba_id']) ?></code><?= $copyBtn((string)$c['waba_id'], 'WABA ID') ?><?php else: ?><span class="text-muted">—</span><?php endif; ?></div>
        </div>
        <div class="wa-field wa-field-token">
          <label>Access token <i class="fa-solid fa-lock" title="Stored encrypted"></i></label>
          <div class="wa-val">
            <code class="wa-token" data-mask="<?= e(Channel::maskToken($c['token_hint'])) ?>"><?= e(Channel::maskToken($c['token_hint'])) ?></code>
            <?php if ($isSuper && $c['token_hint']): ?>
              <button type="button" class="wa-icon-btn js-tok-show" title="Show token" aria-label="Show access token"><i class="fa-regular fa-eye"></i></button>
              <button type="button" class="wa-icon-btn js-tok-copy" title="Copy token" aria-label="Copy access token"><i class="fa-regular fa-copy"></i></button>
            <?php endif; ?>
          </div>
        </div>
        <div class="wa-field">
          <label>Last message received</label>
          <div class="wa-val"><?= $c['last_webhook_at'] ? e(fmt_datetime($c['last_webhook_at'])) : '<span class="text-muted">None yet</span>' ?></div>
        </div>
      </div>
      <?php if ($c['api_error'] || $c['webhook_error']): ?><div class="wa-err"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($c['api_error'] ?: $c['webhook_error']) ?></div><?php endif; ?>
    </article>
    <?php endforeach; ?>
  </div>
  <?php if ($isSuper && $channels): ?>
    <p class="wa-note"><i class="fa-solid fa-shield-halved"></i> Tokens are fetched only when you press Show or Copy, hide again after 60 seconds, and every reveal is written to the Audit Log.</p>
  <?php endif; ?>

  <!-- setup -->
  <div class="int-section-title mt-4"><span>Setup</span></div>
  <div class="row g-3">
    <div class="col-12 col-lg-6">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-satellite-dish"></i></span><div><div class="ep-ch-t">Webhook setup</div><div class="ep-ch-s">Set once in Meta → WhatsApp → Configuration</div></div></div>
        <div class="card-body">
          <div class="wa-field mb-3">
            <label>Callback URL</label>
            <div class="wa-val wa-val-box"><code class="wa-url"><?= e($webhookUrl) ?></code><?= $copyBtn($webhookUrl, 'Callback URL') ?></div>
          </div>
          <div class="wa-field">
            <label>Verify token</label>
            <?php if (!$verifyTokenSet): ?>
              <div class="wa-val wa-val-box text-danger"><i class="fa-solid fa-triangle-exclamation"></i> Not configured. Add <code>WEBHOOK_VERIFY_TOKEN</code> to <code>.env</code>, then use the same value in Meta.</div>
            <?php elseif ($isSuper): ?>
              <div class="wa-val wa-val-box" id="waVt"><code class="wa-token" data-mask="••••••••••••••••">••••••••••••••••</code>
                <button type="button" class="wa-icon-btn" id="waVtShow" title="Show verify token" aria-label="Show verify token"><i class="fa-regular fa-eye"></i></button>
                <button type="button" class="wa-icon-btn" id="waVtCopy" title="Copy verify token" aria-label="Copy verify token"><i class="fa-regular fa-copy"></i></button></div>
              <div class="form-text">Paste it in Meta's "Verify token" field. Do not add it to the URL.</div>
            <?php else: ?>
              <div class="wa-val wa-val-box"><i class="fa-solid fa-circle-check text-success"></i> Configured. Only a Super Admin can view or copy it.</div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <div class="col-12 col-lg-6">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-sliders"></i></span><div><div class="ep-ch-t">Meta app settings</div><div class="ep-ch-s">Server settings in <code>.env</code></div></div>
          <span class="badge text-bg-<?= $appOk ? 'success' : 'danger' ?>"><?= $appOk ? 'Ready' : 'Incomplete' ?></span></div>
        <ul class="hc-list wa-hc">
          <li class="hc-<?= $appCfg['secret'] ? 'ok' : 'bad' ?>"><i class="fa-solid fa-<?= $appCfg['secret'] ? 'circle-check' : 'circle-xmark' ?>"></i><div><b>App Secret</b><span><?= $appCfg['secret'] ? 'Configured. Webhook signatures are checked.' : 'Missing. Webhooks are rejected until WHATSAPP_APP_SECRET is set.' ?></span></div></li>
          <li class="hc-<?= $appCfg['verify'] ? 'ok' : 'bad' ?>"><i class="fa-solid fa-<?= $appCfg['verify'] ? 'circle-check' : 'circle-xmark' ?>"></i><div><b>Verify token</b><span><?= $appCfg['verify'] ? 'Configured' : 'Missing' ?></span></div></li>
          <li class="hc-<?= $appCfg['appId'] ? 'ok' : 'warn' ?>"><i class="fa-solid fa-<?= $appCfg['appId'] ? 'circle-check' : 'circle-info' ?>"></i><div><b>App ID</b><span><?= $appCfg['appId'] ? 'Configured. Subscription checks match this app.' : 'Optional. Without it, "subscribed" means any app is subscribed.' ?></span></div></li>
          <li class="hc-ok"><i class="fa-solid fa-code-branch"></i><div><b>Graph API version</b><span><?= e($appCfg['graph']) ?></span></div></li>
        </ul>
      </div>
    </div>

    <?php if ($wabas): ?>
    <div class="col-12">
      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-building"></i></span><div><div class="ep-ch-t">WhatsApp Business Accounts</div><div class="ep-ch-s">The webhook subscription belongs to the account, not the number</div></div></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
          <thead><tr><th>WABA ID</th><th>Numbers</th><th>Webhook</th><th class="text-end"></th></tr></thead><tbody>
          <?php foreach ($wabas as $w): [$bc, $bl] = $whBadge[$w['webhook_status']] ?? $whBadge['unknown']; ?>
            <tr>
              <td class="text-nowrap"><code><?= e($w['waba_id']) ?></code> <?= $copyBtn((string)$w['waba_id'], 'WABA ID') ?></td>
              <td class="small"><?= e(implode(', ', $w['channels'])) ?></td>
              <td><span class="int-pill pill-<?= $bc ?>"><span class="dot"></span><?= str_replace('Webhook ', '', $bl) ?></span>
                <?php if ($w['webhook_error']): ?><div class="small text-danger mt-1"><?= e($w['webhook_error']) ?></div><?php endif; ?></td>
              <td class="text-end"><?php if ($manage): ?>
                <form method="post" action="<?= url('/channels/subscribe') ?>" class="d-inline m-0"><?= csrf_field() ?><input type="hidden" name="waba_id" value="<?= e($w['waba_id']) ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
                  <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  if (!window.App) return;
  const ok = (b) => { const h = b.innerHTML; b.innerHTML = '<i class="fa-solid fa-check"></i>'; b.classList.add('done'); setTimeout(() => { b.innerHTML = h; b.classList.remove('done'); }, 1400); };
  const copy = async (b, text, what) => { try { await navigator.clipboard.writeText(text); ok(b); App.toast(what + ' copied', 'success', 1600); } catch (_) { App.toast('Copy failed', 'danger'); } };

  // plain values
  document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', () => copy(b, b.dataset.copy, b.dataset.what)));

  // secrets: fetched on demand, shown for 60 s, never kept in a variable after that
  function secret(box, fetchIt, what) {
    const code = box.querySelector('.wa-token'), show = box.querySelector('.js-tok-show, #waVtShow'), cp = box.querySelector('.js-tok-copy, #waVtCopy');
    if (!code || !show) return;
    let timer = null;
    const hide = () => { code.textContent = code.dataset.mask; code.classList.remove('is-shown'); show.innerHTML = '<i class="fa-regular fa-eye"></i>'; show.title = 'Show ' + what; clearTimeout(timer); };
    show.addEventListener('click', async () => {
      if (code.classList.contains('is-shown')) { hide(); return; }
      show.disabled = true;
      try { code.textContent = await fetchIt(); code.classList.add('is-shown'); show.innerHTML = '<i class="fa-regular fa-eye-slash"></i>'; show.title = 'Hide ' + what; timer = setTimeout(hide, 60000); }
      catch (e) { App.toast(e.message, 'danger'); } finally { show.disabled = false; }
    });
    cp && cp.addEventListener('click', async () => {
      try { await copy(cp, code.classList.contains('is-shown') ? code.textContent : await fetchIt(), what); } catch (e) { App.toast(e.message, 'danger'); }
    });
    window.addEventListener('pagehide', hide);
  }
  document.querySelectorAll('.wa-card').forEach(card => {
    const box = card.querySelector('.wa-field-token .wa-val');
    if (box) secret(box, async () => (await App.api('/channels/access-token', { method: 'POST', json: { id: card.dataset.id } })).token, 'access token');
  });
  const vt = document.getElementById('waVt');
  if (vt) secret(vt, async () => (await App.api('/channels/verify-token', { method: 'POST' })).token, 'verify token');

  // test connection
  document.querySelectorAll('.js-test').forEach(btn => btn.addEventListener('click', async () => {
    const id = btn.closest('[data-id]').dataset.id;
    btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Testing';
    try {
      const r = await App.api('/channels/test', { method: 'POST', json: { id } });
      App.toast(r.api, 'success', 8000);
      if (r.webhook) App.toast(r.webhook, /NOT|Could not|No WABA/.test(r.webhook) ? 'warning' : 'success', 8000);
      if (r.warning) App.toast(r.warning, 'warning', 8000);
    } catch (e) { App.toast('Connection failed: ' + e.message, 'danger', 9000); }
    setTimeout(() => location.reload(), 1200);
  }));
});
</script>
<?php view('layout/footer'); ?>
