/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * The Connection column on the customer and active customers lists (Settings > Miscellaneous > Check if Customer
 * Online): the rows on the page in requests of up to 1000 (autoload/customers_online, CustomerOnline on the server), and
 * the Online tab's count once a round. A round starts 30 seconds after the last one ended, while the page is in view.
 */
(function () {
    var root = document.querySelector('[data-online-url]');
    if (!root || !window.fetch) {
        return;
    }
    var url = root.getAttribute('data-online-url');
    var spots = document.querySelectorAll('[data-online-for]');
    var counts = document.querySelectorAll('[data-online-count]');
    // the rows by their id (a customer, or a plan on the active customers list); one request takes at most 1000
    var byId = {};
    Array.prototype.forEach.call(spots, function (el) {
        var id = el.getAttribute('data-online-for');
        (byId[id] = byId[id] || []).push(el);
    });
    var ids = Object.keys(byId);
    var BATCH = 1000;
    // customers (the customer list) or recharges, a row a plan (the active customers list: data-online-param)
    var mode = root.getAttribute('data-online-param') === 'recharges' ? 'recharges' : 'customers';

    function show(states) {
        Object.keys(states).forEach(function (id) {
            var s = states[id];
            // the active customers list: a plan's Disconnect button is shown only while it is online
            if (mode === 'recharges') {
                Array.prototype.forEach.call(document.querySelectorAll('[data-disconnect="' + id + '"]'), function (btn) {
                    btn.style.display = s && s.state === 'online' ? '' : 'none';
                });
            }
            (byId[id] || []).forEach(function (el) {
                if (s && s.html) {
                    el.innerHTML = s.html; // made and escaped by the server (autoload_online_badge)
                    return;
                }
                // no active plan: a dash, so the column does not look unfinished
                var dash = document.createElement('span');
                dash.className = 'cust-online-none';
                dash.title = root.getAttribute('data-online-none') || '';
                dash.textContent = '–';
                el.replaceChildren ? el.replaceChildren(dash) : (el.innerHTML = '', el.appendChild(dash));
            });
        });
    }

    function ask(batch, withCount) {
        var q = (url.indexOf('?') === -1 ? '?' : '&') + 'mode=' + mode + '&ids=' + encodeURIComponent(batch.join(',')) + (withCount ? '&count=1' : '');
        return fetch(url + q, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (body) {
                if (!body || !body.enabled) {
                    return;
                }
                show(body.states || {});
                if (withCount && body.online !== null && body.online !== undefined) {
                    Array.prototype.forEach.call(counts, function (el) {
                        el.textContent = Number(body.online).toLocaleString();
                    });
                }
            })
            .catch(function () { /* this batch stays as it was; the next round tries again */ });
    }

    // one round: the batches one after another (the count with the first only), then the next round 30 seconds after this
    // one has finished, failed or not, so two rounds never overlap
    function round() {
        var batches = [];
        for (var i = 0; i < ids.length; i += BATCH) {
            batches.push(ids.slice(i, i + BATCH));
        }
        if (!batches.length && counts.length) {
            batches.push([]); // an empty page: the count alone
        }
        var chain = Promise.resolve();
        batches.forEach(function (batch, n) {
            chain = chain.then(function () { return ask(batch, n === 0 && counts.length > 0); });
        });
        chain.then(next, next);
    }
    function next() {
        setTimeout(function wait() {
            if (document.visibilityState === 'visible') {
                round();
            } else {
                setTimeout(wait, 5000);
            }
        }, 30000);
    }
    if (ids.length || counts.length) {
        round();
    }
})();
