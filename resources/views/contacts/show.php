<?php
/** @var array $c @var array $convs @var array $otherChannels */
view('layout/header', compact('title', 'active'));
$first = $c['created_at']; $last = null; $msgs = 0;
foreach ($convs as $cv) { $msgs += (int)$cv['msg_count']; if ($cv['last_message_at'] && (!$last || $cv['last_message_at'] > $last)) $last = $cv['last_message_at']; }
$labels = ['open' => 'Open', 'pending' => 'Pending', 'closed' => 'Resolved'];
?>
<div class="page-pad">
  <div class="page-head">
    <div><a href="<?= url('/contacts') ?>" class="small text-decoration-none"><i class="fa-solid fa-arrow-left"></i> Contacts</a>
      <h1 class="mb-0"><?= e($c['name'] ?: '+' . $c['wa_id']) ?></h1>
      <div class="sub">+<?= e($c['wa_id']) ?></div></div>
  </div>
  <div class="row g-3">
    <div class="col-lg-4">
      <div class="card"><div class="card-body">
        <h2 class="h6 mb-3">Contact details</h2>
        <?php if (can('contacts.edit')): ?>
        <form method="post" action="<?= url('/contacts/update') ?>">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
          <div class="mb-2"><label class="form-label small">Customer name</label><input name="name" class="form-control" value="<?= e($c['name']) ?>" maxlength="150"></div>
          <div class="mb-2"><label class="form-label small">WhatsApp ID</label><input class="form-control" value="<?= e($c['wa_id']) ?>" disabled>
            <div class="form-text">Identifies the customer on WhatsApp; it can't be changed.</div></div>
          <div class="mb-2"><label class="form-label small">Phone number (display)</label><input name="phone_number" class="form-control" value="<?= e($c['phone_number']) ?>" maxlength="32"></div>
          <div class="mb-2"><label class="form-label small">Email</label><input name="email" type="email" class="form-control" value="<?= e($c['email']) ?>"></div>
          <div class="mb-3"><label class="form-label small">Notes</label><textarea name="notes" rows="3" class="form-control"><?= e($c['notes']) ?></textarea></div>
          <button class="btn btn-success btn-sm">Save changes</button>
        </form>
        <?php else: ?>
        <dl class="mb-0 small">
          <dt>Name</dt><dd><?= e($c['name'] ?: '—') ?></dd><dt>WhatsApp ID</dt><dd><?= e($c['wa_id']) ?></dd>
          <dt>Phone</dt><dd><?= e($c['phone_number'] ?: '+' . $c['wa_id']) ?></dd><dt>Email</dt><dd><?= e($c['email'] ?: '—') ?></dd><dt>Notes</dt><dd><?= nl2br(e($c['notes'] ?: '—')) ?></dd>
        </dl>
        <?php endif; ?>
      </div></div>
      <div class="card mt-3"><div class="card-body small">
        <div class="d-flex justify-content-between"><span class="text-muted">First contact</span><span><?= e(fmt_datetime(($first))) ?></span></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Last interaction</span><span><?= $last ? e(fmt_datetime(($last))) : '—' ?></span></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Total conversations</span><span><?= count($convs) ?></span></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Messages</span><span><?= $msgs ?></span></div>
      </div></div>
      <?php foreach ($external ?? [] as $x): ?>
      <div class="card mt-3"><div class="card-body small">
        <div class="fw-semibold mb-1"><i class="fa-solid fa-link text-muted"></i> Imported lead</div>
        <div class="d-flex justify-content-between"><span class="text-muted">System</span><span><?= e($x['integration_name'] ?: ucfirst($x['source'])) ?> (<?= e($x['source']) ?>)</span></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Lead ID</span><span>#<?= e($x['external_id']) ?></span></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Lead status</span><span><?= e($x['lead_status'] ?: '—') ?><?= $x['archived'] ? ' (archived)' : '' ?></span></div>
        <div class="d-flex justify-content-between"><span class="text-muted">Last synced</span><span><?= $x['last_synced_at'] ? e(fmt_datetime($x['last_synced_at'])) : '—' ?></span></div>
      </div></div>
      <?php endforeach; ?>
      <?php if (!empty($followups) || !empty($optedOut)): $pending = count(array_filter($followups, fn($f) => in_array($f['status'], ['scheduled', 'sending'], true))); ?>
      <div class="card mt-3"><div class="card-body small">
        <div class="fw-semibold mb-1"><i class="fa-solid fa-robot text-muted"></i> Automated follow-ups</div>
        <?php if (!empty($optedOut)): ?><div class="text-danger mb-1">Customer opted out — no automated messages.</div><?php endif; ?>
        <?php foreach ($followups as $f): ?>
          <div class="d-flex justify-content-between"><span>Step <?= (int)$f['step'] ?> · <?= e(fmt_datetime($f['scheduled_at'])) ?></span><span><?= e($f['status']) ?><?= $f['reason'] ? ' (' . e($f['reason']) . ')' : '' ?></span></div>
        <?php endforeach; ?>
        <?php if (can('conversations.assign')): ?>
        <form method="post" action="<?= url('/integrations/eduportal/handover') ?>" class="mt-2" data-confirm="Cancel pending follow-ups, pause the AI and take this conversation?" data-confirm-title="Hand over" data-confirm-ok="Take over"><?= csrf_field() ?>
          <input type="hidden" name="contact_id" value="<?= (int)$c['id'] ?>">
          <button class="btn btn-sm btn-outline-primary w-100"><i class="fa-solid fa-hand"></i> Stop automation &amp; hand over</button></form>
        <?php endif; ?>
      </div></div>
      <?php endif; ?>
    </div>
    <div class="col-lg-8">
      <div class="card"><div class="card-body">
        <h2 class="h6 mb-3">Conversation history <span class="text-muted fw-normal">— one separate conversation per WhatsApp number</span></h2>
        <?php foreach ($convs as $cv): ?>
          <a href="<?= url('/inbox?c=' . (int)$cv['id']) ?>" class="d-block text-decoration-none text-body border rounded p-3 mb-2">
            <div class="d-flex justify-content-between flex-wrap gap-2">
              <div><span class="chip" style="background:<?= e($cv['color']) ?>"><?= e($cv['channel_name']) ?></span> <span class="small text-muted"><?= e($cv['display_phone']) ?></span></div>
              <div class="small"><span class="status-pill st-<?= e($cv['status']) ?>" style="float:none"><?= e($labels[$cv['status']] ?? $cv['status']) ?></span>
                <?php if ($cv['unread_count']): ?><span class="unread-badge ms-1"><?= (int)$cv['unread_count'] ?></span><?php endif; ?></div>
            </div>
            <div class="mt-2 text-truncate"><?= e($cv['last_message_preview'] ?: 'No messages yet') ?></div>
            <div class="small text-muted mt-1">
              <?= (int)$cv['msg_count'] ?> message(s) · started <?= e(fmt_date(($cv['created_at']))) ?>
              · last <?= $cv['last_message_at'] ? e(fmt_datetime(($cv['last_message_at']))) : '—' ?> ·
              <?= $cv['agent_name'] ? e($cv['agent_name']) : '<em>unassigned</em>' ?>
            </div>
          </a>
        <?php endforeach; if (!$convs): ?>
          <?= empty_state('fa-comments', 'No conversations yet', 'Start one on a number below.') ?>
        <?php endif; ?>
        <?php if (can('conversations.reply') && $otherChannels): ?>
          <hr><div class="small text-muted mb-2">Message this customer from another number (starts a separate conversation):</div>
          <?php foreach ($otherChannels as $ch): ?>
            <form method="post" action="<?= url('/contacts/message') ?>" class="d-inline"><?= csrf_field() ?>
              <input type="hidden" name="channel_id" value="<?= (int)$ch['id'] ?>"><input type="hidden" name="phone" value="<?= e($c['wa_id']) ?>">
              <button class="btn btn-sm btn-outline-secondary mb-1"><i class="fa-brands fa-whatsapp"></i> <?= e($ch['name']) ?></button></form>
          <?php endforeach; ?>
        <?php endif; ?>
      </div></div>
    </div>
  </div>
</div>
<?php view('layout/footer'); ?>
