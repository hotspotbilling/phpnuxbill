{* Upload and download per day (DataUsage::chart()): $chart, $chart_title; no_table when the page lists the days itself *}
<div class="du-head">
    <b>{$chart_title}</b>
    <span class="du-key"><span><i></i>{Lang::T('Download')} <span class="du-num">{DataUsage::format($chart['download'])}</span></span><span><i class="up"></i>{Lang::T('Upload')} <span class="du-num">{DataUsage::format($chart['upload'])}</span></span></span>
</div>
{if $chart['total'] > 0}
{$n = count($chart['days'])}
<div class="du-plot">
    <div class="du-axis" aria-hidden="true"><span>{DataUsage::format($chart['axis'])}</span><span>{DataUsage::format($chart['axis'] / 2)}</span><span>0</span><em>{DataUsage::format($chart['axis'])}</em><em>{DataUsage::format($chart['axis'] / 2)}</em></div>
    <div class="du-bars" role="img" aria-label="{$chart_title|escape}: {DataUsage::format($chart['total'])}">
        {foreach $chart['days'] as $day}
        <div class="du-day{if $day@iteration > $n / 2} near-end{/if}">
            {if $day['upload'] > 0}<span class="up" style="height: {$day['up_h']}%"></span>{/if}
            {if $day['download'] > 0}<span{if $day['upload'] == 0} class="top"{/if} style="height: {$day['down_h']}%"></span>{/if}
            <div class="du-tip">{$day['label']}{if $day['unknown']}<b>{Lang::T('Not counted yet')}</b>{else}<b>{DataUsage::format($day['total'])}</b>{Lang::T('Download')} {DataUsage::format($day['download'])}<br>{Lang::T('Upload')} {DataUsage::format($day['upload'])}{/if}</div>
        </div>
        {/foreach}
    </div>
    <div class="du-dates" aria-hidden="true"><span>{$chart['days'][0]['label']}</span>{if $n > 2}<span>{$chart['days'][(int) (($n - 1) / 2)]['label']}</span>{/if}{if $n > 1}<span>{$chart['days'][$n - 1]['label']}</span>{/if}</div>
</div>
{if empty($no_table)}
<details class="du-table">
    <summary>{Lang::T('Show as a table')}</summary>
    <div><table>
        <thead><tr><th>{Lang::T('Date')}</th><th>{Lang::T('Download')}</th><th>{Lang::T('Upload')}</th><th>{Lang::T('Total')}</th></tr></thead>
        <tbody>{foreach array_reverse($chart['days']) as $day}{if !$day['unknown']}<tr><td>{$day['label']}</td><td>{DataUsage::format($day['download'])}</td><td>{DataUsage::format($day['upload'])}</td><td>{DataUsage::format($day['total'])}</td></tr>{/if}{/foreach}</tbody>
    </table></div>
</details>
{/if}
{else}
<p class="du-none">{Lang::T('No data usage has been counted for these days.')}</p>
{/if}
{if $chart['late']}<p class="du-dim" style="margin-top: 8px">{Lang::T('Counting began on')} {Lang::dateFormat($chart['since'])}.</p>{/if}
