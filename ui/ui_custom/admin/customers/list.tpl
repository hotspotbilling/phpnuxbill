{include file="sections/header.tpl"}

<div class="row">
    <div class="col-sm-12">
        <div class="panel panel-hovered mb20 panel-primary">
            <div class="panel-heading">
                <span>{Lang::T('Manage Contact')}</span>
                {if in_array($_admin['user_type'],['SuperAdmin','Admin'])}
                <div class="pull-right">
                    <a class="btn btn-default btn-xs" title="CSV"
                        href="{Text::url('customers/csv&token=', $csrf_token)}"
                        onclick="return ask(this, 'Export all customers to CSV?')"><i
                            class="fa fa-download"></i></a>
                </div>
                {/if}
            </div>
            <div class="panel-body" style="padding: 0;">
                <form id="site-search" method="post" action="{Text::url('customers')}">
                    <input type="hidden" name="csrf_token" value="{$csrf_token}">
                    <div class="nux-toolbar">
                        <div class="nux-field" style="flex: 1 1 200px; min-width: 170px;">
                            <label for="search">{Lang::T('Search')}</label>
                            <div class="nux-search">
                                <i class="ion ion-ios-search search-icon"></i>
                                <input type="text" id="search" name="search" class="form-control"
                                    placeholder="{Lang::T('Search')}..." value="{$search}">
                            </div>
                        </div>
                        <div class="nux-field">
                            <label for="filter">{Lang::T('Status')}</label>
                            <select class="form-control" id="filter" name="filter" style="min-width: 128px;">
                                {foreach $statuses as $status}
                                <option value="{$status}" {if $filter eq $status }selected{/if}>{Lang::T($status)}
                                </option>
                                {/foreach}
                            </select>
                        </div>
                        <div class="nux-field nux-field-pair">
                            <label for="order">{Lang::T('Order')}</label>
                            <div class="nux-pair">
                            <select class="form-control" id="order" name="order" style="min-width: 140px;">
                                <option value="username" {if $order eq 'username' }selected{/if}>
                                    {Lang::T('Username')}</option>
                                <option value="fullname" {if $order eq 'fullname' }selected{/if}>
                                    {Lang::T('First Name')}</option>
                                <option value="lastname" {if $order eq 'lastname' }selected{/if}>
                                    {Lang::T('Last Name')}</option>
                                <option value="created_at" {if $order eq 'created_at' }selected{/if}>
                                    {Lang::T('Created Date')}</option>
                                <option value="balance" {if $order eq 'balance' }selected{/if}>
                                    {Lang::T('Balance')}</option>
                                <option value="status" {if $order eq 'status' }selected{/if}>
                                    {Lang::T('Status')}</option>
                            </select>
                            <select class="form-control" id="orderby" name="orderby" style="min-width: 108px;"
                                aria-label="{Lang::T('Order')}">
                                <option value="asc" {if $orderby eq 'asc' }selected{/if}>
                                    {Lang::T('Ascending')}</option>
                                <option value="desc" {if $orderby eq 'desc' }selected{/if}>
                                    {Lang::T('Descending')}</option>
                            </select>
                            </div>
                        </div>
                        <div class="nux-toolbar-actions">
                            <button class="btn btn-primary" type="submit"><i class="fa fa-search"></i>
                                {Lang::T('Search')}</button>
                            <button class="btn btn-default" type="submit" name="export" value="csv">
                                <i class="fa fa-download"></i> CSV
                            </button>
                            <a href="{Text::url('customers/add')}" class="btn btn-success"
                                title="{Lang::T('Add')}">
                                <i class="fa fa-plus"></i> {Lang::T('Add')}
                            </a>
                        </div>
                    </div>
                </form>
                <div class="nux-table-meta">
                    <span>Show</span>
                    <select id="per_page" name="per_page" onchange="changePerPage(this)">
                        <option value="10" {if $cookie eq 10}selected{/if}>10</option>
                        <option value="25" {if $cookie eq 25}selected{/if}>25</option>
                        <option value="50" {if $cookie eq 50}selected{/if}>50</option>
                        <option value="100" {if $cookie eq 100}selected{/if}>100</option>
                        <option value="200" {if $cookie eq 200}selected{/if}>200</option>
                        <option value="500" {if $cookie eq 500}selected{/if}>500</option>
                        <option value="1000" {if $cookie eq 1000}selected{/if}>1000</option>
                    </select>
                    <span>entries</span>
                </div>
                <div class="table-responsive table_mobile">
                    <table id="customerTable" class="table table-hover table-condensed">
                        <thead>
                            <tr>
                                <th style="width: 34px;"><input type="checkbox" id="select-all"
                                        aria-label="Select all"></th>
                                <th>{Lang::T('Customer')}</th>
                                <th>{Lang::T('Account Type')}</th>
                                <th>{Lang::T('Balance')}</th>
                                <th style="width: 110px;">{Lang::T('Contact')}</th>
                                <th>{Lang::T('Package')}</th>
                                <th>{Lang::T('Service Type')}</th>
                                <th>{Lang::T('Status')}</th>
                                <th>{Lang::T('Created On')}</th>
                                <th class="text-right">{Lang::T('Manage')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $d as $ds}
                            <tr>
                                <td><input type="checkbox" name="customer_ids[]" value="{$ds['id']}"
                                        aria-label="{$ds['username']}"></td>                                <td>
                                    <a href="{Text::url('customers/view/', $ds['id'])}"
                                        style="display:flex;align-items:center;gap:10px;text-decoration:none;">
                                        <img src="{$app_url}/{$UPLOAD_PATH}{$ds['photo']}.thumb.jpg" width="28"
                                            height="28" alt="" style="border-radius:50%;object-fit:cover;flex:0 0 auto;"
                                            onerror="this.style.visibility='hidden'">
                                        <span style="min-width:0;">
                                            <span
                                                style="display:block;font-weight:600;color:var(--text);line-height:1.3;">{$ds['username']}</span>
                                            {if $ds['fullname']}
                                            <span
                                                style="display:block;font-size:11.5px;color:var(--text-3);line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:220px;">{$ds['fullname']}</span>
                                            {/if}
                                        </span>
                                    </a>
                                </td>
                                <td>{$ds['account_type']}</td>
                                <td>{Lang::moneyFormat($ds['balance'])}</td>
                                <td>
                                    <div style="display:flex;gap:4px;">
                                        {if $ds['phonenumber']}
                                        <a href="tel:{$ds['phonenumber']}" class="btn btn-default btn-xs"
                                            title="{$ds['phonenumber']}"><i
                                                class="glyphicon glyphicon-earphone"></i></a>
                                        {/if}
                                        {if $ds['email']}
                                        <a href="mailto:{$ds['email']}" class="btn btn-default btn-xs"
                                            title="{$ds['email']}"><i class="glyphicon glyphicon-envelope"></i></a>
                                        {/if}
                                        {if $ds['coordinates']}
                                        <a href="https://www.google.com/maps/dir//{$ds['coordinates']}/"
                                            target="_blank" class="btn btn-default btn-xs"
                                            title="{$ds['coordinates']}"><i
                                                class="glyphicon glyphicon-map-marker"></i></a>
                                        {/if}
                                    </div>
                                </td>
                                <td api-get-text="{Text::url('autoload/plan_is_active/')}{$ds['id']}">
                                    <span class="label label-default">&bull;</span>
                                </td>
                                <td>{$ds['service_type']}
                                    {if $ds['pppoe_username']}
                                    <span
                                        style="display:block;font-size:11.5px;color:var(--text-3);">{$ds['pppoe_username']}{if $ds['pppoe_ip']}:{$ds['pppoe_ip']}{/if}</span>
                                    {/if}
                                </td>
                                <td>
                                    {if $ds['status'] eq 'Active'}
                                    <span class="pill pill-success">{Lang::T($ds['status'])}</span>
                                    {elseif $ds['status'] eq 'Inactive'}
                                    <span class="pill pill-warning">{Lang::T($ds['status'])}</span>
                                    {else}
                                    <span class="pill">{Lang::T($ds['status'])}</span>
                                    {/if}
                                </td>
                                <td style="white-space:nowrap;color:var(--text-3);font-size:12px;">
                                    {Lang::dateTimeFormat($ds['created_at'])}</td>
                                <td class="text-right" style="white-space:nowrap;">
                                    <div class="btn-group btn-group-xs">
                                        <a href="{Text::url('customers/view/')}{$ds['id']}"
                                            class="btn btn-default" title="{Lang::T('View')}"><i
                                                class="fa fa-eye"></i></a>
                                        <a href="{Text::url('customers/edit/', $ds['id'], '&token=', $csrf_token)}"
                                            class="btn btn-default" title="{Lang::T('Edit')}"><i
                                                class="fa fa-pencil"></i></a>
                                        <a href="{Text::url('customers/sync/', $ds['id'], '&token=', $csrf_token)}"
                                            class="btn btn-default" title="{Lang::T('Sync')}"><i
                                                class="fa fa-refresh"></i></a>
                                        <a href="{Text::url('plan/recharge/', $ds['id'], '&token=', $csrf_token)}"
                                            class="btn btn-primary">{Lang::T('Recharge')}</a>
                                    </div>
                                </td>
                            </tr>
                            {foreachelse}
                            <tr>
                                <td colspan="10">
                                    <div class="nux-empty">
                                        <i class="ion ion-person-add"></i>
                                        <strong>No customers found</strong>
                                        <span>Try a different status filter or add your first customer.</span>
                                    </div>
                                </td>
                            </tr>
                            {/foreach}
                        </tbody>
                    </table>
                    <div class="nux-bulkbar">
                        <button id="sendMessageToSelected" class="btn btn-default">
                            <i class="fa fa-envelope-o"></i> {Lang::T('Send Message')}
                        </button>
                    </div>
                </div>
                {include file="pagination.tpl"}
            </div>
        </div>
    </div>
</div>
<!-- Modal for Sending Messages -->
<div id="sendMessageModal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="sendMessageModalLabel"
    aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="sendMessageModalLabel">{Lang::T('Send Message')}</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <select style="margin-bottom: 10px;" id="messageType" class="form-control">
                    <option value="all">{Lang::T('All')}</option>
                    <option value="email">{Lang::T('Email')}</option>
                    <option value="inbox">{Lang::T('Inbox')}</option>
                    <option value="sms">{Lang::T('SMS')}</option>
                    <option value="wa">{Lang::T('WhatsApp')}</option>
                </select>
                <input type="text" style="margin-bottom: 10px;" class="form-control" id="subject-content" value=""
                    placeholder="{Lang::T('Enter message subject here')}">
                <textarea id="messageContent" class="form-control" rows="4"
                    placeholder="{Lang::T('Enter your message here...')}"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">{Lang::T('Close')}</button>
                <button type="button" id="sendMessageButton" class="btn btn-primary">{Lang::T('Send Message')}</button>
            </div>
        </div>
    </div>
</div>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
    // Select or deselect all checkboxes
    document.getElementById('select-all').addEventListener('change', function () {
        var checkboxes = document.querySelectorAll('input[name="customer_ids[]"]');
        for (var checkbox of checkboxes) {
            checkbox.checked = this.checked;
        }
    });

    $(document).ready(function () {
        let selectedCustomerIds = [];

        // Collect selected customer IDs when the button is clicked
        $('#sendMessageToSelected').on('click', function () {
            selectedCustomerIds = $('input[name="customer_ids[]"]:checked').map(function () {
                return $(this).val();
            }).get();

            if (selectedCustomerIds.length === 0) {
                Swal.fire({
                    title: 'Error!',
                    text: "{Lang::T('Please select at least one customer to send a message.')}",
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
                return;
            }

            // Open the modal
            $('#sendMessageModal').modal('show');
        });

        // Handle sending the message
        $('#sendMessageButton').on('click', function () {
            const message = $('#messageContent').val().trim();
            const messageType = $('#messageType').val();
            const subject = $('#subject-content').val().trim();


            if (!message) {
                Swal.fire({
                    title: 'Error!',
                    text: "{Lang::T('Please enter a message to send.')}",
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
                return;
            }

            if (messageType == 'all' || messageType == 'inbox' || messageType == 'email' && !subject) {
                Swal.fire({
                    title: 'Error!',
                    text: "{Lang::T('Please enter a subject for the message.')}",
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
                return;
            }

            // Disable the button and show loading text
            $(this).prop('disabled', true).text('{Lang::T('Sending...')}');

            $.ajax({
                url: '?_route=message/send_bulk_selected',
                method: 'POST',
                data: {
                    customer_ids: selectedCustomerIds,
                    message_type: messageType,
                    message: message
                },
                dataType: 'json',
                success: function (response) {
                    // Handle success response
                    if (response.status === 'success') {
                        Swal.fire({
                            title: 'Success!',
                            text: "{Lang::T('Message sent successfully.')}",
                            icon: 'success',
                            confirmButtonText: 'OK'
                        });
                    } else {
                        Swal.fire({
                            title: 'Error!',
                            text: "{Lang::T('Error sending message: ')}" + response.message,
                            icon: 'error',
                            confirmButtonText: 'OK'
                        });
                    }
                    $('#sendMessageModal').modal('hide');
                    $('#messageContent').val(''); // Clear the message content
                },
                error: function () {
                    Swal.fire({
                        title: 'Error!',
                        text: "{Lang::T('Failed to send the message. Please try again.')}",
                        icon: 'error',
                        confirmButtonText: 'OK'
                    });
                },
                complete: function () {
                    // Re-enable the button and reset text
                    $('#sendMessageButton').prop('disabled', false).text('{Lang::T('Send Message')}');
                }
            });
        });
    });

    $(document).ready(function () {
        $('#sendMessageModal').on('show.bs.modal', function () {
            $(this).attr('inert', 'true');
        });
        $('#sendMessageModal').on('shown.bs.modal', function () {
            $('#messageContent').focus();
            $(this).removeAttr('inert');
        });
        $('#sendMessageModal').on('hidden.bs.modal', function () {
            // $('#button').focus();
        });
    });
</script>
<script>
    document.getElementById('messageType').addEventListener('change', function () {
        const messageType = this.value;
        const subjectField = document.getElementById('subject-content');

        subjectField.style.display = (messageType === 'all' || messageType === 'email' || messageType === 'inbox') ? 'block' : 'none';

        switch (messageType) {
            case 'all':
                subjectField.placeholder = 'Enter a subject for all channels';
                subjectField.required = true;
                break;
            case 'email':
                subjectField.placeholder = 'Enter a subject for email';
                subjectField.required = true;
                break;
            case 'inbox':
                subjectField.placeholder = 'Enter a subject for inbox';
                subjectField.required = true;
                break;
            default:
                subjectField.placeholder = 'Enter message subject here';
                subjectField.required = false;
                break;
        }
    });

    function changePerPage(select) {
        setCookie('customer_per_page', select.value, 365);
        setTimeout(() => {
            location.reload();
        }, 1000);
    }
</script>
{include file = "sections/footer.tpl" }
