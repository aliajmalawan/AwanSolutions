<?php
/** @var array $channels @var array $wabas @var array $modes @var string $webhookUrl @var bool $verifyTokenSet @var array $appCfg */
use App\Models\Channel;

view('layout/header', compact('title', 'active'));
$manage = can('channels.manage');
$apiBadge = ['connected' => ['ok', 'API connected'], 'error' => ['bad', 'API error'], 'unknown' => ['off', 'API not tested']];
$whBadge = ['subscribed' => ['ok', 'Webhook subscribed'], 'not_subscribed' => ['warn', 'Webhook not subscribed'], 'error' => ['bad', 'Webhook error'], 'unknown' => ['off', 'Webhook not checked']];
$active = array_values(array_filter($channels, fn($c) => $c['status'] === 'active'));
$apiOk = count(array_filter($active, fn($c) => $c['api_status'] === 'connected'));
$whOk = count(array_filter($active, fn($c) => $c['webhook_status'] === 'subscribed'));
$bad = count(array_filter($active, fn($c) => in_array($c['api_status'], ['error'], true) || in_array($c['webhook_status'], ['error', 'not_subscribed'], true)));
$pill = !$active ? 'off' : ($bad ? 'warn' : 'ok');
$pillLabel = !$active ? 'Not connected' : ($bad ? $bad . ' number(s) need attention' : 'Connected');
$appOk = $appCfg['secret'] && $appCfg['verify'];
?>
<div class="page-pad int-page ep-page">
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
    <div class="ep-kpi"><span class="ic <?= $apiOk === count($active) && $active ? 'green' : 'gold' ?>"><i class="fa-solid fa-plug-circle-check"></i></span><div><b><?= $apiOk ?>/<?= count($active) ?></b><span>API connected</span></div></div>
    <div class="ep-kpi"><span class="ic <?= $whOk === count($active) && $active ? 'green' : 'gold' ?>"><i class="fa-solid fa-satellite-dish"></i></span><div><b><?= $whOk ?>/<?= count($active) ?></b><span>Webhook subscribed</span></div></div>
    <div class="ep-kpi"><span class="ic navy"><i class="fa-solid fa-building"></i></span><div><b><?= count($wabas) ?></b><span>Business accounts</span></div></div>
  </div>

  <div class="row g-3 ep-grid">
    <div class="col-12 col-xl-8">
      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-mobile-screen"></i></span><div><div class="ep-ch-t">Connected numbers</div><div class="ep-ch-s">API and webhook health of each WhatsApp number</div></div>
          <span class="badge text-bg-secondary"><?= count($channels) ?></span></div>
        <div class="card-body">
          <?php if (!$channels): ?>
            <div class="int-empty"><i class="fa-solid fa-mobile-screen"></i><div><b>No number connected yet</b><span>Add your first WhatsApp Business number on the <a href="<?= url('/channels') ?>">Channels</a> page.</span></div></div>
          <?php else: ?>
          <div class="wa-grid">
            <?php foreach ($channels as $c):
                [$ac, $al] = $apiBadge[$c['api_status']] ?? $apiBadge['unknown'];
                [$wc, $wl] = $whBadge[$c['webhook_status']] ?? $whBadge['unknown'];
                $mode = $modes[$c['id']] ?? null; ?>
            <div class="wa-num<?= $c['status'] !== 'active' ? ' is-off' : '' ?>" data-id="<?= (int)$c['id'] ?>">
              <div class="wa-num-top">
                <span class="wa-dot" style="background:<?= e($c['color']) ?>"></span>
                <div class="min-w-0 flex-grow-1">
                  <div class="wa-name text-truncate"><?= e($c['name']) ?>
                    <?php if ($c['is_default']): ?><span class="badge text-bg-warning ms-1"><i class="fa-solid fa-star"></i> Default</span><?php endif; ?></div>
                  <div class="wa-phone"><?= e($c['display_phone'] ?: '—') ?><?php if ($c['verified_name']): ?> · <?= e($c['verified_name']) ?><?php endif; ?></div>
                </div>
                <?php if ($c['status'] !== 'active'): ?><span class="int-pill pill-off"><span class="dot"></span>Inactive</span><?php endif; ?>
              </div>
              <div class="wa-pills">
                <span class="int-pill pill-<?= $ac ?>"><span class="dot"></span><?= $al ?></span>
                <span class="int-pill pill-<?= $wc ?>"><span class="dot"></span><?= $wl ?></span>
                <?php if ($mode): ?><span class="int-pill pill-<?= $mode === 'ai' ? 'ok' : 'off' ?>"><i class="fa-solid fa-robot"></i><?= $mode === 'ai' ? 'AI (n8n)' : ($mode === 'rules' ? 'Rules' : 'Automation off') ?></span><?php endif; ?>
                <?php if ($c['quality_rating']): ?><span class="int-pill"><i class="fa-solid fa-gauge-high"></i>Quality <?= e($c['quality_rating']) ?></span><?php endif; ?>
              </div>
              <dl class="wa-ids">
                <dt>Phone ID</dt><dd><code><?= e($c['phone_number_id']) ?></code></dd>
                <dt>WABA</dt><dd><code><?= e($c['waba_id'] ?: '—') ?></code></dd>
                <dt>Token</dt><dd><code><?= e(Channel::maskToken($c['token_hint'])) ?></code></dd>
                <dt>Last message</dt><dd><?= $c['last_webhook_at'] ? e(fmt_datetime($c['last_webhook_at'])) : '<span class="text-muted">None yet</span>' ?></dd>
              </dl>
              <?php if ($c['api_error'] || $c['webhook_error']): ?><div class="wa-err"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($c['api_error'] ?: $c['webhook_error']) ?></div><?php endif; ?>
              <?php if ($manage): ?>
              <div class="wa-actions">
                <button type="button" class="btn btn-sm btn-outline-primary js-test"><i class="fa-solid fa-plug-circle-check"></i> Test connection</button>
                <?php if ($c['waba_id']): ?>
                <form method="post" action="<?= url('/channels/subscribe') ?>" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="back" value="/integrations/whatsapp">
                  <button class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-tower-broadcast"></i> Subscribe</button></form>
                <?php endif; ?>
              </div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($wabas): ?>
      <div class="card ep-card mt-3">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-building"></i></span><div><div class="ep-ch-t">WhatsApp Business Accounts</div><div class="ep-ch-s">The webhook subscription belongs to the account, not the number</div></div></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
          <thead><tr><th>WABA ID</th><th>Numbers</th><th>Webhook</th><th class="text-end"></th></tr></thead><tbody>
          <?php foreach ($wabas as $w): [$bc, $bl] = $whBadge[$w['webhook_status']] ?? $whBadge['unknown']; ?>
            <tr>
              <td><code><?= e($w['waba_id']) ?></code></td>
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
      <?php endif; ?>
    </div>

    <div class="col-12 col-xl-4">
     <div class="ep-side">
      <div class="card ep-card">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-satellite-dish"></i></span><div><div class="ep-ch-t">Webhook setup</div><div class="ep-ch-s">Set once in Meta → WhatsApp → Configuration</div></div></div>
        <div class="card-body">
          <label class="form-label small fw-semibold" for="waCb">Callback URL</label>
          <div class="input-group input-group-sm mb-3">
            <input class="form-control font-monospace" id="waCb" value="<?= e($webhookUrl) ?>" readonly onclick="this.select()">
            <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard&&navigator.clipboard.writeText(document.getElementById('waCb').value);App.toast('Callback URL copied','success',1800)"><i class="fa-regular fa-copy"></i> Copy</button>
          </div>
          <div class="small fw-semibold mb-1">Verify token</div>
          <div class="small text-muted mb-0"><?= $verifyTokenSet
              ? '<i class="fa-solid fa-circle-check text-success"></i> Configured. A Super Admin can reveal and copy it on the Channels page.'
              : '<i class="fa-solid fa-triangle-exclamation text-danger"></i> Not configured. Add <code>WEBHOOK_VERIFY_TOKEN</code> to the server <code>.env</code>, then enter the same value in Meta.' ?></div>
        </div>
      </div>

      <div class="card ep-card mt-3">
        <div class="card-header ep-ch"><span class="ep-ch-ic"><i class="fa-solid fa-sliders"></i></span><div><div class="ep-ch-t">Meta app settings</div><div class="ep-ch-s">Server settings in <code>.env</code></div></div>
          <span class="badge text-bg-<?= $appOk ? 'success' : 'danger' ?>"><?= $appOk ? 'Ready' : 'Incomplete' ?></span></div>
        <ul class="hc-list">
          <li class="hc-<?= $appCfg['secret'] ? 'ok' : 'bad' ?>"><i class="fa-solid fa-<?= $appCfg['secret'] ? 'circle-check' : 'circle-xmark' ?>"></i><div><b>App Secret</b><span><?= $appCfg['secret'] ? 'Configured. Webhook signatures are checked.' : 'Missing. Webhooks are rejected until WHATSAPP_APP_SECRET is set.' ?></span></div></li>
          <li class="hc-<?= $appCfg['verify'] ? 'ok' : 'bad' ?>"><i class="fa-solid fa-<?= $appCfg['verify'] ? 'circle-check' : 'circle-xmark' ?>"></i><div><b>Verify token</b><span><?= $appCfg['verify'] ? 'Configured' : 'Missing' ?></span></div></li>
          <li class="hc-<?= $appCfg['appId'] ? 'ok' : 'warn' ?>"><i class="fa-solid fa-<?= $appCfg['appId'] ? 'circle-check' : 'circle-info' ?>"></i><div><b>App ID</b><span><?= $appCfg['appId'] ? 'Configured. Subscription checks match this app.' : 'Optional. Without it, "subscribed" means any app is subscribed.' ?></span></div></li>
          <li class="hc-ok"><i class="fa-solid fa-code-branch"></i><div><b>Graph API version</b><span><?= e($appCfg['graph']) ?></span></div></li>
        </ul>
      </div>
     </div>
    </div>
  </div>
</div>
<script>
document.querySelectorAll('.js-test').forEach(btn => btn.addEventListener('click', async () => {
  if (!window.App) return;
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
</script>
<?php view('layout/footer'); ?>
