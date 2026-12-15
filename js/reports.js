/**
 * js/reports.js
 * Reports module: report picker, context-sensitive filters, report table with paging,
 * loading states, print and PDF / Excel export.
 *
 * All data comes from controllers/ReportController.php. The browser never decides what a
 * user may see: it only shows what the server returns. Every value is placed on the page
 * with textContent, never as HTML.
 */
(function () {
    'use strict';

    var root = document.getElementById('rptRoot');
    if (!root) {
        return;
    }

    var ENDPOINT = root.dataset.endpoint;
    var CSRF = root.dataset.csrf || '';

    /* Terms whose empty choice means "the current term" on the server. */
    var CURRENT_TERM_DEFAULT = [
        'organizations.directory',
        'organizations.summary',
        'organizations.status'
    ];

    var FILTER_LABELS = {
        term: 'Academic term',
        status: 'Status',
        priority: 'Priority',
        access_level: 'Access level',
        org_type: 'Organization type',
        category: 'Category',
        organization: 'Organization',
        officer: 'Officer',
        position: 'Position',
        role: 'Role',
        event: 'Event',
        election: 'Election',
        survey: 'Survey',
        search: 'Search'
    };

    var WIDE_FILTERS = ['officer', 'event', 'election', 'survey', 'search'];
    var RIGHT_TYPES = ['int', 'decimal', 'percent', 'bytes'];

    var TONES = {
        success: [
            'active', 'approved', 'completed', 'present', 'published', 'reviewed',
            'resolved', 'elected', 'on time', 'eligible'
        ],
        info: [
            'in progress', 'ongoing', 'upcoming', 'under review', 'awaiting response',
            'submitted', 'open', 'reopened'
        ],
        warning: [
            'pending', 'draft', 'late', 'incomplete', 'excused', 'unpublished',
            'tie for the last seat', 'medium', 'high'
        ],
        danger: [
            'rejected', 'cancelled', 'absent', 'suspended', 'revision required', 'withdrawn',
            'urgent', 'not elected'
        ]
    };

    var state = {
        catalog: null,
        options: {},
        report: null,
        applied: null,
        data: null,
        page: 1,
        perPage: 25,
        requestId: 0,
        busy: false
    };

    var ref = {};
    [
        'PageError', 'Stats', 'Nav', 'Welcome', 'Viewer', 'SectionTag', 'ReportTitle', 'ReportDesc',
        'PrintBtn', 'PdfBtn', 'XlsxBtn', 'FilterForm', 'FilterFields', 'ApplyBtn', 'ResetBtn',
        'ClearSearchBtn', 'Error', 'Institution', 'BodyName', 'SheetTitle', 'Meta', 'Summary',
        'Notes', 'TableCard', 'Count', 'PerPage', 'Table', 'Empty', 'EmptyText', 'Pager', 'Loading'
    ].forEach(function (name) {
        ref[name] = document.getElementById('rpt' + name);
    });

    /* ------------------------------------------------------------------
     * Small helpers
     * ---------------------------------------------------------------- */

    function el(tag, props) {
        var node = document.createElement(tag);
        var kids = Array.prototype.slice.call(arguments, 2);

        Object.keys(props || {}).forEach(function (key) {
            var value = props[key];
            if (value === null || value === undefined || value === false) {
                return;
            }
            if (key === 'class') {
                node.className = value;
            } else if (key === 'text') {
                node.textContent = value;
            } else if (key.indexOf('on') === 0) {
                node.addEventListener(key.slice(2), value);
            } else {
                node.setAttribute(key, value === true ? '' : value);
            }
        });

        kids.forEach(function append(kid) {
            if (Array.isArray(kid)) {
                kid.forEach(append);
            } else if (kid !== null && kid !== undefined && kid !== false) {
                node.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
            }
        });
        return node;
    }

    function icon(name) {
        return el('i', { 'class': 'fa-solid ' + name, 'aria-hidden': 'true' });
    }

    function clear(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function show(node, visible) {
        node.hidden = !visible;
    }

    function toList(map) {
        return Object.keys(map || {}).map(function (key) {
            return { id: key, name: map[key] };
        });
    }

    function findReport(key) {
        return state.catalog.reports.filter(function (r) {
            return r.key === key;
        })[0] || null;
    }

    /* ------------------------------------------------------------------
     * Server requests
     * ---------------------------------------------------------------- */

    function apiError(message, errors, status) {
        var err = new Error(message);
        err.errors = errors || {};
        err.status = status || 0;
        return err;
    }

    function parseJson(res) {
        return res.json().catch(function () {
            throw apiError('The server sent an unexpected response.', {}, res.status);
        });
    }

    function request(action, pairs) {
        var url = new URL(ENDPOINT, window.location.href);
        url.searchParams.set('action', action);
        (pairs || []).forEach(function (p) {
            url.searchParams.append(p[0], p[1]);
        });

        return fetch(url.toString(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': CSRF }
        }).then(function (res) {
            return parseJson(res).then(function (json) {
                if (!json.success) {
                    throw apiError(json.message || 'The request failed.', json.errors, res.status);
                }
                return json.data;
            });
        });
    }

    function filterPairs(filters) {
        return Object.keys(filters).map(function (name) {
            return ['filters[' + name + ']', filters[name]];
        });
    }

    function runRequest(options) {
        var pairs = [['report', state.report.key]].concat(filterPairs(state.applied));
        if (options.all) {
            pairs.push(['all', '1']);
        } else {
            pairs.push(['page', String(options.page)]);
            pairs.push(['per_page', String(state.perPage)]);
        }
        return request('run', pairs);
    }

    /* ------------------------------------------------------------------
     * Start-up: overview counts and report picker
     * ---------------------------------------------------------------- */

    function init() {
        Promise.all([request('catalog'), request('stats')]).then(function (result) {
            state.catalog = result[0];
            state.options = result[0].options || {};
            renderPerPage(result[0].per_page_options || [10, 25, 50, 100]);
            renderNav();
            renderStats(result[1].stats || []);
        }).catch(function (err) {
            ref.PageError.textContent = err.message;
            show(ref.PageError, true);
            show(ref.Welcome, false);
        });
    }

    function renderStats(stats) {
        clear(ref.Stats);
        stats.forEach(function (s) {
            ref.Stats.append(
                el('div', { 'class': 'rpt-stat' },
                    el('span', { 'class': 'rpt-stat-icon' }, icon(s.icon)),
                    el('div', { 'class': 'rpt-stat-body' },
                        el('span', { 'class': 'rpt-stat-value', text: Number(s.value).toLocaleString() }),
                        el('span', { 'class': 'rpt-stat-label', text: s.label }),
                        el('span', { 'class': 'rpt-stat-sub', text: s.sub })
                    )
                )
            );
        });
    }

    function renderPerPage(options) {
        clear(ref.PerPage);
        options.forEach(function (n) {
            ref.PerPage.append(el('option', { value: String(n), text: String(n), selected: n === state.perPage }));
        });
    }

    function renderNav() {
        clear(ref.Nav);

        state.catalog.sections.forEach(function (section, index) {
            var list = el('ul', { 'class': 'rpt-nav-list', id: 'rptNavList-' + section.key });
            state.catalog.reports.filter(function (r) {
                return r.section === section.key;
            }).forEach(function (r) {
                list.append(el('li', null,
                    el('button', {
                        type: 'button',
                        'class': 'rpt-nav-report',
                        'data-key': r.key,
                        onclick: function () {
                            selectReport(r.key);
                        }
                    }, r.label)
                ));
            });

            var open = index === 0;
            var head = el('button', {
                type: 'button',
                'class': 'rpt-nav-section',
                'aria-expanded': open ? 'true' : 'false',
                'aria-controls': 'rptNavList-' + section.key
            }, icon(section.icon), el('span', { text: section.label }), icon('fa-chevron-down'));

            list.hidden = !open;
            head.addEventListener('click', function () {
                var expanded = head.getAttribute('aria-expanded') === 'true';
                head.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                list.hidden = expanded;
            });

            ref.Nav.append(el('div', { 'class': 'rpt-nav-group' }, head, list));
        });
    }

    function markActiveReport(key) {
        Array.prototype.forEach.call(ref.Nav.querySelectorAll('.rpt-nav-report'), function (btn) {
            var active = btn.getAttribute('data-key') === key;
            btn.classList.toggle('is-active', active);
            if (active) {
                btn.setAttribute('aria-current', 'true');
                var list = btn.closest('.rpt-nav-list');
                list.hidden = false;
                var head = list.previousElementSibling;
                head.setAttribute('aria-expanded', 'true');
            } else {
                btn.removeAttribute('aria-current');
            }
        });
    }

    /* ------------------------------------------------------------------
     * Selecting a report and its filters
     * ---------------------------------------------------------------- */

    function selectReport(key) {
        var report = findReport(key);
        if (!report) {
            return;
        }

        state.report = report;
        state.applied = null;
        state.data = null;
        state.page = 1;
        state.requestId++;

        var section = state.catalog.sections.filter(function (s) {
            return s.key === report.section;
        })[0];

        markActiveReport(key);
        ref.SectionTag.textContent = section ? section.label : '';
        ref.ReportTitle.textContent = report.label;
        ref.ReportDesc.textContent = report.description;

        buildFilters();
        resetOutput();
        show(ref.Welcome, false);
        show(ref.Viewer, true);

        if (report.required.length) {
            showPlaceholder('Set the required filters (marked *) and press Apply filters.');
        } else {
            applyFilters();
        }

        ref.Viewer.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function optionsFor(report, name) {
        var o = state.options;
        var map = {
            term: o.terms,
            organization: o.organizations,
            officer: o.officers,
            position: o.positions,
            role: o.roles,
            event: o.events,
            election: o.elections,
            survey: o.surveys
        };

        if (map[name]) {
            return map[name];
        }
        if (name === 'category' && report.category_kind) {
            return o[report.category_kind] || [];
        }
        return toList(report.enums[name]);
    }

    function field(report, name) {
        var required = report.required.indexOf(name) !== -1;
        var id = 'rptF-' + name;
        var label;
        var control;

        if (name === 'date_from' || name === 'date_to') {
            label = report.date_label + (name === 'date_from' ? ' from' : ' to');
            control = el('input', { type: 'date', id: id, name: name });
        } else if (name === 'search') {
            label = FILTER_LABELS.search;
            control = el('input', {
                type: 'search',
                id: id,
                name: name,
                maxlength: '100',
                placeholder: 'Type to search this report'
            });
        } else {
            label = FILTER_LABELS[name] || name;
            control = el('select', { id: id, name: name });

            var empty = 'All';
            if (name === 'term') {
                empty = CURRENT_TERM_DEFAULT.indexOf(report.key) !== -1 ? 'Current term (default)' : 'All terms';
            }
            if (required) {
                empty = 'Choose…';
            }
            control.append(el('option', { value: '', text: empty }));

            optionsFor(report, name).forEach(function (opt) {
                control.append(el('option', { value: String(opt.id), text: opt.name }));
            });
        }

        if (required) {
            control.setAttribute('aria-required', 'true');
        }

        return el('div', { 'class': 'rpt-field' + (WIDE_FILTERS.indexOf(name) !== -1 ? ' rpt-field-wide' : '') },
            el('label', { 'for': id },
                label,
                required ? el('span', { 'class': 'rpt-required', text: ' *', 'aria-hidden': 'true' }) : null
            ),
            control,
            el('span', { 'class': 'rpt-field-error', 'data-error-for': name, role: 'alert' })
        );
    }

    function buildFilters() {
        clear(ref.FilterFields);
        state.report.filters.forEach(function (name) {
            ref.FilterFields.append(field(state.report, name));
        });
        show(ref.ClearSearchBtn, state.report.filters.indexOf('search') !== -1);
    }

    function readFilters() {
        var out = {};
        state.report.filters.forEach(function (name) {
            var input = document.getElementById('rptF-' + name);
            var value = input ? input.value.trim() : '';
            if (value !== '') {
                out[name] = value;
            }
        });
        return out;
    }

    function setFieldErrors(errors) {
        Array.prototype.forEach.call(ref.FilterFields.querySelectorAll('[data-error-for]'), function (node) {
            var message = errors[node.getAttribute('data-error-for')] || '';
            node.textContent = message;
            var input = document.getElementById('rptF-' + node.getAttribute('data-error-for'));
            if (input) {
                input.setAttribute('aria-invalid', message ? 'true' : 'false');
            }
        });
    }

    function validateFilters(filters) {
        var errors = {};

        state.report.required.forEach(function (name) {
            if (!filters[name]) {
                errors[name] = 'This filter is required.';
            }
        });
        if (filters.date_from && filters.date_to && filters.date_from > filters.date_to) {
            errors.date_to = 'The end date must not be before the start date.';
        }
        return errors;
    }

    /* ------------------------------------------------------------------
     * Running a report
     * ---------------------------------------------------------------- */

    function setLoading(on) {
        state.busy = on;
        show(ref.Loading, on);
        ref.TableCard.setAttribute('aria-busy', on ? 'true' : 'false');
        ref.ApplyBtn.disabled = on;
        ref.PrintBtn.disabled = on || !state.data;
        ref.PdfBtn.disabled = on || !state.data;
        ref.XlsxBtn.disabled = on || !state.data;
    }

    function showError(message) {
        ref.Error.textContent = message || '';
        show(ref.Error, !!message);
    }

    function resetOutput() {
        showError('');
        setFieldErrors({});
        clear(ref.Summary);
        clear(ref.Notes);
        clear(ref.Meta);
        clear(ref.Table.tHead);
        clear(ref.Table.tBodies[0]);
        clear(ref.Pager);
        ref.Count.textContent = '';
        ref.Institution.textContent = '';
        ref.BodyName.textContent = '';
        ref.SheetTitle.textContent = '';
        show(ref.Empty, false);
        ref.Table.parentNode.hidden = true;
        setLoading(false);
    }

    function showPlaceholder(text) {
        resetOutput();
        ref.EmptyText.textContent = text;
        show(ref.Empty, true);
    }

    function applyFilters() {
        var filters = readFilters();
        var errors = validateFilters(filters);

        setFieldErrors(errors);
        if (Object.keys(errors).length) {
            showError('Please fix the highlighted filters.');
            return;
        }

        state.applied = filters;
        state.page = 1;
        loadPage(1);
    }

    function loadPage(page) {
        var id = ++state.requestId;
        showError('');
        setLoading(true);

        runRequest({ page: page }).then(function (data) {
            if (id !== state.requestId) {
                return;
            }
            state.data = data;
            state.page = data.pagination.page;
            renderReport(data, false);
            setLoading(false);
        }).catch(function (err) {
            if (id !== state.requestId) {
                return;
            }
            handleFailure(err);
        });
    }

    function handleFailure(err) {
        state.data = null;
        setFieldErrors(err.errors || {});
        showError(err.message);
        clear(ref.Table.tHead);
        clear(ref.Table.tBodies[0]);
        clear(ref.Pager);
        clear(ref.Summary);
        ref.Count.textContent = '';
        show(ref.Empty, false);
        ref.Table.parentNode.hidden = true;
        setLoading(false);
    }

    /* ------------------------------------------------------------------
     * Rendering a report
     * ---------------------------------------------------------------- */

    function tone(text) {
        var key = String(text).toLowerCase();
        var found = 'neutral';
        Object.keys(TONES).forEach(function (name) {
            if (TONES[name].indexOf(key) !== -1) {
                found = name;
            }
        });
        return found;
    }

    function cell(column, value, index) {
        var right = RIGHT_TYPES.indexOf(column.type) !== -1;
        var classes = (right ? 'rpt-cell-num' : 'rpt-cell-text') + (index === 0 ? ' rpt-cell-main' : '');
        var content;

        if (column.type === 'status' && value !== '—') {
            content = el('span', { 'class': 'rpt-badge rpt-badge-' + tone(value), text: value });
        } else if (value === '—') {
            content = el('span', { 'class': 'rpt-dash', text: value });
        } else {
            content = value;
        }
        return el('td', { 'class': classes, 'data-label': column.label }, content);
    }

    function renderMeta(data) {
        var meta = data.meta;

        ref.Institution.textContent = meta.institution;
        ref.BodyName.textContent = meta.body;
        ref.SheetTitle.textContent = meta.title;

        clear(ref.Meta);
        var rows = [];
        if (meta.term_label) {
            rows.push(['Academic term', meta.term_label]);
        }
        rows.push(['Date generated', meta.generated_at]);
        rows.push(['Generated by', meta.generated_by]);
        rows.push([
            'Applied filters',
            meta.filters.length
                ? meta.filters.map(function (f) { return f[0] + ': ' + f[1]; }).join('; ')
                : 'None'
        ]);

        rows.forEach(function (r) {
            ref.Meta.append(
                el('div', { 'class': 'rpt-meta-row' },
                    el('dt', { text: r[0] }),
                    el('dd', { text: r[1] })
                )
            );
        });
    }

    function renderSummary(data) {
        clear(ref.Summary);
        data.summary.forEach(function (s) {
            ref.Summary.append(
                el('div', { 'class': 'rpt-summary-card' },
                    el('span', { 'class': 'rpt-summary-value', text: s.display }),
                    el('span', { 'class': 'rpt-summary-label', text: s.label })
                )
            );
        });

        clear(ref.Notes);
        data.notes.forEach(function (n) {
            ref.Notes.append(el('li', { text: n }));
        });
    }

    function renderTable(data) {
        var head = ref.Table.tHead;
        var body = ref.Table.tBodies[0];
        clear(head);
        clear(body);

        var tr = el('tr');
        data.columns.forEach(function (c) {
            var right = RIGHT_TYPES.indexOf(c.type) !== -1;
            tr.append(el('th', { scope: 'col', 'class': right ? 'rpt-cell-num' : 'rpt-cell-text', text: c.label }));
        });
        head.append(tr);

        data.rows.forEach(function (row) {
            var r = el('tr');
            data.columns.forEach(function (c, i) {
                r.append(cell(c, row[c.key], i));
            });
            body.append(r);
        });

        var empty = data.rows.length === 0;
        ref.EmptyText.textContent = 'No records match the selected filters.';
        show(ref.Empty, empty);
        ref.Table.parentNode.hidden = empty;
    }

    function pageButton(label, page, options) {
        var o = options || {};
        return el('button', {
            type: 'button',
            'class': 'rpt-page-btn' + (o.current ? ' is-current' : ''),
            disabled: !!o.disabled,
            'aria-current': o.current ? 'page' : null,
            'aria-label': o.aria || null,
            onclick: function () {
                if (!state.busy) {
                    loadPage(page);
                }
            }
        }, label);
    }

    function renderPager(p) {
        clear(ref.Pager);
        if (p.total_pages <= 1) {
            return;
        }

        var current = p.page;
        var last = p.total_pages;
        var from = Math.max(1, current - 2);
        var to = Math.min(last, current + 2);

        ref.Pager.append(pageButton(icon('fa-chevron-left'), current - 1, { disabled: current === 1, aria: 'Previous page' }));
        if (from > 1) {
            ref.Pager.append(pageButton('1', 1));
            if (from > 2) {
                ref.Pager.append(el('span', { 'class': 'rpt-page-gap', text: '…' }));
            }
        }
        for (var i = from; i <= to; i++) {
            ref.Pager.append(pageButton(String(i), i, { current: i === current }));
        }
        if (to < last) {
            if (to < last - 1) {
                ref.Pager.append(el('span', { 'class': 'rpt-page-gap', text: '…' }));
            }
            ref.Pager.append(pageButton(String(last), last));
        }
        ref.Pager.append(pageButton(icon('fa-chevron-right'), current + 1, { disabled: current === last, aria: 'Next page' }));
    }

    function renderCount(p, everything) {
        if (p.total === 0) {
            ref.Count.textContent = '';
            return;
        }
        if (everything || p.total_pages <= 1) {
            ref.Count.textContent = p.total.toLocaleString() + (p.total === 1 ? ' record' : ' records');
            return;
        }
        var first = (p.page - 1) * p.per_page + 1;
        var last = Math.min(p.total, p.page * p.per_page);
        ref.Count.textContent = 'Showing ' + first.toLocaleString() + '–' + last.toLocaleString() + ' of ' + p.total.toLocaleString();
    }

    function renderReport(data, everything) {
        renderMeta(data);
        renderSummary(data);
        renderTable(data);
        renderCount(data.pagination, everything);
        if (everything) {
            clear(ref.Pager);
        } else {
            renderPager(data.pagination);
        }
    }

    /* ------------------------------------------------------------------
     * Print and export (both use the filters that produced the report on screen)
     * ---------------------------------------------------------------- */

    function printReport() {
        if (!state.applied || state.busy) {
            return;
        }

        var id = ++state.requestId;
        showError('');
        setLoading(true);

        runRequest({ all: true }).then(function (data) {
            if (id !== state.requestId) {
                return;
            }
            renderReport(data, true);
            root.classList.add('rpt-printing');
            setLoading(false);

            var restore = function () {
                root.classList.remove('rpt-printing');
                if (state.data) {
                    renderReport(state.data, false);
                }
            };
            window.addEventListener('afterprint', restore, { once: true });
            window.setTimeout(function () {
                window.print();
            }, 80);
        }).catch(function (err) {
            if (id === state.requestId) {
                handleFailure(err);
            }
        });
    }

    function fileNameFrom(res, fallback) {
        var header = res.headers.get('Content-Disposition') || '';
        var match = /filename="([^"]+)"/.exec(header);
        return match ? match[1] : fallback;
    }

    function exportReport(format) {
        if (!state.applied || state.busy) {
            return;
        }

        var button = format === 'pdf' ? ref.PdfBtn : ref.XlsxBtn;
        var form = new FormData();
        form.append('action', 'export');
        form.append('report', state.report.key);
        form.append('format', format);
        form.append('csrf_token', CSRF);
        Object.keys(state.applied).forEach(function (name) {
            form.append('filters[' + name + ']', state.applied[name]);
        });

        showError('');
        button.disabled = true;
        button.classList.add('is-working');

        fetch(ENDPOINT, {
            method: 'POST',
            body: form,
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': CSRF }
        }).then(function (res) {
            var type = res.headers.get('Content-Type') || '';
            if (type.indexOf('application/json') !== -1) {
                return parseJson(res).then(function (json) {
                    throw apiError(json.message || 'The export failed.', json.errors, res.status);
                });
            }
            if (!res.ok) {
                throw apiError('The export failed.', {}, res.status);
            }
            return res.blob().then(function (blob) {
                var link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = fileNameFrom(res, 'report.' + format);
                document.body.appendChild(link);
                link.click();
                link.remove();
                window.setTimeout(function () {
                    URL.revokeObjectURL(link.href);
                }, 1000);
            });
        }).catch(function (err) {
            showError(err.message);
        }).then(function () {
            button.classList.remove('is-working');
            button.disabled = !state.data;
        });
    }

    /* ------------------------------------------------------------------
     * Events
     * ---------------------------------------------------------------- */

    ref.FilterForm.addEventListener('submit', function (event) {
        event.preventDefault();
        applyFilters();
    });

    ref.ResetBtn.addEventListener('click', function () {
        if (!state.report) {
            return;
        }
        buildFilters();
        state.applied = null;
        state.data = null;
        state.requestId++;

        if (state.report.required.length) {
            showPlaceholder('Set the required filters (marked *) and press Apply filters.');
        } else {
            applyFilters();
        }
    });

    ref.ClearSearchBtn.addEventListener('click', function () {
        var input = document.getElementById('rptF-search');
        if (input) {
            input.value = '';
            input.focus();
        }
        if (state.applied && state.applied.search) {
            applyFilters();
        }
    });

    ref.PerPage.addEventListener('change', function () {
        state.perPage = parseInt(ref.PerPage.value, 10) || 25;
        if (state.applied) {
            loadPage(1);
        }
    });

    ref.PrintBtn.addEventListener('click', printReport);
    ref.PdfBtn.addEventListener('click', function () {
        exportReport('pdf');
    });
    ref.XlsxBtn.addEventListener('click', function () {
        exportReport('xlsx');
    });

    init();
}());