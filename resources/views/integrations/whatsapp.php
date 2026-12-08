<?php
/** @var array $channels @var array $wabas @var array $modes @var string $webhookUrl @var bool $verifyTokenSet @var bool $isSuper @var array $appCfg (secret, verify, appId, appIdValue, graph) */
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
  <div class="int-section-title mt-4"><span>Webhook &amp; credentials</span></div>
  <div class="row g-3">
    <div class="col-12 col-xl-7">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-satellite-dish"></i></span><div><div class="ep-ch-t">Webhook &amp; app credentials</div><div class="ep-ch-s">Values to paste in Meta for Developers</div></div>
          <span class="badge text-bg-<?= $appOk ? 'success' : 'danger' ?>"><?= $appOk ? 'Ready' : 'Incomplete' ?></span></div>
        <div class="wa-creds">
          <?php
          $secretRow = function (string $icon, string $label, string $hint, bool $set, string $endpoint, string $what, string $missing) use ($isSuper) { ?>
          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid <?= $icon ?>"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b><?= e($label) ?></b><span class="int-pill pill-<?= $set ? 'ok' : 'bad' ?>"><span class="dot"></span><?= $set ? 'Set' : 'Missing' ?></span></div>
              <?php if (!$set): ?>
                <div class="wa-val wa-val-box text-danger"><i class="fa-solid fa-triangle-exclamation"></i> <span><?= $missing ?></span></div>
              <?php elseif ($isSuper): ?>
                <div class="wa-val wa-val-box js-secret" data-endpoint="<?= e($endpoint) ?>" data-what="<?= e($what) ?>"><code class="wa-token" data-mask="••••••••••••••••••••">••••••••••••••••••••</code>
                  <button type="button" class="wa-icon-btn js-tok-show" title="Show <?= e($what) ?>" aria-label="Show <?= e($what) ?>"><i class="fa-regular fa-eye"></i></button>
                  <button type="button" class="wa-icon-btn js-tok-copy" title="Copy <?= e($what) ?>" aria-label="Copy <?= e($what) ?>"><i class="fa-regular fa-copy"></i></button></div>
              <?php else: ?>
                <div class="wa-val wa-val-box"><i class="fa-solid fa-lock text-muted"></i> <span>Configured. Only a Super Admin can view or copy it.</span></div>
              <?php endif; ?>
              <div class="wa-cred-hint"><?= $hint ?></div>
            </div>
          </div>
          <?php }; ?>

          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid fa-link"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b>Callback URL</b><span class="int-pill pill-ok"><span class="dot"></span>Public</span></div>
              <div class="wa-val wa-val-box"><code class="wa-url"><?= e($webhookUrl) ?></code><?= $copyBtn($webhookUrl, 'Callback URL') ?></div>
              <div class="wa-cred-hint">Meta → WhatsApp → Configuration → <b>Callback URL</b>. One URL serves every number.</div>
            </div>
          </div>
          <?php
          $secretRow('fa-key', 'Verify token', 'Paste in Meta\'s <b>Verify token</b> field next to the Callback URL. Do not add it to the URL.', $verifyTokenSet, '/channels/verify-token', 'verify token', 'Not configured. Add <code>WEBHOOK_VERIFY_TOKEN</code> to <code>.env</code>.');
          $secretRow('fa-signature', 'App Secret', 'Meta → App settings → Basic → <b>App secret</b>. Used to check that every webhook really comes from Meta.', (bool)$appCfg['secret'], '/channels/app-secret', 'App Secret', 'Not configured. Webhooks are rejected until <code>META_APP_SECRET</code> is set in <code>.env</code>.');
          ?>
          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid fa-id-badge"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b>App ID</b><span class="int-pill pill-<?= $appCfg['appId'] ? 'ok' : 'warn' ?>"><span class="dot"></span><?= $appCfg['appId'] ? 'Set' : 'Optional' ?></span></div>
              <div class="wa-val wa-val-box"><?php if ($appCfg['appId']): ?><code><?= e($appCfg['appIdValue']) ?></code><?= $copyBtn($appCfg['appIdValue'], 'App ID') ?><?php else: ?><span class="text-muted">Not set. Add <code>META_APP_ID</code> so subscription checks match this app.</span><?php endif; ?></div>
            </div>
          </div>
          <div class="wa-cred">
            <span class="wa-cred-ic"><i class="fa-solid fa-code-branch"></i></span>
            <div class="wa-cred-body">
              <div class="wa-cred-top"><b>Graph API version</b></div>
              <div class="wa-val wa-val-box"><code><?= e($appCfg['graph']) ?></code></div>
            </div>
          </div>
        </div>
        <?php if ($isSuper): ?><div class="wa-cred-foot"><i class="fa-solid fa-shield-halved"></i><span> Secrets are fetched only when you press Show or Copy, hide again after 60 seconds, and every reveal is written to the Audit Log.</span></div><?php endif; ?>
      </div>
    </div>

    <div class="col-12 col-xl-5">
      <div class="card ep-card h-100">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-list-check"></i></span><div><div class="ep-ch-t">Connect in Meta</div><div class="ep-ch-s">One-time setup, about 3 minutes</div></div></div>
        <ol class="wa-steps">
          <li><b>Open your Meta app</b><span>Meta for Developers → your app → WhatsApp → <b>Configuration</b>.</span></li>
          <li><b>Add the webhook</b><span>Paste the <b>Callback URL</b> and the <b>Verify token</b>, then press <b>Verify and save</b>.</span></li>
          <li><b>Subscribe to messages</b><span>Under <b>Webhook fields</b>, turn on <code>messages</code>.</span></li>
          <li><b>Subscribe the accounts</b><span>Press <b>Subscribe all WABAs</b> at the top of this page, then <b>Test connection</b> on each number.</span></li>
        </ol>
        <div class="ep-foot d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-primary" target="_blank" rel="noopener" href="https://developers.facebook.com/apps/<?= $appCfg['appId'] ? e(rawurlencode($appCfg['appIdValue'])) . '/' : '' ?>"><i class="fa-solid fa-arrow-up-right-from-square"></i> Open Meta for Developers</a>
          <a class="btn btn-sm btn-outline-secondary" href="<?= url('/logs/api?endpoint=webhooks/whatsapp') ?>"><i class="fa-solid fa-list"></i> Webhook logs</a>
        </div>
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
    const code = box.querySelector('.wa-token'), show = box.querySelector('.js-tok-show'), cp = box.querySelector('.js-tok-copy');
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
  document.querySelectorAll('.js-secret').forEach(box => secret(box, async () => (await App.api(box.dataset.endpoint, { method: 'POST' })).token, box.dataset.what));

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
