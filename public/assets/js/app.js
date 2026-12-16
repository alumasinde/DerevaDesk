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

  // Side menu. One toggle in the top bar: on wide screens it shrinks the menu to icons
  // (remembered in the dd_nav cookie, which the server reads to draw the page the same way);
  // on phones it opens the menu as a drawer over the page.
  var wide = window.matchMedia('(min-width: 1024px)');
  function shell() { return document.getElementById('app-shell'); }
  function drawerOpen() { var s = shell(); return !!(s && s.hasAttribute('data-nav-open')); }

  function syncToggle() {
    var s = shell();
    if (!s) return;
    var expanded = wide.matches ? s.getAttribute('data-nav') !== 'collapsed' : drawerOpen();
    document.querySelectorAll('[data-nav-toggle]').forEach(function (btn) {
      btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      btn.setAttribute('aria-label', wide.matches ? (expanded ? 'Shrink the menu' : 'Expand the menu') : (expanded ? 'Close menu' : 'Open menu'));
    });
  }

  function setCollapsed(collapsed) {
    var s = shell();
    if (!s) return;
    s.setAttribute('data-nav', collapsed ? 'collapsed' : 'expanded');
    document.cookie = 'dd_nav=' + (collapsed ? 'collapsed' : 'expanded') + '; path=/; max-age=31536000; samesite=lax' +
      (location.protocol === 'https:' ? '; secure' : '');
    syncToggle();
  }

  function setDrawer(open, focusBack) {
    var s = shell();
    if (!s) return;
    var content = s.querySelector('[data-shell-content]');
    if (open) {
      s.setAttribute('data-nav-open', '');
      document.documentElement.classList.add('overflow-hidden');
      if (content) content.setAttribute('inert', '');
      var first = s.querySelector('#side-nav [aria-current="page"]') || s.querySelector('#side-nav a');
      if (first) setTimeout(function () { first.focus(); }, 50);
    } else {
      s.removeAttribute('data-nav-open');
      document.documentElement.classList.remove('overflow-hidden');
      if (content) content.removeAttribute('inert');
      if (focusBack) { var btn = s.querySelector('[data-nav-toggle]'); if (btn) btn.focus(); }
    }
    syncToggle();
  }

  document.addEventListener('click', function (e) {
    if (!e.target.closest) return;
    if (e.target.closest('[data-nav-toggle]')) {
      if (wide.matches) setCollapsed(shell().getAttribute('data-nav') !== 'collapsed');
      else setDrawer(!drawerOpen(), false);
      return;
    }
    if (e.target.closest('[data-nav-close]')) { setDrawer(false, true); return; }
    // A menu link closes the drawer straight away; the boosted page swap follows.
    if (drawerOpen() && e.target.closest('#side-nav a')) setDrawer(false, false);

    // Close an open account menu when clicking anywhere else.
    document.querySelectorAll('details[data-menu][open]').forEach(function (d) {
      if (!d.contains(e.target)) d.removeAttribute('open');
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if (drawerOpen()) { setDrawer(false, true); return; }
    document.querySelectorAll('details[data-menu][open]').forEach(function (d) {
      d.removeAttribute('open');
      var summary = d.querySelector('summary');
      if (summary) summary.focus();
    });
  });
  // Turning a phone sideways past the breakpoint: drop the drawer state.
  wide.addEventListener('change', function () { if (wide.matches && drawerOpen()) setDrawer(false, false); syncToggle(); });
  document.addEventListener('DOMContentLoaded', syncToggle);
  // A boosted page swap redraws the shell from the server.
  document.addEventListener('htmx:afterSettle', function () {
    if (!drawerOpen()) document.documentElement.classList.remove('overflow-hidden');
    syncToggle();
  });
})();
