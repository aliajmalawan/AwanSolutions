<?php
/** @var array $s @var array $channels @var array $templates @var array $steps @var ?string $reason @var bool $ready @var array $counts @var array $history @var ?string $channelMode */
view('layout/header', compact('title', 'active'));
$reasons = ['migration_missing' => 'Database migration 016 has not been applied.', 'disabled' => 'Automation is switched off.', 'no_consent' => 'Opt-in confirmation is missing.',
    'no_start_time' => 'No start time recorded.', 'no_steps' => 'No follow-up steps configured.', 'channel_unavailable' => 'The chosen WhatsApp number is not active.'];
$byLang = [];
foreach ($templates as $t) $byLang[] = $t;
$rows = $steps; while (count($rows) < \App\Services\LeadAutomationService::MAX_STEPS) $rows[] = ['delay' => '', 'variants' => [], 'vars' => []];
$stBadge = ['scheduled' => 'info', 'sending' => 'warning', 'sent' => 'success', 'failed' => 'danger', 'cancelled' => 'secondary', 'skipped' => 'secondary'];
?>
<div class="page-pad">
  <div class="page-head">
    <div><h1>EduPortal <span class="text-muted fw-normal">/ AI automation</span></h1>
      <div class="sub">Greet and follow up new EduPortal leads with approved WhatsApp templates; the AI agent takes over as soon as the customer replies.</div></div>
    <a class="btn btn-outline-secondary" href="<?= url('/integrations/eduportal') ?>"><i class="fa-solid fa-arrow-left"></i> Integration</a>
  </div>

  <?php if (!$ready): ?><div class="alert alert-warning">Migration 016 (lead automation tables) has not been applied on this database.</div><?php endif; ?>
  <div class="alert alert-<?= $reason ? 'secondary' : 'success' ?> py-2 small">
    <?= $reason ? 'Not sending: ' . e($reasons[$reason] ?? $reason) : 'Active — new leads are scheduled; leads imported before ' . e(fmt_datetime($s['since'])) . ' are never messaged.' ?>
  </div>

  <div class="row g-3">
    <div class="col-lg-8">
      <form class="card" method="post" action="<?= url('/integrations/eduportal/automation') ?>" autocomplete="off"><?= csrf_field() ?>
        <div class="card-header fw-semibold">Settings</div>
        <div class="card-body">
          <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="aiOn" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : '' ?>>
            <label class="form-check-label fw-semibold" for="aiOn">Enable automation for new EduPortal leads</label></div>
          <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="aiConsent" name="consent" value="1" <?= $s['consent'] ? 'checked' : '' ?>>
            <label class="form-check-label small" for="aiConsent">I confirm the people who submit EduPortal lead forms agreed to be contacted on WhatsApp (the form shows opt-in wording), and that the templates below are Meta-approved.</label></div>

          <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="aiCh">WhatsApp number</label>
              <select id="aiCh" name="channel_id" class="form-select"><option value="">— choose —</option>
                <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === (int)$s['channel'] ? 'selected' : '' ?>><?= e($c['channel_name']) ?> (<?= e($c['display_phone_number'] ?? '') ?>)</option><?php endforeach; ?>
              </select>
              <div class="form-text">Templates below belong to this number. Save after changing it to reload the list. Changing it cancels scheduled follow-ups.</div>
              <?php if ($s['channel'] && $channelMode !== 'ai'): ?><div class="form-text text-warning">This number is in “<?= e($channelMode) ?>” mode, so the AI agent will not answer replies. Set it to AI in Automation.</div><?php endif; ?></div>
            <div class="col-md-3"><label class="form-label" for="aiAge">Max lead age (hours)</label>
              <input id="aiAge" name="max_age" type="number" min="1" max="168" class="form-control" value="<?= (int)$s['max_age'] ?>">
              <div class="form-text">Older leads are never messaged.</div></div>
            <div class="col-md-3"><label class="form-label" for="aiLang">Default language</label>
              <select id="aiLang" name="lang" class="form-select"><?php foreach (\App\Services\LeadAutomationService::LANGS as $k => $n): ?><option value="<?= e($k) ?>" <?= $s['lang'] === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></div>
            <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="aiFw" name="forward_n8n" value="1" <?= $s['forward'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="aiFw">Also send a <code>lead.created</code> event to n8n when a new lead's first message goes out</label>
              <div class="form-text">Off by default. Turn it on only after your n8n workflow handles the <code>lead.created</code> event (see docs/N8N.md); only for numbers set to AI mode, once per lead.</div></div></div>
            <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="aiBh" name="business_hours" value="1" <?= $s['business_hours'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="aiBh">Only send during business hours (otherwise wait until they open)</label></div></div>
          </div>

          <h2 class="h6 mt-4">Follow-up schedule</h2>
          <div class="small text-muted mb-2">Delay is hours after the lead was created (0 = right away). Up to 4 steps, strictly increasing. Pick a template per language; the default language is used when a lead has no language.</div>
          <?php if (!$templates): ?><div class="alert alert-info py-2 small">No approved templates for this number yet — choose a number, save, then pick templates.</div><?php endif; ?>
          <?php foreach ($rows as $i => $r): ?>
          <div class="border rounded p-2 mb-2">
            <div class="row g-2 align-items-end">
              <div class="col-md-2"><label class="form-label small mb-0">Step <?= $i + 1 ?> delay (h)</label><input type="number" step="0.5" min="0" max="720" class="form-control form-control-sm" name="steps[<?= $i ?>][delay]" value="<?= e((string)$r['delay']) ?>"></div>
              <?php foreach (\App\Services\LeadAutomationService::LANGS as $k => $n): ?>
              <div class="col-md-3"><label class="form-label small mb-0"><?= e($n) ?> template</label>
                <select class="form-select form-select-sm" name="steps[<?= $i ?>][variants][<?= e($k) ?>]"><option value="">—</option>
                  <?php foreach ($templates as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($r['variants'][$k] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?> · <?= e($t['language']) ?> (<?= (int)$t['param_count'] ?> var)</option><?php endforeach; ?>
                </select></div>
              <?php endforeach; ?>
              <div class="col-md-1 small"><?php foreach (\App\Services\LeadAutomationService::TOKENS as $tk => $tn): ?>
                <label class="d-block"><input type="checkbox" name="steps[<?= $i ?>][vars][]" value="<?= e($tk) ?>" <?= in_array($tk, $r['vars'], true) ? 'checked' : '' ?>> <?= e($tk) ?></label><?php endforeach; ?></div>
            </div>
            <div class="form-text">Ticked variables fill {{1}}, {{2}} in order; the count must match the template.</div>
          </div>
          <?php endforeach; ?>

          <h2 class="h6 mt-4">AI agent &amp; knowledge</h2>
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="aiAgent">Agent profile for EduPortal leads</label><input id="aiAgent" name="agent" class="form-control" maxlength="60" value="<?= e($s['agent']) ?>" placeholder="e.g. admissions-agent"></div>
            <div class="col-md-6"><label class="form-label" for="aiKey">Knowledge key</label><input id="aiKey" name="kkey" class="form-control" maxlength="60" value="<?= e($s['kkey']) ?>" placeholder="e.g. eduportal-products"></div>
            <div class="col-12"><label class="form-label" for="aiKt">Product knowledge (sent to the AI with each lead's messages)</label><textarea id="aiKt" name="ktext" rows="5" class="form-control" maxlength="4000"><?= e($s['ktext']) ?></textarea>
              <div class="form-text">Max 4000 characters. Do not paste secrets.</div></div>
            <div class="col-md-6"><label class="form-label" for="aiOpt">Opt-out keywords (comma separated)</label><textarea id="aiOpt" name="optout" rows="2" class="form-control"><?= e($s['optout']) ?></textarea></div>
            <div class="col-md-6"><label class="form-label" for="aiHo">Human-handover keywords</label><textarea id="aiHo" name="handover" rows="2" class="form-control"><?= e($s['handover']) ?></textarea></div>
          </div>
        </div>
        <div class="card-footer text-end"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button></div>
      </form>
    </div>

    <div class="col-lg-4">
      <div class="card"><div class="card-header fw-semibold">How it behaves</div><div class="card-body small">
        <ul class="ps-3 mb-0">
          <li>Only leads created after you enable it, and younger than the max age, are messaged.</li>
          <li>Each step is sent once (never duplicated), as an approved template.</li>
          <li>A reply, an opt-out keyword, a human reply or a handover cancels everything still scheduled.</li>
          <li>Opted-out customers are never messaged again.</li>
          <li>Steps more than <?= \App\Services\LeadAutomationService::MAX_LATE_HOURS ?>h overdue are skipped, not sent late.</li>
        </ul></div></div>
      <div class="card mt-3"><div class="card-header fw-semibold">Totals</div><div class="card-body small">
        <?php if (!$counts): ?><span class="text-muted">Nothing yet.</span><?php endif; ?>
        <?php foreach ($counts as $k => $n): ?><div class="d-flex justify-content-between"><span><?= e($k) ?></span><strong><?= (int)$n ?></strong></div><?php endforeach; ?></div></div>
    </div>

    <div class="col-12">
      <div class="card"><div class="card-header fw-semibold">Follow-up history</div>
        <div class="table-responsive"><table class="table table-sm mb-0 align-middle">
          <thead><tr><th>Lead</th><th>Step</th><th>Scheduled</th><th>Status</th><th>Template</th><th>Note</th></tr></thead>
          <tbody>
          <?php foreach ($history as $h): ?>
            <tr><td><a href="<?= url('/contacts/view?id=' . (int)$h['contact_id']) ?>"><?= e($h['contact_name'] ?: '#' . $h['external_id']) ?></a> <span class="text-muted small">#<?= e($h['external_id']) ?></span></td>
              <td><?= (int)$h['step'] ?> <span class="text-muted small"><?= e($h['kind']) ?></span></td>
              <td class="small"><?= e(fmt_datetime($h['scheduled_at'])) ?></td>
              <td><span class="badge text-bg-<?= $stBadge[$h['status']] ?? 'secondary' ?>"><?= e($h['status']) ?></span></td>
              <td class="small"><?= e((string)$h['template_name']) ?> <?= e((string)$h['language']) ?></td>
              <td class="small text-muted"><?= e((string)($h['reason'] ?: $h['error_message'])) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$history): ?><tr><td colspan="6" class="text-center text-muted py-3">No follow-ups yet.</td></tr><?php endif; ?>
          </tbody></table></div></div>
    </div>
  </div>
</div>
<?php view('layout/footer'); ?>
