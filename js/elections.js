(function () {
    'use strict';

    var root = document.getElementById('elcModule');
    if (!root || root.dataset.ready === '1') {
        return;
    }
    root.dataset.ready = '1';

    /* Document-level listeners are removed when the module is loaded again by the portal navigation. */
    if (window.__elcAbort) {
        window.__elcAbort.abort();
    }
    var abort = new AbortController();
    window.__elcAbort = abort;

    var ENDPOINT = root.dataset.endpoint;
    var CSRF = root.dataset.csrf;

    var STATS = {
        manage: [
            ['Total Elections', 'total'], ['Upcoming Elections', 'upcoming'], ['Ongoing Elections', 'ongoing'],
            ['Completed Elections', 'completed'], ['Total Eligible Voters', 'eligible_voters'], ['Voter Participation', 'participation']
        ],
        member: [
            ['Total Elections', 'total'], ['Upcoming Elections', 'upcoming'], ['Ongoing Elections', 'ongoing'], ['Completed Elections', 'completed']
        ]
    };

    var COLUMNS = {
        manage: ['Election', 'Type', 'Term', 'Voting Schedule', 'Status', 'Positions', 'Candidates', 'Eligible Voters', 'Participation', 'Actions'],
        member: ['Election', 'Type', 'Term', 'Voting Schedule', 'Status', 'Positions', 'Candidates', 'My Role', 'Actions']
    };

    /* Lifecycle buttons. The server decides whether each step is allowed. */
    var LIFECYCLE = {
        publish: {
            label: 'Publish Election', icon: 'fa-rocket', primary: true,
            title: 'Publish election',
            description: 'The election becomes upcoming. Positions, candidates and the voter list lock, and eligible voters and candidates can see it.',
            confirm: 'Publish'
        },
        open: {
            label: 'Open Voting', icon: 'fa-play', primary: true,
            title: 'Open voting',
            description: 'Eligible voters can submit ballots immediately. Candidate details stay locked.',
            confirm: 'Open Voting'
        },
        close: {
            label: 'Close Voting', icon: 'fa-lock',
            title: 'Close voting',
            description: 'No further ballots will be accepted. Submitted ballots stay unchanged.',
            confirm: 'Close Voting', danger: true
        },
        complete: {
            label: 'Finalize Election', icon: 'fa-flag-checkered', primary: true,
            title: 'Finalize election',
            description: 'The results are finalized. The system first checks that every ballot matches a recorded voter. Results are published separately.',
            confirm: 'Finalize'
        },
        publish_results: {
            label: 'Publish Results', icon: 'fa-bullhorn', primary: true,
            title: 'Publish results',
            description: 'Eligible voters and candidates will be able to see the final results.',
            confirm: 'Publish Results'
        },
        cancel: {
            label: 'Cancel Election', icon: 'fa-ban', danger: true,
            title: 'Cancel election',
            description: 'Voting is disabled. Any submitted ballots are kept for audit. This cannot be undone.',
            confirm: 'Cancel Election',
            input: { label: 'Reason for cancelling', required: true }
        }
    };

    var state = {
        page: 1,
        perPage: 10,
        meta: null,
        statusLabels: {},
        requestId: 0,
        detail: null,
        tab: 'positions',
        voters: { page: 1, search: '', eligibility: '', sources: [] },
        ballot: null,
        resultsId: 0,
        profileId: 0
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

    function isManager() {
        return !!(state.meta && state.meta.permissions.can_manage);
    }

    function statusPill(value) {
        return '<span class="elc-pill elc-pill--' + esc(value) + '">' + esc(state.statusLabels[value] || value) + '</span>';
    }

    function plainPill(value) {
        return '<span class="elc-pill elc-pill--' + esc(value) + '">' + esc(value.charAt(0).toUpperCase() + value.slice(1)) + '</span>';
    }

    function schedule(e) {
        return fmtDateTime(e.start_datetime) + ' to ' + fmtDateTime(e.end_datetime);
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'elc-toast elc-toast--' + (type || 'success');
        el.textContent = message;
        $('elcToasts').appendChild(el);
        setTimeout(function () {
            el.remove();
        }, 4500);
    }

    function lockCheck() {
        document.body.classList.toggle('elc-lock', !!root.querySelector('.elc-modal.is-open'));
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
        if (id === 'elcDetailModal') {
            state.detail = null;
        } else if (id === 'elcBallotModal') {
            /* Never keep a voter's selections around after the ballot window closes. */
            state.ballot = null;
        } else if (id === 'elcResultsModal') {
            state.resultsId = 0;
        } else if (id === 'elcProfileModal') {
            state.profileId = 0;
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

    function optionList(items, valueKey, labelKey) {
        return items.map(function (item) {
            var value = valueKey ? item[valueKey] : item;
            var label = labelKey ? item[labelKey] : item;
            return '<option value="' + esc(value) + '">' + esc(label) + '</option>';
        }).join('');
    }

    function emptyBlock(title, hint, isError) {
        return '<div class="elc-empty' + (isError ? ' elc-empty--error' : '') + '"><strong>' + esc(title) + '</strong><span>' + esc(hint) + '</span></div>';
    }

    function initial(name) {
        return esc(String(name || '?').trim().charAt(0).toUpperCase());
    }

    function avatarHtml(c, large) {
        var inner = c.has_photo
            ? '<img src="' + ENDPOINT + '?action=photo&id=' + encodeURIComponent(c.candidate_id) + '" alt="">'
            : initial(c.name);
        return '<span class="elc-avatar' + (large ? ' elc-avatar--lg' : '') + '" aria-hidden="true">' + inner + '</span>';
    }

    function infoItem(label, valueHtml) {
        return '<div class="elc-info__item"><span class="elc-info__label">' + label +
            '</span><span class="elc-info__value">' + valueHtml + '</span></div>';
    }

    /* ---------- Confirmation prompt (with an optional reason field) ---------- */

    function dialog(opts) {
        return new Promise(function (resolve) {
            var yes = $('elcConfirmYes');
            var input = $('elcConfirmInput');
            $('elcConfirmTitle').textContent = opts.title;
            $('elcConfirmDesc').textContent = opts.description || '';
            yes.textContent = opts.confirm || 'Confirm';
            yes.classList.toggle('is-danger', !!opts.danger);
            $('elcConfirmField').hidden = !opts.input;
            $('elcConfirmError').textContent = '';
            input.classList.remove('is-invalid');
            input.value = '';
            if (opts.input) {
                $('elcConfirmLabel').textContent = opts.input.label;
            }
            openModal('elcConfirmModal');
            (opts.input ? input : yes).focus();

            function done(value) {
                yes.onclick = null;
                $('elcConfirmNo').onclick = null;
                closeModal('elcConfirmModal');
                resolve(value);
            }

            yes.onclick = function () {
                if (!opts.input) {
                    done(true);
                    return;
                }
                var text = input.value.trim();
                if (opts.input.required && text.length < 5) {
                    input.classList.add('is-invalid');
                    $('elcConfirmError').textContent = 'Please write at least 5 characters.';
                    return;
                }
                done(text);
            };
            $('elcConfirmNo').onclick = function () {
                done(null);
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

            $('elcFilterStatus').insertAdjacentHTML('beforeend', optionList(d.statuses, 'value', 'label'));
            $('elcFilterType').insertAdjacentHTML('beforeend', optionList(d.election_types));
            $('elcFilterTerm').insertAdjacentHTML('beforeend', optionList(d.terms, 'term_id', 'term_name'));
            $('elcFType').insertAdjacentHTML('beforeend', optionList(d.election_types));
            $('elcFTerm').insertAdjacentHTML('beforeend', optionList(d.terms, 'term_id', 'term_name'));
            $('elcCPhotoHint').textContent = 'Optional. JPG or PNG, up to ' + d.limits.photo_label + '.';
            $('elcNewBtn').hidden = !d.permissions.can_manage;
            return true;
        });
    }

    /* ---------- Listing ---------- */

    function filters() {
        return {
            search: $('elcSearch').value.trim(),
            status: $('elcFilterStatus').value,
            election_type: $('elcFilterType').value,
            term: $('elcFilterTerm').value,
            sort: $('elcSort').value,
            page: state.page,
            per_page: state.perPage
        };
    }

    function applyColumns() {
        var cols = COLUMNS[isManager() ? 'manage' : 'member'];
        $('elcTableHead').innerHTML = cols.map(function (c) {
            return '<th' + (c === 'Actions' ? ' class="elc-col-actions"' : '') + '>' + c + '</th>';
        }).join('');
    }

    function colCount() {
        return COLUMNS[isManager() ? 'manage' : 'member'].length;
    }

    function loadList() {
        var id = ++state.requestId;
        $('elcTableBody').innerHTML = '<tr><td colspan="' + colCount() + '"><div class="elc-empty"><span>Loading elections...</span></div></td></tr>';

        return get('list', filters()).then(function (res) {
            if (id !== state.requestId) {
                return;
            }
            if (!res.success) {
                $('elcTableBody').innerHTML = '<tr><td colspan="' + colCount() + '">' + emptyBlock('Elections could not be loaded', res.message, true) + '</td></tr>';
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
        var defs = STATS[isManager() ? 'manage' : 'member'];
        $('elcStats').innerHTML = defs.map(function (c) {
            return '<div class="elc-stat"><span class="elc-stat__label">' + c[0] + '</span><span class="elc-stat__value">' +
                esc(stats[c[1]] || 0) + '</span></div>';
        }).join('');
    }

    function myRole(e) {
        var parts = [];
        if (e.is_voter) {
            parts.push(e.has_voted ? 'Voted' : 'Eligible voter');
        }
        if (e.my_candidacy) {
            parts.push('Candidate (' + e.my_candidacy + ')');
        }
        return parts.length ? esc(parts.join(', ')) : '-';
    }

    function electionRow(e) {
        var manage = isManager();
        var caps = e.capabilities;

        var actions = '<div class="elc-actions"><button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="open" data-id="' +
            e.election_id + '"><i class="fa-solid ' + (manage ? 'fa-pen-to-square' : 'fa-eye') + '"></i><span>' + (manage ? 'Manage' : 'View') + '</span></button>';
        if (caps.vote) {
            actions += '<button type="button" class="elc-btn elc-btn--primary elc-btn--sm" data-act="vote" data-id="' + e.election_id +
                '"><i class="fa-solid fa-check-to-slot"></i><span>Vote</span></button>';
        }
        if (caps.view_results) {
            actions += '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="results" data-id="' + e.election_id +
                '"><i class="fa-solid fa-chart-column"></i><span>Results</span></button>';
        }
        actions += '</div>';

        var cells = [
            '<td data-label="Election"><div class="elc-cell-title"><button type="button" class="elc-link" data-act="open" data-id="' +
                e.election_id + '">' + esc(e.election_title) + '</button></div></td>',
            '<td data-label="Type"><span class="elc-muted">' + esc(e.election_type) + '</span></td>',
            '<td data-label="Term"><span class="elc-muted">' + esc(e.term_name || '-') + '</span></td>',
            '<td data-label="Schedule"><span class="elc-muted">' + schedule(e) + '</span></td>',
            '<td data-label="Status"><div class="elc-pills">' + statusPill(e.status) +
                (e.voting_open ? '<span class="elc-pill elc-pill--ongoing">Voting open</span>' : '') + '</div></td>',
            '<td data-label="Positions"><span class="elc-muted">' + esc(e.position_count) + '</span></td>',
            '<td data-label="Candidates"><span class="elc-muted">' + esc(e.candidate_count) + '</span></td>'
        ];
        if (manage) {
            cells.push('<td data-label="Eligible"><span class="elc-muted">' + esc(e.eligible_count) + '</span></td>');
            cells.push('<td data-label="Participation"><span class="elc-muted">' + esc(e.voted_count) + ' of ' + esc(e.eligible_count) +
                ' (' + esc(e.participation_rate) + '%)</span></td>');
        } else {
            cells.push('<td data-label="My Role"><span class="elc-muted">' + myRole(e) + '</span></td>');
        }
        cells.push('<td class="elc-col-actions">' + actions + '</td>');
        return '<tr>' + cells.join('') + '</tr>';
    }

    function filtering() {
        return !!($('elcSearch').value.trim() || $('elcFilterStatus').value || $('elcFilterType').value || $('elcFilterTerm').value);
    }

    function renderList(data) {
        state.page = data.page;
        renderStats(data.stats);

        var hint = filtering() ? 'Try a different search or clear the filters.'
            : (isManager() ? 'Use Create Election to set up the first one.' : 'Elections you can vote or run in will appear here.');

        $('elcTableBody').innerHTML = data.elections.length
            ? data.elections.map(electionRow).join('')
            : '<tr><td colspan="' + colCount() + '">' + emptyBlock('No elections found', hint) + '</td></tr>';

        $('elcPageInfo').textContent = data.total
            ? 'Showing ' + data.from + '-' + data.to + ' of ' + data.total + ' election' + (data.total === 1 ? '' : 's')
            : 'No elections';
        $('elcPageLabel').textContent = 'Page ' + data.page + ' of ' + data.total_pages;
        $('elcPrev').disabled = data.page <= 1;
        $('elcNext').disabled = data.page >= data.total_pages;
    }

    /* ---------- Create / edit election ---------- */

    function openForm(election) {
        var form = $('elcForm');
        form.reset();
        clearErrors(form);
        var editing = !!election;

        $('elcFormTitle').textContent = editing ? 'Edit Election' : 'Create Election';
        $('elcFId').value = editing ? election.election_id : '';
        if (editing) {
            $('elcFTitle').value = election.election_title;
            $('elcFDescription').value = election.election_description || '';
            $('elcFType').value = election.election_type;
            $('elcFTerm').value = election.academic_term_id === null ? '' : String(election.academic_term_id);
            $('elcFStart').value = toInputValue(election.start_datetime);
            $('elcFEnd').value = toInputValue(election.end_datetime);
        }
        openModal('elcFormModal');
        $('elcFTitle').focus();
    }

    function submitForm(event) {
        event.preventDefault();
        var form = $('elcForm');
        clearErrors(form);

        var errors = {};
        if (form.election_title.value.trim().length < 3) {
            errors.election_title = 'Title must be at least 3 characters.';
        }
        if (!form.election_type.value) {
            errors.election_type = 'Please choose an election type.';
        }
        if (!form.start_datetime.value) {
            errors.start_datetime = 'Voting start is required.';
        }
        if (!form.end_datetime.value) {
            errors.end_datetime = 'Voting end is required.';
        }
        if (form.start_datetime.value && form.end_datetime.value && form.end_datetime.value <= form.start_datetime.value) {
            errors.end_datetime = 'Voting end must be after the voting start.';
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var editing = !!$('elcFId').value;
        var button = $('elcFSubmit');
        setBusy(button, true, 'Saving...');
        post(editing ? 'update' : 'create', new FormData(form)).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('elcFormModal');
            if (editing) {
                afterChange(res.message);
            } else {
                toast(res.message, 'success');
                loadList();
                openDetail(res.data.election_id, false);
            }
        });
    }

    /* ---------- Election details ---------- */

    function currentId() {
        return state.detail ? state.detail.election.election_id : 0;
    }

    function openDetail(id, keepScroll) {
        var body = $('elcDetailBody');
        var scroll = keepScroll ? body.scrollTop : 0;
        if (!keepScroll) {
            $('elcDetailTitle').textContent = 'Election';
            body.innerHTML = '<div class="elc-empty"><span>Loading election...</span></div>';
            state.tab = 'positions';
        }
        openModal('elcDetailModal');

        return get('get', { id: id }).then(function (res) {
            if (!res.success) {
                if (!keepScroll) {
                    closeModal('elcDetailModal');
                }
                toast(res.message, 'error');
                return;
            }
            state.detail = res.data;
            renderDetail();
            body.scrollTop = scroll;
        });
    }

    /* After a successful change: refresh the open details and the list behind them. */
    function afterChange(message) {
        toast(message, 'success');
        if (state.detail) {
            openDetail(currentId(), true);
        }
        loadList();
    }

    function runPost(action, fields, button, busyText) {
        var fd = new FormData();
        fd.set('election_id', currentId());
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
                    openDetail(currentId(), true);
                }
            }
            return res;
        });
    }

    function tabsFor(caps) {
        var tabs = [['positions', 'Positions'], ['candidates', 'Candidates']];
        if (caps.view_participation) {
            tabs.push(['voters', 'Voters']);
        }
        if (caps.view_logs) {
            tabs.push(['activity', 'Activity Log']);
        }
        return tabs;
    }

    function statusHint(e, caps) {
        if (isManager()) {
            var hints = {
                draft: 'Draft: add positions, add and approve candidates, and build the voter list. Then publish the election.',
                upcoming: 'Upcoming: the setup is locked. You can open voting once the scheduled start time has arrived.',
                ongoing: 'Ongoing: ballots are being collected. Nobody can see tallies until voting is closed.',
                closed: 'Closed: no more ballots are accepted. Review the results, then finalize the election.',
                completed: e.results_published_at ? 'Completed: results are published.' : 'Completed: results are final but not yet published.',
                cancelled: 'Cancelled: voting is disabled. Any submitted ballots are kept for audit.'
            };
            var text = hints[e.status] || '';
            if (e.my_candidacy && ['pending', 'approved'].indexOf(e.my_candidacy) !== -1) {
                text += ' You are a candidate here, so another administrator must publish, open, close and finalize this election.';
            }
            return text ? '<p class="elc-notice">' + esc(text) + '</p>' : '';
        }
        return '';
    }

    function actionButtons(e, caps) {
        var html = '';
        if (caps.edit) {
            html += '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="edit-election"><i class="fa-solid fa-pen-to-square"></i><span>Edit Details</span></button>';
        }
        if (caps.vote) {
            html += '<button type="button" class="elc-btn elc-btn--primary elc-btn--sm" data-act="vote" data-id="' + e.election_id + '"><i class="fa-solid fa-check-to-slot"></i><span>Cast Vote</span></button>';
        } else if (caps.view_ballot) {
            html += '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="vote" data-id="' + e.election_id + '"><i class="fa-solid fa-list-check"></i><span>View Ballot</span></button>';
        }
        if (caps.preview) {
            html += '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="vote" data-id="' + e.election_id + '"><i class="fa-solid fa-eye"></i><span>Preview Ballot</span></button>';
        }
        if (caps.view_results) {
            html += '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="results" data-id="' + e.election_id + '"><i class="fa-solid fa-chart-column"></i><span>View Results</span></button>';
        }
        ['publish', 'open', 'close', 'complete', 'publish_results', 'cancel'].forEach(function (step) {
            if (caps[step]) {
                var cfg = LIFECYCLE[step];
                html += '<button type="button" class="elc-btn elc-btn--sm ' + (cfg.primary ? 'elc-btn--primary' : (cfg.danger ? 'elc-btn--danger' : 'elc-btn--outline')) +
                    '" data-act="lifecycle" data-step="' + step + '"><i class="fa-solid ' + cfg.icon + '"></i><span>' + cfg.label + '</span></button>';
            }
        });
        return html;
    }

    function ownCandidacyHtml(d) {
        var c = d.my_candidacy;
        if (!c) {
            return '';
        }
        var html = '<div class="elc-panel"><h3 class="elc-panel__title">Your Candidacy</h3><div class="elc-pills">' + plainPill(c.status) +
            '<span class="elc-muted">Running for ' + esc(c.position_title) + '</span></div>';
        if (c.status === 'rejected' && c.rejection_reason) {
            html += '<p class="elc-text">Reason: ' + esc(c.rejection_reason) + '</p>';
        }
        html += '<div class="elc-actions"><button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="view-candidate" data-id="' + c.candidate_id + '">View Profile</button>' +
            (d.capabilities.edit_own_candidacy
                ? '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="edit-candidate" data-id="' + c.candidate_id + '"><i class="fa-solid fa-pen"></i><span>Edit Platform and Photo</span></button>'
                : '') +
            '</div>' +
            (!d.capabilities.edit_own_candidacy ? '<p class="elc-hint">Your details are locked once voting begins.</p>' : '') +
            '</div>';
        return html;
    }

    function renderDetail() {
        var d = state.detail;
        var e = d.election;
        var caps = d.capabilities;

        var info = infoItem('Type', esc(e.election_type)) +
            infoItem('Academic Term', esc(e.term_name || '-')) +
            infoItem('Voting Opens', fmtDateTime(e.start_datetime)) +
            infoItem('Voting Closes', fmtDateTime(e.end_datetime)) +
            infoItem('Positions', esc(e.position_count)) +
            infoItem('Approved Candidates', esc(e.candidate_count));
        if (isManager() && d.participation) {
            info += infoItem('Eligible Voters', esc(d.participation.eligible)) +
                infoItem('Voted', esc(d.participation.voted) + ' (' + esc(d.participation.turnout) + '%)') +
                infoItem('Pending Applications', esc(e.pending_count));
        }

        var actions = actionButtons(e, caps);

        $('elcDetailTitle').textContent = e.election_title;
        $('elcDetailBody').innerHTML =
            '<div class="elc-detail__head"><div class="elc-pills">' + statusPill(e.status) +
            (e.voting_open ? '<span class="elc-pill elc-pill--ongoing">Voting open</span>' : '') +
            (e.results_published_at ? '<span class="elc-pill elc-pill--completed">Results published</span>' : '') +
            (e.is_voter ? '<span class="elc-pill">' + (e.has_voted ? 'You have voted' : 'You are an eligible voter') + '</span>' : '') + '</div>' +
            '<h3 class="elc-detail__title">' + esc(e.election_title) + '</h3>' +
            (e.election_description ? '<p class="elc-text">' + esc(e.election_description) + '</p>' : '') + '</div>' +
            '<div class="elc-info">' + info + '</div>' +
            statusHint(e, caps) +
            (actions ? '<div class="elc-panel"><h3 class="elc-panel__title">Actions</h3><div class="elc-actions">' + actions + '</div></div>' : '') +
            ownCandidacyHtml(d) +
            '<div class="elc-subtabs" role="tablist">' + tabsFor(caps).map(function (t) {
                return '<button type="button" class="elc-subtab' + (t[0] === state.tab ? ' is-active' : '') + '" data-tab="' + t[0] + '" role="tab">' + t[1] + '</button>';
            }).join('') + '</div>' +
            '<div class="elc-section" id="elcSection"></div>';

        renderSection();
    }

    function renderSection() {
        var box = $('elcSection');
        if (!box || !state.detail) {
            return;
        }
        $('elcDetailBody').querySelectorAll('[data-tab]').forEach(function (b) {
            b.classList.toggle('is-active', b.dataset.tab === state.tab);
        });

        if (state.tab === 'positions') {
            box.innerHTML = positionsHtml();
        } else if (state.tab === 'candidates') {
            box.innerHTML = candidatesHtml();
        } else if (state.tab === 'voters') {
            box.innerHTML = '<div class="elc-empty"><span>Loading voters...</span></div>';
            loadVoters();
        } else if (state.tab === 'activity') {
            box.innerHTML = '<div class="elc-empty"><span>Loading activity...</span></div>';
            loadLogs();
        }
    }

    /* ---------- Positions ---------- */

    function positionsHtml() {
        var d = state.detail;
        var caps = d.capabilities;
        var positions = d.positions;

        var html = '<div class="elc-section__bar"><span class="elc-muted">' + positions.length + ' position' + (positions.length === 1 ? '' : 's') + '</span>' +
            (caps.edit_positions ? '<button type="button" class="elc-btn elc-btn--primary elc-btn--sm" data-act="add-position"><i class="fa-solid fa-plus"></i><span>Add Position</span></button>' : '') + '</div>';

        if (!positions.length) {
            return html + '<p class="elc-muted">No positions yet.' + (caps.edit_positions ? ' Add the positions voters will choose for, for example SSC President and SSC Vice President.' : '') + '</p>';
        }

        return html + '<ul class="elc-list">' + positions.map(function (p, i) {
            var buttons = '';
            if (caps.edit_positions) {
                buttons = '<div class="elc-item__actions">' +
                    '<button type="button" class="elc-icon-btn" data-act="move-up" data-id="' + p.position_id + '" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-up"></i></button>' +
                    '<button type="button" class="elc-icon-btn" data-act="move-down" data-id="' + p.position_id + '" aria-label="Move down"' + (i === positions.length - 1 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-down"></i></button>' +
                    '<button type="button" class="elc-icon-btn" data-act="edit-position" data-id="' + p.position_id + '" aria-label="Edit position"><i class="fa-solid fa-pen"></i></button>' +
                    '<button type="button" class="elc-icon-btn" data-act="remove-position" data-id="' + p.position_id + '" aria-label="Remove position"><i class="fa-solid fa-trash"></i></button></div>';
            }
            return '<li class="elc-item"><span class="elc-item__num">' + (i + 1) + '.</span><div class="elc-item__main">' +
                '<span class="elc-item__title">' + esc(p.position_title) + '</span>' +
                '<span class="elc-muted">' + p.max_winners + ' winner' + (p.max_winners === 1 ? '' : 's') + ', up to ' + p.max_votes_per_voter +
                ' vote' + (p.max_votes_per_voter === 1 ? '' : 's') + ' per voter, ' + (p.allow_abstain ? 'abstain allowed' : 'no abstaining') +
                ', ' + p.candidate_count + ' approved candidate' + (p.candidate_count === 1 ? '' : 's') + '</span>' +
                (p.position_description ? '<span class="elc-muted">' + esc(p.position_description) + '</span>' : '') +
                '</div>' + buttons + '</li>';
        }).join('') + '</ul>';
    }

    function openPositionForm(position) {
        var form = $('elcPositionForm');
        form.reset();
        clearErrors(form);
        var editing = !!position;

        $('elcPTitle').textContent = editing ? 'Edit Position' : 'Add Position';
        $('elcPId').value = editing ? position.position_id : '';
        $('elcPAbstain').checked = true;
        if (editing) {
            $('elcPName').value = position.position_title;
            $('elcPDescription').value = position.position_description || '';
            $('elcPWinners').value = position.max_winners;
            $('elcPVotes').value = position.max_votes_per_voter;
            $('elcPAbstain').checked = !!position.allow_abstain;
        }
        openModal('elcPositionModal');
        $('elcPName').focus();
    }

    function submitPosition(event) {
        event.preventDefault();
        var form = $('elcPositionForm');
        clearErrors(form);

        var errors = {};
        var winners = Number(form.max_winners.value);
        var votes = Number(form.max_votes_per_voter.value);
        if (form.position_title.value.trim().length < 2) {
            errors.position_title = 'Position name must be at least 2 characters.';
        }
        if (!winners || winners < 1) {
            errors.max_winners = 'Winners must be at least 1.';
        }
        if (!votes || votes < 1) {
            errors.max_votes_per_voter = 'Votes per voter must be at least 1.';
        } else if (votes > winners) {
            errors.max_votes_per_voter = 'A voter cannot choose more candidates than the number of winners.';
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var editing = !!$('elcPId').value;
        var fd = new FormData(form);
        if (!editing) {
            fd.set('election_id', currentId());
        }
        var button = $('elcPSubmit');
        setBusy(button, true, 'Saving...');
        post(editing ? 'position_update' : 'position_add', fd).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('elcPositionModal');
            afterChange(res.message);
        });
    }

    function movePosition(id, delta) {
        var ids = state.detail.positions.map(function (p) {
            return p.position_id;
        });
        var from = ids.indexOf(Number(id));
        var to = from + delta;
        if (from < 0 || to < 0 || to >= ids.length) {
            return;
        }
        ids.splice(to, 0, ids.splice(from, 1)[0]);
        runPost('positions_reorder', { order: JSON.stringify(ids) }, null, '');
    }

    function removePosition(id) {
        dialog({
            title: 'Remove position',
            description: 'This position will be removed from the election.',
            confirm: 'Remove',
            danger: true
        }).then(function (ok) {
            if (ok) {
                runPost('position_remove', { position_id: id }, null, '');
            }
        });
    }

    /* ---------- Candidates ---------- */

    function findCandidate(id) {
        var list = state.detail ? state.detail.candidates : [];
        return list.filter(function (c) {
            return String(c.candidate_id) === String(id);
        })[0] || null;
    }

    function candidatesHtml() {
        var d = state.detail;
        var caps = d.capabilities;
        var list = d.candidates;

        var html = '<div class="elc-section__bar"><span class="elc-muted">' + list.length + ' candidate' + (list.length === 1 ? '' : 's') + '</span>' +
            (caps.manage_candidates ? '<button type="button" class="elc-btn elc-btn--primary elc-btn--sm" data-act="add-candidate"><i class="fa-solid fa-plus"></i><span>Add Candidate</span></button>' : '') + '</div>';

        if (!list.length) {
            return html + '<p class="elc-muted">No candidates yet.' + (caps.manage_candidates ? ' Add Senators or Governors who are running.' : '') + '</p>';
        }

        return html + '<ul class="elc-list">' + list.map(function (c) {
            var withdraw = isManager() && ['draft', 'upcoming'].indexOf(d.election.status) !== -1 && c.status !== 'withdrawn'
                ? '<button type="button" class="elc-icon-btn" data-act="withdraw-candidate" data-id="' + c.candidate_id + '" aria-label="Withdraw candidate"><i class="fa-solid fa-user-minus"></i></button>' : '';
            return '<li class="elc-item">' + avatarHtml(c, false) + '<div class="elc-item__main"><span class="elc-item__title">' + esc(c.name) + '</span>' +
                '<span class="elc-muted">Running for ' + esc(c.position_title) + (c.officer_position ? ', ' + esc(c.officer_position) : '') + '</span>' +
                '<div class="elc-pills">' + plainPill(c.status) + (isManager() ? '<span class="elc-muted">Submitted ' + fmtDate(c.created_at) + '</span>' : '') + '</div></div>' +
                '<div class="elc-item__actions"><button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="view-candidate" data-id="' + c.candidate_id + '">View</button>' + withdraw + '</div></li>';
        }).join('') + '</ul>';
    }

    function openCandidateForm(candidate) {
        var form = $('elcCandidateForm');
        form.reset();
        clearErrors(form);
        var editing = !!candidate;

        $('elcCTitle').textContent = editing ? 'Edit Candidate Profile' : 'Add Candidate';
        $('elcCId').value = editing ? candidate.candidate_id : '';
        $('elcCUserWrap').hidden = editing;
        $('elcCPositionWrap').hidden = editing;

        if (editing) {
            $('elcCPlatform').value = candidate.platform_statement || '';
            $('elcCBio').value = candidate.biography || '';
        } else {
            $('elcCUser').innerHTML = '<option value="">Loading...</option>';
            $('elcCPosition').innerHTML = '<option value="">Select position</option>' +
                optionList(state.detail.positions, 'position_id', 'position_title');
            get('candidate_sources', { id: currentId() }).then(function (res) {
                if (!res.success) {
                    toast(res.message, 'error');
                    return;
                }
                $('elcCUser').innerHTML = '<option value="">Select a Senator or Governor</option>' + res.data.sources.map(function (s) {
                    return '<option value="' + esc(s.user_id) + '">' + esc(s.name) + (s.position_name ? ' (' + esc(s.position_name) + ')' : '') + '</option>';
                }).join('');
            });
        }
        openModal('elcCandidateModal');
    }

    function photoProblem(file) {
        if (!file) {
            return '';
        }
        var ext = file.name.split('.').pop().toLowerCase();
        var limits = state.meta.limits;
        if (limits.photo_types.indexOf(ext) === -1) {
            return 'Use a JPG or PNG image.';
        }
        if (limits.photo_bytes && file.size > limits.photo_bytes) {
            return 'The photo is too large (' + limits.photo_label + ' maximum).';
        }
        return '';
    }

    function submitCandidate(event) {
        event.preventDefault();
        var form = $('elcCandidateForm');
        clearErrors(form);
        var editing = !!$('elcCId').value;

        var errors = {};
        if (!editing && !form.user_id.value) {
            errors.user_id = 'Choose a candidate.';
        }
        if (!editing && !form.position_id.value) {
            errors.position_id = 'Choose a position.';
        }
        if (form.platform_statement.value.trim().length < 10) {
            errors.platform_statement = 'Please write a platform statement of at least 10 characters.';
        }
        var problem = photoProblem($('elcCPhoto').files[0]);
        if (problem) {
            errors.photo = problem;
        }
        if (Object.keys(errors).length) {
            showErrors(form, errors);
            return;
        }

        var fd = new FormData(form);
        if (!editing) {
            fd.set('election_id', currentId());
        }
        var button = $('elcCSubmit');
        setBusy(button, true, 'Saving...');
        post(editing ? 'candidate_update' : 'candidate_add', fd).then(function (res) {
            setBusy(button, false);
            if (!res.success) {
                showErrors(form, res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('elcCandidateModal');
            closeModal('elcProfileModal');
            afterChange(res.message);
        });
    }

    function openProfile(id) {
        var c = findCandidate(id);
        if (!c) {
            return;
        }
        state.profileId = c.candidate_id;
        var d = state.detail;
        var caps = d.capabilities;

        $('elcProfileTitle').textContent = c.name;
        $('elcProfileBody').innerHTML =
            '<div class="elc-profile">' + avatarHtml(c, true) + '<div><div class="elc-pills">' + plainPill(c.status) + '</div>' +
            '<h3 class="elc-detail__title">' + esc(c.name) + '</h3>' +
            '<span class="elc-muted">Running for ' + esc(c.position_title) + (c.officer_position ? ', currently ' + esc(c.officer_position) : '') + '</span></div></div>' +
            (c.status === 'rejected' && c.rejection_reason ? '<p class="elc-notice elc-notice--warning">Rejected: ' + esc(c.rejection_reason) + '</p>' : '') +
            '<h4 class="elc-panel__title">Credentials</h4><p class="elc-text">' + esc(c.biography || 'No credentials provided.') + '</p>' +
            '<h4 class="elc-panel__title">Platform</h4><p class="elc-text">' + esc(c.platform_statement || 'No platform provided.') + '</p>' +
            (isManager() && c.reviewer_name && c.reviewed_at ? '<p class="elc-hint">Reviewed by ' + esc(c.reviewer_name) + ' on ' + fmtDate(c.reviewed_at) + '.</p>' : '');

        var footer = '';
        if (caps.manage_candidates && c.status !== 'withdrawn') {
            footer += '<button type="button" class="elc-btn elc-btn--outline" data-act="review-candidate" data-decision="reject" data-id="' + c.candidate_id + '"><i class="fa-solid fa-xmark"></i><span>Reject</span></button>' +
                '<button type="button" class="elc-btn elc-btn--primary" data-act="review-candidate" data-decision="approve" data-id="' + c.candidate_id + '"><i class="fa-solid fa-check"></i><span>Approve</span></button>';
        }
        var own = d.my_candidacy && d.my_candidacy.candidate_id === c.candidate_id;
        if ((caps.manage_candidates || (own && caps.edit_own_candidacy)) && ['pending', 'approved'].indexOf(c.status) !== -1) {
            footer = '<button type="button" class="elc-btn elc-btn--outline" data-act="edit-candidate" data-id="' + c.candidate_id + '"><i class="fa-solid fa-pen"></i><span>Edit</span></button>' + footer;
        }
        $('elcProfileFooter').innerHTML = '<button type="button" class="elc-btn elc-btn--outline" data-close>Close</button>' + footer;
        openModal('elcProfileModal');
    }

    function reviewCandidate(id, decision, button) {
        if (decision === 'approve') {
            var fd = new FormData();
            fd.set('candidate_id', id);
            fd.set('decision', 'approve');
            setBusy(button, true, 'Saving...');
            post('candidate_review', fd).then(function (res) {
                setBusy(button, false);
                if (res.success) {
                    closeModal('elcProfileModal');
                    afterChange(res.message);
                } else {
                    toast(res.message, 'error');
                }
            });
            return;
        }
        dialog({
            title: 'Reject candidate',
            description: 'Tell the candidate why the application is being rejected.',
            confirm: 'Reject',
            danger: true,
            input: { label: 'Reason', required: true }
        }).then(function (reason) {
            if (reason === null) {
                return;
            }
            var fd = new FormData();
            fd.set('candidate_id', id);
            fd.set('decision', 'reject');
            fd.set('reason', reason);
            post('candidate_review', fd).then(function (res) {
                if (res.success) {
                    closeModal('elcProfileModal');
                    afterChange(res.message);
                } else {
                    toast(res.message, 'error');
                }
            });
        });
    }

    function withdrawCandidate(id) {
        dialog({
            title: 'Withdraw candidate',
            description: 'The candidate is removed from the ballot. This cannot be undone.',
            confirm: 'Withdraw',
            danger: true
        }).then(function (ok) {
            if (ok) {
                var fd = new FormData();
                fd.set('candidate_id', id);
                post('candidate_withdraw', fd).then(function (res) {
                    if (res.success) {
                        afterChange(res.message);
                    } else {
                        toast(res.message, 'error');
                    }
                });
            }
        });
    }

    /* ---------- Voter eligibility (managers) ---------- */

    function loadVoters() {
        var f = state.voters;
        var caps = state.detail.capabilities;

        var requests = [get('voters', { id: currentId(), page: f.page, search: f.search, eligibility: f.eligibility, per_page: 20 })];
        if (caps.edit_voters) {
            requests.push(get('voter_sources', { id: currentId() }));
        }

        Promise.all(requests).then(function (results) {
            var box = $('elcSection');
            if (!box || state.tab !== 'voters') {
                return;
            }
            var res = results[0];
            if (!res.success) {
                box.innerHTML = emptyBlock('Voters could not be loaded', res.message, true);
                return;
            }
            var d = res.data;
            var sources = results[1] && results[1].success ? results[1].data.sources : [];
            state.voters.sources = sources;

            var html = '<div class="elc-section__bar"><span class="elc-muted">' + esc(d.participation.voted) + ' of ' + esc(d.participation.eligible) +
                ' eligible voters have voted (' + esc(d.participation.turnout) + '%). Only participation is shown, never any choices.</span>';
            if (caps.edit_voters) {
                html += '<button type="button" class="elc-btn elc-btn--primary elc-btn--sm" data-act="import-voters"><i class="fa-solid fa-user-plus"></i><span>Add All Section Mayors</span></button>';
            }
            html += '</div>';

            if (caps.edit_voters) {
                html += '<div class="elc-actions"><select id="elcVSource" class="elc-select" aria-label="Add a voter"><option value="">Add one voter...</option>' +
                    sources.map(function (s) {
                        return '<option value="' + esc(s.user_id) + '">' + esc(s.name) + '</option>';
                    }).join('') + '</select><button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="add-voter">Add</button></div>';
            }

            html += '<div class="elc-actions"><input type="search" id="elcVSearch" class="elc-input" style="max-width:260px" placeholder="Search by name" aria-label="Search voters" value="' + esc(f.search) + '">' +
                '<select id="elcVFilter" class="elc-select" aria-label="Filter by eligibility"><option value="">All</option><option value="eligible">Eligible</option><option value="ineligible">Ineligible</option><option value="revoked">Revoked</option></select></div>';

            if (!d.voters.length) {
                html += '<p class="elc-muted">No voters found.' + (caps.edit_voters ? ' Use Add All Section Mayors to build the list.' : '') + '</p>';
            } else {
                html += '<div class="elc-card elc-table-card"><div class="elc-table-wrap"><table class="elc-table"><thead><tr><th>Name</th><th>Position</th><th>Eligibility</th><th>Voted</th><th class="elc-col-actions">Actions</th></tr></thead><tbody>' +
                    d.voters.map(function (v) {
                        var elig = caps.edit_voters
                            ? '<select class="elc-select" data-voter-status data-id="' + v.voter_id + '" aria-label="Eligibility">' +
                                ['eligible', 'ineligible', 'revoked'].map(function (s) {
                                    return '<option value="' + s + '"' + (v.eligibility_status === s ? ' selected' : '') + '>' + s.charAt(0).toUpperCase() + s.slice(1) + '</option>';
                                }).join('') + '</select>'
                            : plainPill(v.eligibility_status);
                        var remove = caps.edit_voters && !v.has_voted
                            ? '<button type="button" class="elc-icon-btn" data-act="remove-voter" data-id="' + v.voter_id + '" aria-label="Remove voter"><i class="fa-solid fa-trash"></i></button>' : '';
                        return '<tr><td data-label="Name">' + esc(v.name) + '</td><td data-label="Position"><span class="elc-muted">' + esc(v.position_name || '-') + '</span></td>' +
                            '<td data-label="Eligibility">' + elig + '</td><td data-label="Voted">' + (v.has_voted ? '<span class="elc-pill elc-pill--done">Voted</span>' : '<span class="elc-pill">Not yet</span>') + '</td>' +
                            '<td class="elc-col-actions">' + remove + '</td></tr>';
                    }).join('') + '</tbody></table></div></div>';
            }

            if (d.total_pages > 1) {
                html += '<div class="elc-actions"><button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="voters-prev"' + (d.page <= 1 ? ' disabled' : '') + '>Previous</button>' +
                    '<span class="elc-muted">Page ' + d.page + ' of ' + d.total_pages + '</span>' +
                    '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" data-act="voters-next"' + (d.page >= d.total_pages ? ' disabled' : '') + '>Next</button></div>';
            }
            state.voters.page = d.page;
            box.innerHTML = html;
            $('elcVFilter').value = f.eligibility;
            if (state.voters.refocus) {
                var searchBox = $('elcVSearch');
                searchBox.focus();
                searchBox.setSelectionRange(searchBox.value.length, searchBox.value.length);
                state.voters.refocus = false;
            }
        });
    }

    function votersPost(action, fields, button) {
        var fd = new FormData();
        fd.set('election_id', currentId());
        Object.keys(fields || {}).forEach(function (k) {
            fd.set(k, fields[k]);
        });
        setBusy(button, true, 'Saving...');
        return post(action, fd).then(function (res) {
            setBusy(button, false);
            if (res.success) {
                toast(res.message, 'success');
                loadVoters();
                loadList();
                get('get', { id: currentId() }).then(function (r) {
                    if (r.success && state.detail) {
                        state.detail.participation = r.data.participation;
                        state.detail.election = r.data.election;
                    }
                });
            } else {
                toast(res.message, 'error');
            }
        });
    }

    /* ---------- Activity log ---------- */

    function loadLogs() {
        get('logs', { id: currentId() }).then(function (res) {
            var box = $('elcSection');
            if (!box || state.tab !== 'activity') {
                return;
            }
            if (!res.success) {
                box.innerHTML = emptyBlock('Activity could not be loaded', res.message, true);
                return;
            }
            var logs = res.data.logs;
            box.innerHTML = logs.length
                ? '<ul class="elc-timeline">' + logs.map(function (l) {
                    return '<li class="elc-timeline__item"><span>' + esc(l.action_description) +
                        (l.user_name ? ' <span class="elc-muted">by ' + esc(l.user_name) + '</span>' : '') +
                        '</span><span class="elc-timeline__time">' + fmtDateTime(l.created_at) + '</span></li>';
                }).join('') + '</ul>'
                : '<p class="elc-muted">No activity yet.</p>';
        });
    }

    /* ---------- Lifecycle ---------- */

    function doLifecycle(step, button) {
        var cfg = LIFECYCLE[step];
        if (!cfg) {
            return;
        }
        dialog({
            title: cfg.title,
            description: cfg.description,
            confirm: cfg.confirm,
            danger: cfg.danger,
            input: cfg.input
        }).then(function (answer) {
            if (answer === null) {
                return;
            }
            var fields = cfg.input ? { reason: answer } : {};
            runPost(step, fields, button, 'Saving...');
        });
    }

    /* ---------- Ballot ---------- */

    function setBallotFooter(html) {
        $('elcBallotFooter').innerHTML = html;
    }

    function readChoice(pid) {
        var ids = [];
        var abstain = false;
        $('elcBallotBody').querySelectorAll('[name="pos_' + pid + '"]').forEach(function (el) {
            if (el.checked) {
                if (el.dataset.abstain === '1') {
                    abstain = true;
                } else {
                    ids.push(Number(el.value));
                }
            }
        });
        return { ids: ids, abstain: abstain };
    }

    function ballotNotice(b) {
        if (b.preview) {
            return '<p class="elc-notice elc-notice--warning">Preview only. Nothing you select here is saved.</p>';
        }
        if (b.hasVoted) {
            return '<p class="elc-notice elc-notice--success">You have already voted in this election. Your ballot cannot be changed.</p>';
        }
        if (!b.canVote) {
            var upcoming = b.election.status === 'upcoming';
            return '<p class="elc-notice elc-notice--warning">' + (upcoming
                ? 'Voting has not started yet. You can read about the candidates now and vote once voting opens.'
                : 'Voting is not open right now.') + '</p>';
        }
        return '<p class="elc-notice">Choose for every position, or abstain where allowed. You will review your ballot before submitting. Your choices are stored separately from your name.</p>';
    }

    function candidateChoiceHtml(c, p, disabled) {
        var type = p.max_votes_per_voter === 1 ? 'radio' : 'checkbox';
        return '<div class="elc-cand"><label class="elc-cand__row"><input type="' + type + '" name="pos_' + p.position_id + '" value="' + c.candidate_id +
            '" data-pos="' + p.position_id + '"' + (disabled ? ' disabled' : '') + '>' + avatarHtml(c, false) +
            '<span class="elc-cand__text"><span class="elc-cand__name">' + esc(c.name) + '</span><span class="elc-muted">' + esc(c.officer_position || '') + '</span></span></label>' +
            '<button type="button" class="elc-btn elc-btn--outline elc-btn--sm" style="align-self:flex-start" data-act="toggle-cand" data-id="' + c.candidate_id + '"><i class="fa-solid fa-id-card"></i><span>Credentials and platform</span></button>' +
            '<div class="elc-cand__details" id="elcCandDetails' + c.candidate_id + '" hidden>' +
            '<div><h4>Credentials</h4><p class="elc-text">' + esc(c.biography || 'No credentials provided.') + '</p></div>' +
            '<div><h4>Platform</h4><p class="elc-text">' + esc(c.platform_statement || 'No platform provided.') + '</p></div></div></div>';
    }

    function renderBallotSelect(errors) {
        var b = state.ballot;
        var disabled = !b.canVote;

        $('elcBallotTitle').textContent = b.election.election_title;
        $('elcBallotBody').innerHTML = '<div class="elc-intro"><div class="elc-pills">' + statusPill(b.election.status) + '</div>' +
            '<span class="elc-muted">Voting: ' + schedule(b.election) + '</span></div>' + ballotNotice(b) +
            b.positions.map(function (p) {
                var rule = p.max_votes_per_voter === 1 ? 'Choose 1' : 'Choose up to ' + p.max_votes_per_voter;
                var type = p.max_votes_per_voter === 1 ? 'radio' : 'checkbox';
                return '<section class="elc-bpos"><div class="elc-bpos__head"><h3 class="elc-bpos__title">' + esc(p.position_title) + '</h3>' +
                    '<span class="elc-bpos__rule">' + rule + (p.allow_abstain ? ', or abstain' : '') + '</span></div>' +
                    (p.position_description ? '<p class="elc-muted">' + esc(p.position_description) + '</p>' : '') +
                    (p.candidates.length ? p.candidates.map(function (c) {
                        return candidateChoiceHtml(c, p, disabled);
                    }).join('') : '<p class="elc-notice elc-notice--warning">There are no approved candidates for this position.</p>') +
                    (p.allow_abstain ? '<label class="elc-abstain"><input type="' + type + '" name="pos_' + p.position_id + '" value="abstain" data-pos="' + p.position_id +
                        '" data-abstain="1"' + (disabled ? ' disabled' : '') + '><span>Abstain from this position</span></label>' : '') +
                    '<small class="elc-error" data-error-for="p_' + p.position_id + '"></small></section>';
            }).join('');

        /* Restore earlier choices (after going back from the review step). */
        b.positions.forEach(function (p) {
            var choice = b.choices[p.position_id];
            if (!choice) {
                return;
            }
            $('elcBallotBody').querySelectorAll('[name="pos_' + p.position_id + '"]').forEach(function (el) {
                el.checked = el.dataset.abstain === '1' ? choice.abstain : choice.ids.indexOf(Number(el.value)) !== -1;
            });
        });

        if (errors) {
            showErrors($('elcBallotBody'), errors);
        }
        setBallotFooter('<button type="button" class="elc-btn elc-btn--outline" data-close>' + (b.canVote ? 'Cancel' : 'Close') + '</button>' +
            (b.canVote ? '<button type="button" class="elc-btn elc-btn--primary" data-act="ballot-review"><i class="fa-solid fa-list-check"></i><span>Review Ballot</span></button>' : ''));
    }

    function openBallot(id) {
        $('elcBallotTitle').textContent = 'Ballot';
        $('elcBallotBody').innerHTML = '<div class="elc-empty"><span>Loading ballot...</span></div>';
        setBallotFooter('<button type="button" class="elc-btn elc-btn--outline" data-close>Close</button>');
        openModal('elcBallotModal');

        return get('ballot', { id: id }).then(function (res) {
            if (!res.success) {
                closeModal('elcBallotModal');
                toast(res.message, 'error');
                return;
            }
            state.ballot = {
                electionId: id,
                election: res.data.election,
                positions: res.data.positions,
                canVote: !!res.data.can_vote,
                hasVoted: !!res.data.has_voted,
                preview: !!res.data.preview,
                choices: {}
            };
            renderBallotSelect(null);
        });
    }

    /* Reads every position's choice and returns {choices, errors}. The server re-checks everything. */
    function collectBallot() {
        var b = state.ballot;
        var errors = {};
        b.positions.forEach(function (p) {
            var c = readChoice(p.position_id);
            b.choices[p.position_id] = c;
            if (!c.ids.length && !c.abstain) {
                errors['p_' + p.position_id] = p.allow_abstain ? 'Choose a candidate or abstain.' : 'Choose a candidate.';
            } else if (c.ids.length > p.max_votes_per_voter) {
                errors['p_' + p.position_id] = 'You can choose at most ' + p.max_votes_per_voter + '.';
            }
        });
        return errors;
    }

    function candidateName(p, id) {
        var c = p.candidates.filter(function (x) {
            return x.candidate_id === id;
        })[0];
        return c ? c.name : 'Unknown';
    }

    function renderBallotReview() {
        var b = state.ballot;
        $('elcBallotBody').innerHTML = '<p class="elc-notice elc-notice--warning">Please review your ballot. Once you submit, it cannot be changed.</p>' +
            b.positions.map(function (p) {
                var c = b.choices[p.position_id];
                var text = c.ids.length ? c.ids.map(function (id) {
                    return esc(candidateName(p, id));
                }).join('<br>') : 'Abstain';
                return '<div class="elc-review"><span class="elc-review__label">' + esc(p.position_title) + '</span><span class="elc-review__value">' + text + '</span></div>';
            }).join('') +
            '<label class="elc-check-row elc-confirm-row"><input type="checkbox" id="elcBallotAck"><span>I understand that my submitted ballot is final and cannot be changed.</span></label>';
        setBallotFooter('<button type="button" class="elc-btn elc-btn--outline" data-act="ballot-back"><i class="fa-solid fa-arrow-left"></i><span>Back</span></button>' +
            '<button type="button" class="elc-btn elc-btn--primary" id="elcBallotSubmit" data-act="ballot-submit" disabled><i class="fa-solid fa-paper-plane"></i><span>Submit Ballot</span></button>');
    }

    function showBallotSuccess() {
        state.ballot = null;
        $('elcBallotBody').innerHTML = '<div class="elc-success"><i class="fa-solid fa-circle-check"></i><h3>Your ballot has been recorded</h3>' +
            '<p class="elc-text">Thank you for voting. For your privacy, your choices are not shown again and cannot be changed.</p></div>';
        setBallotFooter('<button type="button" class="elc-btn elc-btn--primary" data-close>Done</button>');
    }

    function submitBallot(button) {
        var b = state.ballot;
        if (!b || !$('elcBallotAck').checked) {
            return;
        }
        var selections = {};
        b.positions.forEach(function (p) {
            selections[p.position_id] = b.choices[p.position_id].ids;
        });

        var fd = new FormData();
        fd.set('election_id', b.electionId);
        fd.set('selections', JSON.stringify(selections));

        setBusy(button, true, 'Submitting...');
        post('submit_ballot', fd).then(function (res) {
            setBusy(button, false);
            if (res.success) {
                showBallotSuccess();
                loadList();
                if (state.detail) {
                    openDetail(currentId(), true);
                }
                return;
            }
            var keys = Object.keys(res.errors || {});
            if (keys.length && state.ballot) {
                renderBallotSelect(res.errors);
                toast(res.message, 'error');
                return;
            }
            toast(res.message, 'error');
            closeModal('elcBallotModal');
            loadList();
        });
    }

    /* ---------- Results ---------- */

    function resultBlockHtml(p) {
        var rows = p.candidates.length ? p.candidates.map(function (c) {
            var cls = c.result === 'winner' ? ' elc-bar-row__fill--winner' : (c.result === 'tied' ? ' elc-bar-row__fill--tied' : '');
            var badge = c.result === 'winner' ? '<span class="elc-badge">Winner</span>' : (c.result === 'tied' ? '<span class="elc-badge elc-badge--tied">Tie</span>' : '');
            return '<div class="elc-bar-row"><span class="elc-bar-row__label">' + esc(c.name) + badge + '</span>' +
                '<span class="elc-bar-row__track"><span class="elc-bar-row__fill' + cls + '" style="width:' + Math.min(100, Number(c.percent) || 0) + '%"></span></span>' +
                '<span class="elc-bar-row__value">' + esc(c.votes) + ' (' + esc(c.percent) + '%)</span></div>';
        }).join('') : '<p class="elc-muted">No candidates.</p>';

        return '<div class="elc-result"><div class="elc-result__head"><h4 class="elc-result__title">' + esc(p.position_title) + '</h4>' +
            '<span class="elc-muted">' + esc(p.total_votes) + ' vote' + (p.total_votes === 1 ? '' : 's') + ', ' + esc(p.abstained) + ' abstained, ' +
            esc(p.max_winners) + ' winner' + (p.max_winners === 1 ? '' : 's') + '</span></div>' +
            (p.tie ? '<p class="elc-notice elc-notice--warning">There is a tie for the last winning place. The administrators need to decide how to resolve it.</p>' : '') +
            '<div class="elc-bars">' + rows + '</div></div>';
    }

    function renderResults(data) {
        var s = data.summary;
        var e = data.election;

        var integrity = '';
        if (isManager()) {
            integrity = s.integrity_ok
                ? '<p class="elc-notice elc-notice--success">Ballot check passed: the number of ballots matches the number of voters recorded as voted.</p>'
                : '<p class="elc-notice elc-notice--warning">Ballot check failed: ' + esc(s.ballots) + ' ballots but ' + esc(s.voted_flags) + ' voters recorded as voted. Investigate before finalizing.</p>';
        }
        var finality = e.status === 'closed'
            ? '<p class="elc-notice">Voting is closed. These results are not final until the election is finalized.</p>' : '';

        $('elcResultsTitle').textContent = e.election_title;
        $('elcResultsBody').innerHTML = '<div class="elc-pills">' + statusPill(e.status) +
            (e.results_published_at ? '<span class="elc-pill elc-pill--completed">Published</span>' : '') + '</div>' +
            '<div class="elc-result-cards">' +
            '<div class="elc-stat"><span class="elc-stat__label">Eligible Voters</span><span class="elc-stat__value">' + esc(s.eligible_voters) + '</span></div>' +
            '<div class="elc-stat"><span class="elc-stat__label">Ballots Submitted</span><span class="elc-stat__value">' + esc(s.ballots) + '</span></div>' +
            '<div class="elc-stat"><span class="elc-stat__label">Voter Turnout</span><span class="elc-stat__value">' + esc(s.turnout) + '%</span></div></div>' +
            finality + integrity + data.positions.map(resultBlockHtml).join('');
    }

    function openResults(id) {
        $('elcResultsTitle').textContent = 'Election Results';
        $('elcResultsBody').innerHTML = '<div class="elc-empty"><span>Loading results...</span></div>';
        state.resultsId = id;
        openModal('elcResultsModal');

        return get('results', { id: id }).then(function (res) {
            if (!res.success) {
                closeModal('elcResultsModal');
                toast(res.message, 'error');
                return;
            }
            renderResults(res.data);
        });
    }

    /* ---------- Events ---------- */

    root.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close]');
        if (closer) {
            closeModal(closer.closest('.elc-modal').id);
            return;
        }

        var tab = e.target.closest('[data-tab]');
        if (tab && state.detail) {
            state.tab = tab.dataset.tab;
            renderSection();
            return;
        }

        var act = e.target.closest('[data-act]');
        if (!act) {
            return;
        }
        var kind = act.dataset.act;

        if (kind === 'open') {
            openDetail(act.dataset.id, false);
        } else if (kind === 'vote') {
            openBallot(act.dataset.id);
        } else if (kind === 'results') {
            openResults(act.dataset.id);
        } else if (kind === 'edit-election') {
            openForm(state.detail.election);
        } else if (kind === 'lifecycle') {
            doLifecycle(act.dataset.step, act);
        } else if (kind === 'add-position') {
            openPositionForm(null);
        } else if (kind === 'edit-position') {
            var pos = state.detail.positions.filter(function (p) {
                return String(p.position_id) === act.dataset.id;
            })[0];
            if (pos) {
                openPositionForm(pos);
            }
        } else if (kind === 'remove-position') {
            removePosition(act.dataset.id);
        } else if (kind === 'move-up') {
            movePosition(act.dataset.id, -1);
        } else if (kind === 'move-down') {
            movePosition(act.dataset.id, 1);
        } else if (kind === 'add-candidate') {
            openCandidateForm(null);
        } else if (kind === 'edit-candidate') {
            var cand = findCandidate(act.dataset.id);
            if (cand) {
                closeModal('elcProfileModal');
                openCandidateForm(cand);
            }
        } else if (kind === 'view-candidate') {
            openProfile(act.dataset.id);
        } else if (kind === 'review-candidate') {
            reviewCandidate(act.dataset.id, act.dataset.decision, act);
        } else if (kind === 'withdraw-candidate') {
            withdrawCandidate(act.dataset.id);
        } else if (kind === 'import-voters') {
            votersPost('voters_import', {}, act);
        } else if (kind === 'add-voter') {
            var chosen = $('elcVSource') ? $('elcVSource').value : '';
            if (!chosen) {
                toast('Choose a voter to add.', 'error');
            } else {
                votersPost('voter_add', { user_id: chosen }, act);
            }
        } else if (kind === 'remove-voter') {
            dialog({
                title: 'Remove voter',
                description: 'This person is removed from the voter list.',
                confirm: 'Remove',
                danger: true
            }).then(function (ok) {
                if (ok) {
                    votersPost('voter_remove', { voter_id: act.dataset.id }, null);
                }
            });
        } else if (kind === 'voters-prev') {
            state.voters.page = Math.max(1, state.voters.page - 1);
            loadVoters();
        } else if (kind === 'voters-next') {
            state.voters.page += 1;
            loadVoters();
        } else if (kind === 'toggle-cand') {
            var panel = $('elcCandDetails' + act.dataset.id);
            if (panel) {
                panel.hidden = !panel.hidden;
            }
        } else if (kind === 'ballot-review') {
            var errors = collectBallot();
            clearErrors($('elcBallotBody'));
            if (Object.keys(errors).length) {
                showErrors($('elcBallotBody'), errors);
                toast('Please choose for every position.', 'error');
                return;
            }
            renderBallotReview();
        } else if (kind === 'ballot-back') {
            renderBallotSelect(null);
        } else if (kind === 'ballot-submit') {
            submitBallot(act);
        }
    });

    root.addEventListener('change', function (e) {
        var t = e.target;

        if (t.id === 'elcBallotAck') {
            $('elcBallotSubmit').disabled = !t.checked;
            return;
        }

        /* Ballot inputs: enforce the vote limit and keep abstain and candidates mutually exclusive. */
        if (t.matches && t.matches('input[data-pos]') && state.ballot) {
            var pid = t.dataset.pos;
            var position = state.ballot.positions.filter(function (p) {
                return String(p.position_id) === pid;
            })[0];
            var inputs = $('elcBallotBody').querySelectorAll('[name="pos_' + pid + '"]');
            if (t.type === 'checkbox' && t.checked) {
                if (t.dataset.abstain === '1') {
                    inputs.forEach(function (el) {
                        if (el !== t) {
                            el.checked = false;
                        }
                    });
                } else {
                    inputs.forEach(function (el) {
                        if (el.dataset.abstain === '1') {
                            el.checked = false;
                        }
                    });
                    if (readChoice(pid).ids.length > position.max_votes_per_voter) {
                        t.checked = false;
                        toast('You can choose at most ' + position.max_votes_per_voter + ' for this position.', 'error');
                    }
                }
            }
            state.ballot.choices[pid] = readChoice(pid);
            var slot = $('elcBallotBody').querySelector('[data-error-for="p_' + pid + '"]');
            if (slot) {
                slot.textContent = '';
            }
            return;
        }

        if (t.id === 'elcVFilter') {
            state.voters.eligibility = t.value;
            state.voters.page = 1;
            loadVoters();
            return;
        }

        if (t.matches && t.matches('[data-voter-status]')) {
            votersPost('voter_status', { voter_id: t.dataset.id, status: t.value }, null);
        }
    });

    var voterTimer = null;
    root.addEventListener('input', function (e) {
        if (e.target.id === 'elcVSearch') {
            var value = e.target.value;
            clearTimeout(voterTimer);
            voterTimer = setTimeout(function () {
                state.voters.search = value.trim();
                state.voters.page = 1;
                state.voters.refocus = true;
                loadVoters();
            }, 300);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        var open = root.querySelectorAll('.elc-modal.is-open');
        if (!open.length) {
            return;
        }
        /* The topmost dialog is the one with the highest stacking class, then the last one in the page. */
        var top = null;
        ['elc-modal--top', 'elc-modal--raised'].forEach(function (cls) {
            if (!top) {
                var group = root.querySelectorAll('.elc-modal.is-open.' + cls);
                top = group.length ? group[group.length - 1] : null;
            }
        });
        top = top || open[open.length - 1];
        if (top.id === 'elcConfirmModal') {
            $('elcConfirmNo').click();
        } else {
            closeModal(top.id);
        }
    }, { signal: abort.signal });

    $('elcNewBtn').addEventListener('click', function () {
        openForm(null);
    });
    $('elcForm').addEventListener('submit', submitForm);
    $('elcPositionForm').addEventListener('submit', submitPosition);
    $('elcCandidateForm').addEventListener('submit', submitCandidate);

    $('elcPrev').addEventListener('click', function () {
        state.page = Math.max(1, state.page - 1);
        loadList();
    });

    $('elcNext').addEventListener('click', function () {
        state.page += 1;
        loadList();
    });

    var searchTimer = null;
    $('elcSearch').addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            reload(true);
        }, 300);
    });

    ['elcFilterStatus', 'elcFilterType', 'elcFilterTerm', 'elcSort'].forEach(function (id) {
        $(id).addEventListener('change', function () {
            reload(true);
        });
    });

    /* ---------- Start ---------- */

    $('elcTableBody').innerHTML = '<tr><td><div class="elc-empty"><span>Loading elections...</span></div></td></tr>';
    loadMeta().then(function (ok) {
        if (!ok) {
            return;
        }
        applyColumns();
        return loadList();
    });
})();