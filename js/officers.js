(function () {
    'use strict';

    var page = document.getElementById('sscOffPage');
    if (!page || page.dataset.ready) return;
    page.dataset.ready = '1';

    var endpoint = page.dataset.endpoint;
    var csrf = page.dataset.csrf;
    var isAdmin = page.dataset.role === 'admin' || page.dataset.role === 'superadmin';

    var $ = function (id) { return document.getElementById(id); };
    var el = {
        body: $('sscOffBody'), empty: $('sscOffEmpty'), alert: $('sscOffAlert'),
        q: $('sscOffQ'), term: $('sscOffTerm'), position: $('sscOffPosition'),
        status: $('sscOffStatus'), publish: $('sscOffPublish'),
        modal: $('sscOffModal'), form: $('sscOffForm'), title: $('sscOffModalTitle'),
        error: $('sscOffError'), save: $('sscOffSave'),
        id: $('sscOffId'), student: $('sscOffStudent'), employee: $('sscOffEmployee'),
        personSet: $('sscOffPersonSet'), person: $('sscOffPerson'),
        results: $('sscOffResults'), picked: $('sscOffPicked'),
        formPosition: $('sscOffFormPosition'), formTerm: $('sscOffFormTerm'),
        statusWrap: $('sscOffStatusWrap')
    };

    /* ---------- helpers ---------- */

    // Builds DOM with textContent only, so officer data can never inject HTML.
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
        var init = { credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } };
        if (opts.params) {
            Object.keys(opts.params).forEach(function (k) {
                if (opts.params[k] !== '' && opts.params[k] != null) {
                    url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(opts.params[k]);
                }
            });
        }
        if (opts.body) { init.method = 'POST'; init.body = opts.body; }
        return fetch(url, init).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; });
        });
    }

    function post(action, fields) {
        var fd = new FormData();
        fd.append('action', action);
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return api(action, { body: fd });
    }

    function notify(message, isError) {
        el.alert.textContent = message;
        el.alert.classList.toggle('is-error', !!isError);
        el.alert.hidden = false;
        clearTimeout(notify.t);
        notify.t = setTimeout(function () { el.alert.hidden = true; }, 5000);
    }

    function initials(name) {
        var parts = (name || '?').trim().split(/\s+/);
        return ((parts[0] || '')[0] + ((parts[1] || '')[0] || '')).toUpperCase();
    }

    function badge(text, kind) { return h('span', { class: 'ssc-off-badge ssc-off-badge-' + kind, text: text }); }

    var PUBLISH = {
        draft: ['Draft', 'muted'], pending: ['Pending approval', 'warning'],
        published: ['Published', 'success'], unpublished: ['Unpublished', 'info']
    };

    /* ---------- list ---------- */

    function filters() {
        return {
            q: el.q.value.trim(), term_id: el.term.value, position_id: el.position.value,
            officer_status: el.status.value, publish_status: el.publish.value
        };
    }

    function load() {
        api('list', { params: filters() }).then(function (res) {
            if (!res.ok) { notify(res.error || 'Could not load officers.', true); return; }
            render(res.data);
        });
    }

    function render(rows) {
        el.body.textContent = '';
        el.empty.hidden = rows.length > 0;

        rows.forEach(function (r) {
            var avatar = r.photo_path
                ? h('img', { class: 'ssc-off-avatar', src: r.photo_path, alt: '' })
                : h('span', { class: 'ssc-off-avatar', 'aria-hidden': 'true', text: initials(r.full_name) });

            var pub = PUBLISH[r.publish_status] || PUBLISH.draft;
            var tr = h('tr', {}, [
                h('td', { class: 'ssc-off-cell-person' }, [
                    h('div', { class: 'ssc-off-person' }, [
                        avatar,
                        h('div', {}, [
                            h('div', { class: 'ssc-off-name', text: r.full_name || 'Unknown person' }),
                            h('div', { class: 'ssc-off-meta', text: (r.person_type === 'student' ? 'Student ' : 'Employee ') + (r.person_ref || '') })
                        ])
                    ])
                ]),
                h('td', { 'data-label': 'Position', text: r.position_name || 'Not set' }),
                h('td', { 'data-label': 'Term', text: r.term_name || 'Not set' }),
                h('td', { 'data-label': 'Status' }, [badge(r.officer_status === 'active' ? 'Active' : 'Inactive', r.officer_status === 'active' ? 'success' : 'muted')]),
                h('td', { 'data-label': 'Directory' }, [badge(pub[0], pub[1])]),
                h('td', {}, [actions(r)])
            ]);
            el.body.appendChild(tr);
        });
    }

    function actionBtn(label, icon, fn) {
        return h('button', { type: 'button', class: 'ssc-off-btn ssc-off-btn-sm', onclick: fn }, [
            h('i', { class: 'fa-solid ' + icon, 'aria-hidden': 'true' }),
            document.createTextNode(' ' + label)
        ]);
    }

    function actions(r) {
        var box = h('div', { class: 'ssc-off-actions' });
        var id = String(r.officer_id);

        if (r.can_edit) box.appendChild(actionBtn('Edit', 'fa-pen', function () { openModal(r.officer_id); }));

        if (!isAdmin && r.can_edit && (r.publish_status === 'draft' || r.publish_status === 'unpublished')) {
            box.appendChild(actionBtn('Submit', 'fa-paper-plane', function () {
                run(post('submit', { officer_id: id }), 'Submitted for approval.');
            }));
        }
        if (isAdmin) {
            if (r.publish_status !== 'published') {
                box.appendChild(actionBtn('Publish', 'fa-eye', function () {
                    run(post('publish', { officer_id: id }), 'Profile published.');
                }));
            } else {
                box.appendChild(actionBtn('Unpublish', 'fa-eye-slash', function () {
                    run(post('unpublish', { officer_id: id }), 'Profile unpublished.');
                }));
            }
            var next = r.officer_status === 'active' ? 'inactive' : 'active';
            box.appendChild(actionBtn(next === 'inactive' ? 'Set inactive' : 'Set active', 'fa-toggle-on', function () {
                run(post('set_status', { officer_id: id, officer_status: next }), 'Officer set ' + next + '.');
            }));
        }
        return box;
    }

    function run(promise, okMessage) {
        promise.then(function (res) {
            if (res.ok) { notify(okMessage, false); load(); }
            else notify(res.error || 'That did not work.', true);
        });
    }

    /* ---------- lookups ---------- */

    function fillSelect(select, items, valueKey, labelKey, placeholder) {
        select.textContent = '';
        if (placeholder) select.appendChild(h('option', { value: '', text: placeholder }));
        items.forEach(function (i) { select.appendChild(h('option', { value: i[valueKey], text: i[labelKey] })); });
    }

    function loadLookups() {
        return api('lookups').then(function (res) {
            if (!res.ok) return;
            fillSelect(el.term, res.terms, 'term_id', 'term_name', 'All terms');
            fillSelect(el.position, res.positions, 'position_id', 'position_name', 'All positions');
            fillSelect(el.formTerm, res.terms, 'term_id', 'term_name', 'Choose a term');
            fillSelect(el.formPosition, res.positions, 'position_id', 'position_name', 'Choose a position');
        });
    }

    /* ---------- modal ---------- */

    function showError(msg) { el.error.textContent = msg; el.error.hidden = !msg; }

    function clearPick() {
        el.student.value = ''; el.employee.value = '';
        el.picked.hidden = true; el.picked.textContent = '';
    }

    function openModal(id) {
        el.form.reset();
        clearPick();
        showError('');
        el.results.hidden = true;
        el.id.value = id || '';
        el.title.textContent = id ? 'Edit officer' : 'Add officer';
        el.statusWrap.hidden = !(id && isAdmin);
        el.personSet.querySelector('.ssc-off-radios').hidden = !!id;
        el.person.hidden = !!id;
        el.modal.hidden = false;

        if (id) {
            api('get', { params: { id: id } }).then(function (res) {
                if (!res.ok) { showError(res.error || 'Could not load this officer.'); return; }
                var d = res.data;
                el.picked.textContent = d.full_name + ' (' + d.person_ref + ')';
                el.picked.hidden = false;
                el.formPosition.value = d.position_id || '';
                el.formTerm.value = d.term_id || '';
                el.form.elements.contact_email.value = d.contact_email || '';
                el.form.elements.contact_number.value = d.contact_number || '';
                el.form.elements.public_bio.value = d.public_bio || '';
                el.form.elements.officer_status.value = d.officer_status || 'active';
            });
        } else {
            el.person.focus();
        }
    }

    function closeModal() { el.modal.hidden = true; }

    var searchTimer;
    function searchPeople() {
        clearTimeout(searchTimer);
        var q = el.person.value.trim();
        if (q.length < 2) { el.results.hidden = true; return; }
        searchTimer = setTimeout(function () {
            var type = el.form.elements.person_type.value;
            api('people', { params: { type: type, q: q } }).then(function (res) {
                el.results.textContent = '';
                if (!res.ok || !res.data.length) {
                    el.results.appendChild(h('li', { class: 'ssc-off-none', text: 'No active ' + type + ' found.' }));
                } else {
                    res.data.forEach(function (p) {
                        el.results.appendChild(h('li', {}, [
                            h('button', { type: 'button', text: p.name + ' (' + p.ref + ')', onclick: function () { pick(type, p); } })
                        ]));
                    });
                }
                el.results.hidden = false;
            });
        }, 250);
    }

    function pick(type, p) {
        clearPick();
        if (type === 'student') el.student.value = p.ref; else el.employee.value = p.ref;
        el.picked.textContent = p.name + ' (' + p.ref + ')';
        el.picked.hidden = false;
        el.results.hidden = true;
        el.person.value = '';
    }

    function submitForm(e) {
        e.preventDefault();
        showError('');
        var isNew = !el.id.value;
        if (isNew && !el.student.value && !el.employee.value) { showError('Search and pick the person to add.'); return; }
        if (!el.formPosition.value || !el.formTerm.value) { showError('Choose a position and a term.'); return; }

        el.save.disabled = true;
        api('save', { body: new FormData(el.form) }).then(function (res) {
            el.save.disabled = false;
            if (!res.ok) { showError(res.error || 'Could not save this officer.'); return; }
            closeModal();
            notify('Officer saved.', false);
            load();
        });
    }

    /* ---------- wiring ---------- */

    var debounce;
    el.q.addEventListener('input', function () { clearTimeout(debounce); debounce = setTimeout(load, 300); });
    [el.term, el.position, el.status, el.publish].forEach(function (s) { s.addEventListener('change', load); });

    $('sscOffAdd').addEventListener('click', function () { openModal(null); });
    $('sscOffClose').addEventListener('click', closeModal);
    $('sscOffCancel').addEventListener('click', closeModal);
    el.modal.addEventListener('click', function (e) { if (e.target === el.modal) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !el.modal.hidden) closeModal(); });

    el.person.addEventListener('input', searchPeople);
    el.form.querySelectorAll('input[name="person_type"]').forEach(function (r) {
        r.addEventListener('change', function () { clearPick(); el.person.value = ''; el.results.hidden = true; });
    });
    el.form.addEventListener('submit', submitForm);

    loadLookups().then(load);
})();