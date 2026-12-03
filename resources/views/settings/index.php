<?php view('layout/header', compact('title', 'active')); ?>
<div class="page-pad" style="max-width:860px">
  <div class="page-head"><div><h1>My profile</h1><div class="sub">Your account and password.</div></div></div>
  <?php if ($me['must_change_password']): ?>
    <div class="alert alert-warning"><i class="fa-solid fa-lock me-1"></i> Your password was set by an administrator. Choose a new one to continue using the system.</div>
  <?php endif; ?>
  <div class="row g-3">
    <div class="col-md-5"><div class="card h-100"><div class="card-header">Account</div>
      <ul class="list-group list-group-flush small">
        <li class="list-group-item d-flex justify-content-between"><span class="text-muted">Name</span><span><?= e(auth_user()['name']) ?></span></li>
        <li class="list-group-item d-flex justify-content-between"><span class="text-muted">Email</span><span><?= e($me['email']) ?></span></li>
        <li class="list-group-item d-flex justify-content-between"><span class="text-muted">Role</span><span class="badge text-bg-primary"><?= e(role_label($me['role'])) ?></span></li>
        <li class="list-group-item d-flex justify-content-between"><span class="text-muted">Last sign-in</span><span><?= e($me['last_login_at'] ?: '—') ?></span></li>
        <li class="list-group-item d-flex justify-content-between"><span class="text-muted">From IP</span><span><?= e($me['last_login_ip'] ?: '—') ?></span></li>
        <li class="list-group-item d-flex justify-content-between"><span class="text-muted">Password changed</span><span><?= e($me['password_changed_at'] ?: 'never') ?></span></li>
      </ul></div></div>
    <div class="col-md-7"><div class="card h-100"><div class="card-header">Change password</div><div class="card-body">
      <form method="post" action="<?= url('/settings/password') ?>"><?= csrf_field() ?>
        <div class="mb-3"><label class="form-label">Current password</label><input type="password" name="current_password" class="form-control" required autocomplete="current-password"></div>
        <div class="mb-3"><label class="form-label">New password</label><input type="password" name="new_password" class="form-control" minlength="10" required autocomplete="new-password">
          <div class="form-text">At least 10 characters, with letters and numbers, not containing your email name.</div></div>
        <div class="mb-3"><label class="form-label">Confirm new password</label><input type="password" name="new_password2" class="form-control" minlength="10" required autocomplete="new-password"></div>
        <button class="btn btn-success">Update password</button>
      </form></div></div></div>
  </div>
</div>
<?php view('layout/footer'); ?>
