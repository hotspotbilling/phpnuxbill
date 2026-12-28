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
        $ui->assign('xheader', '<link rel="stylesheet" type="text/css" href="https://cdn.datatables.net/1.11.3/css/jquery.dataTables.min.css">');
        // the columns the list shows, not the whole row: each invoice's `data` (its JSON copy) is what made reading them all heavy
        $ui->assign('invoices', ORM::for_table('tbl_invoices')
            ->select_many('id', 'number', 'customer_id', 'fullname', 'email', 'address', 'status', 'due_date', 'filename', 'amount', 'created_at')
            ->order_by_desc('id')->find_many());
        $ui->display('admin/invoices/list.tpl');
        break;
    default:
        $ui->display('admin/404.tpl');
}
