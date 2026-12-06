<?php view('layout/header', compact('title', 'active')); ?>
<div class="page-pad">
  <h1 class="h4 mb-3">Dashboard</h1>
  <?php if (!empty($n8n) && !empty($n8n['in_use'])): $cls = ['ok' => 'success', 'warn' => 'warning', 'bad' => 'danger'][$n8n['state']] ?? 'secondary'; ?>
  <div class="alert alert-<?= $cls ?> d-flex flex-wrap align-items-start gap-2 py-2" role="status">
    <i class="fa-solid <?= $n8n['state'] === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?> mt-1"></i>
    <div class="flex-grow-1">
      <strong>n8n AI: <?= e($n8n['headline']) ?></strong>
      <?php foreach ($n8n['issues'] as $i): ?><div class="small">• <?= e($i) ?></div><?php endforeach; ?>
    </div>
    <a class="btn btn-sm btn-outline-secondary" href="<?= url('/system') ?>">Details</a>
    <?php if ((auth_user()['role'] ?? '') === 'super_admin'): $secretSet = \App\Services\N8nService::secret() !== ''; ?>
    <div class="w-100 mt-1" id="n8nSecretRow" data-url="<?= url('/dashboard/n8n-secret') ?>">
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
  </div>
  <?php endif; ?>
  <div class="row g-3 mb-4">
    <?php foreach ([
        ['Open conversations', $stats['open'], 'fa-comments', '/inbox?filter=open'],
        ['Unassigned', $stats['unassigned'], 'fa-user-minus', '/inbox?filter=unassigned'],
        ['Unread messages', $stats['unread'], 'fa-envelope', '/inbox?filter=unread'],
        ['Received today', $stats['in_today'], 'fa-inbox', null],
        ['Sent today', $stats['out_today'], 'fa-arrow-up-from-bracket', null],
        ['Failed (24h)', $stats['failed'], 'fa-triangle-exclamation', null],
    ] as [$label, $val, $icon, $href]): ?>
      <div class="col-6 col-lg-4 col-xl-2"><div class="card stat-card h-100"><div class="card-body">
        <div class="text-muted small"><i class="fa-solid <?= $icon ?>"></i> <?= e($label) ?></div>
        <div class="display-6"><?= $href ? '<a class="text-decoration-none text-reset" href="' . url($href) . '">' . (int)$val . '</a>' : (int)$val ?></div>
      </div></div></div>
    <?php endforeach; ?>
  </div>
  <div class="row g-3">
    <div class="col-lg-7"><div class="card"><div class="card-header">By number</div>
      <div class="table-responsive"><table class="table mb-0 align-middle"><thead><tr><th>Number</th><th class="text-end">Open</th><th class="text-end">Unread</th></tr></thead><tbody>
      <?php foreach ($perChannel as $c): ?>
        <tr><td><span class="dot" style="background:<?= e($c['color']) ?>"></span> <?= e($c['name']) ?> <span class="text-muted small"><?= e($c['display_phone']) ?></span></td>
            <td class="text-end"><?= (int)$c['open_count'] ?></td><td class="text-end"><?= (int)$c['unread'] ?></td></tr>
      <?php endforeach; if (!$perChannel): ?><tr><td colspan="3"><?= empty_state('fa-mobile-screen', 'No numbers available', 'Connect a WhatsApp number or ask an admin to grant you access.') ?></td></tr><?php endif; ?>
      </tbody></table></div></div></div>
    <?php if ($perAgent): ?>
    <div class="col-lg-5"><div class="card"><div class="card-header">Open chats per agent</div>
      <div class="table-responsive"><table class="table mb-0"><tbody>
      <?php foreach ($perAgent as $a): ?><tr><td><?= e($a['name']) ?></td><td class="text-end"><?= (int)$a['open_count'] ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div></div>
    <?php endif; ?>
  </div>
</div>
<?php view('layout/footer'); ?>
