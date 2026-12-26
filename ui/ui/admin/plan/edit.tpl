{include file="sections/header.tpl"}
<!-- plan-edit -->
{*
    Edit Plan: a customer's recharge moved to another router and/or plan, or given another expiry (plan.php edit-post). A plan
    belongs to one router, so the router is chosen first and #id_plan then lists the plans on it ($places). Fields: id, router,
    id_plan, expiration, time, old_gone (move although the old router does not answer), notify + sms, wa, mail, inbox, push.
    $v holds the values to show (those of a save that was refused, or the recharge's own).
*}
<form class="ls st mc nf nf-edit" method="post" role="form" autocomplete="off" action="{Text::url('plan/edit-post')}"
    data-places="{$places_json|escape}" data-live="{if $is_live}1{/if}" data-expiry="{$d['expiration']|escape} {$d['time']|escape}" data-plan="{$v['plan']|escape}"
    data-t-pick="{Lang::T('Choose a plan')|escape}" data-t-none="{Lang::T('No plan of this type here')|escape}"
    data-t-off="{Lang::T('Disabled')|escape}" data-t-postpaid="{Lang::T('Postpaid')|escape}"
    data-t-ended="{Lang::T('Expired')|escape}" data-t-active="{Lang::T('Active')|escape}"
    data-t-save="{Lang::T('Save the changes')|escape}?"
    data-t-move="{Lang::T('Move this customer to')|escape}" data-t-cut="{Lang::T('They are disconnected and must connect again there.')|escape}">
    <input type="hidden" name="csrf_token" value="{$csrf_token}">
    <input type="hidden" name="id" value="{$d['id']}">
    <div class="nf__grid">
        <div class="nf__main">
            <section class="ls-card">
                <header class="st-card-head">
                    <div>
                        <h3><i class="fa fa-map-marker" aria-hidden="true"></i> {Lang::T('Router and plan')}</h3>
                        <small>{Lang::T('To move the customer, choose the other router, then a plan on it.')}</small>
                    </div>
                </header>
                <div class="st-card-body">
                    <div class="nf__row">
                        <div class="nf__field">
                            <label class="nf__label" for="router">{Lang::T('Router / Location')}</label>
                            <select id="router" name="router" class="form-control select2" style="width: 100%" required>
                                {foreach $places as $x}
                                    <option value="{$x.name|escape}" {if $x.name eq $v['router']}selected{/if} {if $x.off && !$x.here}disabled{/if}>{$x.label|escape}{if $x.here} ({Lang::T('now')}){/if}{if $x.off} &bull; {Lang::T('Disabled')}{/if}{if $x.missing} &bull; {Lang::T('No longer in the list')}{/if}</option>
                                {/foreach}
                            </select>
                        </div>
                        <div class="nf__field">
                            <label class="nf__label" for="id_plan">{Lang::T('Service Plan')}</label>
                            <select id="id_plan" name="id_plan" class="form-control select2" style="width: 100%" required></select>
                        </div>
                    </div>
                    <p class="nf__hint" id="noPlan" hidden><i class="fa fa-info-circle" aria-hidden="true"></i>
                        {Lang::T('This router has no plan of this type yet.')}
                        {if $add_plan}<a href="{Text::url($add_plan)}">{Lang::T('Add one')}</a>{/if}</p>
                    <div id="moveBox" hidden>
                        <p class="nf__hint"><i class="fa fa-info-circle" aria-hidden="true"></i>
                            {Lang::T('The customer is disconnected from the old router and set up on the new one. The time left stays the same unless you change it below. If the new router refuses, they are put back.')}</p>
                        <div class="mc-rows nf-edit__gone">
                            <label class="mc-row mc-row--switch">
                                <input type="checkbox" name="old_gone" id="old_gone" value="yes">
                                <span class="mc-row__icon"><i class="fa fa-chain-broken" aria-hidden="true"></i></span>
                                <span class="mc-row__text">
                                    <b>{Lang::T('Move without the old router')}</b>
                                    <small>{Lang::T('Only if the old router is broken or gone. If it still works, the customer could keep using it.')}</small>
                                </span>
                                <span class="mc-switch__track" aria-hidden="true"></span>
                            </label>
                        </div>
                    </div>
                </div>
            </section>

            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-calendar" aria-hidden="true"></i> {Lang::T('Expires On')}</h3></div>
                </header>
                <div class="st-card-body">
                    <div class="nf__row">
                        <div class="nf__field">
                            <label class="nf__label" for="expiration">{Lang::T('Date')}</label>
                            <input type="date" class="form-control" id="expiration" name="expiration" value="{$v['expiration']|escape}" required>
                        </div>
                        <div class="nf__field">
                            <label class="nf__label" for="time">{Lang::T('Time')}</label>
                            <input type="time" step="1" class="form-control" id="time" name="time" value="{$v['time']|escape}" required>
                        </div>
                    </div>
                </div>
            </section>

            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-bell" aria-hidden="true"></i> {Lang::T('Notification')}</h3></div>
                </header>
                <div class="st-card-body">
                    <div class="mc-rows">
                        <label class="mc-row mc-row--switch">
                            <input type="checkbox" id="notify" name="notify" value="1">
                            <span class="mc-row__icon"><i class="fa fa-paper-plane" aria-hidden="true"></i></span>
                            <span class="mc-row__text">
                                <b>{Lang::T('Send Notification')}</b>
                                <small>{Lang::T('Tell the customer about this change')}</small>
                            </span>
                            <span class="mc-switch__track" aria-hidden="true"></span>
                        </label>
                    </div>
                    <div id="method" class="cw-channels" hidden>
                        <span class="cw-channels__label">{Lang::T('Notification via')}</span>
                        <div class="cw-chips" role="group" aria-label="{Lang::T('Notification via')}">
                            <label class="cw-chip"><input type="checkbox" name="sms" value="1"><span><i class="fa fa-comment" aria-hidden="true"></i> {Lang::T('SMS')}</span></label>
                            <label class="cw-chip"><input type="checkbox" name="wa" value="1"><span><i class="fab fa-whatsapp" aria-hidden="true"></i> WhatsApp</span></label>
                            <label class="cw-chip"><input type="checkbox" name="mail" value="1"><span><i class="fa fa-envelope" aria-hidden="true"></i> {Lang::T('Email')}</span></label>
                            <label class="cw-chip"><input type="checkbox" name="inbox" value="1"><span><i class="fa fa-inbox" aria-hidden="true"></i> {Lang::T('Inbox')}</span></label>
                            <label class="cw-chip"><input type="checkbox" name="push" value="1"><span><i class="fa fa-mobile" aria-hidden="true"></i> {Lang::T('Push')}</span></label>
                        </div>
                        <p class="cw-channels__err" id="methodError" role="alert" hidden><i class="fa fa-exclamation-circle" aria-hidden="true"></i> {Lang::T('Please choose at least one notification channel.')}</p>
                    </div>
                </div>
            </section>
        </div>

        <aside class="nf__side">
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-eye" aria-hidden="true"></i> {Lang::T('Summary')}</h3></div>
                </header>
                <dl class="nf__facts nf-sum" aria-live="polite">
                    <div><dt>{Lang::T('Customer')}</dt><dd>{if $c && $c['id']}<a href="{Text::url('customers/view/', $c['id'])}">{$d['username']|escape}</a>{else}{$d['username']|escape}{/if}</dd></div>
                    <div><dt>{Lang::T('Type')}</dt><dd>{$d['type']|escape}</dd></div>
                    <div><dt>{Lang::T('Created On')}</dt><dd>{Lang::dateAndTimeFormat($d['recharged_on'], $d['recharged_time'])}</dd></div>
                    <div><dt>{Lang::T('Router / Location')}</dt><dd data-sum="router">&ndash;</dd></div>
                    <div><dt>{Lang::T('Service Plan')}</dt><dd data-sum="plan">&ndash;</dd></div>
                    <div><dt>{Lang::T('Expires On')}</dt><dd data-sum="expiry">&ndash;</dd></div>
                    <div><dt>{Lang::T('Status')}</dt><dd data-sum="status">&ndash;</dd></div>
                </dl>
                <footer class="st-card-foot">
                    <a class="ls-btn" href="{Text::url('plan/list')}"><i class="fa fa-times" aria-hidden="true"></i> {Lang::T('Cancel')}</a>
                    {* type=button: the footer script spins every submit button, which fights the confirm dialog; ask() submits the form *}
                    <button type="button" class="ls-btn ls-btn--primary" id="saveEdit"><i class="fa fa-check" aria-hidden="true"></i> {Lang::T('Save Changes')}</button>
                </footer>
            </section>
        </aside>
    </div>
</form>

{literal}
<style>
    body.dark-mode .nf-edit input, .dark .nf-edit input { color-scheme: dark; }
    .nf-edit__gone { margin-top: 12px; }
    .nf-edit .nf-sum s { display: block; font-size: 12px; font-weight: 500; color: var(--ls-muted); }
</style>
<script>
    // jQuery and select2 are loaded by the footer, so this waits for the page
    window.addEventListener('load', function () {
        var form = document.querySelector('form.nf-edit'), $ = window.jQuery, t = form.dataset;
        var el = function (id) { return document.getElementById(id); };
        var places = JSON.parse(t.places), router = el('router'), plan = el('id_plan');
        var here = places.filter(function (p) { return p.here; })[0];
        var old = here.plans.filter(function (p) { return p.now; })[0] || null;
        var first = { expiry: '', wanted: +t.plan };
        var place = function () { return places.filter(function (p) { return p.name === router.value; })[0] || here; };
        var chosen = function () { return place().plans.filter(function (p) { return p.id === +plan.value; })[0] || null; };

        // the plans of the chosen router; the one with the same name as before is chosen, otherwise none
        var fill = function () {
            var list = place().plans, want = chosenId(list);
            plan.innerHTML = '';
            plan.add(new Option(list.length ? t.tPick : t.tNone, ''));
            list.forEach(function (p) {
                plan.add(new Option([p.name, p.price].concat(p.off ? t.tOff : [], p.postpaid ? t.tPostpaid : []).join(' • '), p.id, false, p.id === want));
            });
            el('noPlan').hidden = list.length > 0;
            if ($) $(plan).trigger('change.select2');
            sum();
        };
        var chosenId = function (list) {
            var pick = list.filter(function (p) { return p.id === first.wanted; })[0]
                || (old && list.filter(function (p) { return !p.off && p.name === old.name; })[0]);
            return pick ? pick.id : 0;
        };
        // the new value, with the old one under it when they differ
        var put = function (k, now, was) {
            var dd = form.querySelector('[data-sum="' + k + '"]');
            dd.textContent = now || '–';
            if (was && was !== now) { var s = document.createElement('s'); s.textContent = was; dd.appendChild(s); }
        };
        var when = function () { return el('expiration').value + ' ' + el('time').value; };
        var live = function () { var d = new Date(when().replace(' ', 'T')); return !isNaN(d) && d > new Date(); };
        var moved = function () { return place() !== here; };
        var sum = function () {
            var p = chosen();
            put('router', place().label, here.label);
            put('plan', p ? p.name : '', old ? old.name : '');
            put('expiry', when(), first.expiry);
            put('status', live() ? t.tActive : t.tEnded, t.live ? t.tActive : t.tEnded);
            // only an active plan is on a router: an ended one has nothing to take off
            var move = moved() && place().plans.length > 0 && (!!t.live || live());
            el('moveBox').hidden = !move;
            if (!move) el('old_gone').checked = false;
        };
        var channels = function () {
            el('method').hidden = !el('notify').checked;
            if (!el('notify').checked || form.querySelector('#method input:checked')) el('methodError').hidden = true;
        };
        first.expiry = t.expiry || when();
        form.addEventListener('change', function () { sum(); channels(); });
        if ($) {
            $(router).on('change', fill); // select2 fires jQuery's change
            $(plan).on('change', sum);
        } else {
            router.addEventListener('change', fill);
        }
        fill();
        channels();
        el('saveEdit').addEventListener('click', function () {
            if (!form.reportValidity()) return;
            if (el('notify').checked && !form.querySelector('#method input:checked')) {
                el('methodError').hidden = false;
                form.querySelector('#method input').focus();
                return;
            }
            ask(this, moved() ? t.tMove + ' ' + place().label + '? ' + (t.live ? t.tCut : '') : t.tSave);
        });
    });
</script>
{/literal}

{include file="sections/footer.tpl"}
