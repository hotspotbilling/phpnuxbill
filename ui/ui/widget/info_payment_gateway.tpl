<div class="panel panel-success panel-hovered mb20 activities">
    <div class="panel-heading">{Lang::T('Payment Gateway')}
    </div>
    <div class="panel-body">
        {if $_c['payment_gateway']}
            {str_replace(',', ', ', $_c['payment_gateway'])}
        {else}
            <span class="text-muted">No payment gateway configured</span>
        {/if}
    </div>
</div>
