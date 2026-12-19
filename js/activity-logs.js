(function () {
    'use strict';

    var page = document.getElementById('sscActPage');
    if (!page || page.dataset.ready) return;
    page.dataset.ready = '1';

    var endpoint = page.dataset.endpoint;
    var csrf = page.dataset.csrf;

    var $ = function (id) { return document.getElementById(id); };
    var el = {
        form: $('sscActFilters'), q: $('sscActQ'), module: $('sscActModule'), action: $('sscActAction'),
        user: $('sscActUser'), range: $('sscActRange'), custom: $('sscActCustom'),
        from: $('sscActFrom'), to: $('sscActTo'), apply: $('sscActApply'), reset: $('sscActReset'),
        alert: $('sscActAlert'), stats: $('sscActStats'), card: $('sscActCard'), body: $('sscActBody'),
        empty: $('sscActEmpty'), loading: $('sscActLoading'),
        pagebar: $('sscActPagebar'), count: $('sscActCount'), pager: $('sscActPager'), perPage: $('sscActPerPage'),
        exportBtn: $('sscActExport'),
        modal: $('sscActModal'), details: $('sscActDetails'), modalError: $('sscActModalError')
    };

    var state = { applied: {}, page: 1, perPage: 25, requestId: 0, busy: false };

    /* ---------- helpers ---------- */

    // Builds DOM with textContent only, so log text can never inject HTML.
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

    function api(action, params) {
        var url = endpoint + '?action=' + encodeURIComponent(action);
        Object.keys(params || {}).forEach(function (k) {
            if (params[k] !== '' && params[k] != null) {
                url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
            }
        });
        return fetch(url, { credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } }).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; });
        });
    }

    function notify(message, isError) {
        el.alert.textContent = message;
        el.alert.classList.toggle('is-error', !!isError);
        el.alert.hidden = !message;
        clearTimeout(notify.t);
        if (message) notify.t = setTimeout(function () { el.alert.hidden = true; }, 6000);
    }

    var TONE = {
        login: 'info', logout: 'muted', login_failed: 'danger', account_locked: 'danger',
        create: 'success', update: 'info', delete: 'danger', approve: 'success', reject: 'danger',
        publish: 'success', unpublish: 'warning', status_change: 'warning', assign: 'info',
        comment: 'muted', upload: 'info', submit: 'info', cancel: 'warning', archive: 'muted',
        export: 'muted', other: 'muted'
    };

    function badge(row) {
        return h('span', { class: 'ssc-act-badge ssc-act-badge-' + (TONE[row.action] || 'muted'), text: row.action_label });
    }

    function dash() { return h('span', { class: 'ssc-act-dash', text: '—' }); }

    /* ---------- filters ---------- */

    function readFilters() {
        return {
            q: el.q.value.trim(), module: el.module.value, act: el.action.value, user: el.user.value,
            range: el.range.value,
            from: el.range.value === 'custom' ? el.from.value : '',
            to: el.range.value === 'custom' ? el.to.value : ''
        };
    }

    function fillSelect(select, items, valueKey, labelKey) {
        var first = select.firstElementChild;
        select.textContent = '';
        select.appendChild(first);
        items.forEach(function (i) { select.appendChild(h('option', { value: i[valueKey], text: i[labelKey] })); });
    }

    function loadMeta() {
        return api('meta').then(function (res) {
            if (!res.ok) { notify(res.error || 'Could not load the filters.', true); return; }
            fillSelect(el.module, res.data.modules, 'key', 'label');
            fillSelect(el.action, res.data.actions, 'key', 'label');
            fillSelect(el.user, res.data.users, 'id', 'name');
            el.perPage.textContent = '';
            res.data.per_page_options.forEach(function (n) {
                var o = h('option', { value: String(n), text: String(n) });
                if (n === state.perPage) o.selected = true;
                el.perPage.appendChild(o);
            });
        });
    }

    function checkFilters(f) {
        if (f.range === 'custom') {
            if (!f.from && !f.to) return 'Pick a start date, an end date, or both for the custom range.';
            if (f.from && f.to && f.from > f.to) return 'The end date must not be before the start date.';
        }
        return '';
    }

    function applyFilters() {
        var f = readFilters();
        var problem = checkFilters(f);
        if (problem) { notify(problem, true); return; }
        notify('', false);
        state.applied = f;
        load(1);
    }

    /* ---------- list ---------- */

    function setBusy(on) {
        state.busy = on;
        el.apply.disabled = on;
        el.loading.hidden = !on;
        el.card.setAttribute('aria-busy', on ? 'true' : 'false');
    }

    function load(pageNo) {
        var id = ++state.requestId;
        setBusy(true);
        var params = Object.assign({}, state.applied, { page: pageNo, per_page: state.perPage });

        api('list', params).then(function (res) {
            if (id !== state.requestId) return;
            setBusy(false);
            if (!res.ok) {
                notify(res.error || 'Could not load the activity logs.', true);
                el.body.textContent = '';
                el.pagebar.hidden = true;
                return;
            }
            state.page = res.data.page;
            render(res.data);
        }).catch(function () {
            if (id !== state.requestId) return;
            setBusy(false);
            notify('Could not reach the server. Check your connection and try again.', true);
        });
    }

    function stat(label, value) {
        return h('span', { class: 'ssc-act-stat' }, [
            h('strong', { text: Number(value).toLocaleString() }),
            document.createTextNode(' ' + label)
        ]);
    }

    function render(data) {
        el.stats.textContent = '';
        el.stats.appendChild(stat('activities', data.summary.total));
        el.stats.appendChild(stat('active users', data.summary.users));
        el.stats.appendChild(stat('modules', data.summary.modules));

        el.body.textContent = '';
        el.empty.hidden = data.rows.length > 0;

        data.rows.forEach(function (r) {
            var tr = h('tr', { tabindex: '0', 'aria-label': 'View details of activity ' + r.n, onclick: function () { openDetails(r); } }, [
                h('td', { class: 'ssc-act-cell-num', 'data-label': '#', text: String(r.n) }),
                h('td', { class: 'ssc-act-cell-when', 'data-label': 'Date & Time', text: r.created_at }),
                h('td', { 'data-label': 'User' }, [h('span', { class: 'ssc-act-name', text: r.user_name })]),
                h('td', { 'data-label': 'Role' }, [r.role === '—' ? dash() : document.createTextNode(r.role)]),
                h('td', { 'data-label': 'Module', text: r.module_label }),
                h('td', { 'data-label': 'Action' }, [badge(r)]),
                h('td', { class: 'ssc-act-cell-desc', 'data-label': 'Description', text: r.description }),
                h('td', { 'data-label': 'IP Address' }, [r.ip_address ? document.createTextNode(r.ip_address) : dash()]),
                h('td', {}, [h('button', {
                    type: 'button', class: 'ssc-act-view', text: 'View',
                    onclick: function (e) { e.stopPropagation(); openDetails(r); }
                })])
            ]);
            tr.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && e.target === tr) openDetails(r);
            });
            el.body.appendChild(tr);
        });

        renderPager(data);
    }

    /* ---------- pagination ---------- */

    function pageBtn(content, target, opts) {
        opts = opts || {};
        var attrs = {
            type: 'button', class: 'ssc-act-page-btn' + (opts.current ? ' is-current' : ''),
            onclick: function () { if (!state.busy) load(target); }
        };
        if (opts.disabled) attrs.disabled = 'disabled';
        if (opts.current) attrs['aria-current'] = 'page';
        if (opts.label) attrs['aria-label'] = opts.label;
        var b = h('button', attrs);
        if (typeof content === 'string') b.textContent = content; else b.appendChild(content);
        return b;
    }

    function icon(name) { return h('i', { class: 'fa-solid ' + name, 'aria-hidden': 'true' }); }

    function renderPager(d) {
        el.pager.textContent = '';
        el.pagebar.hidden = d.total === 0;
        if (d.total === 0) { el.count.textContent = ''; return; }

        var first = (d.page - 1) * d.per_page + 1;
        var last = Math.min(d.total, d.page * d.per_page);
        el.count.textContent = 'Showing ' + first.toLocaleString() + '–' + last.toLocaleString() +
            ' of ' + d.total.toLocaleString() + ' entries';

        if (d.total_pages <= 1) return;

        var from = Math.max(1, d.page - 2);
        var to = Math.min(d.total_pages, d.page + 2);

        el.pager.appendChild(pageBtn(icon('fa-chevron-left'), d.page - 1, { disabled: d.page === 1, label: 'Previous page' }));
        if (from > 1) {
            el.pager.appendChild(pageBtn('1', 1));
            if (from > 2) el.pager.appendChild(h('span', { class: 'ssc-act-page-gap', text: '…' }));
        }
        for (var i = from; i <= to; i++) {
            el.pager.appendChild(pageBtn(String(i), i, { current: i === d.page }));
        }
        if (to < d.total_pages) {
            if (to < d.total_pages - 1) el.pager.appendChild(h('span', { class: 'ssc-act-page-gap', text: '…' }));
            el.pager.appendChild(pageBtn(String(d.total_pages), d.total_pages));
        }
        el.pager.appendChild(pageBtn(icon('fa-chevron-right'), d.page + 1, { disabled: d.page === d.total_pages, label: 'Next page' }));
    }

    /* ---------- details ---------- */

    function row(label, value) {
        var dd = h('dd');
        if (value === null || value === undefined || value === '') dd.appendChild(dash());
        else dd.textContent = value;
        return [h('dt', { text: label }), dd];
    }

    function openDetails(r) {
        el.details.textContent = '';
        el.modalError.hidden = true;
        el.modal.hidden = false;
        $('sscActClose').focus();

        api('details', { source: r.source, id: r.log_id }).then(function (res) {
            if (!res.ok) {
                el.modalError.textContent = res.error || 'Could not load this entry.';
                el.modalError.hidden = false;
                return;
            }
            var d = res.data;
            [
                row('User', d.user_name), row('Role', d.role === '—' ? '' : d.role),
                row('Action', d.action_label), row('Recorded as', d.raw_action),
                row('Module', d.module_label), row('Description', d.description),
                row('Date & Time', d.created_at), row('IP Address', d.ip_address),
                row('Related record', d.record)
            ].forEach(function (pair) { pair.forEach(function (n) { el.details.appendChild(n); }); });
        });
    }

    function closeModal() { el.modal.hidden = true; }

    /* ---------- export ---------- */

    function exportCsv() {
        if (state.busy) return;
        var f = Object.keys(state.applied).length ? state.applied : readFilters();
        var form = new FormData();
        form.append('action', 'export');
        form.append('csrf_token', csrf);
        Object.keys(f).forEach(function (k) { if (f[k] !== '' && f[k] != null) form.append(k, f[k]); });

        el.exportBtn.disabled = true;
        notify('', false);

        fetch(endpoint, { method: 'POST', body: form, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
            .then(function (res) {
                var type = res.headers.get('Content-Type') || '';
                if (type.indexOf('application/json') !== -1) {
                    return res.json().then(function (j) { throw new Error(j.error || 'The export failed.'); });
                }
                if (!res.ok) throw new Error('The export failed.');
                var match = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
                return res.blob().then(function (blob) {
                    var link = document.createElement('a');
                    link.href = URL.createObjectURL(blob);
                    link.download = match ? match[1] : 'activity-logs.csv';
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                    setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
                    notify('Export started. It includes the entries that match your current filters.', false);
                    load(state.page);
                });
            })
            .catch(function (err) { notify(err.message, true); })
            .then(function () { el.exportBtn.disabled = false; });
    }

    /* ---------- wiring ---------- */

    el.form.addEventListener('submit', function (e) { e.preventDefault(); applyFilters(); });

    el.range.addEventListener('change', function () { el.custom.hidden = el.range.value !== 'custom'; });

    el.reset.addEventListener('click', function () {
        el.form.reset();
        el.custom.hidden = true;
        state.applied = readFilters();
        notify('', false);
        load(1);
    });

    el.perPage.addEventListener('change', function () {
        state.perPage = parseInt(el.perPage.value, 10) || 25;
        load(1);
    });

    el.exportBtn.addEventListener('click', exportCsv);

    $('sscActClose').addEventListener('click', closeModal);
    $('sscActCloseBtn').addEventListener('click', closeModal);
    el.modal.addEventListener('click', function (e) { if (e.target === el.modal) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !el.modal.hidden) closeModal(); });

    loadMeta().then(function () {
        state.applied = readFilters();
        load(1);
    });
})();