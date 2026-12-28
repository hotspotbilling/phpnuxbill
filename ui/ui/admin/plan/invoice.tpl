{$_title = Lang::T('Invoice')}
{include file="sections/header.tpl"}
<!-- plan-invoice -->
{*
    One invoice (tbl_transactions row $in): shown after a recharge, refill or deposit, and from the reports (plan/view/<id>).
    Package::createInvoice() assigns $in, $seller, $invoice (the text receipt, as it is printed), $whatsapp (the same, for a
    message), $invoice_cust, $public_url and $logo. plan/print reads id, or content for the text receipt.
*}
<script src="{$app_url}/ui/ui/scripts/jspdf.min.js"></script>
{$paidBy = explode(' - ', $in['method'], 2)}
{$waPhone = ''}
{if $invoice_cust}{$waPhone = preg_replace('/\D+/', '', Lang::phoneFormat($invoice_cust['phonenumber']))}{/if}
<div class="ls st mc nf nf-inv">
    <div class="nf__grid">
        <div class="nf__main">
            <section class="ls-card">
                <header class="nf-inv__head">
                    <div class="nf-inv__from">
                        {if !empty($logo)}<img src="{$app_url}/{$logo|escape}" alt="">{/if}
                        <div>
                            <b>{$_c['CompanyName']|escape}</b>
                            {if $_c['address'] neq ''}<small>{$_c['address']|escape|nl2br}</small>{/if}
                            {if $_c['phone'] neq ''}<small>{$_c['phone']|escape}</small>{/if}
                        </div>
                    </div>
                    <div class="nf-inv__no">
                        <b>{$in['invoice']|escape}</b>
                        <small>{Lang::dateAndTimeFormat($in['recharged_on'], $in['recharged_time'])}</small>
                        <span class="ls-pill ls-pill--active">{Lang::T('Paid')}</span>
                    </div>
                </header>
                <div class="nf-inv__cols">
                    <dl class="nf__facts nf-inv__facts">
                        <div class="nf-inv__title"><dt>{Lang::T('Customer')}</dt></div>
                        {if $invoice_cust && $invoice_cust['fullname'] neq '' && $invoice_cust['fullname'] neq $in['username']}
                            <div><dt>{Lang::T('Full Name')}</dt><dd>{$invoice_cust['fullname']|escape}</dd></div>
                        {/if}
                        <div><dt>{Lang::T('Username')}</dt><dd>{if $invoice_cust}<a href="{Text::url('customers/view/', $invoice_cust['id'])}">{$in['username']|escape}</a>{else}{$in['username']|escape}{/if}</dd></div>
                        <div><dt>{Lang::T('Sales')}</dt><dd>{$seller|escape}</dd></div>
                    </dl>
                    <dl class="nf__facts nf-inv__facts">
                        <div class="nf-inv__title"><dt>{Lang::T('Plan')}</dt></div>
                        <div><dt>{Lang::T('Type')}</dt><dd>{$in['type']|escape}</dd></div>
                        {if $in['type'] neq 'Balance'}
                            {if $in['routers'] neq ''}<div><dt>{Lang::T('Location')}</dt><dd>{if $in['routers'] eq 'radius'}Radius{else}{$in['routers']|escape}{/if}</dd></div>{/if}
                            <div><dt>{Lang::T('Expires On')}</dt><dd>{Lang::dateAndTimeFormat($in['expiration'], $in['time'])}</dd></div>
                        {/if}
                    </dl>
                </div>
                {* the note: "name : amount" lines are what the total is made of (extra bills, then the plan), any other line is text *}
                {$parts = []}{$texts = []}
                {foreach explode("\n", str_replace("\r", '', $in['note']|default:'')) as $line}
                    {if strpos($line, ' : ') !== false}{$parts[] = explode(' : ', $line, 2)}{elseif trim($line) neq ''}{$texts[] = $line}{/if}
                {/foreach}
                <dl class="nf__facts nf-inv__sum">
                    {if $parts}
                        {foreach $parts as $part}<div><dt>{$part[0]|escape}</dt><dd>{$part[1]|escape}</dd></div>{/foreach}
                    {else}
                        <div><dt>{$in['plan_name']|escape}</dt><dd>{Lang::moneyFormat($in['price'])}</dd></div>
                    {/if}
                    <div class="nf-inv__total"><dt>{Lang::T('Total')}</dt><dd>{Lang::moneyFormat($in['price'])}</dd></div>
                    <div><dt>{Lang::T('Payment via')}</dt><dd>{$paidBy[0]|escape}{if !empty($paidBy[1])} <small>({$paidBy[1]|escape})</small>{/if}</dd></div>
                </dl>
                {if $texts}<p class="nf-inv__note">{"\n"|implode:$texts|escape|nl2br}</p>{/if}
                {if $_c['note'] neq ''}<p class="nf-inv__note">{$_c['note']|escape|nl2br}</p>{/if}
            </section>

            <details class="ls-card nf-inv__text">
                <summary><i class="fa fa-file" aria-hidden="true"></i> {Lang::T('Text receipt')} <small>{Lang::T('What is printed on a receipt printer and sent by WhatsApp')}</small></summary>
                <pre>{$invoice|escape}</pre>
            </details>
        </div>

        <aside class="nf__side">
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-paper-plane" aria-hidden="true"></i> {Lang::T('Send')}</h3></div>
                </header>
                <div class="st-card-body nf-inv__acts">
                    {if $invoice_cust}
                        <a class="ls-btn" href="{Text::url('plan/view/', $in['id'], '/send')}"
                            onclick="return ask(this, '{Lang::T('Send this invoice to the customer')|escape:'javascript'|escape}?')"><i class="fa fa-envelope" aria-hidden="true"></i> {Lang::T('Send to customer')}</a>
                    {/if}
                    <a class="ls-btn" href="https://api.whatsapp.com/send/?{if strlen($waPhone) > 7}phone={$waPhone}&amp;{/if}text={$whatsapp}" target="_blank" rel="noopener"><i class="fab fa-whatsapp" aria-hidden="true"></i> WhatsApp</a>
                    <div class="nf-inv__link">
                        <input type="text" class="form-control" id="invLink" readonly value="{$public_url|escape}" aria-label="{Lang::T('Invoice link')}">
                        <button type="button" class="ls-btn" id="invCopy" title="{Lang::T('Copy')}" aria-label="{Lang::T('Copy')}"><i class="fa fa-copy" aria-hidden="true"></i></button>
                    </div>
                    <p class="nf__hint">{Lang::T('Anyone with this link can see the invoice.')}</p>
                </div>
            </section>
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-print" aria-hidden="true"></i> {Lang::T('Print')}</h3></div>
                </header>
                <form class="st-card-body nf-inv__acts" method="post" action="{Text::url('plan/print')}" target="_blank">
                    <input type="hidden" name="id" value="{$in['id']}">
                    <textarea id="formcontent" name="content" hidden>{$invoice|escape}</textarea>
                    <button type="button" class="ls-btn" id="invPdf"><i class="fa fa-download" aria-hidden="true"></i> {Lang::T('Download PDF')}</button>
                    <a class="ls-btn" href="{Text::url('plan/print/', $in['id'])}" target="_blank"><i class="fa fa-print" aria-hidden="true"></i> {Lang::T('Print invoice')}</a>
                    {* not a submit button: the footer script spins those until the page changes, and this one opens a new tab *}
                    <button type="button" class="ls-btn" onclick="this.form.submit()"><i class="fa fa-file" aria-hidden="true"></i> {Lang::T('Print text receipt')}</button>
                    <a class="ls-btn hidden-md hidden-lg" href="nux://print?text={urlencode($invoice)}"><i class="fa fa-mobile" aria-hidden="true"></i> NuxPrint</a>
                    <a class="nf-inv__app hidden-xs hidden-sm" href="https://github.com/hotspotbilling/android-printer" target="_blank" rel="noopener">{Lang::T('Print from an Android phone')} (NuxPrint)</a>
                </form>
                <footer class="st-card-foot">
                    <a class="ls-btn" href="{Text::url('plan/recharge')}"><i class="fa fa-bolt" aria-hidden="true"></i> {Lang::T('Recharge')}</a>
                    <a class="ls-btn ls-btn--primary" href="{Text::url('plan/list')}"><i class="fa fa-check" aria-hidden="true"></i> {Lang::T('Finish')}</a>
                </footer>
            </section>
        </aside>
    </div>
</div>

<script>
    var invoicePdf = {
        cols: {$_c['printer_cols']|default:37|intval}, name: '{$in['invoice']|escape:'javascript'}.pdf', paid: '{$app_url}/system/uploads/paid.png',
        logo: {if !empty($logo)}{ src: '{$app_url}/{$logo|escape:'javascript'}', w: {$wlogo|intval}, h: {$hlogo|intval} }{else}null{/if}
    };
</script>
{literal}
<style>
    .nf-inv__head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 16px; padding: 22px; border-bottom: 1px solid var(--ls-line); }
    .nf-inv__from { display: flex; gap: 14px; align-items: center; min-width: 0; }
    .nf-inv__from img { max-width: 120px; max-height: 56px; }
    .nf-inv__head b { display: block; font-size: 18px; color: var(--ls-ink); overflow-wrap: anywhere; }
    .nf-inv__head small { display: block; margin-top: 2px; font-size: 12.5px; color: var(--ls-muted); }
    .nf-inv__no { text-align: right; }
    .nf-inv__no .ls-pill { display: inline-block; margin-top: 8px; }
    .nf-inv__cols { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 32px; padding: 20px 22px; }
    .nf-inv .nf-inv__title dt { font-size: 13.5px; font-weight: 700; color: var(--ls-ink); }
    .nf-inv__sum { margin: 0 22px 20px; padding: 16px 18px; border-radius: 10px; background: var(--ls-soft); }
    .nf-inv__sum dd { font-variant-numeric: tabular-nums; }
    .nf-inv__sum small { font-weight: 500; color: var(--ls-muted); }
    .nf-inv__total { align-items: baseline; padding: 10px 0; border: solid var(--ls-line); border-width: 1px 0; }
    .nf-inv .nf-inv__total dt { font-weight: 600; color: var(--ls-ink); }
    .nf-inv .nf-inv__total dd { font-size: 22px; font-weight: 700; }
    .nf-inv__note { margin: 0 22px 20px; font-size: 13px; color: var(--ls-muted); overflow-wrap: anywhere; }
    .nf-inv__text > summary { padding: 14px 18px; font-weight: 600; color: var(--ls-ink); cursor: pointer; }
    .nf-inv__text > summary small { margin-left: 6px; font-weight: 400; color: var(--ls-muted); }
    .nf-inv__text pre { margin: 0; padding: 16px; border: 0; border-top: 1px solid var(--ls-line); border-radius: 0; background: transparent; color: var(--ls-ink); font-size: 12.5px; text-align: center; overflow-x: auto; }
    .nf-inv__acts { display: flex; flex-direction: column; gap: 8px; }
    .nf .st-card-body.nf-inv__acts > * + * { margin-top: 0; }
    .nf-inv__acts .ls-btn { justify-content: center; }
    .nf-inv__link { display: flex; gap: 8px; }
    .nf-inv__link input { flex: 1; min-width: 0; }
    .nf-inv__link .ls-btn { flex: none; width: 40px; height: 40px; padding: 0; }
    .nf-inv__app { font-size: 12px; text-align: center; }
    @media (max-width: 600px) {
        .nf-inv__cols { grid-template-columns: minmax(0, 1fr); gap: 18px; }
        .nf-inv__no { text-align: left; }
    }
</style>
<script>
    (function () {
        var link = document.getElementById('invLink'), copy = document.getElementById('invCopy');
        link.addEventListener('click', function () { link.select(); });
        copy.addEventListener('click', function () {
            var done = function () {
                copy.innerHTML = '<i class="fa fa-check" aria-hidden="true"></i>';
                setTimeout(function () { copy.innerHTML = '<i class="fa fa-copy" aria-hidden="true"></i>'; }, 1500);
            };
            // the clipboard is only there on https; the old way elsewhere
            var old = function () { link.select(); if (document.execCommand('copy')) done(); };
            if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(link.value).then(done, old); else old();
        });

        // the text receipt as a PDF of its own size, with the logo above and the paid stamp behind it
        var picture = function (src) {
            return new Promise(function (ok) {
                if (!src) return ok(null);
                var i = new Image();
                i.onload = function () { ok(i); };
                i.onerror = function () { ok(null); };
                i.src = src;
            });
        };
        document.getElementById('invPdf').addEventListener('click', function () {
            var o = invoicePdf, text = document.getElementById('formcontent').value;
            Promise.all([picture(o.logo && o.logo.src), picture(o.paid)]).then(function (pic) {
                var w = Math.round(o.cols * 9.6), top = 0;
                var lw = w / 2, lh = o.logo ? Math.ceil(o.logo.h * (lw / o.logo.w)) : 0;
                if (pic[0]) top = lh + 10;
                var h = 14 * text.split('\n').length + top + 40;
                var doc = new jsPDF(w > h ? 'l' : 'p', 'px', [w, h]);
                try { if (pic[0]) doc.addImage(pic[0], 'PNG', (w - lw) / 2, 10, lw, lh); } catch (e) { }
                try { if (pic[1]) doc.addImage(pic[1], 'PNG', (w - 200) / 2, (h - 145) / 2, 200, 145); } catch (e) { }
                doc.setFont('Courier');
                doc.setFontSize(16);
                doc.text(text, w / 2, top + 30, 'center');
                doc.save(o.name);
            });
        });
    })();
</script>
{/literal}
{include file="sections/footer.tpl"}
