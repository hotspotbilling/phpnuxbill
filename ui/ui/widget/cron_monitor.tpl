{if $run_date}
    {assign var="current_time" value=$smarty.now}
    {assign var="run_time" value=strtotime($run_date)}
    {if $current_time - $run_time > 3600}
        <div class="panel panel-cron-warning panel-hovered mb20 activities">
            <div class="panel-heading"><i class="ph-bold ph-clock" aria-hidden="true"></i><span>{Lang::T('Cron has not run for over 1 hour. Please check your setup.')}</span></div>
        </div>
    {else}
        <div class="panel panel-cron-success panel-hovered mb20 activities">
            <div class="panel-heading"><span>{Lang::T('Cron Job last ran on')}: {$run_date}</span></div>
        </div>
    {/if}
{else}
    <div class="panel panel-cron-danger panel-hovered mb20 activities">
        <div class="panel-heading"><i class="ph-bold ph-warning" aria-hidden="true"></i><span>{Lang::T('Cron appear not been setup, please check your cron setup.')}</span></div>
    </div>
{/if}
