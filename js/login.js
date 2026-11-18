(function () {
    // ---- Show / hide password ----
    document.querySelectorAll('[data-lgn-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-lgn-toggle'));
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.classList.toggle('lgn-field__toggle--visible', show);
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
    });

    // ---- Lockout countdown ----
    // login.php renders <span class="lgn-alert__countdown" data-seconds="N"> when the account is locked.
    var el = document.querySelector('.lgn-alert__countdown');
    if (!el) return;

    var seconds = parseInt(el.getAttribute('data-seconds'), 10);
    if (!seconds || seconds < 1) return;

    var end = Date.now() + seconds * 1000;   // wall-clock based, so background-tab throttling can't drift it
    var buttons = document.querySelectorAll('form button[type="submit"]');

    function setDisabled(state) {
        buttons.forEach(function (b) { b.disabled = state; });
    }
    function pad(n) { return (n < 10 ? '0' : '') + n; }

    var timer = setInterval(tick, 1000);

    function tick() {
        var left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
        if (left === 0) {
            clearInterval(timer);
            el.textContent = 'You can try again now.';
            setDisabled(false);
            return;
        }
        el.textContent = 'Try again in ' + pad(Math.floor(left / 60)) + ':' + pad(left % 60) + '.';
    }

    setDisabled(true);
    tick();
})();