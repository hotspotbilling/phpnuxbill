{include file="sections/header.tpl"}
{* a FreeRADIUS account of its own for customers with another PPPoE username (RadiusAccount): the choice, who it is about, and moving them *}

<div class="ls">
    {if !$ready}
    <div class="alert alert-warning">{Lang::T('Run the database update first.')} <a class="alert-link" href="{$app_url}/update.php">{Lang::T('Update database')}</a></div>
    {else}
    <div class="ls-card" style="padding:18px 20px">
        <h3 style="margin:0 0 8px;font-size:17px">{Lang::T('Give the PPPoE username its own RADIUS account')}
            <span class="ls-pill {if $on}ls-pill--active{else}ls-pill--inactive{/if}">{if $on}{Lang::T('On')}{else}{Lang::T('Off')}{/if}</span></h3>
        <p><b>{Lang::T('Off')}:</b> {Lang::T('a customer has one account, under the main username. The Hotspot and PPPoE plans share it, so the newest plan replaces the speed, limit and expiry of the other, and the PPPoE username is not used.')}</p>
        <p><b>{Lang::T('On')}:</b> {Lang::T('the main username is for Hotspot and the PPPoE username is for PPPoE. Each plan keeps its own speed, limit and expiry.')}</p>
        <p class="ls-dim">{Lang::T('Using the FreeRADIUS from our Docker setup? Update the database, then rebuild that container once before you turn this on. Any other FreeRADIUS needs no change.')}</p>
        <form method="post" action="{Text::url('radius/pppoe-accounts-save')}">
            <input type="hidden" name="token" value="{$token}">
            {if $on}
            <p class="ls-dim">{Lang::T('Turning this off puts the plans back on one account. Routers must then sign in to PPPoE with the main username again.')}</p>
            <button type="submit" class="ls-btn" name="on" value="no" onclick="return ask(this, '{Lang::T('Turn it off?')|escape:'javascript'}')">{Lang::T('Turn off')}</button>
            {else}
            {if $total}
            <p>{Lang::T('Before you turn it on: the PPPoE router of each customer below must sign in with the PPPoE username and PPPoE password. One that still uses the main username stops connecting when the customer is moved.')}</p>
            {/if}
            <p><label style="font-weight:400"><input type="checkbox" name="sure" value="yes" required> {Lang::T('I have checked the list below')}</label></p>
            <button type="submit" class="ls-btn ls-btn--primary" name="on" value="yes">{Lang::T('Turn on')}</button>
            {if !isset($_c['radius_pppoe_account'])}<button type="submit" class="ls-btn" name="on" value="no" formnovalidate>{Lang::T('Keep it off and hide the notice')}</button>{/if}
            {/if}
        </form>
    </div>

    <div class="ls-card" style="margin-top:16px">
        <div class="ls-bar" style="justify-content:space-between">
            <b>{Lang::T('Customers with another PPPoE username')}: {$total}</b>
            {if $to_move}<button type="button" class="ls-btn ls-btn--primary" id="moveAll">{if $on}{Lang::T('Move all')}{else}{Lang::T('Put all back')}{/if}</button>{/if}
        </div>
        <div id="moveSaid" role="status" aria-live="polite" style="padding:0 20px"></div>
        <div class="ls-scroll">
            <table class="ls-table">
                <thead>
                    <tr>
                        <th>{Lang::T('Customer')}</th>
                        <th>{Lang::T('PPPoE Username')}</th>
                        <th>{Lang::T('Plans')}</th>
                        <th>{Lang::T('PPPoE connected now as')}</th>
                        <th>{Lang::T('Account')}</th>
                        <th class="ls-end">{Lang::T('Manage')}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $rows as $r}
                    <tr>
                        <td data-label="{Lang::T('Customer')}"><a href="{Text::url('customers/view/', $r['id'])}"><b class="ls-strong">{$r['username']|escape}</b></a> <span class="ls-dim">{$r['fullname']|escape}</span></td>
                        <td data-label="{Lang::T('PPPoE Username')}">{$r['pppoe']|escape}</td>
                        <td data-label="{Lang::T('Plans')}">{if $r['both']}{Lang::T('Hotspot and PPPoE')}{else}PPPoE{/if}</td>
                        <td data-label="{Lang::T('PPPoE connected now as')}">{if $r['by_login']}{$r['username']|escape} <span class="ls-pill ls-pill--banned">{Lang::T('Change on the router')}</span>{elseif $r['by_pppoe']}{$r['pppoe']|escape}{else}<span class="ls-dim">{Lang::T('Not connected')}</span>{/if}</td>
                        <td data-label="{Lang::T('Account')}">
                            {if $r['state'] eq 'own'}<span class="ls-pill ls-pill--active">{Lang::T('Own account')}</span>
                            {elseif $r['state'] eq 'wait'}<span class="ls-pill ls-pill--inactive">{Lang::T('Not moved yet')}</span>
                            {elseif $r['state'] eq 'back'}<span class="ls-pill ls-pill--inactive">{Lang::T('Not put back yet')}</span>
                            {elseif $r['state'] eq 'taken'}<span class="ls-pill ls-pill--banned">{Lang::T('Name used by someone else')}</span>
                            {else}<span class="ls-dim">{Lang::T('Shared')}</span>{/if}</td>
                        <td class="ls-end">{if $r['state'] eq 'wait' || $r['state'] eq 'back'}<button type="button" class="ls-btn ls-btn--sm" data-move="{$r['id']}">{if $r['state'] eq 'wait'}{Lang::T('Move')}{else}{Lang::T('Put back')}{/if}</button>{elseif $r['state'] eq 'taken'}<a class="ls-btn ls-btn--sm" href="{Text::url('customers/edit/', $r['id'])}">{Lang::T('Edit')}</a>{/if}</td>
                    </tr>
                    {foreachelse}
                    <tr class="ls-none"><td colspan="6"><div class="ls-empty"><b>{Lang::T('No customer has another PPPoE username')}</b></div></td></tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
        {include file="pagination.tpl"}
    </div>
    {/if}
</div>

<script>
(function () {
    var url = '{Text::url('radius/pppoe-accounts-move')}', token = '{$token}', said = document.getElementById('moveSaid');
    var any = document.querySelectorAll('[data-move]'), all = document.getElementById('moveAll');
    function line(text, bad) {
        var p = document.createElement('p');
        p.textContent = text;
        if (bad) { p.className = 'text-danger'; }
        said.appendChild(p);
        return p;
    }
    function run(id) {
        var done = 0, failed = 0, now = line('{Lang::T('Working...')|escape:'javascript'}');
        document.querySelectorAll('[data-move], #moveAll').forEach(function (b) { b.disabled = true; });
        (function next(after) {
            var f = new FormData();
            f.append('token', token); f.append('after', after);
            if (id) { f.append('id', id); }
            fetch(url, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
                if (!d.ok) { throw new Error(d.message); }
                done += d.moved; failed += d.errors.length;
                d.errors.forEach(function (e) { line(e, true); });
                now.textContent = '{Lang::T('Done')|escape:'javascript'}: ' + done;
                if (d.more) { return next(d.after); }
                if (!failed) { location.reload(); }
            }).catch(function (e) { line(e.message, true); document.querySelectorAll('[data-move], #moveAll').forEach(function (b) { b.disabled = false; }); });
        })(0);
    }
    any.forEach(function (b) { b.addEventListener('click', function () { run(b.getAttribute('data-move')); }); });
    if (all) { all.addEventListener('click', function () { run(''); }); }
})();
</script>

{include file="sections/footer.tpl"}
