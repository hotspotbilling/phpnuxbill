<div class="box box-solid ">
    <div class="box-header">
        <h3 class="box-title">{Lang::T('Monthly Registered Customers')}</h3>

        <div class="box-tools pull-right">
            <button type="button" class="btn btn-default btn-xs" data-widget="collapse"><i class="ph-bold ph-minus"></i>
            </button>
            <a href="{Text::url('dashboard&refresh')}" class="btn btn-default btn-xs"><i class="ph-bold ph-arrows-clockwise"></i>
            </a>
        </div>
    </div>
    <div class="box-body border-radius-none nux-widget-chart{if $chart.empty} is-empty{/if}">
        {if !$chart.empty}
        <div class="nux-chart" data-nux-chart>
            <div class="nux-chart-layout">
                <div class="nux-chart-ticks" aria-hidden="true">
                    {foreach $chart.ticks as $t}<span style="top:{$t.top}%">{$t.label}</span>{/foreach}
                </div>
                <div class="nux-chart-plot" role="group" aria-label="{Lang::T('Monthly Registered Customers')}">
                    {foreach $chart.ticks as $t}<i class="nux-chart-gridline" style="bottom:{$t.pos}%"></i>{/foreach}
                    {foreach $chart.points as $p}
                    <div class="nux-chart-col">
                        <div class="nux-chart-bar" tabindex="-1" role="img" aria-label="{$p.label}, {$p.tooltip}" style="--h:{$p.height};--frac:{$p.frac};--d:{$p.delay}s">
                            <div class="nux-chart-shape" aria-hidden="true">
                                <div class="nux-chart-body"></div>
                                <div class="nux-chart-cap"{if $p.height lt 1} style="opacity:0"{/if}></div>
                            </div>
                            <div class="nux-chart-tip" aria-hidden="true">{$p.tooltip}</div>
                        </div>
                    </div>
                    {/foreach}
                </div>
            </div>
            <div class="nux-chart-labels" aria-hidden="true">
                {foreach $chart.points as $p}<span>{$p.label}</span>{/foreach}
            </div>
        </div>
        {/if}
        <div class="nux-widget-empty">No data yet</div>
    </div>
</div>
