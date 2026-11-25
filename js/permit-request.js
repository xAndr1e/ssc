/**
 * Permit Request module (vanilla JS).
 * Talks to controllers/PermitController.php and controllers/PermitApprovalController.php.
 * All permit interfaces (list, create/edit, details, review, history) are rendered inside
 * views/permit-request.php.
 */
(function () {
    'use strict';

    var root = document.getElementById('prmModule');
    if (!root || root.dataset.prmReady === '1') {
        return;
    }
    root.dataset.prmReady = '1';

    var API = root.dataset.endpoint;
    var APPROVAL_API = root.dataset.approvalEndpoint;
    var CSRF = root.dataset.csrf;

    var STATUS_LABELS = {
        draft: 'Draft',
        pending: 'Pending',
        under_review: 'Under Review',
        approved: 'Approved',
        rejected: 'Rejected',
        cancelled: 'Cancelled'
    };

    var ACTION_LABELS = {
        pending: 'Pending',
        approved: 'Approved',
        rejected: 'Rejected',
        returned: 'Returned'
    };

    var state = {
        page: 1,
        perPage: 10,
        tab: 'all',
        meta: { activity_types: [], events: [], can_create: false, can_review: false, me: {} },
        detailId: null,
        searchTimer: null
    };

    /* ---------------------------------------------------------------
     * Small helpers
     * ------------------------------------------------------------- */

    function $(selector, ctx) {
        return (ctx || root).querySelector(selector);
    }

    function $$(selector, ctx) {
        return Array.prototype.slice.call((ctx || root).querySelectorAll(selector));
    }

    function esc(value) {
        return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function fmtDate(value) {
        if (!value) {
            return '-';
        }
        var d = new Date(String(value).slice(0, 10) + 'T00:00:00');
        return isNaN(d) ? '-' : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    }

    function fmtDateTime(value) {
        if (!value) {
            return '-';
        }
        var d = new Date(String(value).replace(' ', 'T'));
        return isNaN(d) ? '-' : d.toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function fmtTime(value) {
        if (!value) {
            return '-';
        }
        var parts = String(value).split(':');
        var h = parseInt(parts[0], 10);
        return ((h % 12) || 12) + ':' + parts[1] + ' ' + (h >= 12 ? 'PM' : 'AM');
    }

    function fmtSize(bytes) {
        bytes = Number(bytes) || 0;
        if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(1) + ' MB';
        }
        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    function badge(status, needsCorrection) {
        if (needsCorrection) {
            return '<span class="prm-badge prm-badge--returned">Needs Correction</span>';
        }
        return '<span class="prm-badge prm-badge--' + esc(status) + '">' + esc(STATUS_LABELS[status] || status) + '</span>';
    }

    function toast(message, type) {
        var box = $('#prmToasts');
        var el = document.createElement('div');
        el.className = 'prm-toast prm-toast--' + (type || 'info');
        el.textContent = message;
        box.appendChild(el);
        setTimeout(function () {
            el.remove();
        }, 4500);
    }

    /** Fetch wrapper: always resolves with the parsed JSON envelope. */
    function request(url, options) {
        options = options || {};
        options.credentials = 'same-origin';
        options.headers = Object.assign({ 'X-CSRF-Token': CSRF }, options.headers || {});

        return fetch(url, options)
            .then(function (res) {
                return res.json().catch(function () {
                    return { success: false, message: 'Unexpected server response.', data: {}, errors: {} };
                });
            })
            .catch(function () {
                return { success: false, message: 'Network error. Please check your connection.', data: {}, errors: {} };
            });
    }

    function get(base, params) {
        return request(base + '?' + new URLSearchParams(params).toString());
    }

    function post(base, action, fields, formData) {
        var body = formData || new FormData();
        body.append('action', action);
        Object.keys(fields || {}).forEach(function (key) {
            body.append(key, fields[key]);
        });
        return request(base + '?action=' + encodeURIComponent(action), { method: 'POST', body: body });
    }

    /* ---------------------------------------------------------------
     * Modals and confirmation
     * ------------------------------------------------------------- */

    function openModal(modal) {
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeModal(modal) {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    function closeAllModals() {
        $$('.prm-modal.is-open').forEach(function (m) {
            if (m.id !== 'prmConfirmModal') {
                closeModal(m);
            }
        });
        state.detailId = null;
    }

    var confirmResolve = null;

    function confirmDialog(title, message, label, tone) {
        $('#prmConfirmTitle').textContent = title;
        $('#prmConfirmMessage').textContent = message;
        var yes = $('#prmConfirmYes');
        yes.textContent = label || 'Confirm';
        yes.className = 'prm-btn prm-btn--' + (tone || 'primary');
        openModal($('#prmConfirmModal'));

        return new Promise(function (resolve) {
            confirmResolve = resolve;
        });
    }

    function settleConfirm(result) {
        closeModal($('#prmConfirmModal'));
        if (confirmResolve) {
            confirmResolve(result);
            confirmResolve = null;
        }
    }

    /* ---------------------------------------------------------------
     * Meta, stats and list
     * ------------------------------------------------------------- */

    function loadMeta() {
        return get(API, { action: 'meta' }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            state.meta = res.data;

            $('#prmCreateBtn').hidden = !state.meta.can_create;
            $('#prmReviewTab').hidden = !state.meta.can_review;

            var types = $('#prmFType');
            types.innerHTML = '<option value="">Select type</option>' + state.meta.activity_types.map(function (t) {
                return '<option value="' + esc(t) + '">' + esc(t) + '</option>';
            }).join('');

            var events = $('#prmFEvent');
            events.innerHTML = '<option value="">None</option>' + state.meta.events.map(function (e) {
                return '<option value="' + esc(e.event_id) + '">' + esc(e.event_title) + ' (' + esc(fmtDate(e.start_date)) + ')</option>';
            }).join('');
        });
    }

    function renderStats(stats) {
        Object.keys(stats).forEach(function (key) {
            var el = $('[data-stat="' + key + '"]');
            if (el) {
                el.textContent = stats[key];
            }
        });
    }

    function filters() {
        return {
            action: 'list',
            page: state.page,
            per_page: state.perPage,
            search: $('#prmSearch').value.trim(),
            status: $('#prmFilterStatus').value,
            date_from: $('#prmDateFrom').value,
            date_to: $('#prmDateTo').value
        };
    }

    function loadList() {
        var body = $('#prmTableBody');
        body.innerHTML = '<tr><td colspan="8" class="prm-empty">Loading permit requests...</td></tr>';

        var req = state.tab === 'assigned'
            ? get(APPROVAL_API, { action: 'assigned', page: state.page, per_page: state.perPage })
            : get(API, filters());

        return req.then(function (res) {
            if (!res.success) {
                body.innerHTML = '<tr><td colspan="8" class="prm-empty">' + esc(res.message) + '</td></tr>';
                return;
            }
            renderRows(res.data);
            renderPagination(res.data);
            if (res.data.stats) {
                renderStats(res.data.stats);
            }
        });
    }

    function actionButtons(p) {
        var html = '<button type="button" class="prm-icon-btn" data-act="view" title="View details"><i class="fa-solid fa-eye"></i></button>';
        var actions = p.actions || [];

        if (actions.indexOf('edit') !== -1) {
            html += '<button type="button" class="prm-icon-btn" data-act="edit" title="Edit"><i class="fa-solid fa-pen"></i></button>';
        }
        if (actions.indexOf('submit') !== -1) {
            html += '<button type="button" class="prm-icon-btn" data-act="submit" title="Submit"><i class="fa-solid fa-paper-plane"></i></button>';
        }
        if (actions.indexOf('cancel') !== -1) {
            html += '<button type="button" class="prm-icon-btn prm-icon-btn--danger" data-act="cancel" title="Cancel request"><i class="fa-solid fa-ban"></i></button>';
        }
        return '<div class="prm-row-actions">' + html + '</div>';
    }

    function renderRows(data) {
        var body = $('#prmTableBody');

        if (!data.permits.length) {
            var msg = state.tab === 'assigned' ? 'No requests are waiting for your review.' : 'No permit requests found.';
            body.innerHTML = '<tr><td colspan="8" class="prm-empty">' + msg + '</td></tr>';
            return;
        }

        body.innerHTML = data.permits.map(function (p) {
            var sub = p.awaiting_label ? '<span class="prm-cell-sub">Awaiting ' + esc(p.awaiting_label) + '</span>' : '';
            return '<tr data-id="' + esc(p.permit_id) + '">' +
                '<td class="prm-ref" data-label="Reference">' + esc(p.permit_reference) + '</td>' +
                '<td class="prm-main" data-label="Activity"><span class="prm-cell-title">' + esc(p.activity_title) + '</span>' + sub + '</td>' +
                '<td data-label="Organization">' + esc(p.organization_name || '-') + '</td>' +
                '<td data-label="Activity Date">' + esc(fmtDate(p.activity_date)) + '</td>' +
                '<td data-label="Requester">' + esc(p.requester_name) + '</td>' +
                '<td data-label="Submitted">' + esc(p.submitted_at ? fmtDate(p.submitted_at) : '-') + '</td>' +
                '<td data-label="Status">' + badge(p.status, p.needs_correction) + '</td>' +
                '<td data-label="Actions">' + actionButtons(p) + '</td>' +
                '</tr>';
        }).join('');
    }

    function renderPagination(data) {
        $('#prmPageInfo').textContent = data.total
            ? 'Showing ' + data.from + '-' + data.to + ' of ' + data.total
            : 'No requests';
        $('#prmPageLabel').textContent = 'Page ' + data.page + ' of ' + data.total_pages;
        $('#prmPrev').disabled = data.page <= 1;
        $('#prmNext').disabled = data.page >= data.total_pages;
        state.page = data.page;
    }

    function refresh() {
        return loadList();
    }

    /* ---------------------------------------------------------------
     * Create / edit form
     * ------------------------------------------------------------- */

    function clearErrors() {
        $$('.prm-error', $('#prmForm')).forEach(function (el) {
            el.textContent = '';
        });
        $$('.is-invalid', $('#prmForm')).forEach(function (el) {
            el.classList.remove('is-invalid');
        });
    }

    function showErrors(errors) {
        Object.keys(errors || {}).forEach(function (field) {
            var holder = $('[data-error-for="' + field + '"]', $('#prmForm'));
            var input = $('[name="' + field + '"]', $('#prmForm'));
            if (holder) {
                holder.textContent = errors[field];
            }
            if (input) {
                input.classList.add('is-invalid');
            }
        });
    }

    function renderFormFiles(attachments) {
        var list = $('#prmFormFiles');
        list.innerHTML = (attachments || []).map(function (a) {
            return '<li data-attachment="' + esc(a.attachment_id) + '">' +
                '<span><a href="' + API + '?action=download&id=' + esc(a.attachment_id) + '">' + esc(a.original_filename) + '</a> ' +
                '<span class="prm-file-meta">' + esc(fmtSize(a.file_size)) + '</span></span>' +
                '<button type="button" class="prm-icon-btn prm-icon-btn--danger" data-remove-file="' + esc(a.attachment_id) + '" title="Remove file">' +
                '<i class="fa-solid fa-trash"></i></button></li>';
        }).join('');
    }

    function openForm(permit) {
        var form = $('#prmForm');
        form.reset();
        clearErrors();

        var editing = !!permit;
        $('#prmFormTitle').textContent = editing ? 'Edit Permit Request' : 'New Permit Request';
        $('#prmFId').value = editing ? permit.permit_id : '';
        $('#prmFDate').min = today();

        var notice = $('#prmFNotice');
        notice.hidden = true;

        if (editing) {
            ['activity_title', 'activity_description', 'organization_name', 'activity_type', 'event_id', 'venue',
                'activity_date', 'expected_participants', 'purpose', 'special_requirements'].forEach(function (name) {
                var input = $('[name="' + name + '"]', form);
                if (input) {
                    input.value = permit[name] === null || permit[name] === undefined ? '' : permit[name];
                }
            });
            $('[name="start_time"]', form).value = permit.start_time ? permit.start_time.slice(0, 5) : '';
            $('[name="end_time"]', form).value = permit.end_time ? permit.end_time.slice(0, 5) : '';

            if (permit.needs_correction) {
                var last = lastReturnRemark(permit);
                notice.textContent = 'This request was returned for correction.' + (last ? ' Reviewer remarks: ' + last : '') +
                    ' Update it and submit again.';
                notice.hidden = false;
            }
        }

        renderFormFiles(editing ? permit.attachments : []);
        openModal($('#prmFormModal'));
        $('#prmFTitleInput').focus();
    }

    function lastReturnRemark(permit) {
        var items = (permit.approvals || []).filter(function (a) {
            return a.action === 'returned' && a.is_current;
        });
        return items.length ? items[items.length - 1].remarks : '';
    }

    function setFormBusy(busy) {
        $('#prmSaveDraft').disabled = busy;
        $('#prmSubmitRequest').disabled = busy;
    }

    function submitForm(mode) {
        var form = $('#prmForm');
        clearErrors();

        var fd = new FormData(form);
        fd.append('mode', mode);
        setFormBusy(true);

        post(API, 'save', {}, fd).then(function (res) {
            setFormBusy(false);

            if (res.errors && Object.keys(res.errors).length) {
                showErrors(res.errors);
            }
            if (!res.success) {
                toast(res.message, 'error');
                if (res.data && res.data.permit_id) {
                    $('#prmFId').value = res.data.permit_id;
                    refresh();
                }
                return;
            }
            toast(res.message, 'success');
            closeModal($('#prmFormModal'));
            refresh();
        });
    }

    function onSubmitClick() {
        confirmDialog('Submit request', 'Submit this permit request for review? You will not be able to edit it afterwards unless it is returned for correction.', 'Submit', 'primary')
            .then(function (yes) {
                if (yes) {
                    submitForm('submit');
                }
            });
    }

    function removeAttachment(id) {
        confirmDialog('Remove file', 'Remove this supporting document?', 'Remove', 'danger').then(function (yes) {
            if (!yes) {
                return;
            }
            post(API, 'delete_attachment', { attachment_id: id }).then(function (res) {
                if (!res.success) {
                    toast(res.message, 'error');
                    return;
                }
                var li = $('[data-attachment="' + id + '"]');
                if (li) {
                    li.remove();
                }
                toast(res.message, 'success');
                if (state.detailId) {
                    openDetails(state.detailId);
                }
            });
        });
    }

    /* ---------------------------------------------------------------
     * Details, history, logs and review
     * ------------------------------------------------------------- */

    function info(label, value) {
        return '<div><span class="prm-info__label">' + esc(label) + '</span><span class="prm-info__value">' + esc(value || '-') + '</span></div>';
    }

    function renderHistory(approvals, permitStatus) {
        if (!approvals.length) {
            return '<p class="prm-cell-sub">No approval activity yet. Records are created when the request is submitted.</p>';
        }

        var inProgress = permitStatus === 'pending' || permitStatus === 'under_review';
        var rounds = {};
        approvals.forEach(function (a) {
            (rounds[a.review_round] = rounds[a.review_round] || []).push(a);
        });
        var keys = Object.keys(rounds);

        return keys.map(function (round) {
            var items = rounds[round].map(function (a) {
                var live = a.is_current && inProgress;
                var notReached = a.action === 'pending' && !live;
                var cls = notReached ? '' : ' prm-step--' + a.action;
                var who;
                var label;

                if (a.action === 'pending' && live && a.reviewer_name) {
                    cls = ' prm-step--active';
                    label = '<span class="prm-badge prm-badge--under_review">In Review</span>';
                } else if (notReached) {
                    label = '<span class="prm-badge prm-badge--none">Not reached</span>';
                } else {
                    label = '<span class="prm-badge prm-badge--' + (a.action === 'returned' ? 'returned' : a.action) + '">' +
                        esc(ACTION_LABELS[a.action]) + '</span>';
                }
                who = a.reviewer_name ? esc(a.reviewer_name) : 'Awaiting ' + esc(a.required_role) + ' reviewer';

                return '<li class="prm-step' + cls + '">' +
                    '<div class="prm-step__head"><span class="prm-step__level">' + esc(a.level_label) + '</span>' + label + '</div>' +
                    '<div class="prm-step__meta">' + who + (a.action_date ? ' &middot; ' + esc(fmtDateTime(a.action_date)) : '') + '</div>' +
                    (a.remarks ? '<p class="prm-step__remarks">' + esc(a.remarks) + '</p>' : '') +
                    '</li>';
            }).join('');

            var title = keys.length > 1 ? '<h4 class="prm-round__title">Review round ' + esc(round) + '</h4>' : '';
            return '<div class="prm-round">' + title + '<ul class="prm-timeline">' + items + '</ul></div>';
        }).join('');
    }

    function renderLogs(logs) {
        if (!logs.length) {
            return '<p class="prm-cell-sub">No activity recorded.</p>';
        }
        return '<ul class="prm-log">' + logs.map(function (l) {
            return '<li><span class="prm-log__when">' + esc(fmtDateTime(l.created_at)) + '</span>' +
                '<span class="prm-log__text"><strong>' + esc(l.user_name) + '</strong> &middot; ' + esc(l.action_description) + '</span></li>';
        }).join('') + '</ul>';
    }

    function renderReviewPanel(review) {
        if (!review.can_start && !review.can_decide) {
            return '';
        }
        if (review.can_start) {
            return '<div class="prm-review"><p class="prm-review__title">' + esc(review.level_label) + '</p>' +
                '<p>Start the review to be assigned to this approval level. You can then approve, reject, or return the request.</p>' +
                '<div class="prm-review__actions"><button type="button" class="prm-btn prm-btn--primary" data-review="start">Review Request</button></div></div>';
        }
        return '<div class="prm-review"><p class="prm-review__title">' + esc(review.level_label) + ' &ndash; your decision</p>' +
            '<div class="prm-field"><label for="prmRemarks">Remarks <span class="prm-cell-sub">(required to reject or return)</span></label>' +
            '<textarea id="prmRemarks" class="prm-input" rows="3" maxlength="1000"></textarea>' +
            '<small class="prm-error" id="prmRemarksError"></small></div>' +
            '<div class="prm-review__actions">' +
            '<button type="button" class="prm-btn prm-btn--success" data-review="approve">Approve</button>' +
            '<button type="button" class="prm-btn prm-btn--warning" data-review="return">Return for Correction</button>' +
            '<button type="button" class="prm-btn prm-btn--danger" data-review="reject">Reject</button>' +
            '</div></div>';
    }

    function renderDetails(data) {
        var p = data.permit;
        p.approvals = data.approvals;

        var files = p.attachments.length
            ? '<ul class="prm-file-list">' + p.attachments.map(function (a) {
                return '<li><span><a href="' + API + '?action=download&id=' + esc(a.attachment_id) + '">' + esc(a.original_filename) + '</a> ' +
                    '<span class="prm-file-meta">' + esc(fmtSize(a.file_size)) + ' &middot; ' + esc(a.uploader_name) + ' &middot; ' + esc(fmtDate(a.uploaded_at)) + '</span></span></li>';
            }).join('') + '</ul>'
            : '<p class="prm-cell-sub">No supporting documents uploaded.</p>';

        var time = p.start_time ? fmtTime(p.start_time) + ' - ' + fmtTime(p.end_time) : '-';

        $('#prmViewTitle').textContent = 'Permit Details';
        $('#prmViewBody').innerHTML =
            '<div class="prm-detail-head"><div><div class="prm-detail-ref">' + esc(p.permit_reference) + '</div>' +
            '<h3 class="prm-detail-title">' + esc(p.activity_title) + '</h3></div>' + badge(p.status, p.needs_correction) + '</div>' +
            renderReviewPanel(data.review) +
            '<div class="prm-info-grid">' +
            info('Requester', p.requester_name) + info('Position', p.position_name) + info('Organization', p.organization_name) +
            info('Activity Type', p.activity_type) + info('Related Event', p.event_title) + info('Venue', p.venue) +
            info('Activity Date', fmtDate(p.activity_date)) + info('Time', time) + info('Expected Participants', p.expected_participants) +
            info('Submitted', p.submitted_at ? fmtDateTime(p.submitted_at) : '-') +
            info('Final Review', p.reviewed_at ? fmtDateTime(p.reviewed_at) : '-') + '</div>' +
            '<div class="prm-block"><span class="prm-info__label">Activity Description</span><p>' + esc(p.activity_description || '-') + '</p></div>' +
            '<div class="prm-block"><span class="prm-info__label">Purpose</span><p>' + esc(p.purpose || '-') + '</p></div>' +
            '<div class="prm-block"><span class="prm-info__label">Special Requirements</span><p>' + esc(p.special_requirements || '-') + '</p></div>' +
            '<h3 class="prm-section-title">Supporting Documents</h3>' + files +
            '<h3 class="prm-section-title">Approval History</h3>' + renderHistory(data.approvals, p.status) +
            '<h3 class="prm-section-title">Activity Log</h3>' + renderLogs(p.logs);

        var footer = $('#prmViewFooter');
        var actions = p.actions || [];
        var html = '';
        if (actions.indexOf('cancel') !== -1) {
            html += '<button type="button" class="prm-btn prm-btn--outline" data-footer="cancel">Cancel Request</button>';
        }
        if (actions.indexOf('edit') !== -1) {
            html += '<button type="button" class="prm-btn prm-btn--outline" data-footer="edit">Edit</button>';
        }
        if (actions.indexOf('submit') !== -1) {
            html += '<button type="button" class="prm-btn prm-btn--primary" data-footer="submit">Submit Request</button>';
        }
        footer.innerHTML = html + '<button type="button" class="prm-btn prm-btn--outline" data-close>Close</button>';
        footer._permit = p;
    }

    function openDetails(id) {
        state.detailId = id;
        $('#prmViewTitle').textContent = 'Permit Details';
        $('#prmViewBody').innerHTML = '<p class="prm-empty">Loading details...</p>';
        $('#prmViewFooter').innerHTML = '<button type="button" class="prm-btn prm-btn--outline" data-close>Close</button>';
        openModal($('#prmViewModal'));

        return get(API, { action: 'get', id: id }).then(function (res) {
            if (!res.success) {
                $('#prmViewBody').innerHTML = '<p class="prm-empty">' + esc(res.message) + '</p>';
                return null;
            }
            renderDetails(res.data);
            return res.data;
        });
    }

    function runReview(kind) {
        var id = state.detailId;
        var remarksEl = $('#prmRemarks');
        var remarks = remarksEl ? remarksEl.value.trim() : '';
        var errorEl = $('#prmRemarksError');
        if (errorEl) {
            errorEl.textContent = '';
        }

        if ((kind === 'reject' || kind === 'return') && remarks === '') {
            if (errorEl) {
                errorEl.textContent = 'Remarks are required to ' + kind + ' a request.';
            }
            if (remarksEl) {
                remarksEl.focus();
            }
            return;
        }

        var text = {
            start: ['Start review', 'Start reviewing this request? It will be assigned to you for this approval level.', 'Start Review', 'primary'],
            approve: ['Approve request', 'Approve this request at your approval level?', 'Approve', 'success'],
            reject: ['Reject request', 'Reject this request? This ends the approval process and cannot be undone.', 'Reject', 'danger'],
            return: ['Return for correction', 'Return this request to the requester for correction?', 'Return', 'warning']
        }[kind];

        confirmDialog(text[0], text[1], text[2], text[3]).then(function (yes) {
            if (!yes) {
                return;
            }
            var fields = { permit_id: id };
            if (kind !== 'start') {
                fields.remarks = remarks;
            }
            post(APPROVAL_API, kind, fields).then(function (res) {
                if (res.errors && res.errors.remarks && errorEl) {
                    errorEl.textContent = res.errors.remarks;
                }
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    openDetails(id);
                    refresh();
                }
            });
        });
    }

    /* ---------------------------------------------------------------
     * Row / footer actions
     * ------------------------------------------------------------- */

    function loadForEdit(id) {
        return get(API, { action: 'get', id: id }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            var p = res.data.permit;
            p.approvals = res.data.approvals;
            closeAllModals();
            openForm(p);
        });
    }

    function submitExisting(id) {
        confirmDialog('Submit request', 'Submit this permit request for review? You will not be able to edit it afterwards unless it is returned for correction.', 'Submit', 'primary')
            .then(function (yes) {
                if (!yes) {
                    return;
                }
                post(API, 'submit', { permit_id: id }).then(function (res) {
                    toast(res.message, res.success ? 'success' : 'error');
                    if (res.success) {
                        closeAllModals();
                        refresh();
                    }
                });
            });
    }

    function cancelPermit(id) {
        confirmDialog('Cancel request', 'Cancel this permit request? This cannot be undone.', 'Cancel Request', 'danger').then(function (yes) {
            if (!yes) {
                return;
            }
            post(API, 'cancel', { permit_id: id }).then(function (res) {
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    closeAllModals();
                    refresh();
                }
            });
        });
    }

    function handleAct(act, id) {
        if (act === 'view') {
            openDetails(id);
        } else if (act === 'edit') {
            loadForEdit(id);
        } else if (act === 'submit') {
            submitExisting(id);
        } else if (act === 'cancel') {
            cancelPermit(id);
        }
    }

    /* ---------------------------------------------------------------
     * Event wiring
     * ------------------------------------------------------------- */

    function bind() {
        $('#prmCreateBtn').addEventListener('click', function () {
            openForm(null);
        });

        $('#prmSaveDraft').addEventListener('click', function () {
            submitForm('draft');
        });
        $('#prmSubmitRequest').addEventListener('click', onSubmitClick);

        $('#prmTableBody').addEventListener('click', function (e) {
            var btn = e.target.closest('[data-act]');
            var row = e.target.closest('tr[data-id]');
            if (btn && row) {
                handleAct(btn.dataset.act, row.dataset.id);
            }
        });

        $('#prmFormFiles').addEventListener('click', function (e) {
            var btn = e.target.closest('[data-remove-file]');
            if (btn) {
                removeAttachment(btn.dataset.removeFile);
            }
        });

        $('#prmViewBody').addEventListener('click', function (e) {
            var btn = e.target.closest('[data-review]');
            if (btn) {
                runReview(btn.dataset.review);
            }
        });

        $('#prmViewFooter').addEventListener('click', function (e) {
            var btn = e.target.closest('[data-footer]');
            var permit = $('#prmViewFooter')._permit;
            if (btn && permit) {
                handleAct(btn.dataset.footer, permit.permit_id);
            }
        });

        $('#prmConfirmYes').addEventListener('click', function () {
            settleConfirm(true);
        });
        $('#prmConfirmNo').addEventListener('click', function () {
            settleConfirm(false);
        });

        root.addEventListener('click', function (e) {
            if (e.target.closest('[data-close]')) {
                var modal = e.target.closest('.prm-modal');
                closeModal(modal);
                if (modal.id === 'prmViewModal') {
                    state.detailId = null;
                }
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || !document.body.contains(root)) {
                return;
            }
            if ($('#prmConfirmModal').classList.contains('is-open')) {
                settleConfirm(false);
            } else {
                closeAllModals();
            }
        });

        $('#prmTabs').addEventListener('click', function (e) {
            var tab = e.target.closest('[data-tab]');
            if (!tab) {
                return;
            }
            state.tab = tab.dataset.tab;
            state.page = 1;
            $$('.prm-tab').forEach(function (t) {
                t.classList.toggle('is-active', t === tab);
            });
            $('#prmToolbar').hidden = state.tab === 'assigned';
            refresh();
        });

        $('#prmSearch').addEventListener('input', function () {
            clearTimeout(state.searchTimer);
            state.searchTimer = setTimeout(function () {
                state.page = 1;
                refresh();
            }, 300);
        });

        ['#prmFilterStatus', '#prmDateFrom', '#prmDateTo'].forEach(function (sel) {
            $(sel).addEventListener('change', function () {
                state.page = 1;
                refresh();
            });
        });

        $('#prmClear').addEventListener('click', function () {
            $('#prmSearch').value = '';
            $('#prmFilterStatus').value = '';
            $('#prmDateFrom').value = '';
            $('#prmDateTo').value = '';
            state.page = 1;
            refresh();
        });

        $('#prmPrev').addEventListener('click', function () {
            state.page = Math.max(1, state.page - 1);
            refresh();
        });
        $('#prmNext').addEventListener('click', function () {
            state.page += 1;
            refresh();
        });
    }

    bind();
    loadMeta().then(refresh);
})();