{include file="customer/header.tpl"}
<!-- user-data-usage: the customer's own usage in detail (controllers/usage.php) -->
<link rel="stylesheet" href="{$app_url}/ui/ui/styles/data-usage.css?2026.12.25" />

<div class="du du-page">
    <nav class="du-ranges" aria-label="{Lang::T('Quick ranges')}">
        {foreach $ranges as $k => $r}
        <a href="{Text::url('usage&from=', $r[1], '&to=', $r[2], $keep)}"{if $range == $k} class="is-on" aria-current="true"{/if}>{$r[0]}</a>
        {/foreach}
    </nav>

    <div class="row">
        {* the plans come first on a phone, and beside the rest on a wide screen *}
        <div class="col-md-4 col-md-push-8">
            <div class="box box-primary box-solid">
                <div class="box-header"><h3 class="box-title">{Lang::T('Your plans now')}</h3></div>
                <div class="du-pad du-plans">
                    {include file="widget/data-usage-plans.tpl" plans=$plans}
                    {if !$plans}<p class="du-dim">{Lang::T('You have no active plan whose data is counted.')} <a href="{Text::url('order/package')}">{Lang::T('Buy Package')}</a></p>{/if}
                </div>
            </div>
        </div>

        <div class="col-md-8 col-md-pull-4">
            <div class="box box-primary box-solid">
                <div class="du-pad">
                    <form class="du-filter" method="get" action="{Text::url('usage')}">
                        <input type="hidden" name="_route" value="usage">
                        <label>{Lang::T('From')}<input type="date" name="from" value="{$from}" max="{$today}"></label>
                        <label>{Lang::T('To')}<input type="date" name="to" value="{$to}" max="{$today}"></label>
                        {if count($details['types']) > 1 || $type}
                        <label>{Lang::T('Type')}<select name="type">
                            <option value="">{Lang::T('All')}</option>
                            {foreach ['Hotspot' => 'Hotspot', 'PPPOE' => 'PPPoE', 'VPN' => 'VPN'] as $v => $n}<option value="{$v}"{if $type == $v} selected{/if}>{$n}</option>{/foreach}
                        </select></label>
                        {/if}
                        <button type="submit" class="btn btn-primary">{Lang::T('Show')}</button>
                    </form>

                    <dl class="du-stats">
                        <div><dt>{Lang::T('Total')}</dt><dd>{DataUsage::format($details['chart']['total'])}</dd></div>
                        <div><dt>{Lang::T('Download')}</dt><dd>{DataUsage::format($details['chart']['download'])}</dd></div>
                        <div><dt>{Lang::T('Upload')}</dt><dd>{DataUsage::format($details['chart']['upload'])}</dd></div>
                        <div><dt>{Lang::T('Daily average')}</dt><dd>{DataUsage::format($details['average'])}</dd></div>
                        <div><dt>{Lang::T('Busiest day')}</dt><dd>{if $details['busiest']}{DataUsage::format($details['busiest']['total'])}<small>{Lang::dateFormat($details['busiest']['day'])}</small>{else}&ndash;{/if}</dd></div>
                    </dl>
                    {include file="widget/data-usage-chart.tpl" chart=$details['chart'] chart_title=$title_range no_table=true}
                </div>
            </div>

            {if $details['chart']['total'] > 0}
            <div class="box box-primary box-solid" id="du-list">
                <div class="box-header"><h3 class="box-title">{if $details['monthly']}{Lang::T('Month by month')}{else}{Lang::T('Day by day')}{/if}</h3></div>
                <div class="du-pad du-list">
                    <table>
                        <thead><tr><th>{if $details['monthly']}{Lang::T('Month')}{else}{Lang::T('Date')}{/if}</th><th>{Lang::T('Download')}</th><th>{Lang::T('Upload')}</th><th>{Lang::T('Total')}</th></tr></thead>
                        <tbody>
                            {foreach $rows as $day}
                            <tr><td>{if $details['monthly']}{$day['label']}{else}{Lang::dateFormat($day['day'])}{/if}</td><td>{DataUsage::format($day['download'])}</td><td>{DataUsage::format($day['upload'])}</td><td><b>{DataUsage::format($day['total'])}</b></td></tr>
                            {/foreach}
                        </tbody>
                    </table>
                    {if $pages > 1}
                    <nav class="du-pages" aria-label="{Lang::T('Pages')}">
                        {if $page > 1}<a class="btn btn-default btn-sm" rel="prev" href="{Text::url('usage&from=', $from, '&to=', $to, $keep, '&p=', $page - 1)}#du-list">{Lang::T('Newer')}</a>{else}<span></span>{/if}
                        <span class="du-dim du-num">{($page - 1) * 10 + 1}&ndash;{($page - 1) * 10 + count($rows)} {Lang::T('of')} {$rows_count}</span>
                        {if $page < $pages}<a class="btn btn-default btn-sm" rel="next" href="{Text::url('usage&from=', $from, '&to=', $to, $keep, '&p=', $page + 1)}#du-list">{Lang::T('Older')}</a>{else}<span></span>{/if}
                    </nav>
                    {/if}
                </div>
            </div>
            {/if}
            <p class="du-dim du-note">{Lang::T('Usage is updated every few minutes, so the last few minutes may not be here yet.')}</p>
        </div>
    </div>
</div>

{include file="customer/footer.tpl"}
