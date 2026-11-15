(function () {
    'use strict';

    var page = document.getElementById('sscUsrPage');
    if (!page || page.dataset.ready) return;
    page.dataset.ready = '1';

    var endpoint = page.dataset.endpoint;
    var csrf = page.dataset.csrf;
    var $ = function (id) { return document.getElementById(id); };

    var el = {
        body: $('sscUsrBody'), empty: $('sscUsrEmpty'), alert: $('sscUsrAlert'),
        secret: $('sscUsrSecret'), secretText: $('sscUsrSecretText'), secretPw: $('sscUsrSecretPw'),
        modal: $('sscUsrModal'), form: $('sscUsrForm'), error: $('sscUsrError'), save: $('sscUsrSave'),
        officerId: $('sscUsrOfficerId'), officer: $('sscUsrOfficer'),
        results: $('sscUsrResults'), picked: $('sscUsrPicked'),
        role: $('sscUsrRole'), password: $('sscUsrPassword'), show: $('sscUsrShow')
    };

    /* ---------- helpers ---------- */

    // DOM is built with textContent only, so names from the database can never inject HTML.
    function h(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') node.className = attrs[k];
            else if (k === 'text') node.textContent = attrs[k];
            else if (k.indexOf('on') === 0) node.addEventListener(k.slice(2), attrs[k]);
            else node.setAttribute(k, attrs[k]);
        });
        (children || []).forEach(function (c) { if (c) node.appendChild(c); });
        return node;
    }

    function api(action, opts) {
        opts = opts || {};
        var url = endpoint + '?action=' + encodeURIComponent(action);
        if (opts.params) {
            Object.keys(opts.params).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(opts.params[k]); });
        }
        var init = { credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } };
        if (opts.body) { init.method = 'POST'; init.body = opts.body; }
        return fetch(url, init).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; });
        });
    }

    function notify(message, isError) {
        el.alert.textContent = message;
        el.alert.classList.toggle('is-error', !!isError);
        el.alert.hidden = false;
        clearTimeout(notify.t);
        notify.t = setTimeout(function () { el.alert.hidden = true; }, 5000);
    }

    function showError(msg) { el.error.textContent = msg; el.error.hidden = !msg; }

    var STATUS = { active: ['Active', 'success'], inactive: ['Inactive', 'warning'], suspended: ['Suspended', 'danger'] };

    /* ---------- list ---------- */

    function load() {
        api('list').then(function (res) {
            if (!res.ok) { notify(res.error || 'Could not load accounts.', true); return; }
            el.body.textContent = '';
            el.empty.hidden = res.data.length > 0;
            res.data.forEach(function (u) {
                var st = STATUS[u.status] || STATUS.inactive;
                el.body.appendChild(h('tr', {}, [
                    h('td', { class: 'ssc-usr-cell-person' }, [
                        h('div', { class: 'ssc-usr-name', text: u.full_name || 'Unknown person' }),
                        h('div', { class: 'ssc-usr-meta', text: u.person_ref || '' })
                    ]),
                    h('td', { 'data-label': 'Position and term', text: (u.position_name || 'No position') + (u.term_name ? ', ' + u.term_name : '') }),
                    h('td', { 'data-label': 'Role', text: u.role_name || 'No role' }),
                    h('td', { 'data-label': 'Status' }, [h('span', { class: 'ssc-usr-badge ssc-usr-badge-' + st[1], text: st[0] })]),
                    h('td', { 'data-label': 'Last sign-in', text: u.last_login_at || 'Never' })
                ]));
            });
        });
    }

    /* ---------- modal ---------- */

    function clearPick() {
        el.officerId.value = '';
        el.picked.hidden = true;
        el.picked.textContent = '';
    }

    function openModal() {
        el.form.reset();
        clearPick();
        showError('');
        el.results.hidden = true;
        el.password.type = 'password';
        el.modal.hidden = false;
        el.officer.focus();
    }

    function closeModal() { el.modal.hidden = true; }

    function generatePassword() {
        // Letters and digits without look-alikes (no 0/O, 1/l/I). Rejection sampling avoids modulo bias.
        var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        var limit = 256 - (256 % chars.length);
        var out = '';
        while (out.length < 12) {
            var buf = new Uint8Array(16);
            crypto.getRandomValues(buf);
            for (var i = 0; i < buf.length && out.length < 12; i++) {
                if (buf[i] < limit) out += chars[buf[i] % chars.length];
            }
        }
        return out;
    }

    var searchTimer;
    function searchOfficers() {
        clearTimeout(searchTimer);
        clearPick();
        var q = el.officer.value.trim();
        if (q.length < 2) { el.results.hidden = true; return; }
        searchTimer = setTimeout(function () {
            api('officers', { params: { q: q } }).then(function (res) {
                el.results.textContent = '';
                if (!res.ok || !res.data.length) {
                    el.results.appendChild(h('li', { class: 'ssc-usr-none', text: 'No active officers without an account match that.' }));
                } else {
                    res.data.forEach(function (o) {
                        var detail = (o.position_name || 'No position') + (o.term_name ? ', ' + o.term_name : '');
                        el.results.appendChild(h('li', {}, [
                            h('button', { type: 'button', onclick: function () { pick(o); } }, [
                                document.createTextNode(o.full_name + ' (' + o.person_ref + ')'),
                                h('span', { class: 'ssc-usr-meta', text: detail })
                            ])
                        ]));
                    });
                }
                el.results.hidden = false;
            });
        }, 250);
    }

    function pick(o) {
        el.officerId.value = o.officer_id;
        el.picked.textContent = o.full_name + ' (' + o.person_ref + ')';
        el.picked.hidden = false;
        el.results.hidden = true;
        el.officer.value = '';
    }

    function submitForm(e) {
        e.preventDefault();
        showError('');
        if (!el.officerId.value) { showError('Search and pick an officer.'); return; }
        if (!el.role.value) { showError('Choose a role.'); return; }
        if (el.password.value.length < 8) { showError('Password must be at least 8 characters.'); return; }

        var pw = el.password.value;
        el.save.disabled = true;
        api('create', { body: new FormData(el.form) }).then(function (res) {
            el.save.disabled = false;
            if (!res.ok) { showError(res.error || 'Could not create the account.'); return; }
            closeModal();
            el.secretText.textContent = 'Account created for ' + res.full_name + '. This password is shown once. Share it with them privately.';
            el.secretPw.textContent = pw;
            el.secret.hidden = false;
            load();
        });
    }

    /* ---------- wiring ---------- */

    $('sscUsrAdd').addEventListener('click', openModal);
    $('sscUsrClose').addEventListener('click', closeModal);
    $('sscUsrCancel').addEventListener('click', closeModal);
    el.modal.addEventListener('click', function (e) { if (e.target === el.modal) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !el.modal.hidden) closeModal(); });

    el.officer.addEventListener('input', searchOfficers);
    el.form.addEventListener('submit', submitForm);
    $('sscUsrGen').addEventListener('click', function () {
        el.password.value = generatePassword();
        el.password.type = 'text';
        el.show.checked = true;
    });
    el.show.addEventListener('change', function () { el.password.type = el.show.checked ? 'text' : 'password'; });

    $('sscUsrDismiss').addEventListener('click', function () { el.secret.hidden = true; el.secretPw.textContent = ''; });
    $('sscUsrCopy').addEventListener('click', function () {
        if (navigator.clipboard) {
            navigator.clipboard.writeText(el.secretPw.textContent).then(function () { notify('Password copied.', false); });
        }
    });

    api('roles').then(function (res) {
        el.role.textContent = '';
        el.role.appendChild(h('option', { value: '', text: 'Choose a role' }));
        (res.data || []).forEach(function (r) { el.role.appendChild(h('option', { value: r.role_id, text: r.role_name })); });
    });
    load();
})();