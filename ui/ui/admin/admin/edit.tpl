{include file="sections/header.tpl"}
<!-- user-edit -->

<form class="form-horizontal nux-stack-form" method="post" enctype="multipart/form-data" role="form"
    action="{Text::url('settings/users-edit-post')}">
    <input type="hidden" name="csrf_token" value="{$csrf_token}">
    <div class="row">
        <div class="col-md-6 col-md-offset-3">
            <div
                class="panel panel-{if $d['status'] != 'Active'}danger{else}primary{/if} panel-hovered panel-stacked mb30 nux-account-panel">
                <div class="panel-body">
                    <input type="hidden" name="id" value="{$d['id']}">
                    <div class="nux-profile-head">
                        <label class="nux-avatar-upload" for="adminPhotoInput" title="{Lang::T('Change photo')}">
                            <img src="{$app_url}/{$UPLOAD_PATH}{$d['photo']}.thumb.jpg"
                                onerror="this.src='{$app_url}/{$UPLOAD_PATH}/admin.default.png'" class="img-circle nux-profile-avatar" alt="Foto">
                            <span class="nux-avatar-overlay"><i class="ph-bold ph-camera" aria-hidden="true"></i><span>{Lang::T('Change photo')}</span></span>
                            <span class="nux-avatar-badge"><i class="ph-bold ph-camera" aria-hidden="true"></i></span>
                        </label>
                        <input type="file" id="adminPhotoInput" class="nux-avatar-input" name="photo" accept="image/*">
                        <div class="nux-profile-name">{$d['fullname']}</div>
                        <div class="nux-profile-sub">{$d['user_type']}</div>
                        <div class="nux-avatar-options">
                            <input type="hidden" name="faceDetect" value="yes">
                            {if $d['photo'] neq '/admin.default.png'}<a href="#" onclick="return deletePhoto({$d['id']})">{Lang::T('Remove photo')}</a>{/if}
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Full Name')}</label>
                        <div class="col-md-12">
                            <input type="text" class="form-control" id="fullname" name="fullname"
                                value="{$d['fullname']}">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Phone')}</label>
                        <div class="col-md-12">
                            <input type="tel" class="form-control" id="phone" name="phone" value="{$d['phone']}">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Email')}</label>
                        <div class="col-md-12">
                            <input type="text" class="form-control" id="email" name="email" value="{$d['email']}">
                        </div>
                    </div>
                    <div class="form-group nux-address-row">
                        <div class="col-md-4">
                            <label class="control-label" for="city">{Lang::T('City')}</label>
                            <input type="text" class="form-control" id="city" name="city" value="{$d['city']}">
                        </div>
                        <div class="col-md-4">
                            <label class="control-label" for="subdistrict">{Lang::T('Barangay')}</label>
                            <input type="text" class="form-control" id="subdistrict" name="subdistrict" value="{$d['subdistrict']}">
                        </div>
                        <div class="col-md-4">
                            <label class="control-label" for="ward">{Lang::T('Sitio')}</label>
                            <input type="text" class="form-control" id="ward" name="ward" value="{$d['ward']}">
                        </div>
                    </div>
                    <div class="nux-form-section">{Lang::T('Credentials')}</div>
                    {if ($_admin['id']) neq ($d['id'])}
                        <div class="form-group">
                            <label class="col-md-12 control-label">{Lang::T('Status')}</label>
                            <div class="col-md-12">
                                <select name="status" id="status" class="form-control">
                                    <option value="Active" {if $d['status'] eq 'Active'}selected="selected" {/if}>
                                        {Lang::T('Active')}</option>
                                    <option value="Inactive" {if $d['status'] eq 'Inactive'}selected="selected" {/if}>
                                        {Lang::T('Inactive')}</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="col-md-12 control-label">{Lang::T('User Type')}</label>
                            <div class="col-md-12">
                                <select name="user_type" id="user_type" class="form-control" onchange="checkUserType(this)">
                                    {if $_admin['user_type'] eq 'Agent'}
                                        <option value="Sales" {if $d['user_type'] eq 'Sales'}selected="selected" {/if}>Sales
                                        </option>
                                    {/if}
                                    {if $_admin['user_type'] eq 'Admin' || $_admin['user_type'] eq 'SuperAdmin'}
                                        <option value="Report" {if $d['user_type'] eq 'Report'}selected="selected" {/if}>Report
                                            Viewer</option>
                                        <option value="Agent" {if $d['user_type'] eq 'Agent'}selected="selected" {/if}>Agent
                                        </option>
                                        <option value="Sales" {if $d['user_type'] eq 'Sales'}selected="selected" {/if}>Sales
                                        </option>
                                    {/if}
                                    {if $_admin['user_type'] eq 'SuperAdmin'}
                                        <option value="Admin" {if $d['user_type'] eq 'Admin'}selected="selected" {/if}>
                                            Administrator</option>
                                        <option value="SuperAdmin" {if $d['user_type'] eq 'SuperAdmin'}selected="selected"
                                            {/if}>Super Administrator</option>
                                    {/if}
                                </select>
                            </div>
                        </div>
                        <div class="form-group {if $d['user_type'] neq 'Sales'}hidden{/if}" id="agentChooser">
                            <label class="col-md-12 control-label">{Lang::T('Agent')}</label>
                            <div class="col-md-12">
                                <select name="root" id="root" class="form-control">
                                    {foreach $agents as $agent}
                                        <option value="{$agent['id']}">{$agent['username']} | {$agent['fullname']} |
                                            {$agent['phone']}</option>
                                    {/foreach}
                                </select>
                            </div>
                        </div>
                    {/if}
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Username')}</label>
                        <div class="col-md-12">
                            <input type="text" class="form-control" id="username" name="username"
                                value="{$d['username']}">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Password')}</label>
                        <div class="col-md-12">
                            <input type="password" class="form-control" id="password" maxlength="72" name="password">
                            <span class="help-block">{Lang::T('Keep Blank to do not change Password')}</span>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-12 control-label">{Lang::T('Password')}</label>
                        <div class="col-md-12">
                            <input type="password" class="form-control" id="cpassword" name="cpassword" maxlength="72"
                                placeholder="{Lang::T('Confirm Password')}">
                            <span class="help-block">{Lang::T('Keep Blank to do not change Password')}</span>
                        </div>
                    </div>
                </div>
                <div class="panel-footer nux-card-footer">
                    <div class="nux-form-actions">
                        <button class="btn btn-primary" onclick="return ask(this, 'Continue the Admin change process?')"
                            type="submit">{Lang::T('Save Changes')}</button>
                        <a href="{Text::url('settings/users')}" class="btn btn-danger">{Lang::T('Cancel')}</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
    function checkUserType($field) {
        if ($field.value == 'Sales') {
            $('#agentChooser').removeClass('hidden');
        } else {
            $('#agentChooser').addClass('hidden');
        }
    }

    function deletePhoto(id) {
        if (confirm('Delete photo?')) {
            if (confirm('Are you sure to delete photo?')) {
                window.location.href = '{Text::url('settings/users-edit/')}'+id+'/deletePhoto'
            }
        }
    }
</script>
{include file="sections/footer.tpl"}