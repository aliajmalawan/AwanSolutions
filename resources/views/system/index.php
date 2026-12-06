<?php
use App\Models\Setting;
/** @var array $s @var array $health @var array $channels @var bool $hasLogo */
view('layout/header', compact('title', 'active'));
$ic = ['ok' => ['fa-circle-check', 'text-success'], 'warn' => ['fa-triangle-exclamation', 'text-warning'], 'bad' => ['fa-circle-xmark', 'text-danger']];

// time zones grouped by region (Asia/Karachi first in its group)
$zones = [];
foreach (timezone_identifiers_list() as $z) { $zones[explode('/', $z)[0]][] = $z; }
$curTz = in_array($s['timezone'], timezone_identifiers_list(), true) ? $s['timezone'] : 'Asia/Karachi';
$dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$activeDays = array_map('intval', array_filter(explode(',', $s['hours_days'])));
$defaultId = 0; foreach ($channels as $c) if (!empty($c['is_default'])) $defaultId = (int)$c['id'];
// PHP's own upload ceiling can be lower than what is configured below
$phpMax = min(ini_bytes('upload_max_filesize'), ini_bytes('post_max_size'));
$wantMax = max(array_map(fn($k) => (int)$s['upload_limit_' . $k], array_keys(Setting::UPLOAD_MAX_MB))) * 1048576;
$mb = fn($b) => $b >= PHP_INT_MAX ? 'unlimited' : round($b / 1048576) . ' MB';
$sw = fn($name, $id, $label, $help, $on) => '<div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" name="' . $name . '" id="' . $id . '" value="1"' . ($on ? ' checked' : '') . '><label class="form-check-label fw-semibold" for="' . $id . '">' . $label . '</label><div class="text-muted small">' . $help . '</div></div>';
?>
<div class="page-pad">
  <div class="page-head"><div><h1>System Settings</h1><div class="sub">Company, regional, inbox, upload, business-hour and notification settings, plus installation health.</div></div></div>
  <div class="row g-3">
    <div class="col-xl-7">
      <form method="post" action="<?= url('/system') ?>" enctype="multipart/form-data" data-no-loader>
        <?= csrf_field() ?>

        <div class="card mb-3"><div class="card-header">Company</div><div class="card-body">
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label">Company name</label><input name="company_name" class="form-control" required maxlength="100" value="<?= e($s['company_name']) ?>"></div>
            <div class="col-md-6"><label class="form-label">Support email</label><input name="support_email" type="email" class="form-control" value="<?= e($s['support_email']) ?>"></div>
            <div class="col-12"><label class="form-label">Company logo</label>
              <div class="d-flex align-items-center gap-3 flex-wrap">
                <?php if ($hasLogo): ?><img src="<?= e(\App\Services\BrandingService::url()) ?>" alt="Current logo" style="height:48px;max-width:160px;object-fit:contain" class="border rounded p-1 bg-light"><?php endif; ?>
                <input type="file" name="company_logo" accept="image/png,image/jpeg,image/webp,image/gif" class="form-control" style="max-width:320px">
                <?php if ($hasLogo): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="remove_logo" value="1" id="rmLogo"><label class="form-check-label" for="rmLogo">Remove logo</label></div><?php endif; ?>
              </div>
              <div class="form-text">PNG, JPG, WebP or GIF, up to 2 MB. Shown in the sidebar and on the sign-in page. SVG is not accepted.</div></div>
          </div>
        </div></div>

        <div class="card mb-3"><div class="card-header">Regional</div><div class="card-body"><div class="row g-3">
          <div class="col-md-6"><label class="form-label">Time zone</label>
            <select name="timezone" class="form-select">
              <?php foreach ($zones as $region => $list): ?><optgroup label="<?= e($region) ?>">
                <?php foreach ($list as $z): ?><option value="<?= e($z) ?>" <?= $z === $curTz ? 'selected' : '' ?>><?= e($z) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?>
            </select>
            <div class="form-text">Default Asia/Karachi. Now: <b><?= e(date('H:i')) ?></b> (<?= e(date_default_timezone_get()) ?>). Used for dates, business hours and reports.</div></div>
          <div class="col-md-3"><label class="form-label">Date format</label>
            <select name="date_format" class="form-select"><?php foreach (Setting::DATE_FORMATS as $k => $ex): ?><option value="<?= e($k) ?>" <?= $s['date_format'] === $k ? 'selected' : '' ?>><?= e($ex) ?></option><?php endforeach; ?></select></div>
          <div class="col-md-3"><label class="form-label">Time format</label>
            <select name="time_format" class="form-select"><?php foreach (Setting::TIME_FORMATS as $k => $ex): ?><option value="<?= e($k) ?>" <?= $s['time_format'] === $k ? 'selected' : '' ?>><?= e($ex) ?></option><?php endforeach; ?></select></div>
        </div></div></div>

        <div class="card mb-3"><div class="card-header">Inbox</div><div class="card-body"><div class="row g-3">
          <div class="col-md-4"><label class="form-label">Message refresh interval (seconds)</label>
            <input name="refresh_interval" type="number" min="2" max="60" class="form-control" value="<?= (int)$s['refresh_interval'] ?>">
            <div class="form-text">How often the open chat checks for new messages (2–60). Lists and badges refresh a little slower. Lower = faster but more server load.</div></div>
          <div class="col-md-4"><label class="form-label">Default WhatsApp channel</label>
            <select name="default_channel_id" class="form-select">
              <?php if (!$channels): ?><option value="0">No active channel</option><?php endif; ?>
              <?php foreach ($channels as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $defaultId ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['display_phone'] ? ' (' . e($c['display_phone']) . ')' : '' ?></option><?php endforeach; ?>
            </select><div class="form-text">Pre-selected when starting a new chat.</div></div>
          <div class="col-md-4"><label class="form-label">Auto-close idle chats (days)</label>
            <input name="auto_close_days" type="number" min="0" max="365" class="form-control" value="<?= e($s['auto_close_days']) ?>">
            <div class="form-text">0 disables. Needs <code>cron/maintenance.php</code> hourly.</div></div>
          <div class="col-md-4"><label class="form-label">Keep API &amp; audit logs (days)</label>
            <input name="log_retention_days" type="number" min="7" max="3650" class="form-control" value="<?= e($s['log_retention_days']) ?>"></div>
        </div></div></div>

        <div class="card mb-3"><div class="card-header">Upload limits (MB)</div><div class="card-body">
          <div class="row g-3">
            <?php foreach (Setting::UPLOAD_MAX_MB as $kind => $cap): ?>
            <div class="col-6 col-md"><label class="form-label text-capitalize"><?= e($kind) ?></label>
              <input name="upload_limit_<?= e($kind) ?>" type="number" min="1" max="<?= (int)$cap ?>" class="form-control" value="<?= (int)$s['upload_limit_' . $kind] ?>">
              <div class="form-text">max <?= (int)$cap ?></div></div>
            <?php endforeach; ?>
          </div>
          <div class="form-text mt-2">Limits for files agents attach to chats. WhatsApp's own maximums are the ceiling.</div>
          <?php if ($wantMax > $phpMax): ?>
            <div class="alert alert-warning py-2 mt-2 mb-0 small"><i class="fa-solid fa-triangle-exclamation"></i> This server's PHP currently accepts uploads up to <b><?= e($mb($phpMax)) ?></b>
              (<code>upload_max_filesize</code> / <code>post_max_size</code>), so larger files will fail whatever is set here. Raise those in php.ini / cPanel “MultiPHP INI Editor”.</div>
          <?php endif; ?>
        </div></div>

        <div class="card mb-3" id="hours"><div class="card-header">Business hours</div><div class="card-body">
          <div class="row g-3 mb-3">
            <div class="col-6 col-md-3"><label class="form-label">Opens</label><input type="time" name="hours_start" class="form-control" value="<?= e($s['hours_start']) ?>"></div>
            <div class="col-6 col-md-3"><label class="form-label">Closes</label><input type="time" name="hours_end" class="form-control" value="<?= e($s['hours_end']) ?>"></div>
          </div>
          <label class="form-label">Working days</label>
          <div class="d-flex gap-2 flex-wrap">
            <?php foreach ($dayNames as $n => $label): ?>
              <input type="checkbox" class="btn-check" name="days[]" value="<?= $n ?>" id="day<?= $n ?>" <?= in_array($n, $activeDays, true) ? 'checked' : '' ?>>
              <label class="btn btn-outline-primary btn-sm" for="day<?= $n ?>"><?= $label ?></label>
            <?php endforeach; ?>
          </div>
          <div class="form-text mt-2">Uses the time zone above. Set Closes earlier than Opens for overnight shifts. Drives the away message on the <a href="<?= url('/automation') ?>">Automation</a> page.</div>
        </div></div>

        <div class="card mb-3"><div class="card-header">Notifications</div><div class="card-body">
          <?= $sw('notify_sound', 'nsound', 'Sound for new messages', 'A short beep when a new customer message arrives. Each person can mute it for themselves from the bell menu.', $s['notify_sound'] === '1') ?>
          <?= $sw('notify_desktop', 'ndesk', 'Desktop alerts', 'Lets people turn on browser pop-up alerts (from the bell menu) while the inbox tab is in the background.', $s['notify_desktop'] === '1') ?>
          <?= $sw('notify_title_count', 'ntitle', 'Unread count in the browser tab title', 'Shows “(3) Inbox…” so unread messages are visible from other tabs.', $s['notify_title_count'] === '1') ?>
        </div></div>

        <button class="btn btn-success mb-4"><i class="fa-solid fa-floppy-disk"></i> Save settings</button>
      </form>
    </div>

    <div class="col-xl-5"><div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">Health check
        <?php if ($health['failed']): ?>
        <form method="post" action="<?= url('/system/retry-failed') ?>" class="m-0"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-rotate"></i> Retry <?= (int)$health['failed'] ?> failed webhook(s)</button></form>
        <?php endif; ?></div>
      <ul class="list-group list-group-flush">
        <?php foreach ($health['checks'] as $c): [$i, $cls] = $ic[$c['state']]; ?>
          <li class="list-group-item d-flex align-items-start gap-3 py-2">
            <i class="fa-solid <?= $i ?> <?= $cls ?> mt-1"></i>
            <div class="flex-grow-1"><div class="fw-semibold small"><?= e($c['label']) ?></div><div class="small text-muted"><?= e($c['detail']) ?></div></div>
          </li>
        <?php endforeach; ?>
      </ul>
    </div></div>
  </div>
</div>
<?php view('layout/footer'); ?>
