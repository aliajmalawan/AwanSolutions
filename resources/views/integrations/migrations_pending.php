<?php view('layout/header', compact('title', 'active')); ?>
<div class="page-pad">
  <div class="page-head"><div><h1>Integrations <span class="text-muted fw-normal">/ EduPortal</span></h1></div></div>
  <div class="alert alert-warning">
    <div class="fw-semibold mb-1"><i class="fa-solid fa-database"></i> Database update required</div>
    The EduPortal integration needs migrations 013–016 (<code>external_leads</code>, sync runs, webhook events, lead automation). They have not been applied to this database yet.
    <div class="mt-2">Take a database backup, then run <code>php database/migrate.php</code> on this server. Nothing else in the inbox is affected until then.</div>
  </div>
</div>
<?php view('layout/footer'); ?>
