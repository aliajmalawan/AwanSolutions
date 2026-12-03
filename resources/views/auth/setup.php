<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>First-time setup · Awan Solutions</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
<link href="<?= asset('css/app.css') ?>" rel="stylesheet">
</head>
<body class="login-body">
<div class="login-card card">
  <div class="card-body p-4">
    <div class="text-center mb-3">
      <div class="login-logo"><i class="fa-solid fa-cloud"></i></div>
      <h1 class="h4 mt-3 mb-1">Create the Super Admin</h1>
      <div class="text-muted small">One-time setup. This account has full control of the system.</div>
    </div>
    <?php foreach (flashes() as [$t, $m]): ?><div class="alert alert-<?= e($t) ?> py-2 small"><?= e($m) ?></div><?php endforeach; ?>
    <?php if (!$hasKey): ?>
      <div class="alert alert-warning small">No setup key exists yet. On the server run <code>php database/migrate.php</code>; it creates
        <code>storage/setup.key</code>. Paste its contents below.</div>
    <?php endif; ?>
    <form method="post" action="<?= url('/setup') ?>" autocomplete="off">
      <?= csrf_field() ?>
      <div class="mb-3"><label class="form-label">Setup key</label>
        <input name="setup_key" class="form-control" required autocomplete="off" spellcheck="false" placeholder="from storage/setup.key">
        <div class="form-text">Proves you have access to the server. It is deleted after use.</div></div>
      <div class="mb-3"><label class="form-label">Your name</label><input name="name" class="form-control" required maxlength="100"></div>
      <div class="mb-3"><label class="form-label">Email</label><input name="email" type="email" class="form-control" required autocomplete="username"></div>
      <div class="mb-3"><label class="form-label">Password</label><input name="password" type="password" class="form-control" required minlength="10" autocomplete="new-password">
        <div class="form-text">At least 10 characters, with letters and numbers.</div></div>
      <div class="mb-3"><label class="form-label">Confirm password</label><input name="password2" type="password" class="form-control" required minlength="10" autocomplete="new-password"></div>
      <button class="btn btn-success w-100">Create Super Admin</button>
    </form>
  </div>
</div>
</body>
</html>
