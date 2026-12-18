{include file="customer/header.tpl"}
<!-- user-profile -->

<div class="row">
    <div class="col-md-6 col-md-offset-3">
        <div class="panel panel-primary panel-hovered panel-stacked mb30">
            <div class="panel-heading">{Lang::T('Data Change')}</div>
            <div class="panel-body">
                <form class="form-horizontal nux-stack-form" enctype="multipart/form-data" method="post" role="form"
                    action="{Text::url('accounts/edit-profile-post')}">
                    <input type="hidden" name="csrf_token" value="{$csrf_token}">
                    <input type="hidden" name="id" value="{$_user['id']}">
                    <div class="nux-profile-head">
                        <label class="nux-avatar-upload" for="customerPhotoInput" title="{Lang::T('Change photo')}">
                            <img src="{$app_url}/{$UPLOAD_PATH}{$_user['photo']}.thumb.jpg"
                                onerror="this.src='{$app_url}/{$UPLOAD_PATH}/user.default.jpg'"
                                class="img-circle nux-profile-avatar" alt="Foto">
                            <span class="nux-avatar-overlay"><i class="fa fa-camera" aria-hidden="true"></i><span>{Lang::T('Change photo')}</span></span>
                            <span class="nux-avatar-badge"><i class="fa fa-camera" aria-hidden="true"></i></span>
                        </label>
                        <input type="file" id="customerPhotoInput" class="nux-avatar-input" name="photo" accept="image/*">
                        <div class="nux-profile-name">{if $_user['fullname'] neq ''}{$_user['fullname']}{else}{$_user['username']}{/if}
                            {if $_user['account_type'] neq ''}<span class="nux-profile-badge">{$_user['account_type']}</span>{/if}
                        </div>
                        <div class="nux-profile-sub">{$_user['status']}
                            {if $_user['created_at']} &middot; {Lang::T('Member since')} {Lang::dateFormat($_user['created_at'])}{/if}
                        </div>
                        <div class="nux-avatar-options">
                            <input type="hidden" name="faceDetect" value="yes">
                        </div>
                    </div>
                    <div class="nux-profile-stats">
                        <div><strong>{Lang::moneyFormat($_user['balance'])}</strong><span>{Lang::T('Balance')}</span></div>
                        <div><strong>{$_user['status']}</strong><span>{Lang::T('Status')}</span></div>
                        <div><strong>{if $_user['created_at']}{Lang::dateFormat($_user['created_at'])}{else}&mdash;{/if}</strong><span>{Lang::T('Member Since')}</span></div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Usernames')}</label>
                        <div class="col-md-12">
                            <div class="input-group">
                                {if $_c['registration_username'] == 'phone'}
                                    <span class="input-group-addon" id="basic-addon1"><i class="glyphicon glyphicon-phone-alt" aria-hidden="true"></i></span>
                                {elseif $_c['registration_username'] == 'email'}
                                    <span class="input-group-addon" id="basic-addon1"><i class="glyphicon glyphicon-envelope" aria-hidden="true"></i></span>
                                {else}
                                    <span class="input-group-addon" id="basic-addon1"><i class="glyphicon glyphicon-user" aria-hidden="true"></i></span>
                                {/if}
                                <input type="text" class="form-control" name="username" id="username" readonly
                                    value="{$_user['username']}"
                                    placeholder="{if $_c['country_code_phone']!= '' || $_c['registration_username'] == 'phone'}{$_c['country_code_phone']} {Lang::T('Phone Number')}{elseif $_c['registration_username'] == 'email'}{Lang::T('Email')}{else}{Lang::T('Username')}{/if}">
                            </div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Full Name')}</label>
                        <div class="col-md-12">
                            <input type="text" class="form-control" id="fullname" name="fullname"
                                value="{$_user['fullname']}">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Home Address')}</label>
                        <div class="col-md-12">
                            <textarea name="address" id="address" class="form-control">{$_user['address']}</textarea>
                        </div>
                    </div>
                    {if $_c['allow_phone_otp'] != 'yes'}
                        <div class="form-group">
                            <label class="col-md-12 control-label">{Lang::T('Phone Number')}</label>
                            <div class="col-md-12">
                                <div class="input-group">
                                    <span class="input-group-addon" id="basic-addon1"><i class="glyphicon glyphicon-phone-alt" aria-hidden="true"></i></span>
                                    <input type="text" class="form-control" name="phonenumber" id="phonenumber"
                                        value="{$_user['phonenumber']}"
                                        placeholder="{if $_c['country_code_phone']!= ''}{$_c['country_code_phone']}{/if} {Lang::T('Phone Number')}">
                                </div>
                            </div>
                        </div>
                    {else}
                        <div class="form-group">
                            <label class="col-md-12 control-label">{Lang::T('Phone Number')}</label>
                            <div class="col-md-12">
                                <div class="input-group">
                                    <span class="input-group-addon" id="basic-addon1"><i class="glyphicon glyphicon-phone-alt" aria-hidden="true"></i></span>
                                    <input type="text" class="form-control" name="phonenumber" id="phonenumber"
                                        value="{$_user['phonenumber']}" readonly
                                        placeholder="{if $_c['country_code_phone']!= ''}{$_c['country_code_phone']}{/if} {Lang::T('Phone Number')}">
                                    <span class="input-group-btn">
                                        <a href="{Text::url('accounts/phone-update')}" type="button"
                                            class="btn btn-default">{Lang::T('Change')}</a>
                                    </span>
                                </div>
                            </div>
                        </div>
                    {/if}
                    {if $_c['allow_email_otp'] != 'yes'}
                        <div class="form-group">
                            <label class="col-md-12 control-label">{Lang::T('Email Address')}</label>
                            <div class="col-md-12">
                                <input type="text" class="form-control" id="email" name="email" value="{$_user['email']}">
                            </div>
                        </div>
                    {else}
                        <div class="form-group">
                            <label class="col-md-12 control-label">{Lang::T('Email Address')}</label>
                            <div class="col-md-12">
                                <div class="input-group">
                                    <span class="input-group-addon"><i class="glyphicon glyphicon-envelope" aria-hidden="true"></i></span>
                                    <input type="text" class="form-control" name="email" id="email"
                                        value="{$_user['email']}" readonly>
                                    <span class="input-group-btn">
                                        <a href="{Text::url('accounts/email-update')}" type="button"
                                            class="btn btn-default">{Lang::T('Change')}</a>
                                    </span>
                                </div>
                            </div>
                        </div>
                    {/if}
                    {$customFields}
                    <div class="form-group">
                        <div class="col-md-12">
                            <div class="nux-form-actions">
                                <button class="btn btn-primary" type="submit">
                                    {Lang::T('Save Changes')}</button>
                                <a href="{Text::url('home')}" class="btn btn-default">{Lang::T('Cancel')}</a>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="panel panel-primary panel-hovered panel-stacked mb30">
            <div class="panel-heading">{Lang::T('Change Password')}</div>
            <div class="panel-body">
                <form class="form-horizontal nux-stack-form" method="post" role="form"
                    action="{Text::url('accounts/change-password-post')}">
                    <input type="hidden" name="csrf_token" value="{$csrf_token}">
                    <div class="form-group">
                        <label class="col-md-12 control-label" for="password">{Lang::T('Current Password')}</label>
                        <div class="col-md-12">
                            <input type="password" class="form-control" id="password" name="password" autocomplete="current-password">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label" for="npass">{Lang::T('New Password')}</label>
                        <div class="col-md-12">
                            <input type="password" class="form-control" id="npass" name="npass" autocomplete="new-password">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label" for="cnpass">{Lang::T('Confirm New Password')}</label>
                        <div class="col-md-12">
                            <input type="password" class="form-control" id="cnpass" name="cnpass" autocomplete="new-password">
                        </div>
                    </div>
                    <div class="form-group">
                        <div class="col-md-12">
                            <button class="btn btn-primary btn-block" type="submit">{Lang::T('Save Changes')}</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

{include file="customer/footer.tpl"}