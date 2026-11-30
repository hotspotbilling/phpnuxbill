<div class="row nux-metrics">
    {if in_array($_admin['user_type'],['SuperAdmin','Admin', 'Report'])}
        <div class="col-lg-3 col-xs-6">
            <div class="nux-metric">
                <div class="nux-metric-head">
                    <span class="nux-metric-label">{Lang::T('Income Today')}</span>
                    <span class="nux-metric-icon tone-blue"><i class="ion ion-clock"></i></span>
                </div>
                <div class="nux-metric-value"><sup>{$_c['currency_code']}</sup>
                    {number_format($iday,0,$_c['dec_point'],$_c['thousands_sep'])}</div>
                <a href="{Text::url('reports/by-date')}" class="nux-metric-foot">
                    <span>{Lang::T('Reports')}</span>
                    <i class="ion ion-chevron-right"></i>
                </a>
            </div>
        </div>
        <div class="col-lg-3 col-xs-6">
            <div class="nux-metric">
                <div class="nux-metric-head">
                    <span class="nux-metric-label">{Lang::T('Income This Month')}</span>
                    <span class="nux-metric-icon tone-green"><i class="ion ion-android-calendar"></i></span>
                </div>
                <div class="nux-metric-value"><sup>{$_c['currency_code']}</sup>
                    {number_format($imonth,0,$_c['dec_point'],$_c['thousands_sep'])}</div>
                <a href="{Text::url('reports/by-period')}" class="nux-metric-foot">
                    <span>{Lang::T('Reports')}</span>
                    <i class="ion ion-chevron-right"></i>
                </a>
            </div>
        </div>
    {/if}
    <div class="col-lg-3 col-xs-6">
        <div class="nux-metric">
            <div class="nux-metric-head">
                <span class="nux-metric-label">{Lang::T('Active Customers')}</span>
                <span class="nux-metric-icon tone-amber"><i class="ion ion-person"></i></span>
            </div>
            <div class="nux-metric-split">{$u_act}<span class="sep">/</span><span
                    class="muted">{$u_all-$u_act}</span></div>
            <a href="{Text::url('plan/list')}" class="nux-metric-foot">
                <span class="nux-metric-meta"><i class="nux-dot dot-green"></i>{Lang::T('Active')}
                    <i class="nux-dot dot-amber" style="margin-left:6px"></i>{Lang::T('Expired')}</span>
                <i class="ion ion-chevron-right"></i>
            </a>
        </div>
    </div>
    <div class="col-lg-3 col-xs-6">
        <div class="nux-metric">
            <div class="nux-metric-head">
                <span class="nux-metric-label">{Lang::T('Customers')}</span>
                <span class="nux-metric-icon"><i class="ion ion-android-people"></i></span>
            </div>
            <div class="nux-metric-value">{$c_all}</div>
            <a href="{Text::url('customers/list')}" class="nux-metric-foot">
                <span>{Lang::T('Manage')}</span>
                <i class="ion ion-chevron-right"></i>
            </a>
        </div>
    </div>
</div>
