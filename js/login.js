
(function () {
        document.querySelectorAll('[data-lgn-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-lgn-toggle'));
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.classList.toggle('lgn-field__toggle--visible', show);
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        });
    })();