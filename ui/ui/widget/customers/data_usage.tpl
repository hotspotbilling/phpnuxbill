{* What each running plan used; the days are on the Data Usage page *}
<link rel="stylesheet" href="{$app_url}/ui/ui/styles/data-usage.css?2026.12.25" />
<div class="box box-primary box-solid">
    <div class="box-header">
        <h3 class="box-title">{Lang::T('Data Usage')}</h3>
    </div>
    <div class="du du-pad du-plans">
        {include file="widget/data-usage-plans.tpl" plans=$data_usage['plans']}
        <a class="btn btn-default btn-block du-more" href="{Text::url('usage')}">{Lang::T('See details')}</a>
    </div>
</div>
