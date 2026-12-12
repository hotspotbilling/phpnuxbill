<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 * 
 **/


 _admin();
$ui->assign('_title', Lang::T('Invoice Lists'));
$ui->assign('_system_menu', 'reports');
$action = $routes['1'];
$ui->assign('_admin', $admin);

if (empty($action)) {
    $action = 'list';
}
switch ($action) {
    case 'list':
        // Server-side pagination (was: every invoice in one result set,
        // plus a duplicate jQuery + DataTables CDN load in the template).
        $ui->assign('invoices', Paginator::findMany(ORM::for_table('tbl_invoices')->order_by_desc('id'), [], 50));
        $ui->display('admin/invoices/list.tpl');
        break;
    default:
        $ui->display('admin/404.tpl');
}
