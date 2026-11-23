/**
 * Task Management module (vanilla JS).
 * Talks to controllers/TaskController.php and renders into the markup of views/task-management.php.
 * Safe to load more than once: the module binds itself a single time per page render.
 */
(function () {
    'use strict';

    var root = document.getElementById('tskModule');
    if (!root || root.dataset.bound === '1') {
        return;
    }
    root.dataset.bound = '1';

    var endpoint = root.dataset.endpoint;
    var csrf = root.dataset.csrf;

    var STATUS = { pending: 'Pending', in_progress: 'In Progress', completed: 'Completed', cancelled: 'Cancelled' };
    var PRIORITY = { low: 'Low', medium: 'Medium', high: 'High', urgent: 'Urgent' };
    var ASSIGN_STATUS = { pending: 'Pending', in_progress: 'In Progress', completed: 'Completed' };

    var state = {
        page: 1,
        perPage: 10,
        requestId: 0,
        rows: {},
        perms: {},
        me: {},
        officers: [],
        currentId: null,
        confirmResolve: null,
        menuTaskId: null
    };

    /* ------------------------------------------------------------------
     * Helpers
     * ---------------------------------------------------------------- */

    function $(selector, ctx) {
        return (ctx || root).querySelector(selector);
    }

    function $$(selector, ctx) {
        return Array.prototype.slice.call((ctx || root).querySelectorAll(selector));
    }

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function pad(id) {
        return 'TSK-' + String(id).padStart(4, '0');
    }

    function initials(name) {
        var parts = String(name || '?').trim().split(/\s+/);
        return ((parts[0] || '?').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase();
    }

    function fmtDate(value) {
        if (!value) { return '-'; }
        var p = String(value).substring(0, 10).split('-');
        var d = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
        return d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function fmtTime(value) {
        if (!value) { return ''; }
        var p = String(value).split(':');
        var h = Number(p[0]);
        return ((h % 12) || 12) + ':' + p[1] + ' ' + (h >= 12 ? 'PM' : 'AM');
    }

    function fmtDateTime(value) {
        if (!value) { return '-'; }
        var d = new Date(String(value).replace(' ', 'T'));
        if (isNaN(d.getTime())) { return esc(value); }
        return d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) + ' ' +
            d.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
    }

    function debounce(fn, wait) {
        var timer;
        return function () {
            var args = arguments;
            clearTimeout(timer);
            timer = setTimeout(function () { fn.apply(null, args); }, wait);
        };
    }

    function formData(obj) {
        var fd = new FormData();
        Object.keys(obj).forEach(function (k) { fd.append(k, obj[k]); });
        return fd;
    }

    function api(action, opts) {
        opts = opts || {};
        var url = endpoint + '?action=' + encodeURIComponent(action);
        var init = { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } };

        if (opts.params) {
            url += '&' + new URLSearchParams(opts.params).toString();
        }
        if (opts.body) {
            init.method = 'POST';
            init.body = opts.body;
            init.headers['X-CSRF-Token'] = csrf;
        }

        return fetch(url, init)
            .then(function (r) {
                return r.json().catch(function () {
                    return { success: false, message: 'Unexpected server response.', errors: {} };
                });
            })
            .catch(function () {
                return { success: false, message: 'Network error. Please check your connection.', errors: {} };
            });
    }

    function toast(message, type) {
        var box = $('#tskToasts');
        var el = document.createElement('div');
        el.className = 'tsk-toast tsk-toast--' + (type || 'success');
        el.textContent = message;
        box.appendChild(el);
        setTimeout(function () { el.remove(); }, 4200);
    }

    /* ------------------------------------------------------------------
     * Modals and confirmation
     * ---------------------------------------------------------------- */

    function openModal(el) {
        el.classList.add('is-open');
        el.setAttribute('aria-hidden', 'false');
        document.body.classList.add('tsk-lock');
    }

    function closeModal(el) {
        el.classList.remove('is-open');
        el.setAttribute('aria-hidden', 'true');
        if (!$$('.tsk-modal.is-open').length) {
            document.body.classList.remove('tsk-lock');
        }
    }

    function confirmDialog(message, label, danger) {
        return new Promise(function (resolve) {
            $('#tskConfirmMessage').textContent = message;
            var yes = $('#tskConfirmYes');
            yes.textContent = label || 'Confirm';
            yes.className = 'tsk-btn ' + (danger ? 'tsk-btn--danger' : 'tsk-btn--primary');
            state.confirmResolve = resolve;
            openModal($('#tskConfirmModal'));
        });
    }

    function settleConfirm(result) {
        closeModal($('#tskConfirmModal'));
        if (state.confirmResolve) {
            state.confirmResolve(result);
            state.confirmResolve = null;
        }
    }

    $('#tskConfirmYes').addEventListener('click', function () { settleConfirm(true); });
    $('#tskConfirmNo').addEventListener('click', function () { settleConfirm(false); });

    root.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close]');
        if (closer) {
            var modal = closer.closest('.tsk-modal');
            if (modal && modal.id === 'tskConfirmModal') {
                settleConfirm(false);
            } else if (modal) {
                closeModal(modal);
            }
            return;
        }
        // Clicking the dark backdrop closes the read-only details view only.
        if (e.target.id === 'tskViewModal') {
            closeModal(e.target);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !document.body.contains(root)) { return; }
        closeMenu();
        var open = $$('.tsk-modal.is-open');
        if (!open.length) { return; }
        var top = open[open.length - 1];
        if (top.id === 'tskConfirmModal') { settleConfirm(false); } else { closeModal(top); }
    });

    /* ------------------------------------------------------------------
     * Badges and row rendering
     * ---------------------------------------------------------------- */

    function statusBadge(status) {
        return '<span class="tsk-badge tsk-badge--' + esc(status) + '">' + esc(STATUS[status] || status) + '</span>';
    }

    function priorityBadge(priority) {
        return '<span class="tsk-badge tsk-badge--' + esc(priority) + '">' + esc(PRIORITY[priority] || priority) + '</span>';
    }

    function overdueBadge() {
        return '<span class="tsk-badge tsk-badge--overdue">Overdue</span>';
    }

    function assigneesHtml(list) {
        if (!list || !list.length) {
            return '<span class="tsk-muted">Unassigned</span>';
        }
        var avatars = list.slice(0, 3).map(function (a) {
            return '<span class="tsk-avatar tsk-avatar--sm" title="' + esc(a.full_name) + '">' + esc(initials(a.full_name)) + '</span>';
        }).join('');
        var label = list[0].full_name + (list.length > 1 ? ' +' + (list.length - 1) + ' more' : '');
        return '<div class="tsk-assignees"><div class="tsk-avatars">' + avatars + '</div>' +
            '<span class="tsk-assignees__name">' + esc(label) + '</span></div>';
    }

    function rowHtml(t) {
        var a = t.actions || [];
        var hasMore = ['start', 'complete', 'reopen', 'cancel', 'restore', 'delete', 'priority'].some(function (k) {
            return a.indexOf(k) > -1;
        });
        var desc = String(t.task_description || '');
        if (desc.length > 110) { desc = desc.substring(0, 110) + '...'; }

        var buttons = '<button type="button" class="tsk-btn tsk-btn--outline tsk-btn--sm" data-act="view" data-id="' + t.task_id + '">' +
            '<i class="fa-regular fa-eye"></i><span>View</span></button>';
        if (a.indexOf('edit') > -1) {
            buttons += '<button type="button" class="tsk-btn tsk-btn--outline tsk-btn--sm" data-act="edit" data-id="' + t.task_id + '">' +
                '<i class="fa-solid fa-pen"></i><span>Edit</span></button>';
        }
        if (hasMore) {
            buttons += '<button type="button" class="tsk-btn tsk-btn--outline tsk-btn--sm" data-act="more" data-id="' + t.task_id + '">' +
                '<i class="fa-solid fa-ellipsis"></i><span>More</span></button>';
        }

        return '<tr>' +
            '<td class="tsk-task" data-label="Task"><div><div class="tsk-task__title">' + esc(t.task_title) + '</div>' +
            '<div class="tsk-task__desc"><span class="tsk-id">' + pad(t.task_id) + '</span>' + esc(desc) + '</div></div></td>' +
            '<td data-label="Assigned To">' + assigneesHtml(t.assignees) + '</td>' +
            '<td data-label="Priority">' + priorityBadge(t.priority) + '</td>' +
            '<td data-label="Due Date"><div class="' + (t.is_overdue ? 'tsk-due--overdue' : '') + '">' +
            '<div class="tsk-due__date">' + esc(fmtDate(t.due_date)) + '</div>' +
            (t.due_time ? '<div class="tsk-due__time">' + esc(fmtTime(t.due_time)) + '</div>' : '') + '</div></td>' +
            '<td data-label="Status"><div>' + statusBadge(t.task_status) + (t.is_overdue ? overdueBadge() : '') + '</div></td>' +
            '<td class="tsk-col-actions" data-label="Actions"><div class="tsk-actions">' + buttons + '</div></td>' +
            '</tr>';
    }

    /* ------------------------------------------------------------------
     * Listing
     * ---------------------------------------------------------------- */

    function currentParams() {
        return {
            page: state.page,
            per_page: state.perPage,
            search: $('#tskSearch').value.trim(),
            status: $('#tskFilterStatus').value,
            priority: $('#tskFilterPriority').value,
            assignment: $('#tskFilterAssignment').value,
            date_filter: $('#tskFilterDate').value,
            category_id: $('#tskFilterCategory').value,
            term_id: $('#tskFilterTerm').value
        };
    }

    function renderStats(stats) {
        Object.keys(stats).forEach(function (key) {
            var el = $('[data-stat="' + key + '"]');
            if (el) { el.textContent = stats[key]; }
        });
        $('.tsk-stat--danger').classList.toggle('is-active', stats.overdue > 0);
    }

    function loadList() {
        var id = ++state.requestId;
        return api('list', { params: currentParams() }).then(function (res) {
            if (id !== state.requestId) { return; }
            var body = $('#tskTableBody');

            if (!res.success) {
                body.innerHTML = '<tr><td colspan="6" class="tsk-empty">' + esc(res.message) + '</td></tr>';
                return;
            }

            var d = res.data;
            state.page = d.page;
            state.rows = {};
            d.tasks.forEach(function (t) { state.rows[t.task_id] = t; });

            body.innerHTML = d.tasks.length
                ? d.tasks.map(rowHtml).join('')
                : '<tr><td colspan="6" class="tsk-empty">No tasks found.</td></tr>';

            renderStats(d.stats);
            $('#tskPageInfo').textContent = d.total
                ? 'Showing ' + d.from + '-' + d.to + ' of ' + d.total + ' task' + (d.total === 1 ? '' : 's')
                : 'No tasks';
            $('#tskPageLabel').textContent = 'Page ' + d.page + ' of ' + d.total_pages;
            $('#tskPrev').disabled = d.page <= 1;
            $('#tskNext').disabled = d.page >= d.total_pages;
        });
    }

    function resetAndLoad() {
        state.page = 1;
        loadList();
    }

    $('#tskSearch').addEventListener('input', debounce(resetAndLoad, 300));
    ['Status', 'Priority', 'Assignment', 'Date', 'Category', 'Term'].forEach(function (name) {
        $('#tskFilter' + name).addEventListener('change', resetAndLoad);
    });
    $('#tskPrev').addEventListener('click', function () { state.page = Math.max(1, state.page - 1); loadList(); });
    $('#tskNext').addEventListener('click', function () { state.page += 1; loadList(); });

    /* ------------------------------------------------------------------
     * Row actions and the "More" menu
     * ---------------------------------------------------------------- */

    $('#tskTableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        var id = Number(btn.dataset.id);

        if (btn.dataset.act === 'view') { openDetails(id); }
        if (btn.dataset.act === 'edit') { openForm(id); }
        if (btn.dataset.act === 'more') { openMenu(btn, id); }
    });

    function closeMenu() {
        var menu = $('#tskMenu');
        menu.hidden = true;
        menu.innerHTML = '';
        state.menuTaskId = null;
    }

    function menuItem(doName, icon, label, extra, danger) {
        return '<button type="button" class="tsk-menu__item' + (danger ? ' tsk-menu__item--danger' : '') + '" role="menuitem" ' +
            'data-do="' + doName + '"' + (extra ? ' data-value="' + extra + '"' : '') + '>' +
            '<i class="fa-solid ' + icon + '"></i><span>' + esc(label) + '</span></button>';
    }

    function openMenu(btn, id) {
        var t = state.rows[id];
        if (!t) { return; }
        var a = t.actions || [];
        var html = '';

        if (a.indexOf('start') > -1) { html += menuItem('start', 'fa-play', 'Start Task'); }
        if (a.indexOf('complete') > -1) { html += menuItem('complete', 'fa-check', 'Mark as Completed'); }
        if (a.indexOf('reopen') > -1) { html += menuItem('reopen', 'fa-rotate-left', 'Reopen Task'); }
        if (a.indexOf('restore') > -1) { html += menuItem('restore', 'fa-rotate-left', 'Restore Task'); }

        if (a.indexOf('priority') > -1) {
            if (html) { html += '<div class="tsk-menu__sep"></div>'; }
            html += '<div class="tsk-menu__label">Change priority</div>';
            Object.keys(PRIORITY).forEach(function (p) {
                if (p !== t.priority) { html += menuItem('priority', 'fa-flag', PRIORITY[p], p); }
            });
        }

        var tail = '';
        if (a.indexOf('cancel') > -1) { tail += menuItem('cancel', 'fa-ban', 'Cancel Task', '', true); }
        if (a.indexOf('delete') > -1) { tail += menuItem('delete', 'fa-trash', 'Delete Task', '', true); }
        if (tail) { html += (html ? '<div class="tsk-menu__sep"></div>' : '') + tail; }

        var menu = $('#tskMenu');
        menu.innerHTML = html;
        menu.hidden = false;
        state.menuTaskId = id;

        var r = btn.getBoundingClientRect();
        var h = menu.offsetHeight;
        var top = r.bottom + 6;
        if (top + h > window.innerHeight - 8) { top = Math.max(8, r.top - h - 6); }
        menu.style.top = top + 'px';
        menu.style.left = Math.max(8, Math.min(r.right - menu.offsetWidth, window.innerWidth - menu.offsetWidth - 8)) + 'px';
    }

    $('#tskMenu').addEventListener('click', function (e) {
        var item = e.target.closest('[data-do]');
        if (!item) { return; }
        var id = state.menuTaskId;
        var doName = item.dataset.do;
        var value = item.dataset.value;
        closeMenu();
        runAction(id, doName, value);
    });

    document.addEventListener('click', function (e) {
        if (!document.body.contains(root)) { return; }
        if (!e.target.closest('#tskMenu') && !e.target.closest('[data-act="more"]')) { closeMenu(); }
    });
    window.addEventListener('resize', closeMenu);
    window.addEventListener('scroll', closeMenu, true);

    function runAction(id, doName, value) {
        var t = state.rows[id] || {};
        var title = t.task_title ? '"' + t.task_title + '"' : 'this task';

        function send(action, payload, success) {
            return api(action, { body: formData(payload) }).then(function (res) {
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    loadList();
                    if (success) { success(); }
                }
            });
        }

        if (doName === 'priority') {
            send('priority', { task_id: id, priority: value });
        } else if (doName === 'delete') {
            confirmDialog('Delete ' + title + ' permanently? This cannot be undone.', 'Delete', true).then(function (ok) {
                if (ok) { send('delete', { task_id: id }); }
            });
        } else if (doName === 'cancel') {
            confirmDialog('Cancel ' + title + '? Officers will no longer be able to update it.', 'Cancel Task', true).then(function (ok) {
                if (ok) { send('status', { task_id: id, do: 'cancel' }); }
            });
        } else if (doName === 'complete') {
            confirmDialog('Mark ' + title + ' as completed? Every open assignment will be marked completed too.', 'Mark Completed').then(function (ok) {
                if (ok) { send('status', { task_id: id, do: 'complete' }); }
            });
        } else {
            send('status', { task_id: id, do: doName });
        }
    }

    /* ------------------------------------------------------------------
     * Create / edit form
     * ---------------------------------------------------------------- */

    var form = $('#tskForm');

    function clearErrors() {
        $$('[data-error-for]', form).forEach(function (el) { el.textContent = ''; });
        $$('.is-invalid', form).forEach(function (el) { el.classList.remove('is-invalid'); });
    }

    function setError(name, message) {
        var slot = $('[data-error-for="' + name + '"]', form);
        if (slot) { slot.textContent = message; }
        var field = form.elements[name];
        if (field && field.classList) { field.classList.add('is-invalid'); }
    }

    function fillSelect(select, items, valueKey, labelKey, placeholder) {
        select.innerHTML = '<option value="">' + esc(placeholder) + '</option>' + items.map(function (i) {
            return '<option value="' + esc(i[valueKey]) + '">' + esc(i[labelKey]) + '</option>';
        }).join('');
    }

    function buildOfficerList(selected) {
        var html = state.officers.map(function (o) {
            var sel = selected && selected[o.officer_id];
            return '<div class="tsk-officer" data-id="' + o.officer_id + '" data-name="' + esc((o.full_name + ' ' + (o.position_name || '')).toLowerCase()) + '">' +
                '<label class="tsk-officer__main">' +
                '<input type="checkbox" value="' + o.officer_id + '"' + (sel ? ' checked' : '') + '>' +
                '<span class="tsk-avatar tsk-avatar--sm">' + esc(initials(o.full_name)) + '</span>' +
                '<span class="tsk-officer__text"><strong>' + esc(o.full_name) + '</strong><small>' + esc(o.position_name || 'No position') + '</small></span>' +
                '</label>' +
                '<input type="text" class="tsk-input tsk-officer__remarks" placeholder="Remarks for this officer (optional)" maxlength="500"' +
                (sel ? '' : ' hidden') + ' value="' + esc(sel ? sel.remarks : '') + '">' +
                '</div>';
        }).join('');
        $('#tskOfficerList').innerHTML = html || '<p class="tsk-empty">No active officers found.</p>';
    }

    $('#tskOfficerList').addEventListener('change', function (e) {
        if (e.target.type !== 'checkbox') { return; }
        var remarks = e.target.closest('.tsk-officer').querySelector('.tsk-officer__remarks');
        remarks.hidden = !e.target.checked;
    });

    $('#tskOfficerSearch').addEventListener('input', function (e) {
        var q = e.target.value.trim().toLowerCase();
        $$('.tsk-officer').forEach(function (row) {
            row.hidden = q !== '' && row.dataset.name.indexOf(q) === -1;
        });
    });

    $('#tskUnassigned').addEventListener('change', function (e) {
        $('#tskOfficerList').classList.toggle('is-disabled', e.target.checked);
    });

    function renderFormAttachments(list) {
        $('#tskFormAttachList').innerHTML = (list || []).map(function (a) {
            return '<li class="tsk-attach" data-attachment="' + a.attachment_id + '"><div>' +
                '<a class="tsk-attach__name" href="' + endpoint + '?action=download&id=' + a.attachment_id + '">' + esc(a.file_name) + '</a>' +
                '<span class="tsk-attach__meta">' + esc(a.uploader_name || '') + ' - ' + esc(fmtDateTime(a.uploaded_at)) + '</span></div>' +
                (a.can_delete ? '<button type="button" class="tsk-btn tsk-btn--outline tsk-btn--sm" data-remove-attachment="' + a.attachment_id + '">' +
                    '<i class="fa-solid fa-trash"></i><span>Remove</span></button>' : '') + '</li>';
        }).join('');
    }

    function openForm(id) {
        clearErrors();
        form.reset();
        $('#tskFId').value = '';
        $('#tskUnassigned').checked = false;
        $('#tskOfficerList').classList.remove('is-disabled');
        $('#tskOfficerSearch').value = '';
        renderFormAttachments([]);
        buildOfficerList(null);

        if (!id) {
            $('#tskFormTitle').textContent = 'Create Task';
            $('#tskSubmit').textContent = 'Create Task';
            $('#tskFPriority').value = 'medium';
            openModal($('#tskFormModal'));
            return;
        }

        api('get', { params: { id: id } }).then(function (res) {
            if (!res.success) { toast(res.message, 'error'); return; }
            var t = res.data.task;

            $('#tskFormTitle').textContent = 'Edit Task ' + pad(t.task_id);
            $('#tskSubmit').textContent = 'Update Task';
            $('#tskFId').value = t.task_id;
            $('#tskFTitle').value = t.task_title;
            $('#tskFDescription').value = t.task_description;
            $('#tskFCategory').value = t.category_id;
            $('#tskFPriority').value = t.priority;
            $('#tskFStart').value = t.start_date;
            $('#tskFDue').value = t.due_date;
            $('#tskFDueTime').value = t.due_time ? String(t.due_time).substring(0, 5) : '';
            $('#tskFTerm').value = t.term_id;
            $('#tskFInstructions').value = t.task_instructions || '';

            var selected = {};
            t.assignments.forEach(function (a) {
                selected[a.officer_id] = { remarks: a.assignment_remarks || '' };
            });
            buildOfficerList(selected);

            if (!t.assignments.length) {
                $('#tskUnassigned').checked = true;
                $('#tskOfficerList').classList.add('is-disabled');
            }
            renderFormAttachments(t.attachments);
            openModal($('#tskFormModal'));
        });
    }

    $('#tskCreateBtn').addEventListener('click', function () { openForm(null); });

    // Remove an existing attachment from inside the edit form.
    $('#tskFormAttachList').addEventListener('click', function (e) {
        var btn = e.target.closest('[data-remove-attachment]');
        if (!btn) { return; }
        removeAttachment(btn.dataset.removeAttachment, function () {
            var li = btn.closest('li');
            if (li) { li.remove(); }
        });
    });

    function removeAttachment(attachmentId, done) {
        confirmDialog('Remove this attachment?', 'Remove', true).then(function (ok) {
            if (!ok) { return; }
            api('delete_attachment', { body: formData({ attachment_id: attachmentId }) }).then(function (res) {
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success && done) { done(); }
            });
        });
    }

    function collectOfficers() {
        var out = [];
        $$('.tsk-officer', form).forEach(function (row) {
            var cb = row.querySelector('input[type="checkbox"]');
            if (cb.checked) {
                out.push({
                    officer_id: Number(cb.value),
                    assignment_remarks: row.querySelector('.tsk-officer__remarks').value.trim()
                });
            }
        });
        return out;
    }

    // Quick client-side checks. The server repeats every one of them.
    function validateClient(officers) {
        var errors = {};
        var v = function (n) { return form.elements[n].value.trim(); };

        if (!v('task_title')) { errors.task_title = 'Task title is required.'; }
        if (!v('task_description')) { errors.task_description = 'Task description is required.'; }
        if (!v('category_id')) { errors.category_id = 'Task category is required.'; }
        if (!v('priority')) { errors.priority = 'Priority level is required.'; }
        if (!v('term_id')) { errors.term_id = 'Academic term is required.'; }
        if (!v('start_date')) { errors.start_date = 'Start date is required.'; }
        if (!v('due_date')) {
            errors.due_date = 'Due date is required.';
        } else if (v('start_date') && v('due_date') < v('start_date')) {
            errors.due_date = 'Due date cannot be earlier than the start date.';
        }
        if (!officers.length && !$('#tskUnassigned').checked) {
            errors.officers = 'Select at least one officer, or choose "Leave unassigned".';
        }

        var files = $('#tskFFiles').files;
        if (files.length > 5) {
            errors.attachments = 'You can attach up to 5 files at a time.';
        } else {
            for (var i = 0; i < files.length; i++) {
                if (files[i].size > 10 * 1024 * 1024) {
                    errors.attachments = files[i].name + ' is larger than 10 MB.';
                    break;
                }
            }
        }
        return errors;
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        clearErrors();

        var officers = collectOfficers();
        var errors = validateClient(officers);
        if (Object.keys(errors).length) {
            Object.keys(errors).forEach(function (k) { setError(k, errors[k]); });
            toast('Please correct the highlighted fields.', 'error');
            return;
        }

        var fd = new FormData(form);
        fd.set('officers', JSON.stringify(officers));
        fd.set('unassigned', $('#tskUnassigned').checked ? '1' : '0');

        var submit = $('#tskSubmit');
        submit.disabled = true;

        api('save', { body: fd }).then(function (res) {
            submit.disabled = false;
            if (res.success) {
                closeModal($('#tskFormModal'));
                toast(res.message, 'success');
                loadList();
                return;
            }
            Object.keys(res.errors || {}).forEach(function (k) { setError(k, res.errors[k]); });
            toast(res.message, 'error');
        });
    });

    /* ------------------------------------------------------------------
     * Details view
     * ---------------------------------------------------------------- */

    var viewBody = $('#tskViewBody');

    function openDetails(id) {
        state.currentId = id;
        $('#tskViewEdit').hidden = true;
        viewBody.innerHTML = '<p class="tsk-empty">Loading...</p>';
        openModal($('#tskViewModal'));
        loadDetails(id);
    }

    function loadDetails(id) {
        return api('get', { params: { id: id } }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                closeModal($('#tskViewModal'));
                return;
            }
            renderDetails(res.data.task, res.data.can);
        });
    }

    function infoItem(label, value) {
        return '<div class="tsk-info__item"><span class="tsk-info__label">' + esc(label) + '</span>' +
            '<span class="tsk-info__value">' + value + '</span></div>';
    }

    function assignmentHtml(a, task, can) {
        var mine = can.my_officer_id && Number(can.my_officer_id) === Number(a.officer_id);
        var editable = can.update_any || (mine && can.update_own);
        var control = '';

        if (editable) {
            control = '<div class="tsk-assignment__control"><select class="tsk-select" data-assign-select="' + a.officer_id + '">' +
                Object.keys(ASSIGN_STATUS).map(function (k) {
                    return '<option value="' + k + '"' + (k === a.assignment_status ? ' selected' : '') + '>' + ASSIGN_STATUS[k] + '</option>';
                }).join('') +
                '</select><button type="button" class="tsk-btn tsk-btn--primary tsk-btn--sm" data-assign-save="' + a.officer_id + '">Update</button></div>';
        } else {
            control = '<span class="tsk-badge tsk-badge--' + esc(a.assignment_status) + '">' + esc(ASSIGN_STATUS[a.assignment_status]) + '</span>';
        }

        return '<div class="tsk-assignment"><div class="tsk-assignment__who">' +
            '<span class="tsk-avatar">' + esc(initials(a.full_name)) + '</span>' +
            '<div><strong>' + esc(a.full_name) + (mine ? ' (you)' : '') + '</strong><div class="tsk-assignment__remarks">' +
            esc(a.position_name || 'No position') + (a.assignment_remarks ? ' - ' + esc(a.assignment_remarks) : '') +
            (a.completed_at ? ' - Completed ' + esc(fmtDateTime(a.completed_at)) : '') + '</div></div></div>' +
            control + '</div>';
    }

    function renderDetails(t, can) {
        var h = '';

        h += '<div class="tsk-detail__head"><span class="tsk-id">' + pad(t.task_id) + '</span>' +
            '<h3 class="tsk-detail__title">' + esc(t.task_title) + '</h3>' +
            '<div class="tsk-detail__badges">' + statusBadge(t.task_status) + (t.is_overdue ? overdueBadge() : '') + priorityBadge(t.priority) + '</div></div>';

        h += '<div class="tsk-info">' +
            infoItem('Category', esc(t.category_name || '-')) +
            infoItem('Academic term', esc(t.term_name || '-')) +
            infoItem('Start date', esc(fmtDate(t.start_date))) +
            infoItem('Due', esc(fmtDate(t.due_date)) + (t.due_time ? ' ' + esc(fmtTime(t.due_time)) : '')) +
            infoItem('Created by', esc(t.creator_name || 'Unknown')) +
            infoItem('Created', esc(fmtDateTime(t.created_at))) +
            infoItem('Last updated', esc(t.updated_at ? fmtDateTime(t.updated_at) : '-')) +
            (t.completed_at ? infoItem('Completed', esc(fmtDateTime(t.completed_at))) : '') +
            '</div>';

        h += '<h3 class="tsk-section-title">Description</h3><p class="tsk-text">' + esc(t.task_description) + '</p>';
        if (t.task_instructions) {
            h += '<h3 class="tsk-section-title">Instructions</h3><p class="tsk-text">' + esc(t.task_instructions) + '</p>';
        }

        h += '<h3 class="tsk-section-title">Progress</h3>' +
            '<div class="tsk-progress__row"><span>' + t.assignment_done + ' of ' + t.assignment_total + ' assignments completed</span><strong>' + t.progress + '%</strong></div>' +
            '<div class="tsk-progress__track"><div class="tsk-progress__fill" style="width:' + t.progress + '%"></div></div>';

        h += '<h3 class="tsk-section-title">Assigned Officers</h3>';
        h += t.assignments.length
            ? '<div class="tsk-assignments">' + t.assignments.map(function (a) { return assignmentHtml(a, t, can); }).join('') + '</div>'
            : '<p class="tsk-muted">This task is unassigned.</p>';

        h += '<h3 class="tsk-section-title">Attachments</h3><ul class="tsk-attach-list">' + t.attachments.map(function (a) {
            return '<li class="tsk-attach"><div><a class="tsk-attach__name" href="' + endpoint + '?action=download&id=' + a.attachment_id + '">' + esc(a.file_name) + '</a>' +
                '<span class="tsk-attach__meta">' + esc(a.uploader_name || 'Unknown') + ' - ' + esc(fmtDateTime(a.uploaded_at)) + '</span></div>' +
                (a.can_delete && can.attach ? '<button type="button" class="tsk-btn tsk-btn--outline tsk-btn--sm" data-detail-remove="' + a.attachment_id + '"><i class="fa-solid fa-trash"></i><span>Remove</span></button>' : '') +
                '</li>';
        }).join('') + '</ul>';
        if (!t.attachments.length) { h += '<p class="tsk-muted">No attachments.</p>'; }
        if (can.attach) {
            h += '<div style="margin-top:10px"><input type="file" class="tsk-input" id="tskDetailFile" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png">' +
                '<small class="tsk-hint">Choose a file to upload it right away (10 MB maximum).</small></div>';
        }

        h += '<h3 class="tsk-section-title">Comments and Updates</h3><div class="tsk-comments">' + (t.comments.length ? t.comments.map(function (c) {
            return '<div class="tsk-comment"><div class="tsk-comment__meta"><strong>' + esc(c.author_name || 'Unknown') + '</strong> - ' + esc(fmtDateTime(c.created_at)) + '</div>' +
                '<p class="tsk-text">' + esc(c.comment_content) + '</p></div>';
        }).join('') : '<p class="tsk-muted">No comments yet.</p>') + '</div>';
        if (can.comment) {
            h += '<div class="tsk-comment-form"><textarea class="tsk-input" id="tskCommentText" rows="2" maxlength="2000" placeholder="Write a comment or progress update"></textarea>' +
                '<button type="button" class="tsk-btn tsk-btn--primary tsk-btn--sm" id="tskCommentSend">Post Comment</button></div>';
        }

        h += '<h3 class="tsk-section-title">Activity History</h3><ul class="tsk-timeline">' + (t.history.length ? t.history.map(function (l) {
            return '<li class="tsk-timeline__item">' + esc(l.action_description) +
                '<div class="tsk-timeline__meta">' + esc(l.user_name || 'System') + ' - ' + esc(fmtDateTime(l.created_at)) + '</div></li>';
        }).join('') : '<li class="tsk-muted">No activity yet.</li>') + '</ul>';

        viewBody.innerHTML = h;
        $('#tskViewTitle').textContent = 'Task Details';
        $('#tskViewEdit').hidden = !can.edit;
    }

    function afterChange(res, id) {
        toast(res.message, res.success ? 'success' : 'error');
        if (res.success) {
            loadList();
            return loadDetails(id);
        }
    }

    viewBody.addEventListener('click', function (e) {
        var id = state.currentId;

        var save = e.target.closest('[data-assign-save]');
        if (save) {
            var officerId = save.dataset.assignSave;
            var status = $('[data-assign-select="' + officerId + '"]', viewBody).value;
            api('assignment', { body: formData({ task_id: id, officer_id: officerId, status: status }) }).then(function (res) { afterChange(res, id); });
            return;
        }

        if (e.target.closest('#tskCommentSend')) {
            var box = $('#tskCommentText', viewBody);
            if (!box.value.trim()) { toast('Please write a comment first.', 'error'); return; }
            api('comment', { body: formData({ task_id: id, comment: box.value.trim() }) }).then(function (res) { afterChange(res, id); });
            return;
        }

        var rm = e.target.closest('[data-detail-remove]');
        if (rm) {
            removeAttachment(rm.dataset.detailRemove, function () { loadList(); loadDetails(id); });
        }
    });

    viewBody.addEventListener('change', function (e) {
        if (e.target.id !== 'tskDetailFile' || !e.target.files.length) { return; }
        var id = state.currentId;
        var file = e.target.files[0];
        if (file.size > 10 * 1024 * 1024) { toast('The file is too large (10 MB maximum).', 'error'); e.target.value = ''; return; }

        var fd = new FormData();
        fd.append('task_id', id);
        fd.append('attachment', file);
        api('upload_attachment', { body: fd }).then(function (res) { afterChange(res, id); });
    });

    $('#tskViewEdit').addEventListener('click', function () {
        var id = state.currentId;
        closeModal($('#tskViewModal'));
        openForm(id);
    });

    /* ------------------------------------------------------------------
     * Start-up
     * ---------------------------------------------------------------- */

    api('meta').then(function (res) {
        if (!res.success) {
            $('#tskTableBody').innerHTML = '<tr><td colspan="6" class="tsk-empty">' + esc(res.message) + '</td></tr>';
            return;
        }
        var d = res.data;
        state.perms = d.permissions;
        state.me = d.me;
        state.officers = d.officers;

        fillSelect($('#tskFilterCategory'), d.categories, 'category_id', 'category_name', 'All Categories');
        fillSelect($('#tskFilterTerm'), d.terms, 'term_id', 'term_name', 'All Terms');
        fillSelect($('#tskFCategory'), d.categories, 'category_id', 'category_name', 'Select category');
        fillSelect($('#tskFTerm'), d.terms, 'term_id', 'term_name', 'Select term');

        $('#tskCreateBtn').hidden = !d.permissions.create;
        loadList();
    });
})();