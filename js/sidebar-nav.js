/**
 * sidebar-nav.js
 * Swaps only <main> when a sidebar link is clicked, so the header/sidebar
 * never reload. Works with portal.php?page=... without backend changes:
 * it fetches the full page, then copies just <main> out of the response.
 *
 * Assumptions (change the selectors below if yours differ):
 *   - sidebar:  <aside id="sidebar"> ... <a href="portal.php?page=officers"> ...
 *   - content:  <main id="main-content"> ... </main>
 *   - active link class: "active"
 */
(function () {
  'use strict';

  const SIDEBAR_SELECTOR = '#sidebar';
  const MAIN_SELECTOR = '#main-content';
  const LINK_SELECTOR = 'a[href*="page="]';
  const ACTIVE_CLASS = 'active';

  const sidebar = document.querySelector(SIDEBAR_SELECTOR);
  const main = document.querySelector(MAIN_SELECTOR);
  if (!sidebar || !main) return;

  let controller = null; // cancels a slow request if user clicks another link

  function setActive(url) {
    const target = new URL(url, location.href);
    sidebar.querySelectorAll(LINK_SELECTOR).forEach((a) => {
      const href = new URL(a.href, location.href);
      const isActive =
        href.pathname === target.pathname &&
        href.searchParams.get('page') === target.searchParams.get('page');
      a.classList.toggle(ACTIVE_CLASS, isActive);
    });
  }

  // innerHTML never runs <script> tags, so re-create them to make them run.
  function runScripts(container) {
    container.querySelectorAll('script').forEach((old) => {
      const fresh = document.createElement('script');
      [...old.attributes].forEach((attr) => fresh.setAttribute(attr.name, attr.value));
      fresh.textContent = old.textContent;
      old.replaceWith(fresh);
    });
  }

  async function load(url, push) {
    if (controller) controller.abort();
    controller = new AbortController();

    main.setAttribute('aria-busy', 'true');
    main.style.opacity = '0.5';

    try {
      const res = await fetch(url, {
        signal: controller.signal,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'fetch' },
      });

      // Session expired -> guard redirected to login; do a real navigation.
      if (res.redirected && !res.url.includes('portal.php')) {
        location.href = res.url;
        return;
      }
      if (!res.ok) throw new Error('HTTP ' + res.status);

      const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
      const newMain = doc.querySelector(MAIN_SELECTOR);
      if (!newMain) {
        location.href = url; // unexpected response, fall back to full load
        return;
      }

      main.innerHTML = newMain.innerHTML;
      document.title = doc.title || document.title;
      runScripts(main);

      if (push) history.pushState({ ssc: true }, '', url);
      setActive(url);
      main.scrollTop = 0;
      window.scrollTo(0, 0);

      document.dispatchEvent(new CustomEvent('ssc:page-loaded', { detail: { url } }));
    } catch (err) {
      if (err.name === 'AbortError') return;
      location.href = url; // any failure -> normal navigation
    } finally {
      main.removeAttribute('aria-busy');
      main.style.opacity = '';
    }
  }

  sidebar.addEventListener('click', (e) => {
    const a = e.target.closest(LINK_SELECTOR);
    if (!a) return;
    // Let ctrl/cmd-click, new tab, downloads, and external links behave normally
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
    if (a.target === '_blank' || a.hasAttribute('download')) return;
    const url = new URL(a.href, location.href);
    if (url.origin !== location.origin) return;
    if (url.href === location.href) { e.preventDefault(); return; }

    e.preventDefault();
    load(url.href, true);
  });

  // Back / forward buttons
  window.addEventListener('popstate', () => load(location.href, false));

  history.replaceState({ ssc: true }, '', location.href);
})();