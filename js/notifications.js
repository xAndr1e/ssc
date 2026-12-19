/**
 * js/notifications.js
 * Notification panel that opens BESIDE the sidebar (no page change).
 *
 * - Bell item: <button id="sscNotifBtn"> rendered by includes/sidebar.php (portal-nav.js ignores buttons).
 * - Panel:     #sscNotifPanel from views/notifications.php, positioned from the sidebar's real right edge.
 * - Data:      controllers/NotificationController.php (JSON). All text is inserted with textContent,
 *              so a notification message can never inject HTML or JavaScript.
 * - Refresh:   the unread count is polled every 45 s while the tab is visible (no websockets, no libraries).
 *
 * Load ONCE, after portal-nav.js (includes/footer.php).
 */
(function () {
  'use strict';

  var btn = document.getElementById('sscNotifBtn');
  var panel = document.getElementById('sscNotifPanel');
  if (!btn || !panel || window.__sscNotif) return;
  window.__sscNotif = true;

  var ENDPOINT = panel.dataset.endpoint;
  var CSRF = panel.dataset.csrf;
  var POLL_MS = 45000;
  var EDGE = 140; // px from the bottom that triggers loading more

  var sidebar = document.getElementById('sscSidebar');
  var overlay = document.getElementById('sscSidebarOverlay');
  var backdrop = document.getElementById('sscNotifBackdrop');
  var badge = document.getElementById('sscNotifBadge');
  var dot = document.getElementById('sscNotifDot');
  var body = document.getElementById('sscNotifBody');
  var list = document.getElementById('sscNotifList');
  var stateBox = document.getElementById('sscNotifState');
  var stateTitle = document.getElementById('sscNotifStateTitle');
  var stateText = document.getElementById('sscNotifStateText');
  var retry = document.getElementById('sscNotifRetry');
  var loading = document.getElementById('sscNotifLoading');
  var notice = document.getElementById('sscNotifNotice');
  var count = document.getElementById('sscNotifCount');
  var markAll = document.getElementById('sscNotifMarkAll');
  var closeBtn = document.getElementById('sscNotifClose');
  var pills = Array.prototype.slice.call(panel.querySelectorAll('[data-filter]'));
  var mobileMQ = window.matchMedia('(max-width: 991px)');

  var MODULES = {
    permits: 'fa-file-signature',
    concerns: 'fa-comments',
    documents: 'fa-folder-open',
    tasks: 'fa-list-check',
    duty: 'fa-user-clock',
    events: 'fa-calendar-days',
    announcements: 'fa-bullhorn'
  };
  var GROUPS = { today: 'Today', yesterday: 'Yesterday', week: 'This Week', earlier: 'Earlier' };
  var EMPTY = {
    all: ['No notifications yet', 'Updates about your records, tasks and duties will appear here.'],
    unread: ['You are all caught up', 'There are no unread notifications.'],
    read: ['No read notifications', 'Notifications you have opened will appear here.']
  };

  var state = {
    open: false,
    filter: 'all',
    items: [],
    hasMore: false,
    loading: false,
    seq: 0,
    unread: parseInt(badge ? badge.dataset.count : '0', 10) || 0,
    pollTimer: null,
    noticeTimer: null
  };

  /* ---------- Request helper: always resolves with {ok, data|error, status} ---------- */

  function request(action, opts) {
    opts = opts || {};
    var url = ENDPOINT + '?action=' + encodeURIComponent(action);
    var init = { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } };
    if (opts.params) url += '&' + new URLSearchParams(opts.params).toString();
    if (opts.body) {
      init.method = 'POST';
      init.body = opts.body;
      init.headers['X-CSRF-Token'] = CSRF;
    }
    return fetch(url, init)
      .then(function (res) {
        return res.json()
          .catch(function () { return { ok: false, error: 'Unexpected server response.' }; })
          .then(function (j) { j.status = res.status; return j; });
      })
      .catch(function () {
        return { ok: false, error: 'Network error. Check your connection and try again.', status: 0 };
      });
  }

  function form(fields) {
    var fd = new FormData();
    Object.keys(fields || {}).forEach(function (k) { fd.append(k, fields[k]); });
    return fd;
  }

  /* ---------- Badge / counters ---------- */

  function setBadge(n) {
    n = Math.max(0, Number(n) || 0);
    state.unread = n;
    var text = n > 99 ? '99+' : String(n);
    if (badge) { badge.textContent = text; badge.hidden = n === 0; }
    if (dot) dot.hidden = n === 0;
    count.textContent = text;
    count.hidden = n === 0;
    markAll.hidden = n === 0;
    btn.setAttribute('aria-label', 'Notifications' + (n > 0 ? ', ' + n + ' unread' : ''));
  }

  /* ---------- Position: beside the sidebar, never over it ---------- */

  function position() {
    var left = 0;
    if (!mobileMQ.matches && sidebar) left = Math.round(sidebar.getBoundingClientRect().right);
    document.documentElement.style.setProperty('--ssc-notif-left', left + 'px');
  }

  if (window.ResizeObserver && sidebar) {
    new ResizeObserver(function () { if (state.open) position(); }).observe(sidebar);
  }
  window.addEventListener('resize', function () { if (state.open) position(); });

  /* ---------- Open / close ---------- */

  function open() {
    if (state.open) return;
    // On mobile the sidebar is an off-canvas drawer: close it so the panel is usable.
    if (mobileMQ.matches) {
      document.documentElement.classList.remove('ssc-sidebar-open');
      if (overlay) overlay.hidden = true;
    }
    state.open = true;
    position();
    panel.classList.add('is-open');
    panel.setAttribute('aria-hidden', 'false');
    backdrop.hidden = false;
    btn.classList.add('is-panel-open');
    btn.setAttribute('aria-expanded', 'true');
    loadList(true, false);
    setTimeout(function () { closeBtn.focus({ preventScroll: true }); }, 60);
  }

  function close(returnFocus) {
    if (!state.open) return;
    state.open = false;
    panel.classList.remove('is-open');
    panel.setAttribute('aria-hidden', 'true');
    backdrop.hidden = true;
    btn.classList.remove('is-panel-open');
    btn.setAttribute('aria-expanded', 'false');
    if (returnFocus) btn.focus({ preventScroll: true });
  }

  btn.addEventListener('click', function () { state.open ? close(true) : open(); });
  closeBtn.addEventListener('click', function () { close(true); });

  // Click anywhere outside the panel (page, backdrop, other sidebar items, topbar) closes it.
  document.addEventListener('click', function (e) {
    if (!state.open) return;
    if (btn.contains(e.target) || panel.contains(e.target)) return;
    close(false);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && state.open) close(true);
  });

  /* ---------- Rendering ---------- */

  function relTime(item) {
    var s = item.age + Math.floor((Date.now() - item.at) / 1000);
    if (s < 60) return 'Just now';
    if (s < 3600) return Math.floor(s / 60) + 'm ago';
    if (s < 86400) return Math.floor(s / 3600) + 'h ago';
    if (s < 7 * 86400) return Math.floor(s / 86400) + 'd ago';
    return item.created_label;
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  function buildItem(it) {
    var li = el('li', 'ssc-notif-row');
    var b = el('button', 'ssc-notif-item' + (it.is_read ? '' : ' is-unread'));
    b.type = 'button';
    b.dataset.id = String(it.id);

    var icon = el('span', 'ssc-notif-item__icon');
    var i = el('i', 'fa-solid ' + (MODULES[it.module] || 'fa-bell'));
    i.setAttribute('aria-hidden', 'true');
    icon.appendChild(i);

    var text = el('span', 'ssc-notif-item__text');
    text.appendChild(el('span', 'ssc-notif-item__title', it.title));
    text.appendChild(el('span', 'ssc-notif-item__msg', it.message));
    text.appendChild(el('span', 'ssc-notif-item__meta', it.module_label + ' \u00B7 ' + relTime(it)));

    b.appendChild(icon);
    b.appendChild(text);
    if (!it.is_read) {
      var d = el('span', 'ssc-notif-item__dot');
      d.setAttribute('aria-label', 'Unread');
      b.appendChild(d);
    }
    li.appendChild(b);
    return li;
  }

  function showState(title, message, withRetry) {
    stateTitle.textContent = title;
    stateText.textContent = message;
    retry.hidden = !withRetry;
    stateBox.hidden = false;
  }

  function render() {
    list.textContent = '';
    stateBox.hidden = true;

    if (!state.items.length) {
      if (!state.loading) showState(EMPTY[state.filter][0], EMPTY[state.filter][1], false);
      return;
    }
    var frag = document.createDocumentFragment();
    var last = '';
    state.items.forEach(function (it) {
      if (it.group !== last) {
        last = it.group;
        frag.appendChild(el('li', 'ssc-notif-group', GROUPS[it.group] || 'Earlier'));
      }
      frag.appendChild(buildItem(it));
    });
    list.appendChild(frag);
  }

  function showNotice(message) {
    notice.textContent = message;
    notice.hidden = false;
    clearTimeout(state.noticeTimer);
    state.noticeTimer = setTimeout(function () { notice.hidden = true; }, 6000);
  }

  /* ---------- Loading ---------- */

  function loadList(reset, silent) {
    if (state.loading && !reset) return;
    var seq = ++state.seq;
    state.loading = true;
    if (reset && !silent) {
      state.items = [];
      state.hasMore = false;
      render();
      loading.hidden = false;
    } else if (!reset) {
      loading.hidden = false;
    }

    var before = !reset && state.items.length ? state.items[state.items.length - 1].id : 0;
    request('list', { params: { filter: state.filter, before: before } }).then(function (res) {
      if (seq !== state.seq) return; // a newer request replaced this one
      state.loading = false;
      loading.hidden = true;

      if (!res.ok) {
        if (res.status === 401) { stopPolling(); }
        if (reset) {
          state.items = [];
          list.textContent = '';
          showState('Notifications could not be loaded', res.error || 'Please try again.', true);
        } else {
          showNotice(res.error || 'Could not load more notifications.');
        }
        return;
      }

      var now = Date.now();
      var fresh = res.data.items.map(function (it) { it.age = it.age_seconds; it.at = now; return it; });
      state.items = reset ? fresh : state.items.concat(fresh);
      state.hasMore = !!res.data.has_more;
      setBadge(res.data.unread);
      render();
      fillIfShort();
    });
  }

  // If the first page does not fill the panel, keep loading so the scroll trigger can work.
  function fillIfShort() {
    if (state.open && state.hasMore && !state.loading && body.scrollHeight <= body.clientHeight + 4) {
      loadList(false, false);
    }
  }

  body.addEventListener('scroll', function () {
    if (state.hasMore && !state.loading && body.scrollTop + body.clientHeight >= body.scrollHeight - EDGE) {
      loadList(false, false);
    }
  }, { passive: true });

  retry.addEventListener('click', function () { loadList(true, false); });

  /* ---------- Filters ---------- */

  pills.forEach(function (p) {
    p.addEventListener('click', function () {
      if (state.filter === p.dataset.filter) return;
      state.filter = p.dataset.filter;
      pills.forEach(function (x) {
        var on = x === p;
        x.classList.toggle('is-active', on);
        x.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      body.scrollTop = 0;
      loadList(true, false);
    });
  });

  /* ---------- Open one notification: mark read, then go to the record if allowed ---------- */

  function navigate(url) {
    if (window.sscPortalNav && typeof window.sscPortalNav.go === 'function') {
      window.sscPortalNav.go(url);
    } else {
      location.href = url;
    }
  }

  list.addEventListener('click', function (e) {
    var b = e.target.closest('.ssc-notif-item');
    if (!b || b.classList.contains('is-busy')) return;
    var id = Number(b.dataset.id);
    var item = state.items.filter(function (x) { return x.id === id; })[0];
    if (!item) return;

    b.classList.add('is-busy');
    request('open', { body: form({ id: id }) }).then(function (res) {
      b.classList.remove('is-busy');
      if (!res.ok) {
        if (res.status === 401) { stopPolling(); }
        showNotice(res.error || 'Could not open this notification.');
        return;
      }
      item.is_read = true;
      setBadge(res.data.unread);
      b.classList.remove('is-unread');
      var d = b.querySelector('.ssc-notif-item__dot');
      if (d) d.remove();

      if (res.data.available && res.data.url) {
        close(false);
        navigate(res.data.url);
      } else {
        showNotice(res.data.message || 'This record is no longer available.');
      }
    });
  });

  markAll.addEventListener('click', function () {
    markAll.disabled = true;
    request('read_all', { body: form({}) }).then(function (res) {
      markAll.disabled = false;
      if (!res.ok) { showNotice(res.error || 'Could not mark notifications as read.'); return; }
      state.items.forEach(function (it) { it.is_read = true; });
      setBadge(res.data.unread);
      render();
    });
  });

  /* ---------- Polling (count only; the list refreshes only when it is open and at the top) ---------- */

  function poll() {
    if (document.visibilityState !== 'visible') return;
    request('count').then(function (res) {
      if (!res.ok) { if (res.status === 401) stopPolling(); return; }
      var changed = res.data.unread !== state.unread;
      setBadge(res.data.unread);
      if (changed && state.open && !state.loading && body.scrollTop <= 8) loadList(true, true);
    });
  }

  function startPolling() { stopPolling(); state.pollTimer = setInterval(poll, POLL_MS); }
  function stopPolling() { if (state.pollTimer) { clearInterval(state.pollTimer); state.pollTimer = null; } }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') poll();
  });
  document.addEventListener('ssc:page-loaded', poll);

  setBadge(state.unread);
  startPolling();
})();