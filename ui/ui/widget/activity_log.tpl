<div class="panel panel-info panel-hovered mb20 activities nux-widget-activity">
    <div class="panel-heading"><a class="nux-panel-title-link" href="{Text::url('logs')}">{Lang::T('Activity Log')}</a></div>
    <div class="panel-body">
        {if $dlog}
            <ul class="list-unstyled nux-activity">
                {foreach $dlog as $dl}
                    <li class="primary">
                        <span class="point" aria-hidden="true"></span>
                        <p>{$dl['description']}</p>
                        <span class="time small text-muted">{Lang::timeElapsed($dl['date'],true)}</span>
                    </li>
                {/foreach}
            </ul>
        {else}
            <div class="nux-widget-empty-inline">
                <i class="ion ion-ios-pulse" aria-hidden="true"></i>
                <span>{Lang::T('No activity yet')}</span>
            </div>
        {/if}
    </div>
</div>
