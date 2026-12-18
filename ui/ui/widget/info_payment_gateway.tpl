<div class="panel panel-success panel-hovered mb20 activities nux-widget-info">
    <div class="panel-heading">{Lang::T('Payment Gateway')}</div>
    <div class="panel-body">
        {if $_c['payment_gateway']}
            {assign var="gateways" value=explode(',', $_c['payment_gateway'])}
            <div class="nux-gw-list">
                {foreach $gateways as $gw}
                    {assign var="gwName" value=$gw|trim}
                    {if $gwName != ''}
                        <span class="nux-gw-chip">{$gwName|escape:'html'}</span>
                    {/if}
                {/foreach}
            </div>
        {else}
            <div class="nux-widget-empty-inline">
                <i class="ph-bold ph-credit-card" aria-hidden="true"></i>
                <span>{Lang::T('No payment gateway configured')}</span>
            </div>
        {/if}
    </div>
</div>
