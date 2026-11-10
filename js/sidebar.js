/* ==========================================================
   js/sidebar.js
   - Any element with [data-sidebar-toggle] (your header burger) toggles the sidebar
   - Desktop (>991px): collapse to icon-only, remembered in localStorage
   - Mobile  (<=991px): off-canvas drawer with overlay, Esc / overlay click closes
   - Collapsed mode: hover/focus on a link shows a tooltip with its name
   ========================================================== */
(function () {
    'use strict';

    var root     = document.documentElement;
    var sidebar  = document.getElementById('sscSidebar');
    var overlay  = document.getElementById('sscSidebarOverlay');
    var tooltip  = document.getElementById('sscSidebarTooltip');
    var STORAGE  = 'sscSidebarCollapsed';
    var mobileMQ = window.matchMedia('(max-width: 991px)');

    if (!sidebar) return;

    function isMobile() { return mobileMQ.matches; }
    function isCollapsed() { return root.classList.contains('ssc-sidebar-collapsed'); }

    /* ---------- Toggle ---------- */
    function openDrawer() {
        root.classList.add('ssc-sidebar-open');
        overlay.hidden = false;
    }

    function closeDrawer() {
        root.classList.remove('ssc-sidebar-open');
        overlay.hidden = true;
    }

    function toggleCollapsed() {
        var collapsed = root.classList.toggle('ssc-sidebar-collapsed');
        hideTooltip();
        try { localStorage.setItem(STORAGE, collapsed ? '1' : '0'); } catch (err) {}
    }

    function toggleSidebar() {
        if (isMobile()) {
            root.classList.contains('ssc-sidebar-open') ? closeDrawer() : openDrawer();
        } else {
            toggleCollapsed();
        }
    }

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-sidebar-toggle]')) {
            toggleSidebar();
        }
    });

    overlay.addEventListener('click', closeDrawer);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeDrawer();
    });

    /* Leaving mobile width: make sure the drawer state is reset */
    mobileMQ.addEventListener('change', function () {
        closeDrawer();
        hideTooltip();
    });

    /* Close drawer after choosing a page on mobile */
    sidebar.addEventListener('click', function (event) {
        if (isMobile() && event.target.closest('a.ssc-sidebar__link')) closeDrawer();
    });

    /* ---------- Tooltip (icon-only mode) ---------- */
    function showTooltip(link) {
        if (!tooltip || isMobile() || !isCollapsed()) return;

        var text = link.getAttribute('data-tooltip');
        if (!text) return;

        var rect = link.getBoundingClientRect();
        tooltip.textContent = text;
        tooltip.style.left = (rect.right + 10) + 'px';
        tooltip.style.top  = (rect.top + rect.height / 2) + 'px';
        tooltip.hidden = false;
    }

    function hideTooltip() {
        if (tooltip) tooltip.hidden = true;
    }

    sidebar.addEventListener('mouseover', function (event) {
        var link = event.target.closest('.ssc-sidebar__link');
        if (link) showTooltip(link);
    });

    sidebar.addEventListener('mouseout', function (event) {
        if (event.target.closest('.ssc-sidebar__link')) hideTooltip();
    });

    sidebar.addEventListener('focusin', function (event) {
        var link = event.target.closest('.ssc-sidebar__link');
        if (link) showTooltip(link);
    });

    sidebar.addEventListener('focusout', hideTooltip);

    var nav = sidebar.querySelector('.ssc-sidebar__nav');
    if (nav) nav.addEventListener('scroll', hideTooltip, { passive: true });
})();