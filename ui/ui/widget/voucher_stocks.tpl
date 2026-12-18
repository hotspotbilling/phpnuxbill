{if $_c['disable_voucher'] != 'yes' && ($stocks['unused'] > 0 || $stocks['used'] > 0)}
    <div class="panel panel-primary mb20 panel-hovered project-stats nux-widget-table">
        <div class="panel-heading">{Lang::T('Vouchers Stock')}</div>
        <div class="table-responsive">
            <table class="table table-condensed nux-stock-table">
                <thead>
                    <tr>
                        <th>{Lang::T('Package Name')}</th>
                        <th class="nux-num">{Lang::T('Unused')}</th>
                        <th class="nux-num">{Lang::T('Used')}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $plans as $stok}
                        <tr>
                            <td>{$stok['name_plan']}</td>
                            <td class="nux-num">{$stok['unused']}</td>
                            <td class="nux-num">{$stok['used']}</td>
                        </tr>
                    {/foreach}
                </tbody>
                <tfoot>
                    <tr>
                        <td>{Lang::T('Total')}</td>
                        <td class="nux-num">{$stocks['unused']}</td>
                        <td class="nux-num">{$stocks['used']}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
{/if}
