(function () {
    'use strict';

    var root = document.getElementById('docModule');
    if (!root || root.dataset.ready === '1') {
        return;
    }
    root.dataset.ready = '1';

    /* Document-level listeners are removed when the module is loaded again by the portal navigation. */
    if (window.__docAbort) {
        window.__docAbort.abort();
    }
    var abort = new AbortController();
    window.__docAbort = abort;

    var ENDPOINT = root.dataset.endpoint;
    var CSRF = root.dataset.csrf;

    var EXT_CLASS = {
        pdf: 'pdf', doc: 'doc', docx: 'doc', xls: 'xls', xlsx: 'xls', ppt: 'ppt', pptx: 'ppt'
    };

    var ACTION_LABELS = {
        preview: ['fa-eye', 'Preview'],
        versions: ['fa-clock-rotate-left', 'Version history'],
        edit: ['fa-pen', 'Edit'],
        archive: ['fa-box-archive', 'Archive'],
        restore: ['fa-rotate-left', 'Restore']
    };

    var state = {
        view: 'grid',
        archived: false,
        category: '',
        page: 1,
        perPage: 12,
        docs: {},
        perms: {},
        limits: { max_bytes: 0, max_label: '', extensions: [] },
        categories: [],
        meta: false,
        requestId: 0,
        openDoc: null,
        formDoc: null
    };

    try {
        var savedView = window.localStorage.getItem('doc_view');
        if (savedView === 'grid' || savedView === 'table') {
            state.view = savedView;
        }
    } catch (e) { /* storage unavailable */ }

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

    function fmtDate(value) {
        if (!value) {
            return '';
        }
        var d = new Date(String(value).replace(' ', 'T'));
        if (isNaN(d.getTime())) {
            return value;
        }
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function fmtSize(bytes) {
        var n = Number(bytes) || 0;
        if (n >= 1048576) {
            return (n / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';
        }
        return Math.max(1, Math.round(n / 1024)) + ' KB';
    }

    function badge(ext) {
        var cls = EXT_CLASS[ext] || 'file';
        return '<span class="doc-badge doc-badge--' + cls + '">' + esc(String(ext || '').toUpperCase()) + '</span>';
    }

    function accessPill(level) {
        var cls = level === 'Admin Only' ? ' doc-pill--admin' : (level === 'Private' ? ' doc-pill--private' : '');
        return '<span class="doc-pill' + cls + '">' + esc(level) + '</span>';
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'doc-toast doc-toast--' + (type || 'success');
        el.textContent = message;
        $('docToasts').appendChild(el);
        setTimeout(function () {
            el.remove();
        }, 4000);
    }

    function lockCheck() {
        var open = root.querySelector('.doc-modal.is-open');
        document.body.classList.toggle('doc-lock', !!open);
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
        if (id === 'docViewModal') {
            var frame = m.querySelector('iframe');
            if (frame) {
                frame.src = 'about:blank';
            }
        }
        lockCheck();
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

    function confirmDialog(title, message, label) {
        return new Promise(function (resolve) {
            $('docConfirmTitle').textContent = title;
            $('docConfirmMessage').textContent = message;
            $('docConfirmYes').textContent = label;
            openModal('docConfirmModal');

            function done(result) {
                $('docConfirmYes').onclick = null;
                $('docConfirmNo').onclick = null;
                closeModal('docConfirmModal');
                resolve(result);
            }

            $('docConfirmYes').onclick = function () { done(true); };
            $('docConfirmNo').onclick = function () { done(false); };
        });
    }

    function downloadUrl(id, versionId) {
        var url = ENDPOINT + '?action=download&id=' + encodeURIComponent(id);
        return versionId ? url + '&version_id=' + encodeURIComponent(versionId) : url;
    }

    function startDownload(id, versionId) {
        var a = document.createElement('a');
        a.href = downloadUrl(id, versionId);
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
    }

    /* ---------- Metadata ---------- */

    function loadMeta() {
        return get('meta').then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            var d = res.data;
            state.meta = true;
            state.perms = d.permissions;
            state.limits = d.limits;
            state.categories = d.categories;

            var catOptions = d.categories.map(function (c) {
                return '<option value="' + esc(c.category_id) + '">' + esc(c.category_name) + '</option>';
            }).join('');
            $('docFilterCategory').insertAdjacentHTML('beforeend', catOptions);
            $('docFCategory').insertAdjacentHTML('beforeend', catOptions);

            var accessOptions = d.access_levels.map(function (a) {
                return '<option value="' + esc(a) + '">' + esc(a) + '</option>';
            }).join('');
            $('docFilterAccess').insertAdjacentHTML('beforeend', accessOptions);
            $('docFAccess').insertAdjacentHTML('beforeend', accessOptions);

            $('docUploadBtn').hidden = !d.permissions.upload;
        });
    }

    /* ---------- Listing ---------- */

    function filters() {
        return {
            search: $('docSearch').value.trim(),
            category_id: state.category,
            access_level: $('docFilterAccess').value,
            date_from: $('docDateFrom').value,
            date_to: $('docDateTo').value,
            sort: $('docSort').value,
            archived: state.archived ? '1' : '0',
            page: state.page,
            per_page: state.perPage
        };
    }

    function loadList() {
        var id = ++state.requestId;
        return get('list', filters()).then(function (res) {
            if (id !== state.requestId) {
                return;
            }
            if (!res.success) {
                renderError(res.message);
                return;
            }
            renderList(res.data);
        });
    }

    function renderError(message) {
        var html = '<div class="doc-empty doc-empty--error"><strong>Documents could not be loaded</strong><span>' +
            esc(message) + '</span></div>';
        $('docGrid').innerHTML = html;
        $('docTableBody').innerHTML = '<tr><td colspan="6">' + html + '</td></tr>';
    }

    function emptyHtml() {
        var searching = $('docSearch').value.trim() || state.category || $('docFilterAccess').value ||
            $('docDateFrom').value || $('docDateTo').value;
        var title = state.archived ? 'No archived documents' : 'No documents found';
        var hint = searching
            ? 'Try a different search or clear the filters.'
            : (state.archived
                ? 'Archived documents will appear here.'
                : (state.perms.upload ? 'Use Upload Document to add the first one.' : 'Documents shared with you will appear here.'));
        return '<div class="doc-empty"><strong>' + title + '</strong><span>' + hint + '</span></div>';
    }

    function renderStats(stats) {
        Object.keys(stats).forEach(function (key) {
            var el = $('docStats').querySelector('[data-stat="' + key + '"]');
            if (el) {
                el.textContent = stats[key];
            }
        });
    }

    function renderTabs(counts, total, archivedTotal) {
        var html = '<button type="button" class="doc-tab' + (state.category === '' ? ' is-active' : '') +
            '" data-cat="" role="tab">All Documents <span class="doc-tab__count">' + total + '</span></button>';

        state.categories.forEach(function (c) {
            var active = String(state.category) === String(c.category_id);
            var n = counts[c.category_id] || 0;
            html += '<button type="button" class="doc-tab' + (active ? ' is-active' : '') + '" data-cat="' +
                esc(c.category_id) + '" role="tab">' + esc(c.category_name) +
                ' <span class="doc-tab__count">' + n + '</span></button>';
        });

        if (state.perms.view_archive) {
            html += '<span class="doc-tabs__spacer"></span>' +
                '<button type="button" class="doc-tab" data-archive-toggle="1">' +
                (state.archived ? 'Back to Documents' : 'Archive <span class="doc-tab__count">' + archivedTotal + '</span>') +
                '</button>';
        }
        $('docTabs').innerHTML = html;
    }

    function cardHtml(d) {
        return '<article class="doc-item">' +
            '<div class="doc-item__top">' + badge(d.file_extension) + accessPill(d.access_level) + '</div>' +
            '<button type="button" class="doc-item__title" data-act="open" data-id="' + d.document_id + '">' + esc(d.title) + '</button>' +
            '<p class="doc-item__desc">' + esc(d.description || 'No description.') + '</p>' +
            '<div class="doc-item__meta"><span>' + esc(d.category_name || '') + '</span><span>' + esc(fmtDate(d.created_at)) + '</span></div>' +
            '<div class="doc-item__foot">' +
            '<button type="button" class="doc-btn doc-btn--outline doc-btn--sm" data-act="download" data-id="' + d.document_id + '">' +
            '<i class="fa-solid fa-download"></i><span>Download</span></button>' +
            '<button type="button" class="doc-icon-btn" data-act="menu" data-id="' + d.document_id + '" aria-label="More actions">' +
            '<i class="fa-solid fa-ellipsis-vertical"></i></button>' +
            '</div></article>';
    }

    function rowHtml(d) {
        return '<tr>' +
            '<td data-label="Document"><div class="doc-cell-title">' + badge(d.file_extension) +
            '<button type="button" class="doc-item__title" data-act="open" data-id="' + d.document_id + '">' + esc(d.title) + '</button></div></td>' +
            '<td data-label="Category"><span class="doc-muted">' + esc(d.category_name || '') + '</span></td>' +
            '<td data-label="Access">' + accessPill(d.access_level) + '</td>' +
            '<td data-label="Uploaded By"><span class="doc-muted">' + esc(d.uploader_name || '') + '</span></td>' +
            '<td data-label="Date"><span class="doc-muted">' + esc(fmtDate(d.created_at)) + '</span></td>' +
            '<td class="doc-col-actions"><div class="doc-actions">' +
            '<button type="button" class="doc-btn doc-btn--outline doc-btn--sm" data-act="download" data-id="' + d.document_id + '">' +
            '<i class="fa-solid fa-download"></i><span>Download</span></button>' +
            '<button type="button" class="doc-icon-btn" data-act="menu" data-id="' + d.document_id + '" aria-label="More actions">' +
            '<i class="fa-solid fa-ellipsis-vertical"></i></button>' +
            '</div></td></tr>';
    }

    function renderList(data) {
        state.docs = {};
        data.documents.forEach(function (d) {
            state.docs[d.document_id] = d;
        });
        state.page = data.page;

        renderStats(data.stats);
        renderTabs(data.category_counts, data.category_total, data.archived_total);

        if (!data.documents.length) {
            $('docGrid').innerHTML = emptyHtml();
            $('docTableBody').innerHTML = '<tr><td colspan="6">' + emptyHtml() + '</td></tr>';
        } else {
            $('docGrid').innerHTML = data.documents.map(cardHtml).join('');
            $('docTableBody').innerHTML = data.documents.map(rowHtml).join('');
        }

        $('docPageInfo').textContent = data.total
            ? 'Showing ' + data.from + '-' + data.to + ' of ' + data.total + ' document' + (data.total === 1 ? '' : 's')
            : 'No documents';
        $('docPageLabel').textContent = 'Page ' + data.page + ' of ' + data.total_pages;
        $('docPrev').disabled = data.page <= 1;
        $('docNext').disabled = data.page >= data.total_pages;
    }

    function applyView() {
        $('docGrid').hidden = state.view !== 'grid';
        $('docTableCard').hidden = state.view !== 'table';
        root.querySelectorAll('[data-view]').forEach(function (btn) {
            btn.classList.toggle('is-active', btn.dataset.view === state.view);
        });
    }

    function reload(resetPage) {
        if (resetPage) {
            state.page = 1;
        }
        return loadList();
    }

    /* ---------- Row menu ---------- */

    function closeMenu() {
        $('docMenu').hidden = true;
        $('docMenu').innerHTML = '';
    }

    function openMenu(button, doc) {
        var items = doc.actions.filter(function (a) {
            return ACTION_LABELS[a];
        });
        if (!items.length) {
            return;
        }
        $('docMenu').innerHTML = items.map(function (a) {
            return '<button type="button" class="doc-menu__item" role="menuitem" data-menu-act="' + a +
                '" data-id="' + doc.document_id + '"><i class="fa-solid ' + ACTION_LABELS[a][0] + '"></i><span>' +
                ACTION_LABELS[a][1] + '</span></button>';
        }).join('');

        var menu = $('docMenu');
        menu.hidden = false;
        var rect = button.getBoundingClientRect();
        var width = menu.offsetWidth;
        var height = menu.offsetHeight;
        var left = Math.min(Math.max(8, rect.right - width), window.innerWidth - width - 8);
        var top = rect.bottom + 6;
        if (top + height > window.innerHeight - 8) {
            top = Math.max(8, rect.top - height - 6);
        }
        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
    }

    /* ---------- Details modal ---------- */

    function previewHtml(doc, autoLoad) {
        if (!doc.can_preview) {
            return '<div class="doc-preview__note"><span>Preview is not available for ' +
                esc(String(doc.file_extension).toUpperCase()) + ' files. Download the file to open it.</span></div>';
        }
        if (autoLoad) {
            return '<iframe title="Document preview" src="' + ENDPOINT + '?action=preview&id=' + encodeURIComponent(doc.document_id) + '"></iframe>';
        }
        return '<div class="doc-preview__note"><span>Load the preview to view this document in the browser.</span>' +
            '<button type="button" class="doc-btn doc-btn--outline doc-btn--sm" data-act="loadpreview">Show preview</button></div>';
    }

    function versionsHtml(doc, versions) {
        var html = '<li class="doc-version doc-version--current"><div class="doc-version__text">' +
            '<strong>Version ' + doc.version_number + ' (current)</strong>' +
            '<span>' + esc(doc.original_file_name) + '</span>' +
            '<span class="doc-version__meta">' + fmtSize(doc.file_size) + ' - Updated ' + esc(fmtDate(doc.updated_at)) + '</span>' +
            '</div></li>';

        versions.forEach(function (v) {
            html += '<li class="doc-version"><div class="doc-version__text">' +
                '<strong>Version ' + v.version_number + '</strong>' +
                '<span>' + esc(v.original_file_name) + '</span>' +
                '<span class="doc-version__meta">' + fmtSize(v.file_size) + ' - Replaced by ' + esc(v.uploader_name) +
                ' on ' + esc(fmtDate(v.created_at)) + '</span>' +
                (v.change_notes ? '<span class="doc-version__meta">Notes: ' + esc(v.change_notes) + '</span>' : '') +
                '</div>' +
                '<button type="button" class="doc-btn doc-btn--outline doc-btn--sm" data-act="dlversion" data-id="' +
                doc.document_id + '" data-version="' + v.version_id + '"><i class="fa-solid fa-download"></i><span>Download</span></button>' +
                '</li>';
        });
        return '<ul class="doc-versions">' + html + '</ul>';
    }

    function openDetails(id, autoPreview, scrollToVersions) {
        get('get', { id: id }).then(function (res) {
            if (!res.success) {
                toast(res.message, 'error');
                return;
            }
            var doc = res.data.document;
            state.openDoc = doc;

            $('docViewTitle').textContent = 'Document Details';
            $('docViewBody').innerHTML =
                '<div class="doc-detail__head">' + '<div>' + badge(doc.file_extension) + '</div>' +
                '<h3 class="doc-detail__title">' + esc(doc.title) + '</h3>' +
                (doc.description ? '<p class="doc-text">' + esc(doc.description) + '</p>' : '') + '</div>' +
                '<div class="doc-info">' +
                infoItem('Category', esc(doc.category_name || '')) +
                infoItem('Access Level', accessPill(doc.access_level)) +
                infoItem('Uploaded By', esc(doc.uploader_name || '')) +
                infoItem('Date Uploaded', esc(fmtDate(doc.created_at))) +
                infoItem('File', esc(doc.original_file_name) + ' (' + fmtSize(doc.file_size) + ')') +
                infoItem('Status', esc(doc.status) + (doc.archived_at ? ' since ' + esc(fmtDate(doc.archived_at)) : '')) +
                '</div>' +
                '<h3 class="doc-section-title">Preview</h3>' +
                '<div class="doc-preview" id="docPreviewBox">' + previewHtml(doc, !!autoPreview) + '</div>' +
                '<h3 class="doc-section-title" id="docVersionsTitle">Version History</h3>' +
                versionsHtml(doc, res.data.versions);

            $('docViewEdit').hidden = doc.actions.indexOf('edit') === -1;
            openModal('docViewModal');

            if (scrollToVersions) {
                $('docVersionsTitle').scrollIntoView({ block: 'start' });
            } else {
                $('docViewBody').scrollTop = 0;
            }
        });
    }

    function infoItem(label, valueHtml) {
        return '<div class="doc-info__item"><span class="doc-info__label">' + label +
            '</span><span class="doc-info__value">' + valueHtml + '</span></div>';
    }

    /* ---------- Upload / edit form ---------- */

    function clearErrors() {
        $('docForm').querySelectorAll('[data-error-for]').forEach(function (el) {
            el.textContent = '';
        });
        $('docForm').querySelectorAll('.is-invalid').forEach(function (el) {
            el.classList.remove('is-invalid');
        });
    }

    function showErrors(errors) {
        Object.keys(errors || {}).forEach(function (field) {
            var slot = $('docForm').querySelector('[data-error-for="' + field + '"]');
            var input = $('docForm').querySelector('[name="' + field + '"]');
            if (slot) {
                slot.textContent = errors[field];
            }
            if (input) {
                input.classList.add('is-invalid');
            }
        });
    }

    function openForm(doc) {
        state.formDoc = doc || null;
        $('docForm').reset();
        clearErrors();

        var editing = !!doc;
        $('docFormTitle').textContent = editing ? 'Edit Document' : 'Upload Document';
        $('docSubmit').textContent = editing ? 'Save Changes' : 'Upload Document';
        $('docFId').value = editing ? doc.document_id : '';
        $('docFCurrentWrap').hidden = !editing;
        $('docFNotesWrap').hidden = !editing;
        $('docFFileLabel').innerHTML = editing ? 'Replace File' : 'File <span class="doc-req">*</span>';
        $('docFFileHint').textContent = (editing ? 'Optional. The current file is kept as a previous version. ' : '') +
            'Allowed: ' + state.limits.extensions.join(', ').toUpperCase() + '. Up to ' + state.limits.max_label + '.';

        if (editing) {
            $('docFTitle').value = doc.title;
            $('docFDescription').value = doc.description || '';
            $('docFCategory').value = doc.category_id;
            $('docFAccess').value = doc.access_level;
            $('docFCurrent').textContent = doc.original_file_name + ' (' + fmtSize(doc.file_size) + ')';
        }
        openModal('docFormModal');
        $('docFTitle').focus();
    }

    function submitForm(event) {
        event.preventDefault();
        clearErrors();

        var form = $('docForm');
        var editing = !!state.formDoc;
        var errors = {};
        var file = $('docFFile').files[0];

        if (!form.title.value.trim()) {
            errors.title = 'Title is required.';
        }
        if (!form.category_id.value) {
            errors.category_id = 'Category is required.';
        }
        if (!form.access_level.value) {
            errors.access_level = 'Access level is required.';
        }
        if (!editing && !file) {
            errors.file = 'Please choose a file to upload.';
        }
        if (file) {
            var ext = file.name.split('.').pop().toLowerCase();
            if (state.limits.extensions.indexOf(ext) === -1) {
                errors.file = 'Unsupported file type.';
            } else if (state.limits.max_bytes && file.size > state.limits.max_bytes) {
                errors.file = 'The file is too large (' + state.limits.max_label + ' maximum).';
            }
        }
        if (Object.keys(errors).length) {
            showErrors(errors);
            return;
        }

        var button = $('docSubmit');
        button.disabled = true;
        post(editing ? 'update' : 'upload', new FormData(form)).then(function (res) {
            button.disabled = false;
            if (!res.success) {
                showErrors(res.errors);
                toast(res.message, 'error');
                return;
            }
            closeModal('docFormModal');
            toast(res.message, 'success');
            reload(!editing);
        });
    }

    /* ---------- Archive / restore ---------- */

    function archiveFlow(doc, archive) {
        var title = archive ? 'Archive document' : 'Restore document';
        var message = archive
            ? '"' + doc.title + '" will be hidden from the main list. Its files are kept and it can be restored later.'
            : '"' + doc.title + '" will return to the main document list.';

        confirmDialog(title, message, archive ? 'Archive' : 'Restore').then(function (yes) {
            if (!yes) {
                return;
            }
            var fd = new FormData();
            fd.set('document_id', doc.document_id);
            post(archive ? 'archive' : 'restore', fd).then(function (res) {
                toast(res.message, res.success ? 'success' : 'error');
                if (res.success) {
                    closeModal('docViewModal');
                    reload(false);
                }
            });
        });
    }

    /* ---------- Events ---------- */

    function runAction(action, id) {
        var doc = state.docs[id] || (state.openDoc && String(state.openDoc.document_id) === String(id) ? state.openDoc : null);
        if (!doc) {
            return;
        }
        if (action === 'preview') {
            openDetails(id, true, false);
        } else if (action === 'versions') {
            openDetails(id, false, true);
        } else if (action === 'edit') {
            closeModal('docViewModal');
            openForm(doc);
        } else if (action === 'archive') {
            archiveFlow(doc, true);
        } else if (action === 'restore') {
            archiveFlow(doc, false);
        }
    }

    root.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close]');
        if (closer) {
            closeModal(closer.closest('.doc-modal').id);
            return;
        }

        var tab = e.target.closest('.doc-tab');
        if (tab) {
            if (tab.dataset.archiveToggle) {
                state.archived = !state.archived;
                state.category = '';
            } else {
                state.category = tab.dataset.cat;
            }
            $('docFilterCategory').value = state.category;
            reload(true);
            return;
        }

        var viewBtn = e.target.closest('[data-view]');
        if (viewBtn) {
            state.view = viewBtn.dataset.view;
            try {
                window.localStorage.setItem('doc_view', state.view);
            } catch (err) { /* storage unavailable */ }
            applyView();
            return;
        }

        var menuItem = e.target.closest('[data-menu-act]');
        if (menuItem) {
            var menuAction = menuItem.dataset.menuAct;
            var menuId = menuItem.dataset.id;
            closeMenu();
            runAction(menuAction, menuId);
            return;
        }

        var act = e.target.closest('[data-act]');
        if (act) {
            var id = act.dataset.id;
            if (act.dataset.act === 'menu') {
                var doc = state.docs[id];
                var wasOpen = !$('docMenu').hidden && $('docMenu').dataset.owner === id;
                closeMenu();
                if (doc && !wasOpen) {
                    openMenu(act, doc);
                    $('docMenu').dataset.owner = id;
                }
                e.stopPropagation();
                return;
            }
            closeMenu();
            if (act.dataset.act === 'download') {
                startDownload(id);
            } else if (act.dataset.act === 'dlversion') {
                startDownload(id, act.dataset.version);
            } else if (act.dataset.act === 'open') {
                var target = state.docs[id];
                openDetails(id, !!(target && target.can_preview), false);
            } else if (act.dataset.act === 'loadpreview' && state.openDoc) {
                $('docPreviewBox').innerHTML = previewHtml(state.openDoc, true);
            }
        }
    });

    document.addEventListener('click', function (e) {
        if (!$('docMenu').hidden && !e.target.closest('#docMenu') && !e.target.closest('[data-act="menu"]')) {
            closeMenu();
        }
    }, { signal: abort.signal });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        closeMenu();
        var open = root.querySelectorAll('.doc-modal.is-open');
        if (open.length) {
            closeModal(open[open.length - 1].id);
        }
    }, { signal: abort.signal });

    window.addEventListener('scroll', closeMenu, { signal: abort.signal, passive: true, capture: true });

    $('docUploadBtn').addEventListener('click', function () {
        openForm(null);
    });

    $('docForm').addEventListener('submit', submitForm);

    $('docViewEdit').addEventListener('click', function () {
        if (state.openDoc) {
            var doc = state.openDoc;
            closeModal('docViewModal');
            openForm(doc);
        }
    });

    $('docViewDownload').addEventListener('click', function () {
        if (state.openDoc) {
            startDownload(state.openDoc.document_id);
        }
    });

    $('docPrev').addEventListener('click', function () {
        state.page = Math.max(1, state.page - 1);
        loadList();
    });

    $('docNext').addEventListener('click', function () {
        state.page += 1;
        loadList();
    });

    var searchTimer = null;
    $('docSearch').addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            reload(true);
        }, 300);
    });

    ['docFilterAccess', 'docDateFrom', 'docDateTo', 'docSort'].forEach(function (id) {
        $(id).addEventListener('change', function () {
            reload(true);
        });
    });

    $('docFilterCategory').addEventListener('change', function () {
        state.category = this.value;
        reload(true);
    });

    /* ---------- Start ---------- */

    applyView();
    $('docGrid').innerHTML = '<div class="doc-empty"><span>Loading documents...</span></div>';
    loadMeta().then(function () {
        return loadList();
    });
})();