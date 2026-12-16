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
  document.addEventListener('htmx:afterSettle', function (e) { showFlashes(e.target); });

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
