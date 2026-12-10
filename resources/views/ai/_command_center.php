<?php /** @var bool $manage */ ?>
<section class="ai-command-center" id="aiCommandCenter" aria-labelledby="aiCommandCenterTitle">
  <header class="ai-command-head">
    <div>
      <h2 id="aiCommandCenterTitle"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i> AI Employee Command Center</h2>
      <p>Give instructions to your AI team using text or voice.</p>
    </div>
    <span class="ai-command-ready-status"><span class="ai-live-dot" aria-hidden="true"></span> Ready to receive tasks</span>
  </header>
  <div class="ai-command-work">
    <?php if ($manage): ?>
    <form class="ai-command-composer" id="aiCommandForm" novalidate>
      <div class="ai-command-composer-head">
        <div><span><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> New task</span><p>Write it or record a voice instruction. The future AI Task Orchestrator will route it to the right employee.</p></div>
        <span class="ai-command-ready"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Orchestrator-ready queue</span>
      </div>
      <label for="aiCommandInstruction" class="visually-hidden">Task instruction</label>
      <div class="ai-command-input-wrap">
        <textarea id="aiCommandInstruction" name="instruction" class="form-control" rows="4" maxlength="3000" placeholder="Describe what you want your AI team to do..." data-command-instruction></textarea>
        <button type="button" class="ai-command-clear" data-command-clear aria-label="Clear instruction" title="Clear instruction"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        <button type="button" class="ai-command-mic" data-command-mic aria-label="Record a voice instruction" title="Record a voice instruction"><i class="fa-solid fa-microphone" aria-hidden="true"></i></button>
      </div>
      <div class="ai-command-recording" data-command-recording hidden>
        <span class="ai-command-recording-dot" aria-hidden="true"></span>
        <span><b data-command-recording-label>Recording</b> <time data-command-time>00:00</time></span>
        <button type="button" class="btn btn-sm btn-light" data-command-stop><i class="fa-solid fa-stop" aria-hidden="true"></i> Stop</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-command-cancel><i class="fa-solid fa-xmark" aria-hidden="true"></i> Cancel</button>
      </div>
      <div class="ai-command-preview" data-command-preview hidden>
        <audio controls preload="metadata" data-command-audio aria-label="Recorded voice instruction preview"></audio>
        <span><i class="fa-solid fa-file-waveform" aria-hidden="true"></i> Voice instruction ready</span>
        <button type="button" class="btn btn-sm btn-outline-primary" data-command-rerecord><i class="fa-solid fa-microphone" aria-hidden="true"></i> Re-record</button>
        <button type="button" class="btn btn-sm btn-outline-danger" data-command-delete><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete</button>
      </div>
      <div class="ai-command-footer">
        <div class="ai-command-hint"><span data-command-count>0 / 3000</span><span data-command-status role="status" aria-live="polite">Text or voice can be submitted.</span></div>
        <button type="submit" class="btn btn-primary" id="aiCommandSend" data-command-send><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send Task</button>
      </div>
    </form>
    <?php else: ?>
    <div class="ai-command-readonly"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><b>Command submission is restricted</b><p>Ask an automation manager to submit instructions to the AI Task Orchestrator.</p></div></div>
    <?php endif; ?>
    <section class="ai-command-activity" aria-labelledby="aiCommandActivityTitle">
      <header><div><span>Recent task activity</span><h3 id="aiCommandActivityTitle">Your latest submissions</h3></div><a href="<?= url('/ai-employees/tasks') ?>">View task board <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a></header>
      <ol data-command-activity>
        <li class="ai-command-empty" data-command-empty><i class="fa-regular fa-paper-plane" aria-hidden="true"></i><span>No local drafts yet. Awaiting AI integration.</span></li>
      </ol>
    </section>
  </div>
</section>
