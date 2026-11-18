/**
 * js/portal-nav.js
 * Sidebar navigation without a full reload for portal.php.
 *
 * Protocol (matches portal.php):
 *   request  : X-Requested-With: fetch
 *   response : fragment only, with headers
 *              X-SSC-Fragment: 1
 *              X-SSC-Title:    rawurlencoded page title
 *              X-SSC-Slug:     rawurlencoded current page slug
 *
 * Load ONCE, after the sidebar (e.g. in includes/footer.php):
 *   <script src="js/portal-nav.js" defer></script>
 */
(function () {
  'use strict';

  if (window.__sscPortalNav) return; // never bind twice
  window.__sscPortalNav = true;

  var TITLE_SUFFIX = '';                       // e.g. ' | SSC Portal' (match header.php)
  var SIDEBAR = '#sscSidebar';
  var MAIN = 'main.ssc-content';
  var TITLE_EL = '[data-ssc-page-title]';      // optional: topbar heading
  var LINK = 'a.ssc-sidebar__link, a.ssc-sidebar__brand';
  var ACTIVE = 'is-active';

  var sidebar = document.querySelector(SIDEBAR);
  var main = document.querySelector(MAIN);
  if (!sidebar || !main) {
    console.warn('[portal-nav] sidebar or main not found:', SIDEBAR, MAIN);
    return;
  }

  var controller = null;

  function pageOf(href) {
    try {
      var u = new URL(href, location.href);
      if (!/portal\.php$/.test(u.pathname)) return null;
      return u.searchParams.get('page');
    } catch (e) { return null; }
  }

  function setActive(slug) {
    sidebar.querySelectorAll('a.ssc-sidebar__link').forEach(function (a) {
      var on = pageOf(a.href) === slug;
      a.classList.toggle(ACTIVE, on);
      if (on) a.setAttribute('aria-current', 'page');
      else a.removeAttribute('aria-current');
    });
  }

  function runScripts(container) {
    container.querySelectorAll('script').forEach(function (old) {
      var s = document.createElement('script');
      Array.prototype.forEach.call(old.attributes, function (at) {
        s.setAttribute(at.name, at.value);
      });
      s.textContent = old.textContent;
      old.replaceWith(s);
    });
  }

  function decode(v) {
    try { return decodeURIComponent(v || ''); } catch (e) { return v || ''; }
  }

  function load(url, push) {
    if (controller) controller.abort();
    controller = new AbortController();

    main.setAttribute('aria-busy', 'true');
    main.style.opacity = '0.55';

    fetch(url, {
      signal: controller.signal,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch' }
    })
      .then(function (res) {
        // Guard redirected (expired session) or not a fragment -> real navigation
        if (res.redirected || res.headers.get('X-SSC-Fragment') !== '1') {
          location.href = url;
          return null;
        }
        var title = decode(res.headers.get('X-SSC-Title'));
        var slug = decode(res.headers.get('X-SSC-Slug')) || pageOf(url);
        return res.text().then(function (html) {
          return { html: html, title: title, slug: slug };
        });
      })
      .then(function (r) {
        if (!r) return;

        main.innerHTML = r.html;
        runScripts(main);

        if (r.title) {
          document.title = r.title + TITLE_SUFFIX;
          var h = document.querySelector(TITLE_EL);
          if (h) h.textContent = r.title;
        }
        setActive(r.slug);
        if (push) history.pushState({ ssc: 1 }, '', url);
        window.scrollTo(0, 0);

        document.dispatchEvent(new CustomEvent('ssc:page-loaded', {
          detail: { url: url, slug: r.slug }
        }));
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
        location.href = url; // any failure -> normal navigation
      })
      .finally(function () {
        main.removeAttribute('aria-busy');
        main.style.opacity = '';
      });
  }

  // Capture phase so other sidebar scripts can't swallow the click first
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest(LINK);
    if (!a || !sidebar.contains(a)) return;
    if (e.defaultPrevented) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
    if (a.target === '_blank' || a.hasAttribute('download')) return;

    var slug = pageOf(a.href);
    if (!slug) return; // logout etc. -> normal navigation

    e.preventDefault();
    if (new URL(a.href, location.href).href === location.href) return;
    load(a.href, true);
  }, true);

  window.addEventListener('popstate', function () {
    load(location.href, false);
  });

  history.replaceState({ ssc: 1 }, '', location.href);
  console.info('[portal-nav] ready');
})();