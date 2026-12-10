/* AI Employees: live refresh, task drawer (approve / reject), performance chart, agent modal. */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const base = (document.querySelector('meta[name="app-url"]')?.content || '').replace(/\/$/, '');
  const command = { recorder: null, stream: null, blob: null, url: null, timer: null, seconds: 0, recording: false, cancelled: false };
  const STATUS = {
    queued: ['Queued', 'off', 'fa-hourglass-start'], running: ['Running', 'run', 'fa-spinner'], needs_approval: ['Needs approval', 'warn', 'fa-user-check'],
    completed: ['Completed', 'ok', 'fa-circle-check'], failed: ['Failed', 'bad', 'fa-circle-xmark'], cancelled: ['Cancelled', 'off', 'fa-ban'],
  };
  const dur = ms => ms == null ? '—' : ms < 1000 ? ms + ' ms' : ms < 60000 ? Math.round(ms / 1000) + ' s' : Math.floor(ms / 60000) + ' min ' + Math.round((ms % 60000) / 1000) + ' s';

  // ---------- chart ----------
  let chart = null;
  function drawChart() {
    const c = document.getElementById('aiChart');
    if (!c || typeof Chart === 'undefined') return;
    const data = { labels: JSON.parse(c.dataset.days || '[]'), ok: JSON.parse(c.dataset.ok || '[]'), fail: JSON.parse(c.dataset.fail || '[]') };
    if (chart && chart.canvas === c) { chart.data.labels = data.labels; chart.data.datasets[0].data = data.ok; chart.data.datasets[1].data = data.fail; chart.update('none'); return; }
    if (chart) chart.destroy();
    chart = new Chart(c, {
      type: 'bar',
      data: { labels: data.labels, datasets: [
        { label: 'Completed', data: data.ok, backgroundColor: '#16A34A', borderRadius: 6, maxBarThickness: 34 },
        { label: 'Failed', data: data.fail, backgroundColor: '#F87171', borderRadius: 6, maxBarThickness: 34 },
      ] },
      options: { responsive: true, maintainAspectRatio: false, animation: { duration: 400 },
        plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, font: { family: 'Inter' } } } },
        scales: { x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#EEF1F6' } } } },
    });
  }

  // ---------- live refresh (only the #aiLive part; paused while a dialog is open or the tab is hidden) ----------
  const live = document.getElementById('aiLive');
  if (live) {
    const every = +live.dataset.refresh || 15000;
    const busy = () => document.hidden || command.recording || command.blob || document.querySelector('.modal.show, .offcanvas.show')
      || (document.activeElement && live.contains(document.activeElement) && document.activeElement.matches('input, select, textarea'));
    setInterval(async () => {
      if (busy()) return;
      try {
        const r = await fetch(location.href, { headers: { 'X-Partial': 'ai-live', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
        if (!r.ok || busy()) return;
        const html = await r.text();
        if (html.includes('id="aiChart"') || html.includes('ai-team')) {
          const y = window.scrollY; live.innerHTML = html; window.scrollTo(0, y); chart = null; drawChart(); applyEvFilter(); applyAgentFilter(true);
        }
      } catch (_) { /* offline for a moment: try again next tick */ }
    }, every);
  }

  // ---------- AI employee search + filters (kept across live refreshes) ----------
  const af = JSON.parse(sessionStorage.getItem('aiAgentFilter') || '{"q":"","dept":"","state":""}');
  function applyAgentFilter(restore) {
    const q = document.getElementById('aiAgentQ'), dept = document.getElementById('aiAgentDept');
    if (!q) return;
    if (restore) { q.value = af.q; dept.value = af.dept; }
    const words = af.q.toLowerCase().split(/\s+/).filter(Boolean);
    const on = af.q || af.dept || af.state;
    document.querySelectorAll('[data-agent-state]').forEach(c => { const a = c.dataset.agentState === af.state; c.classList.toggle('active', a); c.setAttribute('aria-pressed', a ? 'true' : 'false'); });
    let shown = 0;
    document.querySelectorAll('[data-agent-card]').forEach(card => {
      const ok = (!af.state || card.dataset.state === af.state) && (!af.dept || card.dataset.dept === af.dept) && words.every(w => card.dataset.search.includes(w));
      card.hidden = !ok; if (ok) shown++;
    });
    document.querySelectorAll('.ai-agent-add').forEach(b => { b.hidden = !!on; });
    document.querySelectorAll('.ai-team[data-agent-section]').forEach(g => { const any = g.querySelector('[data-agent-card]:not([hidden])'); g.hidden = !any && !!on; const h = g.previousElementSibling; if (h && h.matches('.int-section-title[data-agent-section]')) h.hidden = g.hidden; });
    document.querySelectorAll('details.ai-planned[data-agent-section]').forEach(d => { d.hidden = !d.querySelector('[data-agent-card]:not([hidden])'); });
    const none = document.querySelector('.ai-agent-none'); if (none) none.hidden = shown > 0;
  }
  const saveAgentFilter = () => { sessionStorage.setItem('aiAgentFilter', JSON.stringify(af)); applyAgentFilter(false); };
  document.addEventListener('input', e => { if (e.target.id === 'aiAgentQ') { af.q = e.target.value.trim(); saveAgentFilter(); } });
  document.addEventListener('change', e => { if (e.target.id === 'aiAgentDept') { af.dept = e.target.value; saveAgentFilter(); } });
  document.addEventListener('click', e => {
    const c = e.target.closest('[data-agent-state]'); if (c) { af.state = c.dataset.agentState; saveAgentFilter(); return; }
    if (e.target.closest('[data-agent-clear]')) { af.q = ''; af.dept = ''; af.state = ''; sessionStorage.removeItem('aiAgentFilter'); applyAgentFilter(true); }
  });
  applyAgentFilter(true);

  // ---------- activity filters (kept across live refreshes) ----------
  const GROUPS = { all: null, received: ['received'], started: ['started'], response: ['response'], completed: ['completed'], escalated: ['escalated'], error: ['error'] };
  let evFilter = sessionStorage.getItem('aiEvFilter') || 'all';
  function applyEvFilter() {
    document.querySelectorAll('.ai-activity').forEach(panel => {
      const kinds = GROUPS[evFilter] || null; let shown = 0;
      panel.querySelectorAll('.ai-ev-chip').forEach(c => { const on = c.dataset.filter === evFilter; c.classList.toggle('active', on); c.setAttribute('aria-pressed', on ? 'true' : 'false'); });
      panel.querySelectorAll('.ai-ev').forEach(li => { const ok = !kinds || kinds.includes(li.dataset.kind); li.hidden = !ok; if (ok) shown++; });
      const empty = panel.querySelector('.ai-ev-empty'); const all = panel.querySelectorAll('.ai-ev').length;
      if (empty) { empty.hidden = shown > 0; const sp = empty.querySelector('span'); if (sp) sp.textContent = all ? sp.dataset.none : sp.dataset.all; }
    });
  }
  document.addEventListener('click', e => {
    const c = e.target.closest('.ai-ev-chip'); if (!c) return;
    evFilter = c.dataset.filter; sessionStorage.setItem('aiEvFilter', evFilter); applyEvFilter();
  });
  applyEvFilter();

  // ---------- Command Center: text + microphone instructions ----------
  const commandStatus = (message, tone = '') => {
    const el = document.querySelector('[data-command-status]');
    if (!el) return;
    el.textContent = message;
    el.classList.toggle('is-error', tone === 'error');
    el.classList.toggle('is-success', tone === 'success');
  };
  const commandClearTimer = () => { if (command.timer) clearInterval(command.timer); command.timer = null; };
  const commandTime = () => {
    const m = String(Math.floor(command.seconds / 60)).padStart(2, '0');
    const s = String(command.seconds % 60).padStart(2, '0');
    const el = document.querySelector('[data-command-time]');
    if (el) el.textContent = m + ':' + s;
  };
  const commandReset = () => {
    commandClearTimer();
    command.recording = false;
    command.blob = null;
    if (command.url) URL.revokeObjectURL(command.url);
    command.url = null;
    command.stream?.getTracks().forEach(t => t.stop());
    command.stream = null;
    command.recorder = null;
    command.seconds = 0;
    commandTime();
    document.querySelectorAll('[data-command-mic]').forEach(b => b.classList.remove('is-recording'));
    document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = true);
    document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = true);
    document.querySelectorAll('[data-command-audio]').forEach(a => { a.removeAttribute('src'); a.load(); });
  };
  const commandStop = () => {
    if (command.recorder && command.recorder.state !== 'inactive') command.recorder.stop();
  };
  const commandStart = async () => {
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
      commandStatus('Voice recording is not supported in this browser.', 'error'); return;
    }
    commandReset();
    command.cancelled = false;
    try {
      command.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const candidates = ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];
      const mimeType = candidates.find(t => MediaRecorder.isTypeSupported(t));
      command.recorder = new MediaRecorder(command.stream, mimeType ? { mimeType } : undefined);
      const recorder = command.recorder;
      const recorderType = recorder.mimeType || mimeType || 'audio/webm';
      const chunks = [];
      command.recording = true;
      command.seconds = 0;
      recorder.addEventListener('dataavailable', e => { if (e.data.size) chunks.push(e.data); });
      recorder.addEventListener('stop', () => {
        commandClearTimer();
        command.recording = false;
        command.stream?.getTracks().forEach(t => t.stop());
        command.stream = null;
        command.recorder = null;
        document.querySelectorAll('[data-command-mic]').forEach(b => b.classList.remove('is-recording'));
        document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = true);
        if (!command.cancelled && chunks.length) {
          command.blob = new Blob(chunks, { type: recorderType });
          command.url = URL.createObjectURL(command.blob);
          document.querySelectorAll('[data-command-audio]').forEach(a => { a.src = command.url; a.load(); });
          document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = false);
          commandStatus('Voice instruction ready. Send it when ready.', 'success');
        }
      });
      recorder.addEventListener('error', () => {
        commandReset(); commandStatus('The recording failed. Try again.', 'error');
      });
      recorder.start(250);
      document.querySelectorAll('[data-command-mic]').forEach(b => b.classList.add('is-recording'));
      document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = false);
      document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = true);
      commandStatus('Recording… tap the microphone or Stop when finished.');
      commandTime();
      command.timer = setInterval(() => { command.seconds++; commandTime(); }, 1000);
    } catch (e) {
      commandReset();
      commandStatus(e.name === 'NotAllowedError' ? 'Microphone access was denied.' : 'Could not start the microphone.', 'error');
    }
  };
  const commandRow = c => {
    const voice = c.input_type !== 'text';
    return '<li data-command-row="' + esc(c.id) + '"><span class="ai-command-activity-ic"><i class="fa-solid ' + (voice ? 'fa-microphone-lines' : 'fa-align-left') + '"></i></span>'
      + '<div><p>' + esc(c.instruction || 'Voice instruction') + '</p><span>' + esc(c.input_type === 'mixed' ? 'Text + voice' : (voice ? 'Voice' : 'Text')) + ' · just now</span></div>'
      + '<b class="ai-command-status tone-queued"><i class="fa-solid fa-hourglass-half"></i> Queued</b></li>';
  };
  document.addEventListener('input', e => {
    if (!e.target.matches('[data-command-instruction]')) return;
    const count = document.querySelector('[data-command-count]');
    if (count) count.textContent = e.target.value.length + ' / 3000';
  });
  document.addEventListener('click', e => {
    if (e.target.closest('[data-command-mic]')) {
      e.preventDefault();
      command.recording ? commandStop() : commandStart();
    } else if (e.target.closest('[data-command-stop]')) {
      e.preventDefault(); commandStop();
    } else if (e.target.closest('[data-command-cancel]')) {
      e.preventDefault();
      command.cancelled = true;
      if (command.recorder && command.recorder.state !== 'inactive') command.recorder.stop();
      commandReset();
      commandStatus('Recording cancelled.');
    } else if (e.target.closest('[data-command-delete]')) {
      e.preventDefault();
      command.cancelled = true;
      if (command.recorder && command.recorder.state !== 'inactive') command.recorder.stop();
      commandReset();
      commandStatus('Recording deleted.');
    }
  });
  document.addEventListener('submit', async e => {
    if (e.target.id !== 'aiCommandForm') return;
    e.preventDefault();
    const instruction = (document.getElementById('aiCommandInstruction')?.value || '').trim();
    if (!instruction && !command.blob) { commandStatus('Write an instruction or record a voice task.', 'error'); return; }
    const send = document.getElementById('aiCommandSend');
    if (send) send.disabled = true;
    commandStatus('Submitting task…');
    try {
      const fd = new FormData(); fd.append('instruction', instruction);
      if (command.blob) {
        const ext = command.blob.type.includes('ogg') ? 'ogg' : command.blob.type.includes('mp4') ? 'm4a' : 'webm';
        fd.append('audio', command.blob, 'voice-instruction.' + ext);
      }
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
      const r = await fetch(base + '/ai-employees/command', {
        method: 'POST', body: fd, credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
      });
      const data = await r.json();
      if (!r.ok || data.ok === false) throw new Error(data.error || 'The task could not be submitted.');
      const activity = document.querySelector('[data-command-activity]');
      if (activity) {
        activity.querySelector('[data-command-empty]')?.remove();
        activity.insertAdjacentHTML('afterbegin', commandRow({
          id: data.command.id, input_type: data.command.input_type, instruction,
        }));
      }
      document.getElementById('aiCommandInstruction').value = '';
      const count = document.querySelector('[data-command-count]'); if (count) count.textContent = '0 / 3000';
      commandReset();
      command.cancelled = false;
      commandStatus('Task submitted and queued for the orchestrator.', 'success');
      App.toast('Task submitted', 'success', 2500);
    } catch (err) {
      commandStatus(err.message || 'The task could not be submitted.', 'error');
    } finally {
      if (send) send.disabled = false;
    }
  });

  // ---------- task drawer ----------
  const drawerEl = document.getElementById('aiTaskDrawer');
  let drawer = null;
  async function openTask(id) {
    if (!drawerEl || !window.bootstrap) return;
    drawer = drawer || new bootstrap.Offcanvas(drawerEl);
    const body = $('#aiTaskBody'); body.innerHTML = '<div class="text-center text-muted py-5"><span class="spinner-border spinner-border-sm"></span></div>';
    $('#aiTaskTitle').textContent = 'Task'; $('#aiTaskAgent').innerHTML = '';
    drawer.show();
    let t;
    try {
      const r = await fetch(base + '/ai-employees/task?id=' + encodeURIComponent(id), { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
      const j = await r.json(); if (!j.ok) throw new Error(j.error || 'Could not load the task'); t = j.task;
    } catch (e) { body.innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>'; return; }
    const [lbl, tone, ic] = STATUS[t.status] || [t.status, 'off', 'fa-circle'];
    $('#aiTaskTitle').textContent = t.title;
    $('#aiTaskAgent').innerHTML = '<span class="ai-ava xs" style="--c:' + esc(t.agent.color) + '"><i class="fa-solid ' + esc(t.agent.icon) + '"></i></span> ' + esc(t.agent.name);
    const row = (k, v) => v ? '<div><dt>' + k + '</dt><dd>' + v + '</dd></div>' : '';
    let h = '<div class="d-flex align-items-center gap-2 flex-wrap mb-3"><span class="ai-status tone-' + tone + '"><i class="fa-solid ' + ic + '"></i> ' + lbl + '</span>'
      + (t.kind ? '<span class="ai-chip"><i class="fa-solid fa-tag"></i>' + esc(t.kind.replace(/_/g, ' ')) + '</span>' : '') + '</div>';
    if (t.status === 'running' || t.status === 'queued') {
      h += t.progress !== null && t.progress !== undefined
        ? '<div class="ai-bar is-live"><span style="width:' + Math.max(3, t.progress) + '%"></span></div><div class="ai-now-meta mb-3"><span>' + t.progress + '%</span><span>' + esc(t.state_text) + '</span></div>'
        : '<div class="ai-exec-state mb-3 ' + (t.status === 'running' ? 'is-run' : 'is-wait') + '" role="status"><i class="fa-solid ' + (t.status === 'running' ? 'fa-gear fa-spin' : 'fa-hourglass-half') + '"></i><span>' + esc(t.state_text) + '</span></div>';
    }
    if (t.status === 'needs_approval' && window.AI_CAN_MANAGE) {
      h += '<div class="ai-approve"><div class="fw-semibold mb-1"><i class="fa-solid fa-user-check"></i> Your approval is needed</div>'
        + '<p class="small text-muted mb-2">Check the result below, then approve it or send it back with a note.</p>'
        + '<textarea class="form-control form-control-sm mb-2" id="aiNote" rows="2" maxlength="500" placeholder="Note for the AI (optional, e.g. what to change)"></textarea>'
        + '<div class="d-flex gap-2"><button class="btn btn-success flex-fill" data-decide="approve"><i class="fa-solid fa-check"></i> Approve</button>'
        + '<button class="btn btn-outline-danger flex-fill" data-decide="reject"><i class="fa-solid fa-xmark"></i> Reject</button></div></div>';
    }
    if (t.decision) h += '<div class="ai-decided ' + (t.decision === 'approved' ? 'ok' : 'bad') + '"><i class="fa-solid ' + (t.decision === 'approved' ? 'fa-circle-check' : 'fa-circle-xmark') + '"></i> '
      + (t.decision === 'approved' ? 'Approved' : 'Rejected') + (t.decided_by ? ' by ' + esc(t.decided_by) : '') + (t.decided_at ? ' · ' + esc(t.decided_at) : '') + (t.decision_note ? '<div class="small mt-1">“' + esc(t.decision_note) + '”</div>' : '') + '</div>';
    if (t.error) h += '<div class="wa-err mb-3"><i class="fa-solid fa-triangle-exclamation"></i> ' + esc(t.error) + '</div>';
    if (t.parent) h += '<div class="ai-from mb-3"><i class="fa-solid fa-share"></i> Handed over by <b>' + esc(t.parent.agent) + '</b> from “' + esc(t.parent.title) + '”</div>';
    if (t.details_hidden) h += '<div class="ai-locked-note mb-3"><i class="fa-solid fa-lock"></i> Input, result, errors and execution references are only shown to people who can manage automation.</div>';
    if (t.input) h += '<div class="ai-block"><div class="ai-block-t">Input</div><div class="ai-pre">' + esc(t.input) + '</div></div>';
    if (t.output) h += '<div class="ai-block"><div class="ai-block-t">Result <button class="wa-icon-btn ms-auto" data-copy-out title="Copy result" aria-label="Copy result"><i class="fa-regular fa-copy"></i></button></div><div class="ai-pre ai-out">' + esc(t.output) + '</div></div>';
    if (t.children && t.children.length) h += '<div class="ai-block"><div class="ai-block-t">Delegated to</div>' + t.children.map(c => '<button class="ai-sub" data-task="' + c.id + '"><b>' + esc(c.agent_name) + '</b> · ' + esc(c.title) + ' <span class="ai-status tone-' + (STATUS[c.status] || ['', 'off'])[1] + '">' + esc((STATUS[c.status] || [c.status])[0]) + '</span></button>').join('') + '</div>';
    h += '<dl class="ai-dl">' + row('Created', esc(t.created)) + row('Started', esc(t.started)) + row('Finished', esc(t.finished)) + row('Duration', t.duration_ms != null ? dur(t.duration_ms) : '')
      + row('Customer', t.contact ? '<a href="' + esc(t.contact.url) + '">' + esc(t.contact.name) + ' <i class="fa-solid fa-arrow-up-right-from-square small"></i></a>' : '') + '</dl>';
    if (t.refs && t.refs.length) h += '<div class="ai-block"><div class="ai-block-t">Execution references</div><dl class="ai-refs">' + t.refs.map(r => '<div><dt>' + esc(r.label) + '</dt><dd><code>' + esc(r.ref) + '</code>'
      + (r.url ? ' <a href="' + esc(r.url) + '" target="_blank" rel="noopener" class="ai-ref-link">Open in n8n <i class="fa-solid fa-arrow-up-right-from-square"></i></a>' : '')
      + ' <button type="button" class="wa-icon-btn" data-copy="' + esc(r.ref) + '" data-what="' + esc(r.label) + '" aria-label="Copy"><i class="fa-regular fa-copy"></i></button></dd></div>').join('') + '</dl></div>';
    if (t.events && t.events.length) h += '<div class="ai-block"><div class="ai-block-t">Timeline</div><ol class="ai-timeline">' + t.events.map(e => '<li class="kind-' + esc(e.kind) + ' tone-' + esc(e.tone) + '"><span><time datetime="' + esc(e.iso) + '">' + esc(e.at) + '</time> · <b class="ai-ev-kind tone-' + esc(e.tone) + '"><i class="fa-solid ' + esc(e.icon) + '"></i> ' + esc(e.label) + '</b></span>' + esc(e.message) + '</li>').join('') + '</ol></div>';
    body.innerHTML = h;
    body.querySelector('[data-copy-out]')?.addEventListener('click', async ev => { try { await navigator.clipboard.writeText(t.output); App.toast('Result copied', 'success', 1500); } catch (_) {} });
    body.querySelectorAll('[data-decide]').forEach(b => b.addEventListener('click', async () => {
      const d = b.dataset.decide, note = $('#aiNote')?.value.trim() || null;
      if (d === 'reject' && !note && !(await App.confirm({ title: 'Reject without a note?', text: 'The AI will not know what to change.', ok: 'Reject' }))) return;
      body.querySelectorAll('[data-decide]').forEach(x => x.disabled = true);
      try {
        const r = await App.api('/ai-employees/decide', { method: 'POST', json: { id: t.id, decision: d, note } });
        App.toast(r.decision === 'approved' ? 'Approved' + (r.callback === 'sent' ? ' — n8n was notified' : r.callback === 'failed' ? ' — but n8n could not be reached' : '') : 'Rejected', r.callback === 'failed' ? 'warning' : 'success', 4000);
        drawer.hide(); setTimeout(() => location.reload(), 300);
      } catch (e) { App.toast(e.message, 'danger'); body.querySelectorAll('[data-decide]').forEach(x => x.disabled = false); }
    }));
  }
  document.addEventListener('click', e => {
    const el = e.target.closest('[data-task]');
    if (el && !e.target.closest('a')) { e.preventDefault(); openTask(el.dataset.task); }
  });
  document.addEventListener('keydown', e => {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.matches?.('[data-task][tabindex]')) { e.preventDefault(); openTask(e.target.dataset.task); }
  });

  // ---------- agent modal ----------
  const modal = document.getElementById('aiAgentModal'), form = document.getElementById('aiAgentForm');
  if (modal && form) {
    const ava = $('#aiPrevAva');
    const preview = () => { ava.style.setProperty('--c', form.color.value); ava.innerHTML = '<i class="fa-solid ' + esc(form.icon.value) + '"></i>'; };
    form.icon.addEventListener('change', preview); form.color.addEventListener('input', preview);
    modal.addEventListener('show.bs.modal', ev => {
      const b = ev.relatedTarget, edit = !!b && b.dataset.mode === 'edit';
      form.reset(); form.id.value = '';
      $('#aiAgentTitle').textContent = edit ? 'Edit AI employee' : 'Hire an AI employee';
      $('#aiAgentSub').textContent = edit ? 'Update the profile, model and wiring' : 'Give it a name, a role and clear responsibilities';
      $('#aiSave span').textContent = edit ? 'Save changes' : 'Add to the team';
      $('#aiPresets').classList.toggle('d-none', edit);
      form.platform.disabled = false; form.status.querySelector('[value=planned]').disabled = false;
      form.callback_url.placeholder = 'https://your-n8n/webhook/…'; $('#aiCbClearWrap').classList.add('d-none');
      if (edit) {
        const a = JSON.parse(b.dataset.agent);
        for (const k of ['id', 'name', 'role', 'department', 'description', 'responsibilities', 'icon', 'color', 'platform', 'model', 'workflow_url', 'status']) if (form[k]) form[k].value = a[k] ?? '';
        // the callback URL is a secret: the page only knows whether one is saved
        form.callback_url.placeholder = a.has_callback ? '•••••••• saved — leave empty to keep it' : 'https://your-n8n/webhook/…';
        $('#aiCbClearWrap').classList.toggle('d-none', !a.has_callback);
        if (a.source) form.platform.disabled = true; // built-in wiring cannot change
        form.status.querySelector('[value=planned]').disabled = !!a.source; // a built-in agent is already working
      }
      preview();
    });
    modal.addEventListener('shown.bs.modal', () => form.name.focus());
    document.querySelectorAll('.ai-preset').forEach(p => p.addEventListener('click', () => {
      form.name.value = p.dataset.name; form.role.value = p.dataset.role; form.department.value = p.dataset.dept || ''; form.responsibilities.value = p.dataset.resp;
      form.icon.value = p.dataset.icon; form.color.value = p.dataset.color; preview(); form.name.focus(); form.name.select();
    }));
    form.addEventListener('submit', () => { const s = $('#aiSave'); s.disabled = true; s.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving'; });
  }

  // ---------- copy buttons on the agent page ----------
  document.addEventListener('click', async e => {
    const b = e.target.closest('[data-copy]'); if (!b) return;
    try { await navigator.clipboard.writeText(b.dataset.copy); const h = b.innerHTML; b.innerHTML = '<i class="fa-solid fa-check"></i>'; b.classList.add('done'); setTimeout(() => { b.innerHTML = h; b.classList.remove('done'); }, 1300); App.toast((b.dataset.what || 'Text') + ' copied', 'success', 1500); }
    catch (_) { App.toast('Copy failed', 'danger'); }
  });

  window.addEventListener('load', drawChart);
  if (document.readyState === 'complete') drawChart();
})();
