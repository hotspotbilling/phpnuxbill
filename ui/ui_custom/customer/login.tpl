{include file="customer/header-public.tpl"}

<div class="nux-portal-auth">
    <div class="nux-portal-intro">
        <div class="panel panel-info">
            <div class="panel-heading">{Lang::T('Announcement')}</div>
            <div class="panel-body">
                {$Announcement = "{$PAGES_PATH}/Announcement.html"}
                {if file_exists($Announcement)}
                    {include file=$Announcement}
                {/if}
            </div>
        </div>
    </div>

    <div class="nux-portal-card">
        <h2>{Lang::T('Log in to Member Panel')}</h2>
        <p class="nux-portal-sub">{$_c['CompanyName']}</p>
        <form action="{Text::url('login/post')}" method="post">
            <input type="hidden" name="csrf_token" value="{$csrf_token}">
            <div class="form-group">
                <label>
                    {if $_c['registration_username'] == 'phone'}
                        {Lang::T('Phone Number')}
                    {elseif $_c['registration_username'] == 'email'}
                        {Lang::T('Email')}
                    {else}
                        {Lang::T('Usernames')}
                    {/if}
                </label>
                <div class="input-group">
                    {if $_c['registration_username'] == 'phone'}
                        <span class="input-group-addon"><i class="glyphicon glyphicon-phone-alt"></i></span>
                    {elseif $_c['registration_username'] == 'email'}
                        <span class="input-group-addon"><i class="glyphicon glyphicon-envelope"></i></span>
                    {else}
                        <span class="input-group-addon"><i class="glyphicon glyphicon-user"></i></span>
                    {/if}
                    <input type="text" class="form-control" name="username" autocomplete="username"
                        placeholder="{if $_c['country_code_phone']!= '' || $_c['registration_username'] == 'phone'}{$_c['country_code_phone']} {Lang::T('Phone Number')}{elseif $_c['registration_username'] == 'email'}{Lang::T('Email')}{else}{Lang::T('Usernames')}{/if}">
                </div>
            </div>
            <div class="form-group">
                <label>{Lang::T('Password')}</label>
                <div class="input-group">
                    <span class="input-group-addon"><i class="glyphicon glyphicon-lock"></i></span>
                    <input type="password" class="form-control" name="password" autocomplete="current-password" placeholder="{Lang::T('Password')}">
                </div>
            </div>
            {if $_c['turnstile_client_enabled']=='1' && $_c['turnstile_site_key'] ne ''}
                <div class="form-group">
                    <div class="cf-turnstile" data-sitekey="{$_c['turnstile_site_key']}" data-theme="auto"
                        data-action="client_login"></div>
                </div>
                <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
            {/if}
            <button type="submit" class="btn btn-primary btn-block">{Lang::T('Login')}</button>
            {if $_c['disable_registration'] != 'noreg'}
                <a href="{Text::url('register')}" class="btn btn-default btn-block">{Lang::T('Register')}</a>
            {/if}
            <div class="nux-portal-links">
                <a href="{Text::url('forgot')}">{Lang::T('Forgot Password')}</a>
            </div>
            <div class="nux-portal-legal">
                <a href="javascript:showPrivacy()">Privacy</a>
                <span>&middot;</span>
                <a href="javascript:showTaC()">T &amp; C</a>
            </div>
        </form>
    </div>
</div>

<!-- Modal -->
<div class="modal fade" id="HTMLModal" tabindex="-1" role="dialog">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span
                        aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="HTMLModal_konten"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">&times;</button>
            </div>
        </div>
    </div>
</div>

{include file="customer/footer-public.tpl"}
