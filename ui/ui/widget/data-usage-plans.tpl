{* What each running plan used in its present period: $plans (DataUsage::forCustomer()) *}
{foreach $plans as $p}
<div class="du-plan">
    <div class="du-plan__top"><span class="du-plan__name">{$p['name']|escape}</span><span class="du-dim">{Lang::T('Used this period')}</span></div>
    {if $p['usage']}
    <p class="du-big du-num">{DataUsage::format($p['usage']['total'], $p['binary'])}{if $p['limit'] !== null} <small>{Lang::T('of')} {DataUsage::format($p['limit'], $p['binary'])}</small>{/if}</p>
    {if $p['limit'] !== null}
    <div class="du-meter" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{$p['percent']}" aria-label="{Lang::T('Data used')}"><span style="width: {$p['percent']}%"></span></div>
    <p class="du-num"><b>{DataUsage::format($p['left'], $p['binary'])}</b> {Lang::T('left')}</p>
    {if $p['shared']}<p class="du-dim">{Lang::T('What the other plan uses also counts towards this limit.')}</p>{/if}
    {/if}
    <div class="du-split du-dim du-num"><span>{Lang::T('Download')} {DataUsage::format($p['usage']['download'], $p['binary'])}</span><span>{Lang::T('Upload')} {DataUsage::format($p['usage']['upload'], $p['binary'])}</span><span>{Lang::T('Updated')} {Lang::dateTimeFormat($p['usage']['updated_at'])}</span></div>
    {if $p['usage']['partial']}<p class="du-dim">{Lang::T('Counted since')} {Lang::dateTimeFormat($p['usage']['since'])}. {Lang::T('What was used before that is not included.')}</p>{/if}
    {else}
    <p class="du-dim">{Lang::T('Not counted yet. It appears here after the next update.')}</p>
    {/if}
</div>
{/foreach}
