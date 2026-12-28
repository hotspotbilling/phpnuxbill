{include file="sections/header.tpl"}
{* Data Usage report: who used the most in a day, a month or any dates (DataUsage::report()) *}
<link rel="stylesheet" href="{$app_url}/ui/ui/styles/data-usage.css?2026.12.25" />

<div class="ls rf rp">
    {if !$usage_on}
    <div class="ls-card"><div class="ls-empty"><b>{Lang::T('Data usage is not being counted')}</b>{Lang::T('Turn on Count Data Usage in Settings, General Settings, Data Usage.')}</div></div>
    {/if}
    <div class="ls-tabs" role="tablist" aria-label="{Lang::T('Quick ranges')}">
        {foreach $ranges as $k => $rg}
        <a class="ls-tab{if $range == $k} is-on{/if}" href="{Text::url('reports/data-usage&from=', $rg[1], '&to=', $rg[2], $keep)}">{$rg[0]}</a>
        {/foreach}
    </div>

    <div class="ls-card" style="margin-bottom: 16px">
        <div class="du du-pad">{include file="widget/data-usage-chart.tpl" chart=$chart chart_title=$title_range}</div>
    </div>

    <div class="ls-card">
        <form id="site-search" class="ls-bar" method="get" action="{Text::url('reports/data-usage')}">
            <input type="hidden" name="_route" value="reports/data-usage">
            <div class="ls-search">
                <i class="fa fa-search" aria-hidden="true"></i>
                <input type="search" autocomplete="off" name="q" value="{$f['q']|escape}" placeholder="{Lang::T('Username or name')}" aria-label="{Lang::T('Customer')}">
            </div>
            <label class="ls-field du-field"><span>{Lang::T('From')}</span><input type="date" name="from" value="{$f['from']}"></label>
            <label class="ls-field du-field"><span>{Lang::T('To')}</span><input type="date" name="to" value="{$f['to']}"></label>
            <label class="ls-field"><span>{Lang::T('Type')}</span><select name="type">
                <option value="">{Lang::T('All')}</option>
                {foreach ['Hotspot', 'PPPOE', 'VPN'] as $t}<option value="{$t}"{if $f['type'] == $t} selected{/if}>{$t}</option>{/foreach}
            </select></label>
            <label class="ls-field"><span>{Lang::T('Routers')}</span><select name="router">
                <option value="">{Lang::T('All')}</option>
                {foreach $routers as $r}<option value="{$r|escape}"{if $f['router'] == $r} selected{/if}>{$r|escape}</option>{/foreach}
            </select></label>
            <button class="ls-btn ls-btn--primary" type="submit"><i class="fa fa-search" aria-hidden="true"></i> {Lang::T('Search')}</button>
            <a class="ls-btn" href="{Text::url('reports/data-usage')}"><i class="fa fa-undo" aria-hidden="true"></i> {Lang::T('Reset')}</a>
            <small class="rp-bar__count ls-dim">{$total|number_format} {if $total == 1}{Lang::T('customer')}{else}{Lang::T('customers')}{/if}</small>
        </form>
        <div class="ls-scroll">
            <table class="ls-table">
                <thead><tr>
                    <th class="ls-num">#</th>
                    <th>{Lang::T('Customer')}</th>
                    <th>{Lang::T('Type')}</th>
                    <th>{Lang::T('Routers')}</th>
                    <th class="ls-num">{Lang::T('Download')}</th>
                    <th class="ls-num">{Lang::T('Upload')}</th>
                    <th class="ls-num">{Lang::T('Total')}</th>
                    <th class="ls-num">{Lang::T('Share')}</th>
                </tr></thead>
                <tbody>
                    {foreach $rows as $r}
                    <tr>
                        <td data-label="#" class="ls-num ls-dim du-rank">{$offset + $r@iteration}</td>
                        <td data-label="{Lang::T('Customer')}" class="rp-cust">
                            {if $r['found']}<a class="ls-strong" href="{Text::url('customers/view/')}{$r['found']}">{$r['username']|escape}</a>{if $r['fullname']}<small class="ls-dim">{$r['fullname']|escape}</small>{/if}
                            {else}<span class="ls-strong">{$r['username']|escape}</span><small class="ls-dim">{if $r['customer_id'] == 0}{Lang::T('Voucher')}{else}{Lang::T('Deleted customer')}{/if}</small>{/if}
                        </td>
                        <td data-label="{Lang::T('Type')}">{$r['types']|escape}</td>
                        <td data-label="{Lang::T('Routers')}" class="ls-dim">{$r['routers']|escape}</td>
                        <td data-label="{Lang::T('Download')}" class="ls-num">{DataUsage::format($r['download'])}</td>
                        <td data-label="{Lang::T('Upload')}" class="ls-num">{DataUsage::format($r['upload'])}</td>
                        <td data-label="{Lang::T('Total')}" class="ls-num"><b>{DataUsage::format($r['total'])}</b></td>
                        <td data-label="{Lang::T('Share')}" class="ls-num ls-dim">{if $chart['total'] > 0}{number_format($r['total'] / $chart['total'] * 100, 1)}%{/if}</td>
                    </tr>
                    {foreachelse}
                    <tr class="ls-none"><td colspan="8"><div class="ls-empty"><b>{Lang::T('No data usage has been counted for these days.')}</b></div></td></tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
        <div class="rp-pager">{include file="pagination.tpl"}</div>
    </div>
</div>

{include file="sections/footer.tpl"}
