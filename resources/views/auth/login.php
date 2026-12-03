<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in · Awan Solutions</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
<link href="<?= asset('css/app.css') ?>" rel="stylesheet">
</head>
<body class="login-body">
<div class="login-card card shadow-sm">
  <div class="card-body p-4">
    <div class="text-center mb-4">
      <?php $lg = \App\Services\BrandingService::url(); ?>
      <div class="login-logo"><?php if ($lg): ?><img src="<?= e($lg) ?>" alt="" style="max-width:100%;max-height:100%;object-fit:contain"><?php else: ?><i class="fa-brands fa-whatsapp"></i><?php endif; ?></div>
      <h1 class="h4 mt-2 mb-0"><?= e(\App\Models\Setting::get('company_name', 'Awan Solutions')) ?></h1>
      <div class="text-muted small">Unified WhatsApp Inbox</div>
    </div>
    <?php foreach (flashes() as [$t, $m]): ?><div class="alert alert-<?= e($t) ?> py-2"><?= e($m) ?></div><?php endforeach; ?>
    <form method="post" action="<?= url('/login') ?>">
      <?= csrf_field() ?>
      <div class="mb-3"><label class="form-label">Email</label>
        <input type="email" name="email" class="form-control" required autofocus autocomplete="username"></div>
      <div class="mb-3"><label class="form-label">Password</label>
        <input type="password" name="password" class="form-control" required autocomplete="current-password"></div>
      <button class="btn btn-success w-100">Sign in</button>
    </form>
  </div>
</div>
</body>
</html>
