{include file="sections/header.tpl"}
<form method="post">
    <div class="row">
        <div class="col-md-8 col-md-offset-2">
            <div class="panel panel-hovered mb20 panel-primary">
                <div class="panel-heading">{Lang::T('Payment Gateway')}</div>
                {if $pgs}
                    <div class="table-responsive">
                        <table class="table table-hover table-condensed">
                            <tbody>
                                {foreach $pgs as $pg}
                                    <tr>
                                        <td width="34" align="center" valign="middle">
                                            <input type="checkbox" name="pgs[]" {if in_array($pg, $actives)}checked{/if}
                                                value="{$pg}" aria-label="{$pg}">
                                        </td>
                                        <td>
                                            <a href="{Text::url('paymentgateway/')}{$pg}" class="nux-pg-link">
                                                {ucwords($pg)}
                                            </a>
                                            {if in_array($pg, $actives)}
                                                <span class="pill pill-success">{Lang::T('Active')}</span>
                                            {/if}
                                        </td>
                                        <td class="text-right" width="180">
                                            <div class="btn-group">
                                                <a href="{Text::url('paymentgateway/audit/')}{$pg}"
                                                    class="btn btn-default btn-xs">{Lang::T('Audit')}</a>
                                                <a href="{Text::url('paymentgateway/delete/')}{$pg}"
                                                    onclick="return ask(this, '{Lang::T('Delete')} {$pg}?')"
                                                    class="btn btn-danger btn-xs" title="{Lang::T('Delete')}"><i
                                                        class="ph-bold ph-trash"></i></a>
                                            </div>
                                        </td>
                                    </tr>
                                {/foreach}
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-footer text-right">
                        <button type="submit" class="btn btn-primary" name="save"
                            value="actives">{Lang::T('Save Changes')}</button>
                    </div>
                {else}
                    <div class="panel-body">
                        <div class="nux-empty">
                            <i class="ph-bold ph-credit-card"></i>
                            <span>No payment gateways installed</span>
                            <small>Place a gateway file in <code>system/paymentgateway/</code> to get started.</small>
                        </div>
                    </div>
                {/if}
            </div>
        </div>
    </div>
</form>
{include file="sections/footer.tpl"}
