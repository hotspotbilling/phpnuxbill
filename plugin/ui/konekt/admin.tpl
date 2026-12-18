{include file="sections/header.tpl"}

<div class="row">
    <div class="col-sm-12">
        <div class="panel panel-primary panel-hovered panel-stacked mb30">
            <div class="panel-heading">{Lang::T('Konekt Portal')}</div>
            <div class="panel-body">
                <p>{Lang::T('Captive-portal frontend for voucher-based hotspot access. Clients redeem a voucher code on the portal page; rates below come from your enabled Hotspot plans.')}</p>
                <p>
                    <a class="btn btn-primary" href="{$portal_url}" target="_blank"><i class="ph-bold ph-wifi-high"></i> {Lang::T('Open Portal Page')}</a>
                    <a class="btn btn-default" href="{Text::url('plan/add-voucher')}"><i class="ph-bold ph-ticket"></i> {Lang::T('Create Vouchers')}</a>
                </p>
                <dl class="dl-horizontal">
                    <dt>{Lang::T('Portal URL')}</dt>
                    <dd><code>{$portal_url}</code></dd>
                    <dt>{Lang::T('Enabled Routers')}</dt>
                    <dd>{$routers_count}</dd>
                    <dt>{Lang::T('Unused Vouchers')}</dt>
                    <dd>{$vouchers_count}</dd>
                </dl>
                <h4>{Lang::T('Hotspot Rates')}</h4>
                {if $plans}
                <table class="table table-bordered table-striped">
                    <thead><tr><th>{Lang::T('Plan')}</th><th>{Lang::T('Price')}</th><th>{Lang::T('Validity')}</th></tr></thead>
                    <tbody>
                    {foreach $plans as $p}
                        <tr><td>{$p['name_plan']}</td><td>{$p['price']}</td><td>{$p['validity']} {$p['validity_unit']}</td></tr>
                    {/foreach}
                    </tbody>
                </table>
                {else}
                <div class="alert alert-warning">{Lang::T('No enabled Hotspot plans found. Create a Hotspot plan and an enabled router first, then generate vouchers.')}</div>
                {/if}
            </div>
        </div>
    </div>
</div>

{include file="sections/footer.tpl"}
