{include file="sections/header.tpl"}
<!-- reports-daily -->
<div class="nux-report">
    <aside class="nux-report-side">
        <form method="get" class="form">
            <div class="box">
                <div class="box-header" onclick="showFilter()" style="cursor: pointer;">
                    <h3 class="box-title">{Lang::T('Filter')}</h3>
                </div>
                <div id="filter_box" class="box-body hidden-xs hidden-sm hidden-md">
                    <label class="nux-check">
                        <input type="checkbox" id="show_chart" onclick="return setShowChart()">
                        <span>{Lang::T('Show chart')}</span>
                    </label>
                    <input type="hidden" name="_route" value="reports">
                    <div class="nux-field">
                        <label>{Lang::T('Start Date')}</label>
                        <input type="date" class="form-control" name="sd" value="{$sd}">
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('Start time')}</label>
                        <input type="time" class="form-control" name="ts" value="{$ts}">
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('End Date')}</label>
                        <input type="date" class="form-control" name="ed" value="{$ed}">
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('End Time')}</label>
                        <input type="time" class="form-control" name="te" value="{$te}">
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('Type')}</label>
                        <select class="form-control select2" name="tps[]" multiple>
                            {foreach $types as $type}
                                <option value="{$type}" {if in_array($type, $tps)}selected{/if}>{$type}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('Internet Plans')}</label>
                        <select class="form-control select2" name="plns[]" multiple>
                            {foreach $plans as $plan}
                                <option value="{$plan}" {if in_array($plan, $plns)}selected{/if}>{$plan}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('Methods')}</label>
                        <select class="form-control select2" name="mts[]" multiple>
                            {foreach $methods as $method}
                                <option value="{$method}" {if in_array($method, $mts)}selected{/if}>{$method}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="nux-field">
                        <label>{Lang::T('Routers')}</label>
                        <select class="form-control select2" name="rts[]" multiple>
                            {foreach $routers as $router}
                                <option value="{$router}" {if in_array($router, $rts)}selected{/if}>{Lang::T($router)}</option>
                            {/foreach}
                        </select>
                    </div>
                    <input type="submit" class="btn btn-primary btn-block" value="{Lang::T('Search')}">
                </div>
            </div>
        </form>
    </aside>

    <div class="nux-report-main">
        <span id="chart_area" class="hidden">
            <div class="nux-chart-grid">
                <div class="box">
                    <div class="box-header">
                        <h3 class="box-title">{Lang::T('Type')}</h3>
                    </div>
                    <div class="box-body">
                        <canvas id="cart_type"></canvas>
                        <div class="nux-chart-empty">No data</div>
                    </div>
                </div>
                <div class="box">
                    <div class="box-header">
                        <h3 class="box-title">{Lang::T('Internet Plans')}</h3>
                    </div>
                    <div class="box-body">
                        <canvas id="cart_plan"></canvas>
                        <div class="nux-chart-empty">No data</div>
                    </div>
                </div>
                <div class="box">
                    <div class="box-header">
                        <h3 class="box-title">{Lang::T('Methods')}</h3>
                    </div>
                    <div class="box-body">
                        <canvas id="cart_method"></canvas>
                        <div class="nux-chart-empty">No data</div>
                    </div>
                </div>
                <div class="box">
                    <div class="box-header">
                        <h3 class="box-title">{Lang::T('Routers')}</h3>
                    </div>
                    <div class="box-body">
                        <canvas id="cart_router"></canvas>
                        <div class="nux-chart-empty">No data</div>
                    </div>
                </div>
            </div>
            <div class="box">
                <div class="box-header">
                    <h3 class="box-title">{Lang::dateFormat($sd)} - {Lang::dateFormat($ed)}
                        <sup>{Lang::T('Max 30 days')}</sup>
                    </h3>
                </div>
                <div class="box-body nux-chart-line">
                    <canvas id="line_cart"></canvas>
                    <div class="nux-chart-empty">No data</div>
                </div>
            </div>
        </span>

        <div class="box">
            <div class="box-header">
                <h3 class="box-title">{Lang::T('Reports')}</h3>
                <div class="box-tools pull-right">
                    <a href="{Text::url('export/print-by-date&')}{$filter}" class="btn btn-default btn-xs"
                        target="_blank" title="Print"><i class="ph-bold ph-printer"></i></a>
                    <a href="{Text::url('export/pdf-by-date&')}{$filter}" class="btn btn-default btn-xs"
                        title="PDF"><i class="ph-bold ph-file-pdf"></i></a>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-condensed">
                    <thead>
                        <tr>
                            <th>{Lang::T('Username')}</th>
                            <th>{Lang::T('Fullname')}</th>
                            <th>{Lang::T('Type')}</th>
                            <th>{Lang::T('Plan Name')}</th>
                            <th class="text-right">{Lang::T('Plan Price')}</th>
                            <th>{Lang::T('Created On')}</th>
                            <th>{Lang::T('Expires On')}</th>
                            <th>{Lang::T('Method')}</th>
                            <th>{Lang::T('Routers')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $d as $ds}
                            <tr>
                                <td>{$ds['username']}</td>
                                <td>{$ds['fullname']}</td>
                                <td>{$ds['type']}</td>
                                <td>{$ds['plan_name']}</td>
                                <td class="text-right">{Lang::moneyFormat($ds['price'])}</td>
                                <td>{Lang::dateAndTimeFormat($ds['recharged_on'],$ds['recharged_time'])}</td>
                                <td>{Lang::dateAndTimeFormat($ds['expiration'],$ds['time'])}</td>
                                <td>{$ds['method']}</td>
                                <td>{$ds['routers']}</td>
                            </tr>
                        {/foreach}
                        <tr>
                            <th>{Lang::T('Total')}</th>
                            <th class="text-right">{Lang::moneyFormat($dr)}</th>
                            <td colspan="7"></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="box-footer">
                <p class="text-center small">{Lang::T('All Transactions at Date')}:
                    {Lang::dateAndTimeFormat($sd, $ts)} - {Lang::dateAndTimeFormat($ed, $te)}</p>
            </div>
        </div>
    </div>
</div>

{include file="pagination.tpl"}

<div class="bs-callout bs-callout-warning bg-gray">
    <h4>{Lang::T('Information')}</h4>
    <p>{Lang::T('Export and Print will show all data without pagination')}.</p>
</div>

<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-autocolors" defer></script>
{* Chart.js itself is loaded (deferred) by the admin header; the previous
   duplicate <script> for chart.min.js here was removed. Deferred scripts run
   before DOMContentLoaded, where Chart.register(autocolors) happens below. *}

{literal}
    <script>
        var isShow = false;

        function showFilter() {
            if (isShow) {
                $("#filter_box").addClass("hidden-xs");
                $("#filter_box").addClass("hidden-sm");
                $("#filter_box").addClass("hidden-md");
                isShow = false;
            } else {
                $("#filter_box").removeClass("hidden-xs");
                $("#filter_box").removeClass("hidden-sm");
                $("#filter_box").removeClass("hidden-md");
                isShow = true;
            }
        }

        var nuxPalette = ['#2563eb', '#3b82f6', '#60a5fa', '#16a34a', '#d97706', '#a1a1aa'];

        function nuxChartEmpty(id, empty) {
            var canvas = document.getElementById(id);
            if (!canvas || !canvas.parentNode) {
                return;
            }
            canvas.parentNode.classList.toggle('is-empty', !!empty);
        }

        document.addEventListener("DOMContentLoaded", function() {
            const autocolors = window['chartjs-plugin-autocolors'];
            Chart.register(autocolors);
            var options = {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    autocolors: {
                        enabled: false
                    },
                    legend: {
                        position: 'bottom',
                        labels: {
                            boxWidth: 8,
                            boxHeight: 8,
                            usePointStyle: true,
                            font: { size: 11 }
                        }
                    }
                }
            };

            function create_cart(field, labels, datas, options) {
                labels = Array.isArray(labels) ? labels : [];
                datas = Array.isArray(datas) ? datas : [];
                var total = datas.reduce(function(a, b) { return a + Number(b || 0); }, 0);
                nuxChartEmpty(field, !total);
                if (!total) {
                    return;
                }
                new Chart(document.getElementById(field), {
                    type: 'doughnut',
                    data: {
                        labels: labels,
                        datasets: [{
                            data: datas,
                            backgroundColor: labels.map(function(_, i) {
                                return nuxPalette[i % nuxPalette.length];
                            }),
                            borderWidth: 0
                        }]
                    },
                    options: Object.assign({}, options, { cutout: '62%' })
                });
            }

            function showChart() {
                // get cart one by one
                $.getJSON("{/literal}{Text::url('reports/ajax/type&', $filter)}{literal}", function( data ) {
                    create_cart('cart_type', data.labels, data.datas, options);
                    $.getJSON("{/literal}{Text::url('reports/ajax/plan&', $filter)}{literal}", function( data ) {
                        create_cart('cart_plan', data.labels, data.datas, options);
                        $.getJSON("{/literal}{Text::url('reports/ajax/method&', $filter)}{literal}", function( data ) {
                            create_cart('cart_method', data.labels, data.datas, options);
                            $.getJSON("{/literal}{Text::url('reports/ajax/router&', $filter)}{literal}", function( data ) {
                                create_cart('cart_router', data.labels, data.datas, options);
                                getLineChartData();
                            });
                        });
                    });
                });
            }

            if (getCookie('show_report_graph') != 'hide') {
                $("#chart_area").removeClass("hidden");
                document.getElementById('show_chart').checked = true;
                showChart();
            }

        });

        function setShowChart() {
            if (document.getElementById('show_chart').checked) {
                setCookie('show_report_graph', 'show', 30);
            } else {
                setCookie('show_report_graph', 'hide', 30);
            }
            location.reload();
        }

        function getLineChartData() {
            $.getJSON("{/literal}{Text::url('reports/ajax/line&', $filter)}{literal}", function( data ) {
                var datasets = Array.isArray(data.datas) ? data.datas : [];
                var total = 0;
                datasets.forEach(function(dataset) {
                    (dataset.data || []).forEach(function(value) { total += Number(value || 0); });
                });
                nuxChartEmpty('line_cart', !total);
                if (!total) {
                    return;
                }

                var linechart = new Chart(document.getElementById('line_cart'), {
                    type: 'line',
                    data: {
                        labels: data.labels,
                        datasets: datasets.map(function(dataset, i) {
                            return Object.assign({}, dataset, {
                                borderColor: nuxPalette[i % nuxPalette.length],
                                backgroundColor: 'transparent',
                                borderWidth: 2,
                                tension: 0.35,
                                pointRadius: 2,
                                pointHoverRadius: 4
                            });
                        }),
                    },
                    options: {
                        maintainAspectRatio: false,
                        plugins: {
                            autocolors: {
                                enabled: false
                            },
                            legend: {
                                position: 'bottom',
                                labels: {
                                    boxWidth: 8,
                                    boxHeight: 8,
                                    usePointStyle: true,
                                    font: { size: 11 }
                                }
                            }
                        },
                        scales: {
                            x: {
                                grid: { display: false },
                                ticks: { color: '#a1a1aa', font: { size: 10 } }
                            },
                            y: {
                                beginAtZero: true,
                                grid: { color: 'rgba(161, 161, 170, .18)' },
                                ticks: { color: '#a1a1aa', font: { size: 10 } }
                            }
                        }
                    }
                });
            });
        }
    </script>
{/literal}

{include file="sections/footer.tpl"}
