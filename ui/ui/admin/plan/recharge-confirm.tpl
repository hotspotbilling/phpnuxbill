{include file="sections/header.tpl"}
<!-- plan-recharge-confirm -->
{*
    Confirm a recharge, before anything is charged (plan.php recharge-confirm, and customers.php recharge from the customer's page,
    which sets $back). recharge-post reads id_customer, plan, server, using, svoucher (a one-time token) and csrf_token. $abills:
    the customer's extra bills, "cost" each time or "cost:times left"; $add_cost their sum. A free recharge (zero) charges none.
*}
{$paid = $plan['price'] + $add_cost + $tax|default:0}
{$chosen = $using|default:''}
<form class="ls st mc nf nf-pay nf-confirm" method="post" role="form" autocomplete="off" action="{Text::url('plan/recharge-post')}"
    data-total="{Lang::moneyFormat($paid)|escape}" data-zero="{Lang::moneyFormat(0)|escape}"
    data-short="{if $cust['balance'] < $paid}1{/if}" data-ask="{Lang::T('Continue the Recharge process')|escape}?">
    <input type="hidden" name="id_customer" value="{$cust['id']|escape}">
    <input type="hidden" name="plan" value="{$plan['id']|escape}">
    <input type="hidden" name="server" value="{$server|escape}">
    <input type="hidden" name="svoucher" value="{App::getToken()}">
    <input type="hidden" name="csrf_token" value="{$csrf_token}">
    <div class="nf__grid">
        <div class="nf__main">
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-user" aria-hidden="true"></i> {Lang::T('Customer')}</h3></div>
                    <a class="ls-btn ls-btn--sm" href="{Text::url('customers/view/', $cust['id'])}">{Lang::T('View')}</a>
                </header>
                <div class="st-card-body">
                    <dl class="nf__facts nf-confirm__facts">
                        <div><dt>{Lang::T('Username')}</dt><dd>{$cust['username']|escape}</dd></div>
                        {if $cust['fullname'] neq '' && $cust['fullname'] neq $cust['username']}<div><dt>{Lang::T('Name')}</dt><dd>{$cust['fullname']|escape}</dd></div>{/if}
                        {if $cust['phonenumber'] neq ''}<div><dt>{Lang::T('Phone Number')}</dt><dd>{$cust['phonenumber']|escape}</dd></div>{/if}
                        {if $cust['email'] neq ''}<div><dt>{Lang::T('Email')}</dt><dd>{$cust['email']|escape}</dd></div>{/if}
                        {if $cust['address'] neq ''}<div><dt>{Lang::T('Address')}</dt><dd>{$cust['address']|escape}</dd></div>{/if}
                        <div><dt>{Lang::T('Balance')}</dt><dd>{Lang::moneyFormat($cust['balance'])}</dd></div>
                    </dl>
                </div>
            </section>

            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-wifi" aria-hidden="true"></i> {Lang::T('Plan')}</h3></div>
                </header>
                <div class="st-card-body">
                    <dl class="nf__facts nf-confirm__facts">
                        <div><dt>{Lang::T('Plan Name')}</dt><dd>{$plan['name_plan']|escape}</dd></div>
                        <div><dt>{Lang::T('Location')}</dt><dd>{if $plan['is_radius']}Radius{else}{$server|escape}{/if}</dd></div>
                        <div><dt>{Lang::T('Type')}</dt><dd>{if $plan['prepaid'] eq 'yes'}{Lang::T('Prepaid')}{else}{Lang::T('Postpaid')}{/if} {$plan['type']|escape}</dd></div>
                        {if $plan['id_bw']}<div><dt>{Lang::T('Bandwidth')}</dt><dd api-get-text="{Text::url('autoload/bw_name/', $plan['id_bw'])}">&ndash;</dd></div>{/if}
                        <div><dt>{Lang::T('Plan Validity')}</dt><dd>{$plan['validity']|escape} {Lang::T($plan['validity_unit'])|escape}</dd></div>
                    </dl>
                </div>
            </section>
        </div>

        <aside class="nf__side">
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-credit-card" aria-hidden="true"></i> {Lang::T('Payment')}</h3></div>
                </header>
                <div class="st-card-body">
                    <div class="nf__field">
                        <label class="nf__label" for="using">{Lang::T('Payment via')}</label>
                        <select id="using" name="using" class="form-control" required>
                            {foreach $usings as $us}
                                <option value="{trim($us)|escape}" {if $chosen eq trim($us)}selected{/if}>{trim(ucWords($us))|escape}</option>
                            {/foreach}
                            {if $_c['enable_balance'] eq 'yes'}
                                <option value="balance" {if $chosen eq 'balance'}selected{/if}>{Lang::T('Customer Balance')}</option>
                            {/if}
                            {if in_array($_admin['user_type'],['SuperAdmin','Admin'])}
                                <option value="zero" {if $chosen eq 'zero'}selected{/if}>{$_c['currency_code']|escape} 0</option>
                            {/if}
                        </select>
                        <p class="cw-channels__err" id="shortBalance" role="alert" hidden><i class="fa fa-exclamation-circle" aria-hidden="true"></i>
                            {Lang::T('The balance is not enough for this recharge.')}</p>
                    </div>
                </div>
                <dl class="nf__facts nf-sum" aria-live="polite">
                    <div data-paid><dt>{Lang::T('Plan Price')}</dt><dd>{Lang::moneyFormat($plan['price'])}</dd></div>
                    {if $add_cost != 0}
                        {foreach $abills as $k => $v}
                            {$part = explode(':', $v)}
                            {if !isset($part[1]) || $part[1] > 0}
                                <div data-paid><dt>{$k|escape}{if isset($part[1])} <small>({$part[1]|escape} {Lang::T('left')})</small>{/if}</dt><dd>{Lang::moneyFormat($part[0])}</dd></div>
                            {/if}
                        {/foreach}
                    {/if}
                    {if !empty($tax)}<div data-paid><dt>{Lang::T('Tax')}</dt><dd>{Lang::moneyFormat($tax)}</dd></div>{/if}
                    <div class="nf-confirm__total"><dt>{Lang::T('Total')}</dt><dd id="total">{Lang::moneyFormat($paid)}</dd></div>
                    {if $cust['balance'] >= $paid}<div id="balanceAfter" hidden><dt>{Lang::T('Balance after')}</dt><dd>{Lang::moneyFormat($cust['balance'] - $paid)}</dd></div>{/if}
                </dl>
                <footer class="st-card-foot">
                    <a class="ls-btn" href="{Text::url($back|default:'plan/recharge')}"><i class="fa fa-times" aria-hidden="true"></i> {Lang::T('Cancel')}</a>
                    {* type=button: the footer script spins every submit button, which fights the confirm dialog; ask() submits the form *}
                    <button type="button" class="ls-btn ls-btn--primary" id="payNow"><i class="fa fa-bolt" aria-hidden="true"></i> {Lang::T('Recharge')}</button>
                </footer>
            </section>
        </aside>
    </div>
</form>

{literal}
<style>
    .nf-confirm__facts { gap: 0; margin: -6px 0; }
    .nf-confirm__facts > div { padding: 10px 0; font-size: 13.5px; }
    .nf-confirm__facts > div + div { border-top: 1px solid var(--ls-line); }
    .nf-confirm [hidden] { display: none !important; }
    .nf-confirm__total { align-items: baseline; margin-top: 4px; padding-top: 12px; border-top: 1px solid var(--ls-line); }
    .nf-confirm .nf-confirm__total dt { font-weight: 600; color: var(--ls-ink); }
    .nf-confirm .nf-confirm__total dd { font-size: 20px; font-weight: 700; }
</style>
<script>
    // the total follows the way it is paid: nothing for a free recharge, and the balance must cover it
    (function () {
        var form = document.querySelector('form.nf-confirm'), using = document.getElementById('using'), pay = document.getElementById('payNow');
        var after = document.getElementById('balanceAfter');
        var show = function () {
            var free = using.value === 'zero', bal = using.value === 'balance', short = bal && !!form.dataset.short;
            document.getElementById('total').textContent = free ? form.dataset.zero : form.dataset.total;
            form.querySelectorAll('[data-paid]').forEach(function (e) { e.hidden = free; });
            if (after) after.hidden = !bal;
            document.getElementById('shortBalance').hidden = !short;
            pay.disabled = short;
        };
        using.addEventListener('change', show);
        window.addEventListener('pageshow', show); // the browser puts a chosen option back after Back
        show();
        pay.addEventListener('click', function () {
            if (form.reportValidity()) ask(this, form.dataset.ask + ' ' + document.getElementById('total').textContent);
        });
    })();
</script>
{/literal}

{include file="sections/footer.tpl"}
