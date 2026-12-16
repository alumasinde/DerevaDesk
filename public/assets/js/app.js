// DerevaDesk client glue: toasts, HTMX error messages and confirm dialogs.
(function () {
  'use strict';

  function toast(message, type) {
    var area = document.getElementById('toasts');
    if (!area || !message) return;
    var el = document.createElement('div');
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.className = 'pointer-events-auto rounded-card px-4 py-3 shadow-lg text-sm font-medium ' +
      (type === 'error' ? 'bg-danger-700 text-white' : type === 'warning' ? 'bg-lane-400 text-asphalt-900' : 'bg-asphalt-800 text-white');
    el.textContent = message;
    area.appendChild(el);
    setTimeout(function () { el.remove(); }, type === 'error' ? 8000 : 4000);
  }
  window.ddToast = toast;

  document.addEventListener('toast', function (e) {
    var d = e.detail || {};
    toast(d.message || d.value, d.type);
  });

  // HTMX does not swap 4xx/5xx; show the server's message as a toast instead.
  document.addEventListener('htmx:responseError', function (e) {
    var xhr = e.detail.xhr;
    var msg = xhr.getResponseHeader('X-Toast');
    toast(msg ? decodeURIComponent(msg) : 'Something went wrong. Please try again.', 'error');
  });
  document.addEventListener('htmx:sendError', function () {
    toast('No connection. Check your internet and try again.', 'error');
  });

  // Flash messages rendered by the server on a full page.
  function showFlashes(root) {
    (root || document).querySelectorAll('[data-flash]').forEach(function (el) {
      toast(el.getAttribute('data-flash'), el.getAttribute('data-type'));
      el.remove();
    });
  }
  document.addEventListener('DOMContentLoaded', function () { showFlashes(); });

  // Print and back buttons. No inline onclick: the Content-Security-Policy allows no inline script.
  document.addEventListener('click', function (e) {
    var el = e.target.closest && e.target.closest('[data-action]');
    if (!el) return;
    var action = el.getAttribute('data-action');
    if (action === 'print') { e.preventDefault(); window.print(); }
    if (action === 'back') { e.preventDefault(); history.back(); }
  });
  document.addEventListener('htmx:afterSettle', function (e) { showFlashes(e.target); });

  // Diary drag and drop: drop a booked lesson on a half-hour slot. The lower half
  // of a slot means quarter past. The server checks clashes; the grid then reloads.
  var dragging = null;
  function slotFrom(e) {
    var el = e.target.closest && e.target.closest('[data-diary] [data-slot]');
    return el && dragging ? el : null;
  }
  document.addEventListener('dragstart', function (e) {
    var lesson = e.target.closest && e.target.closest('[data-drop-url]');
    if (!lesson) return;
    dragging = lesson.getAttribute('data-drop-url');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', dragging);
    lesson.classList.add('opacity-50');
  });
  document.addEventListener('dragend', function (e) {
    var lesson = e.target.closest && e.target.closest('[data-drop-url]');
    if (lesson) lesson.classList.remove('opacity-50');
    document.querySelectorAll('[data-slot].bg-brand-100').forEach(function (el) { el.classList.remove('bg-brand-100'); });
    dragging = null;
  });
  document.addEventListener('dragover', function (e) {
    var slot = slotFrom(e);
    if (!slot) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    document.querySelectorAll('[data-slot].bg-brand-100').forEach(function (el) { if (el !== slot) el.classList.remove('bg-brand-100'); });
    slot.classList.add('bg-brand-100');
  });
  document.addEventListener('drop', function (e) {
    var slot = slotFrom(e);
    if (!slot) return;
    e.preventDefault();
    var url = dragging;
    var rect = slot.getBoundingClientRect();
    var parts = slot.getAttribute('data-slot').split(' ');
    var hm = parts[1].split(':');
    var minutes = parseInt(hm[0], 10) * 60 + parseInt(hm[1], 10) + (e.clientY - rect.top > rect.height / 2 ? 15 : 0);
    var start = parts[0] + ' ' + String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0');
    var body = new URLSearchParams();
    body.set('starts_at', start);
    body.set(slot.getAttribute('data-column') === 'car' ? 'vehicle_id' : 'instructor_id', slot.getAttribute('data-key'));
    var token = document.querySelector('meta[name="csrf-token"]');
    fetch(url, {
      method: 'POST',
      headers: { 'X-CSRF-Token': token ? token.content : '', 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        toast(data.message || (res.ok ? 'Lesson moved.' : 'That move did not work.'), res.ok ? 'success' : 'error');
        if (res.ok && window.htmx) window.htmx.ajax('GET', window.location.href, { target: '#diary-grid', swap: 'innerHTML' });
      });
    }).catch(function () { toast('No connection. Check your internet and try again.', 'error'); });
  });

  // Mobile menu toggle.
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-toggle]');
    if (!btn) return;
    var target = document.getElementById(btn.getAttribute('data-toggle'));
    if (target) {
      target.classList.toggle('hidden');
      btn.setAttribute('aria-expanded', target.classList.contains('hidden') ? 'false' : 'true');
    }
  });
})();
