(function () {
    'use strict';

    var root = document.getElementById('svyModule');
    if (!root || root.dataset.ready === '1') {
        return;
    }
    root.dataset.ready = '1';

    /* Document-level listeners are removed when the module is loaded again by the portal navigation. */
    if (window.__svyAbort) {
        window.__svyAbort.abort();
    }
    var abort = new AbortController();
    window.__svyAbort = abort;

    var ENDPOINT = root.dataset.endpoint;
    var CSRF = root.dataset.csrf;

    var COLUMNS = [
        ['Survey Title'], ['Category'], ['Created By'], ['Status'], ['Start Date'],
        ['End Date'], ['Responses'], ['Created'], ['Actions', 'svy-col-actions']
    ];

    var STATS = {
        manage: [
            ['Total Surveys', 'total'], ['Published Surveys', 'published'], ['Draft Surveys', 'draft'],
            ['Closed Surveys', 'closed'], ['Total Responses', 'responses']
        ],
        available: [
            ['Open Surveys', 'available'], ['Answered', 'answered'], ['Still To Answer', 'remaining']
        ]
    };

    /* Lifecycle buttons. "post" is the controller action; the server decides if the step is allowed. */
    var LIFECYCLE = {
        publish: {
            label: 'Publish', icon: 'fa-rocket', primary: true,
            title: 'Publish survey',
            description: 'Respondents can answer once the survey is open. Questions lock after the first response, and anonymity and repeat settings can no longer change.',
            confirm: 'Publish', done: 'Survey published.'
        },
        close: {
            label: 'Close Survey', icon: 'fa-lock',
            title: 'Close survey',
            description: 'New responses will be rejected. Existing responses are kept and results stay available.',
            confirm: 'Close Survey', danger: true
        },
        archive: {
            label: 'Archive', icon: 'fa-box-archive',
            title: 'Archive survey',
            description: 'The survey is kept for historical review only. This step cannot be undone.',
            confirm: 'Archive', danger: true
        }
    };

    var state = {
        view: 'manage',
        page: 1,
        perPage: 10,
        meta: null,
        statusLabels: {},
        typeLabels: {},
        surveys: {},
        requestId: 0,
        detail: null,
        take: null,
        resultsId: 0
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

    function toInputValue(value) {
        return value ? String(value).replace(' ', 'T').slice(0, 16) : '';
    }

    function periodText(s) {
        if (s.start_date && s.end_date) {
            return fmtDateTime(s.start_date) + ' to ' + fmtDateTime(s.end_date);
        }
        if (s.start_date) {
            return 'From ' + fmtDateTime(s.start_date);
        }
        if (s.end_date) {
            return 'Until ' + fmtDateTime(s.end_date);
        }
        return 'No time limit';
    }

    function statusPills(s) {
        var html = '<span class="svy-pill svy-pill--' + esc(s.status) + '">' + esc(state.statusLabels[s.status] || s.status) + '</span>';
        if (s.status === 'published' && s.availability === 'scheduled') {
            html += '<span class="svy-pill svy-pill--scheduled">Scheduled</span>';
        } else if (s.status === 'published' && s.availability === 'expired') {
            html += '<span class="svy-pill svy-pill--expired">Ended</span>';
        }
        return html;
    }

    function anonPill(s) {
        return s.is_anonymous ? '<span class="svy-pill svy-pill--anonymous"><i class="fa-solid fa-user-secret"></i> Anonymous</span>' : '';
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'svy-toast svy-toast--' + (type || 'success');
        el.textContent = message;
        $('svyToasts').appendChild(el);
        setTimeout(function () {
            el.remove();
        }, 4500);
    }

    function lockCheck() {
        document.body.classList.toggle('svy-lock', !!root.querySelector('.svy-modal.is-open'));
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
        if (id === 'svyBuilderModal') {
            state.detail = null;
        } else if (id === 'svyTakeModal') {
            state.take = null;
        } else if (id === 'svyResultsModal') {
            state.resultsId = 0;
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

    function clearErrors(scope) {
        scope.querySelectorAll('[data-error-for]').forEach(function (el) {
            el.textContent = '';
        });
        scope.querySelectorAll('.is-invalid').forEach(function (el) {
            el.classList.remove('is-invalid');
        });
    }

    function showErrors(scope, errors) {
        Object.keys(errors || {}).forEach(function (field) {
            var slot = scope.querySelector('[data-error-for="' + field + '"]');
            var input = scope.querySelector('[name="' + field + '"]');
            if (slot) {
                slot.textContent = errors[field];
            }
            if (input) {
                input.classList.add('is-invalid');
            }
        });
    }

    function optionList(items) {
        return items.map(function (item) {
            var value = typeof item === 'object' ? item.value : item;
            var label = typeof item === 'object' ? item.label : item;
            return '<option value="' + esc(value) + '">' + esc(label) + '</option>';
        }).join('');
    }

    function emptyBlock(title, hint, isError) {
        return '<div class="svy-empty' + (isError ? ' svy-empty--error' : '') + '"><strong>' + esc(title) + '</strong><span>' + esc(hint) + '</span></div>';
    }

    /* ---------- Confirmation prompt ---------- */

    function confirmDialog(opts) {
        return new Promise(function (resolve) {
            var yes = $('svyConfirmYes');
            $('svyConfirmTitle').textContent = opts.title;
            $('svyConfirmDesc').textContent = opts.description || '';
            yes.textContent = opts.confirm || 'Confirm';
            yes.classList.toggle('is-danger', !!opts.danger);
            openModal('svyConfirmModal');
            yes.focus();

            function done(value) {
                yes.onclick = null;
                $('svyConfirmNo').onclick = null;
                closeModal('svyConfirmModal');
                resolve(value);
            }

            yes.onclick = function () {
                done(true);
            };
            $('svyConfirmNo').onclick = function () {
                done(false);
            };
        });
    }

    /* ---------- Metadata ---------- */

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
            d.question_types.forEach(function (t) {
                state.typeLabels[t.value] = t.label;
            });

            $('svyFilterCategory').insertAdjacentHTML('beforeend', optionList(d.categories));
            $('svyFCategory').insertAdjacentHTML('beforeend', optionList(d.categories));
            $('svyFilterStatus').insertAdjacentHTML('beforeend', optionList(d.statuses));
            $('svyQType').innerHTML = '<option value="">Select type</option>' + optionList(d.question_types);

            var max = [];
            for (var n = 3; n <= d.limits.rating_max_limit; n++) {
                max.push({ value: n, label: '1 to ' + n });
            }
            $('svyQRatingMax').innerHTML = optionList(max);
            $('svyQRatingMax').value = String(d.limits.rating_default);
            $('svyQOptionsHint').textContent = 'Between ' + d.limits.min_options + ' and ' + d.limits.max_options + ' options, up to ' +
                d.limits.max_option_length + ' characters each.';
            return true;
        });
    }

    /* ---------- Listing ---------- */

    function filters() {
        var params = {
            view: state.view,
            search: $('svySearch').value.trim(),
            category: $('svyFilterCategory').value,
            date_from: $('svyDateFrom').value,
            date_to: $('svyDateTo').value,
            sort: $('svySort').value,
            page: state.page,
            per_page: state.perPage
        };
        if (state.view === 'manage') {
            params.status = $('svyFilterStatus').value;
        }
        return params;
    }

    function applyView() {
        var manage = state.view === 'manage';
        root.querySelectorAll('[data-view]').forEach(function (btn) {
            btn.classList.toggle('is-active', btn.dataset.view === state.view);
        });
        $('svyFilterStatus').hidden = !manage;
        $('svyTableCard').hidden = !manage;
        $('svyCards').hidden = manage;
        $('svyTableHead').innerHTML = COLUMNS.map(function (c) {
            return '<th' + (c[1] ? ' class="' + c[1] + '"' : '') + '>' + c[0] + '</th>';
        }).join('');
    }

    function loadList() {
        var id = ++state.requestId;
        var manage = state.view === 'manage';
        if (manage) {
            $('svyTableBody').innerHTML = '<tr><td colspan="' + COLUMNS.length + '"><div class="svy-empty"><span>Loading surveys...</span></div></td></tr>';
        } else {
            $('svyCards').innerHTML = '<div class="svy-empty"><span>Loading surveys...</span></div>';
        }

        return get('list', filters()).then(function (res) {
            if (id !== state.requestId) {
                return;
            }
            if (!res.success) {
                var err = emptyBlock('Surveys could not be loaded', res.message, true);
                if (manage) {
                    $('svyTableBody').innerHTML = '<tr><td colspan="' + COLUMNS.length + '">' + err + '</td></tr>';
                } else {
                    $('svyCards').innerHTML = err;
                }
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

    function renderStats(stats, view) {
        var data = {};
        Object.keys(stats).forEach(function (k) {
            data[k] = stats[k];
        });
        if (view === 'available') {
            data.remaining = Math.max(0, (stats.available || 0) - (stats.answered || 0));
        }
        $('svyStats').innerHTML = STATS[view].map(function (c) {
            return '<div class="svy-stat"><span class="svy-stat__label">' + c[0] + '</span><span class="svy-stat__value">' +
                esc(data[c[1]] || 0) + '</span></div>';
        }).join('');
    }

    function isFiltering() {
        return !!($('svySearch').value.trim() || $('svyFilterCategory').value ||
            (state.view === 'manage' && $('svyFilterStatus').value) || $('svyDateFrom').value || $('svyDateTo').value);
    }

    function surveyRow(s) {
        var actions = '<div class="svy-actions"><button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="open" data-id="' +
            s.survey_id + '"><i class="fa-solid ' + (s.can_manage ? 'fa-pen-to-square' : 'fa-eye') + '"></i><span>' +
            (s.can_manage ? 'Manage' : 'View') + '</span></button>';
        if (s.can_results && s.status !== 'draft') {
            actions += '<button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="results" data-id="' +
                s.survey_id + '"><i class="fa-solid fa-chart-column"></i><span>Results</span></button>';
        }
        actions += '</div>';

        return '<tr>' +
            '<td data-label="Title"><div class="svy-cell-title"><button type="button" class="svy-link" data-act="open" data-id="' +
            s.survey_id + '">' + esc(s.survey_title) + '</button>' + anonPill(s) + '</div></td>' +
            '<td data-label="Category"><span class="svy-muted">' + esc(s.survey_category) + '</span></td>' +
            '<td data-label="Created By"><span class="svy-muted">' + esc(s.creator_name || '') + '</span></td>' +
            '<td data-label="Status"><div class="svy-pills">' + statusPills(s) + '</div></td>' +
            '<td data-label="Start"><span class="svy-muted">' + (s.start_date ? fmtDate(s.start_date) : '-') + '</span></td>' +
            '<td data-label="End"><span class="svy-muted">' + (s.end_date ? fmtDate(s.end_date) : '-') + '</span></td>' +
            '<td data-label="Responses"><span class="svy-muted">' + esc(s.response_count) + '</span></td>' +
            '<td data-label="Created"><span class="svy-muted">' + fmtDate(s.created_at) + '</span></td>' +
            '<td class="svy-col-actions">' + actions + '</td></tr>';
    }

    function surveyCard(s) {
        var minutes = Math.max(1, Math.ceil(s.question_count * 0.5));
        var done = !s.allow_multiple_responses && s.has_responded;
        var participation = '';
        if (s.participation_known) {
            participation = s.has_responded
                ? '<span class="svy-pill svy-pill--done"><i class="fa-solid fa-circle-check"></i> Answered</span>'
                : '<span class="svy-pill">Not answered yet</span>';
        }

        return '<article class="svy-survey-card">' +
            '<div class="svy-pills"><span class="svy-pill">' + esc(s.survey_category) + '</span>' + anonPill(s) + participation + '</div>' +
            '<h3 class="svy-survey-card__title">' + esc(s.survey_title) + '</h3>' +
            '<p class="svy-survey-card__desc">' + esc(s.survey_description || 'No description provided.') + '</p>' +
            '<div class="svy-survey-card__meta">' +
            '<span><i class="fa-regular fa-calendar"></i> ' + periodText(s) + '</span>' +
            '<span><i class="fa-regular fa-clock"></i> About ' + minutes + ' min, ' + esc(s.question_count) + ' question' + (s.question_count === 1 ? '' : 's') + '</span>' +
            '</div>' +
            '<div class="svy-survey-card__footer"><button type="button" class="svy-btn svy-btn--primary"' + (done ? ' disabled' : '') +
            ' data-act="take" data-id="' + s.survey_id + '"><i class="fa-solid fa-play"></i><span>' + (done ? 'Already Answered' : 'Start Survey') + '</span></button></div>' +
            '</article>';
    }

    function renderList(data) {
        state.surveys = {};
        data.surveys.forEach(function (s) {
            state.surveys[s.survey_id] = s;
        });
        state.page = data.page;
        renderStats(data.stats, data.view);

        var manage = data.view === 'manage';
        var hint = isFiltering() ? 'Try a different search or clear the filters.'
            : (manage ? 'Use Create Survey to start your first one.' : 'Surveys that are open for responses will appear here.');

        if (manage) {
            $('svyTableBody').innerHTML = data.surveys.length
                ? data.surveys.map(surveyRow).join('')
                : '<tr><td colspan="' + COLUMNS.length + '">' + emptyBlock('No surveys found', hint) + '</td></tr>';
        } else {
            $('svyCards').innerHTML = data.surveys.length
                ? data.surveys.map(surveyCard).join('')
                : emptyBlock('No surveys found', hint);
        }

        $('svyPageInfo').textContent = data.total
            ? 'Showing ' + data.from + '-' + data.to + ' of ' + data.total + ' survey' + (data.total === 1 ? '' : 's')
            : 'No surveys';
        $('svyPageLabel').textContent = 'Page ' + data.page + ' of ' + data.total_pages;
        $('svyPrev').disabled = data.page <= 1;
        $('svyNext').disabled = data.page >= data.total_pages;
    }

    /* ---------- Create / edit survey details ---------- */

    function openForm(survey) {
        var form = $('svyForm');
        form.reset();
        clearErrors(form);
        var editing = !!survey;
        var published = editing && survey.status === 'published';

        $('svyFormTitle').textContent = editing ? 'Edit Survey Details' : 'Create Survey';
        $('svyFId').value = editing ? survey.survey_id : '';

        if (editing) {
            $('svyFTitle').value = survey.survey_title;
            $('svyFDescription').value = survey.survey_description || '';
            $('svyFCategory').value = survey.survey_category;
            $('svyFStart').value = toInputValue(survey.start_date);
            $('svyFEnd').value = toInputValue(survey.end_date);
            $('svyFAnonymous').checked = !!survey.is_anonymous;
            $('svyFMultiple').checked = !!survey.allow_multiple_responses;
        }

        /* A published survey keeps its anonymity, repeat rule and start date (the server enforces this too). */
        $('svyFAnonymous').disabled = published;
        $('svyFMultiple').disabled = published;
        $('svyFStart').disabled = published;
        $('svyFHint').textContent = published
            ? 'This survey is published, so anonymity, repeat responses and the start date are locked. You can still change the title, description, category and end date.'
            : 'Leave the dates empty for a survey with no time limit. You add the questions next.';

        openModal('svyFormModal');
        $('svyFTitle').focus();
    }

    function submitForm(event) {
        event.preventDefault();
        var form = $('svyForm');
        clearErrors(form);

        var errors = {};
        var title = form.survey_title.value.trim();
        if (title.length < 3) {
            errors.survey_title = 'Title must be at least 3 characters.';
        }
        if (!form.survey_category.value) {
            errors.survey_category = 'Please choose a category.';
        }
        if (form.start_date.value && form.end_date.value && form.end_date.value <= form.start_date.value) {
            errors.end_date = 'End date must be after the start date.';
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var editing = !!$('svyFId').value;
        var button = $('svyFSubmit');
        setBusy(button, true, 'Saving...');
        post(editing ? 'update' : 'create', new FormData(form)).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('svyFormModal');
            if (editing) {
                afterChange(res.message);
            } else {
                toast(res.message, 'success');
                loadList();
                openBuilder(res.data.survey_id, false);
            }
        });
    }

    /* ---------- Builder ---------- */

    function infoItem(label, valueHtml) {
        return '<div class="svy-info__item"><span class="svy-info__label">' + label +
            '</span><span class="svy-info__value">' + valueHtml + '</span></div>';
    }

    function optionsPreview(q) {
        if (!q.options) {
            return '';
        }
        if (q.question_type === 'rating') {
            return 'Scale: ' + q.options.min + ' to ' + q.options.max;
        }
        return 'Options: ' + q.options.join(' | ');
    }

    function questionListHtml(questions, editable) {
        if (!questions.length) {
            return '<p class="svy-muted">No questions yet.' + (editable ? ' Use Add Question to start building the survey.' : '') + '</p>';
        }
        return '<ul class="svy-qlist">' + questions.map(function (q, i) {
            var buttons = '';
            if (editable) {
                buttons = '<div class="svy-qitem__actions">' +
                    '<button type="button" class="svy-icon-btn" data-act="move-up" data-id="' + q.question_id + '" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-up"></i></button>' +
                    '<button type="button" class="svy-icon-btn" data-act="move-down" data-id="' + q.question_id + '" aria-label="Move down"' + (i === questions.length - 1 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-down"></i></button>' +
                    '<button type="button" class="svy-icon-btn" data-act="edit-question" data-id="' + q.question_id + '" aria-label="Edit question"><i class="fa-solid fa-pen"></i></button>' +
                    '<button type="button" class="svy-icon-btn" data-act="remove-question" data-id="' + q.question_id + '" aria-label="Remove question"><i class="fa-solid fa-trash"></i></button>' +
                    '</div>';
            }
            return '<li class="svy-qitem"><span class="svy-qitem__num">' + (i + 1) + '.</span><div class="svy-qitem__main">' +
                '<span class="svy-qitem__text">' + esc(q.question_text) + '</span>' +
                '<div class="svy-qitem__meta"><span class="svy-tag">' + esc(state.typeLabels[q.question_type] || q.question_type) + '</span>' +
                (q.is_required ? '<span class="svy-tag svy-tag--required">Required</span>' : '') + '</div>' +
                (q.options ? '<span class="svy-qitem__opts">' + esc(optionsPreview(q)) + '</span>' : '') +
                '</div>' + buttons + '</li>';
        }).join('') + '</ul>';
    }

    function lockNotice(s, caps) {
        /* Only managers see why editing is off; view_results is true exactly when the user manages the survey. */
        if (caps.edit_questions || !caps.view_results) {
            return '';
        }
        if (s.response_count > 0) {
            return '<p class="svy-notice svy-notice--warning">Questions are locked because ' + esc(s.response_count) +
                ' response' + (s.response_count === 1 ? ' has' : 's have') + ' been submitted. This keeps every answer matched to the question it was given for.</p>';
        }
        return '<p class="svy-notice svy-notice--warning">Questions can no longer be changed because this survey is ' + esc(s.status) + '.</p>';
    }

    function renderBuilder(data) {
        var s = data.survey;
        var caps = data.capabilities;
        var questions = data.questions;

        var actions = '';
        if (caps.edit_details) {
            actions += '<button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="edit-details"><i class="fa-solid fa-pen-to-square"></i><span>Edit Details</span></button>';
        }
        actions += '<button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="preview"' + (questions.length ? '' : ' disabled') + '><i class="fa-solid fa-eye"></i><span>Preview</span></button>';
        if (caps.respond) {
            actions += '<button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="take" data-id="' + s.survey_id + '"><i class="fa-solid fa-play"></i><span>Answer Survey</span></button>';
        }
        if (caps.view_results && s.status !== 'draft') {
            actions += '<button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="results" data-id="' + s.survey_id + '"><i class="fa-solid fa-chart-column"></i><span>View Results</span></button>';
        }
        ['publish', 'close', 'archive'].forEach(function (key) {
            if (caps[key]) {
                var cfg = LIFECYCLE[key];
                actions += '<button type="button" class="svy-btn svy-btn--sm ' + (cfg.primary ? 'svy-btn--primary' : 'svy-btn--outline') +
                    '" data-act="lifecycle" data-step="' + key + '"><i class="fa-solid ' + cfg.icon + '"></i><span>' + cfg.label + '</span></button>';
            }
        });

        var info = infoItem('Category', esc(s.survey_category)) +
            infoItem('Created By', esc(s.creator_name || '')) +
            infoItem('Created', fmtDateTime(s.created_at)) +
            infoItem('Opens', s.start_date ? fmtDateTime(s.start_date) : 'Immediately') +
            infoItem('Closes', s.end_date ? fmtDateTime(s.end_date) : 'No end date') +
            infoItem('Responses', esc(s.response_count)) +
            infoItem('Responses Per Person', s.allow_multiple_responses ? 'Multiple allowed' : 'One only');

        $('svyBuilderTitle').textContent = s.survey_title;
        $('svyBuilderBody').innerHTML =
            '<div class="svy-detail__head"><div class="svy-pills">' + statusPills(s) + anonPill(s) + '</div>' +
            '<h3 class="svy-detail__title">' + esc(s.survey_title) + '</h3>' +
            (s.survey_description ? '<p class="svy-text">' + esc(s.survey_description) + '</p>' : '') + '</div>' +
            '<div class="svy-info">' + info + '</div>' +
            '<div class="svy-panel"><h3 class="svy-panel__title">Actions</h3><div class="svy-actions">' + actions + '</div></div>' +
            '<h3 class="svy-section-title"><span>Questions (' + questions.length + ')</span>' +
            (caps.edit_questions ? '<button type="button" class="svy-btn svy-btn--primary svy-btn--sm" data-act="add-question"><i class="fa-solid fa-plus"></i><span>Add Question</span></button>' : '') +
            '</h3>' +
            lockNotice(s, caps) +
            questionListHtml(questions, caps.edit_questions) +
            (caps.view_logs
                ? '<h3 class="svy-section-title"><span>Activity Log</span><button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="load-logs">Load Activity Log</button></h3><div id="svyLogs"></div>'
                : '');
    }

    function openBuilder(id, keepScroll) {
        var body = $('svyBuilderBody');
        var scroll = keepScroll ? body.scrollTop : 0;
        if (!keepScroll) {
            $('svyBuilderTitle').textContent = 'Survey';
            body.innerHTML = '<div class="svy-empty"><span>Loading survey...</span></div>';
        }
        openModal('svyBuilderModal');

        return get('get', { id: id }).then(function (res) {
            if (!res.success) {
                if (!keepScroll) {
                    closeModal('svyBuilderModal');
                }
                toast(res.message, 'error');
                return;
            }
            state.detail = {
                survey: res.data.survey,
                questions: res.data.questions,
                caps: res.data.capabilities
            };
            renderBuilder(res.data);
            body.scrollTop = scroll;
        });
    }

    /* After a successful change: refresh the open builder and the list behind it. */
    function afterChange(message) {
        toast(message, 'success');
        if (state.detail) {
            openBuilder(state.detail.survey.survey_id, true);
        }
        loadList();
    }

    function currentId() {
        return state.detail ? state.detail.survey.survey_id : 0;
    }

    function runPost(action, fields, button, busyText) {
        var fd = new FormData();
        fd.set('survey_id', currentId());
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
                if (state.detail) {
                    openBuilder(currentId(), true);
                }
            }
            return res;
        });
    }

    function doLifecycle(step, button) {
        var cfg = LIFECYCLE[step];
        if (!cfg) {
            return;
        }
        confirmDialog({
            title: cfg.title,
            description: cfg.description,
            confirm: cfg.confirm,
            danger: cfg.danger
        }).then(function (ok) {
            if (ok) {
                runPost(step, {}, button, 'Saving...');
            }
        });
    }

    function moveQuestion(id, delta) {
        var ids = state.detail.questions.map(function (q) {
            return q.question_id;
        });
        var from = ids.indexOf(Number(id));
        var to = from + delta;
        if (from < 0 || to < 0 || to >= ids.length) {
            return;
        }
        ids.splice(to, 0, ids.splice(from, 1)[0]);
        runPost('questions_reorder', { order: JSON.stringify(ids) }, null, '');
    }

    function removeQuestion(id) {
        confirmDialog({
            title: 'Remove question',
            description: 'This question will be removed from the survey.',
            confirm: 'Remove',
            danger: true
        }).then(function (ok) {
            if (ok) {
                runPost('question_remove', { question_id: id }, null, '');
            }
        });
    }

    function loadLogs(button) {
        setBusy(button, true, 'Loading...');
        get('logs', { id: currentId() }).then(function (res) {
            setBusy(button, false);
            var box = $('svyLogs');
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            var logs = res.data.logs;
            box.innerHTML = logs.length
                ? '<ul class="svy-timeline">' + logs.map(function (l) {
                    return '<li class="svy-timeline__item"><span>' + esc(l.action_description) +
                        (l.user_name ? ' <span class="svy-muted">by ' + esc(l.user_name) + '</span>' : '') +
                        '</span><span class="svy-timeline__time">' + fmtDateTime(l.created_at) + '</span></li>';
                }).join('') + '</ul>'
                : '<p class="svy-muted">No activity yet.</p>';
        });
    }

    /* ---------- Question form ---------- */

    function toggleQuestionType() {
        var type = $('svyQType').value;
        $('svyQChoiceWrap').hidden = !(type === 'multiple_choice' || type === 'checkbox');
        $('svyQRatingWrap').hidden = type !== 'rating';
    }

    function openQuestionForm(question) {
        var form = $('svyQForm');
        form.reset();
        clearErrors(form);
        var editing = !!question;

        $('svyQTitle').textContent = editing ? 'Edit Question' : 'Add Question';
        $('svyQId').value = editing ? question.question_id : '';
        $('svyQOptions').value = '';
        $('svyQRatingMax').value = String(state.meta.limits.rating_default);

        if (editing) {
            $('svyQType').value = question.question_type;
            $('svyQText').value = question.question_text;
            $('svyQRequired').checked = !!question.is_required;
            if (question.question_type === 'rating' && question.options) {
                $('svyQRatingMax').value = String(question.options.max);
            } else if (question.options) {
                $('svyQOptions').value = question.options.join('\n');
            }
        }
        toggleQuestionType();
        openModal('svyQuestionModal');
        $('svyQType').focus();
    }

    function submitQuestionForm(event) {
        event.preventDefault();
        var form = $('svyQForm');
        clearErrors(form);

        var type = $('svyQType').value;
        var errors = {};
        var options = null;

        if (!type) {
            errors.question_type = 'Please choose a question type.';
        }
        if (form.question_text.value.trim().length < 3) {
            errors.question_text = 'Question must be at least 3 characters.';
        }
        if (type === 'multiple_choice' || type === 'checkbox') {
            options = $('svyQOptions').value.split('\n').map(function (line) {
                return line.trim();
            }).filter(function (line) {
                return line !== '';
            });
            if (options.length < state.meta.limits.min_options) {
                errors.options = 'Add at least ' + state.meta.limits.min_options + ' options, one per line.';
            }
        } else if (type === 'rating') {
            options = { max: Number($('svyQRatingMax').value) };
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var editing = !!$('svyQId').value;
        var fd = new FormData();
        fd.set('survey_id', currentId());
        if (editing) {
            fd.set('question_id', $('svyQId').value);
        }
        fd.set('question_type', type);
        fd.set('question_text', form.question_text.value.trim());
        fd.set('is_required', $('svyQRequired').checked ? '1' : '');
        fd.set('options', options === null ? '' : JSON.stringify(options));

        var button = $('svyQSubmit');
        setBusy(button, true, 'Saving...');
        post(editing ? 'question_update' : 'question_add', fd).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('svyQuestionModal');
            afterChange(res.message);
        });
    }

    /* ---------- Question inputs (shared by preview and answering) ---------- */

    function fieldHtml(q, index, disabled) {
        var name = 'q_' + q.question_id;
        var dis = disabled ? ' disabled' : '';
        var limits = state.meta.limits;
        var input = '';
        var opts = q.options || [];

        if (q.question_type === 'short_text') {
            input = '<input type="text" class="svy-input" name="' + name + '" maxlength="' + limits.max_short_answer + '"' + dis + '>';
        } else if (q.question_type === 'long_text') {
            input = '<textarea class="svy-input" name="' + name + '" rows="4" maxlength="' + limits.max_long_answer + '"' + dis + '></textarea>';
        } else if (q.question_type === 'multiple_choice' || q.question_type === 'checkbox') {
            var kind = q.question_type === 'checkbox' ? 'checkbox' : 'radio';
            input = opts.map(function (o) {
                return '<label class="svy-choice"><input type="' + kind + '" name="' + name + '" value="' + esc(o) + '"' + dis + '><span>' + esc(o) + '</span></label>';
            }).join('');
            if (kind === 'checkbox') {
                input += '<small class="svy-hint">Select all that apply.</small>';
            }
        } else if (q.question_type === 'rating') {
            var min = q.options ? q.options.min : 1;
            var max = q.options ? q.options.max : limits.rating_default;
            var scale = '';
            for (var n = min; n <= max; n++) {
                scale += '<label><input type="radio" name="' + name + '" value="' + n + '"' + dis + '><span>' + n + '</span></label>';
            }
            input = '<div class="svy-rating" role="radiogroup">' + scale + '</div><small class="svy-hint">' + min + ' is the lowest, ' + max + ' is the highest.</small>';
        } else if (q.question_type === 'yes_no') {
            input = '<label class="svy-choice"><input type="radio" name="' + name + '" value="yes"' + dis + '><span>Yes</span></label>' +
                '<label class="svy-choice"><input type="radio" name="' + name + '" value="no"' + dis + '><span>No</span></label>';
        }

        return '<div class="svy-question"><div class="svy-question__label"><span class="svy-question__num">' + (index + 1) + '.</span><span>' +
            esc(q.question_text) + (q.is_required ? ' <span class="svy-req" title="Required">*</span>' : '') + '</span></div>' +
            '<div class="svy-question__body">' + input + '</div><small class="svy-error" data-error-for="' + name + '"></small></div>';
    }

    function questionsHtml(questions, disabled) {
        return questions.map(function (q, i) {
            return fieldHtml(q, i, disabled);
        }).join('');
    }

    function introHtml(s) {
        return '<div class="svy-intro"><div class="svy-pills"><span class="svy-pill">' + esc(s.survey_category) + '</span>' + anonPill(s) + '</div>' +
            '<h3 class="svy-detail__title">' + esc(s.survey_title) + '</h3>' +
            (s.survey_description ? '<p class="svy-text">' + esc(s.survey_description) + '</p>' : '') +
            (s.is_anonymous
                ? '<p class="svy-notice">This survey is anonymous. Your name and account are not saved with your answers.</p>'
                : '<p class="svy-notice">Your responses are linked to your account. Questions marked * are required.</p>') + '</div>';
    }

    function openPreview() {
        if (!state.detail || !state.detail.questions.length) {
            return;
        }
        var s = state.detail.survey;
        $('svyPreviewTitle').textContent = 'Preview';
        $('svyPreviewBody').innerHTML = '<p class="svy-notice svy-notice--warning">Preview only. Nothing you select here is saved.</p>' +
            introHtml(s) + questionsHtml(state.detail.questions, true);
        openModal('svyPreviewModal');
    }

    /* ---------- Answering ---------- */

    function openTake(id) {
        $('svyTakeTitle').textContent = 'Survey';
        $('svyTakeBody').innerHTML = '<div class="svy-empty"><span>Loading survey...</span></div>';
        $('svyTakeSubmit').hidden = true;
        openModal('svyTakeModal');

        return get('take', { id: id }).then(function (res) {
            if (!res.success) {
                closeModal('svyTakeModal');
                toast(res.message, 'error');
                loadList();
                return;
            }
            state.take = { survey: res.data.survey, questions: res.data.questions };
            $('svyTakeTitle').textContent = res.data.survey.survey_title;
            $('svyTakeBody').innerHTML = introHtml(res.data.survey) + questionsHtml(res.data.questions, false);
            $('svyTakeSubmit').hidden = false;
        });
    }

    /* Reads the form and returns {answers, errors}. The server re-checks everything. */
    function collectAnswers() {
        var box = $('svyTakeBody');
        var limits = state.meta.limits;
        var answers = {};
        var errors = {};

        state.take.questions.forEach(function (q) {
            var name = 'q_' + q.question_id;
            var els = box.querySelectorAll('[name="' + name + '"]');
            var value = null;

            if (q.question_type === 'short_text' || q.question_type === 'long_text') {
                value = els.length ? els[0].value.trim() : '';
                var max = q.question_type === 'short_text' ? limits.max_short_answer : limits.max_long_answer;
                if (value.length > max) {
                    errors[name] = 'Answer must be ' + max + ' characters or fewer.';
                }
            } else if (q.question_type === 'checkbox') {
                value = [];
                els.forEach(function (el) {
                    if (el.checked) {
                        value.push(el.value);
                    }
                });
            } else {
                els.forEach(function (el) {
                    if (el.checked) {
                        value = el.value;
                    }
                });
            }

            var blank = value === null || value === '' || (Array.isArray(value) && !value.length);
            if (blank) {
                if (q.is_required) {
                    errors[name] = 'This question is required.';
                }
            } else if (!errors[name]) {
                answers[q.question_id] = value;
            }
        });

        return { answers: answers, errors: errors };
    }

    function submitTake(button) {
        var box = $('svyTakeBody');
        clearErrors(box);
        var result = collectAnswers();

        if (Object.keys(result.errors).length) {
            showErrors(box, result.errors);
            var first = box.querySelector('.is-invalid, .svy-error:not(:empty)');
            if (first) {
                first.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
            toast('Please check your answers.', 'error');
            return;
        }

        var s = state.take.survey;
        confirmDialog({
            title: 'Submit your response?',
            description: 'You will not be able to change your answers after submitting.' +
                (s.is_anonymous ? ' Your response is anonymous.' : ''),
            confirm: 'Submit'
        }).then(function (ok) {
            if (!ok) {
                return;
            }
            var fd = new FormData();
            fd.set('survey_id', s.survey_id);
            fd.set('answers', JSON.stringify(result.answers));
            setBusy(button, true, 'Submitting...');
            post('submit', fd).then(function (res) {
                setBusy(button, false);
                if (!res.success) {
                    showErrors(box, res.errors);
                    toast(res.message, 'error');
                    if (res.errors && Object.keys(res.errors).length === 0) {
                        loadList();
                    }
                    return;
                }
                showSuccess(res.data);
                loadList();
            });
        });
    }

    function showSuccess(data) {
        $('svyTakeSubmit').hidden = true;
        $('svyTakeBody').innerHTML = '<div class="svy-success"><i class="fa-solid fa-circle-check"></i>' +
            '<h3>Thank you for your response</h3>' +
            '<p class="svy-text">Your response to "' + esc(data.survey_title) + '" has been submitted.</p>' +
            (data.is_anonymous
                ? '<p class="svy-muted">Your response is anonymous and cannot be traced back to you.</p>'
                : '<p class="svy-muted">Submitted ' + fmtDateTime(data.submitted_at) + ' with ' + esc(data.answer_count) + ' answer' + (data.answer_count === 1 ? '' : 's') + '.</p>') +
            '</div>';
    }

    /* ---------- Results ---------- */

    function barsHtml(distribution) {
        return '<div class="svy-bars">' + distribution.map(function (d) {
            return '<div class="svy-bar-row"><span class="svy-bar-row__label">' + esc(d.label) + '</span>' +
                '<span class="svy-bar-row__track"><span class="svy-bar-row__fill" style="width:' + Math.min(100, Number(d.percent) || 0) + '%"></span></span>' +
                '<span class="svy-bar-row__value">' + esc(d.count) + ' (' + esc(d.percent) + '%)</span></div>';
        }).join('') + '</div>';
    }

    function resultBlockHtml(q, index, minGroup) {
        var head = '<div class="svy-result__head"><h4 class="svy-result__text">' + (index + 1) + '. ' + esc(q.question_text) + '</h4>' +
            '<span class="svy-muted">' + esc(state.typeLabels[q.question_type] || q.question_type) +
            (q.answered !== null && q.answered !== undefined ? ', ' + esc(q.answered) + ' answered' : '') + '</span></div>';
        var body;

        if (q.suppressed) {
            body = '<p class="svy-notice svy-notice--warning">Hidden to protect anonymity. Results appear once at least ' + esc(minGroup) + ' people have answered.</p>';
        } else if (q.is_text) {
            body = q.answered
                ? '<div data-text-for="' + q.question_id + '"><button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="show-text" data-q="' + q.question_id + '">Show text answers</button></div>'
                : '<p class="svy-muted">No answers yet.</p>';
        } else if (!q.answered) {
            body = '<p class="svy-muted">No answers yet.</p>';
        } else {
            body = (q.question_type === 'rating' ? '<div class="svy-avg">' + esc(q.average) + ' <span class="svy-muted">average out of ' + esc(q.max) + '</span></div>' : '') +
                barsHtml(q.distribution);
        }
        return '<div class="svy-result">' + head + body + '</div>';
    }

    function renderResults(data) {
        var r = data.results;
        var s = data.survey;

        var rate = r.participation_rate === null ? 'N/A' : r.participation_rate + '%';
        var rateHint = r.participation_rate === null
            ? 'Not available when repeat responses are allowed'
            : 'of ' + r.eligible_users + ' eligible users';

        $('svyResultsTitle').textContent = s.survey_title;
        $('svyResultsBody').innerHTML =
            '<div class="svy-pills">' + statusPills(s) + anonPill(s) + '</div>' +
            '<div class="svy-result-cards">' +
            '<div class="svy-stat"><span class="svy-stat__label">Total Responses</span><span class="svy-stat__value">' + esc(r.total_responses) + '</span></div>' +
            '<div class="svy-stat"><span class="svy-stat__label">Completed</span><span class="svy-stat__value">' + esc(r.completed) + '</span></div>' +
            '<div class="svy-stat"><span class="svy-stat__label">Participation Rate</span><span class="svy-stat__value">' + esc(rate) + '</span><span class="svy-hint">' + esc(rateHint) + '</span></div>' +
            '</div>' +
            (r.is_anonymous ? '<p class="svy-notice">This survey is anonymous. Respondent identities are not stored, and small groups are hidden so answers cannot be traced to a person.</p>' : '') +
            (r.suppressed ? '<p class="svy-notice svy-notice--warning">Only ' + esc(r.total_responses) + ' response' + (r.total_responses === 1 ? '' : 's') + ' so far. Results appear once at least ' + esc(r.min_group) + ' people have answered.</p>' : '') +
            (!r.total_responses ? '<p class="svy-muted">No responses yet.</p>' : '') +
            (r.suppressed ? '' : r.questions.map(function (q, i) {
                return resultBlockHtml(q, i, r.min_group);
            }).join(''));

        var link = $('svyExport');
        link.href = ENDPOINT + '?action=export&id=' + encodeURIComponent(s.survey_id);
        link.hidden = false;
    }

    function openResults(id) {
        $('svyResultsTitle').textContent = 'Survey Results';
        $('svyResultsBody').innerHTML = '<div class="svy-empty"><span>Loading results...</span></div>';
        $('svyExport').hidden = true;
        state.resultsId = id;
        openModal('svyResultsModal');

        return get('results', { id: id }).then(function (res) {
            if (!res.success) {
                closeModal('svyResultsModal');
                toast(res.message, 'error');
                return;
            }
            renderResults(res.data);
        });
    }

    function loadText(qid, page, container) {
        var list = container.querySelector('.svy-textlist');
        var more = container.querySelector('[data-act="text-more"]');
        if (!list) {
            container.innerHTML = '<ul class="svy-textlist"></ul>';
            list = container.querySelector('.svy-textlist');
        }
        if (more) {
            more.remove();
        }

        get('text_responses', { id: state.resultsId, question_id: qid, page: page }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            list.insertAdjacentHTML('beforeend', res.data.responses.map(function (t) {
                return '<li>' + esc(t) + '</li>';
            }).join(''));
            if (res.data.page < res.data.total_pages) {
                container.insertAdjacentHTML('beforeend', '<button type="button" class="svy-btn svy-btn--outline svy-btn--sm" data-act="text-more" data-q="' +
                    qid + '" data-page="' + (res.data.page + 1) + '">Load more</button>');
            }
        });
    }

    /* ---------- Events ---------- */

    root.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close]');
        if (closer) {
            closeModal(closer.closest('.svy-modal').id);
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
            openBuilder(act.dataset.id, false);
        } else if (kind === 'take') {
            openTake(act.dataset.id);
        } else if (kind === 'results') {
            openResults(act.dataset.id);
        } else if (kind === 'edit-details') {
            openForm(state.detail.survey);
        } else if (kind === 'preview') {
            openPreview();
        } else if (kind === 'lifecycle') {
            doLifecycle(act.dataset.step, act);
        } else if (kind === 'add-question') {
            openQuestionForm(null);
        } else if (kind === 'edit-question') {
            var q = state.detail.questions.filter(function (item) {
                return String(item.question_id) === act.dataset.id;
            })[0];
            if (q) {
                openQuestionForm(q);
            }
        } else if (kind === 'remove-question') {
            removeQuestion(act.dataset.id);
        } else if (kind === 'move-up') {
            moveQuestion(act.dataset.id, -1);
        } else if (kind === 'move-down') {
            moveQuestion(act.dataset.id, 1);
        } else if (kind === 'load-logs') {
            loadLogs(act);
        } else if (kind === 'submit-take') {
            submitTake(act);
        } else if (kind === 'show-text') {
            loadText(act.dataset.q, 1, act.closest('[data-text-for]'));
        } else if (kind === 'text-more') {
            loadText(act.dataset.q, Number(act.dataset.page), act.closest('[data-text-for]'));
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        var open = root.querySelectorAll('.svy-modal.is-open');
        if (!open.length) {
            return;
        }
        /* The topmost dialog is the one with the highest stacking class, then the last one in the page. */
        var top = null;
        ['svy-modal--top', 'svy-modal--raised'].forEach(function (cls) {
            if (!top) {
                var group = root.querySelectorAll('.svy-modal.is-open.' + cls);
                top = group.length ? group[group.length - 1] : null;
            }
        });
        top = top || open[open.length - 1];
        if (top.id === 'svyConfirmModal') {
            $('svyConfirmNo').click();
        } else {
            closeModal(top.id);
        }
    }, { signal: abort.signal });

    $('svyNewBtn').addEventListener('click', function () {
        openForm(null);
    });
    $('svyForm').addEventListener('submit', submitForm);
    $('svyQForm').addEventListener('submit', submitQuestionForm);
    $('svyQType').addEventListener('change', toggleQuestionType);

    $('svyPrev').addEventListener('click', function () {
        state.page = Math.max(1, state.page - 1);
        loadList();
    });

    $('svyNext').addEventListener('click', function () {
        state.page += 1;
        loadList();
    });

    var searchTimer = null;
    $('svySearch').addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            reload(true);
        }, 300);
    });

    ['svyFilterCategory', 'svyFilterStatus', 'svyDateFrom', 'svyDateTo', 'svySort'].forEach(function (id) {
        $(id).addEventListener('change', function () {
            reload(true);
        });
    });

    /* ---------- Start ---------- */

    $('svyTableBody').innerHTML = '<tr><td><div class="svy-empty"><span>Loading surveys...</span></div></td></tr>';
    loadMeta().then(function (ok) {
        if (!ok) {
            return;
        }
        applyView();
        return loadList();
    });
})();