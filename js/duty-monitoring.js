/**
 * Duty Monitoring - client logic (vanilla JS + Fetch).
 * All data comes from DutyController.php; this file never builds SQL or trusts itself for validation.
 */
(() => {
    'use strict';

    const app = document.getElementById('dutyApp');
    if (!app) { return; }

    const $  = (sel, root = app) => root.querySelector(sel);
    const $$ = (sel, root = app) => Array.from(root.querySelectorAll(sel));

    const CFG = {
        endpoint: app.dataset.endpoint,
        csrf: app.dataset.csrf,
        manager: false, // set from server permissions after lookups load
        role: '',
    };

    const ATT_LABEL = {
        present: 'Present', late: 'Late', absent: 'Absent',
        excused: 'Excused', incomplete: 'Incomplete', not_recorded: 'Not Recorded',
    };
    const STATUS_LABEL = { upcoming: 'Upcoming', ongoing: 'Ongoing', completed: 'Completed', cancelled: 'Cancelled' };
    const REPORT_LABEL = { submitted: 'Submitted', reviewed: 'Reviewed', revision_required: 'Revision Required' };

    const state = {
        page: 1,
        perPage: 10,
        total: 0,
        lookups: { categories: [], terms: [], officers: [] },
        perms: {},
        me: {},
        detailId: 0,
        detail: null,
        tab: 'overview',
        formOfficers: [],
        menuDutyId: 0,
        rows: [],
    };

    /* ------------------------------------------------------------------
     * Utilities
     * ---------------------------------------------------------------- */
    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    const fmtDate = (s) => {
        if (!s) { return '-'; }
        const [y, m, d] = s.split('-').map(Number);
        return new Date(y, m - 1, d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    };
    const fmtTime = (s) => {
        if (!s) { return '-'; }
        const [h, m] = s.split(':').map(Number);
        return new Date(2000, 0, 1, h, m).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
    };
    const fmtStamp = (s) => {
        if (!s) { return '-'; }
        const d = new Date(String(s).replace(' ', 'T'));
        return isNaN(d) ? s : d.toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    };
    const hhmm = (s) => (s ? String(s).slice(0, 5) : '');
    const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
    const dutyCode = (id) => 'DUTY-' + String(id).padStart(4, '0');
    const badge = (kind, label) => `<span class="duty-badge duty-badge--${esc(kind)}">${esc(label)}</span>`;

    function toast(message, isError = false) {
        const el = document.createElement('div');
        el.className = 'duty-toast ' + (isError ? 'duty-toast--error' : 'duty-toast--success');
        el.textContent = message;
        $('#dutyToasts').appendChild(el);
        setTimeout(() => el.remove(), isError ? 9000 : 4000);
    }

    function toForm(obj) {
        const fd = new FormData();
        Object.entries(obj).forEach(([k, v]) => {
            if (v === null || v === undefined) { return; }
            fd.append(k, typeof v === 'object' ? JSON.stringify(v) : v);
        });
        return fd;
    }

    async function api(action, { params = {}, body = null } = {}) {
        const qs = new URLSearchParams({ action });
        Object.entries(params).forEach(([k, v]) => { if (v !== '' && v !== null && v !== undefined && v !== 0) { qs.set(k, v); } });
        const opts = { credentials: 'same-origin', headers: { 'X-CSRF-Token': CFG.csrf, 'X-Requested-With': 'XMLHttpRequest' } };
        if (body) {
            opts.method = 'POST';
            opts.body = body instanceof FormData ? body : toForm(body);
        }
        const res = await fetch(`${CFG.endpoint}?${qs.toString()}`, opts);
        let json;
        try { json = await res.json(); } catch (e) { throw new Error('Unexpected server response.'); }
        if (!json.success) { throw new Error(json.message || 'Request failed.'); }
        return json.data;
    }

    const run = async (fn) => {
        try { return await fn(); } catch (e) { toast(e.message, true); return null; }
    };

    /* ------------------------------------------------------------------
     * Modals + confirm dialog
     * ---------------------------------------------------------------- */
    function openModal(el) {
        el.hidden = false;
        document.body.style.overflow = 'hidden';
    }
    function closeModal(el) {
        el.hidden = true;
        if (!$$('.duty-modal').some((m) => !m.hidden)) { document.body.style.overflow = ''; }
    }

    let confirmResolve = null;
    function confirmDialog(title, message, okLabel = 'Confirm', withReason = false, danger = false) {
        $('#confirmTitle').textContent = title;
        $('#confirmMessage').textContent = message;
        $('#confirmYes').textContent = okLabel;
        $('#confirmYes').className = 'duty-btn ' + (danger ? 'duty-btn--danger' : 'duty-btn--primary');
        $('#confirmReasonWrap').hidden = !withReason;
        $('#confirmReason').value = '';
        openModal($('#dutyConfirm'));
        return new Promise((resolve) => { confirmResolve = resolve; });
    }
    function finishConfirm(ok) {
        const reason = $('#confirmReason').value.trim();
        closeModal($('#dutyConfirm'));
        if (confirmResolve) { confirmResolve({ ok, reason }); confirmResolve = null; }
    }
    $('#confirmYes').addEventListener('click', () => finishConfirm(true));
    $('#confirmNo').addEventListener('click', () => finishConfirm(false));

    app.addEventListener('click', (e) => {
        if (e.target.closest('[data-close]')) {
            closeModal(e.target.closest('.duty-modal'));
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') { return; }
        if (!$('#dutyConfirm').hidden) { finishConfirm(false); return; }
        const open = $$('.duty-modal').filter((m) => !m.hidden).pop();
        if (open) { closeModal(open); }
        hideMenu();
    });

    /* ------------------------------------------------------------------
     * Lookups + filters
     * ---------------------------------------------------------------- */
    const fill = (sel, items, valueKey, labelKey, first) => {
        if (!sel) { return; }
        sel.innerHTML = (first !== undefined ? `<option value="">${esc(first)}</option>` : '')
            + items.map((i) => `<option value="${esc(i[valueKey])}">${esc(i[labelKey])}</option>`).join('');
    };

    async function loadLookups() {
        const data = await api('lookups');
        state.lookups = data;
        state.perms = data.permissions;
        state.me = data.me;
        fill($('#fOfficer'), data.officers, 'officer_id', 'full_name', 'All Officers');
        fill($('#fCategory'), data.categories, 'category_id', 'category_name', 'All Categories');
        fill($('#fTerm'), data.terms, 'term_id', 'term_name', 'All Terms');
        fill($('#formCategory'), data.categories, 'category_id', 'category_name');
        fill($('#formTerm'), data.terms, 'term_id', 'term_name');

        CFG.manager = !!data.permissions.manage;
        CFG.role = data.me.role;
        $('#dutyCreateBtn').hidden = !CFG.manager;
        $('#fOfficer').hidden = !data.permissions.view_all;
    }

    function filters() {
        const f = {
            q: $('#dutySearch').value.trim(),
            attendance: $('#fAttendance').value,
            status: $('#fStatus').value,
            date: $('#fDate').value,
            officer: $('#fOfficer') ? $('#fOfficer').value : '',
            category: $('#fCategory').value,
            term: $('#fTerm').value,
        };
        if (f.date === 'custom') {
            f.from = $('#fFrom').value;
            f.to = $('#fTo').value;
        }
        return f;
    }

    let debounceTimer;
    $('#dutySearch').addEventListener('input', () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => { state.page = 1; refresh(); }, 300);
    });
    ['#fAttendance', '#fStatus', '#fDate', '#fOfficer', '#fCategory', '#fTerm', '#fFrom', '#fTo'].forEach((s) => {
        const el = $(s);
        if (!el) { return; }
        el.addEventListener('change', () => {
            if (s === '#fDate') { $('#fRange').hidden = el.value !== 'custom'; }
            state.page = 1;
            refresh();
        });
    });

    /* ------------------------------------------------------------------
     * List + summary + pagination
     * ---------------------------------------------------------------- */
    async function refresh() {
        const f = filters();
        const data = await run(() => Promise.all([
            api('list', { params: { ...f, page: state.page } }),
            api('summary', { params: f }),
        ]));
        if (!data) { return; }
        const [list, sum] = data;
        state.rows = list.rows;
        state.total = list.total;
        renderRows();
        renderSummary(sum);
        renderPagination();
    }

    function renderSummary(s) {
        const card = (label, n, extra = '') => `<div class="duty-stat${extra}"><span class="duty-stat__label">${label}</span><span class="duty-stat__value">${n}</span></div>`;
        $('#dutySummary').innerHTML = [
            card('Total Duties', s.total), card('Upcoming', s.upcoming), card('Ongoing', s.ongoing), card('Completed', s.completed),
            card('Assigned Officers', s.assigned), card('Present', s.present), card('Late', s.late),
            card('Absent', s.absent, ' duty-stat--danger' + (s.absent > 0 ? ' is-active' : '')),
        ].join('');
    }

    function officersCell(list) {
        if (!list.length) { return '<span class="duty-muted">None assigned</span>'; }
        const avatars = list.slice(0, 3).map((o) => `<span class="duty-avatar duty-avatar--sm" title="${esc(o.full_name)}">${esc(initials(o.full_name))}</span>`).join('');
        const more = list.length > 1 ? ` <span class="duty-muted">+${list.length - 1} more</span>` : '';
        return `<div class="duty-assignees"><div class="duty-avatars">${avatars}</div>
            <span class="duty-assignees__name">${esc(list[0].full_name)}${more}</span></div>`;
    }

    function attendanceCell(att) {
        const parts = Object.keys(ATT_LABEL).filter((k) => att[k]).map((k) => badge(k, `${ATT_LABEL[k]} ${att[k]}`));
        return parts.length ? `<div class="duty-badges">${parts.join('')}</div>` : '<span class="duty-muted">-</span>';
    }

    function canEdit(status) {
        return CFG.manager && (!['cancelled', 'completed'].includes(status) || CFG.role === 'superadmin');
    }

    function renderRows() {
        const body = $('#dutyRows');
        if (!state.rows.length) {
            body.innerHTML = '<tr><td colspan="7" class="duty-empty">No duty schedules match your filters.</td></tr>';
            return;
        }
        body.innerHTML = state.rows.map((d) => {
            const st = d.derived_status;
            return `<tr data-id="${d.duty_id}">
                <td data-label="Duty" class="duty-main">
                    <div class="duty-main__title">${esc(d.duty_title)}</div>
                    <div class="duty-main__desc"><span class="duty-id">${dutyCode(d.duty_id)}</span>${esc(d.duty_description)}</div>
                </td>
                <td data-label="Officers">${officersCell(d.officers)}</td>
                <td data-label="Date &amp; Time"><div class="duty-due__date">${fmtDate(d.duty_date)}</div>
                    <div class="duty-due__time">${fmtTime(d.start_time)} - ${fmtTime(d.end_time)}</div></td>
                <td data-label="Venue">${esc(d.venue)}</td>
                <td data-label="Attendance">${attendanceCell(d.attendance)}</td>
                <td data-label="Status">${badge(st, STATUS_LABEL[st] || st)}</td>
                <td data-label="Actions" class="duty-col-actions"><div class="duty-actions">
                    <button type="button" class="duty-btn duty-btn--outline duty-btn--sm" data-act="view"><i class="fa-solid fa-eye" aria-hidden="true"></i> View</button>
                    ${canEdit(st) ? '<button type="button" class="duty-btn duty-btn--outline duty-btn--sm" data-act="edit"><i class="fa-solid fa-pen" aria-hidden="true"></i> Edit</button>' : ''}
                    ${CFG.manager ? '<button type="button" class="duty-btn duty-btn--outline duty-btn--sm" data-act="more" aria-haspopup="menu"><i class="fa-solid fa-ellipsis" aria-hidden="true"></i> More</button>' : ''}
                </div></td>
            </tr>`;
        }).join('');
    }

    function renderPagination() {
        const pages = Math.max(1, Math.ceil(state.total / state.perPage));
        const from = state.total ? (state.page - 1) * state.perPage + 1 : 0;
        const to = Math.min(state.total, (state.page - 1) * state.perPage + state.rows.length);
        $('#dutyPageInfo').textContent = `Showing ${from}-${to} of ${state.total} duty schedule${state.total === 1 ? '' : 's'}`;
        $('#dutyPageNum').textContent = `Page ${state.page} of ${pages}`;
        $('#dutyPrev').disabled = state.page <= 1;
        $('#dutyNext').disabled = state.page >= pages;
    }
    $('#dutyPrev').addEventListener('click', () => { state.page = Math.max(1, state.page - 1); refresh(); });
    $('#dutyNext').addEventListener('click', () => { state.page += 1; refresh(); });

    /* ------------------------------------------------------------------
     * Row actions + More menu
     * ---------------------------------------------------------------- */
    const menu = $('#dutyMenu');
    function hideMenu() { menu.hidden = true; }

    $('#dutyRows').addEventListener('click', (e) => {
        const btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        const id = Number(btn.closest('tr').dataset.id);
        const row = state.rows.find((r) => r.duty_id == id);
        if (btn.dataset.act === 'view') { openDetail(id); }
        if (btn.dataset.act === 'edit') { openForm(id); }
        if (btn.dataset.act === 'more') {
            e.stopPropagation();
            showMenu(btn, row);
        }
    });

    function showMenu(anchor, row) {
        const st = row.derived_status;
        const items = [];
        if (st !== 'cancelled') { items.push(['attendance', 'Record Attendance', false, 'fa-clipboard-check']); }
        if (st === 'ongoing') { items.push(['complete', 'Complete Duty', false, 'fa-circle-check']); }
        if (st === 'upcoming' || st === 'ongoing') { items.push(['cancel', 'Cancel Duty', true, 'fa-ban']); }
        if (!items.length) { items.push(['view', 'View Details', false, 'fa-eye']); }

        state.menuDutyId = row.duty_id;
        menu.innerHTML = items.map(([a, l, danger, icon]) => `<button type="button" role="menuitem" data-m="${a}" class="duty-menu__item${danger ? ' duty-menu__item--danger' : ''}"><i class="fa-solid ${icon}" aria-hidden="true"></i> ${l}</button>`).join('');
        const r = anchor.getBoundingClientRect();
        menu.hidden = false;
        const w = menu.offsetWidth;
        menu.style.top = `${Math.min(r.bottom + 4, window.innerHeight - menu.offsetHeight - 8)}px`;
        menu.style.left = `${Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8))}px`;
    }
    document.addEventListener('click', (e) => { if (!menu.contains(e.target)) { hideMenu(); } });
    window.addEventListener('scroll', hideMenu, true);
    window.addEventListener('resize', hideMenu);

    menu.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-m]');
        if (!btn) { return; }
        const id = state.menuDutyId;
        hideMenu();
        if (btn.dataset.m === 'view') { openDetail(id); }
        if (btn.dataset.m === 'attendance') { openDetail(id, 'attendance'); }
        if (btn.dataset.m === 'complete') {
            const { ok } = await confirmDialog('Complete duty', 'Mark this duty as completed? Officers who are still Not Recorded will stay that way.', 'Mark Completed');
            if (ok) { await mutate('complete', { duty_id: id }); }
        }
        if (btn.dataset.m === 'cancel') {
            const { ok, reason } = await confirmDialog('Cancel duty', 'Cancel this duty schedule? This cannot be undone.', 'Cancel Duty', true, true);
            if (ok) { await mutate('cancel', { duty_id: id, reason }); }
        }
    });

    async function mutate(action, body, reopen = false) {
        const res = await run(() => api(action, { body }));
        if (res === null) { return null; }
        toast('Saved.');
        await refresh();
        if (reopen || !$('#dutyDetailModal').hidden) { await openDetail(state.detailId || body.duty_id, state.tab); }
        return res;
    }

    /* ------------------------------------------------------------------
     * Create / edit form
     * ---------------------------------------------------------------- */
    const form = $('#dutyForm');

    function renderAssignList() {
        const taken = new Set(state.formOfficers.map((o) => String(o.officer_id)));
        const available = state.lookups.officers.filter((o) => !taken.has(String(o.officer_id)));
        $('#officerPicker').innerHTML = available.length
            ? available.map((o) => `<option value="${o.officer_id}">${esc(o.full_name)}${o.position ? ' - ' + esc(o.position) : ''}</option>`).join('')
            : '<option value="">All officers added</option>';
        $('#officerAddBtn').disabled = !available.length;

        $('#assignList').innerHTML = state.formOfficers.length
            ? state.formOfficers.map((o, i) => `<div class="duty-assign__row" data-i="${i}">
                    <div class="duty-assign__who">
                        <span class="duty-avatar duty-avatar--sm">${esc(initials(o.full_name))}</span>
                        <span class="duty-assign__text">${esc(o.full_name)}${o.position ? `<small>${esc(o.position)}</small>` : ''}</span>
                    </div>
                    <input type="text" class="duty-input" data-f="responsibility" maxlength="255" placeholder="Responsibility" value="${esc(o.responsibility)}">
                    <input type="text" class="duty-input" data-f="remarks" placeholder="Remarks (optional)" value="${esc(o.remarks)}">
                    <button type="button" class="duty-icon-btn duty-icon-btn--danger" data-remove="${i}" title="Remove officer" aria-label="Remove ${esc(o.full_name)}"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                </div>`).join('')
            : '<div class="duty-assign__empty">No officers assigned yet.</div>';
    }

    $('#officerAddBtn').addEventListener('click', () => {
        const id = $('#officerPicker').value;
        const o = state.lookups.officers.find((x) => String(x.officer_id) === id);
        if (!o) { return; }
        state.formOfficers.push({ officer_id: o.officer_id, full_name: o.full_name, position: o.position || '', responsibility: '', remarks: '' });
        renderAssignList();
    });
    $('#assignList').addEventListener('input', (e) => {
        const row = e.target.closest('[data-i]');
        if (row && e.target.dataset.f) { state.formOfficers[Number(row.dataset.i)][e.target.dataset.f] = e.target.value; }
    });
    $('#assignList').addEventListener('click', (e) => {
        const b = e.target.closest('[data-remove]');
        if (b) { state.formOfficers.splice(Number(b.dataset.remove), 1); renderAssignList(); }
    });

    function showFormError(msg) {
        const el = $('#dutyFormError');
        el.hidden = !msg;
        el.textContent = msg || '';
        if (msg) { el.scrollIntoView({ block: 'nearest' }); }
    }

    async function openForm(id = 0) {
        form.reset();
        showFormError('');
        state.formOfficers = [];
        $('#dutyId').value = id;
        $('#dutyFormTitle').textContent = id ? 'Edit Duty Schedule' : 'Create Duty Schedule';
        $('#dutySubmitBtn').textContent = id ? 'Update Duty' : 'Create Duty';

        if (id) {
            const data = await run(() => api('get', { params: { id } }));
            if (!data) { return; }
            const d = data.duty;
            form.duty_title.value = d.duty_title;
            form.duty_description.value = d.duty_description;
            form.additional_instructions.value = d.additional_instructions || '';
            form.category_id.value = d.category_id;
            form.term_id.value = d.term_id;
            form.duty_date.value = d.duty_date;
            form.start_time.value = hhmm(d.start_time);
            form.end_time.value = hhmm(d.end_time);
            form.venue.value = d.venue;
            state.formOfficers = data.assignments.map((a) => ({
                officer_id: a.officer_id, full_name: a.officer_name, position: a.officer_position || '',
                responsibility: a.responsibility || '', remarks: a.assignment_remarks || '',
            }));
        }
        renderAssignList();
        openModal($('#dutyFormModal'));
    }
    $('#dutyCreateBtn')?.addEventListener('click', () => openForm(0));

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const v = (n) => form.elements[n].value.trim();
        const errors = [];
        if (!v('duty_title')) { errors.push('Duty title is required.'); }
        if (!v('duty_description')) { errors.push('Duty description is required.'); }
        if (!v('category_id')) { errors.push('Choose a duty category.'); }
        if (!v('term_id')) { errors.push('Choose an academic term.'); }
        if (!v('duty_date')) { errors.push('Duty date is required.'); }
        if (!v('venue')) { errors.push('Venue is required.'); }
        if (!v('start_time') || !v('end_time')) { errors.push('Start and end times are required.'); }
        else if (v('end_time') <= v('start_time')) { errors.push('End time must be later than start time.'); }
        if (!state.formOfficers.length) { errors.push('Assign at least one officer.'); }
        if (errors.length) { showFormError(errors.join(' ')); return; }
        showFormError('');

        const fd = new FormData(form);
        fd.append('officers', JSON.stringify(state.formOfficers.map((o) => ({
            officer_id: o.officer_id, responsibility: o.responsibility.trim(), remarks: o.remarks.trim(),
        }))));

        const btn = $('#dutySubmitBtn');
        btn.disabled = true;
        try {
            const res = await api('save', { body: fd });
            toast(Number($('#dutyId').value) ? 'Duty schedule updated.' : 'Duty schedule created.');
            closeModal($('#dutyFormModal'));
            await refresh();
            if (!$('#dutyDetailModal').hidden) { await openDetail(res.duty_id, state.tab); }
        } catch (err) {
            showFormError(err.message);
        } finally {
            btn.disabled = false;
        }
    });

    /* ------------------------------------------------------------------
     * Details modal
     * ---------------------------------------------------------------- */
    async function openDetail(id, tab = 'overview') {
        const data = await run(() => api('get', { params: { id } }));
        if (!data) { return; }
        state.detailId = id;
        state.detail = data;
        state.tab = tab;
        $('#historyTab').hidden = !data.permissions.history;
        renderDetail();
        openModal($('#dutyDetailModal'));
    }

    $('#detailTabs').addEventListener('click', (e) => {
        const t = e.target.closest('[data-tab]');
        if (t) { state.tab = t.dataset.tab; renderDetail(); }
    });

    function renderDetail() {
        const { duty: d } = state.detail;
        $('#detailTitle').textContent = `${dutyCode(d.duty_id)} - ${d.duty_title}`;
        $$('.duty-tab', $('#detailTabs')).forEach((t) => t.classList.toggle('is-active', t.dataset.tab === state.tab));
        const view = { overview: viewOverview, attendance: viewAttendance, reports: viewReports, history: viewHistory }[state.tab];
        $('#detailBody').innerHTML = view();
    }

    function attSummaryBadges(s) {
        return `<div class="duty-att-summary">
            <span class="duty-badge">Total Assigned ${s.total}</span>
            ${Object.keys(ATT_LABEL).map((k) => badge(k, `${ATT_LABEL[k]} ${s[k]}`)).join('')}
        </div>`;
    }

    function viewOverview() {
        const { duty: d, assignments: a, summary } = state.detail;
        return `<dl class="duty-details">
                <div><dt>Duty ID</dt><dd>${dutyCode(d.duty_id)}</dd></div>
                <div><dt>Status</dt><dd>${badge(d.derived_status, STATUS_LABEL[d.derived_status])}</dd></div>
                <div><dt>Category</dt><dd>${esc(d.category_name)}</dd></div>
                <div><dt>Date</dt><dd>${fmtDate(d.duty_date)}</dd></div>
                <div><dt>Scheduled Time</dt><dd>${fmtTime(d.start_time)} - ${fmtTime(d.end_time)}</dd></div>
                <div><dt>Venue</dt><dd>${esc(d.venue)}</dd></div>
                <div><dt>Academic Term</dt><dd>${esc(d.term_name)}</dd></div>
                <div><dt>Created By</dt><dd>${esc(d.created_by_name || '-')}</dd></div>
                <div><dt>Created</dt><dd>${fmtStamp(d.created_at)}</dd></div>
                <div><dt>Last Updated</dt><dd>${fmtStamp(d.updated_at)}</dd></div>
                ${d.completed_at ? `<div><dt>Completed</dt><dd>${fmtStamp(d.completed_at)} by ${esc(d.completed_by_name || '-')}</dd></div>` : ''}
                <div class="is-wide"><dt>Description</dt><dd>${esc(d.duty_description)}</dd></div>
                ${d.additional_instructions ? `<div class="is-wide"><dt>Additional Instructions</dt><dd>${esc(d.additional_instructions)}</dd></div>` : ''}
            </dl>
            <h3 class="duty-section-title">Attendance Summary</h3>
            ${attSummaryBadges(summary)}
            <h3 class="duty-section-title">Assigned Officers</h3>
            <div class="duty-mini-table-wrap"><table class="duty-mini-table">
                <thead><tr><th>Officer</th><th>Position</th><th>Responsibility</th><th>Remarks</th><th>Attendance</th></tr></thead>
                <tbody>${a.map((x) => `<tr>
                    <td>${esc(x.officer_name)}</td><td>${esc(x.officer_position || '-')}</td>
                    <td>${esc(x.responsibility || '-')}</td><td>${esc(x.assignment_remarks || '-')}</td>
                    <td>${badge(x.attendance_status, ATT_LABEL[x.attendance_status])}</td></tr>`).join('')}</tbody>
            </table></div>`;
    }

    function viewAttendance() {
        const { duty: d, assignments, summary } = state.detail;
        const canRecord = state.detail.permissions.attendance && d.derived_status !== 'cancelled';
        const sched = `${fmtTime(d.start_time)} - ${fmtTime(d.end_time)}`;
        const opts = (cur) => Object.keys(ATT_LABEL).map((k) => `<option value="${k}"${k === cur ? ' selected' : ''}>${ATT_LABEL[k]}</option>`).join('');

        const rows = assignments.map((a) => {
            const meta = a.recorded_at ? `<div class="duty-cell-sub">Recorded by ${esc(a.recorded_by_name || '-')}, ${fmtStamp(a.recorded_at)}</div>` : '';
            if (!canRecord) {
                return `<tr><td>${esc(a.officer_name)}${meta}</td><td>${sched}</td><td>${fmtTime(a.time_in)}</td><td>${fmtTime(a.time_out)}</td>
                    <td>${badge(a.attendance_status, ATT_LABEL[a.attendance_status])}</td><td>${esc(a.attendance_remarks || '-')}</td><td></td></tr>`;
            }
            const noTimes = ['absent', 'excused', 'not_recorded'].includes(a.attendance_status);
            return `<tr data-aid="${a.assignment_id}">
                <td>${esc(a.officer_name)}${meta}</td><td>${sched}</td>
                <td><input type="time" class="duty-input att-in" value="${hhmm(a.time_in)}"${noTimes ? ' disabled' : ''}></td>
                <td><input type="time" class="duty-input att-out" value="${hhmm(a.time_out)}"${noTimes ? ' disabled' : ''}></td>
                <td><select class="duty-input att-status">${opts(a.attendance_status)}</select></td>
                <td><input type="text" class="duty-input att-remarks" value="${esc(a.attendance_remarks || '')}" placeholder="Remarks"></td>
                <td><button type="button" class="duty-btn duty-btn--primary duty-btn--sm" data-act="save-att">Save</button></td></tr>`;
        }).join('');

        return `${attSummaryBadges(summary)}
            ${d.derived_status === 'upcoming' ? '<p class="duty-note">This duty has not started yet. Attendance can be recorded once it starts (officers may be marked Excused in advance).</p>' : ''}
            ${d.derived_status === 'cancelled' ? '<p class="duty-note">This duty was cancelled, so attendance is locked.</p>' : ''}
            <div class="duty-mini-table-wrap"><table class="duty-mini-table">
                <thead><tr><th>Officer</th><th>Scheduled Time</th><th>Time In</th><th>Time Out</th><th>Attendance</th><th>Remarks</th><th></th></tr></thead>
                <tbody>${rows || '<tr><td colspan="7" class="duty-empty">No officers assigned.</td></tr>'}</tbody>
            </table></div>
            ${canRecord ? '<p class="duty-cell-sub">Present is saved as Late automatically if Time In is past the start time plus the grace period.</p>' : ''}`;
    }

    function viewReports() {
        const { duty: d, assignments, permissions: p } = state.detail;
        const open = ['ongoing', 'completed'].includes(d.derived_status);
        if (!assignments.length) { return '<p class="duty-empty">No officers assigned.</p>'; }

        return assignments.map((a) => {
            const hasReport = !!a.report_id;
            const canSubmit = (a.is_mine || p.manage) && open && a.report_status !== 'reviewed';
            const canReview = p.review && hasReport && !a.is_mine && a.report_status === 'submitted';
            const files = a.attachments.map((f) => `<a href="${esc(CFG.endpoint)}?action=download&id=${f.attachment_id}">${esc(f.file_name)}</a>`).join(', ');

            return `<div class="duty-report" data-aid="${a.assignment_id}" data-rid="${a.report_id || ''}">
                <div class="duty-report__head">
                    <strong>${esc(a.officer_name)}</strong>
                    ${hasReport ? badge(a.report_status, REPORT_LABEL[a.report_status]) : badge('not_recorded', 'Not Submitted')}
                </div>
                ${hasReport ? `
                    <div class="duty-report__label">Accomplishment</div><p>${esc(a.accomplishment_description)}</p>
                    ${a.challenges_encountered ? `<div class="duty-report__label">Challenges</div><p>${esc(a.challenges_encountered)}</p>` : ''}
                    ${files ? `<div class="duty-report__label">Attachments</div><p>${files}</p>` : ''}
                    <div class="duty-cell-sub">Submitted ${fmtStamp(a.submitted_at)} by ${esc(a.submitted_by_name || '-')}</div>
                    ${a.reviewer_remarks ? `<div class="duty-report__label">Reviewer remarks${a.reviewer_name ? ' (' + esc(a.reviewer_name) + ')' : ''}</div><p>${esc(a.reviewer_remarks)}</p>` : ''}
                ` : '<p class="duty-cell-sub">No accomplishment report yet.</p>'}
                ${!open ? '<div class="duty-cell-sub">Reports can be submitted once the duty has started.</div>' : ''}
                ${p.review && hasReport && a.is_mine ? '<div class="duty-cell-sub">You cannot review your own report.</div>' : ''}

                ${canSubmit ? `<div class="duty-report__buttons"><button type="button" class="duty-btn duty-btn--sm" data-act="toggle-report">${hasReport ? 'Edit Report' : 'Submit Report'}</button></div>
                    <form class="duty-report__form" data-form="report" hidden>
                        <label class="duty-field"><span>Accomplishment Description <b>*</b></span>
                            <textarea name="accomplishment_description" class="duty-input" rows="3" required>${esc(a.accomplishment_description || '')}</textarea></label>
                        <label class="duty-field"><span>Challenges Encountered</span>
                            <textarea name="challenges_encountered" class="duty-input" rows="2">${esc(a.challenges_encountered || '')}</textarea></label>
                        <label class="duty-field"><span>Supporting Attachments (PDF, JPG, PNG, DOC, DOCX; max 5 MB each)</span>
                            <input type="file" name="attachments[]" class="duty-input" multiple accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"></label>
                        <div class="duty-report__buttons"><button type="submit" class="duty-btn duty-btn--primary duty-btn--sm">Save Report</button></div>
                    </form>` : ''}

                ${canReview ? `<div class="duty-report__review">
                        <label class="duty-field"><span>Reviewer Remarks</span><textarea class="duty-input rv-remarks" rows="2"></textarea></label>
                        <div class="duty-report__buttons">
                            <button type="button" class="duty-btn duty-btn--primary duty-btn--sm" data-act="review" data-status="reviewed">Mark as Reviewed</button>
                            <button type="button" class="duty-btn duty-btn--sm" data-act="review" data-status="revision_required">Request Revision</button>
                        </div></div>` : ''}
            </div>`;
        }).join('');
    }

    function viewHistory() {
        const logs = state.detail.history;
        if (!logs.length) { return '<p class="duty-empty">No activity recorded yet.</p>'; }
        return `<ul class="duty-history">${logs.map((l) => `<li>${esc(l.action_description)}
            <span class="duty-history__meta">${esc(l.action_type)} &middot; ${esc(l.user_name || 'Unknown user')} &middot; ${fmtStamp(l.created_at)}</span></li>`).join('')}</ul>`;
    }

    /* Detail body interactions (attendance rows, reports, reviews) */
    const detailBody = $('#detailBody');

    detailBody.addEventListener('change', (e) => {
        if (!e.target.classList.contains('att-status')) { return; }
        const tr = e.target.closest('tr');
        const noTimes = ['absent', 'excused', 'not_recorded'].includes(e.target.value);
        ['.att-in', '.att-out'].forEach((s) => {
            const el = $(s, tr);
            el.disabled = noTimes;
            if (noTimes) { el.value = ''; }
        });
    });

    detailBody.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-act]');
        if (!btn) { return; }

        if (btn.dataset.act === 'save-att') {
            const tr = btn.closest('tr');
            const status = $('.att-status', tr).value;
            if (status === 'not_recorded') {
                const { ok } = await confirmDialog('Reset attendance', 'Reset this officer to Not Recorded? The change is kept in the activity history.', 'Reset');
                if (!ok) { return; }
            }
            btn.disabled = true;
            const res = await run(() => api('attendance', { body: {
                assignment_id: tr.dataset.aid, status,
                time_in: $('.att-in', tr).value, time_out: $('.att-out', tr).value, remarks: $('.att-remarks', tr).value,
            } }));
            btn.disabled = false;
            if (res) {
                toast(res.status !== status ? `Saved as ${ATT_LABEL[res.status]} (past the grace period).` : 'Attendance saved.');
                await refresh();
                await openDetail(state.detailId, 'attendance');
            }
        }

        if (btn.dataset.act === 'toggle-report') {
            const f = $('[data-form="report"]', btn.closest('.duty-report'));
            f.hidden = !f.hidden;
        }

        if (btn.dataset.act === 'review') {
            const card = btn.closest('.duty-report');
            const remarks = $('.rv-remarks', card).value.trim();
            if (btn.dataset.status === 'revision_required' && !remarks) { toast('Add remarks explaining the requested revision.', true); return; }
            const res = await run(() => api('review', { body: { report_id: card.dataset.rid, status: btn.dataset.status, remarks } }));
            if (res !== null) { toast('Review saved.'); await openDetail(state.detailId, 'reports'); }
        }
    });

    detailBody.addEventListener('submit', async (e) => {
        const f = e.target.closest('[data-form="report"]');
        if (!f) { return; }
        e.preventDefault();
        const fd = new FormData(f);
        if (!String(fd.get('accomplishment_description')).trim()) { toast('Please describe what was accomplished.', true); return; }
        fd.append('assignment_id', f.closest('.duty-report').dataset.aid);
        const btn = $('button[type="submit"]', f);
        btn.disabled = true;
        const res = await run(() => api('report', { body: fd }));
        btn.disabled = false;
        if (res) { toast('Accomplishment report saved.'); await openDetail(state.detailId, 'reports'); }
    });

    /* ------------------------------------------------------------------
     * Init
     * ---------------------------------------------------------------- */
    (async () => {
        await run(loadLookups);
        await refresh();
    })();
})();