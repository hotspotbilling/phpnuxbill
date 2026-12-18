{include file="sections/header.tpl"}
<!-- user-edit -->

<form class="form-horizontal">
    <div class="row">
        {if $d['user_type'] == "Sales"}<div class="col-sm-6 col-md-6">{else}<div class="col-md-6 col-md-offset-3">{/if}
                <div
                    class="panel panel-{if $d['status'] != 'Active'}danger{else}primary{/if} panel-hovered panel-stacked mb30 nux-account-panel">
                    <div class="panel-body">
                        <div class="nux-profile-head">
                            <a href="{$app_url}/{$UPLOAD_PATH}{$d['photo']}" target="foto">
                                <img src="{$app_url}/{$UPLOAD_PATH}{$d['photo']}.thumb.jpg"
                                    onerror="this.src='{$app_url}/{$UPLOAD_PATH}/admin.default.png'" class="img-circle nux-profile-avatar" alt="Foto">
                            </a>
                            <div class="nux-profile-name">{$d['fullname']}</div>
                            <div class="nux-profile-sub">{$d['user_type']}</div>
                        </div>
                        <ul class="list-group list-group-unbordered nux-profile-contacts">
                            <li class="list-group-item">
                                <b><i class="ph-bold ph-at" aria-hidden="true"></i>{Lang::T('Username')}</b> <span class="pull-right">{$d['username']}</span>
                            </li>
                            <li class="list-group-item">
                                <b><i class="ph-bold ph-phone" aria-hidden="true"></i>{Lang::T('Phone')}</b> <span class="pull-right">{if $d['phone'] neq ''}{$d['phone']}{else}&mdash;{/if}</span>
                            </li>
                            <li class="list-group-item">
                                <b><i class="ph-bold ph-envelope-simple" aria-hidden="true"></i>{Lang::T('Email')}</b> <span class="pull-right">{if $d['email'] neq ''}{$d['email']}{else}&mdash;{/if}</span>
                            </li>
                            {assign var='addr' value=$d['city']}
                            {if $d['subdistrict'] neq ''}{if $addr neq ''}{assign var='addr' value="`$addr`, "}{/if}{assign var='addr' value="`$addr``$d['subdistrict']`"}{/if}
                            {if $d['ward'] neq ''}{if $addr neq ''}{assign var='addr' value="`$addr`, "}{/if}{assign var='addr' value="`$addr``$d['ward']`"}{/if}
                            <li class="list-group-item">
                                <b><i class="ph-bold ph-map-pin" aria-hidden="true"></i>{Lang::T('Address')}</b> <span class="pull-right">{if $addr neq ''}{$addr}{else}&mdash;{/if}</span>
                            </li>
                            <li class="list-group-item">
                                <b><i class="ph-bold ph-clock" aria-hidden="true"></i>{Lang::T('Last Login')}</b> <span class="pull-right">{if $d['last_login']}{Lang::dateTimeFormat($d['last_login'])}{else}&mdash;{/if}</span>
                            </li>
                        </ul>
                    </div>
                    <div class="panel-footer nux-card-footer">
                        <div class="nux-form-actions">
                            <a href="{Text::url('settings/users-edit/', $d['id'])}"
                                class="btn btn-primary">{Lang::T('Edit')}</a>
                            <a href="{Text::url('settings/users')}" class="btn btn-danger">{Lang::T('Cancel')}</a>
                        </div>
                    </div>
                </div>
            </div>
            {if $d['user_type'] == "Sales" && $d['root'] neq ''}
                <div class="col-sm-6 col-md-6">
                    <div class="panel panel-success nux-account-panel">
                        <div class="panel-heading">Agent - {$agent['fullname']}</div>
                        <div class="panel-body">
                            <ul class="list-group list-group-unbordered nux-profile-contacts">
                                <li class="list-group-item">
                                    <b>{Lang::T('Phone Number')}</b> <span class="pull-right"><a
                                            href="tel:{$agent['phone']}">{$agent['phone']}</a></span>
                                </li>
                                <li class="list-group-item">
                                    <b>{Lang::T('Email')}</b> <span class="pull-right"><a
                                            href="mailto:{$agent['email']}">{$agent['email']}</a></span>
                                </li>
                                {assign var='agent_addr' value=$agent['city']}
                                {if $agent['subdistrict'] neq ''}{if $agent_addr neq ''}{assign var='agent_addr' value="`$agent_addr`, "}{/if}{assign var='agent_addr' value="`$agent_addr``$agent['subdistrict']`"}{/if}
                                {if $agent['ward'] neq ''}{if $agent_addr neq ''}{assign var='agent_addr' value="`$agent_addr`, "}{/if}{assign var='agent_addr' value="`$agent_addr``$agent['ward']`"}{/if}
                                <li class="list-group-item">
                                    <b>{Lang::T('Address')}</b> <span class="pull-right">{if $agent_addr neq ''}{$agent_addr}{else}&mdash;{/if}</span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            {/if}
        </div>
</form>
{include file="sections/footer.tpl"}