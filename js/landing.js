(function () {
    var root   = document.querySelector('.lp');
    var header = document.getElementById('lp-header');
    var toggle = document.getElementById('lp-nav-toggle');
    var links  = document.getElementById('lp-nav-links');
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (!root || !header || !toggle || !links) return;

    function isOpen() {
        return header.classList.contains('lp-header--open');
    }

    function setOpen(open) {
        header.classList.toggle('lp-header--open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    toggle.addEventListener('click', function () {
        setOpen(!isOpen());
    });

    /* Close after choosing a link */
    links.addEventListener('click', function (ev) {
        if (ev.target.closest('a')) setOpen(false);
    });

    /* Close when tapping anywhere outside the header */
    document.addEventListener('click', function (ev) {
        if (isOpen() && !header.contains(ev.target)) setOpen(false);
    });

    /* Close with the Escape key */
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && isOpen()) {
            setOpen(false);
            toggle.focus();
        }
    });

    /* Reset when the layout switches back to desktop */
    window.addEventListener('resize', function () {
        if (window.innerWidth > 960) setOpen(false);
    });

    /* Smooth in-page scrolling, scoped to this page only */
    root.addEventListener('click', function (ev) {
        var a = ev.target.closest('a[href^="#"]');
        if (!a || a.getAttribute('href') === '#') return;
        var target = document.querySelector(a.getAttribute('href'));
        if (!target) return;
        ev.preventDefault();
        target.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
    });
})();