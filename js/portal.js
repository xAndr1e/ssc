/* ==========================================================
   js/portal-nav.js
   Loads sidebar pages into .ssc-content with fetch() instead of a
   full page reload. If anything goes wrong it falls back to a normal
   page load, so links keep working without JS too.
   ========================================================== */
(function () {
    'use strict';

    var content = document.querySelector('.ssc-content');
    var sidebar = document.getElementById('sscSidebar');
    if (!content || !sidebar || !window.fetch || !window.history.pushState) return;

    var titleEl = document.querySelector('.ssc-topbar__title');
    var SUFFIX  = ' | SSC Management Portal';
    var current = null; // AbortController of the request in flight

    function pageOf(url) {
        return new URL(url, window.location.href).searchParams.get('page') || 'dashboard';
    }

    function setActive(slug) {
        sidebar.querySelectorAll('.ssc-sidebar__link').forEach(function (link) {
            var isThis = link.href.indexOf('page=') !== -1 && pageOf(link.href) === slug;
            link.classList.toggle('is-active', isThis);
            if (isThis) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
    }

    /* innerHTML does not run <script> tags, so recreate them */
    function runScripts(container) {
        container.querySelectorAll('script').forEach(function (old) {
            var fresh = document.createElement('script');
            Array.prototype.forEach.call(old.attributes, function (attr) {
                fresh.setAttribute(attr.name, attr.value);
            });
            fresh.textContent = old.textContent;
            old.replaceWith(fresh);
        });
    }

    function load(url, push) {
        if (current) current.abort();
        current = new AbortController();
        content.classList.add('is-loading');

        fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'fetch' },
            signal: current.signal
        })
            .then(function (res) {
                /* Redirected (e.g. session expired -> login) or not our fragment: do a real load */
                if (res.redirected || res.headers.get('X-SSC-Fragment') !== '1') {
                    window.location.href = url;
                    return null;
                }
                var title = decodeURIComponent(res.headers.get('X-SSC-Title') || '');
                var slug  = decodeURIComponent(res.headers.get('X-SSC-Slug') || '');
                return res.text().then(function (html) {
                    return { html: html, title: title, slug: slug };
                });
            })
            .then(function (page) {
                if (!page) return;

                content.innerHTML = page.html;
                runScripts(content);

                if (titleEl) titleEl.textContent = page.title;
                document.title = page.title + SUFFIX;
                setActive(page.slug);

                if (push) window.history.pushState({ ssc: true }, '', url);

                window.scrollTo(0, 0);
                content.setAttribute('tabindex', '-1');
                content.focus({ preventScroll: true });
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return; // a newer click replaced this one
                window.location.href = url;                   // network problem: normal navigation
            })
            .finally(function () {
                content.classList.remove('is-loading');
            });
    }

    sidebar.addEventListener('click', function (event) {
        var link = event.target.closest('a.ssc-sidebar__link');

        if (!link || link.href.indexOf('page=') === -1) return;                 // e.g. Log out
        if (event.defaultPrevented || event.button !== 0) return;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return; // new tab etc.
        if (link.target && link.target !== '_self') return;

        event.preventDefault();

        if (pageOf(link.href) === pageOf(window.location.href)) return;        // already here
        load(link.href, true);
    });

    /* Browser back / forward */
    window.history.replaceState({ ssc: true }, '', window.location.href);
    window.addEventListener('popstate', function () {
        load(window.location.href, false);
    });
})();