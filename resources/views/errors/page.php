<?php
/** @var int $code @var string $heading @var string $text @var string|null $detail */
$loggedIn = !empty($_SESSION['user_id']);
if ($loggedIn) view('layout/header', ['title' => $heading, 'active' => '']);
else { ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($heading) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
<link href="<?= asset('css/app.css') ?>" rel="stylesheet"></head><body class="login-body"><div class="card login-card"><?php } ?>
<div class="<?= $loggedIn ? 'page-pad' : 'card-body p-4' ?>">
  <div class="empty-state" style="padding:3rem 1rem">
    <div class="ic" style="width:78px;height:78px;font-size:1.9rem"><i class="fa-solid <?= $code === 404 ? 'fa-compass' : ($code === 403 ? 'fa-lock' : 'fa-triangle-exclamation') ?>"></i></div>
    <div class="text-muted small mb-1">Error <?= (int)$code ?></div>
    <h3 style="font-size:1.4rem"><?= e($heading) ?></h3>
    <p class="mb-3"><?= e($text) ?></p>
    <?php if (!empty($detail)): ?><pre class="text-start small bg-light border rounded p-2 mx-auto" style="max-width:640px;white-space:pre-wrap"><?= e($detail) ?></pre><?php endif; ?>
    <a class="btn btn-success" href="<?= url($loggedIn ? '/' : '/login') ?>"><i class="fa-solid fa-house"></i> <?= $loggedIn ? 'Back to dashboard' : 'Go to sign in' ?></a>
  </div>
</div>
<?php if ($loggedIn) view('layout/footer'); else echo '</div></body></html>'; ?>
