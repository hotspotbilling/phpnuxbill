/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  UI enhancement layer - display only.
 *
 *  Adds a readable empty state to data tables that render no rows, so an
 *  empty database does not look like a broken page. No data is read or sent.
 */
(function () {
    'use strict';

    var DEFAULT_LABEL = 'No data yet';

    function columnCount(table) {
        var head = table.tHead && table.tHead.rows.length ?
            table.tHead.rows[table.tHead.rows.length - 1] : null;
        if (head) {
            var n = 0;
            for (var i = 0; i < head.cells.length; i++) {
                n += head.cells[i].colSpan || 1;
            }
            if (n) {
                return n;
            }
        }
        return 1;
    }

    function makeRow(table) {
        var tr = document.createElement('tr');
        tr.className = 'nux-empty-row';

        var td = document.createElement('td');
        td.colSpan = columnCount(table);

        var wrap = document.createElement('span');
        wrap.className = 'nux-empty-inline';

        var icon = document.createElement('span');
        icon.className = 'nux-empty-icon';
        icon.setAttribute('aria-hidden', 'true');

        wrap.appendChild(icon);
        wrap.appendChild(document.createTextNode(table.getAttribute('data-nux-empty') || DEFAULT_LABEL));
        td.appendChild(wrap);
        tr.appendChild(td);
        return tr;
    }

    function refresh(table) {
        var body = table.tBodies[0];
        if (!body) {
            return;
        }
        var placeholder = body.querySelector('tr.nux-empty-row');
        var hasRows = false;
        for (var i = 0; i < body.rows.length; i++) {
            if (!body.rows[i].classList.contains('nux-empty-row')) {
                hasRows = true;
                break;
            }
        }
        if (hasRows) {
            if (placeholder) {
                placeholder.remove();
            }
            return;
        }
        if (!placeholder) {
            body.appendChild(makeRow(table));
        }
    }

    function watch(table) {
        if (table.dataset.nuxEmptyBound === '1') {
            return;
        }
        // only real data tables: needs a header, must not opt out
        if (!table.tHead || table.hasAttribute('data-nux-empty-off') ||
            table.classList.contains('nux-no-empty')) {
            return;
        }
        var body = table.tBodies[0];
        if (!body) {
            return;
        }
        table.dataset.nuxEmptyBound = '1';
        refresh(table);
        if (window.MutationObserver) {
            new MutationObserver(function () {
                refresh(table);
            }).observe(body, { childList: true });
        }
    }

    function scan() {
        var tables = document.querySelectorAll('.content table, .content-wrapper table, body.body-full table');
        for (var i = 0; i < tables.length; i++) {
            watch(tables[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }
})();
