// SSC login: password toggle, client-side validation, loading state
(() => {
  const form = document.getElementById('ssc-login-form');
  if (!form) return;
  const btn = form.querySelector('.ssc-login-submit');
  const label = btn.querySelector('.ssc-login-submit-label');
  const toggle = form.querySelector('.ssc-login-toggle');
  const email = form.elements.email;
  const password = form.elements.password;
  const alertBox = document.getElementById('ssc-login-alert');
  const idleText = label.textContent;

  toggle.addEventListener('click', () => {
    const show = password.type === 'password';
    password.type = show ? 'text' : 'password';
    toggle.classList.toggle('is-visible', show);
    toggle.setAttribute('aria-pressed', String(show));
    toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });

  const message = (el) => {
    if (el.validity.valueMissing) return el === email ? 'Email address is required.' : 'Password is required.';
    if (el.validity.typeMismatch) return 'Enter a valid email address.';
    return '';
  };
  const check = (el) => {
    const msg = message(el);
    document.getElementById(el.getAttribute('aria-describedby')).textContent = msg;
    el.setAttribute('aria-invalid', msg ? 'true' : 'false');
    return !msg;
  };
  [email, password].forEach((el) => el.addEventListener('input', () => { if (el.getAttribute('aria-invalid') === 'true') check(el); }));

  form.addEventListener('submit', (ev) => {
    const results = [email, password].map(check);
    const firstBad = [email, password][results.indexOf(false)];
    if (firstBad) { ev.preventDefault(); firstBad.focus(); return; }
    if (alertBox) alertBox.hidden = true;
    btn.classList.add('is-loading');
    btn.setAttribute('aria-busy', 'true');
    label.textContent = 'Signing in...';
  });

  // Reset if the user comes back via the browser's back button
  window.addEventListener('pageshow', (e) => {
    if (!e.persisted) return;
    btn.classList.remove('is-loading');
    btn.removeAttribute('aria-busy');
    label.textContent = idleText;
  });
})();
