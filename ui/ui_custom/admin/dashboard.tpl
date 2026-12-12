{include file="sections/header.tpl"}

{function showWidget pos=0}
    {foreach $widgets as $w}
        {if $w['position'] == $pos}
            {$w['content']}
        {/if}
    {/foreach}
{/function}

{assign dtipe value="dashboard_`$tipeUser`"}
{assign dlayout value=$_c[$dtipe]}

{if $dlayout eq '' || $dlayout eq '12.7,5.12'}
    {* Stock installs use a four-slot layout that cannot hold today's widget
       set, so they get a responsive twelve-column dashboard instead.
       Custom layouts are still honoured below. *}
    {assign dashOrder ['top_widget','default_info_row','graph_monthly_sales','graph_monthly_registered_customers','graph_customers_insight','customer_expired','voucher_stocks','info_payment_gateway','cron_monitor','mikrotik_cron_monitor','activity_log']}
    {assign dashWide ['top_widget','default_info_row','cron_monitor','mikrotik_cron_monitor','activity_log']}
    <div class="nux-dash-grid">
        {foreach $dashOrder as $dn}
            {foreach $widgets as $w}
                {if $w['widget'] eq $dn}
                    <div
                        class="nux-dash-item {if in_array($dn, $dashWide)}nux-span-12{else}nux-span-6{/if}">
                        {$w['content']}
                    </div>
                {/if}
            {/foreach}
        {/foreach}
        {foreach $widgets as $w}
            {if !in_array($w['widget'], $dashOrder)}
                <div class="nux-dash-item nux-span-6">{$w['content']}</div>
            {/if}
        {/foreach}
    </div>
{else}
    {assign rows explode(".", $dlayout)}
    {assign pos 1}
    {foreach $rows as $cols}
        {if $cols == 12}
            <div class="row">
                <div class="col-md-12">
                    {showWidget widgets=$widgets pos=$pos}
                </div>
            </div>
            {assign pos value=$pos+1}
        {else}
            {assign colss explode(",", $cols)}
            <div class="row">
                {foreach $colss as $c}
                    <div class="col-md-{$c}">
                        {showWidget widgets=$widgets pos=$pos}
                    </div>
                    {assign pos value=$pos+1}
                {/foreach}
            </div>
        {/if}
    {/foreach}
{/if}

{if $_c['new_version_notify'] != 'disable'}
    <script>
        window.addEventListener('DOMContentLoaded', function() {
            // Cache the upstream version check for 24h instead of making two
            // external requests (one cache-busted) on every dashboard load.
            var VERSION_CHECK_KEY = 'nuxVersionCheckAt';
            var now = Date.now();
            var lastCheck = parseInt(localStorage.getItem(VERSION_CHECK_KEY) || '0', 10);
            if (!isNaN(lastCheck) && (now - lastCheck) < 24 * 60 * 60 * 1000) {
                return;
            }
            localStorage.setItem(VERSION_CHECK_KEY, String(now));
            $.getJSON("./version.json?" + Math.floor(now / 3600000), function(data) {
                var localVersion = data.version;
                $('#version').html('Version: ' + localVersion);
                $.getJSON(
                    "https://raw.githubusercontent.com/hotspotbilling/phpnuxbill/master/version.json?" +
                    Math.floor(now / 3600000),
                    function(data) {
                        var latestVersion = data.version;
                        if (localVersion !== latestVersion) {
                            $('#version').html('Latest Version: ' + latestVersion);
                            if (getCookie(latestVersion) != 'done') {
                                Swal.fire({
                                    icon: 'info',
                                    title: "New Version Available\nVersion: " + latestVersion,
                                    toast: true,
                                    position: 'bottom-right',
                                    showConfirmButton: true,
                                    showCloseButton: true,
                                    timer: 30000,
                                    confirmButtonText: '<a href="{Text::url('community')}#latestVersion" style="color: white;">Update Now</a>',
                                    timerProgressBar: true,
                                    didOpen: (toast) => {
                                        toast.addEventListener('mouseenter', Swal.stopTimer)
                                        toast.addEventListener('mouseleave', Swal
                                            .resumeTimer)
                                    }
                                });
                                setCookie(latestVersion, 'done', 7);
                            }
                        }
                    });
            });

        });
    </script>
{/if}

{include file="sections/footer.tpl"}
