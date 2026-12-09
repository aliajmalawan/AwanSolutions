<?php
/** Agent add/edit modal + task drawer, shared by the AI Employees pages. @var bool $manage */
$icons = ['fa-robot' => 'Robot', 'fa-comments' => 'Chat', 'fa-pen-nib' => 'Writer', 'fa-calendar-days' => 'Planner', 'fa-hashtag' => 'Social', 'fa-image' => 'Designer',
    'fa-magnifying-glass-chart' => 'Research', 'fa-bullhorn' => 'Marketing', 'fa-user-plus' => 'Leads', 'fa-headset' => 'Support', 'fa-list-check' => 'Rules', 'fa-chart-line' => 'Analyst', 'fa-envelope' => 'Email'];
?>
<?php if ($manage): ?>
<div class="modal fade wa-modal" id="aiAgentModal" tabindex="-1" aria-labelledby="aiAgentTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
<form class="modal-content" method="post" action="<?= url('/ai-employees/save') ?>" id="aiAgentForm" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="id">
  <div class="modal-header">
    <span class="ai-ava" id="aiPrevAva" style="--c:#2563EB"><i class="fa-solid fa-robot"></i></span>
    <div class="min-w-0"><h5 class="modal-title" id="aiAgentTitle">Hire an AI employee</h5><div class="wa-modal-sub" id="aiAgentSub">Give it a name, a role and clear responsibilities</div></div>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
  </div>
  <div class="modal-body">
    <div class="ai-presets" id="aiPresets">
      <div class="small fw-semibold text-muted mb-2">Start from a role</div>
      <div class="d-flex flex-wrap gap-2">
        <?php foreach ([
          ['Content Planner', 'Social media content planner', 'fa-calendar-days', '#7C3AED', 'Marketing', "Plan the weekly content calendar\nWrite post ideas for each platform\nSend drafts for approval before publishing"],
          ['Social Media Manager', 'Publishes approved posts', 'fa-hashtag', '#DB2777', 'Marketing', "Publish approved posts on schedule\nReply to comments\nReport reach and engagement every week"],
          ['Copywriter', 'Captions, ads and messages', 'fa-pen-nib', '#0EA5E9', 'Marketing', "Write captions and ad copy\nAdapt the tone to Urdu and English audiences\nHand finished copy to the designer"],
          ['Designer', 'Post graphics and banners', 'fa-image', '#F97316', 'Marketing', "Create post graphics from approved copy\nKeep the brand colours and logo\nSend designs for approval"],
          ['Lead Qualifier', 'Scores and routes new leads', 'fa-user-plus', '#E7A410', 'Sales', "Score every new lead\nAsk qualifying questions\nHand hot leads to a human agent"],
          ['Research Analyst', 'Market and competitor research', 'fa-magnifying-glass-chart', '#0F766E', 'Marketing', "Research competitors weekly\nSummarise trends\nSuggest new campaign ideas"],
        ] as [$n, $r, $i, $c, $dept, $resp]): ?>
          <button type="button" class="ai-preset" data-name="<?= e($n) ?>" data-role="<?= e($r) ?>" data-icon="<?= $i ?>" data-color="<?= $c ?>" data-dept="<?= e($dept) ?>" data-resp="<?= e($resp) ?>"><i class="fa-solid <?= $i ?>" style="color:<?= $c ?>"></i> <?= e($n) ?></button>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="wa-form-sec"><span>1</span><div><b>Profile</b><small>How the employee appears on the dashboard</small></div></div>
    <div class="row g-3 mb-4">
      <div class="col-md-6"><label class="form-label" for="aiName">Name</label><input id="aiName" name="name" class="form-control" required maxlength="100" placeholder="e.g. Sara — Content Planner"></div>
      <div class="col-md-6"><label class="form-label" for="aiRole">Role</label><input id="aiRole" name="role" class="form-control" required maxlength="120" placeholder="e.g. Social media content planner"></div>
      <div class="col-md-5"><label class="form-label" for="aiDept">Department</label><input id="aiDept" name="department" class="form-control" maxlength="80" placeholder="e.g. Customer Support" list="aiDepts">
        <datalist id="aiDepts"><?php foreach (['Customer Support', 'Sales', 'Marketing', 'Engineering', 'Operations', 'Finance', 'HR'] as $dp): ?><option value="<?= $dp ?>"><?php endforeach; ?></datalist></div>
      <div class="col-md-7"><label class="form-label" for="aiDesc">Short description <span class="text-muted fw-normal">(optional)</span></label><input id="aiDesc" name="description" class="form-control" maxlength="500"></div>
      <div class="col-12"><label class="form-label" for="aiResp">Responsibilities <span class="text-muted fw-normal">(one per line)</span></label><textarea id="aiResp" name="responsibilities" class="form-control" rows="3" maxlength="3000"></textarea></div>
      <div class="col-6 col-md-4"><label class="form-label" for="aiIcon">Icon</label><select id="aiIcon" name="icon" class="form-select"><?php foreach ($icons as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-3"><label class="form-label" for="aiColor">Colour</label><input id="aiColor" name="color" type="color" class="form-control form-control-color w-100" value="#2563EB"></div>
      <div class="col-12 col-md-5"><label class="form-label" for="aiStatus">Status</label><select id="aiStatus" name="status" class="form-select"><option value="active">Active</option><option value="paused">Paused</option><option value="planned">Planned (not active yet)</option></select></div>
    </div>
    <div class="wa-form-sec"><span>2</span><div><b>Brain &amp; wiring</b><small>Where the employee runs</small></div></div>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="aiPlatform">Automation platform</label><select id="aiPlatform" name="platform" class="form-select"><?php foreach (\App\Services\AiAgentService::PLATFORMS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="form-label" for="aiModel">AI model</label><input id="aiModel" name="model" class="form-control" maxlength="80" placeholder="e.g. GPT-4o, Claude, Gemini" list="aiModels">
        <datalist id="aiModels"><option value="GPT-4o"><option value="GPT-4o mini"><option value="Claude Sonnet"><option value="Claude Haiku"><option value="Gemini 1.5 Pro"><option value="Llama 3"></datalist></div>
      <div class="col-md-6"><label class="form-label" for="aiWf">Workflow link <span class="text-muted fw-normal">(optional)</span></label><input id="aiWf" name="workflow_url" class="form-control" maxlength="300" placeholder="https://n8n.example.com/workflow/…"><div class="form-text">Adds an "Open workflow" button.</div></div>
      <div class="col-md-6"><label class="form-label" for="aiCb">Approval callback <span class="text-muted fw-normal">(optional)</span></label><input id="aiCb" name="callback_url" type="password" class="form-control" maxlength="300" placeholder="https://your-n8n/webhook/…" autocomplete="off" spellcheck="false">
        <div class="form-text" id="aiCbHelp">n8n webhook told about Approve / Reject. Must be on your n8n server. Stored encrypted and never shown again.</div>
        <div class="form-check mt-1 d-none" id="aiCbClearWrap"><input class="form-check-input" type="checkbox" name="callback_clear" value="1" id="aiCbClear"><label class="form-check-label small" for="aiCbClear">Remove the saved callback</label></div></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="aiSave"><i class="fa-solid fa-check"></i> <span>Add to the team</span></button></div>
</form></div></div>
<?php endif; ?>

<div class="offcanvas offcanvas-end ai-drawer" tabindex="-1" id="aiTaskDrawer" aria-labelledby="aiTaskTitle">
  <div class="offcanvas-header"><div class="min-w-0"><div class="ai-drawer-agent" id="aiTaskAgent"></div><h5 class="offcanvas-title" id="aiTaskTitle">Task</h5></div><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div>
  <div class="offcanvas-body" id="aiTaskBody"><div class="text-center text-muted py-5"><span class="spinner-border spinner-border-sm"></span></div></div>
</div>
<script>window.AI_CAN_MANAGE = <?= $manage ? 'true' : 'false' ?>;</script>
<script src="<?= asset('js/ai.js') ?>" defer></script>
