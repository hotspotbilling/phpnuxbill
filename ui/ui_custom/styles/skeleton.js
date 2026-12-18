/**
 * Atomic swap helper shared by the skeleton tables in this file.
 * Builds happen off-screen in DocumentFragments; all containers are
 * replaced inside a single requestAnimationFrame so sections appear
 * together instead of painting row by row, followed by the subtle
 * .fade-in-batch cross-fade (CSS, transform/opacity only).
 */
(function () {
    'use strict';
    function commitAtomically(pairs) {
        requestAnimationFrame(function () {
            pairs.forEach(function (pair) {
                if (!pair.container) { return; }
                if (pair.container.replaceChildren) {
                    pair.container.replaceChildren(pair.fragment);
                } else {
                    pair.container.textContent = '';
                    pair.container.appendChild(pair.fragment);
                }
                pair.container.classList.add('fade-in-batch');
            });
            // Rows built by this file contain icon-font icons, which
            // render immediately (no conversion pass needed).
            setTimeout(function () {
                pairs.forEach(function (pair) {
                    if (pair.container) { pair.container.classList.remove('fade-in-batch'); }
                });
            }, 200);
        });
    }
    window.NuxSkeleton = { commitAtomically: commitAtomically };
})();

/**
 * Skeleton-screen data table loader (ui_custom layer, vanilla JS).
 *
 * Pattern (reusable for Dashboard / Recharge / any admin list):
 *   1. Server renders the page shell immediately: filters, table head,
 *      pagination frame, and 10 skeleton rows (see customers/list.tpl).
 *   2. This script fetches rows from a JSON endpoint (see the
 *      `customers/list-json` case in system/controllers/customers.php)
 *      using fetch + AbortController, swaps skeletons for real rows built
 *      exclusively with createElement/textContent (no innerHTML injection
 *      of user data), and renders pagination from the JSON metadata.
 *   3. Rapid typing/pagination aborts stale requests; a request taking
 *      longer than TIMEOUT_MS shows an inline retry instead of spinning.
 *
 * Required markup: a <tbody id="nux-customer-rows" data-endpoint="..."
 * data-view-base="..." data-edit-base="..." data-sync-base="..."
 * data-recharge-base="..." data-token="..." data-per-page="30"
 * data-label-recharge="Recharge" data-initial-search="" ...>.
 * Optional controls (bound when present): #site-search form with
 * #search, #filter, #order, #orderby, #per_page, #nux-pagination.
 */
(function () {
    'use strict';

    var TIMEOUT_MS = 8000;
    var DEBOUNCE_MS = 250;
    var SKELETON_ROWS = 10;

    var tbody = document.getElementById('nux-customer-rows');
    if (!tbody || !window.fetch) {
        return;
    }

    var ds = tbody.dataset;
    var state = {
        page: 1,
        perPage: parseInt(ds.perPage || '30', 10) || 30,
        search: ds.initialSearch || '',
        filter: ds.initialFilter || 'Active',
        order: ds.initialOrder || 'username',
        orderby: ds.initialOrderby || 'asc'
    };

    var currentController = null;
    var currentTimeout = null;
    var requestSeq = 0;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function bar(width, pill) {
        var b = el('span', 'sk-bar' + (pill ? ' sk-pill' : ''));
        if (width) { b.style.width = width; }
        b.setAttribute('aria-hidden', 'true');
        return b;
    }

    function skeletonRow() {
        var tr = el('tr', 'sk-row');
        tr.setAttribute('aria-hidden', 'true');

        var widths = ['16px', null, '62%', '52%', null, '66%', null, '58%', '72%', null];
        for (var i = 0; i < 10; i++) {
            var td = el('td');
            if (i === 0) {
                td.appendChild(bar(widths[i]));
            } else if (i === 1) {
                var flex = el('div', 'sk-cell-flex');
                var avatar = el('span', 'sk-bar sk-circle');
                avatar.setAttribute('aria-hidden', 'true');
                var lines = el('span', 'sk-lines');
                lines.appendChild(bar('68%'));
                lines.appendChild(bar('44%'));
                flex.appendChild(avatar);
                flex.appendChild(lines);
                td.appendChild(flex);
            } else if (i === 4) {
                var icons = el('div', 'sk-icons');
                icons.appendChild(bar(null));
                icons.appendChild(bar(null));
                icons.appendChild(bar(null));
                td.appendChild(icons);
            } else if (i === 9) {
                td.style.textAlign = 'right';
                var bars = el('div', 'sk-icons');
                bars.style.justifyContent = 'flex-end';
                bars.appendChild(bar('30px'));
                bars.appendChild(bar('30px'));
                bars.appendChild(bar('30px'));
                bars.appendChild(bar('64px'));
                td.appendChild(bars);
            } else {
                td.appendChild(bar(widths[i], i === 5 || i === 7));
            }
            tr.appendChild(td);
        }
        return tr;
    }

    function showSkeletons() {
        var fragment = document.createDocumentFragment();
        for (var i = 0; i < SKELETON_ROWS; i++) {
            fragment.appendChild(skeletonRow());
        }
        if (tbody.replaceChildren) {
            tbody.replaceChildren(fragment);
        } else {
            tbody.textContent = '';
            tbody.appendChild(fragment);
        }
        showPaginationSkeleton();
    }

    function showPaginationSkeleton() {
        var pager = document.getElementById('nux-pagination');
        if (!pager) { return; }
        pager.textContent = '';
        var ph = bar('220px');
        ph.style.height = '28px';
        pager.appendChild(ph);
    }

    function showRetry() {
        tbody.textContent = '';
        var tr = el('tr');
        var td = el('td');
        td.colSpan = 10;
        var note = el('span', 'sk-note');
        note.appendChild(el('span', null, 'Could not load customers.'));
        var btn = el('button', null, 'Retry');
        btn.type = 'button';
        btn.addEventListener('click', function () {
            load(state.page);
        });
        note.appendChild(btn);
        td.appendChild(note);
        tr.appendChild(td);
        tbody.appendChild(tr);
    }

    function iconLink(href, cls, title) {
        var a = el('a', 'btn btn-default btn-xs');
        a.href = href;
        if (title) { a.title = title; }
        var i = el('i', cls);
        a.appendChild(i);
        return a;
    }

    function buildRow(r) {
        var frag = document.createDocumentFragment();
        var tr = el('tr');

        // Select checkbox
        var tdCheck = el('td');
        var check = document.createElement('input');
        check.type = 'checkbox';
        check.name = 'customer_ids[]';
        check.value = String(r.id);
        check.setAttribute('aria-label', r.username || '');
        tdCheck.appendChild(check);
        tr.appendChild(tdCheck);

        // Expand toggle (mobile only via CSS)
        var tdExpand = el('td', 'nux-col-expand');
        var expandBtn = el('button', 'nux-expand-btn');
        expandBtn.type = 'button';
        expandBtn.setAttribute('aria-expanded', 'false');
        expandBtn.setAttribute('aria-label', 'Show details');
        expandBtn.title = 'Show details';
        expandBtn.appendChild(el('i', 'ph-bold ph-caret-right'));
        tdExpand.appendChild(expandBtn);
        tr.appendChild(tdExpand);

        // Customer (avatar + username + fullname)
        var tdCust = el('td');
        var link = el('a');
        link.href = (ds.viewBase || '#') + r.id;
        link.style.display = 'flex';
        link.style.alignItems = 'center';
        link.style.gap = '10px';
        link.style.textDecoration = 'none';
        if (r.photo_url) {
            var img = document.createElement('img');
            img.src = r.photo_url;
            img.alt = '';
            img.width = 28;
            img.height = 28;
            img.style.borderRadius = '50%';
            img.style.objectFit = 'cover';
            img.style.flex = '0 0 auto';
            img.addEventListener('error', function () {
                var fallback = el('span', null, (r.username || '?').charAt(0).toUpperCase());
                fallback.style.display = 'inline-flex';
                fallback.style.alignItems = 'center';
                fallback.style.justifyContent = 'center';
                fallback.style.width = '28px';
                fallback.style.height = '28px';
                fallback.style.borderRadius = '50%';
                fallback.style.background = 'var(--surface-2)';
                fallback.style.border = '1px solid var(--border)';
                fallback.style.color = 'var(--text-2)';
                fallback.style.fontSize = '11px';
                fallback.style.fontWeight = '600';
                fallback.style.flex = '0 0 auto';
                if (img.parentNode) { img.parentNode.replaceChild(fallback, img); }
            });
            link.appendChild(img);
        }
        var nameWrap = el('span');
        nameWrap.style.minWidth = '0';
        var uname = el('span', null, r.username || '');
        uname.style.display = 'block';
        uname.style.fontWeight = '600';
        uname.style.color = 'var(--text)';
        uname.style.lineHeight = '1.3';
        nameWrap.appendChild(uname);
        if (r.fullname) {
            var fname = el('span', 'nux-cell-sub', r.fullname);
            fname.style.whiteSpace = 'nowrap';
            fname.style.overflow = 'hidden';
            fname.style.textOverflow = 'ellipsis';
            fname.style.maxWidth = '220px';
            nameWrap.appendChild(fname);
        }
        link.appendChild(nameWrap);
        tdCust.appendChild(link);
        tr.appendChild(tdCust);

        // Desktop detail columns (hidden on mobile via .nux-col-detail)
        tr.appendChild(el('td', 'nux-col-detail', r.account_type || ''));
        tr.appendChild(el('td', 'nux-col-detail', r.balance_formatted || ''));

        var tdContactCol = el('td', 'nux-col-detail');
        var contactColDiv = el('div');
        contactColDiv.style.display = 'flex';
        contactColDiv.style.gap = '4px';
        if (r.phonenumber) { contactColDiv.appendChild(iconLink('tel:' + r.phonenumber, 'ph-bold ph-phone', r.phonenumber)); }
        if (r.email) { contactColDiv.appendChild(iconLink('mailto:' + r.email, 'ph-bold ph-envelope', r.email)); }
        if (r.coordinates) {
            var mapCol = iconLink('https://www.google.com/maps/dir//' + r.coordinates, 'ph-bold ph-map-pin', r.coordinates);
            mapCol.target = '_blank';
            mapCol.rel = 'noopener';
            contactColDiv.appendChild(mapCol);
        }
        tdContactCol.appendChild(contactColDiv);
        tr.appendChild(tdContactCol);

        var tdPlansCol = el('td', 'nux-col-detail');
        (r.plans || []).forEach(function (plan, idx) {
            if (idx > 0) { tdPlansCol.appendChild(document.createElement('br')); }
            var labelCol = el('span', plan.status === 'on' ? 'label label-primary m-1' : 'label label-danger m-1', plan.namebp || '');
            labelCol.title = 'Expired ' + (plan.expired_formatted || '');
            if (plan.status === 'on') {
                labelCol.appendChild(document.createTextNode(' '));
                var dotCol = el('span', null, '\u2022');
                if (plan.online === true) { dotCol.style.color = 'green'; dotCol.title = 'online'; }
                else if (plan.online === false) { dotCol.style.color = 'yellow'; dotCol.title = 'offline'; }
                else { dotCol.style.color = 'var(--text-3)'; dotCol.title = 'status unknown (cached)'; }
                labelCol.appendChild(dotCol);
            }
            tdPlansCol.appendChild(labelCol);
        });
        tr.appendChild(tdPlansCol);

        var tdServiceCol = el('td', 'nux-col-detail', r.service_type || '');
        if (r.pppoe_username) {
            var subCol = r.pppoe_username + (r.pppoe_ip ? ':' + r.pppoe_ip : '');
            tdServiceCol.appendChild(el('span', 'nux-cell-sub', subCol));
        }
        tr.appendChild(tdServiceCol);

        // Status pill
        var tdStatus = el('td');
        var pillCls = r.status === 'Active' ? 'pill pill-success' : (r.status === 'Inactive' ? 'pill pill-warning' : 'pill');
        tdStatus.appendChild(el('span', pillCls, r.status_label || r.status || ''));
        tr.appendChild(tdStatus);

        tr.appendChild(el('td', 'nux-col-detail nux-cell-created', r.created_formatted || ''));

        // Manage actions (single shadcn-style action menu)
        var tdManage = el('td', 'text-center');
        tdManage.style.whiteSpace = 'nowrap';
        var wrap = el('div', 'dropdown nux-row-actions');
        wrap.style.display = 'inline-block';

        var trigger = el('button', 'btn btn-default btn-xs dropdown-toggle');
        trigger.type = 'button';
        trigger.setAttribute('data-toggle', 'dropdown');
        trigger.setAttribute('aria-haspopup', 'true');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.setAttribute('aria-label', 'Actions');
        trigger.title = 'Actions';
        trigger.appendChild(el('i', 'ph-bold ph-dots-three'));

        var menu = el('ul', 'dropdown-menu dropdown-menu-right');
        function menuItem(href, iconCls, label, isPrimary) {
            var li = el('li');
            var a = el('a');
            a.href = href;
            a.appendChild(el('i', iconCls));
            a.appendChild(document.createTextNode(' ' + label));
            if (isPrimary) {
                a.style.color = 'var(--blue)';
                a.style.fontWeight = '550';
            }
            li.appendChild(a);
            return li;
        }
        menu.appendChild(menuItem((ds.viewBase || '#') + r.id, 'ph-bold ph-eye', 'View'));
        menu.appendChild(menuItem((ds.editBase || '#') + r.id + '&token=' + (ds.token || ''), 'ph-bold ph-pencil-simple', 'Edit'));
        menu.appendChild(menuItem((ds.syncBase || '#') + r.id + '&token=' + (ds.token || ''), 'ph-bold ph-arrows-clockwise', 'Sync'));
        menu.appendChild(el('li', 'divider'));
        menu.appendChild(menuItem((ds.rechargeBase || '#') + r.id + '&token=' + (ds.token || ''), 'ph-bold ph-lightning', ds.labelRecharge || 'Recharge', true));

        trigger.addEventListener('click', function () {
            window.requestAnimationFrame(function () {
                if (!wrap.classList.contains('open')) { return; }
                var rect = trigger.getBoundingClientRect();
                menu.style.position = 'fixed';
                menu.style.left = 'auto';
                menu.style.right = Math.max(8, window.innerWidth - rect.right) + 'px';
                var menuH = menu.offsetHeight || 160;
                if (rect.bottom + menuH + 8 > window.innerHeight && rect.top > menuH + 8) {
                    menu.style.top = (rect.top - menuH - 4) + 'px';
                } else {
                    menu.style.top = (rect.bottom + 4) + 'px';
                }
            });
        });

        wrap.appendChild(trigger);
        wrap.appendChild(menu);
        tdManage.appendChild(wrap);
        tr.appendChild(tdManage);

        // Expandable detail row (mobile only: 5 visible columns)
        var detailTr = el('tr', 'nux-detail-row');
        detailTr.hidden = true;
        var detailTd = el('td');
        detailTd.colSpan = 5;
        var grid = el('div', 'nux-detail-grid');

        function detailItem(labelText, contentNodeOrText) {
            var item = el('div', 'nux-detail-item');
            item.appendChild(el('span', 'nux-detail-label', labelText));
            var val = el('div', 'nux-detail-value');
            if (typeof contentNodeOrText === 'string') {
                val.textContent = contentNodeOrText || '\u2014';
            } else if (contentNodeOrText) {
                val.appendChild(contentNodeOrText);
            } else {
                val.textContent = '\u2014';
            }
            item.appendChild(val);
            return item;
        }

        grid.appendChild(detailItem('Account Type', r.account_type || '\u2014'));
        grid.appendChild(detailItem('Balance', r.balance_formatted || '\u2014'));

        // Contact
        var contactDiv = el('div');
        contactDiv.style.display = 'flex';
        contactDiv.style.flexWrap = 'wrap';
        contactDiv.style.gap = '6px';
        if (r.phonenumber) { contactDiv.appendChild(iconLink('tel:' + r.phonenumber, 'ph-bold ph-phone', r.phonenumber)); }
        if (r.email) { contactDiv.appendChild(iconLink('mailto:' + r.email, 'ph-bold ph-envelope', r.email)); }
        if (r.coordinates) {
            var map = iconLink('https://www.google.com/maps/dir//' + r.coordinates, 'ph-bold ph-map-pin', r.coordinates);
            map.target = '_blank';
            map.rel = 'noopener';
            contactDiv.appendChild(map);
        }
        grid.appendChild(detailItem('Contact', contactDiv.childNodes.length ? contactDiv : '\u2014'));

        // Package
        var plansDiv = el('div');
        plansDiv.style.display = 'flex';
        plansDiv.style.flexWrap = 'wrap';
        plansDiv.style.gap = '4px';
        (r.plans || []).forEach(function (plan) {
            var label = el('span', plan.status === 'on' ? 'label label-primary' : 'label label-danger', plan.namebp || '');
            label.title = 'Expired ' + (plan.expired_formatted || '');
            if (plan.status === 'on') {
                label.appendChild(document.createTextNode(' '));
                var dot = el('span', null, '\u2022');
                if (plan.online === true) { dot.style.color = 'green'; dot.title = 'online'; }
                else if (plan.online === false) { dot.style.color = 'yellow'; dot.title = 'offline'; }
                else { dot.style.color = 'var(--text-3)'; dot.title = 'status unknown (cached)'; }
                label.appendChild(dot);
            }
            plansDiv.appendChild(label);
        });
        grid.appendChild(detailItem('Package', plansDiv.childNodes.length ? plansDiv : '\u2014'));

        // Service Type
        var svcWrap = el('div');
        svcWrap.appendChild(document.createTextNode(r.service_type || '\u2014'));
        if (r.pppoe_username) {
            var sub = r.pppoe_username + (r.pppoe_ip ? ':' + r.pppoe_ip : '');
            svcWrap.appendChild(el('span', 'nux-cell-sub', sub));
        }
        grid.appendChild(detailItem('Service Type', svcWrap));

        // Created On
        grid.appendChild(detailItem('Created On', r.created_formatted || '\u2014'));

        detailTd.appendChild(grid);
        detailTr.appendChild(detailTd);

        expandBtn.addEventListener('click', function () {
            var open = detailTr.hidden;
            detailTr.hidden = !open;
            expandBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            expandBtn.classList.toggle('is-open', open);
        });

        frag.appendChild(tr);
        frag.appendChild(detailTr);
        return frag;
    }

    function emptyRow() {
        var tr = el('tr');
        var td = el('td');
        td.colSpan = 11;
        var wrap = el('div', 'nux-empty');
        var icon = el('i', 'ph-bold ph-user-plus');
        wrap.appendChild(icon);
        wrap.appendChild(el('strong', null, 'No customers found'));
        wrap.appendChild(el('span', null, 'Try a different status filter or add your first customer.'));
        td.appendChild(wrap);
        tr.appendChild(td);
        return tr;
    }

    function pageItem(label, page, active, disabled) {
        var li = el('li', (active ? 'active' : '') + (disabled ? ' disabled' : ''));
        var btn = el('button', null, label);
        btn.type = 'button';
        btn.disabled = !!disabled;
        if (!disabled && !active) {
            btn.addEventListener('click', function () { load(page); });
        }
        li.appendChild(btn);
        return li;
    }

    function buildPaginationFragment(p) {
        var fragment = document.createDocumentFragment();
        if (!p || !p.pages || p.pages < 1) { return fragment; }
        var ul = el('ul', 'pagination');
        ul.appendChild(pageItem('Prev', Math.max(1, p.page - 1), false, p.page <= 1));
        var pages = [];
        for (var i = 1; i <= p.pages; i++) {
            if (p.pages <= 9 || i === 1 || i === p.pages || Math.abs(i - p.page) <= 2) {
                pages.push(i);
            }
        }
        var last = 0;
        pages.forEach(function (pg) {
            if (pg - last > 1) {
                ul.appendChild(pageItem('...', pg, false, true));
            }
            ul.appendChild(pageItem(String(pg), pg, pg === p.page, false));
            last = pg;
        });
        ul.appendChild(pageItem('Next', Math.min(p.pages, p.page + 1), false, p.page >= p.pages));
        fragment.appendChild(ul);
        return fragment;
    }

    function syncUrl() {
        try {
            var u = new URL(window.location.href);
            u.searchParams.set('page', String(state.page));
            u.searchParams.set('per_page', String(state.perPage));
            if (state.search) { u.searchParams.set('search', state.search); } else { u.searchParams.delete('search'); }
            u.searchParams.set('filter', state.filter);
            u.searchParams.set('order', state.order);
            u.searchParams.set('orderby', state.orderby);
            window.history.replaceState(null, '', u.toString());
        } catch (e) { /* older browsers: URL bar sync is best-effort */ }
    }

    function load(page) {
        state.page = Math.max(1, parseInt(page, 10) || 1);
        var seq = ++requestSeq;
        if (currentController) { currentController.abort(); }
        if (currentTimeout) { clearTimeout(currentTimeout); }
        var controller = new AbortController();
        currentController = controller;
        var timedOut = false;
        currentTimeout = setTimeout(function () {
            timedOut = true;
            controller.abort();
        }, TIMEOUT_MS);

        showSkeletons();

        var params = new URLSearchParams({
            page: String(state.page),
            per_page: String(state.perPage),
            search: state.search,
            filter: state.filter,
            order: state.order,
            orderby: state.orderby
        });
        var url = (ds.endpoint || '') + '&' + params.toString();

        var fetchPromise = fetch(url, {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal
        }).then(function (resp) {
            if (!resp.ok) { throw new Error('HTTP ' + resp.status); }
            return resp.json();
        });

        // Await the view's data together (rows + bundled plan/status state
        // arrive in one payload), build the complete DOM off-screen, then
        // commit rows + pagination in a single frame.
        Promise.all([fetchPromise]).then(function (results) {
            if (seq !== requestSeq) { return; }
            clearTimeout(currentTimeout);
            var data = results[0];
            var rowsFragment = document.createDocumentFragment();
            if (!data.rows || !data.rows.length) {
                rowsFragment.appendChild(emptyRow());
            } else {
                data.rows.forEach(function (r) { rowsFragment.appendChild(buildRow(r)); });
            }
            var pager = document.getElementById('nux-pagination');
            var pairs = [{ container: tbody, fragment: rowsFragment }];
            if (pager && data.pagination) {
                pairs.push({ container: pager, fragment: buildPaginationFragment(data.pagination) });
            }
            if (data.pagination) {
                state.page = data.pagination.page;
            }
            if (window.NuxSkeleton) {
                window.NuxSkeleton.commitAtomically(pairs);
            } else {
                pairs.forEach(function (pair) { pair.container.replaceChildren(pair.fragment); });
            }
            syncUrl();
        }).catch(function (err) {
            if (seq !== requestSeq) { return; } // stale request aborted by newer one
            clearTimeout(currentTimeout);
            if (err && err.name === 'AbortError' && !timedOut) { return; }
            showRetry();
        });
    }

    /* ---------------- Controls ---------------- */
    var debounceTimer = null;
    var searchInput = document.getElementById('search');
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            clearTimeout(debounceTimer);
            var value = searchInput.value;
            debounceTimer = setTimeout(function () {
                state.search = value;
                load(1);
            }, DEBOUNCE_MS);
        });
    }

    var form = document.getElementById('site-search');
    if (form) {
        form.addEventListener('submit', function (e) {
            // CSV export stays a native POST handled server-side.
            if (e.submitter && e.submitter.name === 'export') { return; }
            e.preventDefault();
            readControls();
            load(1);
        });
    }

    function readControls() {
        var s = document.getElementById('search');
        var f = document.getElementById('filter');
        var o = document.getElementById('order');
        var ob = document.getElementById('orderby');
        if (s) { state.search = s.value; }
        if (f) { state.filter = f.value; }
        if (o) { state.order = o.value; }
        if (ob) { state.orderby = ob.value; }
    }

    ['filter', 'order', 'orderby'].forEach(function (id) {
        var node = document.getElementById(id);
        if (node) {
            node.addEventListener('change', function () {
                readControls();
                load(1);
            });
        }
    });

    var perPage = document.getElementById('per_page');
    if (perPage) {
        perPage.addEventListener('change', function () {
            state.perPage = parseInt(perPage.value, 10) || 30;
            var expires = new Date();
            expires.setTime(expires.getTime() + 365 * 24 * 60 * 60 * 1000);
            document.cookie = 'customer_per_page=' + state.perPage + '; expires=' + expires.toUTCString() + '; path=/';
            load(1);
        });
    }

    window.NuxSkeletonCustomers = {
        load: load,
        state: state
    };

    load(parseInt(new URLSearchParams(window.location.search).get('page') || '1', 10) || 1);
})();

/**
 * Services (Hotspot / PPPOE / VPN plan lists) skeleton loader.
 * Same pattern as the Customers module above: server paints the shell
 * with skeleton rows, this module fetches services/list-json, builds
 * the full fragment off-screen, and commits atomically (Promise.all +
 * DocumentFragment + requestAnimationFrame).
 */
(function () {
    'use strict';

    var tbody = document.getElementById('nux-service-rows');
    if (!tbody || !window.fetch) {
        return;
    }

    var TIMEOUT_MS = 8000;
    var DEBOUNCE_MS = 250;
    var SKELETON_ROWS = 10;
    var ds = tbody.dataset;
    var serviceType = ds.serviceType || 'Hotspot';
    var cellCount = serviceType === 'Hotspot' ? 14 : 12;

    var state = {
        page: 1,
        perPage: parseInt(ds.perPage || '20', 10) || 20,
        name: '', type1: '', type2: '', type3: '', bandwidth: '',
        valid: '', device: '', status: '', router: ''
    };

    var currentController = null;
    var currentTimeout = null;
    var requestSeq = 0;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function bar(width) {
        var b = el('span', 'sk-bar');
        if (width) { b.style.width = width; }
        b.setAttribute('aria-hidden', 'true');
        return b;
    }

    function readControls() {
        var form = document.getElementById('site-search');
        var nameInput = form ? form.querySelector('input[name="name"]') : null;
        if (nameInput) { state.name = nameInput.value; }
        ['type1', 'type2', 'type3', 'bandwidth', 'valid', 'device', 'status', 'router'].forEach(function (id) {
            var node = document.getElementById(id);
            if (node) { state[id] = node.value; }
        });
        if (state.status === '-') { state.status = ''; }
    }

    function skeletonRow() {
        var tr = el('tr', 'sk-row');
        tr.setAttribute('aria-hidden', 'true');
        var widths = serviceType === 'Hotspot'
            ? ['44%', '52%', '48%', '40%', '46%', '42%', '38%', '38%', '48%', '42%', '36%', '40%', '30%', null]
            : ['44%', '52%', '48%', '46%', '42%', '44%', '36%', '40%', '48%', '42%', null, '30%'];
        widths.forEach(function (w) {
            var td = el('td');
            if (w === null) {
                var flex = el('div', 'sk-icons');
                flex.appendChild(bar('52px'));
                flex.appendChild(bar('34px'));
                td.appendChild(flex);
            } else {
                td.appendChild(bar(w));
            }
            tr.appendChild(td);
        });
        return tr;
    }

    function showSkeletons() {
        var fragment = document.createDocumentFragment();
        for (var i = 0; i < SKELETON_ROWS; i++) {
            fragment.appendChild(skeletonRow());
        }
        if (tbody.replaceChildren) {
            tbody.replaceChildren(fragment);
        } else {
            tbody.textContent = '';
            tbody.appendChild(fragment);
        }
        var pager = document.getElementById('nux-pagination');
        if (pager) {
            pager.textContent = '';
            var ph = bar('220px');
            ph.style.height = '28px';
            pager.appendChild(ph);
        }
    }

    function showRetry() {
        tbody.textContent = '';
        var tr = el('tr');
        var td = el('td');
        td.colSpan = cellCount;
        var note = el('span', 'sk-note');
        note.appendChild(el('span', null, 'Could not load service plans.'));
        var btn = el('button', null, 'Retry');
        btn.type = 'button';
        btn.addEventListener('click', function () { load(state.page); });
        note.appendChild(btn);
        td.appendChild(note);
        tr.appendChild(td);
        tbody.appendChild(tr);
    }

    function textCell(text) {
        return el('td', null, text || '');
    }

    function priceCell(r) {
        var td = el('td', null, r.price_formatted || '');
        if (r.price_old_formatted) {
            var sup = el('sup', null, ' ' + r.price_old_formatted);
            sup.style.textDecoration = 'line-through';
            sup.style.color = 'red';
            td.appendChild(sup);
        }
        return td;
    }

    function locationCell(r) {
        var td = el('td');
        if (r.is_radius) {
            td.appendChild(el('span', 'label label-primary', 'RADIUS'));
        } else if (r.routers) {
            var a = el('a', null, r.routers);
            a.href = (ds.routerBase || '#') + encodeURIComponent(r.routers);
            td.appendChild(a);
        }
        return td;
    }

    function expiredCell(r) {
        var td = el('td');
        if (r.plan_expired) {
            var a = el('a', null, ds.labelYes || 'Yes');
            a.href = (ds.editBase || '#') + r.plan_expired;
            td.appendChild(a);
        } else {
            td.textContent = ds.labelNo || 'No';
        }
        return td;
    }

    function manageCell(r) {
        var td = el('td');
        var edit = el('a', 'btn btn-info btn-xs', ds.labelEdit || 'Edit');
        edit.href = (ds.editBase || '#') + r.id;
        td.appendChild(edit);
        td.appendChild(document.createTextNode(' '));
        var del = el('a', 'btn btn-danger btn-xs');
        del.href = (ds.deleteBase || '#') + r.id;
        del.id = String(r.id);
        del.appendChild(el('i', 'ph-bold ph-trash'));
        del.addEventListener('click', function (e) {
            e.preventDefault();
            var ok = window.ask ? window.ask(del, (ds.labelDelete || 'Delete') + '?')
                : window.confirm((ds.labelDelete || 'Delete') + '?');
            if (ok) { window.location.href = del.href; }
        });
        td.appendChild(del);
        return td;
    }

    function validityText(r) {
        var parts = [];
        if (r.validity !== null && r.validity !== undefined && r.validity !== '') { parts.push(String(r.validity)); }
        if (r.validity_unit) { parts.push(r.validity_unit); }
        return parts.join(' ');
    }

    function limitText(value, unit) {
        var parts = [];
        if (value !== null && value !== undefined && value !== '') { parts.push(String(value)); }
        if (unit) { parts.push(unit); }
        return parts.join(' ');
    }

    function buildRow(r) {
        var tr = el('tr');
        var postpaid = r.prepaid !== 'yes';
        if (Number(r.enabled) !== 1) {
            tr.className = 'danger';
            tr.title = 'disabled';
        } else if (serviceType === 'Hotspot' && postpaid) {
            tr.className = 'warning';
            tr.title = 'Postpaid';
        }
        var nameTd = textCell(r.name_plan);
        if (serviceType === 'Hotspot') { nameTd.className = 'headcol'; }
        tr.appendChild(nameTd);

        var typeTd = el('td');
        if (serviceType === 'Hotspot') {
            if (postpaid) {
                typeTd.appendChild(el('b', null, ds.labelPostpaid || 'Postpaid'));
            } else {
                typeTd.appendChild(document.createTextNode(ds.labelPrepaid || 'Prepaid'));
            }
            if (r.plan_type) { typeTd.appendChild(document.createTextNode(' ' + r.plan_type)); }
        } else {
            if (r.plan_type) { typeTd.appendChild(document.createTextNode(r.plan_type + ' ')); }
            if (postpaid) {
                typeTd.appendChild(el('b', null, ds.labelPostpaid || 'Postpaid'));
            } else {
                typeTd.appendChild(document.createTextNode(ds.labelPrepaid || 'Prepaid'));
            }
        }
        tr.appendChild(typeTd);
        tr.appendChild(textCell(r.name_bw));

        if (serviceType === 'Hotspot') {
            tr.appendChild(textCell(r.typebp));
            tr.appendChild(priceCell(r));
            tr.appendChild(textCell(validityText(r)));
            tr.appendChild(textCell(limitText(r.time_limit, r.time_unit)));
            tr.appendChild(textCell(limitText(r.data_limit, r.data_unit)));
        } else {
            tr.appendChild(priceCell(r));
            tr.appendChild(textCell(validityText(r)));
            tr.appendChild(textCell(r.pool));
        }

        tr.appendChild(expiredCell(r));
        tr.appendChild(textCell(postpaid ? (r.expired_date || '') : ''));
        if (serviceType === 'Hotspot') {
            tr.appendChild(locationCell(r));
            tr.appendChild(textCell(r.device));
            tr.appendChild(textCell(String(r.id)));
            tr.appendChild(manageCell(r));
        } else {
            tr.appendChild(locationCell(r));
            tr.appendChild(textCell(r.device));
            tr.appendChild(manageCell(r));
            tr.appendChild(textCell(String(r.id)));
        }
        return tr;
    }

    function emptyRow() {
        var tr = el('tr');
        var td = el('td');
        td.colSpan = cellCount;
        td.textContent = 'No service plans found.';
        tr.appendChild(td);
        return tr;
    }

    function pageItem(label, page, active, disabled) {
        var li = el('li', (active ? 'active' : '') + (disabled ? ' disabled' : ''));
        var btn = el('button', null, label);
        btn.type = 'button';
        btn.disabled = !!disabled;
        if (!disabled && !active) {
            btn.addEventListener('click', function () { load(page); });
        }
        li.appendChild(btn);
        return li;
    }

    function buildPaginationFragment(p) {
        var fragment = document.createDocumentFragment();
        if (!p || !p.pages || p.pages < 1) { return fragment; }
        var ul = el('ul', 'pagination');
        ul.appendChild(pageItem('Prev', Math.max(1, p.page - 1), false, p.page <= 1));
        var pages = [];
        for (var i = 1; i <= p.pages; i++) {
            if (p.pages <= 9 || i === 1 || i === p.pages || Math.abs(i - p.page) <= 2) { pages.push(i); }
        }
        var last = 0;
        pages.forEach(function (pg) {
            if (pg - last > 1) { ul.appendChild(pageItem('...', pg, false, true)); }
            ul.appendChild(pageItem(String(pg), pg, pg === p.page, false));
            last = pg;
        });
        ul.appendChild(pageItem('Next', Math.min(p.pages, p.page + 1), false, p.page >= p.pages));
        fragment.appendChild(ul);
        return fragment;
    }

    function syncUrl() {
        try {
            var u = new URL(window.location.href);
            u.searchParams.set('page', String(state.page));
            Object.keys(state).forEach(function (k) {
                if (k === 'page' || k === 'perPage') { return; }
                if (state[k]) { u.searchParams.set(k, state[k]); } else { u.searchParams.delete(k); }
            });
            window.history.replaceState(null, '', u.toString());
        } catch (e) { /* best-effort */ }
    }

    function load(page) {
        state.page = Math.max(1, parseInt(page, 10) || 1);
        var seq = ++requestSeq;
        if (currentController) { currentController.abort(); }
        if (currentTimeout) { clearTimeout(currentTimeout); }
        var controller = new AbortController();
        currentController = controller;
        var timedOut = false;
        currentTimeout = setTimeout(function () {
            timedOut = true;
            controller.abort();
        }, TIMEOUT_MS);

        showSkeletons();

        var params = new URLSearchParams({
            page: String(state.page),
            per_page: String(state.perPage),
            type: serviceType,
            name: state.name, type1: state.type1, type2: state.type2, type3: state.type3,
            bandwidth: state.bandwidth, valid: state.valid, device: state.device,
            status: state.status, router: state.router
        });
        var url = (ds.endpoint || '') + '&' + params.toString();

        var fetchPromise = fetch(url, {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal
        }).then(function (resp) {
            if (!resp.ok) { throw new Error('HTTP ' + resp.status); }
            return resp.json();
        });

        Promise.all([fetchPromise]).then(function (results) {
            if (seq !== requestSeq) { return; }
            clearTimeout(currentTimeout);
            var data = results[0];
            var rowsFragment = document.createDocumentFragment();
            if (!data.rows || !data.rows.length) {
                rowsFragment.appendChild(emptyRow());
            } else {
                data.rows.forEach(function (r) { rowsFragment.appendChild(buildRow(r)); });
            }
            var pager = document.getElementById('nux-pagination');
            var pairs = [{ container: tbody, fragment: rowsFragment }];
            if (pager && data.pagination) {
                pairs.push({ container: pager, fragment: buildPaginationFragment(data.pagination) });
            }
            if (data.pagination) { state.page = data.pagination.page; }
            if (window.NuxSkeleton) {
                window.NuxSkeleton.commitAtomically(pairs);
            } else {
                pairs.forEach(function (pair) { pair.container.replaceChildren(pair.fragment); });
            }
            syncUrl();
        }).catch(function (err) {
            if (seq !== requestSeq) { return; }
            clearTimeout(currentTimeout);
            if (err && err.name === 'AbortError' && !timedOut) { return; }
            showRetry();
        });
    }

    var debounceTimer = null;
    var form = document.getElementById('site-search');
    var nameInput = form ? form.querySelector('input[name="name"]') : null;
    if (nameInput) {
        nameInput.addEventListener('input', function () {
            clearTimeout(debounceTimer);
            var value = nameInput.value;
            debounceTimer = setTimeout(function () {
                state.name = value;
                load(1);
            }, DEBOUNCE_MS);
        });
    }
    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            readControls();
            load(1);
        });
    }
    ['type1', 'type2', 'type3', 'bandwidth', 'valid', 'device', 'status', 'router'].forEach(function (id) {
        var node = document.getElementById(id);
        if (node) {
            node.addEventListener('change', function () {
                readControls();
                load(1);
            });
        }
    });

    window.NuxSkeletonServices = { load: load, state: state };

    readControls();
    load(parseInt(new URLSearchParams(window.location.search).get('page') || '1', 10) || 1);
})();
