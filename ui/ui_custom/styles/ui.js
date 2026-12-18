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

/**
 * Loading states: slim top progress bar, inline button locking, and
 * slow-request skeleton/retry handling. Self-contained vanilla JS; no
 * external libraries. Motion respects prefers-reduced-motion (see CSS).
 */
(function () {
    'use strict';

    var reduced = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var SLOW_MS = 3000;
    var FAILSAFE_MS = 30000;

    /* ---------------- Top progress bar ---------------- */
    var bar = null, inner = null;
    var showTimer = null, trickleTimer = null, hideTimer = null, failsafeTimer = null;
    var progressVal = 0, active = 0;

    function ensureBar() {
        if (!bar) {
            bar = document.getElementById('nux-progress');
            if (!bar) {
                bar = document.createElement('div');
                bar.id = 'nux-progress';
                bar.setAttribute('aria-hidden', 'true');
                bar.innerHTML = '<span class="nux-progress-bar"></span>';
                if (document.body) {
                    document.body.insertBefore(bar, document.body.firstChild);
                }
            }
            inner = bar.querySelector('.nux-progress-bar');
            if (!inner) {
                inner = document.createElement('span');
                inner.className = 'nux-progress-bar';
                bar.appendChild(inner);
            }
        }
        return bar;
    }

    function render() {
        if (inner) {
            inner.style.transform = 'scaleX(' + progressVal + ')';
        }
    }

    function showBar() {
        if (active <= 0) {
            return;
        }
        ensureBar();
        bar.classList.add('nux-progress-show');
        render();
        if (!reduced && !trickleTimer) {
            trickleTimer = setInterval(function () {
                progressVal += (0.9 - progressVal) * 0.12;
                if (progressVal > 0.9) { progressVal = 0.9; }
                render();
            }, 180);
        }
    }

    function hideBar(complete) {
        if (trickleTimer) { clearInterval(trickleTimer); trickleTimer = null; }
        if (showTimer) { clearTimeout(showTimer); showTimer = null; }
        if (failsafeTimer) { clearTimeout(failsafeTimer); failsafeTimer = null; }
        if (complete && !reduced) {
            progressVal = 1;
            render();
        }
        if (bar) {
            bar.classList.remove('nux-progress-show');
        }
        if (hideTimer) { clearTimeout(hideTimer); }
        hideTimer = setTimeout(function () {
            progressVal = 0;
            render();
        }, reduced ? 0 : 260);
    }

    var NuxProgress = {
        start: function () {
            active++;
            if (active === 1) {
                progressVal = 0.04;
                ensureBar();
                render();
                // ~120 ms delay: instant/cached responses never flash the bar.
                showTimer = setTimeout(showBar, 120);
                failsafeTimer = setTimeout(function () {
                    active = 0;
                    hideBar(false);
                }, FAILSAFE_MS);
            }
        },
        done: function () {
            if (active > 0) { active--; }
            if (active <= 0) { active = 0; hideBar(true); }
        },
        fail: function () {
            if (active > 0) { active--; }
            if (active <= 0) { active = 0; hideBar(false); }
        },
        count: function () { return active; }
    };
    window.NuxProgress = NuxProgress;

    /* Count XHR + fetch traffic (jQuery uses XHR, so one hook covers both). */
    try {
        if (window.XMLHttpRequest && !window.XMLHttpRequest.prototype.__nuxPatched) {
            var origOpen = XMLHttpRequest.prototype.open;
            var origSend = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.open = function () {
                this.__nuxCounted = false;
                return origOpen.apply(this, arguments);
            };
            XMLHttpRequest.prototype.send = function () {
                var xhr = this;
                xhr.__nuxCounted = true;
                NuxProgress.start();
                xhr.addEventListener('loadend', function () {
                    if (xhr.__nuxCounted) {
                        xhr.__nuxCounted = false;
                        if (xhr.status > 0 && xhr.status < 400) { NuxProgress.done(); }
                        else { NuxProgress.fail(); }
                    }
                });
                return origSend.apply(this, arguments);
            };
            XMLHttpRequest.prototype.__nuxPatched = true;
        }
    } catch (e) { /* non-critical */ }

    try {
        if (window.fetch && !window.fetch.__nuxPatched) {
            var origFetch = window.fetch;
            var wrappedFetch = function () {
                NuxProgress.start();
                var p;
                try {
                    p = origFetch.apply(this, arguments);
                } catch (err) {
                    NuxProgress.fail();
                    throw err;
                }
                return p.then(function (res) {
                    NuxProgress.done();
                    return res;
                }, function (err) {
                    NuxProgress.fail();
                    throw err;
                });
            };
            wrappedFetch.__nuxPatched = true;
            window.fetch = wrappedFetch;
        }
    } catch (e) { /* non-critical */ }

    /* ---------------- Inline button / submit locking ---------------- */
    var lockedForms = [];

    function lockButton(btn) {
        if (!btn || btn.__nuxLocked) { return; }
        btn.__nuxLocked = true;
        btn.dataset.nuxOrigHtml = btn.innerHTML;
        var w = btn.offsetWidth;
        if (w > 0 && btn.tagName !== 'INPUT') {
            btn.dataset.nuxOrigMinWidth = btn.style.minWidth || '';
            btn.style.minWidth = w + 'px';
        }
        if (btn.tagName === 'A') {
            btn.setAttribute('aria-disabled', 'true');
            btn.classList.add('nux-btn-loading');
        } else {
            btn.disabled = true;
        }
        if (btn.tagName !== 'INPUT') {
            var spin = document.createElement('span');
            spin.className = 'nux-btn-spin';
            spin.setAttribute('aria-hidden', 'true');
            btn.insertBefore(spin, btn.firstChild);
        }
    }

    function unlockButton(btn) {
        if (!btn || !btn.__nuxLocked) { return; }
        btn.__nuxLocked = false;
        if (btn.dataset.nuxOrigHtml !== undefined) {
            btn.innerHTML = btn.dataset.nuxOrigHtml;
        }
        if (btn.dataset.nuxOrigMinWidth !== undefined) {
            btn.style.minWidth = btn.dataset.nuxOrigMinWidth;
        }
        delete btn.dataset.nuxOrigHtml;
        delete btn.dataset.nuxOrigMinWidth;
        if (btn.tagName === 'A') {
            btn.removeAttribute('aria-disabled');
            btn.classList.remove('nux-btn-loading');
        } else {
            btn.disabled = false;
        }
    }

    function lockForm(form, submitter) {
        if (!form || form.__nuxLocked || form.hasAttribute('data-nux-no-lock')) { return; }
        form.__nuxLocked = true;
        lockedForms.push(form);
        var btns = form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])');
        for (var i = 0; i < btns.length; i++) {
            if (btns[i] === submitter) {
                lockButton(btns[i]);
            } else if (!btns[i].disabled) {
                btns[i].disabled = true;
                btns[i].__nuxLocked = true;
                btns[i].__nuxPlainDisabled = true;
            }
        }
        form.__nuxTimer = setTimeout(function () { unlockForm(form); }, FAILSAFE_MS);
    }

    function unlockForm(form) {
        if (!form) { return; }
        if (form.__nuxTimer) { clearTimeout(form.__nuxTimer); form.__nuxTimer = null; }
        var btns = form.querySelectorAll('button, input[type="submit"]');
        for (var i = 0; i < btns.length; i++) {
            if (btns[i].__nuxPlainDisabled) {
                btns[i].disabled = false;
                btns[i].__nuxLocked = false;
                btns[i].__nuxPlainDisabled = false;
            } else {
                unlockButton(btns[i]);
            }
        }
        form.__nuxLocked = false;
        var idx = lockedForms.indexOf(form);
        if (idx >= 0) { lockedForms.splice(idx, 1); }
    }

    function restoreAllLocked() {
        while (lockedForms.length) {
            unlockForm(lockedForms[0]);
        }
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        var submitter = e.submitter || (form.querySelector('[type="submit"]:not([disabled])') || null);
        lockForm(form, submitter);
        // AJAX-handled forms (preventDefault) are counted by their XHR/fetch;
        // only count real navigations here.
        if (!e.defaultPrevented) {
            NuxProgress.start();
        }
    });

    /* Disconnect / reconnect links (customer isLogin button) */
    document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a[href*="mikrotik=logout"], a[href*="mikrotik=login"]') : null;
        if (a) {
            if (e.defaultPrevented) {
                return;
            }
            if (a.__nuxLocked) {
                e.preventDefault();
                return;
            }
            lockButton(a);
            a.__nuxTimer = setTimeout(function () { unlockButton(a); }, FAILSAFE_MS);
            NuxProgress.start();
            return;
        }
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        var link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!link) { return; }
        var href = link.getAttribute('href') || '';
        if (!href || href.charAt(0) === '#' || /^javascript:/i.test(href) ||
            link.hasAttribute('download') || link.target === '_blank') {
            return;
        }
        if (link.origin && link.origin !== window.location.origin) { return; }
        // Defer one tick so handlers that preventDefault (confirms, SPA
        // routers) can cancel the bar before it counts this click.
        setTimeout(function () {
            if (!e.defaultPrevented) {
                NuxProgress.start();
            }
        }, 0);
    });

    /* AJAX-handled forms: restore when their request completes. */
    function initAjaxRestore() {
        if (window.jQuery && jQuery.fn && jQuery.fn.jquery) {
            jQuery(document).ajaxComplete(function () {
                restoreAllLocked();
            });
        }
    }

    window.addEventListener('pageshow', function (e) {
        if (e.persisted) {
            active = 0;
            hideBar(false);
            restoreAllLocked();
        }
    });

    /* ---------------- Slow-request skeleton + retry ---------------- */
    function showSlow(el, retryFn) {
        if (!el || el.querySelector('.nux-slow')) { return; }
        var note = document.createElement('span');
        note.className = 'nux-slow';
        var txt = document.createElement('span');
        txt.textContent = 'Still syncing router data...';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = 'Retry';
        btn.addEventListener('click', function (ev) {
            ev.preventDefault();
            if (note.parentNode) { note.parentNode.removeChild(note); }
            if (retryFn) { retryFn(); }
        });
        note.appendChild(txt);
        note.appendChild(btn);
        el.innerHTML = '';
        el.appendChild(note);
    }

    function armSlowTimer(el, retryFn) {
        setTimeout(function () {
            if (el && el.querySelector('.nux-skel') && !el.querySelector('.nux-slow')) {
                showSlow(el, retryFn);
            }
        }, SLOW_MS);
    }

    function refetchApiText(el) {
        var url = el.getAttribute('api-get-text');
        if (!url) { return; }
        el.innerHTML = '<span class="nux-skel nux-skel-pill" aria-hidden="true"></span>';
        armSlowTimer(el, function () { refetchApiText(el); });
        if (window.jQuery && jQuery.get) {
            jQuery.get(url, function (data) {
                el.innerHTML = data;
            }).fail(function () {
                showSlow(el, function () { refetchApiText(el); });
            });
        } else if (window.fetch) {
            window.fetch(url).then(function (r) { return r.text(); }).then(function (data) {
                el.innerHTML = data;
            }).catch(function () {
                showSlow(el, function () { refetchApiText(el); });
            });
        }
    }

    function watchApiText() {
        var els = document.querySelectorAll('[api-get-text]');
        for (var i = 0; i < els.length; i++) {
            (function (el) {
                if (el.querySelector('.nux-skel')) {
                    armSlowTimer(el, function () { refetchApiText(el); });
                }
            })(els[i]);
        }
    }

    function bindSearchSkeleton() {
        var input = document.getElementById('searchTerm');
        var box = document.getElementById('searchResults');
        if (!input || !box) { return; }
        input.addEventListener('input', function () {
            if (!input.value.trim()) {
                return;
            }
            box.innerHTML = '<span class="nux-skel nux-skel-row" aria-hidden="true"></span>' +
                '<span class="nux-skel nux-skel-row" aria-hidden="true"></span>';
            box.style.display = 'block';
            setTimeout(function () {
                if (box.querySelector('.nux-skel')) {
                    showSlow(box, function () {
                        input.dispatchEvent(new Event('keyup', { bubbles: true }));
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    });
                }
            }, SLOW_MS);
        });
    }

    function init() {
        ensureBar();
        initAjaxRestore();
        watchApiText();
        bindSearchSkeleton();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.NuxLoading = {
        progress: NuxProgress,
        showSlow: showSlow,
        refetchApiText: refetchApiText,
        restoreAllLocked: restoreAllLocked
    };
})();

/* Avatar upload preview: when a photo is chosen via the clickable profile
   avatar, swap it into the avatar immediately (display only; the file is
   still submitted with the enclosing form as before). */
(function () {
    'use strict';
    document.addEventListener('change', function (e) {
        var input = e.target && e.target.closest ? e.target.closest('.nux-avatar-input') : null;
        if (!input || !input.files || !input.files[0]) { return; }
        var scope = input.closest('.nux-profile-head');
        var img = scope ? scope.querySelector('.nux-avatar-upload img, .nux-profile-avatar') : null;
        if (img) {
            img.src = URL.createObjectURL(input.files[0]);
        }
    });
})();

/* Dashboard bar charts: roving tabindex (one tab stop per chart, arrow
   keys move within it) plus hover/focus dimming synced to the labels.
   Display only — values are server-rendered. */
(function () {
    'use strict';

    function initChart(chart) {
        var bars = Array.prototype.slice.call(chart.querySelectorAll('.nux-chart-bar'));
        if (!bars.length) {
            return;
        }
        var labels = chart.querySelectorAll('.nux-chart-labels span');
        var focusIndex = 0;

        function applyTabIndex() {
            bars.forEach(function (bar, i) {
                bar.tabIndex = i === focusIndex ? 0 : -1;
            });
        }

        function setActive(index) {
            bars.forEach(function (bar, i) {
                bar.classList.toggle('is-active', i === index);
                bar.classList.toggle('is-dimmed', index !== null && i !== index);
            });
            Array.prototype.forEach.call(labels, function (label, i) {
                label.classList.toggle('is-active', i === index);
            });
        }

        function focusBar(index) {
            focusIndex = Math.min(Math.max(index, 0), bars.length - 1);
            applyTabIndex();
            bars[focusIndex].focus();
        }

        bars.forEach(function (bar, i) {
            bar.addEventListener('pointerenter', function (e) {
                if (e.pointerType !== 'touch') setActive(i);
            });
            bar.addEventListener('pointerdown', function (e) {
                if (e.pointerType === 'touch') setActive(i);
            });
            bar.addEventListener('focus', function () {
                focusIndex = i;
                applyTabIndex();
                setActive(i);
            });
            bar.addEventListener('blur', function (e) {
                if (!chart.contains(e.relatedTarget)) setActive(null);
            });
            bar.addEventListener('keydown', function (e) {
                var next = {
                    ArrowLeft: i - 1,
                    ArrowRight: i + 1,
                    Home: 0,
                    End: bars.length - 1
                }[e.key];
                if (next === undefined) {
                    return;
                }
                e.preventDefault();
                focusBar(next);
            });
        });

        var plot = chart.querySelector('.nux-chart-plot');
        if (plot) {
            plot.addEventListener('pointerleave', function (e) {
                if (e.pointerType !== 'touch') setActive(null);
            });
        }

        applyTabIndex();
    }

    function init() {
        document.querySelectorAll('[data-nux-chart]').forEach(initChart);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
