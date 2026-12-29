(function () {
  'use strict';

  var html = document.documentElement;
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

  /* Theme: resolve "system" before paint is done by the inline head script.
     Buttons switch instantly and persist through the server. */
  function applyTheme(theme) {
    if (theme === 'system') {
      var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
      html.setAttribute('data-theme', prefersDark ? 'dark' : 'system');
      html.setAttribute('data-theme-pref', 'system');
    } else {
      html.setAttribute('data-theme', theme);
      html.setAttribute('data-theme-pref', theme);
    }
    try { localStorage.setItem('yz-theme', theme); } catch (e) {}
    document.querySelectorAll('[data-theme-set]').forEach(function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-theme-set') === theme ? 'true' : 'false');
    });
  }
  function resolveInitialTheme() {
    var pref = 'system';
    try { pref = localStorage.getItem('yz-theme') || html.getAttribute('data-theme-pref') || 'system'; } catch (e) {}
    applyTheme(pref);
  }
  resolveInitialTheme();
  if (window.matchMedia) {
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
      var pref = html.getAttribute('data-theme-pref');
      if (pref === 'system') applyTheme('system');
    });
  }
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-theme-set]');
    if (!btn) return;
    var theme = btn.getAttribute('data-theme-set');
    applyTheme(theme);
    fetch('/theme', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify({ theme: theme }),
      credentials: 'same-origin'
    }).catch(function () {});
  });

  /* Mobile navigation */
  var navToggle = document.querySelector('[data-nav-toggle]');
  var nav = document.getElementById('main-nav');
  if (navToggle && nav) {
    navToggle.addEventListener('click', function () {
      var open = nav.classList.toggle('open');
      navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  /* Confirm destructive actions */
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (!window.confirm(form.getAttribute('data-confirm'))) e.preventDefault();
    });
  });

  /* Auto-dismiss flash messages after a while */
  document.querySelectorAll('[data-autohide]').forEach(function (el) {
    setTimeout(function () { el.classList.add('hide'); }, 9000);
  });

  /* Lesson media progress: report only time actually observed in playback.
     Seeking adds nothing. The server caps any increase to elapsed wall-clock time. */
  document.querySelectorAll('[data-progress-url]').forEach(function (el) {
    var url = el.getAttribute('data-progress-url');
    // Server-recorded watched seconds, so refreshes do not reset the local counter.
    var watched = parseInt(el.getAttribute('data-watched-seconds') || '0', 10) || 0;
    var lastTick = 0;
    var media = el.tagName === 'VIDEO' || el.tagName === 'AUDIO' ? el : null;

    function tick() {
      var now = Date.now();
      if (lastTick && media && !media.paused && !media.ended && media.readyState >= 2) {
        // Count only small observed intervals; a seek or stall never adds time.
        var delta = (now - lastTick) / 1000;
        if (delta > 0 && delta <= 5) watched += delta;
      }
      lastTick = now;
    }
    function watchedTotal() {
      tick();
      var total = Math.round(watched);
      var duration = parseInt(el.getAttribute('data-lesson-seconds') || '0', 10);
      if (duration > 0) total = Math.min(total, duration);
      return total;
    }
    function send(extra) {
      var payload = {
        watched_seconds: watchedTotal(),
        last_position: media ? Math.floor(media.currentTime || 0) : 0
      };
      if (extra) payload.complete = extra;
      return fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(payload),
        credentials: 'same-origin'
      }).then(function (r) { return r.ok ? r.json() : null; }).then(function (data) {
        if (!data) return;
        // The server is authoritative for stored watched time.
        if (typeof data.watched_seconds === 'number') watched = data.watched_seconds;
        var bar = document.querySelector('[data-course-progress]');
        if (bar) bar.style.width = data.course_percent + '%';
        var txt = document.querySelector('[data-course-progress-text]');
        if (txt) txt.textContent = data.course_percent + '%';
        if (data.completed) {
          var badge = document.querySelector('[data-lesson-complete-state]');
          if (badge) { badge.textContent = '✓'; badge.classList.add('done'); }
        }
      }).catch(function () {});
    }
    if (media) {
      if (media.getAttribute('data-start-position')) {
        try { media.currentTime = parseInt(media.getAttribute('data-start-position'), 10) || 0; } catch (e) {}
      }
      media.addEventListener('play', function () { lastTick = Date.now(); });
      media.addEventListener('playing', function () { lastTick = Date.now(); });
      media.addEventListener('seeking', function () { lastTick = Date.now(); });
      media.addEventListener('pause', function () { send(); });
      media.addEventListener('ended', function () { send(); });
      // Keep ticking while playing even without timeupdate events (background tabs).
      setInterval(function () { if (media && !media.paused) tick(); }, 1000);
    }
    setInterval(function () { if (!media || !media.paused) send(); }, 15000);
    window.addEventListener('beforeunload', function () {
      if (navigator.sendBeacon) {
        var fd = new FormData();
        fd.append('watched_seconds', watchedTotal());
        fd.append('last_position', media ? Math.floor(media.currentTime || 0) : 0);
        fd.append('_token', csrf);
        navigator.sendBeacon(url, fd);
      }
    });
    var explicit = document.querySelector('[data-complete-lesson]');
    if (explicit) {
      explicit.addEventListener('click', function () {
        send(true).then(function () { window.location.reload(); });
      });
    }
  });

  /* Audio recorder for speaking submissions */
  var recStart = document.querySelector('[data-recorder-start]');
  var recStop = document.querySelector('[data-recorder-stop]');
  var recStatus = document.querySelector('[data-recorder-status]');
  var audioInput = document.getElementById('audio-input');
  var audioPreview = document.getElementById('audio-preview');
  var recorder = null, chunks = [], stream = null;
  if (recStart && recStop && audioInput && navigator.mediaDevices && window.MediaRecorder) {
    recStart.addEventListener('click', function () {
      navigator.mediaDevices.getUserMedia({ audio: true }).then(function (s) {
        stream = s; chunks = []; recorder = new MediaRecorder(s);
        recorder.ondataavailable = function (ev) { if (ev.data.size > 0) chunks.push(ev.data); };
        recorder.onstop = function () {
          var type = recorder.mimeType || 'audio/webm';
          var ext = type.indexOf('mp4') !== -1 ? 'm4a' : 'webm';
          var blob = new Blob(chunks, { type: type });
          try {
            var dt = new DataTransfer();
            dt.items.add(new File([blob], 'recording.' + ext, { type: type }));
            audioInput.files = dt.files;
            if (recStatus) recStatus.textContent = '✓ ' + (blob.size / 1024).toFixed(0) + ' KB';
            if (audioPreview) { audioPreview.src = URL.createObjectURL(blob); audioPreview.hidden = false; }
          } catch (e) {
            if (recStatus) recStatus.textContent = 'Browser cannot attach the recording. Please choose an audio file instead.';
          }
          if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
        };
        recorder.start();
        recStart.disabled = true; recStop.disabled = false;
        if (recStatus) recStatus.textContent = 'Recording…';
      }).catch(function () {
        if (recStatus) recStatus.textContent = 'Microphone access was not allowed.';
      });
    });
    recStop.addEventListener('click', function () {
      if (recorder && recorder.state !== 'inactive') recorder.stop();
      recStart.disabled = false; recStop.disabled = true;
    });
  } else if (recStart) {
    recStart.disabled = true;
    if (recStatus) recStatus.textContent = 'Recording is not supported in this browser. Upload an audio file instead.';
  }

  /* Clear application caches on logout so no previous account data remains offline. */
  document.querySelectorAll('form[action$="/logout"]').forEach(function (form) {
    form.addEventListener('submit', function () {
      if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
        navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_CACHES' });
      }
    });
  });

  /* Print button without inline JavaScript. */
  document.querySelectorAll('[data-print]').forEach(function (btn) {
    btn.addEventListener('click', function () { window.print(); });
  });

  /* Service worker: register and reload once after an update takes control. */
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('/sw.js').then(function (reg) {
        reg.addEventListener('updatefound', function () {
          var nw = reg.installing;
          if (!nw) return;
          nw.addEventListener('statechange', function () {
            if (nw.state === 'installed' && navigator.serviceWorker.controller) {
              if (window.confirm('A new version is available. Reload now?')) window.location.reload();
            }
          });
        });
      }).catch(function () {});
    });
  }
})();
