{*
    The Hotspot, PPPoE and VPN package form, shared by hotspot/, pppoe/ and vpn/ add.tpl and edit.tpl.
    $nf_kind: 'hotspot', 'pppoe' or 'vpn'. $nf_edit: false on add ($d empty), true on edit ($d the plan).
    $nf_bw: the bandwidths (the controller assigns them as $d on add and $b on edit). $r: routers (add), $p: pools (edit,
    PPPoE and VPN), $exps: packages a customer moves to when this one expires (edit), $devices: device names.
    Field names are what services.php reads: name (Hotspot) or name_plan (PPPoE, VPN), enabled, prepaid, plan_type, radius
    (add), device, typebp, limit_type, time_limit, time_unit, data_limit, data_unit, sharedusers (Hotspot), id_bw, price,
    price_old (edit), validity, validity_unit, expired_date, routers, router_id (add), pool_name (PPPoE, VPN), plan_expired, on_login,
    on_logout (edit). csrf_token is assigned by boot.php. custom.js loads the pools of the chosen router into #pool_name
    and also shows #Type / #TimeLimit / #DataLimit from the #Unlimited / #Limited / #*_Limit radios, so those ids stay.
*}
{if $nf_kind == 'pppoe'}
    {$nf_name = 'name_plan'}{$nf_icon = 'fa-exchange'}{$nf_list = 'services/pppoe'}{$nf_dev = 'MikrotikPppoe'}
    {if $nf_edit}{$nf_post = 'services/edit-pppoe-post'}{$nf_ask = Lang::T('Continue the PPPoE Package change process?')}{else}{$nf_post = 'services/pppoe-add-post'}{$nf_ask = Lang::T('Continue the process of adding the PPPoE Package?')}{/if}
{elseif $nf_kind == 'vpn'}
    {$nf_name = 'name_plan'}{$nf_icon = 'fa-shield'}{$nf_list = 'services/vpn'}{$nf_dev = 'MikrotikVpn'}
    {if $nf_edit}{$nf_post = 'services/edit-vpn-post'}{$nf_ask = Lang::T('Continue the VPN Package change process?')}{else}{$nf_post = 'services/vpn-add-post'}{$nf_ask = Lang::T('Continue the VPN creation process?')}{/if}
{else}
    {$nf_name = 'name'}{$nf_icon = 'fa-wifi'}{$nf_list = 'services/hotspot'}{$nf_dev = 'MikrotikHotspot'}
    {if $nf_edit}{$nf_post = 'services/edit-post'}{$nf_ask = Lang::T('Continue the process of changing Hotspot Package data?')}{else}{$nf_post = 'services/add-post'}{$nf_ask = Lang::T('Continue the Hotspot Package creation process?')}{/if}
{/if}
{$nf_radius = $nf_edit && $d['is_radius']}
{$nf_prepaid = ($d['prepaid']|default:'yes') != 'no'}
{$nf_limited = ($d['typebp']|default:'Unlimited') == 'Limited'}
{$nf_lt = $d['limit_type']|default:'Time_Limit'}
{$nf_tax = 0}
{if $_c['enable_tax'] == 'yes'}{if $_c['tax_rate'] == 'custom'}{$nf_tax = floatval($_c['custom_tax_rate'])}{else}{$nf_tax = floatval($_c['tax_rate']) * 100}{/if}{/if}

<form class="ls st mc nf nf-plan" method="post" role="form" autocomplete="off" action="{Text::url($nf_post)}"
    data-kind="{$nf_kind}" data-device="{$nf_dev}" data-tax="{$nf_tax}" data-cur="{$_c['currency_code']|escape}"
    data-pool-url="{Text::url('autoload/pool')}"
    data-t-unlimited="{Lang::T('Unlimited')|escape}" data-t-devices="{Lang::T('devices at once')|escape}"
    data-t-device="{Lang::T('device at once')|escape}" data-t-day="{Lang::T('Expires on day')|escape}"
    data-t-month="{Lang::T('of each month')|escape}" data-t-tax="{Lang::T('incl. tax')|escape}" data-t-off="{Lang::T('off')|escape}">
    <input type="hidden" name="csrf_token" value="{$csrf_token}">
    {if $nf_edit}<input type="hidden" name="id" value="{$d['id']|escape}">{/if}

    <template id="nfUnitsPre">
        <option value="Mins">{Lang::T('Mins')}</option>
        <option value="Hrs">{Lang::T('Hrs')}</option>
        <option value="Days">{Lang::T('Days')}</option>
        <option value="Months">{Lang::T('Months')}</option>
    </template>
    <template id="nfUnitsPost">
        <option value="Period">{Lang::T('Period')}</option>
        {if $nf_kind == 'pppoe'}<option value="Months">{Lang::T('Months')}</option>{/if}
    </template>

    <div class="nf__grid">
        <div class="nf__main">
            {* the package *}
            <section class="ls-card">
                <header class="st-card-head">
                    <div>
                        <h3><i class="fa {$nf_icon}" aria-hidden="true"></i> {if $nf_edit}{Lang::T('Edit Service Package')}{else}{Lang::T('Add Service Package')}{/if}
                            {if $nf_radius}<span class="ls-pill nf-pill">RADIUS</span>{/if}</h3>
                        <small>{if $nf_kind == 'pppoe'}{Lang::T('A PPPoE package customers buy or are recharged with.')}{elseif $nf_kind == 'vpn'}{Lang::T('A VPN package customers buy or are recharged with.')}{else}{Lang::T('A hotspot package customers buy or are recharged with.')}{/if}</small>
                    </div>
                </header>
                <div class="st-card-body">
                    <div class="nf__field">
                        <label class="nf__label" for="{$nf_name}">{Lang::T('Package Name')}</label>
                        <input type="text" class="form-control" id="{$nf_name}" name="{$nf_name}" maxlength="40" required
                            value="{$d['name_plan']|default:''|escape}" placeholder="{if $nf_kind == 'hotspot'}{Lang::T('1 Day Unlimited')}{else}{Lang::T('Home 10 Mbps')}{/if}" data-nf-sum-name>
                    </div>

                    <div class="nf__row">
                        <div class="nf__field">
                            <span class="nf__label">{Lang::T('Type')}
                                <small>{Lang::T('Postpaid will have fix expired date')}</small></span>
                            <div class="nf-seg" role="radiogroup" aria-label="{Lang::T('Type')}">
                                <label><input type="radio" name="prepaid" value="yes" {if $nf_prepaid}checked{/if} data-nf-billing> <span>{Lang::T('Prepaid')}</span></label>
                                <label><input type="radio" name="prepaid" value="no" {if !$nf_prepaid}checked{/if} data-nf-billing> <span>{Lang::T('Postpaid')}</span></label>
                            </div>
                        </div>
                        <div class="nf__field">
                            <span class="nf__label">{Lang::T('Customer')}
                                <small>{Lang::T('Who sees it')}</small></span>
                            <div class="nf-seg" role="radiogroup" aria-label="{Lang::T('Customer')}">
                                <label><input type="radio" name="plan_type" value="Personal" {if ($d['plan_type']|default:'Personal') != 'Business'}checked{/if}> <span>{Lang::T('Personal')}</span></label>
                                <label><input type="radio" name="plan_type" value="Business" {if ($d['plan_type']|default:'') == 'Business'}checked{/if}> <span>{Lang::T('Business')}</span></label>
                            </div>
                        </div>
                    </div>
                    <p class="nf__hint nf__hint--tight">{Lang::T('Personal Package will only show to personal Customer, Business package will only show to Business Customer')}</p>

                    <div class="nf__row">
                        {* Radius first: ticking it picks the Radius device *}
                        {if !$nf_edit && $_c['radius_enable'] && $nf_kind != 'vpn'}
                        <div class="nf__field">
                            <span class="nf__label">Radius <small>{Lang::T('Cannot be change after saved')}</small></span>
                            <label class="nf-check">
                                <input type="checkbox" name="radius" value="1" data-nf-radius>
                                <span>{Lang::T('Radius Package')}</span>
                            </label>
                        </div>
                        {/if}
                        <div class="nf__field">
                            <label class="nf__label" for="device">{Lang::T('Device')}</label>
                            <select class="form-control" id="device" name="device" required>
                                {foreach $devices as $dev}
                                    <option value="{$dev|escape}" {if $nf_edit}{if $dev == $d['device']}selected{/if}{elseif $dev == $nf_dev}selected{/if}>{$dev|escape}</option>
                                {/foreach}
                            </select>
                        </div>
                    </div>
                    <p class="nf__hint nf__hint--tight">{Lang::T('This Device are the logic how PHPNuxBill Communicate with Mikrotik or other Devices')}</p>
                </div>
            </section>

            {* speed and limits *}
            <section class="ls-card">
                <header class="st-card-head">
                    <div>
                        <h3><i class="fa fa-tachometer" aria-hidden="true"></i> {if $nf_kind == 'hotspot'}{Lang::T('Speed and limits')}{else}{Lang::T('Speed')}{/if}</h3>
                    </div>
                </header>
                <div class="st-card-body">
                    <div class="nf__field">
                        <label class="nf__label" for="id_bw">{Lang::T('Bandwidth Name')} <small><a href="{Text::url('bandwidth/add')}">{Lang::T('Add Bandwidth')}</a></small></label>
                        <select id="id_bw" name="id_bw" class="form-control select2" required>
                            {if !$nf_edit}<option value="">{Lang::T('Select Bandwidth')}...</option>{/if}
                            {foreach $nf_bw as $bs}
                                <option value="{$bs['id']|escape}" {if ($d['id_bw']|default:'') == $bs['id']}selected{/if}>{$bs['name_bw']|escape} &middot; {$bs['rate_down']|escape}{if $bs['rate_down_unit'] == 'Kbps'}K{else}M{/if} / {$bs['rate_up']|escape}{if $bs['rate_up_unit'] == 'Kbps'}K{else}M{/if}</option>
                            {/foreach}
                        </select>
                        <p class="nf__hint">{Lang::T('Download / upload speed.')}</p>
                    </div>

                    {if $nf_kind == 'hotspot'}
                    <div class="nf__row">
                        <div class="nf__field">
                            <span class="nf__label">{Lang::T('Usage')}</span>
                            <div class="nf-seg" role="radiogroup" aria-label="{Lang::T('Usage')}">
                                <label><input type="radio" id="Unlimited" name="typebp" value="Unlimited" {if !$nf_limited}checked{/if} data-nf-limit> <span>{Lang::T('Unlimited')}</span></label>
                                <label><input type="radio" id="Limited" name="typebp" value="Limited" {if $nf_limited}checked{/if} data-nf-limit> <span>{Lang::T('Limited')}</span></label>
                            </div>
                        </div>
                        <div class="nf__field">
                            <label class="nf__label" for="sharedusers">{Lang::T('Shared Users')}</label>
                            <input type="number" class="form-control" id="sharedusers" name="sharedusers" min="1" step="1" required
                                value="{$d['shared_users']|default:1|escape}" data-nf-sum>
                        </div>
                    </div>
                    <p class="nf__hint nf__hint--tight">{Lang::T('How many devices can online in one Customer account')}</p>

                    <div id="Type" class="nf__sub" {if !$nf_limited}style="display:none"{/if}>
                        <span class="nf__label">{Lang::T('Limit Type')}</span>
                        <div class="nf-seg nf-seg--3" role="radiogroup" aria-label="{Lang::T('Limit Type')}">
                            <label><input type="radio" id="Time_Limit" name="limit_type" value="Time_Limit" {if $nf_lt == 'Time_Limit'}checked{/if} data-nf-limit> <span>{Lang::T('Time Limit')}</span></label>
                            <label><input type="radio" id="Data_Limit" name="limit_type" value="Data_Limit" {if $nf_lt == 'Data_Limit'}checked{/if} data-nf-limit> <span>{Lang::T('Data Limit')}</span></label>
                            <label><input type="radio" id="Both_Limit" name="limit_type" value="Both_Limit" {if $nf_lt == 'Both_Limit'}checked{/if} data-nf-limit> <span>{Lang::T('Both Limit')}</span></label>
                        </div>
                        <div class="nf__row nf__sub-row">
                            <div id="TimeLimit" class="nf__field" {if !$nf_limited || $nf_lt == 'Data_Limit'}style="display:none"{/if}>
                                <label class="nf__label" for="time_limit">{Lang::T('Time Limit')}</label>
                                <div class="nf-pair">
                                    <input type="number" class="form-control" id="time_limit" name="time_limit" min="0" step="1"
                                        value="{$d['time_limit']|default:0|escape}" data-nf-sum>
                                    <select class="form-control" id="time_unit" name="time_unit" data-nf-sum>
                                        <option value="Hrs" {if ($d['time_unit']|default:'Hrs') == 'Hrs'}selected{/if}>{Lang::T('Hrs')}</option>
                                        <option value="Mins" {if ($d['time_unit']|default:'') == 'Mins'}selected{/if}>{Lang::T('Mins')}</option>
                                    </select>
                                </div>
                            </div>
                            <div id="DataLimit" class="nf__field" {if !$nf_limited || $nf_lt == 'Time_Limit'}style="display:none"{/if}>
                                <label class="nf__label" for="data_limit">{Lang::T('Data Limit')}</label>
                                <div class="nf-pair">
                                    <input type="number" class="form-control" id="data_limit" name="data_limit" min="0" step="1"
                                        value="{$d['data_limit']|default:0|escape}" data-nf-sum>
                                    <select class="form-control" id="data_unit" name="data_unit" data-nf-sum>
                                        <option value="MB" {if ($d['data_unit']|default:'MB') == 'MB'}selected{/if}>MB</option>
                                        <option value="GB" {if ($d['data_unit']|default:'') == 'GB'}selected{/if}>GB</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    {/if}
                </div>
            </section>

            {* fair usage policy (Fup): Hotspot and PPPoE; the cron enforces it every run *}
            {if $nf_kind != 'vpn'}
            {if isset($fup) && $fup}{$fm = $fup['tiers'][0]}{$fn = $fup['night']}{else}{$fm = []}{$fn = []}{/if}
            <section class="ls-card nf-fup">
                <header class="st-card-head">
                    <div>
                        <h3><i class="fa fa-sliders" aria-hidden="true"></i> {Lang::T('Fair Usage Policy')}</h3>
                        <small>{Lang::T('Lower the speed once a customer has used a set amount of data in the package period.')}</small>
                    </div>
                </header>
                <div class="st-card-body">
                    <label class="nf-check">
                        <input type="checkbox" name="fup_enabled" value="1" {if $fm}checked{/if} data-fup-toggle="#nfFup">
                        <span>{Lang::T('Enable Fair Usage Policy (FUP)')}</span>
                    </label>
                    <div id="nfFup" class="nf-fup__body" {if !$fm}hidden{/if}>
                        <div class="nf__row nf__row--3">
                            <div class="nf__field">
                                <label class="nf__label" for="fup_threshold">{Lang::T('FUP Threshold')}</label>
                                <div class="nf-pair nf-pair--sm">
                                    <input type="number" class="form-control" id="fup_threshold" name="fup_threshold" min="0" step="any" placeholder="50"
                                        value="{$fm['t']|default:''|escape}" data-fup-req>
                                    <select class="form-control" name="fup_threshold_unit">
                                        <option value="GB" {if ($fm['tu']|default:'GB') == 'GB'}selected{/if}>GB</option>
                                        <option value="MB" {if ($fm['tu']|default:'') == 'MB'}selected{/if}>MB</option>
                                    </select>
                                </div>
                            </div>
                            <div class="nf__field">
                                <label class="nf__label" for="fup_down">{Lang::T('FUP Download Speed')}</label>
                                <div class="nf-pair nf-pair--sm">
                                    <input type="number" class="form-control" id="fup_down" name="fup_down" min="0" step="any" placeholder="2"
                                        value="{$fm['d']|default:''|escape}" data-fup-req>
                                    <select class="form-control" name="fup_down_unit">
                                        <option value="Mbps" {if ($fm['du']|default:'Mbps') == 'Mbps'}selected{/if}>Mbps</option>
                                        <option value="Kbps" {if ($fm['du']|default:'') == 'Kbps'}selected{/if}>Kbps</option>
                                    </select>
                                </div>
                            </div>
                            <div class="nf__field">
                                <label class="nf__label" for="fup_up">{Lang::T('FUP Upload Speed')}</label>
                                <div class="nf-pair nf-pair--sm">
                                    <input type="number" class="form-control" id="fup_up" name="fup_up" min="0" step="any" placeholder="1"
                                        value="{$fm['u']|default:''|escape}" data-fup-req>
                                    <select class="form-control" name="fup_up_unit">
                                        <option value="Mbps" {if ($fm['uu']|default:'Mbps') == 'Mbps'}selected{/if}>Mbps</option>
                                        <option value="Kbps" {if ($fm['uu']|default:'') == 'Kbps'}selected{/if}>Kbps</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <p class="nf__hint nf__hint--tight">{Lang::T('Usage is counted every 5 minutes (each cron run). The speed goes back to the package speed when the package is renewed.')}</p>

                        {* further steps *}
                        <div class="nf-fup__box">
                            <div class="nf-fup__head">
                                <div>
                                    <b><i class="fa fa-signal" aria-hidden="true"></i> {Lang::T('More FUP tiers')}</b> <small>{Lang::T('Optional')}</small>
                                    <p class="nf__hint">{Lang::T('Lower the speed again as more data is used. Each tier needs a higher threshold than the one before.')}</p>
                                </div>
                                <button type="button" class="ls-btn ls-btn--sm" data-fup-add><i class="fa fa-plus" aria-hidden="true"></i> {Lang::T('Add Tier')}</button>
                            </div>
                            <div class="nf-fup__labels" data-fup-labels aria-hidden="true"><span>{Lang::T('Tier name')}</span><span>{Lang::T('Threshold')}</span><span>{Lang::T('Download Speed')}</span><span>{Lang::T('Upload Speed')}</span><span></span></div>
                            <div class="nf-fup__tiers" data-fup-tiers>
                                {if isset($fup) && $fup}
                                {foreach $fup['tiers'] as $i => $t}{if $i > 0}
                                <div class="nf-fup__tier" data-fup-tier>
                                    <input type="text" class="form-control" name="fup_tier_name[]" maxlength="40" placeholder="{Lang::T('Tier name')}" aria-label="{Lang::T('Tier name')}" value="{$t['name']|escape}">
                                    <div class="nf-pair nf-pair--sm"><input type="number" class="form-control" name="fup_tier_threshold[]" min="0" step="any" placeholder="100" aria-label="{Lang::T('Threshold')}" value="{$t['t']|escape}" required>
                                        <select class="form-control" name="fup_tier_threshold_unit[]" aria-label="{Lang::T('Unit')}"><option value="GB" {if ($t['tu']|default:'GB') == 'GB'}selected{/if}>GB</option><option value="MB" {if ($t['tu']|default:'') == 'MB'}selected{/if}>MB</option></select></div>
                                    <div class="nf-pair nf-pair--sm"><input type="number" class="form-control" name="fup_tier_down[]" min="0" step="any" placeholder="1" aria-label="{Lang::T('Download Speed')}" value="{$t['d']|escape}" required>
                                        <select class="form-control" name="fup_tier_down_unit[]" aria-label="{Lang::T('Unit')}"><option value="Mbps" {if $t['du'] == 'Mbps'}selected{/if}>Mbps</option><option value="Kbps" {if $t['du'] == 'Kbps'}selected{/if}>Kbps</option></select></div>
                                    <div class="nf-pair nf-pair--sm"><input type="number" class="form-control" name="fup_tier_up[]" min="0" step="any" placeholder="512" aria-label="{Lang::T('Upload Speed')}" value="{$t['u']|escape}" required>
                                        <select class="form-control" name="fup_tier_up_unit[]" aria-label="{Lang::T('Unit')}"><option value="Mbps" {if $t['uu'] == 'Mbps'}selected{/if}>Mbps</option><option value="Kbps" {if $t['uu'] == 'Kbps'}selected{/if}>Kbps</option></select></div>
                                    <button type="button" class="ls-btn ls-btn--sm ls-btn--icon ls-btn--danger" data-fup-remove title="{Lang::T('Remove')}" aria-label="{Lang::T('Remove')}"><i class="fa fa-trash" aria-hidden="true"></i></button>
                                </div>
                                {/if}{/foreach}
                                {/if}
                            </div>
                        </div>

                        {* off-peak window *}
                        <div class="nf-fup__box">
                            <label class="nf-check nf-check--plain">
                                <input type="checkbox" name="fup_night" value="1" {if $fn['on']|default:0}checked{/if} data-fup-toggle="#nfFupNight">
                                <span><i class="fa fa-moon-o" aria-hidden="true"></i> {Lang::T('Off-peak window')} <small>{Lang::T('A daily time window with a different speed, and traffic that can be left uncounted')}</small></span>
                            </label>
                            <div id="nfFupNight" {if !($fn['on']|default:0)}hidden{/if}>
                                <div class="nf__row nf__row--3">
                                    <div class="nf__field">
                                        <label class="nf__label" for="fup_night_start">{Lang::T('Start Time')}</label>
                                        <input type="time" class="form-control" id="fup_night_start" name="fup_night_start" value="{$fn['start']|default:'23:00'|escape}">
                                    </div>
                                    <div class="nf__field">
                                        <label class="nf__label" for="fup_night_end">{Lang::T('End Time')}</label>
                                        <input type="time" class="form-control" id="fup_night_end" name="fup_night_end" value="{$fn['end']|default:'06:00'|escape}">
                                    </div>
                                    <div class="nf__field">
                                        <label class="nf__label" for="fup_night_multiplier">{Lang::T('Speed Multiplier')}</label>
                                        <input type="number" class="form-control" id="fup_night_multiplier" name="fup_night_multiplier" min="0.1" max="10" step="0.1"
                                            value="{$fn['mult']|default:1|escape}">
                                    </div>
                                </div>
                                <p class="nf__hint nf__hint--tight">{Lang::T('1 keeps the speed; 2 doubles it in the window. It applies to the speed the customer is on (package or FUP).')}</p>
                                <label class="nf-check nf-check--plain">
                                    <input type="checkbox" name="fup_night_free" value="1" {if $fn['free']|default:0}checked{/if} data-fup-toggle="#nfFupScope">
                                    <span>{Lang::T('100% unmetered: traffic in the window is not counted')}</span>
                                </label>
                                <div id="nfFupScope" class="nf__field" {if !($fn['free']|default:0)}hidden{/if}>
                                    <span class="nf__label">{Lang::T('Not counted towards')}</span>
                                    <div class="nf-seg" role="radiogroup" aria-label="{Lang::T('Not counted towards')}">
                                        <label><input type="radio" name="fup_night_scope" value="fup" {if ($fn['scope']|default:'fup') != 'all'}checked{/if}> <span>{Lang::T('FUP thresholds only')}</span></label>
                                        <label><input type="radio" name="fup_night_scope" value="all" {if ($fn['scope']|default:'') == 'all'}checked{/if}> <span>{Lang::T('FUP and the data limit')}</span></label>
                                    </div>
                                    <p class="nf__hint">{Lang::T('FUP thresholds only: night use never slows the customer down, but still uses up a limited package. FUP and the data limit: night use counts towards neither, and the data limit is raised by it at each usage count (every 5 minutes). An open session keeps the limit it signed in with: one that reaches it is cut off, and a sign-in after the next count gets the raised limit.')}</p>
                                </div>
                            </div>
                        </div>
                        <p class="nf__hint">{Lang::T('RADIUS packages: the open session gets the new speed at once (the router must accept RADIUS incoming requests). MikroTik API packages: the session is restarted to apply it (PPPoE dials again at once; a hotspot user signs in again).')}</p>
                    </div>
                </div>
            </section>
            <template id="nfFupTier">
                <div class="nf-fup__tier" data-fup-tier>
                    <input type="text" class="form-control" name="fup_tier_name[]" maxlength="40" placeholder="{Lang::T('Tier name')}" aria-label="{Lang::T('Tier name')}">
                    <div class="nf-pair nf-pair--sm"><input type="number" class="form-control" name="fup_tier_threshold[]" min="0" step="any" placeholder="100" aria-label="{Lang::T('Threshold')}" required>
                        <select class="form-control" name="fup_tier_threshold_unit[]" aria-label="{Lang::T('Unit')}"><option value="GB">GB</option><option value="MB">MB</option></select></div>
                    <div class="nf-pair nf-pair--sm"><input type="number" class="form-control" name="fup_tier_down[]" min="0" step="any" placeholder="1" aria-label="{Lang::T('Download Speed')}" required>
                        <select class="form-control" name="fup_tier_down_unit[]" aria-label="{Lang::T('Unit')}"><option value="Mbps">Mbps</option><option value="Kbps">Kbps</option></select></div>
                    <div class="nf-pair nf-pair--sm"><input type="number" class="form-control" name="fup_tier_up[]" min="0" step="any" placeholder="512" aria-label="{Lang::T('Upload Speed')}" required>
                        <select class="form-control" name="fup_tier_up_unit[]" aria-label="{Lang::T('Unit')}"><option value="Mbps">Mbps</option><option value="Kbps" selected>Kbps</option></select></div>
                    <button type="button" class="ls-btn ls-btn--sm ls-btn--icon ls-btn--danger" data-fup-remove title="{Lang::T('Remove')}" aria-label="{Lang::T('Remove')}"><i class="fa fa-trash" aria-hidden="true"></i></button>
                </div>
            </template>
            {/if}

            {* price and validity *}
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-tag" aria-hidden="true"></i> {Lang::T('Price and validity')}</h3></div>
                </header>
                <div class="st-card-body">
                    {* one row that wraps: price, price before discount (edit), validity, expiry day (postpaid) *}
                    <div class="nf__row nf__row--fit">
                        <div class="nf__field">
                            <label class="nf__label" for="price">{Lang::T('Package Price')}
                                {if $nf_tax > 0}<small>{number_format($nf_tax, 2)} % {Lang::T('Tax Rates will be added')}</small>{/if}</label>
                            <div class="nf__money"><span aria-hidden="true">{$_c['currency_code']|escape}</span>
                                <input type="number" class="form-control" id="price" name="price" min="0" step="any" required
                                    value="{$d['price']|default:''|escape}" placeholder="0" data-nf-sum></div>
                        </div>
                        {if $nf_edit}
                        <div class="nf__field">
                            <label class="nf__label" for="price_old">{Lang::T('Price Before Discount')} <small>{Lang::T('Optional')}</small></label>
                            <div class="nf__money"><span aria-hidden="true">{$_c['currency_code']|escape}</span>
                                <input type="number" class="form-control" id="price_old" name="price_old" min="0" step="any"
                                    value="{$d['price_old']|default:''|escape}" placeholder="0" data-nf-sum></div>
                        </div>
                        {/if}
                        <div class="nf__field nf__field--pair">
                            <label class="nf__label" for="validity">{Lang::T('Package Validity')}</label>
                            <div class="nf-pair">
                                <input type="number" class="form-control" id="validity" name="validity" min="0" step="1" required
                                    value="{$d['validity']|default:''|escape}" placeholder="30" data-nf-sum>
                                <select class="form-control" id="validity_unit" name="validity_unit" data-nf-sum data-value="{$d['validity_unit']|default:'Days'|escape}"></select>
                            </div>
                        </div>
                        <div class="nf__field" id="expired_date" {if $nf_prepaid}style="display:none"{/if}>
                            <label class="nf__label" for="expired_day">{Lang::T('Expired Date')} <small>{Lang::T('Day of the month')}</small></label>
                            <input type="number" class="form-control" id="expired_day" name="expired_date" min="1" max="28" step="1"
                                value="{if ($d['expired_date']|default:0) >= 1 && ($d['expired_date']|default:0) <= 28}{$d['expired_date']|escape}{else}20{/if}" {if $nf_prepaid}disabled{/if} data-nf-sum>
                        </div>
                    </div>
                    <p class="nf__hint nf__hint--tight">{if $nf_edit}{Lang::T('For Discount Rate, this is price before get discount, must be more expensive with real price')}. {/if}{Lang::T('1 Period = 1 Month, Expires the 20th of each month')}</p>
                </div>
            </section>

            {* router and pool *}
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-server" aria-hidden="true"></i> {Lang::T('Router')}</h3></div>
                </header>
                <div class="st-card-body">
                    {* one row: the router and (PPPoE, VPN) its IP pool *}
                    <div class="nf__row nf__row--fit">
                        {if $nf_edit}
                        <input type="hidden" name="routers" value="{$d['routers']|default:''|escape}">
                        <div class="nf__field">
                            <label class="nf__label" for="nf_router_ro">{Lang::T('Router Name')}</label>
                            <input type="text" class="form-control nf__ro" id="nf_router_ro" readonly tabindex="-1"
                                value="{if $nf_radius}RADIUS{else}{$d['routers']|escape}{/if}">
                        </div>
                        {else}
                        <div class="nf__field" data-nf-router-field>
                            <label class="nf__label" for="routers">{Lang::T('Router Name')} <small><a href="{Text::url('routers/add')}">{Lang::T('Add Router')}</a></small></label>
                            <select id="routers" name="routers" class="form-control select2" required>
                                <option value="">{Lang::T('Select Routers')}</option>
                                {foreach $r as $rs}
                                    <option value="{$rs['name']|escape}" data-router-id="{$rs['id']|escape}">{$rs['name']|escape}</option>
                                {/foreach}
                            </select>
                            {* the chosen router's id goes with its name: the save checks it still names that router *}
                            <input type="hidden" name="router_id" value="">
                        </div>
                        {/if}
                        {if $nf_kind != 'hotspot'}
                        <div class="nf__field">
                            <label class="nf__label" for="pool_name">{Lang::T('IP Pool')} <small><a href="{Text::url('pool/add')}">{Lang::T('Add Pool')}</a></small></label>
                            <select id="pool_name" name="pool_name" class="form-control select2" required>
                                {if $nf_edit}
                                    {foreach $p as $ps}
                                        <option value="{$ps['pool_name']|escape}" {if $d['pool'] == $ps['pool_name']}selected{/if}>{$ps['pool_name']|escape}</option>
                                    {/foreach}
                                {else}
                                    <option value="">{Lang::T('Select Pool')}</option>
                                {/if}
                            </select>
                        </div>
                        {/if}
                    </div>
                    <p class="nf__hint nf__hint--tight">{if $nf_edit}{Lang::T('The router cannot be changed after the package is saved.')}{else}{Lang::T('Cannot be change after saved')}.{if $nf_kind != 'hotspot'} {Lang::T('The pools of the chosen router.')}{/if}{/if}</p>
                </div>
            </section>

            {if $nf_edit}
            <section class="ls-card">
                <header class="st-card-head">
                    <div>
                        <h3><i class="fa fa-hourglass-end" aria-hidden="true"></i> {Lang::T('Expired Action')}</h3>
                        <small>{Lang::T('When Expired, customer will be move to selected internet package')}</small>
                    </div>
                </header>
                <div class="st-card-body">
                    <div class="nf__field">
                        <label class="nf__label" for="plan_expired">{Lang::T('Expired Internet Package')} <small>{Lang::T('Optional')}</small></label>
                        <select id="plan_expired" name="plan_expired" class="form-control select2">
                            <option value="0">{Lang::T('Default - Remove Customer')}</option>
                            {foreach $exps as $exp}
                                {if $exp['id'] != $d['id']}<option value="{$exp['id']|escape}" {if $d['plan_expired'] == $exp['id']}selected{/if}>{$exp['name_plan']|escape}</option>{/if}
                            {/foreach}
                        </select>
                    </div>
                </div>
            </section>

            {if !$nf_radius}
            <section class="ls-card">
                <header class="st-card-head">
                    <div>
                        <h3><i class="fa fa-code" aria-hidden="true"></i> {Lang::T('Router scripts')} <small class="nf__inline-opt">{Lang::T('Optional')}</small></h3>
                        <small>{Lang::T('RouterOS script the router runs when a customer on this package connects and disconnects.')}</small>
                    </div>
                </header>
                <div class="st-card-body nf-code">
                    <div class="nf__field">
                        <label class="nf__label" for="code">{Lang::T('on-login / on-up')}</label>
                        <textarea class="form-control" id="code" name="on_login" rows="8" spellcheck="false">{$d['on_login']|default:''|escape}</textarea>
                    </div>
                    <div class="nf__field">
                        <label class="nf__label" for="code2">{Lang::T('on-logout / on-down')}</label>
                        <textarea class="form-control" id="code2" name="on_logout" rows="8" spellcheck="false">{$d['on_logout']|default:''|escape}</textarea>
                    </div>
                </div>
            </section>
            {else}
            {* not shown for a RADIUS package, but kept: the save writes both fields *}
            <input type="hidden" name="on_login" value="{$d['on_login']|default:''|escape}">
            <input type="hidden" name="on_logout" value="{$d['on_logout']|default:''|escape}">
            {/if}
            {/if}
        </div>

        <aside class="nf__side">
            <section class="ls-card">
                <header class="st-card-head">
                    <div><h3><i class="fa fa-eye" aria-hidden="true"></i> {Lang::T('Summary')}</h3></div>
                </header>
                <div class="mc-rows nf__switches">
                    <input type="hidden" name="enabled" value="0">
                    <label class="mc-row mc-row--switch">
                        <input type="checkbox" name="enabled" value="1" {if ($d['enabled']|default:1) == 1}checked{/if}>
                        <span class="mc-row__icon"><i class="fa fa-power-off" aria-hidden="true"></i></span>
                        <span class="mc-row__text">
                            <b>{Lang::T('Active')}</b>
                            <small>{Lang::T('Customer cannot buy disabled Package, but admin can recharge it, use it if you want only admin recharge it')}</small>
                        </span>
                        <span class="mc-switch__track" aria-hidden="true"></span>
                    </label>
                </div>
                <dl class="nf__facts nf-sum" aria-live="polite">
                    <div><dt>{Lang::T('Price')}</dt><dd data-sum="price">&ndash;</dd></div>
                    <div><dt>{Lang::T('Validity')}</dt><dd data-sum="validity">&ndash;</dd></div>
                    <div><dt>{Lang::T('Speed')}</dt><dd data-sum="speed">&ndash;</dd></div>
                    {if $nf_kind == 'hotspot'}
                    <div><dt>{Lang::T('Usage')}</dt><dd data-sum="usage">&ndash;</dd></div>
                    <div><dt>{Lang::T('Shared Users')}</dt><dd data-sum="shared">&ndash;</dd></div>
                    {/if}
                </dl>
                <footer class="st-card-foot">
                    <a class="ls-btn" href="{Text::url($nf_list)}"><i class="fa fa-times" aria-hidden="true"></i> {Lang::T('Cancel')}</a>
                    {* type=button: the footer script spins every submit button, which fights the confirm dialog; ask() submits the form *}
                    <button type="button" class="ls-btn ls-btn--primary"
                        onclick="return this.form.reportValidity() && ask(this, '{$nf_ask|escape:'javascript'}')">
                        <i class="fa fa-save" aria-hidden="true"></i> {Lang::T('Save Changes')}</button>
                </footer>
            </section>
        </aside>
    </div>
</form>

{literal}
<script>
(function () {
    var form = document.querySelector('form.nf-plan');
    var $ = function (s) { return form.querySelector(s); };
    var t = function (k) { return form.getAttribute('data-t-' + k); };
    var kind = form.getAttribute('data-kind');
    var unit = $('#validity_unit');

    // the validity units: prepaid counts minutes to months, postpaid runs in periods (a month that ends on a set day)
    var units = function () {
        var pre = $('input[name=prepaid][value=yes]').checked;
        var want = unit.value || unit.getAttribute('data-value');
        unit.innerHTML = document.getElementById(pre ? 'nfUnitsPre' : 'nfUnitsPost').innerHTML;
        if (Array.prototype.some.call(unit.options, function (o) { return o.value === want; })) unit.value = want;
        else if (pre) unit.value = 'Days';
        $('#expired_date').style.display = pre ? 'none' : '';
        $('#expired_day').disabled = pre; // prepaid: the day is not used, so it is neither checked nor sent
    };
    form.querySelectorAll('[data-nf-billing]').forEach(function (r) { r.addEventListener('change', function () { units(); sum(); }); });
    units();

    // limits (Hotspot): the same as custom.js does, also on load
    var limits = function () {
        if (kind !== 'hotspot') return;
        var limited = $('#Limited').checked, lt = form.querySelector('input[name=limit_type]:checked');
        lt = lt ? lt.value : 'Time_Limit';
        $('#Type').style.display = limited ? '' : 'none';
        $('#TimeLimit').style.display = limited && lt !== 'Data_Limit' ? '' : 'none';
        $('#DataLimit').style.display = limited && lt !== 'Time_Limit' ? '' : 'none';
        // a limit that is shown must be filled in (the database keeps whole numbers); a hidden one is still sent, so an
        // invalid value left in it (1.5, -1) goes back to 0 instead of silently blocking Save
        [['#time_limit', limited && lt !== 'Data_Limit'], ['#data_limit', limited && lt !== 'Time_Limit']].forEach(function (x) {
            var f = $(x[0]);
            f.required = x[1];
            if (!x[1] && !f.checkValidity()) f.value = '0';
        });
    };
    form.querySelectorAll('[data-nf-limit]').forEach(function (r) { r.addEventListener('change', function () { limits(); sum(); }); });

    // the chosen router's id (add), kept beside its name, so a router renamed and its name taken by another while this form
    // is open is refused on save instead of the package going to the other router
    var rsel = $('#routers'), rid = $('input[name=router_id]');
    if (rsel && rid) {
        var syncRid = function () { var o = rsel.options[rsel.selectedIndex]; rid.value = o ? (o.getAttribute('data-router-id') || '') : ''; };
        rsel.addEventListener('change', syncRid);
        if (window.jQuery) jQuery(rsel).on('change', syncRid); // select2 fires jQuery's change
        syncRid();
    }

    // a RADIUS package (add): no router; its device is Radius, and PPPoE takes the pools kept for Radius
    var rad = $('[data-nf-radius]');
    if (rad) {
        var dev = $('#device'), routers = $('#routers'), field = $('[data-nf-router-field]');
        rad.addEventListener('change', function () {
            var on = rad.checked, def = form.getAttribute('data-device');
            if (on && Array.prototype.some.call(dev.options, function (o) { return o.value === 'Radius'; }) && dev.value === def) dev.value = 'Radius';
            if (!on && dev.value === 'Radius') dev.value = def;
            routers.required = !on;
            routers.disabled = on && kind !== 'hotspot';
            if (kind === 'hotspot') field.style.display = on ? 'none' : '';
            if (on && kind !== 'hotspot' && window.jQuery) {
                jQuery.ajax({ url: form.getAttribute('data-pool-url'), data: 'routers=radius', cache: false, success: function (msg) { jQuery('#pool_name').html(msg); } });
            } else if (!on && kind !== 'hotspot' && window.jQuery) {
                jQuery('#routers').trigger('change'); // custom.js loads the router's pools again
            }
        });
    }

    // the summary on the side
    var cur = form.getAttribute('data-cur'), tax = parseFloat(form.getAttribute('data-tax')) || 0;
    var money = function (n) { return cur + ' ' + n.toLocaleString(undefined, { maximumFractionDigits: 2 }); };
    var put = function (k, v) { var e = form.querySelector('[data-sum="' + k + '"]'); if (e) e.textContent = v || '–'; };
    var sel = function (s) { var e = $(s); return e && e.selectedIndex >= 0 ? e.options[e.selectedIndex].text.trim() : ''; };
    var sum = function () {
        var price = parseFloat($('#price').value), old = $('#price_old') ? parseFloat($('#price_old').value) : NaN;
        if (isFinite(price)) {
            var s = money(tax > 0 ? price * (1 + tax / 100) : price) + (tax > 0 ? ' (' + t('tax') + ')' : '');
            if (isFinite(old) && old > price && old > 0) s += ' · ' + Math.round((1 - price / old) * 100) + '% ' + t('off');
            put('price', s);
        } else put('price', '');
        var v = $('#validity').value;
        if (!$('input[name=prepaid][value=yes]').checked && unit.value === 'Period') {
            put('validity', (v ? v + ' × ' : '') + sel('#validity_unit') + ' · ' + t('day') + ' ' + ($('#expired_day').value || 20) + ' ' + t('month'));
        } else put('validity', v ? v + ' ' + sel('#validity_unit') : '');
        var bw = $('#id_bw'); put('speed', bw && bw.value ? sel('#id_bw') : '');
        if (kind === 'hotspot') {
            if (!$('#Limited').checked) put('usage', t('unlimited'));
            else {
                var lt = form.querySelector('input[name=limit_type]:checked').value, parts = [];
                if (lt !== 'Data_Limit') parts.push(($('#time_limit').value || 0) + ' ' + sel('#time_unit'));
                if (lt !== 'Time_Limit') parts.push(($('#data_limit').value || 0) + ' ' + sel('#data_unit'));
                put('usage', parts.join(' + '));
            }
            var n = parseInt($('#sharedusers').value, 10);
            put('shared', isFinite(n) ? n + ' ' + (n === 1 ? t('device') : t('devices')) : '');
        }
    };
    form.querySelectorAll('[data-nf-sum], #id_bw, #validity_unit').forEach(function (e) { e.addEventListener('input', sum); e.addEventListener('change', sum); });
    if (window.jQuery) jQuery('#id_bw').on('change', sum); // select2 fires jQuery's change
    limits();
    sum();
})();
</script>
{/literal}

<style>
    .nf-fup__body > * + * { margin-top: 14px; }
    .nf-fup__box { border: 1px solid var(--ls-line); border-radius: 10px; padding: 14px; }
    .nf-fup__box > * + * { margin-top: 12px; }
    .nf-fup__head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
    .nf-fup__head b { font-size: 13px; color: var(--ls-ink); }
    .nf-fup__head small { color: var(--ls-muted); }
    .nf-fup__head .nf__hint { margin-top: 2px; }
    .nf-fup__tiers > * + * { margin-top: 8px; }
    #nfFupNight > * + * { margin-top: 12px; }
    #nfFupNight > .nf__hint--tight { margin-top: 6px; }
    .nf-fup__tier, .nf-fup__labels { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr) minmax(0, 1.2fr) minmax(0, 1.2fr) 34px; gap: 8px; align-items: center; }
    .nf-fup__labels { font-size: 11px; font-weight: 600; color: var(--ls-muted); }
    .nf-pair--sm { grid-template-columns: minmax(0, 1fr) minmax(0, 92px); }
    .nf-check.nf-check--plain { height: auto; padding: 0; border: 0; align-items: flex-start; }
    .nf-check.nf-check--plain small { display: block; font-weight: 400; color: var(--ls-muted); }
    @media (max-width: 760px) {
        .nf-fup__labels { display: none; }
        .nf-fup__tier { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); padding-bottom: 8px; border-bottom: 1px dashed var(--ls-line); }
        .nf-fup__tier > button { justify-self: end; }
    }
</style>
{literal}
<script>
// Fair Usage Policy section: a part switched off has its fields disabled (not sent, not checked), tiers added and removed here
(function () {
    var form = document.querySelector('form.nf-plan');
    var tiers = form && form.querySelector('[data-fup-tiers]');
    if (!tiers) return;
    var sync = function () {
        form.querySelectorAll('[data-fup-toggle]').forEach(function (box) {
            var part = form.querySelector(box.getAttribute('data-fup-toggle'));
            var on = box.checked && !box.disabled;
            part.hidden = !on;
            part.querySelectorAll('input, select').forEach(function (f) {
                if (f.hasAttribute('data-fup-toggle')) { f.disabled = !on; return; }
                // a field inside a part that is off, or inside one whose parent part is off
                f.disabled = !on || !!f.closest('[hidden]');
            });
        });
        form.querySelectorAll('[data-fup-req]').forEach(function (f) { f.required = !f.disabled; });
        form.querySelector('[data-fup-labels]').hidden = !tiers.querySelector('[data-fup-tier]');
    };
    form.querySelectorAll('[data-fup-toggle]').forEach(function (box) { box.addEventListener('change', sync); });
    form.querySelector('[data-fup-add]').addEventListener('click', function () {
        tiers.appendChild(document.getElementById('nfFupTier').content.cloneNode(true));
        var rows = tiers.querySelectorAll('[data-fup-tier]');
        var name = rows[rows.length - 1].querySelector('input[name="fup_tier_name[]"]');
        name.value = 'Tier ' + rows.length;
        name.focus();
        sync();
    });
    tiers.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fup-remove]');
        if (b) { b.closest('[data-fup-tier]').remove(); sync(); }
    });
    sync();
})();
</script>
{/literal}
