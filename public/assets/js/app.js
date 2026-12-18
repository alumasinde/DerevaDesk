// DerevaDesk client glue: toasts, loading indicators, HTMX error messages and confirm dialogs.
(function () {
  'use strict';

  var MAX_TOASTS = 3;

  function toast(message, type) {
    var area = document.getElementById('toasts');
    if (!area || !message) return;
    // Keep at most MAX_TOASTS; drop the oldest when a new one arrives.
    while (area.children.length >= MAX_TOASTS) area.firstElementChild.remove();
    var el = document.createElement('div');
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.className = 'dd-toast pointer-events-auto flex items-start gap-3 rounded-card px-4 py-3 shadow-lg text-sm font-medium max-w-sm ' +
      (type === 'error' ? 'bg-danger-700 text-white' : type === 'warning' ? 'bg-lane-400 text-asphalt-900' : 'bg-asphalt-800 text-white');
    var text = document.createElement('span');
    text.className = 'min-w-0 break-words';
    text.textContent = message;
    var close = document.createElement('button');
    close.type = 'button';
    close.className = '-mr-1 -mt-0.5 shrink-0 rounded p-0.5 opacity-70 hover:opacity-100 focus-visible:outline-white';
    close.setAttribute('aria-label', 'Dismiss');
    close.innerHTML = '<svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    close.addEventListener('click', function () { dismiss(el); });
    el.appendChild(text);
    el.appendChild(close);
    area.appendChild(el);
    requestAnimationFrame(function () { el.classList.add('dd-toast-in'); });
    setTimeout(function () { dismiss(el); }, type === 'error' ? 8000 : 4500);
  }
  function dismiss(el) {
    if (!el.isConnected) return;
    el.classList.remove('dd-toast-in');
    el.classList.add('dd-toast-out');
    setTimeout(function () { el.remove(); }, 260);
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

  // Loading indicators. Boosted swaps (whole-page navigation) run the top progress bar
  // and, if they take a moment, a circular spinner. Fragment swaps (a table, a dashboard
  // block, the diary grid) put a spinner on the container being replaced.
  var progressTimer = null;
  var loaderTimer = null;
  var failsafeTimer = null;
  var pagePending = 0;

  // Re-queried every time: a boosted swap replaces <body> and these elements with it.
  function progressEl() { return document.getElementById('page-progress'); }
  function loaderEl() { return document.getElementById('page-loader'); }

  function progressStart() {
    var bar = progressEl();
    if (!bar) return;
    bar.classList.add('dd-active');
    bar.style.width = '12%';
    clearTimeout(progressTimer);
    progressTimer = setTimeout(function () { bar.style.width = '70%'; }, 120);
    clearTimeout(loaderTimer);
    // Only a genuinely slow request earns the full-screen loader: under ~800ms
    // the top bar alone carries the feedback and the page stays readable.
    loaderTimer = setTimeout(function () {
      var loader = loaderEl();
      if (loader && pagePending > 0) loader.classList.add('dd-active');
    }, 800);
    // Failsafe: if a request never settles (cancelled nav, edge cases), the
    // chrome must come down on its own instead of hanging until a refresh.
    clearTimeout(failsafeTimer);
    failsafeTimer = setTimeout(resetIndicators, 15000);
  }
  function progressDone() {
    if (pagePending > 0) return;
    var bar = progressEl();
    var loader = loaderEl();
    clearTimeout(progressTimer);
    clearTimeout(loaderTimer);
    clearTimeout(failsafeTimer);
    if (bar) {
      bar.style.width = '100%';
      setTimeout(function () {
        bar.classList.remove('dd-active');
        bar.style.width = '0';
      }, 200);
    }
    if (loader) loader.classList.remove('dd-active');
  }
  function resetIndicators() {
    pagePending = 0;
    clearTimeout(progressTimer);
    clearTimeout(loaderTimer);
    clearTimeout(failsafeTimer);
    var bar = progressEl();
    var loader = loaderEl();
    if (bar) { bar.classList.remove('dd-active'); bar.style.width = '0'; }
    if (loader) loader.classList.remove('dd-active');
  }

  function swapTarget(e) {
    var t = e.detail && e.detail.target;
    return t && t.nodeType === 1 ? t : null;
  }

  function isPageSwap(e) {
    var d = e.detail || {};
    // HX-Location replies (post-save redirects) reload <body> without being boosted.
    return d.boosted || swapTarget(e) === document.body;
  }

  document.addEventListener('htmx:beforeRequest', function (e) {
    if (isPageSwap(e)) {
      pagePending++;
      progressStart();
      return;
    }
    var t = swapTarget(e);
    if (t && t.id && t.id !== 'toasts') t.classList.add('dd-loading');
  });
  function settleRequest(e) {
    if (isPageSwap(e)) {
      pagePending = Math.max(0, pagePending - 1);
      progressDone();
      return;
    }
    var t = swapTarget(e);
    if (t) t.classList.remove('dd-loading');
  }
  document.addEventListener('htmx:afterRequest', settleRequest);
  // Safety net: error and abort events also settle, so the bar never sticks.
  ['htmx:responseError', 'htmx:sendError', 'htmx:timeout', 'htmx:abort'].forEach(function (name) {
    document.addEventListener(name, settleRequest);
  });

  // History handling. htmx snapshots the page into its cache at htmx:beforeOnLoad,
  // while the loader is still visible: strip our state classes so the snapshot is
  // clean, and reset again on restore in case an older snapshot carried them.
  document.addEventListener('htmx:beforeHistorySave', function (e) {
    var root = (e.detail && e.detail.historyElt) || document.body;
    root.querySelectorAll('.dd-loading, .btn-loading').forEach(function (n) {
      n.classList.remove('dd-loading', 'btn-loading');
    });
    var bar = root.querySelector('#page-progress');
    var loader = root.querySelector('#page-loader');
    if (bar) { bar.classList.remove('dd-active'); bar.style.width = '0'; }
    if (loader) loader.classList.remove('dd-active');
  });
  ['htmx:historyRestore', 'htmx:historyCacheMissLoad', 'htmx:historyCacheMissLoadError'].forEach(function (name) {
    document.addEventListener(name, resetIndicators);
  });
  // A history cache miss fetches the page with a raw XHR (no htmx:beforeRequest):
  // start the bar here and let the MissLoad handlers above settle it.
  document.addEventListener('htmx:historyCacheMiss', function () {
    pagePending++;
    progressStart();
  });
  // A boosted swap ends by replacing <body> content: guaranteed cleanup even if
  // htmx:afterRequest was fired on a now-detached element and never reached us.
  document.addEventListener('htmx:afterSwap', function (e) {
    if (e.detail && e.detail.target === document.body) {
      pagePending = 0;
      progressDone();
    }
  });

  // Double-submit protection for plain (non-HTMX) forms like log out: once the
  // browser starts the real POST, freeze its buttons so a second click cannot
  // fire another one. Boosted and hx-* forms are AJAX, so they are skipped:
  // their .btn-loading spinner and the htmx-request class cover feedback there.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.getAttribute('hx-boost') !== 'false') return;
    setTimeout(function () {
      form.querySelectorAll('button[type="submit"], button:not([type])').forEach(function (b) { b.disabled = true; b.classList.add('opacity-60'); });
    }, 0);
  }, true);

  // Auto-dismissing banners: [data-dismiss-after="ms"] fades then collapses away.
  // Arms on first paint and again after each boosted swap.
  function armDismiss(root) {
    (root || document).querySelectorAll('[data-dismiss-after]').forEach(function (el) {
      if (el.dataset.dismissArmed) return;
      el.dataset.dismissArmed = '1';
      setTimeout(function () {
        el.style.maxHeight = el.offsetHeight + 'px';
        requestAnimationFrame(function () { el.classList.add('dd-collapse'); });
        setTimeout(function () { el.remove(); }, 500);
      }, parseInt(el.getAttribute('data-dismiss-after'), 10) || 4000);
    });
  }
  document.addEventListener('DOMContentLoaded', function () { armDismiss(); });
  document.addEventListener('htmx:afterSettle', function (e) { armDismiss(e.target); });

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
    // Public school page: "Apply for this course" pre-picks the course in the apply form.
    if (action === 'apply-course') {
      var course = document.getElementById('f-course_id');
      if (course) course.value = el.getAttribute('data-course');
    }
  });

  // M-Pesa settings: unticking "Use these details" needs no credentials, so the
  // Daraja fields are disabled and their required flags come off (remembered so
  // they go back on when the box is ticked again).
  var MPESA_FIELDS = ['f-mpesa_environment_id', 'f-mpesa_shortcode_type_id', 'f-shortcode', 'f-till_number', 'f-consumer_key', 'f-consumer_secret', 'f-passkey'];
  function applyMpesaToggle(box) {
    var off = !box.checked;
    MPESA_FIELDS.forEach(function (id) {
      var input = document.getElementById(id);
      if (!input) return;
      if (input.required) input.setAttribute('data-mpesa-req', '1');
      input.required = !off && input.getAttribute('data-mpesa-req') === '1';
      input.disabled = off;
    });
  }
  document.addEventListener('change', function (e) {
    if (e.target.closest && e.target.closest('[data-mpesa-toggle]')) applyMpesaToggle(e.target);
  });
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-mpesa-toggle] input[type=checkbox]').forEach(applyMpesaToggle);
  });

  // Public page settings: the swatch previews the brand colour as it is typed.
  document.addEventListener('input', function (e) {
    var swatch = document.getElementById('colour-swatch');
    if (swatch && e.target.id === 'f-primary_colour') swatch.style.background = e.target.value;
  });

  // Public page settings: palette swatches fill the brand colour field.
  document.addEventListener('click', function (e) {
    var pick = e.target.closest && e.target.closest('[data-colour-pick]');
    if (!pick) return;
    var colour = pick.getAttribute('data-colour-pick');
    var input = document.getElementById('f-primary_colour');
    var swatch = document.getElementById('colour-swatch');
    if (input) input.value = colour;
    if (swatch) swatch.style.background = colour;
    document.querySelectorAll('[data-colour-pick]').forEach(function (b) {
      var on = b === pick;
      b.classList.toggle('ring-2', on);
      b.classList.toggle('ring-offset-2', on);
      b.classList.toggle('ring-brand-600', on);
    });
  });

  // Public page photo carousel (public/_gallery.twig): arrows, dots, swipe, and a 6s
  // auto-advance that pauses on hover, on focus, in a hidden tab and for reduced motion.
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function carouselGo(wrap, index) {
    var track = wrap.querySelector('[data-carousel-track]');
    var count = track ? track.children.length : 0;
    if (!count) return;
    var i = ((index % count) + count) % count;
    track.style.transform = 'translateX(-' + i * 100 + '%)';
    Array.prototype.forEach.call(track.children, function (slide, n) {
      slide.setAttribute('aria-hidden', n === i ? 'false' : 'true');
    });
    wrap.querySelectorAll('[data-carousel-dot]').forEach(function (d, n) {
      d.setAttribute('aria-current', n === i ? 'true' : 'false');
      var dot = d.querySelector('.ps-carousel-dot');
      if (dot) dot.setAttribute('aria-current', n === i ? 'true' : 'false');
    });
    wrap._carouselIndex = i;
  }
  function carouselStep(wrap, dir) {
    carouselGo(wrap, (wrap._carouselIndex || 0) + dir);
  }
  document.addEventListener('click', function (e) {
    if (!e.target.closest) return;
    var dot = e.target.closest('[data-carousel-dot]');
    if (dot) {
      var host = dot.closest('[data-carousel]');
      if (host) carouselGo(host, parseInt(dot.getAttribute('data-carousel-dot'), 10) || 0);
      return;
    }
    var btn = e.target.closest('[data-carousel-prev],[data-carousel-next]');
    if (!btn) return;
    var wrap = btn.closest('[data-carousel]');
    if (wrap) carouselStep(wrap, btn.hasAttribute('data-carousel-next') ? 1 : -1);
  });
  function armCarousels(root) {
    (root || document).querySelectorAll('[data-carousel]').forEach(function (wrap) {
      if (wrap._carouselArmed) return;
      wrap._carouselArmed = true;
      carouselGo(wrap, 0);
      var track = wrap.querySelector('[data-carousel-track]');
      if (!track || track.children.length < 2) return;
      var timer = null;
      var held = false;
      function start() { if (!timer && !held && !reduceMotion && !document.hidden) timer = setInterval(function () { carouselStep(wrap, 1); }, 6000); }
      function stop() { if (timer) { clearInterval(timer); timer = null; } }
      wrap.addEventListener('mouseenter', function () { held = true; stop(); });
      wrap.addEventListener('mouseleave', function () { held = false; start(); });
      wrap.addEventListener('focusin', function () { held = true; stop(); });
      wrap.addEventListener('focusout', function () { held = false; start(); });
      document.addEventListener('visibilitychange', function () { if (document.hidden) stop(); else start(); });
      wrap.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowLeft') { carouselStep(wrap, -1); e.preventDefault(); }
        if (e.key === 'ArrowRight') { carouselStep(wrap, 1); e.preventDefault(); }
      });
      // Swipe on phones: a mostly sideways drag of 40px or more turns the slide.
      var x0 = null, y0 = null;
      wrap.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; stop(); }, { passive: true });
      wrap.addEventListener('touchend', function (e) {
        if (x0 === null) return;
        var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
        if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) carouselStep(wrap, dx < 0 ? 1 : -1);
        x0 = y0 = null;
        start();
      }, { passive: true });
      start();
    });
  }
  document.addEventListener('DOMContentLoaded', function () { armCarousels(); });
  document.addEventListener('htmx:afterSettle', function (e) { armCarousels(e.target); });

  // Apply page: the picked course's price, deposit and length show under the select.
  document.addEventListener('change', function (e) {
    if (e.target.id !== 'f-course_id') return;
    var box = document.querySelector('[data-course-summary]');
    if (!box) return;
    var opt = e.target.selectedOptions[0];
    box.classList.toggle('hidden', !(opt && opt.value));
    if (!opt || !opt.value) return;
    ['price', 'deposit', 'weeks', 'lessons'].forEach(function (k) {
      var cell = box.querySelector('[data-course-' + k + ']');
      if (!cell) return;
      var v = opt.getAttribute('data-' + k) || '';
      cell.textContent = v;
      var row = box.querySelector('[data-course-' + k + '-row]');
      if (row) row.classList.toggle('hidden', v === '');
    });
  });

  // Password show/hide toggles (components/field.twig password_toggle option).
  document.addEventListener('click', function (e) {
    var btn = e.target.closest && e.target.closest('[data-password-toggle]');
    if (!btn) return;
    var input = document.getElementById(btn.getAttribute('data-password-toggle'));
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    var icons = btn.querySelectorAll('svg');
    if (icons[0]) icons[0].classList.toggle('hidden', show);
    if (icons[1]) icons[1].classList.toggle('hidden', !show);
    input.focus();
  });
  document.addEventListener('htmx:afterSettle', function (e) { showFlashes(e.target); });

  // Tabs (components/tabs.twig inside a [data-tabs] group): click or arrow keys
  // switch which panel is visible. Panels are plain content, so switching is
  // instant and history/boosted pages keep working.
  function selectTab(tab) {
    var wrap = tab.closest('[data-tabs]');
    if (!wrap) return;
    wrap.querySelectorAll('[role="tab"][data-tab]').forEach(function (t) {
      var on = t === tab;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });
    wrap.querySelectorAll('[data-tab-panel]').forEach(function (p) {
      p.hidden = p.getAttribute('data-tab-panel') !== tab.getAttribute('data-tab');
    });
  }
  document.addEventListener('click', function (e) {
    var tab = e.target.closest && e.target.closest('[role="tab"][data-tab]');
    if (tab) selectTab(tab);
  });
  // On load, open the first tab that holds a validation error so a failed save
  // on a hidden panel still shows its message.
  function openErrorTabs(root) {
    (root || document).querySelectorAll('[data-tabs]').forEach(function (wrap) {
      var panels = wrap.querySelectorAll('[data-tab-panel]');
      for (var i = 0; i < panels.length; i++) {
        if (panels[i].querySelector('.text-danger-700')) {
          var tab = wrap.querySelector('[role="tab"][data-tab="' + panels[i].getAttribute('data-tab-panel') + '"]');
          if (tab) selectTab(tab);
          return;
        }
      }
    });
  }
  document.addEventListener('DOMContentLoaded', function () { openErrorTabs(); });
  document.addEventListener('htmx:afterSettle', function (e) { openErrorTabs(e.target); });
  document.addEventListener('keydown', function (e) {
    var keys = { ArrowLeft: -1, ArrowRight: 1, Home: 'first', End: 'last' };
    var dir = keys[e.key];
    if (dir === undefined) return;
    var tab = e.target.closest && e.target.closest('[role="tab"][data-tab]');
    if (!tab) return;
    var tabs = Array.prototype.slice.call(tab.closest('[data-tabs]').querySelectorAll('[role="tab"][data-tab]'));
    var next = dir === 'first' ? tabs[0] : dir === 'last' ? tabs[tabs.length - 1] : tabs[(tabs.indexOf(tab) + dir + tabs.length) % tabs.length];
    if (!next) return;
    e.preventDefault();
    next.focus();
    selectTab(next);
  });

  // Course form: keep the counted-lesson total in step with the per-type counts.
  document.addEventListener('input', function (e) {
    var field = e.target.closest && e.target.closest('[data-plan-count]');
    if (!field) return;
    var box = field.closest('#plan-fields');
    if (!box) return;
    var total = 0;
    box.querySelectorAll('[data-plan-count][data-counts-toward="1"]').forEach(function (el) {
      total += parseInt(el.value, 10) || 0;
    });
    box.querySelector('[data-plan-total]').textContent = String(total);
  });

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

  // Side menu groups: remember which ones are collapsed in the dd_navgroups cookie,
  // which the server reads to draw the next page the same way (like dd_nav).
  document.addEventListener('toggle', function (e) {
    var d = e.target;
    if (!(d instanceof HTMLDetailsElement) || !d.hasAttribute('data-nav-group')) return;
    var closed = [];
    document.querySelectorAll('details[data-nav-group]').forEach(function (g) {
      if (!g.open) closed.push(g.getAttribute('data-nav-group'));
    });
    document.cookie = 'dd_navgroups=' + closed.join(',') + '; path=/; max-age=31536000; samesite=lax' +
      (location.protocol === 'https:' ? '; secure' : '');
  }, true);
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
