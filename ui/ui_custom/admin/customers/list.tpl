{include file="sections/header.tpl"}

<div class="row">
    <div class="col-sm-12">
        <div class="panel panel-hovered mb20 panel-primary">
            <div class="panel-heading" style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                <span>{Lang::T('Manage Contact')}</span>
                {if in_array($_admin['user_type'],['SuperAdmin','Admin'])}
                <div style="display:flex; align-items:center; gap:8px;">
                    <a class="btn btn-default btn-sm" title="{Lang::T('Export CSV')}"
                        href="{Text::url('customers/csv&token=', $csrf_token)}"
                        onclick="return ask(this, 'Export all customers to CSV?')">
                        <i class="ph-bold ph-download-simple" aria-hidden="true"></i> {Lang::T('Export')}
                    </a>
                    <a class="btn btn-default btn-sm" title="{Lang::T('Import')}"
                        href="{Text::url('customers/import')}">
                        <i class="ph-bold ph-upload-simple" aria-hidden="true"></i> {Lang::T('Import')}
                    </a>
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
                                <i class="ph-bold ph-magnifying-glass search-icon"></i>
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
                            <a href="{Text::url('customers/add')}" class="btn btn-success"
                                title="{Lang::T('Add')}">
                                <i class="ph-bold ph-plus"></i> {Lang::T('Add')}
                            </a>
                        </div>
                    </div>
                </form>
                <div class="nux-table-meta">
                    <span>Show</span>
                    <select id="per_page" name="per_page">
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
                                <th class="nux-col-expand" style="width: 32px;"></th>
                                <th>{Lang::T('Customer')}</th>
                                <th class="nux-col-detail">{Lang::T('Account Type')}</th>
                                <th class="nux-col-detail">{Lang::T('Balance')}</th>
                                <th class="nux-col-detail" style="width: 110px;">{Lang::T('Contact')}</th>
                                <th class="nux-col-detail">{Lang::T('Package')}</th>
                                <th class="nux-col-detail">{Lang::T('Service Type')}</th>
                                <th>{Lang::T('Status')}</th>
                                <th class="nux-col-detail">{Lang::T('Created On')}</th>
                                <th class="text-center" style="width: 76px;">{Lang::T('Manage')}</th>
                            </tr>
                        </thead>
                        <tbody id="nux-customer-rows"
                            data-endpoint="{$app_url}/?_route=customers/list-json"
                            data-view-base="{$app_url}/?_route=customers/view/"
                            data-edit-base="{$app_url}/?_route=customers/edit/"
                            data-sync-base="{$app_url}/?_route=customers/sync/"
                            data-recharge-base="{$app_url}/?_route=plan/recharge/"
                            data-token="{$csrf_token}"
                            data-label-recharge="{Lang::T('Recharge')}"
                            data-per-page="{$per_page}"
                            data-initial-search="{$search|escape:'html'}"
                            data-initial-filter="{$filter}"
                            data-initial-order="{$order}"
                            data-initial-orderby="{$orderby}">
                            {* Skeleton shell: painted immediately, swapped for
                               real rows by skeleton.js from list-json. *}
                            {for $sk_row=1 to 10}
                            <tr class="sk-row" aria-hidden="true">
                                <td><span class="sk-bar" style="width:16px"></span></td>
                                <td class="nux-col-expand"><span class="sk-bar" style="width:16px"></span></td>
                                <td><div class="sk-cell-flex"><span class="sk-bar sk-circle"></span><span class="sk-lines"><span class="sk-bar" style="width:68%"></span><span class="sk-bar" style="width:44%"></span></span></div></td>
                                <td class="nux-col-detail"><span class="sk-bar" style="width:62%"></span></td>
                                <td class="nux-col-detail"><span class="sk-bar" style="width:52%"></span></td>
                                <td class="nux-col-detail"><div class="sk-icons"><span class="sk-bar"></span><span class="sk-bar"></span><span class="sk-bar"></span></div></td>
                                <td class="nux-col-detail"><span class="sk-bar sk-pill" style="width:66%"></span></td>
                                <td class="nux-col-detail"><span class="sk-bar" style="width:58%"></span></td>
                                <td><span class="sk-bar sk-pill" style="width:58%"></span></td>
                                <td class="nux-col-detail"><span class="sk-bar" style="width:72%"></span></td>
                                <td class="text-center"><div class="sk-icons" style="justify-content:center"><span class="sk-bar" style="width:28px"></span></div></td>
                            </tr>
                            {/for}
                        </tbody>
                    </table>
                    <div class="nux-bulkbar">
                        <button id="sendMessageToSelected" class="btn btn-default">
                            <i class="ph-bold ph-envelope-simple"></i> {Lang::T('Send Message')}
                        </button>
                    </div>
                </div>
                <div id="nux-pagination" class="nux-pagination" aria-live="polite"><span class="sk-bar" style="width:220px;height:28px" aria-hidden="true"></span></div>
                <noscript><div class="sk-note" style="margin:10px">Enable JavaScript to load the customer list.</div></noscript>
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
