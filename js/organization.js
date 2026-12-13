(function () {
    'use strict';

    var page = document.getElementById('sscOrgPage');
    if (!page || page.dataset.ready) return;
    page.dataset.ready = '1';

    var endpoint = page.dataset.endpoint;
    var csrf = page.dataset.csrf;
    var $ = function (id) { return document.getElementById(id); };

    var state = {
        perms: {}, terms: [], types: [], currentTerm: null,
        view: 'cards', list: [],
        orgId: null, org: null, termId: null, positions: [], tab: 'overview'
    };

    /* ---------- helpers ---------- */

    // Builds DOM with textContent only, so server data can never inject HTML.
    function h(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') node.className = attrs[k];
            else if (k === 'text') node.textContent = attrs[k];
            else if (k.indexOf('on') === 0) node.addEventListener(k.slice(2), attrs[k]);
            else node.setAttribute(k, attrs[k]);
        });
        (children || []).forEach(function (c) {
            if (c == null || c === false) return;
            node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return node;
    }

    function api(action, opts) {
        opts = opts || {};
        var url = endpoint + '?action=' + encodeURIComponent(action);
        var params = opts.params || {};
        Object.keys(params).forEach(function (k) {
            if (params[k] !== '' && params[k] != null) {
                url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
            }
        });
        var init = { credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } };
        if (opts.body) { init.method = 'POST'; init.body = opts.body; }
        return fetch(url, init).then(function (res) {
            return res.json().catch(function () {
                return { success: false, message: 'Unexpected server response.', data: {}, errors: {} };
            });
        }).catch(function () {
            return { success: false, message: 'Could not reach the server. Check your connection.', data: {}, errors: {} };
        });
    }

    function post(action, fields) {
        var fd = new FormData();
        fd.append('action', action);
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return api(action, { body: fd });
    }

    function notify(message, isError) {
        var box = $('sscOrgAlert');
        box.textContent = message;
        box.classList.toggle('is-error', !!isError);
        box.hidden = false;
        clearTimeout(notify.t);
        notify.t = setTimeout(function () { box.hidden = true; }, 5000);
    }

    // Latest request wins: a slow older response must never overwrite a newer one.
    var seqs = {};
    function latest(name) {
        seqs[name] = (seqs[name] || 0) + 1;
        var mine = seqs[name];
        return function () { return mine === seqs[name]; };
    }

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function todayStr() {
        var d = new Date();
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }
    function fmtDate(s) {
        if (!s) return '';
        var p = String(s).slice(0, 10).split('-');
        return new Date(+p[0], +p[1] - 1, +p[2])
            .toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    }
    function fmtRange(a, b, openLabel) { return fmtDate(a) + ' - ' + (b ? fmtDate(b) : (openLabel || 'present')); }

    function badge(text, kind) { return h('span', { class: 'ssc-org-badge ssc-org-badge-' + kind, text: text }); }

    var ORG_STATUS = { active: ['Active', 'success'], inactive: ['Inactive', 'muted'] };
    var ASSIGN_STATUS = { active: ['Active', 'success'], ended: ['Ended', 'muted'] };
    function statusBadge(map, key) { var s = map[key] || [key, 'muted']; return badge(s[0], s[1]); }

    function fillOptions(select, items, placeholder) {
        select.textContent = '';
        if (placeholder) select.appendChild(h('option', { value: '', text: placeholder }));
        items.forEach(function (i) { select.appendChild(h('option', { value: i.value, text: i.label })); });
    }
    function termOptions() {
        return state.terms.map(function (t) { return { value: t.term_id, label: t.term_name }; });
    }

    function td(label, content, cls) {
        var attrs = {};
        if (label) attrs['data-label'] = label;
        if (cls) attrs['class'] = cls;
        var kids = Array.isArray(content) ? content : [content];
        return h('td', attrs, kids);
    }

    function actionBtn(label, icon, fn) {
        return h('button', { type: 'button', class: 'ssc-org-btn ssc-org-btn-sm', onclick: function (e) { e.stopPropagation(); fn(); } }, [
            h('i', { class: 'fa-solid ' + icon, 'aria-hidden': 'true' }),
            ' ' + label
        ]);
    }

    function person(name, type, ref) {
        return h('div', {}, [
            h('div', { class: 'ssc-org-name', text: name || 'Unknown person' }),
            h('div', { class: 'ssc-org-sub-cell', text: (type === 'student' ? 'Student ' : 'Employee ') + (ref || '') })
        ]);
    }

    /* ---------- modals ---------- */

    var lastFocus = null;
    function openModal(m) {
        lastFocus = document.activeElement;
        m.hidden = false;
        var f = m.querySelector('input:not([type=hidden]):not([type=radio]):not([disabled]), select, textarea');
        if (f && f.focus) f.focus();
    }
    function closeModal(m) {
        m.hidden = true;
        if (lastFocus && lastFocus.isConnected && lastFocus.focus) lastFocus.focus();
    }

    function clearErrors(form) {
        form.querySelectorAll('[data-err]').forEach(function (n) { n.textContent = ''; });
        var g = form.querySelector('.ssc-org-error');
        if (g) { g.hidden = true; g.textContent = ''; }
    }
    function showErrors(form, res) {
        Object.keys(res.errors || {}).forEach(function (k) {
            var n = form.querySelector('[data-err="' + k + '"]');
            if (n) n.textContent = res.errors[k];
        });
        var g = form.querySelector('.ssc-org-error');
        if (g) { g.textContent = res.message || 'That did not work.'; g.hidden = false; }
    }

    function submitForm(form, action, after) {
        clearErrors(form);
        var btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        var fd = new FormData(form);
        fd.set('action', action);
        api(action, { body: fd }).then(function (res) {
            btn.disabled = false;
            if (!res.success) { showErrors(form, res); return; }
            closeModal(form.closest('.ssc-org-overlay'));
            notify(res.message || 'Saved.', false);
            after(res);
        });
    }

    var confirmFn = null;
    function confirmAction(message, okLabel, fn) {
        $('sscOrgConfirmMsg').textContent = message;
        $('sscOrgConfirmOk').textContent = okLabel;
        confirmFn = fn;
        openModal($('sscOrgConfirmModal'));
    }

    /* ---------- directory ---------- */

    function listParams() {
        return {
            q: $('sscOrgQ').value.trim(), type: $('sscOrgType').value,
            status: $('sscOrgStatus').value, term_id: $('sscOrgListTerm').value
        };
    }

    function loadDirectory() {
        var current = latest('directory');
        api('list', { params: listParams() }).then(function (res) {
            if (!current()) return;
            if (!res.success) { notify(res.message || 'Could not load organizations.', true); return; }
            state.list = res.data.organizations;
            $('sscOrgStatTotal').textContent = res.data.stats.total;
            $('sscOrgStatActive').textContent = res.data.stats.active;
            $('sscOrgStatInactive').textContent = res.data.stats.inactive;
            renderDirectory();
        });
    }

    function metric(value, label) {
        return h('div', {}, [h('strong', { text: String(value) }), label]);
    }

    function orgCard(o) {
        return h('article', { class: 'ssc-org-orgcard', onclick: function () { openProfile(o.organization_id); } }, [
            h('div', { class: 'ssc-org-orgcard-top' }, [
                h('button', { type: 'button', class: 'ssc-org-link', text: o.organization_name }),
                statusBadge(ORG_STATUS, o.organization_status)
            ]),
            h('div', { class: 'ssc-org-meta', text: o.organization_code + ' \u00b7 ' + o.organization_type }),
            h('p', { class: 'ssc-org-desc', text: o.organization_description || 'No description yet.' }),
            h('div', { class: 'ssc-org-metrics' }, [
                metric(o.member_count, 'Members'), metric(o.officer_count, 'Officers'), metric(o.position_count, 'Positions')
            ])
        ]);
    }

    function orgRow(o) {
        var tr = h('tr', { onclick: function () { openProfile(o.organization_id); } }, [
            td('', [h('div', { class: 'ssc-org-name', text: o.organization_name }),
                    h('div', { class: 'ssc-org-sub-cell', text: o.organization_code })], 'ssc-org-cell-main'),
            td('Type', o.organization_type),
            td('Status', statusBadge(ORG_STATUS, o.organization_status)),
            td('Members', String(o.member_count)),
            td('Officers', String(o.officer_count)),
            td('Positions', String(o.position_count)),
            td('', h('div', { class: 'ssc-org-row-actions' }, [
                actionBtn('View', 'fa-eye', function () { openProfile(o.organization_id); })
            ]))
        ]);
        tr.style.cursor = 'pointer';
        return tr;
    }

    function renderDirectory() {
        var rows = state.list;
        var asCards = state.view === 'cards';
        $('sscOrgCards').textContent = '';
        $('sscOrgBody').textContent = '';
        rows.forEach(function (o) {
            if (asCards) $('sscOrgCards').appendChild(orgCard(o));
            else $('sscOrgBody').appendChild(orgRow(o));
        });
        $('sscOrgCards').hidden = !asCards || !rows.length;
        $('sscOrgTableWrap').hidden = asCards || !rows.length;
        $('sscOrgEmpty').hidden = rows.length > 0;
        $('sscOrgEmpty').textContent = state.perms.create_org
            ? 'No organizations match these filters. Clear a filter or register an organization.'
            : 'No organizations match these filters.';
    }

    function setView(mode) {
        state.view = mode;
        $('sscOrgViewCards').setAttribute('aria-pressed', String(mode === 'cards'));
        $('sscOrgViewTable').setAttribute('aria-pressed', String(mode === 'table'));
        try { localStorage.setItem('sscOrgView', mode); } catch (e) { /* storage may be blocked */ }
        renderDirectory();
    }

    /* ---------- profile ---------- */

    function showDirectory() {
        state.orgId = null;
        $('sscOrgProfile').hidden = true;
        $('sscOrgDirectory').hidden = false;
        loadDirectory();
    }

    function openProfile(id) {
        state.orgId = id;
        state.termId = Number($('sscOrgListTerm').value) || state.currentTerm;
        $('sscOrgTerm').value = state.termId;
        $('sscOrgDirectory').hidden = true;
        $('sscOrgProfile').hidden = false;
        selectTab('overview');
    }

    function loadProfile() {
        var current = latest('profile');
        api('get', { params: { organization_id: state.orgId, term_id: state.termId } }).then(function (res) {
            if (!current()) return;
            if (!res.success) { notify(res.message || 'Could not load the organization.', true); showDirectory(); return; }
            state.org = res.data.organization;
            state.positions = res.data.positions;
            state.termId = res.data.term_id;
            $('sscOrgTerm').value = state.termId;
            $('sscOrgCountMembers').textContent = res.data.counts.members;
            $('sscOrgCountOfficers').textContent = res.data.counts.officers;
            $('sscOrgCountPositions').textContent = state.positions.filter(function (p) { return p.position_status === 'active'; }).length;
            renderProfileHead();
            renderInfo();
            renderPositions();
            loadTab();
        });
    }

    function renderProfileHead() {
        var o = state.org;
        var inactive = o.organization_status !== 'active';
        $('sscOrgName').textContent = o.organization_name;
        var b = $('sscOrgBadges');
        b.textContent = '';
        b.appendChild(badge(o.organization_code, 'brand'));
        b.appendChild(badge(o.organization_type, 'muted'));
        b.appendChild(statusBadge(ORG_STATUS, o.organization_status));

        $('sscOrgEdit').hidden = !state.perms.edit_org;
        var t = $('sscOrgToggleStatus');
        t.hidden = !state.perms.set_org_status;
        t.textContent = inactive ? 'Reactivate' : 'Deactivate';

        var note = inactive ? 'Reactivate the organization first.' : '';
        [$('sscOrgAddMember'), $('sscOrgAssign')].forEach(function (btn) {
            btn.disabled = inactive;
            if (note) btn.setAttribute('title', note); else btn.removeAttribute('title');
        });
    }

    function renderInfo() {
        var o = state.org;
        var dl = $('sscOrgInfo');
        dl.textContent = '';
        [
            ['Description', o.organization_description || 'No description yet.'],
            ['Type', o.organization_type],
            ['Code', o.organization_code],
            ['Status', ORG_STATUS[o.organization_status][0]],
            ['Registered', fmtDate(o.created_at)]
        ].forEach(function (r) {
            dl.appendChild(h('dt', { text: r[0] }));
            dl.appendChild(h('dd', { text: r[1] }));
        });
    }

    function selectTab(name) {
        state.tab = name;
        document.querySelectorAll('.ssc-org-tabs [data-tab]').forEach(function (b) {
            b.setAttribute('aria-selected', String(b.dataset.tab === name));
        });
        document.querySelectorAll('.ssc-org-panel').forEach(function (p) { p.hidden = p.dataset.panel !== name; });
        loadProfile();
    }

    function loadTab() {
        if (state.tab === 'overview') loadLeaders();
        else if (state.tab === 'members') loadMembers();
        else if (state.tab === 'officers') loadOfficers();
    }

    /* ---------- overview: leadership ---------- */

    function loadLeaders() {
        var current = latest('leaders');
        api('officers', { params: { organization_id: state.orgId, term_id: state.termId, status: 'active' } }).then(function (res) {
            if (!current()) return;
            var ul = $('sscOrgLeaders');
            ul.textContent = '';
            var rows = res.success ? res.data.officers : [];
            rows.forEach(function (r) {
                ul.appendChild(h('li', {}, [h('strong', { text: r.position_name }), r.full_name || 'Unknown person']));
            });
            $('sscOrgLeadersEmpty').hidden = rows.length > 0;
        });
    }

    /* ---------- positions ---------- */

    function renderPositions() {
        var body = $('sscOrgPosBody');
        body.textContent = '';
        state.positions.forEach(function (p) {
            var actions = h('div', { class: 'ssc-org-row-actions' });
            if (state.perms.manage_positions) {
                actions.appendChild(actionBtn('Edit', 'fa-pen', function () { openPositionModal(p); }));
                var active = p.position_status === 'active';
                actions.appendChild(actionBtn(active ? 'Deactivate' : 'Activate', active ? 'fa-ban' : 'fa-rotate-left', function () {
                    confirmAction(
                        active
                            ? 'Deactivate "' + p.position_name + '"? People who hold it keep it, but nobody new can be assigned.'
                            : 'Reactivate "' + p.position_name + '"?',
                        active ? 'Deactivate' : 'Reactivate',
                        function () {
                            post('set_position_status', { org_position_id: p.org_position_id, position_status: active ? 'inactive' : 'active' })
                                .then(function (res) { notify(res.message, !res.success); if (res.success) loadProfile(); });
                        }
                    );
                }));
            }
            var name = [h('div', { class: 'ssc-org-name', text: p.position_name })];
            if (p.position_description) name.push(h('div', { class: 'ssc-org-sub-cell', text: p.position_description }));
            body.appendChild(h('tr', {}, [
                td('', name, 'ssc-org-cell-main'),
                td('Seats', p.active_holders + ' / ' + p.max_holders),
                td('Status', statusBadge(ORG_STATUS, p.position_status)),
                td('', actions)
            ]));
        });
        $('sscOrgPosEmpty').hidden = state.positions.length > 0;
    }

    function openPositionModal(p) {
        var f = $('sscOrgPosForm');
        f.reset();
        clearErrors(f);
        f.elements.organization_id.value = state.orgId;
        f.elements.org_position_id.value = p ? p.org_position_id : '';
        $('sscOrgPosTitle').textContent = p ? 'Edit position' : 'Add position';
        if (p) {
            f.elements.position_name.value = p.position_name;
            f.elements.max_holders.value = p.max_holders;
            f.elements.display_order.value = p.display_order;
            f.elements.position_description.value = p.position_description || '';
        }
        openModal($('sscOrgPosModal'));
    }

    /* ---------- members ---------- */

    function loadMembers() {
        var current = latest('members');
        api('members', { params: {
            organization_id: state.orgId,
            term_id: $('sscOrgMemAll').checked ? 'all' : state.termId,
            status: $('sscOrgMemStatus').value,
            q: $('sscOrgMemQ').value.trim()
        } }).then(function (res) {
            if (!current()) return;
            var rows = res.success ? res.data.members : [];
            var body = $('sscOrgMemBody');
            body.textContent = '';
            rows.forEach(function (m) { body.appendChild(memberRow(m)); });
            $('sscOrgMemEmpty').hidden = rows.length > 0;
        });
    }

    function memberRow(m) {
        var nameLine = h('div', { class: 'ssc-org-name' }, [m.full_name || 'Unknown person', ' ']);
        if (m.is_ssc_officer) nameLine.appendChild(badge('SSC officer', 'brand'));
        var who = h('div', {}, [
            nameLine,
            h('div', { class: 'ssc-org-sub-cell', text: (m.person_type === 'student' ? 'Student ' : 'Employee ') + (m.person_ref || '') })
        ]);

        var actions = h('div', { class: 'ssc-org-row-actions' }, [
            actionBtn('History', 'fa-clock-rotate-left', function () { openHistory(m.member_id); })
        ]);
        if (state.perms.manage_members) actions.appendChild(actionBtn('Edit', 'fa-pen', function () { openMemberEdit(m); }));
        if (state.perms.manage_officers && m.membership_status === 'active' && !m.positions && state.org.organization_status === 'active') {
            actions.appendChild(actionBtn('Assign', 'fa-user-tie', function () { openAssign(m.member_id); }));
        }

        return h('tr', {}, [
            td('', who, 'ssc-org-cell-main'),
            td('Term', m.term_name || ''),
            td('Status', statusBadge(ORG_STATUS, m.membership_status)),
            td('Position', m.positions || 'None'),
            td('Membership', fmtRange(m.start_date, m.end_date)),
            td('', actions)
        ]);
    }

    function openMemberEdit(m) {
        var f = $('sscOrgMemEditForm');
        f.reset();
        clearErrors(f);
        f.elements.member_id.value = m.member_id;
        $('sscOrgMemEditWho').textContent = m.full_name + ' (' + m.person_ref + ') \u00b7 ' + m.term_name;
        f.elements.membership_status.value = m.membership_status;
        f.elements.start_date.value = m.start_date;
        f.elements.end_date.value = m.end_date || '';
        toggleEnd();
        openModal($('sscOrgMemEditModal'));
    }

    function toggleEnd() {
        var f = $('sscOrgMemEditForm');
        var inactive = f.elements.membership_status.value === 'inactive';
        $('sscOrgMemEditEndWrap').hidden = !inactive;
        if (inactive && !f.elements.end_date.value) f.elements.end_date.value = todayStr();
    }

    function openHistory(memberId) {
        var body = $('sscOrgHistoryBody');
        body.textContent = 'Loading...';
        openModal($('sscOrgHistoryModal'));
        api('history', { params: { member_id: memberId } }).then(function (res) {
            body.textContent = '';
            if (!res.success) { body.textContent = res.message || 'Could not load the history.'; return; }
            body.appendChild(h('h4', { class: 'ssc-org-history-h', text: 'Memberships' }));
            var ms = h('ul', { class: 'ssc-org-history-list' });
            res.data.memberships.forEach(function (m) {
                ms.appendChild(h('li', {}, [
                    h('span', { text: m.term_name }),
                    h('span', { text: fmtRange(m.start_date, m.end_date) + ' \u00b7 ' + (ORG_STATUS[m.membership_status] || [m.membership_status])[0] })
                ]));
            });
            body.appendChild(ms);
            body.appendChild(h('h4', { class: 'ssc-org-history-h', text: 'Positions held' }));
            if (!res.data.assignments.length) {
                body.appendChild(h('p', { class: 'ssc-org-hint', text: 'No positions held yet.' }));
            } else {
                var as = h('ul', { class: 'ssc-org-history-list' });
                res.data.assignments.forEach(function (a) {
                    as.appendChild(h('li', {}, [
                        h('span', { text: a.position_name }),
                        h('span', { text: fmtRange(a.start_date, a.end_date) + ' \u00b7 ' + (ASSIGN_STATUS[a.assignment_status] || [a.assignment_status])[0] })
                    ]));
                });
                body.appendChild(as);
            }
        });
    }

    /* ---------- add member: person picker ---------- */

    var pickTimer;
    function openAddMember() {
        var f = $('sscOrgMemForm');
        f.reset();
        clearErrors(f);
        f.elements.organization_id.value = state.orgId;
        fillOptions($('sscOrgMemTerm'), termOptions());
        $('sscOrgMemTerm').value = state.termId;
        f.elements.start_date.value = todayStr();
        clearPick();
        $('sscOrgMemSearch').value = '';
        openModal($('sscOrgMemModal'));
        refreshPicker();
    }

    function clearPick() {
        var f = $('sscOrgMemForm');
        f.elements.person_type.value = 'student';
        f.elements.student_number.value = '';
        f.elements.employee_id.value = '';
        $('sscOrgMemPicked').hidden = true;
        $('sscOrgMemPicked').textContent = '';
    }

    function refreshPicker() {
        var f = $('sscOrgMemForm');
        var src = f.elements.source.value;
        var q = $('sscOrgMemSearch').value.trim();
        var hint = $('sscOrgMemHint');
        var current = latest('picker');

        if (src === 'directory') {
            hint.textContent = 'Active SSC officers for the selected term who are not members yet.';
            api('directory', { params: { organization_id: state.orgId, term_id: f.elements.term_id.value, q: q } }).then(function (res) {
                if (!current()) return;
                var items = res.success ? res.data.people.map(function (p) {
                    return {
                        type: p.person_type,
                        ref: p.person_type === 'student' ? p.student_number : p.employee_id,
                        name: p.full_name, extra: p.ssc_positions
                    };
                }) : [];
                renderPicks(items, 'No Officer Directory people left to add for this term.');
            });
            return;
        }

        hint.textContent = src === 'student' ? 'Active students only.' : 'Active employees only.';
        if (q.length < 2) { renderPicks(null, 'Type at least 2 characters.'); return; }
        api('people', { params: { type: src, q: q } }).then(function (res) {
            if (!current()) return;
            var items = res.success ? res.data.people.map(function (p) {
                return { type: src, ref: p.ref, name: p.name, extra: '' };
            }) : [];
            renderPicks(items, 'No active ' + src + ' found.');
        });
    }

    function renderPicks(items, emptyText) {
        var box = $('sscOrgMemResults');
        box.textContent = '';
        if (!items || !items.length) {
            box.appendChild(h('li', { class: 'ssc-org-none', text: emptyText }));
        } else {
            items.forEach(function (it) {
                var label = [it.name + ' (' + it.ref + ')'];
                if (it.extra) label.push(h('small', { text: it.extra }));
                box.appendChild(h('li', {}, [h('button', { type: 'button', onclick: function () { pick(it); } }, label)]));
            });
        }
        box.hidden = false;
    }

    function pick(it) {
        var f = $('sscOrgMemForm');
        clearPick();
        f.elements.person_type.value = it.type;
        if (it.type === 'student') f.elements.student_number.value = it.ref;
        else f.elements.employee_id.value = it.ref;
        $('sscOrgMemPicked').textContent = it.name + ' (' + it.ref + ')';
        $('sscOrgMemPicked').hidden = false;
        $('sscOrgMemResults').hidden = true;
    }

    /* ---------- officers ---------- */

    function loadOfficers() {
        var current = latest('officers');
        api('officers', { params: {
            organization_id: state.orgId,
            term_id: $('sscOrgOffAll').checked ? 'all' : state.termId,
            status: $('sscOrgOffStatus').value
        } }).then(function (res) {
            if (!current()) return;
            var rows = res.success ? res.data.officers : [];
            var body = $('sscOrgOffBody');
            body.textContent = '';
            rows.forEach(function (r) { body.appendChild(officerRow(r)); });
            $('sscOrgOffEmpty').hidden = rows.length > 0;
        });
    }

    function officerRow(r) {
        var actions = h('div', { class: 'ssc-org-row-actions' });
        if (state.perms.manage_officers && r.assignment_status === 'active') {
            actions.appendChild(actionBtn('Change', 'fa-right-left', function () { openChange(r); }));
            actions.appendChild(actionBtn('End', 'fa-flag-checkered', function () { openEnd(r); }));
        }
        return h('tr', {}, [
            td('', person(r.full_name, r.person_type, r.person_ref), 'ssc-org-cell-main'),
            td('Position', r.position_name),
            td('Term', r.term_name || ''),
            td('Status', statusBadge(ASSIGN_STATUS, r.assignment_status)),
            td('Held', fmtRange(r.start_date, r.end_date)),
            td('', actions)
        ]);
    }

    function positionLabel(p) {
        var full = Number(p.active_holders) >= Number(p.max_holders);
        return p.position_name + ' (' + p.active_holders + '/' + p.max_holders + (full ? ', full' : '') + ')';
    }

    function openAssign(memberId) {
        var f = $('sscOrgAssignForm');
        f.reset();
        clearErrors(f);
        f.elements.start_date.value = todayStr();
        var ms = $('sscOrgAssignMember');
        var ps = $('sscOrgAssignPosition');
        ms.textContent = '';
        ps.textContent = '';

        var active = state.positions.filter(function (p) { return p.position_status === 'active'; });
        if (!active.length) ps.appendChild(h('option', { value: '', text: 'No active positions. Add one first.' }));
        active.forEach(function (p) {
            var o = h('option', { value: p.org_position_id, text: positionLabel(p) });
            if (Number(p.active_holders) >= Number(p.max_holders)) o.disabled = true;
            ps.appendChild(o);
        });

        ms.appendChild(h('option', { value: '', text: 'Loading...' }));
        openModal($('sscOrgAssignModal'));
        api('members', { params: { organization_id: state.orgId, term_id: state.termId, status: 'active' } }).then(function (res) {
            ms.textContent = '';
            var rows = (res.success ? res.data.members : []).filter(function (m) { return !m.positions; });
            if (!rows.length) ms.appendChild(h('option', { value: '', text: 'No eligible members for this term.' }));
            rows.forEach(function (m) {
                ms.appendChild(h('option', { value: m.member_id, text: m.full_name + ' (' + m.person_ref + ')' }));
            });
            if (memberId) ms.value = memberId;
        });
    }

    function openChange(r) {
        var f = $('sscOrgChangeForm');
        f.reset();
        clearErrors(f);
        f.elements.assignment_id.value = r.assignment_id;
        f.elements.start_date.value = todayStr();
        $('sscOrgChangeWho').textContent = r.full_name + ' currently holds ' + r.position_name + '.';
        var ps = $('sscOrgChangePosition');
        ps.textContent = '';
        state.positions.forEach(function (p) {
            if (p.position_status !== 'active' || Number(p.org_position_id) === Number(r.org_position_id)) return;
            var o = h('option', { value: p.org_position_id, text: positionLabel(p) });
            if (Number(r.term_id) === Number(state.termId) && Number(p.active_holders) >= Number(p.max_holders)) o.disabled = true;
            ps.appendChild(o);
        });
        if (!ps.children.length) ps.appendChild(h('option', { value: '', text: 'No other active positions.' }));
        openModal($('sscOrgChangeModal'));
    }

    function openEnd(r) {
        var f = $('sscOrgEndForm');
        f.reset();
        clearErrors(f);
        f.elements.assignment_id.value = r.assignment_id;
        f.elements.end_date.value = todayStr();
        $('sscOrgEndWho').textContent = r.full_name + ' \u00b7 ' + r.position_name;
        openModal($('sscOrgEndModal'));
    }

    /* ---------- organization modal ---------- */

    function openOrgModal(org) {
        var f = $('sscOrgForm');
        f.reset();
        clearErrors(f);
        f.elements.organization_id.value = org ? org.organization_id : '';
        $('sscOrgModalTitle').textContent = org ? 'Edit organization' : 'Register organization';
        $('sscOrgStatusField').hidden = !!org;
        if (org) {
            f.elements.organization_name.value = org.organization_name;
            f.elements.organization_code.value = org.organization_code;
            f.elements.organization_type.value = org.organization_type;
            f.elements.organization_description.value = org.organization_description || '';
        }
        openModal($('sscOrgModal'));
    }

    /* ---------- wiring ---------- */

    function bind(id, ev, fn) { $(id).addEventListener(ev, fn); }
    function debounced(fn, ms) {
        var t;
        return function () { clearTimeout(t); t = setTimeout(fn, ms); };
    }

    // Directory
    bind('sscOrgQ', 'input', debounced(loadDirectory, 300));
    ['sscOrgType', 'sscOrgStatus', 'sscOrgListTerm'].forEach(function (id) { bind(id, 'change', loadDirectory); });
    bind('sscOrgViewCards', 'click', function () { setView('cards'); });
    bind('sscOrgViewTable', 'click', function () { setView('table'); });
    bind('sscOrgAdd', 'click', function () { openOrgModal(null); });

    // Profile
    bind('sscOrgBack', 'click', showDirectory);
    bind('sscOrgTerm', 'change', function () { state.termId = Number($('sscOrgTerm').value); loadProfile(); });
    bind('sscOrgEdit', 'click', function () { openOrgModal(state.org); });
    bind('sscOrgToggleStatus', 'click', function () {
        var o = state.org;
        var deactivate = o.organization_status === 'active';
        confirmAction(
            deactivate
                ? 'Deactivate "' + o.organization_name + '"? Members and officers are kept, but no new members or positions can be added until it is reactivated.'
                : 'Reactivate "' + o.organization_name + '"?',
            deactivate ? 'Deactivate' : 'Reactivate',
            function () {
                post('set_org_status', { organization_id: o.organization_id, organization_status: deactivate ? 'inactive' : 'active' })
                    .then(function (res) { notify(res.message, !res.success); if (res.success) loadProfile(); });
            }
        );
    });
    document.querySelectorAll('.ssc-org-tabs [data-tab]').forEach(function (b) {
        b.addEventListener('click', function () { selectTab(b.dataset.tab); });
    });
    bind('sscOrgAddPosition', 'click', function () { openPositionModal(null); });
    bind('sscOrgAddMember', 'click', openAddMember);
    bind('sscOrgAssign', 'click', function () { openAssign(null); });
    bind('sscOrgMemQ', 'input', debounced(loadMembers, 300));
    ['sscOrgMemStatus', 'sscOrgMemAll'].forEach(function (id) { bind(id, 'change', loadMembers); });
    ['sscOrgOffStatus', 'sscOrgOffAll'].forEach(function (id) { bind(id, 'change', loadOfficers); });

    // Modals: close buttons, overlay click, Escape
    document.querySelectorAll('.ssc-org-overlay').forEach(function (ov) {
        ov.addEventListener('click', function (e) { if (e.target === ov) closeModal(ov); });
        ov.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { closeModal(ov); }); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.ssc-org-overlay').forEach(function (ov) { if (!ov.hidden) closeModal(ov); });
    });

    bind('sscOrgConfirmOk', 'click', function () {
        closeModal($('sscOrgConfirmModal'));
        if (confirmFn) { var fn = confirmFn; confirmFn = null; fn(); }
    });

    // Forms
    bind('sscOrgForm', 'submit', function (e) {
        e.preventDefault();
        var f = $('sscOrgForm');
        f.elements.organization_code.value = f.elements.organization_code.value.toUpperCase();
        var editing = !!f.elements.organization_id.value;
        submitForm(f, 'save_org', function (res) {
            if (editing) loadProfile();
            else openProfile(res.data.organization_id);
        });
    });
    bind('sscOrgPosForm', 'submit', function (e) {
        e.preventDefault();
        submitForm($('sscOrgPosForm'), 'save_position', loadProfile);
    });
    bind('sscOrgMemForm', 'submit', function (e) {
        e.preventDefault();
        var f = $('sscOrgMemForm');
        clearErrors(f);
        if (!f.elements.student_number.value && !f.elements.employee_id.value) {
            showErrors(f, { message: 'Search and pick the person to add.', errors: {} });
            return;
        }
        submitForm(f, 'add_member', loadProfile);
    });
    bind('sscOrgMemEditForm', 'submit', function (e) {
        e.preventDefault();
        submitForm($('sscOrgMemEditForm'), 'update_member', loadProfile);
    });
    bind('sscOrgAssignForm', 'submit', function (e) {
        e.preventDefault();
        submitForm($('sscOrgAssignForm'), 'assign', loadProfile);
    });
    bind('sscOrgChangeForm', 'submit', function (e) {
        e.preventDefault();
        submitForm($('sscOrgChangeForm'), 'change_position', loadProfile);
    });
    bind('sscOrgEndForm', 'submit', function (e) {
        e.preventDefault();
        submitForm($('sscOrgEndForm'), 'end_assignment', loadProfile);
    });
    bind('sscOrgMemEditStatus', 'change', toggleEnd);

    // Person picker
    bind('sscOrgMemSearch', 'input', function () { clearTimeout(pickTimer); pickTimer = setTimeout(refreshPicker, 250); });
    bind('sscOrgMemTerm', 'change', refreshPicker);
    document.querySelectorAll('#sscOrgMemForm input[name="source"]').forEach(function (r) {
        r.addEventListener('change', function () { clearPick(); $('sscOrgMemSearch').value = ''; refreshPicker(); });
    });

    /* ---------- start ---------- */

    try { state.view = localStorage.getItem('sscOrgView') === 'table' ? 'table' : 'cards'; } catch (e) { state.view = 'cards'; }
    $('sscOrgViewCards').setAttribute('aria-pressed', String(state.view === 'cards'));
    $('sscOrgViewTable').setAttribute('aria-pressed', String(state.view === 'table'));

    api('meta').then(function (res) {
        if (!res.success) { notify(res.message || 'Could not load the page.', true); return; }
        var d = res.data;
        state.perms = d.permissions;
        state.terms = d.terms;
        state.types = d.types;
        state.currentTerm = d.current_term_id;
        state.termId = d.current_term_id;

        var typeOpts = d.types.map(function (t) { return { value: t, label: t }; });
        fillOptions($('sscOrgType'), typeOpts, 'All types');
        fillOptions($('sscOrgFormType'), typeOpts, 'Choose a type');
        fillOptions($('sscOrgListTerm'), termOptions());
        fillOptions($('sscOrgTerm'), termOptions());
        $('sscOrgListTerm').value = state.currentTerm;

        $('sscOrgAdd').hidden = !state.perms.create_org;
        $('sscOrgAddPosition').hidden = !state.perms.manage_positions;
        $('sscOrgAddMember').hidden = !state.perms.manage_members;
        $('sscOrgAssign').hidden = !state.perms.manage_officers;
        loadDirectory();
    });
})();