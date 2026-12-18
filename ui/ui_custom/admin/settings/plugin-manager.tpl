{include file="sections/header.tpl"}

{if empty($_c['github_token'])}
    <p class="help-block nux-pm-hint">{Lang::T('To download from private/paid repository')}, <a
            href="{Text::url('')}settings/app#GithubAuthentication">
            {Lang::T('Set your Github Authentication first')}</a></p>
{/if}

<form method="post" enctype="multipart/form-data"
    onsubmit="return ask(this, 'Warning, installing unknown source can damage your server, continue?')"
    action="{Text::url('')}pluginmanager/dlinstall">
    <div class="panel panel-primary panel-hovered nux-pm-installer">
        <div class="panel-heading">
            <span>{Lang::T('Plugin Installer')}</span>
            <div class="nux-pm-installer-actions">
                <a class="btn btn-default btn-xs" title="info"
                    href="https://github.com/hotspotbilling/phpnuxbill/wiki/Installing-Plugin-or-Payment-Gateway"
                    target="_blank"><i class="ph-bold ph-info"></i> info</a>
                <a class="btn btn-default btn-xs" title="refresh cache"
                    href="{Text::url('')}pluginmanager/refresh"><i class="ph-bold ph-arrows-clockwise"></i> refresh</a>
            </div>
        </div>
        <div class="panel-body">
            <div class="nux-pm-installer-row">
                <div class="nux-field nux-pm-upload">
                    <label>{Lang::T('Upload Zip Plugin/Theme/Device')}</label>
                    <input type="file" name="zip_plugin" accept="application/zip" onchange="this.submit()">
                </div>
                <div class="nux-field" style="flex: 1 1 260px;">
                    <label>Github url</label>
                    <input type="url" class="form-control" name="gh_url"
                        placeholder="https://github.com/username/repository">
                </div>
                <div class="nux-pm-installer-submit">
                    <button type="submit" class="btn btn-primary">{Lang::T('Install')}</button>
                </div>
            </div>
        </div>
    </div>
</form>

<div class="nux-pm">
    <ul class="nav nav-tabs" role="tablist">
        <li role="presentation" class="active"><a href="#plugin" aria-controls="plugin" role="tab"
                data-toggle="tab">{Lang::T('Plugin')}</a></li>
        <li role="presentation"><a href="#pg" aria-controls="pg" role="tab"
                data-toggle="tab">{Lang::T('Payment Gateway')}</a>
        </li>
        <li role="presentation"><a href="#device" aria-controls="device" role="tab"
                data-toggle="tab">{Lang::T('Devices')}</a>
        </li>
    </ul>
    <div class="tab-content">
        <div role="tabpanel" class="tab-pane active" id="plugin">
            <div class="nux-pm-grid">
                {foreach $plugins as $plugin}
                    <div class="nux-pm-card">
                        <div class="nux-pm-head">
                            <h3 class="nux-pm-name">{$plugin['name']}</h3>
                            {if $plugin['ispaid']}
                                <span class="pill pill-warning">Paid</span>
                            {/if}
                            <a href="{Text::url('')}pluginmanager/delete/plugin/{$plugin['id']}"
                                onclick="return ask(this, '{Lang::T('Delete')}?')" class="nux-pm-del"
                                title="{Lang::T('Delete')}"><i class="ph-bold ph-trash"></i></a>
                        </div>
                        <p class="nux-pm-desc">{$plugin['description']}</p>
                        <div class="nux-pm-meta">@{$plugin['author']} &middot; Last update: {$plugin['last_update']}</div>
                        <div class="nux-pm-actions">
                            <a href="{$plugin['url']}" target="_blank" class="btn btn-default btn-sm">
                                <i class="ph-bold ph-globe"></i> {if $plugin['ispaid']}Buy{else}Web{/if}
                            </a>
                            <a href="{$plugin['github']}" target="_blank" class="btn btn-default btn-sm">
                                <i class="ph-bold ph-code"></i> Source
                            </a>
                            <a {if $zipExt } href="{Text::url('')}pluginmanager/install/plugin/{$plugin['id']}"
                                    onclick="return ask(this, 'Installing plugin will take some time to complete, do not close the page while it loading to install the plugin')"
                                {else} href="#" onclick="alert('PHP ZIP extension is not installed')"
                                {/if}
                                class="btn btn-primary btn-sm">
                                <i class="ph-bold ph-download-simple"></i> Install
                            </a>
                        </div>
                    </div>
                {foreachelse}
                    <div class="nux-empty">
                        <i class="ph-bold ph-plug"></i>
                        <span>No plugins found</span>
                    </div>
                {/foreach}
            </div>
        </div>
        <div role="tabpanel" class="tab-pane" id="pg">
            <div class="nux-pm-grid">
                {foreach $pgs as $pg}
                    <div class="nux-pm-card">
                        <div class="nux-pm-head">
                            <h3 class="nux-pm-name">{$pg['name']}</h3>
                            {if $pg['ispaid']}
                                <span class="pill pill-warning">Paid</span>
                            {/if}
                        </div>
                        <p class="nux-pm-desc">{$pg['description']}</p>
                        <div class="nux-pm-meta">@{$pg['author']} &middot; Last update: {$pg['last_update']}</div>
                        <div class="nux-pm-actions">
                            <a href="{$pg['url']}" target="_blank" class="btn btn-default btn-sm">
                                <i class="ph-bold ph-globe"></i> {if $pg['ispaid']}Buy{else}Web{/if}
                            </a>
                            <a href="{$pg['github']}" target="_blank" class="btn btn-default btn-sm">
                                <i class="ph-bold ph-code"></i> Source
                            </a>
                            <a {if $zipExt } href="{Text::url('')}pluginmanager/install/payment/{$pg['id']}"
                                    onclick="return ask(this, 'Installing plugin will take some time to complete, do not close the page while it loading to install the plugin')"
                                {else} href="#" onclick="alert('PHP ZIP extension is not available')"
                                {/if}
                                class="btn btn-primary btn-sm">
                                <i class="ph-bold ph-download-simple"></i> Install
                            </a>
                        </div>
                    </div>
                {foreachelse}
                    <div class="nux-empty">
                        <i class="ph-bold ph-credit-card"></i>
                        <span>No payment gateways found</span>
                    </div>
                {/foreach}
            </div>
        </div>
        <div role="tabpanel" class="tab-pane" id="device">
            <div class="nux-pm-grid">
                {foreach $dvcs as $dvc}
                    <div class="nux-pm-card">
                        <div class="nux-pm-head">
                            <h3 class="nux-pm-name">{$dvc['name']}</h3>
                            {if $dvc['ispaid']}
                                <span class="pill pill-warning">Paid</span>
                            {/if}
                        </div>
                        <p class="nux-pm-desc">{$dvc['description']}</p>
                        <div class="nux-pm-meta">@{$dvc['author']} &middot; Last update: {$dvc['last_update']}</div>
                        <div class="nux-pm-actions">
                            <a href="{$dvc['url']}" target="_blank" class="btn btn-default btn-sm">
                                <i class="ph-bold ph-globe"></i> {if $dvc['ispaid']}Buy{else}Web{/if}
                            </a>
                            <a href="{$dvc['github']}" target="_blank" class="btn btn-default btn-sm">
                                <i class="ph-bold ph-code"></i> Source
                            </a>
                            <a {if $zipExt } href="{Text::url('')}pluginmanager/install/device/{$dvc['id']}"
                                    onclick="return ask(this, 'Installing plugin will take some time to complete, do not close the page while it loading to install the plugin')"
                                {else} href="#" onclick="alert('PHP ZIP extension is not available')"
                                {/if}
                                class="btn btn-primary btn-sm">
                                <i class="ph-bold ph-download-simple"></i> Install
                            </a>
                        </div>
                    </div>
                {foreachelse}
                    <div class="nux-empty">
                        <i class="ph-bold ph-hard-drives"></i>
                        <span>No devices found</span>
                    </div>
                {/foreach}
            </div>
        </div>
    </div>
</div>

{include file="sections/footer.tpl"}
