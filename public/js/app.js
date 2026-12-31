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
     Seeking, buffering and hidden tabs add nothing. The server remains authoritative. */
  document.querySelectorAll('[data-progress-url]').forEach(function (el) {
    var url = el.getAttribute('data-progress-url');
    var duration = parseInt(el.getAttribute('data-lesson-seconds') || '0', 10) || 0;
    var watched = parseInt(el.getAttribute('data-watched-seconds') || '0', 10) || 0;
    var media = (el.tagName === 'VIDEO' || el.tagName === 'AUDIO') ? el : el.querySelector('video, audio');
    var lastTick = 0;
    var seeking = false;
    var waiting = false;
    var sending = false;
    var pendingSend = false;
    var retryTimer = null;
    var retryDelay = 3000;

    function counting() {
      return !!media && !media.paused && !media.ended && media.readyState >= 2
        && !seeking && !waiting && document.visibilityState !== 'hidden';
    }
    function sample() {
      var now = Date.now();
      if (lastTick && counting()) {
        var delta = (now - lastTick) / 1000;
        // Ignore large gaps after suspension, seeks or stalled network reads.
        if (delta > 0 && delta <= 5) watched += delta;
      }
      lastTick = now;
      if (duration > 0) watched = Math.min(watched, duration);
    }
    function watchedTotal() {
      sample();
      var total = Math.round(watched);
      if (duration > 0) total = Math.min(total, duration);
      return total;
    }
    function position() {
      return media ? Math.max(0, Math.floor(media.currentTime || 0)) : 0;
    }
    function applyResponse(data) {
      if (!data) return;
      if (typeof data.watched_seconds === 'number') {
        watched = duration > 0 ? Math.min(data.watched_seconds, duration) : data.watched_seconds;
      }
      var bar = document.querySelector('[data-course-progress]');
      if (bar) bar.style.width = data.course_percent + '%';
      var txt = document.querySelector('[data-course-progress-text]');
      if (txt) txt.textContent = data.course_percent + '%';
      if (data.completed) {
        var badge = document.querySelector('[data-lesson-complete-state]');
        if (badge) { badge.textContent = '✓'; badge.classList.add('done'); }
      }
    }
    function send(extra) {
      if (!media && !extra) return Promise.resolve(null);
      if (sending) { pendingSend = true; return Promise.resolve(null); }
      sending = true;
      clearTimeout(retryTimer);
      retryTimer = null;
      var payload = { watched_seconds: watchedTotal(), last_position: position() };
      if (extra) payload.complete = extra;
      return fetch(url, {
        method: 'POST',
        keepalive: true,
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(payload),
        credentials: 'same-origin'
      }).then(function (r) {
        if (!r.ok) throw new Error('progress');
        return r.json();
      }).then(function (data) {
        retryDelay = 3000;
        applyResponse(data);
        return data;
      }).catch(function () {
        pendingSend = true;
        retryTimer = setTimeout(function () {
          retryTimer = null;
          if (pendingSend && document.visibilityState !== 'hidden') {
            pendingSend = false;
            retryDelay = Math.min(retryDelay * 2, 30000);
            send();
          }
        }, retryDelay);
        return null;
      }).then(function (data) {
        sending = false;
        if (pendingSend && !retryTimer) {
          pendingSend = false;
          return send();
        }
        return data;
      });
    }

    var explicit = document.querySelector('[data-complete-lesson]');
    if (explicit) {
      explicit.addEventListener('click', function () {
        send(true).then(function () { window.location.reload(); });
      });
    }

    if (!media) return;

    var start = parseInt(media.getAttribute('data-start-position') || '0', 10) || 0;
    if (start > 0) {
      try {
        if (!duration || start < duration) media.currentTime = start;
      } catch (e) {}
    }
    media.addEventListener('play', function () { lastTick = Date.now(); });
    media.addEventListener('playing', function () { waiting = false; lastTick = Date.now(); });
    media.addEventListener('waiting', function () { sample(); waiting = true; lastTick = 0; });
    media.addEventListener('stalled', function () { sample(); waiting = true; lastTick = 0; });
    media.addEventListener('canplay', function () { waiting = false; lastTick = Date.now(); });
    media.addEventListener('timeupdate', function () { sample(); });
    media.addEventListener('seeking', function () { sample(); seeking = true; lastTick = 0; });
    media.addEventListener('seeked', function () { seeking = false; lastTick = Date.now(); });
    media.addEventListener('pause', function () { sample(); waiting = false; send(); });
    media.addEventListener('ended', function () { sample(); send(); });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') {
        sample();
        if (!media.paused) send();
        lastTick = 0;
      } else {
        lastTick = Date.now();
      }
    });
    window.addEventListener('beforeunload', function () {
      if (navigator.sendBeacon) {
        var fd = new FormData();
        fd.append('watched_seconds', watchedTotal());
        fd.append('last_position', position());
        fd.append('_token', csrf);
        navigator.sendBeacon(url, fd);
      } else {
        send();
      }
    });
    window.addEventListener('pagehide', function () {
      if (navigator.sendBeacon) {
        var fd = new FormData();
        fd.append('watched_seconds', watchedTotal());
        fd.append('last_position', position());
        fd.append('_token', csrf);
        navigator.sendBeacon(url, fd);
      }
    });
    setInterval(function () { if (!media.paused) sample(); }, 1000);
    setInterval(function () { if (!media.paused && !media.ended) send(); }, 15000);
  });

  /* Audio recorder for speaking submissions */
  var recStart = document.querySelector('[data-recorder-start]');
  var recStop = document.querySelector('[data-recorder-stop]');
  var recStatus = document.querySelector('[data-recorder-status]');
  var audioInput = document.getElementById('audio-input');
  var audioPreview = document.getElementById('audio-preview');
  var recorder = null, chunks = [], stream = null, previewUrl = null, recording = false, submitting = false;
  var mimeExtensions = {
    'audio/webm': 'webm',
    'audio/ogg': 'ogg',
    'audio/mp4': 'm4a',
    'audio/mpeg': 'mp3',
    'audio/wav': 'wav',
    'audio/x-wav': 'wav'
  };
  function canonicalMime(type) {
    return String(type || '').toLowerCase().split(';')[0].trim();
  }
  function releaseRecorderStream() {
    if (stream) {
      stream.getTracks().forEach(function (t) { t.stop(); });
      stream = null;
    }
  }
  function preferredRecorderMime() {
    if (!window.MediaRecorder || typeof window.MediaRecorder.isTypeSupported !== 'function') return '';
    var candidates = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/ogg', 'audio/mp4'];
    for (var i = 0; i < candidates.length; i++) {
      try { if (window.MediaRecorder.isTypeSupported(candidates[i])) return candidates[i]; } catch (e) {}
    }
    return '';
  }
  if (recStart && recStop && audioInput && navigator.mediaDevices && window.MediaRecorder) {
    recStart.addEventListener('click', function () {
      if (recording || stream) return;
      recStart.disabled = true;
      navigator.mediaDevices.getUserMedia({ audio: true }).then(function (s) {
        stream = s; chunks = []; recording = true;
        var preferred = preferredRecorderMime();
        try {
          recorder = preferred ? new MediaRecorder(s, { mimeType: preferred }) : new MediaRecorder(s);
        } catch (e) {
          recorder = new MediaRecorder(s);
        }
        recorder.ondataavailable = function (ev) { if (ev.data && ev.data.size > 0) chunks.push(ev.data); };
        recorder.onerror = function () {
          recording = false;
          releaseRecorderStream();
          recorder = null;
          recStart.disabled = false; recStop.disabled = true;
          if (recStatus) recStatus.textContent = 'Recording failed. Please choose an audio file instead.';
        };
        recorder.onstop = function () {
          if (!recording) return;
          recording = false;
          var type = canonicalMime(recorder && recorder.mimeType) || canonicalMime(preferred) || 'audio/webm';
          var ext = mimeExtensions[type] || 'webm';
          var blob = new Blob(chunks, { type: type });
          chunks = [];
          releaseRecorderStream();
          recorder = null;
          recStart.disabled = false; recStop.disabled = true;
          if (!blob.size) {
            if (recStatus) recStatus.textContent = 'No audio was recorded. Please try again.';
            return;
          }
          try {
            var dt = new DataTransfer();
            dt.items.add(new File([blob], 'recording.' + ext, { type: type }));
            audioInput.files = dt.files;
            if (recStatus) recStatus.textContent = '✓ ' + (blob.size / 1024).toFixed(0) + ' KB';
            if (audioPreview) {
              if (previewUrl) URL.revokeObjectURL(previewUrl);
              previewUrl = URL.createObjectURL(blob);
              audioPreview.src = previewUrl;
              audioPreview.hidden = false;
            }
          } catch (e) {
            if (recStatus) recStatus.textContent = 'Browser cannot attach the recording. Please choose an audio file instead.';
          }
        };
        recorder.start();
        recStop.disabled = false;
        if (recStatus) recStatus.textContent = 'Recording…';
      }).catch(function () {
        stream = null; recording = false;
        recStart.disabled = false; recStop.disabled = true;
        if (recStatus) recStatus.textContent = 'Microphone access was not allowed.';
      });
    });
    recStop.addEventListener('click', function () {
      recStop.disabled = true;
      if (recorder && recorder.state !== 'inactive') {
        try { recorder.stop(); } catch (e) { releaseRecorderStream(); recording = false; recorder = null; recStart.disabled = false; }
      } else {
        releaseRecorderStream(); recording = false; recorder = null; recStart.disabled = false;
      }
    });
    var recForm = audioInput.closest('form');
    if (recForm) {
      recForm.addEventListener('submit', function (ev) {
        if (submitting) { ev.preventDefault(); return; }
        if (recording) { ev.preventDefault(); if (recStatus) recStatus.textContent = 'Stop recording before submitting.'; return; }
        submitting = true;
        var submit = recForm.querySelector('button[type="submit"]');
        if (submit) submit.disabled = true;
      });
    }
    window.addEventListener('beforeunload', function () {
      releaseRecorderStream();
      if (previewUrl) URL.revokeObjectURL(previewUrl);
    });
  } else if (recStart) {
    recStart.disabled = true;
    if (recStop) recStop.disabled = true;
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
