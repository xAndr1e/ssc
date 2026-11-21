/**
 * Event Management module
 * Talks to controllers/EventController.php (JSON). No database logic lives here.
 */
(function () {
    'use strict';

    var root = document.getElementById('evtModule');
    if (!root) {
        return;
    }

    var endpoint = root.dataset.endpoint;
    var csrf = root.dataset.csrf;

    var STATUS_LABELS = {
        draft: 'Draft',
        published: 'Published',
        upcoming: 'Upcoming',
        ongoing: 'Ongoing',
        completed: 'Completed',
        cancelled: 'Cancelled'
    };

    var CONFIRMS = {
        publish: { title: 'Publish Event', text: 'Publish this event? It becomes visible to everyone with access.', button: 'Publish', danger: false },
        cancel: { title: 'Cancel Event', text: 'Cancel this event? This cannot be undone.', button: 'Cancel Event', danger: true },
        complete: { title: 'Complete Event', text: 'Mark this event as completed?', button: 'Mark Completed', danger: false },
        delete: { title: 'Delete Draft', text: 'Permanently delete this draft event? This cannot be undone.', button: 'Delete', danger: true }
    };

    var MENU_ICONS = {
        publish: 'fa-solid fa-bullhorn',
        complete: 'fa-solid fa-circle-check',
        cancel: 'fa-solid fa-ban',
        delete: 'fa-solid fa-trash'
    };

    var MENU_LABELS = {
        publish: 'Publish',
        complete: 'Mark as Completed',
        cancel: 'Cancel Event',
        delete: 'Delete'
    };

    var state = {
        page: 1,
        perPage: 10,
        filters: { search: '', status: '', category_id: '', term_id: '', date_filter: '', date_from: '', date_to: '' },
        meta: { categories: [], terms: [], officers: [], permissions: {} },
        editingId: null,
        editingStatus: null,
        intent: 'draft',
        orgSel: {},
        schedules: [],
        attachments: [],
        menuEvent: null,
        loadToken: 0,
        busy: false
    };

    /* ------------------------------------------------------------------
     * Helpers
     * ---------------------------------------------------------------- */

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

    function parseDate(s) {
        var p = String(s).split('-');
        return new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
    }

    function fmtDate(s) {
        return s ? parseDate(s).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
    }

    function fmtTime(t) {
        if (!t) {
            return '';
        }
        var p = String(t).split(':');
        var h = Number(p[0]);
        var suffix = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        return h + ':' + p[1] + ' ' + suffix;
    }

    function fmtStamp(s) {
        if (!s) {
            return '';
        }
        var p = String(s).split(' ');
        return fmtDate(p[0]) + ', ' + fmtTime(p[1]);
    }

    function debounce(fn, wait) {
        var timer;
        return function () {
            var args = arguments;
            clearTimeout(timer);
            timer = setTimeout(function () {
                fn.apply(null, args);
            }, wait);
        };
    }

    function can(ability) {
        return !!(state.meta.permissions && state.meta.permissions[ability]);
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'evt-toast evt-toast--' + (type || 'success');
        el.textContent = message;
        $('evtToasts').appendChild(el);
        setTimeout(function () {
            el.remove();
        }, 4000);
    }

    function api(action, opts) {
        opts = opts || {};
        var url = endpoint + '?action=' + encodeURIComponent(action);

        Object.keys(opts.params || {}).forEach(function (key) {
            var value = opts.params[key];
            if (value !== '' && value !== null && value !== undefined) {
                url += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(value);
            }
        });

        var init = {
            method: opts.body ? 'POST' : 'GET',
            headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        };
        if (opts.body) {
            init.body = opts.body;
        }

        return fetch(url, init)
            .then(function (res) {
                return res.json().catch(function () {
                    return { success: false, message: 'Unexpected server response.', errors: {} };
                });
            })
            .catch(function () {
                return { success: false, message: 'Network error. Please check your connection.', errors: {} };
            });
    }

    function postData(action, fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (key) {
            fd.append(key, fields[key]);
        });
        return api(action, { body: fd });
    }

    /* ------------------------------------------------------------------
     * Modals
     * ---------------------------------------------------------------- */

    function openModal(modal) {
        modal.classList.add('evt-modal--open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(modal) {
        modal.classList.remove('evt-modal--open');
        modal.setAttribute('aria-hidden', 'true');
        if (!root.querySelector('.evt-modal--open')) {
            document.body.style.overflow = '';
        }
    }

    function confirmDialog(cfg) {
        return new Promise(function (resolve) {
            var modal = $('evtConfirmModal');
            var yes = $('evtConfirmYes');
            var no = $('evtConfirmNo');

            $('evtConfirmTitle').textContent = cfg.title;
            $('evtConfirmMessage').textContent = cfg.text;
            yes.textContent = cfg.button;
            yes.className = 'evt-btn ' + (cfg.danger ? 'evt-btn--danger' : 'evt-btn--primary');

            function finish(result) {
                yes.removeEventListener('click', onYes);
                no.removeEventListener('click', onNo);
                modal.removeEventListener('evt:dismiss', onNo);
                closeModal(modal);
                resolve(result);
            }
            function onYes() {
                finish(true);
            }
            function onNo() {
                finish(false);
            }

            yes.addEventListener('click', onYes);
            no.addEventListener('click', onNo);
            modal.addEventListener('evt:dismiss', onNo);
            openModal(modal);
        });
    }

    root.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close]');
        if (closer) {
            closeModal(closer.closest('.evt-modal'));
            return;
        }
        // Clicking the dark overlay closes the read-only details view only.
        if (e.target === $('evtViewModal')) {
            closeModal(e.target);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !document.body.contains(root)) {
            return;
        }
        var confirmModal = $('evtConfirmModal');
        if (confirmModal.classList.contains('evt-modal--open')) {
            confirmModal.dispatchEvent(new Event('evt:dismiss'));
            return;
        }
        closeMenu();
        var open = root.querySelectorAll('.evt-modal--open');
        if (open.length) {
            closeModal(open[open.length - 1]);
        }
    });

    /* ------------------------------------------------------------------
     * Filters, list and pagination
     * ---------------------------------------------------------------- */

    function fillSelect(select, items, valueKey, labelKey) {
        items.forEach(function (item) {
            var opt = document.createElement('option');
            opt.value = item[valueKey];
            opt.textContent = item[labelKey];
            select.appendChild(opt);
        });
    }

    function renderStats(stats) {
        Object.keys(stats).forEach(function (key) {
            var el = root.querySelector('[data-stat="' + key + '"]');
            if (el) {
                el.textContent = stats[key];
            }
        });
    }

    function rowHtml(ev) {
        var thumb = ev.poster_path
            ? '<img src="' + esc(ev.poster_path) + '" alt="">'
            : '<i class="fa-regular fa-calendar"></i>';

        var sameDay = ev.start_date === ev.end_date;
        var when = sameDay
            ? esc(fmtDate(ev.start_date)) + '<div class="evt-muted">' + esc(fmtTime(ev.start_time)) + ' - ' + esc(fmtTime(ev.end_time)) + '</div>'
            : esc(fmtDate(ev.start_date)) + ', ' + esc(fmtTime(ev.start_time)) +
              '<div class="evt-muted">to ' + esc(fmtDate(ev.end_date)) + ', ' + esc(fmtTime(ev.end_time)) + '</div>';

        var actions = ev.actions || [];
        var buttons = '<button type="button" class="evt-icon-btn" data-act="view" title="View"><i class="fa-regular fa-eye"></i></button>';
        if (actions.indexOf('edit') !== -1) {
            buttons += '<button type="button" class="evt-icon-btn" data-act="edit" title="Edit"><i class="fa-solid fa-pen"></i></button>';
        }
        var hasMore = ['publish', 'complete', 'cancel', 'delete'].some(function (a) {
            return actions.indexOf(a) !== -1;
        });
        if (hasMore) {
            buttons += '<button type="button" class="evt-icon-btn" data-act="more" title="More"><i class="fa-solid fa-ellipsis-vertical"></i></button>';
        }

        return '<tr data-id="' + esc(ev.event_id) + '">' +
            '<td><div class="evt-event"><div class="evt-thumb">' + thumb + '</div><div>' +
            '<div class="evt-event__name">' + esc(ev.event_title) + '</div>' +
            '<div class="evt-event__desc">' + esc(ev.event_description) + '</div></div></div></td>' +
            '<td>' + esc(ev.category_name || '-') + '</td>' +
            '<td>' + when + '</td>' +
            '<td>' + esc(ev.venue) + '</td>' +
            '<td><span class="evt-badge evt-badge--' + esc(ev.display_status) + '">' + esc(STATUS_LABELS[ev.display_status] || ev.display_status) + '</span></td>' +
            '<td><div class="evt-row-actions">' + buttons + '</div></td>' +
            '</tr>';
    }

    var currentRows = [];

    function renderRows(events) {
        currentRows = events;
        var body = $('evtTableBody');
        if (!events.length) {
            body.innerHTML = '<tr><td colspan="6" class="evt-empty">No events found.</td></tr>';
            return;
        }
        body.innerHTML = events.map(rowHtml).join('');
    }

    function renderPagination(data) {
        $('evtPageInfo').textContent = data.total
            ? 'Showing ' + data.from + '-' + data.to + ' of ' + data.total + ' event' + (data.total === 1 ? '' : 's')
            : 'No events';
        $('evtPageLabel').textContent = 'Page ' + data.page + ' of ' + data.total_pages;
        $('evtPrev').disabled = data.page <= 1;
        $('evtNext').disabled = data.page >= data.total_pages;
    }

    function loadList() {
        var token = ++state.loadToken;
        var params = { page: state.page, per_page: state.perPage };
        Object.keys(state.filters).forEach(function (key) {
            params[key] = state.filters[key];
        });

        return api('list', { params: params }).then(function (res) {
            if (token !== state.loadToken) {
                return;
            }
            if (!res.success) {
                $('evtTableBody').innerHTML = '<tr><td colspan="6" class="evt-empty">' + esc(res.message) + '</td></tr>';
                return;
            }
            state.page = res.data.page;
            renderRows(res.data.events);
            renderPagination(res.data);
            renderStats(res.data.stats);
        });
    }

    function applyFilter(key, value) {
        state.filters[key] = value;
        state.page = 1;
        loadList();
    }

    $('evtSearch').addEventListener('input', debounce(function (e) {
        applyFilter('search', e.target.value.trim());
    }, 300));

    $('evtFilterStatus').addEventListener('change', function (e) {
        applyFilter('status', e.target.value);
    });

    $('evtFilterCategory').addEventListener('change', function (e) {
        applyFilter('category_id', e.target.value);
    });

    $('evtFilterTerm').addEventListener('change', function (e) {
        applyFilter('term_id', e.target.value);
    });

    $('evtFilterDate').addEventListener('change', function (e) {
        var isRange = e.target.value === 'range';
        $('evtRange').hidden = !isRange;
        if (!isRange) {
            $('evtDateFrom').value = '';
            $('evtDateTo').value = '';
            state.filters.date_from = '';
            state.filters.date_to = '';
        }
        applyFilter('date_filter', e.target.value);
    });

    $('evtDateFrom').addEventListener('change', function (e) {
        applyFilter('date_from', e.target.value);
    });

    $('evtDateTo').addEventListener('change', function (e) {
        applyFilter('date_to', e.target.value);
    });

    $('evtPrev').addEventListener('click', function () {
        if (state.page > 1) {
            state.page--;
            loadList();
        }
    });

    $('evtNext').addEventListener('click', function () {
        state.page++;
        loadList();
    });

    /* ------------------------------------------------------------------
     * Row actions and the More menu
     * ---------------------------------------------------------------- */

    function closeMenu() {
        $('evtMenu').hidden = true;
        state.menuEvent = null;
    }

    function openMenu(button, ev) {
        var menu = $('evtMenu');
        var items = ['publish', 'complete', 'cancel', 'delete'].filter(function (a) {
            return (ev.actions || []).indexOf(a) !== -1;
        });

        menu.innerHTML = items.map(function (a) {
            return '<button type="button" class="evt-menu__item' + (a === 'delete' || a === 'cancel' ? ' evt-menu__item--danger' : '') +
                '" role="menuitem" data-menu="' + a + '"><i class="' + MENU_ICONS[a] + '"></i><span>' + MENU_LABELS[a] + '</span></button>';
        }).join('');

        state.menuEvent = ev;
        menu.hidden = false;

        var rect = button.getBoundingClientRect();
        var width = menu.offsetWidth;
        var height = menu.offsetHeight;
        var left = Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8));
        var top = rect.bottom + 6;
        if (top + height > window.innerHeight - 8) {
            top = Math.max(8, rect.top - height - 6);
        }
        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
    }

    function runStatusAction(action, ev) {
        var cfg = CONFIRMS[action];
        confirmDialog(cfg).then(function (ok) {
            if (!ok) {
                return;
            }
            var request = action === 'delete'
                ? postData('delete', { event_id: ev.event_id })
                : postData('status', { event_id: ev.event_id, do: action });

            request.then(function (res) {
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    closeModal($('evtViewModal'));
                    loadList();
                }
            });
        });
    }

    $('evtTableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('[data-act]');
        if (!btn) {
            return;
        }
        var row = btn.closest('tr');
        var id = Number(row.dataset.id);
        var ev = currentRows.filter(function (r) {
            return Number(r.event_id) === id;
        })[0];
        if (!ev) {
            return;
        }

        var act = btn.dataset.act;
        if (act === 'view') {
            openView(id);
        } else if (act === 'edit') {
            openForm(id);
        } else if (act === 'more') {
            if (state.menuEvent && Number(state.menuEvent.event_id) === id && !$('evtMenu').hidden) {
                closeMenu();
            } else {
                openMenu(btn, ev);
            }
        }
        e.stopPropagation();
    });

    $('evtMenu').addEventListener('click', function (e) {
        var item = e.target.closest('[data-menu]');
        if (!item || !state.menuEvent) {
            return;
        }
        var ev = state.menuEvent;
        closeMenu();
        runStatusAction(item.dataset.menu, ev);
    });

    document.addEventListener('click', function (e) {
        if (!$('evtMenu').hidden && !e.target.closest('#evtMenu')) {
            closeMenu();
        }
    });

    window.addEventListener('resize', closeMenu);
    window.addEventListener('scroll', closeMenu, true);

    /* ------------------------------------------------------------------
     * Event details
     * ---------------------------------------------------------------- */

    function fact(label, value) {
        return '<div><dt>' + esc(label) + '</dt><dd>' + (value ? value : '-') + '</dd></div>';
    }

    function openView(id) {
        api('get', { params: { id: id } }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            var ev = res.data.event;
            var actions = ev.actions || [];
            var html = '';

            if (ev.poster_path) {
                html += '<img class="evt-detail__poster" src="' + esc(ev.poster_path) + '" alt="Event poster">';
            }

            html += '<div class="evt-detail__head"><h3 class="evt-detail__title">' + esc(ev.event_title) + '</h3>' +
                '<span class="evt-badge evt-badge--' + esc(ev.display_status) + '">' + esc(STATUS_LABELS[ev.display_status] || ev.display_status) + '</span></div>';
            html += '<p class="evt-detail__desc">' + esc(ev.event_description) + '</p>';

            html += '<dl class="evt-facts">' +
                fact('Category', esc(ev.category_name)) +
                fact('Academic Term', esc(ev.term_name)) +
                fact('Venue', esc(ev.venue)) +
                fact('Maximum Participants', ev.max_participants ? esc(ev.max_participants) : '') +
                fact('Starts', esc(fmtDate(ev.start_date) + ', ' + fmtTime(ev.start_time))) +
                fact('Ends', esc(fmtDate(ev.end_date) + ', ' + fmtTime(ev.end_time))) +
                fact('Registration Deadline', ev.registration_deadline ? esc(fmtStamp(ev.registration_deadline)) : '') +
                fact('Created By', esc(ev.creator_name)) +
                fact('Created', esc(fmtStamp(ev.created_at))) +
                fact('Last Updated', esc(fmtStamp(ev.updated_at))) +
                '</dl>';

            if (ev.additional_notes) {
                html += '<h4 class="evt-detail__sub">Additional Notes</h4><p class="evt-detail__desc">' + esc(ev.additional_notes) + '</p>';
            }

            html += '<h4 class="evt-detail__sub">Event Organizers</h4>';
            html += ev.organizers.length
                ? '<ul class="evt-detail__list">' + ev.organizers.map(function (o) {
                    return '<li>' + esc(o.full_name) +
                        (o.position_name ? ' <span class="evt-muted">- ' + esc(o.position_name) + '</span>' : '') +
                        (o.assignment_role ? ' <span class="evt-muted">(' + esc(o.assignment_role) + ')</span>' : '') + '</li>';
                }).join('') + '</ul>'
                : '<p class="evt-muted">No organizers assigned.</p>';

            html += '<h4 class="evt-detail__sub">Program Schedule</h4>';
            html += ev.schedules.length
                ? '<ul class="evt-detail__list">' + ev.schedules.map(function (s) {
                    return '<li><strong>' + esc(fmtTime(s.start_time)) + ' - ' + esc(fmtTime(s.end_time)) + '</strong> ' + esc(s.activity_title) +
                        (s.assigned_person ? ' <span class="evt-muted">(' + esc(s.assigned_person) + ')</span>' : '') +
                        (s.activity_description ? '<div class="evt-muted">' + esc(s.activity_description) + '</div>' : '') + '</li>';
                }).join('') + '</ul>'
                : '<p class="evt-muted">No schedule items.</p>';

            html += '<h4 class="evt-detail__sub">Attachments</h4>';
            html += ev.attachments.length
                ? '<ul class="evt-detail__list">' + ev.attachments.map(function (a) {
                    return '<li><a href="' + endpoint + '?action=download&id=' + esc(a.attachment_id) + '"><i class="fa-solid fa-download"></i> ' + esc(a.file_name) + '</a></li>';
                }).join('') + '</ul>'
                : '<p class="evt-muted">No attachments.</p>';

            $('evtViewTitle').textContent = 'Event Details';
            $('evtViewBody').innerHTML = html;
            openModal($('evtViewModal'));
            void actions;
        });
    }

    /* ------------------------------------------------------------------
     * Create / edit form
     * ---------------------------------------------------------------- */

    var form = $('evtForm');

    function clearErrors() {
        form.querySelectorAll('[data-error-for]').forEach(function (el) {
            el.textContent = '';
        });
        form.querySelectorAll('.is-invalid').forEach(function (el) {
            el.classList.remove('is-invalid');
        });
    }

    function showErrors(errors) {
        clearErrors();
        var first = null;
        Object.keys(errors).forEach(function (key) {
            var slot = form.querySelector('[data-error-for="' + key + '"]');
            var field = form.elements[key];
            if (slot) {
                slot.textContent = errors[key];
            }
            if (field && field.classList) {
                field.classList.add('is-invalid');
                if (!first) {
                    first = field;
                }
            } else if (slot && !first) {
                first = slot;
            }
        });
        if (first && first.scrollIntoView) {
            first.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    }

    function setPosterPreview(src) {
        $('evtPosterPreview').innerHTML = src
            ? '<img src="' + esc(src) + '" alt="Poster preview">'
            : '<i class="fa-regular fa-image"></i>';
    }

    function configureButtons(status) {
        var isPublished = status === 'published';
        $('evtSaveDraft').hidden = isPublished;
        $('evtPublish').hidden = isPublished || !can('publish');
        $('evtUpdate').hidden = !isPublished;
    }

    function resetForm() {
        form.reset();
        clearErrors();
        state.editingId = null;
        state.editingStatus = null;
        state.orgSel = {};
        state.schedules = [];
        state.attachments = [];
        $('evtOrgSearch').value = '';
        setPosterPreview('');
        renderOrganizers();
        renderSchedules();
        renderAttachments();
    }

    function openForm(id) {
        resetForm();

        if (!id) {
            $('evtFormTitle').textContent = 'Create Event';
            configureButtons('draft');
            openModal($('evtFormModal'));
            return;
        }

        api('get', { params: { id: id } }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            var ev = res.data.event;
            state.editingId = Number(ev.event_id);
            state.editingStatus = ev.event_status;

            $('evtFormTitle').textContent = 'Edit Event';
            form.elements.event_title.value = ev.event_title || '';
            form.elements.event_description.value = ev.event_description || '';
            form.elements.category_id.value = ev.category_id || '';
            form.elements.term_id.value = ev.term_id || '';
            form.elements.venue.value = ev.venue || '';
            form.elements.start_date.value = ev.start_date || '';
            form.elements.start_time.value = (ev.start_time || '').slice(0, 5);
            form.elements.end_date.value = ev.end_date || '';
            form.elements.end_time.value = (ev.end_time || '').slice(0, 5);
            form.elements.max_participants.value = ev.max_participants || '';
            form.elements.registration_deadline.value = ev.registration_deadline
                ? ev.registration_deadline.replace(' ', 'T').slice(0, 16)
                : '';
            form.elements.additional_notes.value = ev.additional_notes || '';
            setPosterPreview(ev.poster_path);

            ev.organizers.forEach(function (o) {
                state.orgSel[o.officer_id] = o.assignment_role || '';
            });
            state.schedules = ev.schedules.map(function (s) {
                return {
                    activity_title: s.activity_title,
                    activity_description: s.activity_description || '',
                    start_time: (s.start_time || '').slice(0, 5),
                    end_time: (s.end_time || '').slice(0, 5),
                    assigned_person: s.assigned_person || ''
                };
            });
            state.attachments = ev.attachments;

            configureButtons(ev.event_status);
            renderOrganizers();
            renderSchedules();
            renderAttachments();
            openModal($('evtFormModal'));
        });
    }

    $('evtCreateBtn').addEventListener('click', function () {
        openForm(null);
    });

    $('evtFPoster').addEventListener('change', function (e) {
        var file = e.target.files[0];
        setPosterPreview(file ? URL.createObjectURL(file) : '');
    });

    /* ----- Organizers ----- */

    function renderOrganizers() {
        var term = $('evtOrgSearch').value.trim().toLowerCase();
        var officers = state.meta.officers.filter(function (o) {
            return !term || (o.full_name + ' ' + (o.position_name || '')).toLowerCase().indexOf(term) !== -1;
        });

        if (!officers.length) {
            $('evtOrgList').innerHTML = '<div class="evt-empty">No officers found.</div>';
            return;
        }

        $('evtOrgList').innerHTML = officers.map(function (o) {
            var checked = Object.prototype.hasOwnProperty.call(state.orgSel, o.officer_id);
            return '<div class="evt-org-row" data-officer="' + esc(o.officer_id) + '">' +
                '<label><input type="checkbox"' + (checked ? ' checked' : '') + '> <span>' + esc(o.full_name) +
                (o.position_name ? ' <small>' + esc(o.position_name) + '</small>' : '') + '</span></label>' +
                '<input type="text" class="evt-input" maxlength="100" placeholder="Assignment (optional)" value="' + esc(checked ? state.orgSel[o.officer_id] : '') + '"' +
                (checked ? '' : ' disabled') + '></div>';
        }).join('');
    }

    $('evtOrgSearch').addEventListener('input', debounce(renderOrganizers, 150));

    $('evtOrgList').addEventListener('change', function (e) {
        var row = e.target.closest('.evt-org-row');
        if (!row || e.target.type !== 'checkbox') {
            return;
        }
        var id = row.dataset.officer;
        var roleInput = row.querySelector('input[type="text"]');
        if (e.target.checked) {
            state.orgSel[id] = '';
            roleInput.disabled = false;
        } else {
            delete state.orgSel[id];
            roleInput.disabled = true;
            roleInput.value = '';
        }
    });

    $('evtOrgList').addEventListener('input', function (e) {
        var row = e.target.closest('.evt-org-row');
        if (row && e.target.type === 'text') {
            state.orgSel[row.dataset.officer] = e.target.value;
        }
    });

    /* ----- Schedule items ----- */

    function renderSchedules() {
        $('evtScheduleList').innerHTML = state.schedules.map(function (s, i) {
            return '<div class="evt-sched" data-i="' + i + '">' +
                '<input type="text" class="evt-input evt-sched__title" data-f="activity_title" placeholder="Activity title" maxlength="255" value="' + esc(s.activity_title) + '">' +
                '<input type="time" class="evt-input" data-f="start_time" aria-label="Start time" value="' + esc(s.start_time) + '">' +
                '<input type="time" class="evt-input" data-f="end_time" aria-label="End time" value="' + esc(s.end_time) + '">' +
                '<input type="text" class="evt-input" data-f="assigned_person" placeholder="Person responsible" maxlength="150" value="' + esc(s.assigned_person) + '">' +
                '<div class="evt-sched__tools">' +
                '<button type="button" class="evt-icon-btn" data-sched="up" title="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-up"></i></button>' +
                '<button type="button" class="evt-icon-btn" data-sched="down" title="Move down"' + (i === state.schedules.length - 1 ? ' disabled' : '') + '><i class="fa-solid fa-arrow-down"></i></button>' +
                '<button type="button" class="evt-icon-btn" data-sched="remove" title="Remove"><i class="fa-solid fa-trash"></i></button>' +
                '</div>' +
                '<input type="text" class="evt-input evt-sched__desc" data-f="activity_description" placeholder="Description (optional)" value="' + esc(s.activity_description) + '">' +
                '</div>';
        }).join('');
    }

    $('evtAddSchedule').addEventListener('click', function () {
        state.schedules.push({ activity_title: '', activity_description: '', start_time: '', end_time: '', assigned_person: '' });
        renderSchedules();
    });

    $('evtScheduleList').addEventListener('input', function (e) {
        var row = e.target.closest('.evt-sched');
        if (row && e.target.dataset.f) {
            state.schedules[Number(row.dataset.i)][e.target.dataset.f] = e.target.value;
        }
    });

    $('evtScheduleList').addEventListener('click', function (e) {
        var btn = e.target.closest('[data-sched]');
        if (!btn) {
            return;
        }
        var i = Number(btn.closest('.evt-sched').dataset.i);
        var action = btn.dataset.sched;

        if (action === 'remove') {
            state.schedules.splice(i, 1);
        } else if (action === 'up' && i > 0) {
            state.schedules.splice(i - 1, 0, state.schedules.splice(i, 1)[0]);
        } else if (action === 'down' && i < state.schedules.length - 1) {
            state.schedules.splice(i + 1, 0, state.schedules.splice(i, 1)[0]);
        }
        renderSchedules();
    });

    /* ----- Attachments ----- */

    function renderAttachments() {
        var editing = !!state.editingId;
        $('evtAttachHint').hidden = editing;
        $('evtAttachPanel').hidden = !editing;

        $('evtAttachList').innerHTML = state.attachments.map(function (a) {
            return '<li class="evt-attach-item" data-id="' + esc(a.attachment_id) + '">' +
                '<a href="' + endpoint + '?action=download&id=' + esc(a.attachment_id) + '"><i class="fa-solid fa-file"></i> ' + esc(a.file_name) + '</a>' +
                '<button type="button" class="evt-icon-btn" data-remove-attach title="Remove"><i class="fa-solid fa-trash"></i></button></li>';
        }).join('');
    }

    $('evtAttachInput').addEventListener('change', function (e) {
        var file = e.target.files[0];
        e.target.value = '';
        if (!file || !state.editingId) {
            return;
        }
        var fd = new FormData();
        fd.append('event_id', state.editingId);
        fd.append('attachment', file);

        api('upload_attachment', { body: fd }).then(function (res) {
            toast(res.message, res.success ? 'success' : 'error');
            if (res.success) {
                state.attachments.unshift(res.data.attachment);
                renderAttachments();
            }
        });
    });

    $('evtAttachList').addEventListener('click', function (e) {
        var btn = e.target.closest('[data-remove-attach]');
        if (!btn) {
            return;
        }
        var id = btn.closest('.evt-attach-item').dataset.id;
        confirmDialog({ title: 'Remove Attachment', text: 'Remove this file from the event?', button: 'Remove', danger: true }).then(function (ok) {
            if (!ok) {
                return;
            }
            postData('delete_attachment', { attachment_id: id }).then(function (res) {
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    state.attachments = state.attachments.filter(function (a) {
                        return String(a.attachment_id) !== String(id);
                    });
                    renderAttachments();
                }
            });
        });
    });

    /* ----- Validation and submit ----- */

    function validateForm() {
        var errors = {};
        var v = function (name) {
            return String(form.elements[name].value || '').trim();
        };

        if (!v('event_title')) { errors.event_title = 'Event title is required.'; }
        if (!v('event_description')) { errors.event_description = 'Event description is required.'; }
        if (!v('category_id')) { errors.category_id = 'Event category is required.'; }
        if (!v('term_id')) { errors.term_id = 'Academic term is required.'; }
        if (!v('venue')) { errors.venue = 'Venue is required.'; }
        if (!v('start_date')) { errors.start_date = 'Start date is required.'; }
        if (!v('start_time')) { errors.start_time = 'Start time is required.'; }
        if (!v('end_date')) { errors.end_date = 'End date is required.'; }
        if (!v('end_time')) { errors.end_time = 'End time is required.'; }

        var start = v('start_date') && v('start_time') ? new Date(v('start_date') + 'T' + v('start_time')) : null;
        var end = v('end_date') && v('end_time') ? new Date(v('end_date') + 'T' + v('end_time')) : null;

        if (start && end && end < start) {
            errors.end_date = 'End date and time cannot be earlier than the start.';
        }

        var max = v('max_participants');
        if (max && (!/^\d+$/.test(max) || Number(max) < 1)) {
            errors.max_participants = 'Enter a positive whole number.';
        }

        var deadline = v('registration_deadline');
        if (deadline && start && new Date(deadline) > start) {
            errors.registration_deadline = 'Registration deadline cannot be after the event starts.';
        }

        var poster = form.elements.poster.files[0];
        if (poster) {
            if (!/\.(jpe?g|png|webp)$/i.test(poster.name)) {
                errors.poster = 'The poster must be a JPG, PNG or WEBP image.';
            } else if (poster.size > 3 * 1024 * 1024) {
                errors.poster = 'The poster must be 3 MB or smaller.';
            }
        }

        for (var i = 0; i < state.schedules.length; i++) {
            var s = state.schedules[i];
            if (!s.activity_title.trim() || !s.start_time || !s.end_time) {
                errors.schedules = 'Schedule item ' + (i + 1) + ' needs a title, start time and end time.';
                break;
            }
            if (s.end_time < s.start_time) {
                errors.schedules = 'Schedule item ' + (i + 1) + ' ends before it starts.';
                break;
            }
        }

        return errors;
    }

    function setBusy(busy) {
        state.busy = busy;
        form.querySelectorAll('.evt-modal__footer .evt-btn').forEach(function (btn) {
            btn.disabled = busy;
        });
    }

    form.querySelector('.evt-modal__footer').addEventListener('click', function (e) {
        var btn = e.target.closest('[data-intent]');
        if (btn) {
            state.intent = btn.dataset.intent;
        }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (state.busy) {
            return;
        }

        var submitter = e.submitter && e.submitter.dataset.intent ? e.submitter.dataset.intent : state.intent;
        var intent = submitter;

        var errors = validateForm();
        if (Object.keys(errors).length) {
            showErrors(errors);
            return;
        }
        clearErrors();

        var fd = new FormData(form);
        fd.append('intent', intent);
        if (state.editingId) {
            fd.append('event_id', state.editingId);
        }
        fd.append('organizers', JSON.stringify(Object.keys(state.orgSel).map(function (id) {
            return { officer_id: Number(id), assignment_role: state.orgSel[id] };
        })));
        fd.append('schedules', JSON.stringify(state.schedules));

        setBusy(true);
        api('save', { body: fd }).then(function (res) {
            setBusy(false);

            if (!res.success) {
                toast(res.message, 'error');
                if (res.errors && Object.keys(res.errors).length) {
                    showErrors(res.errors);
                }
                return;
            }

            toast(res.message, 'success');
            var wasNew = !state.editingId;
            loadList();

            // After the first draft save, reopen the event so files can be attached.
            if (wasNew && intent === 'draft') {
                openForm(res.data.event_id);
            } else {
                closeModal($('evtFormModal'));
            }
        });
    });

    /* ------------------------------------------------------------------
     * Init
     * ---------------------------------------------------------------- */

    api('meta').then(function (res) {
        if (!res.success) {
            toast(res.message, 'error');
            return;
        }
        state.meta = res.data;

        fillSelect($('evtFilterCategory'), state.meta.categories, 'category_id', 'category_name');
        fillSelect($('evtFilterTerm'), state.meta.terms, 'term_id', 'term_name');
        fillSelect($('evtFCategory'), state.meta.categories, 'category_id', 'category_name');
        fillSelect($('evtFTerm'), state.meta.terms, 'term_id', 'term_name');

        $('evtCreateBtn').hidden = !can('create');
        renderOrganizers();
    });

    loadList();
})();