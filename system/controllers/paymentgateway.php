<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
// Gateways hold the keys that decide where the customers' money goes. The Settings menu shows this page to SuperAdmin and
// Admin only, and the server holds to the same rule: any other staff type could otherwise read or replace a gateway's keys.
if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
    _alert(Lang::T('You do not have permission to access this page'), 'danger', 'dashboard');
}
$ui->assign('_system_menu', 'paymentgateway');

$action = alphanumeric($routes[1], '_');
$ui->assign('_admin', $admin);

// Every change made here (activating, removing or configuring a gateway) has to come from this site's own forms. The CSRF
// setting can be off, so the origin is checked as well; a gateway's own form that carries a token has it checked too.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::sameOrigin() || (isset($_POST['csrf_token']) && !Csrf::check(_post('csrf_token')))) {
        r2(getUrl('paymentgateway'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
    }
}
switch ($action) {
    case 'delete':
        // a form post with the CSRF token: a plain link could be followed by another site
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::check(_post('csrf_token'))) {
            r2(getUrl('paymentgateway'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
        }
        $pg = alphanumeric($routes[2], '_');
        if (GatewayLoader::exists($pg)) {
            // goes through the installer so the gateway is backed up first and folder-style gateways are removed whole
            $res = ExtensionInstaller::uninstall('gateway', $pg);
            if (!$res['ok']) {
                r2(getUrl('paymentgateway'), 'e', $res['message']);
            }
        }
        r2(getUrl('paymentgateway'), 's', Lang::T('Payment Gateway Deleted'));

    case 'audit':
        $pg = alphanumeric($routes[2], '_');
        $q = alphanumeric(_req('q'), '-._ ');
        $query = ORM::for_table('tbl_payment_gateway')->order_by_desc("id");
        $query->selects('id', 'username', 'gateway', 'gateway_trx_id', 'plan_id', 'plan_name', 'routers_id', 'routers', 'price', 'pg_url_payment', 'payment_method', 'payment_channel', 'expired_date', 'created_date', 'paid_date', 'trx_invoice', 'status');
        $query->where('gateway', $pg);
        if (!empty($q)) {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $query->whereRaw('(gateway_trx_id LIKE ? OR username LIKE ? OR routers LIKE ? OR plan_name LIKE ?)', [$like, $like, $like, $like]);
            $append_url = 'q=' . urlencode($q);
        }
        $pgs = Paginator::findMany($query, ["search" => $search], 50, $append_url);

        $ui->assign('_title', 'Payment Gateway Audit');
        $ui->assign('pgs', $pgs);
        $ui->assign('pg', $pg);
        $ui->assign('q', $q);
        $ui->display('admin/paymentgateway/audit.tpl');
        break;
    case 'auditview':
        $pg = alphanumeric($routes[2], '_');
        $d = ORM::for_table('tbl_payment_gateway')->find_one($pg);
        $d['pg_request'] = (!empty($d['pg_request']))? Text::jsonArray21Array(json_decode($d['pg_request'], true)) : [];
        $d['pg_paid_response'] = (!empty($d['pg_paid_response']))? Text::jsonArray21Array(json_decode($d['pg_paid_response'], true)) : [];
        $ui->assign('_title', 'Payment Gateway Audit View');
        $ui->assign('pg', $d);
        $ui->display('admin/paymentgateway/audit-view.tpl');
        break;
    default:
        if (_post('save') == 'actives') {
            if (!Csrf::check(_post('csrf_token'))) {
                r2(getUrl('paymentgateway'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
            }
            $pgs = '';
            if (isset($_POST['pgs']) && is_array($_POST['pgs'])) {
                // only gateways that are installed can be switched on
                $pgs = implode(',', array_values(array_intersect(array_filter($_POST['pgs'], 'is_string'), GatewayLoader::names())));
            }
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'payment_gateway')->find_one();
            if ($d) {
                $d->value = $pgs;
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'payment_gateway';
                $d->value = $pgs;
                $d->save();
            }
            r2(getUrl('paymentgateway'), 's', Lang::T('Payment Gateway saved successfully'));
        }

        if (GatewayLoader::file($action) !== null) {
            include_once GatewayLoader::file($action);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (function_exists($action . '_save_config')) {
                    call_user_func($action . '_save_config');
                } else {
                    $ui->display('admin/404.tpl');
                }
            } else {
                if (function_exists($action . '_show_config')) {
                    call_user_func($action . '_show_config');
                } else {
                    $ui->display('admin/404.tpl');
                }
            }
        } else {
            if (!empty($action)) {
                r2(getUrl('paymentgateway'), 'w', Lang::T('Payment Gateway Not Found'));
            } else {
                $pgs = GatewayLoader::names();
                $ui->assign('_title', 'Payment Gateway Settings');
                $ui->assign('pgs', $pgs);
                $ui->assign('actives', explode(',', $config['payment_gateway']));
                $ui->display('admin/paymentgateway/list.tpl');
            }
        }
}


function deleteFile($path, $name)
{
    $files = scandir($path);
    foreach ($files as $file) {
        if (is_file($path . $file) && strpos($file, $name) !== false) {
            unlink($path . $file);
        } else if (is_dir($path . $file) && !in_array($file, ['.', '..'])) {
            deleteFile($path . $file . DIRECTORY_SEPARATOR, $name);
        }
    }
}
