<?php view('layout/header', compact('title', 'active')); ?>
<div class="page-pad int-page ep-page">
  <section class="ep-hero ai-hero">
    <div class="ep-hero-main">
      <span class="int-logo tone-gold lg"><i class="fa-solid fa-user-astronaut"></i></span>
      <div class="min-w-0">
        <h1>AI Employees</h1>
        <p>See your whole AI team in one place: who is working, on what, how it is going, and what needs your approval.</p>
      </div>
    </div>
  </section>
  <div class="card ep-card">
    <div class="card-body p-4 d-flex flex-column flex-md-row gap-4 align-items-md-center">
      <span class="ep-ch-ic" style="width:56px;height:56px;font-size:1.4rem"><i class="fa-solid fa-database"></i></span>
      <div class="flex-grow-1">
        <h2 class="h5 mb-1" style="color:var(--navy)">One-time setup</h2>
        <p class="text-muted mb-0">AI Employees needs three new database tables (migration 017). They are added next to your data; nothing existing is changed.
          Your WhatsApp AI agent, the rules assistant and the lead follow-up agent join the team automatically.</p>
      </div>
      <?php if (can('automation.manage') || can('system.manage')): ?>
      <form method="post" action="<?= url('/ai-employees/install') ?>" class="m-0"><?= csrf_field() ?>
        <button class="btn btn-primary btn-lg"><i class="fa-solid fa-wand-magic-sparkles"></i> Set up AI Employees</button></form>
      <?php else: ?>
      <div class="text-muted small">Ask an administrator to set it up.</div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php view('layout/footer'); ?>
