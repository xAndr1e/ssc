/**
 * js/dashboard.js
 * Dashboard: loads the overview for the signed-in role and renders the welcome block, summary
 * cards, quick actions and sections.
 *
 * All data comes from controllers/DashboardController.php. The browser never decides what a user
 * may see: it only shows what the server returns. Every value is placed on the page with
 * textContent, never as HTML.
 */
(function () {
    'use strict';

    var root = document.getElementById('dshRoot');
    if (!root) {
        return;
    }

    var ENDPOINT = root.dataset.endpoint;
    var CSRF = root.dataset.csrf || '';

    var ref = {};
    [
        'Title', 'Subtitle', 'Meta', 'Error', 'Notice', 'Cards', 'Quick', 'QuickList', 'Sections'
    ].forEach(function (name) {
        ref[name] = document.getElementById('dsh' + name);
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

    function number(value) {
        return Number(value).toLocaleString();
    }

    /* The server builds links like portal.php?page=tasks. Anything else is ignored. */
    function safeHref(href) {
        return typeof href === 'string' && /^portal\.php\?page=[a-z0-9-]+$/.test(href) ? href : null;
    }

    /* ------------------------------------------------------------------
     * Server request
     * ---------------------------------------------------------------- */

    function load() {
        var url = new URL(ENDPOINT, window.location.href);
        url.searchParams.set('action', 'overview');

        return fetch(url.toString(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': CSRF }
        }).then(function (res) {
            return res.json().then(function (json) {
                if (!json.success) {
                    throw new Error(json.message || 'The dashboard could not be loaded.');
                }
                return json.data;
            }, function () {
                throw new Error('The server sent an unexpected response.');
            });
        });
    }

    /* ------------------------------------------------------------------
     * Rendering
     * ---------------------------------------------------------------- */

    function showSkeleton() {
        clear(ref.Cards);
        for (var i = 0; i < 4; i++) {
            ref.Cards.append(el('div', { 'class': 'dsh-skeleton', 'aria-hidden': 'true' }));
        }
    }

    function renderWelcome(w) {
        ref.Title.textContent = w.greeting + (w.name ? ', ' + w.name : '');

        var parts = [w.role_label];
        if (w.position) {
            parts.push(w.position);
        }
        ref.Subtitle.textContent = parts.join(' – ');

        clear(ref.Meta);
        var rows = [];
        if (w.term) {
            rows.push(['Academic term', w.term_range ? w.term + ' (' + w.term_range + ')' : w.term]);
        }
        if (w.date) {
            rows.push(['Today', w.date]);
        }
        rows.forEach(function (r) {
            ref.Meta.append(
                el('div', { 'class': 'dsh-meta-row' },
                    el('dt', { text: r[0] }),
                    el('dd', { text: r[1] })
                )
            );
        });
    }

    function renderCards(cards) {
        clear(ref.Cards);

        cards.forEach(function (c) {
            var href = safeHref(c.href);
            var body = el('div', { 'class': 'dsh-card-body' },
                el('span', { 'class': 'dsh-card-value', text: c.value === null ? '—' : number(c.value) }),
                el('span', { 'class': 'dsh-card-label', text: c.label }),
                c.sub ? el('span', { 'class': 'dsh-card-sub', text: c.sub }) : null
            );
            var inner = [el('span', { 'class': 'dsh-card-icon' }, icon(c.icon)), body];

            ref.Cards.append(href
                ? el('a', { 'class': 'dsh-card', href: href }, inner)
                : el('div', { 'class': 'dsh-card' }, inner));
        });
    }

    function renderQuick(actions) {
        clear(ref.QuickList);

        actions.forEach(function (a) {
            var href = safeHref(a.href);
            if (href) {
                ref.QuickList.append(el('a', { 'class': 'dsh-quick-link', href: href }, icon(a.icon), el('span', { text: a.label })));
            }
        });
        show(ref.Quick, ref.QuickList.children.length > 0);
    }

    function badge(b) {
        return b ? el('span', { 'class': 'dsh-badge dsh-badge-' + b.tone, text: b.text }) : null;
    }

    function listBody(section) {
        if (!section.items.length) {
            return el('p', { 'class': 'dsh-empty', text: section.empty });
        }

        var list = el('ul', { 'class': 'dsh-list' });
        section.items.forEach(function (item) {
            list.append(
                el('li', { 'class': 'dsh-item' },
                    el('div', { 'class': 'dsh-item-body' },
                        el('p', { 'class': 'dsh-item-title', text: item.title }),
                        item.text ? el('p', { 'class': 'dsh-item-text', text: item.text }) : null,
                        item.meta && item.meta.length ? el('p', { 'class': 'dsh-item-meta', text: item.meta.join(' | ') }) : null
                    ),
                    badge(item.badge)
                )
            );
        });
        return list;
    }

    function breakdownBody(section) {
        if (!section.total) {
            return el('p', { 'class': 'dsh-empty', text: section.empty });
        }

        var rows = el('ul', { 'class': 'dsh-rows' });
        section.rows.forEach(function (r) {
            rows.append(
                el('li', { 'class': 'dsh-row' },
                    el('span', { text: r.label }),
                    el('span', { 'class': 'dsh-row-value', text: number(r.value) })
                )
            );
        });

        var wrap = el('div', { 'class': 'dsh-section' },
            el('p', { 'class': 'dsh-total', text: number(section.total) + (section.total === 1 ? ' record in total' : ' records in total') }),
            rows
        );

        if (section.meter) {
            var fill = el('span', { 'class': 'dsh-meter-fill' });
            fill.style.width = Math.max(0, Math.min(100, section.meter.percent)) + '%';
            wrap.append(
                el('div', null,
                    el('div', { 'class': 'dsh-meter-head' },
                        el('span', { text: section.meter.label }),
                        el('span', { text: section.meter.percent + '%' })
                    ),
                    el('div', {
                        'class': 'dsh-meter',
                        role: 'progressbar',
                        'aria-label': section.meter.label,
                        'aria-valuemin': '0',
                        'aria-valuemax': '100',
                        'aria-valuenow': String(section.meter.percent)
                    }, fill)
                )
            );
        }
        if (section.note) {
            wrap.append(el('p', { 'class': 'dsh-note', text: section.note }));
        }
        return wrap;
    }

    function renderSection(section) {
        var href = safeHref(section.href);
        var body;

        if (section.unavailable) {
            body = el('p', { 'class': 'dsh-empty', text: 'This section is not available right now.' });
        } else if (section.kind === 'breakdown') {
            body = breakdownBody(section);
        } else {
            body = listBody(section);
        }

        return el('section', { 'class': 'dsh-section dsh-panel' + (section.wide ? ' dsh-section-wide' : '') },
            el('div', { 'class': 'dsh-section-head' },
                el('h2', { 'class': 'dsh-panel-title', text: section.title }),
                href ? el('a', { 'class': 'dsh-section-link', href: href, text: 'View all' }) : null
            ),
            body
        );
    }

    function render(data) {
        renderWelcome(data.welcome);

        ref.Notice.textContent = data.notice || '';
        show(ref.Notice, !!data.notice);

        renderCards(data.cards);
        renderQuick(data.quick_actions);

        clear(ref.Sections);
        data.sections.forEach(function (s) {
            ref.Sections.append(renderSection(s));
        });
    }

    /* ------------------------------------------------------------------
     * Start-up
     * ---------------------------------------------------------------- */

    showSkeleton();

    load().then(render).catch(function (err) {
        clear(ref.Cards);
        ref.Subtitle.textContent = '';
        ref.Error.textContent = err.message;
        show(ref.Error, true);
    });
}());