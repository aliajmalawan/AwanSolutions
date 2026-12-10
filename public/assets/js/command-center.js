/* AI Employee Command Center: browser-only Phase 1 draft UI. */
(function () {
  'use strict';
  const KEY = 'awan.ai-command-drafts';
  const state = { recorder: null, stream: null, blob: null, url: null, timer: null, seconds: 0, recording: false, cancelled: false, submitting: false };
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const status = (message, tone = '') => {
    const el = document.querySelector('[data-command-status]');
    if (!el) return;
    el.textContent = message;
    el.classList.toggle('is-error', tone === 'error');
    el.classList.toggle('is-success', tone === 'success');
  };
  const busy = value => { document.body.dataset.commandBusy = value ? 'true' : 'false'; };
  const clearTimer = () => { if (state.timer) clearInterval(state.timer); state.timer = null; };
  const showTime = () => {
    const m = String(Math.floor(state.seconds / 60)).padStart(2, '0');
    const s = String(state.seconds % 60).padStart(2, '0');
    const el = document.querySelector('[data-command-time]');
    if (el) el.textContent = m + ':' + s;
  };
  const reset = () => {
    clearTimer();
    state.recording = false;
    state.blob = null;
    if (state.url) URL.revokeObjectURL(state.url);
    state.url = null;
    state.stream?.getTracks().forEach(track => track.stop());
    state.stream = null;
    state.recorder = null;
    state.seconds = 0;
    showTime();
    busy(false);
    document.querySelectorAll('[data-command-mic]').forEach(b => b.classList.remove('is-recording'));
    document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = true);
    document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = true);
    document.querySelectorAll('[data-command-audio]').forEach(a => { a.removeAttribute('src'); a.load(); });
  };
  const stop = () => {
    if (state.recorder && state.recorder.state !== 'inactive') state.recorder.stop();
  };
  const start = async () => {
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
      status('Voice recording is not supported in this browser.', 'error'); return;
    }
    reset();
    state.cancelled = false;
    try {
      state.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const candidates = ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];
      const mime = typeof MediaRecorder.isTypeSupported === 'function' ? candidates.find(t => MediaRecorder.isTypeSupported(t)) : '';
      state.recorder = new MediaRecorder(state.stream, mime ? { mimeType: mime } : undefined);
      const recorder = state.recorder;
      const recorderType = recorder.mimeType || mime || 'audio/webm';
      const chunks = [];
      state.recording = true;
      busy(true);
      recorder.addEventListener('dataavailable', e => { if (e.data.size) chunks.push(e.data); });
      recorder.addEventListener('stop', () => {
        clearTimer();
        state.recording = false;
        state.stream?.getTracks().forEach(track => track.stop());
        state.stream = null;
        state.recorder = null;
        busy(false);
        document.querySelectorAll('[data-command-mic]').forEach(b => b.classList.remove('is-recording'));
        document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = true);
        if (!state.cancelled && chunks.length) {
          state.blob = new Blob(chunks, { type: recorderType });
          state.url = URL.createObjectURL(state.blob);
          document.querySelectorAll('[data-command-audio]').forEach(a => { a.src = state.url; a.load(); });
          document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = false);
          status('Voice instruction ready. Send it when ready.', 'success');
        }
      });
      recorder.addEventListener('error', () => { reset(); status('The recording failed. Try again.', 'error'); });
      recorder.start(250);
      document.querySelectorAll('[data-command-mic]').forEach(b => b.classList.add('is-recording'));
      document.querySelectorAll('[data-command-recording]').forEach(p => p.hidden = false);
      document.querySelectorAll('[data-command-preview]').forEach(p => p.hidden = true);
      status('Recording… tap the microphone or Stop when finished.');
      showTime();
      state.timer = setInterval(() => { state.seconds++; showTime(); }, 1000);
    } catch (e) {
      reset();
      status(e.name === 'NotAllowedError' ? 'Microphone access was denied.' : 'Could not start the microphone.', 'error');
    }
  };
  const loadDrafts = () => {
    try {
      const items = JSON.parse(localStorage.getItem(KEY) || '[]');
      return Array.isArray(items) ? items.filter(i => i && typeof i.id === 'string' && typeof i.instruction === 'string').slice(0, 8) : [];
    } catch (_) {
      status('Local draft history could not be read.', 'error');
      return [];
    }
  };
  const row = draft => {
    const voice = draft.input_type !== 'text';
    const date = draft.created_at ? new Date(draft.created_at.replace(' ', 'T')).toLocaleString() : 'Just now';
    return '<li data-command-row="' + esc(draft.id) + '"><span class="ai-command-activity-ic"><i class="fa-solid ' + (voice ? 'fa-microphone-lines' : 'fa-align-left') + '" aria-hidden="true"></i></span>'
      + '<div><p>' + esc(draft.instruction || 'Voice instruction') + '</p><span>' + esc(draft.input_type === 'mixed' ? 'Text + voice' : (voice ? 'Voice' : 'Text')) + ' · ' + esc(date) + '</span><small>Awaiting AI integration</small></div>'
      + '<b class="ai-command-status tone-draft"><i class="fa-solid fa-file-pen" aria-hidden="true"></i> Draft</b></li>';
  };
  const hydrate = () => {
    const activity = document.querySelector('[data-command-activity]');
    if (!activity) return;
    const drafts = loadDrafts();
    activity.innerHTML = drafts.length
      ? drafts.map(row).join('')
      : '<li class="ai-command-empty" data-command-empty><i class="fa-regular fa-paper-plane" aria-hidden="true"></i><span>No local drafts yet. Awaiting AI integration.</span></li>';
  };
  document.addEventListener('input', e => {
    if (!e.target.matches('[data-command-instruction]')) return;
    const count = document.querySelector('[data-command-count]');
    if (count) count.textContent = e.target.value.length + ' / 3000';
  });
  document.addEventListener('click', e => {
    if (e.target.closest('[data-command-mic]')) {
      e.preventDefault(); state.recording ? stop() : start();
    } else if (e.target.closest('[data-command-stop]')) {
      e.preventDefault(); stop();
    } else if (e.target.closest('[data-command-cancel]')) {
      e.preventDefault(); state.cancelled = true; stop(); reset(); status('Recording cancelled.');
    } else if (e.target.closest('[data-command-delete]')) {
      e.preventDefault(); state.cancelled = true; stop(); reset(); status('Recording deleted.');
    } else if (e.target.closest('[data-command-rerecord]')) {
      e.preventDefault(); start();
    } else if (e.target.closest('[data-command-clear]')) {
      e.preventDefault();
      const input = document.getElementById('aiCommandInstruction');
      if (input) input.value = '';
      const count = document.querySelector('[data-command-count]');
      if (count) count.textContent = '0 / 3000';
      status('Instruction cleared.');
      input?.focus();
    }
  });
  document.addEventListener('submit', e => {
    if (e.target.id !== 'aiCommandForm') return;
    e.preventDefault();
    const input = document.getElementById('aiCommandInstruction');
    const instruction = (input?.value || '').trim();
    if (!instruction && !state.blob) { status('Write an instruction or record a voice task.', 'error'); return; }
    if (state.submitting) return;
    state.submitting = true;
    const send = document.getElementById('aiCommandSend');
    if (send) send.disabled = true;
    status('Saving local draft…');
    try {
      const draft = {
        id: (typeof crypto !== 'undefined' && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()),
        instruction,
        input_type: state.blob ? (instruction ? 'mixed' : 'voice') : 'text',
        status: 'draft',
        created_at: new Date().toISOString(),
      };
      const drafts = loadDrafts();
      drafts.unshift(draft);
      localStorage.setItem(KEY, JSON.stringify(drafts.slice(0, 8)));
      if (input) input.value = '';
      const count = document.querySelector('[data-command-count]');
      if (count) count.textContent = '0 / 3000';
      reset();
      state.cancelled = false;
      hydrate();
      status('Draft saved locally. Awaiting AI integration.', 'success');
      if (window.App) App.toast('Phase 1 draft saved', 'success', 2500);
    } catch (_) {
      status('The draft could not be saved locally. Check browser storage settings.', 'error');
    } finally {
      state.submitting = false;
      if (send) send.disabled = false;
    }
  });
  window.addEventListener('pagehide', reset);
  window.addEventListener('ai-live-refreshed', hydrate);
  hydrate();
})();
