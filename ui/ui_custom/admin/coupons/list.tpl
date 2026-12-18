{include file="sections/header.tpl"}

<div class="row">
    <div class="col-sm-12">
        <div class="panel panel-hovered mb20 panel-primary">
            <div class="panel-heading">
                <span>{Lang::T('Coupons')}</span>
            </div>
            <div class="panel-body" style="padding: 0;">
                <form method="post" action="">
                    <div class="nux-toolbar">
                        <div class="nux-field" style="flex: 1 1 220px; min-width: 170px;">
                            <label for="search">{Lang::T('Search')}</label>
                            <div class="nux-search">
                                <i class="ph-bold ph-magnifying-glass search-icon"></i>
                                <input type="text" id="search" name="search" class="form-control"
                                    value="{$search}" placeholder="{Lang::T('Search')}...">
                            </div>
                        </div>
                        <div class="nux-toolbar-actions">
                            <button class="btn btn-default" type="submit">
                                <i class="ph-bold ph-magnifying-glass"></i> {Lang::T('Search Coupons')}
                            </button>
                            <a href="{Text::url('coupons/add')}" class="btn btn-primary">
                                <i class="ph-bold ph-plus"></i> {Lang::T('Add Coupon')}
                            </a>
                        </div>
                    </div>
                </form>
                <div class="table-responsive">
                    <table id="datatable" class="table table-hover table-condensed">
                        <thead>
                            <tr>
                                <th><input type="checkbox" id="select-all" aria-label="Select all"></th>
                                <th>{Lang::T('Code')}</th>
                                <th>{Lang::T('Type')}</th>
                                <th>{Lang::T('Value')}</th>
                                <th>{Lang::T('Description')}</th>
                                <th>{Lang::T('Max Usage')}</th>
                                <th>{Lang::T('Usage Count')}</th>
                                <th>{Lang::T('Status')}</th>
                                <th>{Lang::T('Min Order')}</th>
                                <th>{Lang::T('Max Discount')}</th>
                                <th>{Lang::T('Start Date')}</th>
                                <th>{Lang::T('End Date')}</th>
                                <th>{Lang::T('Created Date')}</th>
                                <th>{Lang::T('Updated Date')}</th>
                                <th class="text-right">{Lang::T('Action')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {if $coupons}
                                {foreach $coupons as $coupon}
                                    <tr>
                                        <td><input type="checkbox" name="coupon_ids[]" value="{$coupon['id']}"
                                                aria-label="{$coupon['code']}"></td>
                                        <td><span class="nux-code">{$coupon['code']}</span></td>
                                        <td>{$coupon['type']}</td>
                                        <td>{$coupon['value']}</td>
                                        <td>{$coupon['description']}</td>
                                        <td>{$coupon['max_usage']}</td>
                                        <td>{$coupon['usage_count']}</td>
                                        <td>
                                            {if $coupon['status'] == 'inactive'}
                                                <span class="label label-danger">{Lang::T('Inactive')}</span>
                                            {elseif $coupon['status'] == 'active'}
                                                <span class="label label-success">{Lang::T('Active')}</span>
                                            {else}
                                                <span class="label label-primary">{Lang::T('Unknown')}</span>
                                            {/if}
                                        </td>
                                        <td>{$coupon['min_order_amount']}</td>
                                        <td>{$coupon['max_discount_amount']}</td>
                                        <td>{$coupon['start_date']}</td>
                                        <td>{$coupon['end_date']}</td>
                                        <td>{$coupon['created_at']}</td>
                                        <td>{$coupon['updated_at']}</td>
                                        <td class="text-right">
                                            <div class="btn-group">
                                                <a href="{Text::url('coupons/edit/', $coupon['id'], '&token=', $csrf_token)}"
                                                    id="{$coupon['id']}" class="btn btn-default btn-xs"
                                                    title="{Lang::T('Edit')}">{Lang::T('Edit')}</a>
                                                {if $coupon['status'] neq 'inactive'}
                                                    <a href="javascript:void(0);"
                                                        onclick="confirmAction('{Text::url('coupons/status/&coupon_id=',$coupon['id'], '&status=inactive&csrf_token=', $csrf_token)}', '{Lang::T('Block')}')"
                                                        id="{$coupon['id']}" class="btn btn-danger btn-xs">
                                                        {Lang::T('Block')}
                                                    </a>
                                                {else}
                                                    <a href="javascript:void(0);"
                                                        onclick="confirmAction('{Text::url('coupons/status/&coupon_id=', $coupon['id'], '&status=active&csrf_token=', $csrf_token)}', '{Lang::T('Unblock')}')"
                                                        id="{$coupon['id']}" class="btn btn-warning btn-xs">
                                                        {Lang::T('Unblock')}
                                                    </a>
                                                {/if}
                                            </div>
                                        </td>
                                    </tr>
                                {/foreach}
                            {else}
                                <tr>
                                    <td colspan="15" style="text-align: center;">
                                        {Lang::T('No coupons found.')}
                                    </td>
                                </tr>
                            {/if}
                        </tbody>
                    </table>
                </div>
                {include file="pagination.tpl"}
            </div>
            {if in_array($_admin['user_type'],['SuperAdmin','Admin'])}
                <div class="panel-footer nux-bulkbar">
                    <button id="deleteSelectedCoupons" class="btn btn-danger">
                        <i class="ph-bold ph-trash"></i> {Lang::T('Delete Selected')}
                    </button>
                </div>
            {/if}
        </div>
    </div>
</div>

<script>
    function deleteCoupons(couponIds) {
        if (couponIds.length > 0) {
            Swal.fire({
                title: 'Are you sure?',
                text: 'You won\'t be able to revert this!',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, delete it!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    var xhr = new XMLHttpRequest();
                    xhr.open('POST', '{Text::url('coupons/delete')}', true);
                    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                    xhr.onload = function() {
                        if (xhr.status === 200) {
                            var response = JSON.parse(xhr.responseText);

                            if (response.status === 'success') {
                                Swal.fire({
                                    title: 'Deleted!',
                                    text: response.message,
                                    icon: 'success',
                                    confirmButtonText: 'OK'
                                }).then(() => {
                                    location.reload();
                                });
                            } else {
                                Swal.fire({
                                    title: 'Error!',
                                    text: response.message,
                                    icon: 'error',
                                    confirmButtonText: 'OK'
                                });
                            }
                        } else {
                            Swal.fire({
                                title: 'Error!',
                                text: 'Failed to delete coupons. Please try again.',
                                icon: 'error',
                                confirmButtonText: 'OK'
                            });
                        }
                    };
                    xhr.send('couponIds=' + JSON.stringify(couponIds));
                }
            });
        } else {
            Swal.fire({
                title: 'Error!',
                text: 'No coupons selected to delete.',
                icon: 'error',
                confirmButtonText: 'OK'
            });
        }
    }

    document.getElementById('deleteSelectedCoupons').addEventListener('click', function() {
        var selectedCoupons = [];
        document.querySelectorAll('input[name="coupon_ids[]"]:checked').forEach(function(checkbox) {
            selectedCoupons.push(checkbox.value);
        });

        if (selectedCoupons.length > 0) {
            deleteCoupons(selectedCoupons);
        } else {
            Swal.fire({
                title: 'Error!',
                text: 'Please select at least one coupon to delete.',
                icon: 'error',
                confirmButtonText: 'OK'
            });
        }
    });

    document.querySelectorAll('.delete-coupon').forEach(function(button) {
        button.addEventListener('click', function() {
            var couponId = this.getAttribute('data-id');
            deleteCoupons([couponId]);
        });
    });

    document.getElementById('select-all').addEventListener('change', function() {
        var checkboxes = document.querySelectorAll('input[name="coupon_ids[]"]');
        for (var checkbox of checkboxes) {
            checkbox.checked = this.checked;
        }
    });
</script>
{literal}
    <script>
        function confirmAction(url, action) {
            Swal.fire({
                title: 'Are you sure?',
                text: `Do you really want to ${action.toLowerCase()} this coupon?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#3085d6',
                cancelButtonColor: '#d33',
                confirmButtonText: 'Yes, proceed!',
                cancelButtonText: 'No, cancel!'
            }).then((result) => {
                if (result.isConfirmed) {
                    window.location.href = url;
                }
            });
        }
    </script>
{/literal}
<script>
    // DataTables is optional on this screen; the guard keeps the page working
    // when the plugin is not loaded.
    if (window.jQuery && typeof jQuery.fn.DataTable === 'function') {
        jQuery(function($) {
            $('#datatable').DataTable({
                pagingType: 'full_numbers',
                order: [
                    [1, 'desc']
                ]
            });
        });
    }
</script>
{include file="sections/footer.tpl"}
