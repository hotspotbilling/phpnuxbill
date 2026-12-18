{include file="sections/header.tpl"}

{if $import_mode eq 'form'}
<form class="form-horizontal" method="post" role="form" enctype="multipart/form-data" action="{Text::url('customers/import')}">
    <input type="hidden" name="csrf_token" value="{$csrf_token}">
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-primary panel-hovered panel-stacked mb30">
                <div class="panel-heading">{Lang::T('Import Customers')}</div>
                <div class="panel-body">
                    <div class="form-group">
                        <label class="col-md-3 control-label">{Lang::T('Import File')}</label>
                        <div class="col-md-9">
                            <input type="file" class="form-control" name="import_file" accept=".csv,.xlsx" required>
                            <span class="help-block">
                                {Lang::T('Columns')}: username*, fullname*, password, email, phonenumber, address, city, district, state, zip, service_type, account_type, coordinates, pppoe_username, pppoe_password, pppoe_ip<br>
                                {Lang::T('username and fullname are required. Password is optional - a password will be generated when blank.')}
                                {Lang::T('Duplicate or invalid rows are skipped and reported.')}
                                {Lang::T('Maximum file size 5 MB and maximum 5,000 data rows.')}
                                {Lang::T('.xls files are not supported - please save as CSV or XLSX.')}
                            </span>
                        </div>
                    </div>
                    <div class="form-group">
                        <div class="col-md-9 col-md-offset-3">
                            <button class="btn btn-primary" type="submit">
                                <span class="glyphicon glyphicon-upload" aria-hidden="true"></span> {Lang::T('Upload and Preview')}
                            </button>
                            <a href="{Text::url('customers/import-template')}" class="btn btn-default">
                                <span class="glyphicon glyphicon-download" aria-hidden="true"></span> {Lang::T('Download Sample Template')}
                            </a>
                            <a href="{Text::url('customers/list')}" class="btn btn-link">{Lang::T('Cancel')}</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>
{elseif $import_mode eq 'preview'}
<div class="row">
    <div class="col-md-12">
        <div class="panel panel-primary panel-hovered panel-stacked mb30">
            <div class="panel-heading">{Lang::T('Import Preview')}</div>
            <div class="panel-body">
                <div class="alert alert-info">
                    {$valid_count} {Lang::T('valid row(s) ready to import')}, {$skipped_count} {Lang::T('row(s) skipped')}.
                </div>

                <h4>{Lang::T('Valid Rows to Import')}</h4>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-condensed">
                        <thead>
                            <tr>
                                <th>{Lang::T('Row')}</th>
                                <th>{Lang::T('Username')}</th>
                                <th>{Lang::T('Full Name')}</th>
                                <th>{Lang::T('Email')}</th>
                                <th>{Lang::T('Phone')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $valid_rows as $row}
                            <tr>
                                <td>{$row['row']|escape:'html'}</td>
                                <td>{$row['data']['username']|escape:'html'}</td>
                                <td>{$row['data']['fullname']|escape:'html'}</td>
                                <td>{$row['data']['email']|escape:'html'}</td>
                                <td>{$row['data']['phonenumber']|escape:'html'}</td>
                            </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>

                {if !empty($skipped_rows)}
                <h4>{Lang::T('Skipped Rows')}</h4>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-condensed">
                        <thead>
                            <tr>
                                <th>{Lang::T('Row')}</th>
                                <th>{Lang::T('Username')}</th>
                                <th>{Lang::T('Reason/Message')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $skipped_rows as $skipped}
                            <tr>
                                <td>{$skipped['row']|escape:'html'}</td>
                                <td>{$skipped['username']|escape:'html'}</td>
                                <td>{$skipped['reason']|escape:'html'} - {$skipped['message']|escape:'html'}</td>
                            </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>
                {/if}

                <form method="post" role="form" action="{Text::url('customers/import-confirm')}">
                    <input type="hidden" name="csrf_token" value="{$csrf_token}">
                    <button class="btn btn-primary" type="submit">{Lang::T('Confirm Import')}</button>
                    <a href="{Text::url('customers/list')}" class="btn btn-link">{Lang::T('Cancel')}</a>
                </form>
            </div>
        </div>
    </div>
</div>
{elseif $import_mode eq 'result'}
<div class="row">
    <div class="col-md-12">
        <div class="panel panel-primary panel-hovered panel-stacked mb30">
            <div class="panel-heading">{Lang::T('Import Result')}</div>
            <div class="panel-body">
                <div class="alert alert-success">
                    {Lang::T('Successfully imported')} {$imported_count} {Lang::T('customer(s)')}. {$skipped_count} {Lang::T('row(s) skipped')}.
                </div>

                <h4>{Lang::T('Imported Customers')}</h4>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-condensed">
                        <thead>
                            <tr>
                                <th>{Lang::T('Username')}</th>
                                <th>{Lang::T('Full Name')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $imported_rows as $imported}
                            <tr>
                                <td>{$imported['username']|escape:'html'}</td>
                                <td>{$imported['fullname']|escape:'html'}</td>
                            </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>

                {if !empty($skipped_rows)}
                <h4>{Lang::T('Skipped Rows')}</h4>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-condensed">
                        <thead>
                            <tr>
                                <th>{Lang::T('Row')}</th>
                                <th>{Lang::T('Username')}</th>
                                <th>{Lang::T('Reason/Message')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $skipped_rows as $skipped}
                            <tr>
                                <td>{$skipped['row']|escape:'html'}</td>
                                <td>{$skipped['username']|escape:'html'}</td>
                                <td>{$skipped['reason']|escape:'html'} - {$skipped['message']|escape:'html'}</td>
                            </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>
                {/if}

                <a href="{Text::url('customers/import-credentials&token=', $csrf_token)}" class="btn btn-primary">
                    <span class="glyphicon glyphicon-download" aria-hidden="true"></span> {Lang::T('Download Credentials CSV')}
                </a>
                <a href="{Text::url('customers/list')}" class="btn btn-link">{Lang::T('Back to Customers')}</a>
            </div>
        </div>
    </div>
</div>
{/if}

{include file="sections/footer.tpl"}
