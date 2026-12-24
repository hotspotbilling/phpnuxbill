{* A customer's data usage (DataUsage::forCustomer()): what each active plan used, and the last 30 days. $data_usage *}
<link rel="stylesheet" href="{$app_url}/ui/ui/styles/data-usage.css?2026.12.25" />
<div class="du du-pad">
    {include file="widget/data-usage-plans.tpl" plans=$data_usage['plans']}
    {include file="widget/data-usage-chart.tpl" chart=$data_usage['chart'] chart_title=Lang::T('Last 30 days')}
</div>
