<?php
/** @var array $contacts @var array $convs @var array $channels */
view('layout/header', compact('title', 'active'));
$qs = fn(array $o = []) => '?' . http_build_query(array_filter(array_merge(['q' => $q, 'channel_id' => $channelId, 'source' => $source, 'sort' => $sort === 'recent' ? '' : $sort], $o), fn($v) => $v !== '' && $v !== 0 && $v !== null));
?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>Contacts</h1><div class="sub"><?= (int)$total ?> contact(s)</div></div>
    <div class="d-flex gap-2 flex-wrap">
      <form class="d-flex gap-2 flex-wrap" method="get" data-no-loader>
        <input name="q" value="<?= e($q) ?>" class="form-control" style="width:230px" placeholder="Search name, number, email" aria-label="Search contacts">
        <select name="channel_id" class="form-select" style="width:180px" aria-label="Filter by number" onchange="this.form.submit()">
          <option value="0">All numbers</option>
          <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $channelId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
        <?php if ($sources): ?><select name="source" class="form-select" style="width:170px" aria-label="Filter by lead source" onchange="this.form.submit()">
          <option value="">All sources</option>
          <?php foreach ($sources as $k => $n): ?><option value="<?= e($k) ?>" <?= $source === $k ? 'selected' : '' ?>><?= e(\App\Services\LeadImportService::label($k)) ?> (<?= (int)$n ?>)</option><?php endforeach; ?>
          <option value="direct" <?= $source === 'direct' ? 'selected' : '' ?>>Direct (WhatsApp)</option>
        </select><?php endif; ?>
        <select name="sort" class="form-select" style="width:170px" aria-label="Sort" onchange="this.form.submit()">
          <option value="recent" <?= $sort === 'recent' ? 'selected' : '' ?>>Last interaction</option>
          <option value="new" <?= $sort === 'new' ? 'selected' : '' ?>>Newest first</option>
          <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>>Name A–Z</option>
        </select>
        <button class="btn btn-outline-secondary" aria-label="Search"><i class="fa-solid fa-magnifying-glass"></i></button>
      </form>
      <?php if (can('contacts.edit')): ?><button class="btn btn-success text-nowrap" data-bs-toggle="modal" data-bs-target="#addContact"><i class="fa-solid fa-user-plus"></i> Add contact</button><?php endif; ?>
      <?php if (can('conversations.reply')): ?><button class="btn btn-outline-success text-nowrap" data-bs-toggle="modal" data-bs-target="#newChat" <?= $channels ? '' : 'disabled' ?>><i class="fa-solid fa-comment-medical"></i> New chat</button><?php endif; ?>
    </div>
  </div>
  <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Customer</th><th>WhatsApp number</th><th class="hide-xs">WhatsApp ID</th><th class="hide-xs">First contact</th><th>Last interaction</th><th class="text-center">Chats</th><th>Channels</th></tr></thead>
    <tbody>
    <?php foreach ($contacts as $c): ?>
      <tr>
        <td><a class="fw-semibold text-decoration-none" href="<?= url('/contacts/view?id=' . (int)$c['id']) ?>"><?= e($c['name'] ?: '—') ?></a>
          <?php if ($c['lead_source']): ?><span class="badge text-bg-info ms-1" title="Lead imported from <?= e(\App\Services\LeadImportService::label($c['lead_source'])) ?>"><i class="fa-solid fa-cloud-arrow-down"></i> <?= e(\App\Services\LeadImportService::label($c['lead_source'])) ?></span><?php endif; ?>
          <?php if ($c['email']): ?><div class="small text-muted"><?= e($c['email']) ?></div><?php endif; ?></td>
        <td class="text-nowrap"><?= e($c['phone_number'] ?: '+' . $c['wa_id']) ?></td>
        <td class="hide-xs small text-muted"><?= e($c['wa_id']) ?></td>
        <td class="hide-xs small text-nowrap"><?= e(fmt_date(($c['created_at']))) ?></td>
        <td class="small text-nowrap"><?= $c['last_interaction'] ? e(fmt_datetime(($c['last_interaction']))) : '<span class="text-muted">—</span>' ?></td>
        <td class="text-center"><?= (int)$c['conv_count'] ?></td>
        <td><?php foreach ($convs[$c['id']] ?? [] as $cv): ?>
          <a class="chip me-1" style="background:<?= e($cv['color']) ?>" href="<?= url('/inbox?c=' . (int)$cv['id']) ?>" title="Open this conversation"><?= e($cv['name']) ?></a>
        <?php endforeach; ?></td>
      </tr>
    <?php endforeach; if (!$contacts): ?>
      <tr><td colspan="7"><?= empty_state('fa-address-book', 'No contacts found', $q !== '' || $channelId || $source !== '' ? 'Try a different search, number or source.' : 'Contacts are created automatically when customers message you, or with Add contact.') ?></td></tr>
    <?php endif; ?>
    </tbody></table></div></div>
  <?php if ($pages > 1): ?>
  <nav class="mt-3"><ul class="pagination pagination-sm mb-0 flex-wrap">
    <?php for ($p = 1; $p <= $pages; $p++): ?>
      <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="<?= e($qs(['page' => $p])) ?>"><?= $p ?></a></li>
    <?php endfor; ?></ul></nav>
  <?php endif; ?>
</div>

<div class="modal fade" id="addContact" tabindex="-1"><div class="modal-dialog"><form class="modal-content" method="post" action="<?= url('/contacts') ?>">
  <?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title">Add contact</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label">Customer name</label><input name="name" class="form-control" maxlength="150"></div>
    <div class="mb-3"><label class="form-label">WhatsApp number <span class="text-danger">*</span></label><input name="phone" class="form-control" required placeholder="923001234567" inputmode="numeric">
      <div class="form-text">International format, digits only. If this number is already a contact, that contact is opened instead of creating a duplicate.</div></div>
    <div class="mb-3"><label class="form-label">Email</label><input name="email" type="email" class="form-control"></div>
    <div class="mb-3"><label class="form-label">Notes</label><textarea name="notes" rows="2" class="form-control"></textarea></div>
    <div class="mb-1"><label class="form-label">Start a conversation on <span class="text-muted small">(optional)</span></label>
      <select name="channel_id" class="form-select"><option value="0">— just save the contact —</option>
        <?php foreach ($channels as $c): if ($c['status'] !== 'active') continue; ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?> <?= e($c['display_phone']) ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Save</button></div>
</form></div></div>

<div class="modal fade" id="newChat" tabindex="-1"><div class="modal-dialog"><form class="modal-content" method="post" action="<?= url('/contacts/message') ?>">
  <?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title">New chat</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label">Send from</label><select name="channel_id" class="form-select" required>
      <?php foreach ($channels as $c): if ($c['status'] !== 'active') continue; ?><option value="<?= (int)$c['id'] ?>" <?= $c['is_default'] ? 'selected' : '' ?>><?= e($c['name']) ?> <?= e($c['display_phone']) ?><?= $c['is_default'] ? ' (default)' : '' ?></option><?php endforeach; ?></select></div>
    <div class="mb-3"><label class="form-label">Phone (international, digits only)</label><input name="phone" class="form-control" required placeholder="923001234567"></div>
    <div class="mb-3"><label class="form-label">Name (optional)</label><input name="name" class="form-control"></div>
    <div class="form-text">New customers can only be contacted with an approved template; free text is allowed for 24h after they reply.</div>
  </div>
  <div class="modal-footer"><button class="btn btn-success">Open chat</button></div>
</form></div></div>
<?php view('layout/footer'); ?>
