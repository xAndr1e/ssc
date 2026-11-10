(function () {
        var root   = document.querySelector('.lp');
        var header = document.getElementById('lp-header');
        var toggle = document.getElementById('lp-nav-toggle');
        var links  = document.getElementById('lp-nav-links');
        var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function setOpen(open) {
            header.classList.toggle('lp-header--open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        toggle.addEventListener('click', function () {
            setOpen(!header.classList.contains('lp-header--open'));
        });

        links.addEventListener('click', function (ev) {
            if (ev.target.closest('a')) setOpen(false);
        });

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