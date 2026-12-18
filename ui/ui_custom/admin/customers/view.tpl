{include file="sections/header.tpl"}

<a href="{Text::url('customers/list')}" class="nux-cust-back">
    <i class="ph-bold ph-arrow-left" aria-hidden="true"></i> {Lang::T('Back to Customers')}
</a>

{* Top Profile Header Banner *}
<div class="nux-cust-banner">
    <div class="nux-cust-identity">
        <a href="{$app_url}/{$UPLOAD_PATH}{if $d['photo'] == '/user.default.jpg' || $d['photo'] == 'user.default.jpg' || $d['photo'] == ''}/admin.default.png{else}{$d['photo']}{/if}" target="foto">
            <img src="{$app_url}/{$UPLOAD_PATH}{if $d['photo'] == '/user.default.jpg' || $d['photo'] == 'user.default.jpg' || $d['photo'] == ''}/admin.default.png{else}{$d['photo']}.thumb.jpg{/if}"
                onerror="this.src='{$app_url}/{$UPLOAD_PATH}/admin.default.png'"
                class="img-circle nux-profile-avatar" alt="avatar">
        </a>
        <div>
            <div class="nux-cust-title">
                <span>{$d['fullname']|escape:'html'}</span>
                {if $d['status'] eq 'Active'}<span class="pill pill-success">{Lang::T($d['status'])}</span>
                {elseif $d['status'] eq 'Inactive' || $d['status'] eq 'Limited'}<span class="pill pill-warning">{Lang::T($d['status'])}</span>
                {else}<span class="pill pill-danger">{Lang::T($d['status'])}</span>{/if}
            </div>
            <div class="nux-cust-sub">
                <span><i class="ph-bold ph-at" aria-hidden="true"></i> {$d['username']}</span>
                <span><i class="ph-bold ph-wallet" aria-hidden="true"></i> {Lang::moneyFormat($d['balance'])}</span>
            </div>
        </div>
    </div>

    <div class="nux-cust-meta">
        <div class="nux-cust-meta-item">
            <span class="nux-kv-label">{Lang::T('Phone Number')}</span>
            <span class="nux-kv-value">{if $d['phonenumber'] neq ''}{$d['phonenumber']}{else}&mdash;{/if}</span>
        </div>
        <div class="nux-cust-meta-item">
            <span class="nux-kv-label">{Lang::T('Email')}</span>
            <span class="nux-kv-value">{if $d['email'] neq ''}{$d['email']}{else}&mdash;{/if}</span>
        </div>
        <div class="nux-cust-meta-item">
            <span class="nux-kv-label">{Lang::T('Service Type')}</span>
            <span class="nux-kv-value">{Lang::T($d['service_type'])}</span>
        </div>
    </div>

    <div class="nux-cust-actions">
        <a href="{Text::url('customers/edit/', $d['id'], '&token=', $csrf_token)}"
            class="btn btn-primary btn-sm"><i class="ph-bold ph-pencil-simple"></i> {Lang::T('Edit')}</a>
        <a href="{Text::url('plan/recharge/', $d['id'], '&token=', $csrf_token)}"
            class="btn btn-default btn-sm"><i class="ph-bold ph-lightning"></i> {Lang::T('Recharge')}</a>
        <a href="{Text::url('customers/delete/', $d['id'], '&token=', $csrf_token)}" id="{$d['id']}"
            class="btn btn-danger btn-sm" title="{Lang::T('Delete')}"
            onclick="return ask(this, '{Lang::T('Delete')}?')"><i class="ph-bold ph-trash"></i></a>
    </div>
</div>

{* Modular 2-Column Info Cards *}
<div class="nux-cust-grid">
    {* Card 1: Client Details *}
    <div class="nux-cust-card">
        <div class="nux-cust-card-head">
            <h3><i class="ph-bold ph-user" aria-hidden="true"></i> {Lang::T('Client Details')}</h3>
        </div>
        <div class="nux-cust-card-body">
            <div class="nux-kv-grid">
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Username')}</span>
                    <span class="nux-kv-value">{$d['username']}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Account Type')}</span>
                    <span class="nux-kv-value">{Lang::T($d['account_type'])}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Phone Number')}</span>
                    <span class="nux-kv-value">{if $d['phonenumber'] neq ''}{$d['phonenumber']}{else}&mdash;{/if}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Email')}</span>
                    <span class="nux-kv-value">{if $d['email'] neq ''}{$d['email']}{else}&mdash;{/if}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Balance')}</span>
                    <span class="nux-kv-value">{Lang::moneyFormat($d['balance'])}</span>
                </div>
                {if in_array($_admin['user_type'],['SuperAdmin','Admin'])}
                    <div class="nux-kv-item">
                        <span class="nux-kv-label">{Lang::T('Password')}</span>
                        <span class="nux-kv-value">
                            <input type="password" value="{$d['password']}"
                                style="border: 0; padding: 0; background: transparent; color: var(--text); width: 100%;"
                                onmouseleave="this.type = 'password'" onmouseenter="this.type = 'text'"
                                onclick="this.select()">
                        </span>
                    </div>
                {/if}
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Created On')}</span>
                    <span class="nux-kv-value">{if $d['created_at']}{Lang::dateTimeFormat($d['created_at'])}{else}&mdash;{/if}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Last Login')}</span>
                    <span class="nux-kv-value">{if $d['last_login']}{Lang::dateTimeFormat($d['last_login'])}{else}&mdash;{/if}</span>
                </div>
            </div>
        </div>
    </div>

    {* Card 2: Location *}
    <div class="nux-cust-card">
        <div class="nux-cust-card-head">
            <h3><i class="ph-bold ph-map-pin" aria-hidden="true"></i> {Lang::T('Location')}</h3>
            {if $d['coordinates']}
                <a href="https://www.google.com/maps/dir//{$d['coordinates']}/" target="_blank" style="font-size:12px;">
                    {Lang::T('Get Directions')}
                </a>
            {/if}
        </div>
        <div class="nux-cust-card-body">
            <div class="nux-kv-grid">
                <div class="nux-kv-item is-full">
                    <span class="nux-kv-label">{Lang::T('Home Address')}</span>
                    <span class="nux-kv-value">{if $d['address'] neq ''}{Lang::nl2br($d['address'])}{else}&mdash;{/if}</span>
                </div>
                {assign var='cust_addr' value=$d['city']}
                {if $d['district'] neq ''}{if $cust_addr neq ''}{assign var='cust_addr' value="`$cust_addr`, "}{/if}{assign var='cust_addr' value="`$cust_addr``$d['district']`"}{/if}
                {if $d['state'] neq ''}{if $cust_addr neq ''}{assign var='cust_addr' value="`$cust_addr`, "}{/if}{assign var='cust_addr' value="`$cust_addr``$d['state']`"}{/if}
                {if $d['zip'] neq ''}{if $cust_addr neq ''}{assign var='cust_addr' value="`$cust_addr` "}{/if}{assign var='cust_addr' value="`$cust_addr``$d['zip']`"}{/if}
                <div class="nux-kv-item is-full">
                    <span class="nux-kv-label">{Lang::T('City')}</span>
                    <span class="nux-kv-value">{if $cust_addr neq ''}{$cust_addr}{else}&mdash;{/if}</span>
                </div>
                {if $d['coordinates']}
                    <div class="nux-kv-item is-full">
                        <div id="map" style="width: 100%; height: 140px; border-radius: var(--radius-sm);"></div>
                    </div>
                {/if}
            </div>
        </div>
    </div>

    {* Card 3: Connection Type & PPPoE *}
    <div class="nux-cust-card">
        <div class="nux-cust-card-head">
            <h3><i class="ph-bold ph-network" aria-hidden="true"></i> {Lang::T('Connection Type')} &amp; PPPoE</h3>
        </div>
        <div class="nux-cust-card-body">
            <div class="nux-kv-grid">
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Service Type')}</span>
                    <span class="nux-kv-value">{Lang::T($d['service_type'])}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('Auto Renewal')}</span>
                    <span class="nux-kv-value">{if $d['auto_renewal']}yes{else}no{/if}</span>
                </div>
                <div class="nux-kv-item">
                    <span class="nux-kv-label">PPPoE {Lang::T('Username')}</span>
                    <span class="nux-kv-value">{if $d['pppoe_username'] neq ''}{$d['pppoe_username']}{else}&mdash;{/if}</span>
                </div>
                {if in_array($_admin['user_type'],['SuperAdmin','Admin'])}
                    <div class="nux-kv-item">
                        <span class="nux-kv-label">PPPoE {Lang::T('Password')}</span>
                        <span class="nux-kv-value">
                            {if $d['pppoe_password'] neq ''}
                                <input type="password" value="{$d['pppoe_password']}"
                                    style="border: 0; padding: 0; background: transparent; color: var(--text); width: 100%;"
                                    onmouseleave="this.type = 'password'" onmouseenter="this.type = 'text'"
                                    onclick="this.select()">
                            {else}&mdash;{/if}
                        </span>
                    </div>
                {/if}
                <div class="nux-kv-item">
                    <span class="nux-kv-label">{Lang::T('PPPoE Remote IP')}</span>
                    <span class="nux-kv-value">{if $d['pppoe_ip'] neq ''}{$d['pppoe_ip']}{else}&mdash;{/if}</span>
                </div>
            </div>
        </div>
    </div>

    {* Card 4: Attributes (shown when custom fields exist) *}
    {if $customFields}
        <div class="nux-cust-card">
            <div class="nux-cust-card-head">
                <h3><i class="ph-bold ph-list-checks" aria-hidden="true"></i> {Lang::T('Attributes')}</h3>
            </div>
            <div class="nux-cust-card-body">
                <div class="nux-kv-grid">
                    {foreach $customFields as $customField}
                        <div class="nux-kv-item">
                            <span class="nux-kv-label">{$customField.field_name}</span>
                            <span class="nux-kv-value">
                                {if strpos($customField.field_value, ':0') === false}
                                    {$customField.field_value}
                                {else}
                                    <b>{Lang::T('Paid')}</b>
                                {/if}
                            </span>
                        </div>
                    {/foreach}
                </div>
            </div>
        </div>
    {/if}
</div>

{* Activity: Order & Activation History + Active Packages *}
<div class="box box-info">
    <ul class="nav nav-tabs">
        <li role="presentation" {if $v=='order'}class="active"{/if}><a
                href="{Text::url('customers/view/', $d['id'], '/order')}">30 {Lang::T('Order History')}</a></li>
        <li role="presentation" {if $v=='activation'}class="active"{/if}><a
                href="{Text::url('customers/view/', $d['id'], '/activation')}">30
                {Lang::T('Activation History')}</a></li>
    </ul>
    <div class="table-responsive">
        <table id="datatable" class="table table-hover table-condensed">
            {if Lang::arrayCount($activation)}
                <thead>
                    <tr>
                        <th>{Lang::T('Invoice')}</th>
                        <th>{Lang::T('Username')}</th>
                        <th>{Lang::T('Plan Name')}</th>
                        <th>{Lang::T('Plan Price')}</th>
                        <th>{Lang::T('Type')}</th>
                        <th>{Lang::T('Created On')}</th>
                        <th>{Lang::T('Expires On')}</th>
                        <th>{Lang::T('Method')}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $activation as $ds}
                        <tr onclick="window.location.href = '{Text::url('plan/view/', $ds['id'])}'"
                            style="cursor:pointer;">
                            <td>{$ds['invoice']}</td>
                            <td>{$ds['username']}</td>
                            <td>{$ds['plan_name']}</td>
                            <td>{Lang::moneyFormat($ds['price'])}</td>
                            <td>{$ds['type']}</td>
                            <td class="text-success">{Lang::dateAndTimeFormat($ds['recharged_on'],$ds['recharged_time'])}</td>
                            <td class="text-danger">{Lang::dateAndTimeFormat($ds['expiration'],$ds['time'])}</td>
                            <td>{$ds['method']}</td>
                        </tr>
                    {/foreach}
                </tbody>
            {/if}
            {if Lang::arrayCount($order)}
                <thead>
                    <tr>
                        <th>{Lang::T('Plan Name')}</th>
                        <th>{Lang::T('Gateway')}</th>
                        <th>{Lang::T('Routers')}</th>
                        <th>{Lang::T('Type')}</th>
                        <th>{Lang::T('Plan Price')}</th>
                        <th>{Lang::T('Created On')}</th>
                        <th>{Lang::T('Expires On')}</th>
                        <th>{Lang::T('Date Done')}</th>
                        <th>{Lang::T('Method')}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $order as $ds}
                        <tr>
                            <td>{$ds['plan_name']}</td>
                            <td>{$ds['gateway']}</td>
                            <td>{$ds['routers']}</td>
                            <td>{$ds['payment_channel']}</td>
                            <td>{Lang::moneyFormat($ds['price'])}</td>
                            <td class="text-primary">{Lang::dateTimeFormat($ds['created_date'])}</td>
                            <td class="text-danger">{Lang::dateTimeFormat($ds['expired_date'])}</td>
                            <td class="text-success">{if $ds['status']!=1}{Lang::dateTimeFormat($ds['paid_date'])}{/if}</td>
                            <td>{if $ds['status']==1}<span class="pill pill-warning">{Lang::T('UNPAID')}</span>
                                {elseif $ds['status']==2}<span class="pill pill-success">{Lang::T('PAID')}</span>
                                {elseif $ds['status']==3}<span class="pill pill-danger">{$_L['FAILED']}</span>
                                {elseif $ds['status']==4}<span class="pill">{Lang::T('CANCELED')}</span>
                                {elseif $ds['status']==5}<span class="pill">{Lang::T('UNKNOWN')}</span>
                                {/if}</td>
                        </tr>
                    {/foreach}
                </tbody>
            {/if}
        </table>
    </div>
    {include file="pagination.tpl"}
</div>

{if $packages}
<div class="row">
    {foreach $packages as $package}
        <div class="col-md-6">
            <div class="box box-{if $package['status']=='on'}success{else}danger{/if}">
                <div class="box-body box-profile">
                    <h4 class="text-center">{$package['type']} - {$package['namebp']} <span
                            api-get-text="{Text::url('autoload/customer_is_active/')}{$package['username']}/{$package['plan_id']}"><span class="nux-skel nux-skel-dot" aria-hidden="true"></span></span>
                    </h4>
                    <ul class="list-group list-group-unbordered">
                        <li class="list-group-item">
                            {Lang::T('Active')} <span class="pull-right">{if $package['status']=='on'}<span class="pill pill-success">yes</span>{else}<span class="pill pill-danger">no</span>{/if}</span>
                        </li>
                        <li class="list-group-item">
                            {Lang::T('Type')} <span class="pull-right">{if $package['prepaid'] eq yes}Prepaid{else}<b>{Lang::T('Postpaid')}</b>{/if}</span>
                        </li>
                        <li class="list-group-item">
                            {Lang::T('Bandwidth')} <span class="pull-right">{$package['name_bw']}</span>
                        </li>
                        <li class="list-group-item">
                            {Lang::T('Created On')} <span class="pull-right">{Lang::dateAndTimeFormat($package['recharged_on'],$package['recharged_time'])}</span>
                        </li>
                        <li class="list-group-item">
                            {Lang::T('Expires On')} <span class="pull-right">{Lang::dateAndTimeFormat($package['expiration'],$package['time'])}</span>
                        </li>
                        <li class="list-group-item">
                            {$package['routers']} <span class="pull-right">{$package['method']}</span>
                        </li>
                    </ul>
                    <div class="nux-profile-actions">
                        <a href="{Text::url('customers/deactivate/', $d['id'],'/',$package['plan_id'], '&token=', $csrf_token)}"
                            id="{$d['id']}" class="btn btn-default btn-sm nux-btn-danger"
                            onclick="return ask(this, '{Lang::T('This will deactivate Customer Plan, and make it expired')}')">{Lang::T('Deactivate')}</a>
                        <a href="{Text::url('customers/recharge/', $d['id'], '/', $package['plan_id'], '&token=', $csrf_token)}"
                            class="btn btn-primary btn-sm">{Lang::T('Recharge')}</a>
                    </div>
                </div>
            </div>
        </div>
    {/foreach}
</div>
{/if}

<div class="nux-page-actions">
    <a href="{Text::url('customers/list')}" class="btn btn-default btn-sm"><i class="ph-bold ph-arrow-left"></i>
        {Lang::T('Back')}</a>
    <span class="nux-spacer"></span>
    <a href="{Text::url('customers/sync/', $d['id'], '&token=', $csrf_token)}"
        onclick="return ask(this, '{Lang::T('This will sync Customer to Mikrotik')}?')"
        class="btn btn-default btn-sm"><i class="ph-bold ph-arrows-clockwise"></i> {Lang::T('Sync')}</a>
    <a href="{Text::url('message/send/', $d['id'], '&token=', $csrf_token)}" class="btn btn-default btn-sm">
        <i class="ph-bold ph-envelope-simple"></i> {Lang::T('Send Message')}
    </a>
    <a href="{Text::url('customers/login/', $d['id'], '&token=', $csrf_token)}" target="_blank"
        class="btn btn-default btn-sm">
        <i class="ph-bold ph-sign-in"></i> {Lang::T('Login as Customer')}
    </a>
    <a href="{Text::url('plan/recharge/', $d['id'], '&token=', $csrf_token)}" class="btn btn-primary btn-sm">
        {Lang::T('Recharge')}
    </a>
</div>

{if $d['coordinates']}
    <script src="{$app_url}/ui/ui_custom/maps/cuartero-geo.js"></script>
    <script src="{$app_url}/ui/ui_custom/maps/cuartero-map.js"></script>
    {literal}
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                var c = CuarteroMap.parseCoords('{/literal}{$d['coordinates']}{literal}');
                if (c) {
                    CuarteroMap.create('map', {
                        mode: 'view',
                        center: c,
                        markers: [{ coords: c, color: 'var(--blue)' }],
                        fitBounds: true
                    });
                }
            });
        </script>
    {/literal}
{/if}
{include file="sections/footer.tpl"}
