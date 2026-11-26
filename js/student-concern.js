(function () {
    'use strict';

    var root = document.getElementById('scnModule');
    if (!root || root.dataset.ready === '1') {
        return;
    }
    root.dataset.ready = '1';

    /* Document-level listeners are removed when the module is loaded again by the portal navigation. */
    if (window.__scnAbort) {
        window.__scnAbort.abort();
    }
    var abort = new AbortController();
    window.__scnAbort = abort;

    var ENDPOINT = root.dataset.endpoint;
    var CSRF = root.dataset.csrf;

    var COLUMNS = {
        mine: [
            ['Reference'], ['Subject'], ['Category'], ['Submitted'], ['Priority'],
            ['Status'], ['Last Updated'], ['Actions', 'scn-col-actions']
        ],
        manage: [
            ['Reference'], ['Subject'], ['Requester'], ['Category'], ['Assigned To'], ['Priority'],
            ['Status'], ['Submitted'], ['Last Updated'], ['Actions', 'scn-col-actions']
        ]
    };

    /* Status buttons shown to personnel. "post" is the controller action; "prompt" asks for a message first. */
    var STATUS_ACTIONS = {
        in_progress: { label: 'Mark In Progress', icon: 'fa-play', post: 'status', prompt: null },
        awaiting_response: { label: 'Awaiting Response', icon: 'fa-hourglass-half', post: 'status', prompt: null },
        resolved: {
            label: 'Resolve', icon: 'fa-circle-check', post: 'resolve', primary: true,
            prompt: { title: 'Resolve ticket', description: 'Optionally tell the requester how the concern was addressed.', confirm: 'Resolve' }
        },
        closed: {
            label: 'Close Ticket', icon: 'fa-box-archive', post: 'close',
            prompt: { title: 'Close ticket', description: 'Closing stops further replies unless the ticket is reopened.', confirm: 'Close Ticket' }
        },
        reopened: {
            label: 'Reopen', icon: 'fa-rotate-left', post: 'reopen',
            prompt: { title: 'Reopen ticket', description: 'The ticket returns to the active queue.', confirm: 'Reopen' }
        }
    };

    var state = {
        view: 'mine',
        page: 1,
        perPage: 10,
        meta: null,
        statusLabels: {},
        priorityLabels: {},
        tickets: {},
        requestId: 0,
        detail: null
    };

    /* ---------- Helpers ---------- */

    function $(id) {
        return document.getElementById(id);
    }

    function esc(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function parseDate(value) {
        var d = new Date(String(value).replace(' ', 'T'));
        return isNaN(d.getTime()) ? null : d;
    }

    function fmtDate(value) {
        var d = value ? parseDate(value) : null;
        if (!d) {
            return value ? esc(value) : '';
        }
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function fmtDateTime(value) {
        var d = value ? parseDate(value) : null;
        if (!d) {
            return value ? esc(value) : '';
        }
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) + ', ' +
            d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }

    function fmtSize(bytes) {
        var n = Number(bytes) || 0;
        if (n >= 1048576) {
            return (n / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';
        }
        return Math.max(1, Math.round(n / 1024)) + ' KB';
    }

    function statusLabel(value) {
        return state.statusLabels[value] || value;
    }

    function priorityLabel(value) {
        return state.priorityLabels[value] || value;
    }

    function statusPill(value) {
        return '<span class="scn-pill scn-pill--' + esc(value) + '">' + esc(statusLabel(value)) + '</span>';
    }

    function priorityPill(value) {
        return '<span class="scn-pill scn-pill--' + esc(value) + '">' + esc(priorityLabel(value)) + '</span>';
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'scn-toast scn-toast--' + (type || 'success');
        el.textContent = message;
        $('scnToasts').appendChild(el);
        setTimeout(function () {
            el.remove();
        }, 4500);
    }

    function lockCheck() {
        document.body.classList.toggle('scn-lock', !!root.querySelector('.scn-modal.is-open'));
    }

    function openModal(id) {
        var m = $(id);
        m.classList.add('is-open');
        m.setAttribute('aria-hidden', 'false');
        lockCheck();
    }

    function closeModal(id) {
        var m = $(id);
        m.classList.remove('is-open');
        m.setAttribute('aria-hidden', 'true');
        if (id === 'scnViewModal') {
            state.detail = null;
        }
        lockCheck();
    }

    function setBusy(button, busy, text) {
        if (!button) {
            return;
        }
        if (busy) {
            button.dataset.label = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><span>' + esc(text || 'Please wait...') + '</span>';
        } else {
            button.disabled = false;
            if (button.dataset.label !== undefined) {
                button.innerHTML = button.dataset.label;
            }
        }
    }

    function request(url, options) {
        return fetch(url, options).then(function (res) {
            return res.json().catch(function () {
                return { success: false, message: 'Unexpected server response.', data: {}, errors: {} };
            });
        }).catch(function () {
            return { success: false, message: 'Network error. Check your connection and try again.', data: {}, errors: {} };
        });
    }

    function get(action, params) {
        var q = new URLSearchParams(params || {});
        q.set('action', action);
        return request(ENDPOINT + '?' + q.toString(), { credentials: 'same-origin' });
    }

    function post(action, formData) {
        formData.set('action', action);
        return request(ENDPOINT, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': CSRF }
        });
    }

    function clearErrors(form) {
        form.querySelectorAll('[data-error-for]').forEach(function (el) {
            el.textContent = '';
        });
        form.querySelectorAll('.is-invalid').forEach(function (el) {
            el.classList.remove('is-invalid');
        });
    }

    function showErrors(form, errors) {
        Object.keys(errors || {}).forEach(function (field) {
            var slot = form.querySelector('[data-error-for="' + field + '"]');
            var input = form.querySelector('[name="' + field + '"], [name="' + field + '[]"]');
            if (slot) {
                slot.textContent = errors[field];
            }
            if (input) {
                input.classList.add('is-invalid');
            }
        });
    }

    /* Checks chosen files against the limits the server sent; returns a message or an empty string. */
    function fileProblem(fileList) {
        var limits = state.meta.limits;
        if (fileList.length > limits.max_files) {
            return 'You can attach up to ' + limits.max_files + ' files at a time.';
        }
        for (var i = 0; i < fileList.length; i++) {
            var f = fileList[i];
            var ext = f.name.split('.').pop().toLowerCase();
            if (limits.extensions.indexOf(ext) === -1) {
                return f.name + ': unsupported file type.';
            }
            if (limits.max_bytes && f.size > limits.max_bytes) {
                return f.name + ': the file is too large (' + limits.max_label + ' maximum).';
            }
        }
        return '';
    }

    function fileHint() {
        var l = state.meta.limits;
        return 'Optional. Up to ' + l.max_files + ' files, ' + l.max_label + ' each. Allowed: ' +
            l.extensions.join(', ').toUpperCase() + '.';
    }

    /* ---------- Metadata ---------- */

    function optionList(items, valueKey, labelKey) {
        return items.map(function (item) {
            var value = valueKey ? item[valueKey] : item;
            var label = labelKey ? item[labelKey] : item;
            return '<option value="' + esc(value) + '">' + esc(label) + '</option>';
        }).join('');
    }

    function loadMeta() {
        return get('meta').then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return false;
            }
            var d = res.data;
            state.meta = d;
            d.statuses.forEach(function (s) {
                state.statusLabels[s.value] = s.label;
            });
            d.priorities.forEach(function (p) {
                state.priorityLabels[p.value] = p.label;
            });

            $('scnFilterCategory').insertAdjacentHTML('beforeend', optionList(d.categories));
            $('scnFCategory').insertAdjacentHTML('beforeend', optionList(d.categories));
            $('scnFilterStatus').insertAdjacentHTML('beforeend', optionList(d.statuses, 'value', 'label'));
            $('scnFilterPriority').insertAdjacentHTML('beforeend', optionList(d.priorities, 'value', 'label'));
            $('scnFilterAssigned').insertAdjacentHTML('beforeend', optionList(d.assignable_users, 'user_id', 'name'));
            $('scnFHint').textContent = fileHint();

            /* Admins land on the queue; everyone else on their own tickets. */
            state.view = d.permissions.can_assign ? 'manage' : 'mine';
            return true;
        });
    }

    /* ---------- Listing ---------- */

    function filters() {
        var manage = state.view === 'manage';
        var params = {
            view: state.view,
            search: $('scnSearch').value.trim(),
            category: $('scnFilterCategory').value,
            status: $('scnFilterStatus').value,
            priority: $('scnFilterPriority').value,
            date_from: $('scnDateFrom').value,
            date_to: $('scnDateTo').value,
            sort: $('scnSort').value,
            page: state.page,
            per_page: state.perPage
        };
        if (manage) {
            params.assigned_to = $('scnFilterAssigned').value;
            params.overdue = $('scnOverdue').checked ? '1' : '';
        }
        return params;
    }

    function applyView() {
        var manage = state.view === 'manage';
        root.querySelectorAll('[data-view]').forEach(function (btn) {
            btn.classList.toggle('is-active', btn.dataset.view === state.view);
        });
        $('scnFilterAssigned').hidden = !(manage && state.meta && state.meta.permissions.can_assign);
        $('scnOverdueWrap').hidden = !manage;
        $('scnTableHead').innerHTML = COLUMNS[state.view].map(function (c) {
            return '<th' + (c[1] ? ' class="' + c[1] + '"' : '') + '>' + c[0] + '</th>';
        }).join('');
    }

    function loadList() {
        var id = ++state.requestId;
        var cols = COLUMNS[state.view].length;
        $('scnTableBody').innerHTML = '<tr><td colspan="' + cols + '"><div class="scn-empty"><span>Loading tickets...</span></div></td></tr>';

        return get('list', filters()).then(function (res) {
            if (id !== state.requestId) {
                return;
            }
            if (!res.success) {
                $('scnTableBody').innerHTML = '<tr><td colspan="' + cols + '"><div class="scn-empty scn-empty--error"><strong>Tickets could not be loaded</strong><span>' +
                    esc(res.message) + '</span></div></td></tr>';
                return;
            }
            renderList(res.data);
        });
    }

    function reload(resetPage) {
        if (resetPage) {
            state.page = 1;
        }
        return loadList();
    }

    function renderStats(stats) {
        Object.keys(stats).forEach(function (key) {
            var el = $('scnStats').querySelector('[data-stat="' + key + '"]');
            if (el) {
                el.textContent = stats[key];
            }
        });
        $('scnOverdueCount').textContent = stats.overdue || 0;
    }

    function emptyHtml() {
        var searching = $('scnSearch').value.trim() || $('scnFilterCategory').value || $('scnFilterStatus').value ||
            $('scnFilterPriority').value || $('scnDateFrom').value || $('scnDateTo').value;
        var hint;
        if (searching) {
            hint = 'Try a different search or clear the filters.';
        } else if (state.view === 'mine') {
            hint = 'Use Submit Concern to file your first one.';
        } else {
            hint = 'Tickets assigned to you or waiting for review will appear here.';
        }
        return '<div class="scn-empty"><strong>No tickets found</strong><span>' + hint + '</span></div>';
    }

    function ticketRow(t, manage) {
        var subject = '<td data-label="Subject"><div class="scn-cell-subject">' +
            (t.is_confidential ? '<i class="fa-solid fa-lock scn-lockicon" title="Confidential"></i>' : '') +
            '<button type="button" class="scn-link" data-act="open" data-id="' + t.ticket_id + '">' + esc(t.subject) + '</button></div></td>';
        var status = '<td data-label="Status"><div class="scn-pills">' + statusPill(t.status) +
            (manage && t.is_overdue ? '<span class="scn-pill scn-pill--overdue">Overdue</span>' : '') + '</div></td>';
        var action = '<td class="scn-col-actions"><button type="button" class="scn-btn scn-btn--outline scn-btn--sm" data-act="open" data-id="' +
            t.ticket_id + '"><i class="fa-solid fa-eye"></i><span>View Details</span></button></td>';

        var cells = ['<td data-label="Reference"><span class="scn-ref">' + esc(t.ticket_reference) + '</span></td>', subject];
        if (manage) {
            cells.push('<td data-label="Requester"><span class="scn-muted">' + esc(t.requester_name || '') + '</span></td>');
        }
        cells.push('<td data-label="Category"><span class="scn-muted">' + esc(t.category) + '</span></td>');
        if (manage) {
            cells.push('<td data-label="Assigned To"><span class="scn-muted">' + esc(t.assigned_name || 'Unassigned') + '</span></td>');
            cells.push('<td data-label="Priority">' + priorityPill(t.priority) + '</td>');
            cells.push(status);
            cells.push('<td data-label="Submitted"><span class="scn-muted">' + fmtDate(t.submitted_at) + '</span></td>');
        } else {
            cells.push('<td data-label="Submitted"><span class="scn-muted">' + fmtDate(t.submitted_at) + '</span></td>');
            cells.push('<td data-label="Priority">' + priorityPill(t.priority) + '</td>');
            cells.push(status);
        }
        cells.push('<td data-label="Last Updated"><span class="scn-muted">' + fmtDate(t.updated_at) + '</span></td>');
        cells.push(action);
        return '<tr>' + cells.join('') + '</tr>';
    }

    function renderList(data) {
        state.tickets = {};
        data.tickets.forEach(function (t) {
            state.tickets[t.ticket_id] = t;
        });
        state.page = data.page;

        renderStats(data.stats);

        var manage = data.view === 'manage';
        if (!data.tickets.length) {
            $('scnTableBody').innerHTML = '<tr><td colspan="' + COLUMNS[data.view].length + '">' + emptyHtml() + '</td></tr>';
        } else {
            $('scnTableBody').innerHTML = data.tickets.map(function (t) {
                return ticketRow(t, manage);
            }).join('');
        }

        $('scnPageInfo').textContent = data.total
            ? 'Showing ' + data.from + '-' + data.to + ' of ' + data.total + ' ticket' + (data.total === 1 ? '' : 's')
            : 'No tickets';
        $('scnPageLabel').textContent = 'Page ' + data.page + ' of ' + data.total_pages;
        $('scnPrev').disabled = data.page <= 1;
        $('scnNext').disabled = data.page >= data.total_pages;
    }

    /* ---------- Ticket details ---------- */

    function infoItem(label, valueHtml) {
        return '<div class="scn-info__item"><span class="scn-info__label">' + label +
            '</span><span class="scn-info__value">' + valueHtml + '</span></div>';
    }

    function fileListHtml(files) {
        return '<ul class="scn-files">' + files.map(function (f) {
            var base = ENDPOINT + '?action=download&id=' + encodeURIComponent(f.attachment_id);
            return '<li class="scn-file"><div class="scn-file__text"><strong>' + esc(f.original_filename) + '</strong>' +
                '<span class="scn-file__meta">' + fmtSize(f.file_size) + ' - ' + esc(f.uploaded_by_name || '') + ' - ' + fmtDateTime(f.uploaded_at) + '</span></div>' +
                '<div class="scn-file__actions">' +
                (f.can_preview ? '<a class="scn-btn scn-btn--outline scn-btn--sm" href="' + base + '&inline=1" target="_blank" rel="noopener"><i class="fa-solid fa-eye"></i><span>Preview</span></a>' : '') +
                '<a class="scn-btn scn-btn--outline scn-btn--sm" href="' + base + '"><i class="fa-solid fa-download"></i><span>Download</span></a>' +
                '</div></li>';
        }).join('') + '</ul>';
    }

    function threadHtml(messages, filesByMessage) {
        if (!messages.length) {
            return '<p class="scn-muted">No messages yet.</p>';
        }
        return '<ul class="scn-thread">' + messages.map(function (m) {
            var cls = 'scn-msg';
            var tags = '';
            if (m.is_internal) {
                cls += ' scn-msg--internal';
                tags += '<span class="scn-tag scn-tag--internal">Internal note</span>';
            } else if (m.is_own) {
                cls += ' scn-msg--own';
            } else if (!m.from_requester) {
                cls += ' scn-msg--staff';
            }
            if (m.is_own) {
                tags += '<span class="scn-tag">You</span>';
            } else if (!m.from_requester) {
                tags += '<span class="scn-tag">Staff</span>';
            }
            var files = filesByMessage[m.message_id];
            return '<li class="' + cls + '"><div class="scn-msg__head"><strong>' + esc(m.sender_name) + '</strong>' + tags +
                '<span class="scn-msg__time">' + fmtDateTime(m.created_at) + '</span></div>' +
                (m.message ? '<p class="scn-text">' + esc(m.message) + '</p>' : '') +
                (files ? fileListHtml(files) : '') + '</li>';
        }).join('') + '</ul>';
    }

    function replyFormHtml(t, caps) {
        if (!caps.reply && !caps.internal_note) {
            var note = t.status === 'resolved'
                ? 'This ticket is resolved. Request reopening below if you still need help.'
                : 'This ticket is closed. Replies are turned off unless staff reopen it.';
            return '<p class="scn-muted">' + note + '</p>';
        }

        var modes = '';
        if (caps.internal_note) {
            modes = '<div class="scn-seg" role="radiogroup" aria-label="Message type">' +
                (caps.reply ? '<label><input type="radio" name="mode" value="reply" checked><span>Reply to requester</span></label>' : '') +
                '<label><input type="radio" name="mode" value="internal"' + (caps.reply ? '' : ' checked') + '><span>Internal note</span></label></div>';
        }

        return '<form class="scn-reply" data-form="reply" novalidate enctype="multipart/form-data">' + modes +
            '<textarea name="message" class="scn-input" rows="3" maxlength="' + state.meta.limits.max_text + '" placeholder="Write a message..."></textarea>' +
            '<small class="scn-error" data-error-for="message"></small>' +
            '<input type="file" name="attachments[]" class="scn-input" multiple>' +
            '<small class="scn-hint">' + esc(fileHint()) + '</small>' +
            '<small class="scn-error" data-error-for="attachments"></small>' +
            '<div class="scn-reply__actions"><button type="submit" class="scn-btn scn-btn--primary"><i class="fa-solid fa-paper-plane"></i><span>Send</span></button></div>' +
            '</form>';
    }

    function staffPanelHtml(t, caps) {
        var rows = '';

        if (caps.assign) {
            var users = state.meta.assignable_users.filter(function (u) {
                return String(u.user_id) !== String(t.requester_id);
            });
            rows += '<div class="scn-panel__row"><span class="scn-panel__label">Assigned to</span>' +
                '<select id="scnAssignSelect" class="scn-select" aria-label="Assign ticket"><option value="0">Unassigned</option>' +
                users.map(function (u) {
                    var sel = String(u.user_id) === String(t.assigned_to) ? ' selected' : '';
                    return '<option value="' + esc(u.user_id) + '"' + sel + '>' + esc(u.name) + '</option>';
                }).join('') + '</select>' +
                '<button type="button" class="scn-btn scn-btn--outline scn-btn--sm" data-act="assign">Save</button></div>';
        }

        if (caps.priority) {
            rows += '<div class="scn-panel__row"><span class="scn-panel__label">Priority</span>' +
                '<select id="scnPrioritySelect" class="scn-select" aria-label="Ticket priority">' +
                state.meta.priorities.map(function (p) {
                    return '<option value="' + esc(p.value) + '"' + (p.value === t.priority ? ' selected' : '') + '>' + esc(p.label) + '</option>';
                }).join('') + '</select>' +
                '<button type="button" class="scn-btn scn-btn--outline scn-btn--sm" data-act="priority">Update</button></div>';
        }

        if (caps.transitions.length) {
            rows += '<div class="scn-panel__row"><span class="scn-panel__label">Status</span><div class="scn-actions">' +
                caps.transitions.map(function (to) {
                    var cfg = STATUS_ACTIONS[to];
                    return '<button type="button" class="scn-btn scn-btn--sm ' + (cfg.primary ? 'scn-btn--primary' : 'scn-btn--outline') +
                        '" data-act="transition" data-to="' + to + '"><i class="fa-solid ' + cfg.icon + '"></i><span>' + cfg.label + '</span></button>';
                }).join('') + '</div></div>';
        }

        return rows ? '<div class="scn-panel"><h3 class="scn-panel__title">Manage Ticket</h3>' + rows + '</div>' : '';
    }

    function timelineHtml(logs, personnel) {
        if (!logs.length) {
            return '<p class="scn-muted">No activity yet.</p>';
        }
        return '<ul class="scn-timeline">' + logs.map(function (l) {
            return '<li class="scn-timeline__item"><span>' + esc(l.action_description) +
                (personnel && l.user_name ? ' <span class="scn-muted">by ' + esc(l.user_name) + '</span>' : '') +
                '</span><span class="scn-timeline__time">' + fmtDateTime(l.created_at) + '</span></li>';
        }).join('') + '</ul>';
    }

    function renderDetail(data) {
        var t = data.ticket;
        var caps = data.capabilities;
        var personnel = data.is_personnel;

        var ticketFiles = [];
        var filesByMessage = {};
        data.attachments.forEach(function (a) {
            if (a.message_id) {
                (filesByMessage[a.message_id] = filesByMessage[a.message_id] || []).push(a);
            } else {
                ticketFiles.push(a);
            }
        });

        var info = infoItem('Category', esc(t.category)) +
            infoItem('Submitted', fmtDateTime(t.submitted_at)) +
            infoItem('Last Updated', fmtDateTime(t.updated_at));
        if (personnel) {
            info += infoItem('Requester', esc(t.requester_name || '')) +
                infoItem('Assigned To', esc(t.assigned_name || 'Unassigned')) +
                infoItem('Due', t.due_at ? fmtDate(t.due_at) : 'Not set');
        }
        if (t.resolved_at) {
            info += infoItem('Resolved', fmtDateTime(t.resolved_at));
        }
        if (t.closed_at) {
            info += infoItem('Closed', fmtDateTime(t.closed_at));
        }

        var reopenHtml = '';
        if (caps.request_reopen) {
            reopenHtml = '<div class="scn-panel"><h3 class="scn-panel__title">Still need help?</h3>' +
                '<p class="scn-muted">If your concern is not fully resolved, ask the staff to reopen this ticket.</p>' +
                '<div class="scn-actions"><button type="button" class="scn-btn scn-btn--primary scn-btn--sm" data-act="request-reopen">' +
                '<i class="fa-solid fa-rotate-left"></i><span>Request Reopening</span></button></div></div>';
        } else if (t.reopen_pending) {
            reopenHtml = '<div class="scn-panel"><p class="scn-muted">Your reopen request was sent and is waiting for staff review.</p></div>';
        }

        $('scnViewTitle').textContent = t.ticket_reference;
        $('scnViewBody').innerHTML =
            '<div class="scn-detail__head"><div class="scn-pills">' + statusPill(t.status) + priorityPill(t.priority) +
            (t.is_confidential ? '<span class="scn-pill scn-pill--confidential"><i class="fa-solid fa-lock"></i> Confidential</span>' : '') +
            (personnel && t.is_overdue ? '<span class="scn-pill scn-pill--overdue">Overdue</span>' : '') + '</div>' +
            '<h3 class="scn-detail__title">' + esc(t.subject) + '</h3></div>' +
            '<div class="scn-info">' + info + '</div>' +
            staffPanelHtml(t, caps) +
            reopenHtml +
            '<h3 class="scn-section-title">Description</h3><p class="scn-text">' + esc(t.description) + '</p>' +
            (ticketFiles.length ? '<h3 class="scn-section-title">Attachments</h3>' + fileListHtml(ticketFiles) : '') +
            '<h3 class="scn-section-title">Conversation</h3>' + threadHtml(data.messages, filesByMessage) +
            replyFormHtml(t, caps) +
            '<h3 class="scn-section-title">' + (personnel ? 'Activity History' : 'Status Timeline') + '</h3>' +
            timelineHtml(data.logs, personnel);
    }

    function openDetails(id, keepScroll) {
        var body = $('scnViewBody');
        var scroll = keepScroll ? body.scrollTop : 0;
        if (!keepScroll) {
            $('scnViewTitle').textContent = 'Ticket Details';
            body.innerHTML = '<div class="scn-empty"><span>Loading ticket...</span></div>';
        }
        openModal('scnViewModal');

        return get('get', { id: id }).then(function (res) {
            if (!res.success) {
                if (!keepScroll) {
                    closeModal('scnViewModal');
                }
                toast(res.message, 'error');
                return;
            }
            state.detail = res.data;
            renderDetail(res.data);
            body.scrollTop = scroll;
        });
    }

    /* After a successful change: refresh the open ticket and the list behind it. */
    function afterChange(message) {
        toast(message, 'success');
        if (state.detail) {
            openDetails(state.detail.ticket.ticket_id, true);
        }
        loadList();
    }

    function currentId() {
        return state.detail ? state.detail.ticket.ticket_id : 0;
    }

    /* ---------- Prompt (optional message or required reason) ---------- */

    function promptDialog(opts) {
        return new Promise(function (resolve) {
            var input = $('scnPromptInput');
            $('scnPromptTitle').textContent = opts.title;
            $('scnPromptDesc').textContent = opts.description || '';
            $('scnPromptLabel').textContent = opts.label;
            $('scnPromptYes').textContent = opts.confirm;
            $('scnPromptError').textContent = '';
            input.classList.remove('is-invalid');
            input.value = '';
            openModal('scnPromptModal');
            input.focus();

            function done(value) {
                $('scnPromptYes').onclick = null;
                $('scnPromptNo').onclick = null;
                closeModal('scnPromptModal');
                resolve(value);
            }

            $('scnPromptYes').onclick = function () {
                var text = input.value.trim();
                if (opts.required && text.length < 5) {
                    input.classList.add('is-invalid');
                    $('scnPromptError').textContent = 'Please write at least 5 characters.';
                    return;
                }
                done(text);
            };
            $('scnPromptNo').onclick = function () {
                done(null);
            };
        });
    }

    /* ---------- Actions on the open ticket ---------- */

    function runPost(action, fields, button, busyText) {
        var fd = new FormData();
        fd.set('ticket_id', currentId());
        Object.keys(fields || {}).forEach(function (key) {
            fd.set(key, fields[key]);
        });
        setBusy(button, true, busyText);
        return post(action, fd).then(function (res) {
            setBusy(button, false);
            if (res.success) {
                afterChange(res.message);
            } else {
                toast(res.message, 'error');
            }
            return res;
        });
    }

    function doTransition(to, button) {
        var cfg = STATUS_ACTIONS[to];
        if (!cfg) {
            return;
        }
        if (!cfg.prompt) {
            runPost(cfg.post, { status: to }, button, 'Saving...');
            return;
        }
        promptDialog({
            title: cfg.prompt.title,
            description: cfg.prompt.description,
            label: 'Message to the requester (optional)',
            confirm: cfg.prompt.confirm,
            required: false
        }).then(function (text) {
            if (text !== null) {
                runPost(cfg.post, { message: text }, button, 'Saving...');
            }
        });
    }

    function doRequestReopen(button) {
        promptDialog({
            title: 'Request reopening',
            description: 'Tell the staff what is still unresolved. They will review your request.',
            label: 'Reason',
            confirm: 'Send Request',
            required: true
        }).then(function (text) {
            if (text !== null) {
                runPost('request_reopen', { reason: text }, button, 'Sending...');
            }
        });
    }

    function submitReply(form) {
        clearErrors(form);
        var errors = {};
        var text = form.message.value.trim();
        var files = form.querySelector('input[type="file"]').files;
        var modeInput = form.querySelector('input[name="mode"]:checked');
        var internal = !!modeInput && modeInput.value === 'internal';

        if (!text && !files.length) {
            errors.message = 'Enter a message or attach a file.';
        }
        var problem = fileProblem(files);
        if (problem) {
            errors.attachments = problem;
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var fd = new FormData(form);
        fd.delete('mode');
        fd.set('ticket_id', currentId());

        var button = form.querySelector('[type="submit"]');
        setBusy(button, true, 'Sending...');
        post(internal ? 'internal_note' : 'reply', fd).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            afterChange(res.message);
        });
    }

    /* ---------- Submit concern ---------- */

    function openForm() {
        var form = $('scnForm');
        form.reset();
        clearErrors(form);
        openModal('scnFormModal');
        $('scnFSubject').focus();
    }

    function submitForm(event) {
        event.preventDefault();
        var form = $('scnForm');
        clearErrors(form);

        var errors = {};
        var subject = form.subject.value.trim();
        var description = form.description.value.trim();

        if (subject.length < 3) {
            errors.subject = 'Subject must be at least 3 characters.';
        } else if (subject.length > 255) {
            errors.subject = 'Subject must be 255 characters or fewer.';
        }
        if (!form.category.value) {
            errors.category = 'Please choose a category.';
        }
        if (description.length < 10) {
            errors.description = 'Please describe your concern in at least 10 characters.';
        } else if (description.length > state.meta.limits.max_text) {
            errors.description = 'Description must be ' + state.meta.limits.max_text + ' characters or fewer.';
        }
        var problem = fileProblem($('scnFFiles').files);
        if (problem) {
            errors.attachments = problem;
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var button = $('scnSubmit');
        setBusy(button, true, 'Submitting...');
        post('create', new FormData(form)).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('scnFormModal');
            toast('Concern submitted. Reference: ' + res.data.ticket_reference, 'success');
            state.view = 'mine';
            applyView();
            reload(true);
        });
    }

    /* ---------- Events ---------- */

    root.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close]');
        if (closer) {
            closeModal(closer.closest('.scn-modal').id);
            return;
        }

        var tab = e.target.closest('[data-view]');
        if (tab) {
            state.view = tab.dataset.view;
            applyView();
            reload(true);
            return;
        }

        var act = e.target.closest('[data-act]');
        if (!act) {
            return;
        }
        var kind = act.dataset.act;

        if (kind === 'open') {
            openDetails(act.dataset.id, false);
        } else if (kind === 'assign') {
            runPost('assign', { assigned_to: $('scnAssignSelect').value }, act, 'Saving...');
        } else if (kind === 'priority') {
            runPost('priority', { priority: $('scnPrioritySelect').value }, act, 'Saving...');
        } else if (kind === 'transition') {
            doTransition(act.dataset.to, act);
        } else if (kind === 'request-reopen') {
            doRequestReopen(act);
        }
    });

    root.addEventListener('submit', function (e) {
        var form = e.target.closest('[data-form="reply"]');
        if (form) {
            e.preventDefault();
            submitReply(form);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        var open = root.querySelectorAll('.scn-modal.is-open');
        if (!open.length) {
            return;
        }
        var top = open[open.length - 1];
        if (top.id === 'scnPromptModal') {
            $('scnPromptNo').click();
        } else {
            closeModal(top.id);
        }
    }, { signal: abort.signal });

    $('scnNewBtn').addEventListener('click', openForm);
    $('scnForm').addEventListener('submit', submitForm);

    $('scnPrev').addEventListener('click', function () {
        state.page = Math.max(1, state.page - 1);
        loadList();
    });

    $('scnNext').addEventListener('click', function () {
        state.page += 1;
        loadList();
    });

    var searchTimer = null;
    $('scnSearch').addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            reload(true);
        }, 300);
    });

    ['scnFilterCategory', 'scnFilterStatus', 'scnFilterPriority', 'scnFilterAssigned',
        'scnDateFrom', 'scnDateTo', 'scnSort', 'scnOverdue'].forEach(function (id) {
        $(id).addEventListener('change', function () {
            reload(true);
        });
    });

    /* ---------- Start ---------- */

    $('scnTableBody').innerHTML = '<tr><td><div class="scn-empty"><span>Loading tickets...</span></div></td></tr>';
    loadMeta().then(function (ok) {
        if (!ok) {
            return;
        }
        applyView();
        return loadList();
    });
})();