<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
$ui->assign('_title', Lang::T('Recharge Account'));
$ui->assign('_system_menu', 'plan');

$action = $routes['1'];
$ui->assign('_admin', $admin);

$appUrl = APP_URL;
// the most vouchers made in one go (the form says so, and voucher-post refuses more)
$voucherMax = 5000;
// The voucher ids an Add Vouchers form created (voucher-post records them under the form's hash, kept a day), or null when there is
// no such record or it is older than a day (judged from the record's own time, not left to the cleanup that removes old records)
$voucherFormIds = function ($hash) {
    if (!is_string($hash) || !preg_match('/^[0-9a-f]{40}$/', $hash)) {
        return null;
    }
    $rec = ORM::for_table('tbl_appconfig')->where('setting', 'voucher_form_' . $hash)->find_one();
    $v = $rec ? json_decode((string) $rec['value'], true) : null;
    if (!is_array($v) || (int) ($v['at'] ?? 0) < time() - 86400 || !is_array($v['ids'] ?? null)) {
        return null;
    }
    $ids = array_values(array_filter(array_map('intval', $v['ids'])));
    return $ids ?: null;
};

$select2_customer = <<<EOT
<script>
document.addEventListener("DOMContentLoaded", function(event) {
    $('#personSelect').select2({
        theme: "bootstrap",
        ajax: {
            url: function(params) {
                if(params.term != undefined){
                    return '{$appUrl}/?_route=autoload/customer_select2&s='+params.term;
                }else{
                    return '{$appUrl}/?_route=autoload/customer_select2';
                }
            }
        }
    });
});
</script>
EOT;
getUrl('docs');
switch ($action) {
    case 'sync':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        set_time_limit(-1);
        $turs = ORM::for_table('tbl_user_recharges')->where('status', 'on')->find_many();
        $log = '';
        $router = '';
        foreach ($turs as $tur) {
            $p = ORM::for_table('tbl_plans')->findOne($tur['plan_id']);
            if ($p) {
                // a voucher-only recharge (customer ID 0, from a voucher redeemed on its own) has no customer row: it is sent as the
                // voucher code, as it was when redeemed
                $c = (int) $tur['customer_id'] === 0 ? Package::voucherCustomer($tur) : ORM::for_table('tbl_customers')->findOne($tur['customer_id']);
                if ($c) {
                    // each customer on its own: one the router refuses (or that cannot be reached) is listed, and the rest go on
                    // a switched-off router is not sent anything; its customers stay active and are synced once it is on again
                    try {
                        // resolve the device first: a legacy plan has no device until getDevice() fills it in, and the checks read it
                        // (whether the router is disabled is checked below, on the recharge's own router once it is resolved)
                        $dvc = $_app_stage != 'Demo' ? Package::getDevice($p) : null;
                        // as the per-customer Sync: a voucher plan has no account on a device (its add_customer() would issue a new voucher), and
                        // a recharge past its expiry (the cron has not switched it off yet) is not given its access back
                        if ((string) $p['device'] === 'Voucher') {
                            continue;
                        }
                        if (strtotime($tur['expiration'] . ' ' . $tur['time']) <= time()) {
                            $log .= "SKIPPED (expired) : $tur[username], $tur[namebp], $tur[type], $tur[routers]<br>";
                            continue;
                        }
                        // a delete that did not finish taking the access off: not given it back (delete it again to finish)
                        if (ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $tur['id'])->find_one()) {
                            $log .= "SKIPPED (being deleted) : $tur[username], $tur[namebp], $tur[type], $tur[routers]<br>";
                            continue;
                        }
                        $syncRes = null;
                        if ($_app_stage != 'Demo') {
                            if (!file_exists($dvc)) {
                                throw new Exception(Lang::T("Devices Not Found"));
                            }
                            require_once $dvc;
                            // under the lock a plan delete holds through its removal, and with the recharge read again: one deleted (or
                            // being deleted) since the list was read is not given its access back
                            if (!Package::syncHold($tur, $why)) {
                                $log .= ($why === 'busy' ? 'SKIPPED (being changed, try again)' : 'SKIPPED (changed meanwhile)') . " : $tur[username], $tur[namebp], $tur[type], $tur[routers]<br>";
                                continue;
                            }
                            try {
                                // syncHold() checks the recharge is still active, not that it still has the plan read before the lock,
                                // nor that the plan was not edited since: both are read again here, so the device is sent the plan as
                                // it is now (a recharge moved to another plan meanwhile is left to its next sync)
                                $now = ORM::for_table('tbl_user_recharges')->find_one((int) $tur['id']);
                                if (!$now || (int) $now['plan_id'] !== (int) $tur['plan_id'] || (int) $now['customer_id'] !== (int) $tur['customer_id']) {
                                    throw new Exception('changed meanwhile', 409);
                                }
                                $p = ORM::for_table('tbl_plans')->findOne($tur['plan_id']);
                                if (!$p) {
                                    throw new Exception('PLAN NOT FOUND', 409);
                                }
                                // the router of the recharge as read under the lock: a plan moved since neither redirects nor skips it
                                $dvc = Package::getDevice($p); // first: a legacy plan's device is filled in, which the router choice reads
                                $p = Package::onRechargeRouter($p, $now);
                                // the recharge's own router (resolved just above): a switched-off one is not sent anything; its
                                // customers stay active and are synced once it is on again
                                if (Package::routerOff($p)) {
                                    throw new Exception('router is disabled', 409);
                                }
                                if ((string) $p['device'] === 'Voucher') {
                                    throw new Exception('the plan was changed meanwhile (voucher plan)', 409);
                                }
                                if (!file_exists($dvc)) {
                                    throw new Exception(Lang::T("Devices Not Found"));
                                }
                                require_once $dvc;
                                // the customer as it is now (read under the lock)
                                if ((int) $tur['customer_id'] > 0) {
                                    $c = ORM::for_table('tbl_customers')->findOne($tur['customer_id']);
                                    if (!$c) {
                                        throw new Exception('Customer NOT FOUND');
                                    }
                                } else {
                                    $c = Package::voucherCustomer($now); // the voucher as it is now: its code is the account name
                                }
                                // a username change still waiting for this device is sent first (as the customer's own Sync does): the
                                // account there has the old name, and would otherwise be left beside a new one
                                if ((int) $tur['customer_id'] > 0) {
                                    Package::replayPendingRenames($p, (int) $tur['customer_id']);
                                }
                                $dev = new $p['device'];
                                $syncRes = method_exists($dev, 'sync_customer') ? $dev->sync_customer($c, $p) : $dev->add_customer($c, $p);
                            } finally {
                                Package::syncRelease($tur);
                            }
                        }
                        if (is_string($syncRes) && $syncRes !== '') {
                            // the device did its main work and reports a step left over (a result string): listed apart, never as DONE
                            $log .= "PARTIAL : $tur[username], $tur[namebp], $tur[type], $tur[routers]: " . htmlspecialchars($syncRes) . "<br>";
                            continue;
                        }
                        $log .= "DONE : $tur[username], $tur[namebp], $tur[type], $tur[routers]<br>";
                    } catch (Throwable $e) {
                        // code 207: the device saved the customer but a cleanup step was refused; listed apart, never retried with add_customer()
                        $state = $e->getCode() === 207 ? 'PARTIAL' : ($e->getCode() === 409 ? 'SKIPPED' : 'FAILED'); // 409: no matching active recharge
                        $log .= "$state : $tur[username], $tur[namebp], $tur[type], $tur[routers]: " . htmlspecialchars($e->getMessage()) . "<br>";
                    }
                } else {
                    $log .= "Customer NOT FOUND : $tur[username], $tur[namebp], $tur[type], $tur[routers]<br>";
                }
            } else {
                $log .= "PLAN NOT FOUND : $tur[username], $tur[namebp], $tur[type], $tur[routers]<br>";
            }
        }
        r2(getUrl('plan/list'), 's', $log);
    case 'recharge':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $ui->assign('xfooter', $select2_customer);
        if (isset($routes['2']) && !empty($routes['2'])) {
            $ui->assign('cust', ORM::for_table('tbl_customers')->find_one($routes['2']));
        }
        $usings = explode(',', $config['payment_usings']);
        $usings = array_filter(array_unique($usings));
        if (count($usings) == 0) {
            $usings[] = Lang::T('Cash');
        }
        $ui->assign('usings', $usings);
        run_hook('view_recharge'); #HOOK
        $ui->display('admin/plan/recharge.tpl');
        break;

    case 'recharge-confirm':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $id_customer = _post('id_customer');
        $server = _post('server');
        $planId = _post('plan');
        $using = _post('using');

        $msg = '';
        if ($id_customer == '' or $server == '' or $planId == '' or $using == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }

        if ($msg == '') {
            $gateway = 'Recharge';
            $channel = $admin['fullname'];
            $cust = User::_info($id_customer);
            $plan = ORM::for_table('tbl_plans')->find_one($planId);
            if (!$cust || !$plan) {
                r2(getUrl('plan/recharge'), 'e', Lang::T($cust ? 'Plan not found' : 'Customer not found'));
            }
            list($bills, $add_cost) = $plan['type'] === 'Balance' ? [[], 0] : User::getBills($id_customer); // as Checkout::plain() charges it
            $plan['price'] = Package::priceFor($plan, $id_customer);

            // Tax calculation start
            $tax_enable = isset($config['enable_tax']) ? $config['enable_tax'] : 'no';
            $tax_rate_setting = isset($config['tax_rate']) ? $config['tax_rate'] : null;
            $custom_tax_rate = isset($config['custom_tax_rate']) ? (float) $config['custom_tax_rate'] : null;

            if ($tax_rate_setting === 'custom') {
                $tax_rate = $custom_tax_rate;
            } else {
                $tax_rate = $tax_rate_setting;
            }

            if ($tax_enable === 'yes') {
                $tax = Package::tax($plan['price'], $tax_rate);
            } else {
                $tax = 0;
            }
            // Tax calculation stop
            $total_cost = $plan['price'] + $add_cost + $tax;

            if ($using == 'balance' && $config['enable_balance'] == 'yes') {
                if (!$cust) {
                    r2(getUrl('plan/recharge'), 'e', Lang::T('Customer not found'));
                }
                if (!$plan) {
                    r2(getUrl('plan/recharge'), 'e', Lang::T('Plan not found'));
                }
                if ($cust['balance'] < $total_cost) {
                    r2(getUrl('plan/recharge'), 'e', Lang::T('insufficient balance'));
                }
                $gateway = 'Recharge Balance';
            }
            if ($using == 'zero') {
                $zero = 1;
                $gateway = 'Recharge Zero';
            }
            $usings = explode(',', $config['payment_usings']);
            $usings = array_filter(array_unique($usings));
            if (count($usings) == 0) {
                $usings[] = Lang::T('Cash');
            }
            if ($tax_enable === 'yes') {
                $ui->assign('tax', $tax);
            }
            $ui->assign('usings', $usings);
            $ui->assign('abills', User::getAttributes('Bill', $id_customer));
            $ui->assign('bills', $bills);
            $ui->assign('add_cost', $add_cost);
            $ui->assign('cust', $cust);
            $ui->assign('gateway', $gateway);
            $ui->assign('channel', $channel);
            $ui->assign('server', $server);
            $ui->assign('using', $using);
            $ui->assign('plan', $plan);
            $ui->display('admin/plan/recharge-confirm.tpl');
        } else {
            r2(getUrl('plan/recharge'), 'e', $msg);
        }
        break;

    case 'recharge-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('plan/recharge'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $id_customer = _post('id_customer');
        $server = _post('server');
        $planId = _post('plan');
        $using = _post('using');
        $svoucher = _post('svoucher');

        $plan = ORM::for_table('tbl_plans')->find_one($planId);

        if (!empty(App::getVoucherValue($svoucher))) {
            $username = App::getVoucherValue($svoucher);
            $in = ORM::for_table('tbl_transactions')->where('username', $username)->order_by_desc('id')->find_one();
            Package::createInvoice($in);
            $ui->display('admin/plan/invoice.tpl');
            die();
        }
        // a form whose one-time value is no longer issued (older than an hour, or never issued): its "done" mark may have been
        // dropped from the session, so a resend of a recharge already made could not be told apart. Refused: open the form again
        if (!App::checkToken($svoucher)) {
            r2(getUrl('plan/recharge'), 'e', Lang::T('This recharge form has expired. Open it again.'));
        }

        $msg = '';
        if ($id_customer == '' or $server == '' or $planId == '' or $using == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }

        if ($msg == '') {
            $gateway = ucwords($using);
            $channel = $admin['fullname'];
            $cust = User::_info($id_customer);
            if (!$cust || !$plan) {
                r2(getUrl('plan/recharge'), 'e', Lang::T($cust ? 'Plan not found' : 'Customer not found'));
            }
            $charge = Checkout::plain($plan, $id_customer); // as the page before this one showed it
            $total_cost = $charge['total'];
            if ($using != 'balance') {
                $charge['postpaid'] = true; // a monthly period plan's first period is billed next month (rechargeUser())
            }

            if ($using == 'balance' && $config['enable_balance'] == 'yes') {
                //$plan = ORM::for_table('tbl_plans')->find_one($planId);
                if (!$cust) {
                    r2(getUrl('plan/recharge'), 'e', Lang::T('Customer not found'));
                }
                if (!$plan) {
                    r2(getUrl('plan/recharge'), 'e', Lang::T('Plan not found'));
                }
                if ($cust['balance'] < $total_cost) {
                    r2(getUrl('plan/recharge'), 'e', Lang::T('insufficient balance'));
                }
                $gateway = 'Recharge Balance';
            }
            if ($using == 'zero') {
                $charge = null;
                $zero = 1;
                $gateway = 'Recharge Zero';
            }
            if (Package::rechargeUser($id_customer, $server, $planId, $gateway, $channel, '', null, $charge)) {
                if ($using == 'balance') {
                    Balance::min($cust['id'], $total_cost);
                }
                $in = ORM::for_table('tbl_transactions')->where('username', $cust['username'])->order_by_desc('id')->find_one();
                Package::createInvoice($in);
                App::setVoucher($svoucher, $cust['username']);
                $ui->display('admin/plan/invoice.tpl');
                _log('[' . $admin['username'] . ']: ' . 'Recharge ' . $cust['username'] . ' [' . $in['plan_name'] . '][' . Lang::moneyFormat($in['price']) . ']', $admin['user_type'], $admin['id']);
            } else {
                r2(getUrl('plan/recharge'), 'e', "Failed to recharge account");
            }
        } else {
            r2(getUrl('plan/recharge'), 'e', $msg);
        }
        break;

    case 'view':
        $id = $routes['2'];
        $in = ORM::for_table('tbl_transactions')->where('id', $id)->find_one();
        if (!$in) {
            r2(getUrl('reports/activation'), 'e', Lang::T('Data Not Found'));
        }
        $in = Package::asPaid($in);
        $ui->assign('in', $in);
        if (!empty($routes['3']) && $routes['3'] == 'send') {
            $c = ORM::for_table('tbl_customers')->where('username', $in['username'])->find_one();
            if ($c) {
                Message::sendInvoice($c, $in, true); // the amount saved is what was charged, whatever the tax and bills are now
                r2(getUrl('plan/view/') . $id, 's', "Success send to customer");
            }
            r2(getUrl('plan/view/') . $id, 'e', Lang::T("Customer not found"));
        }
        Package::createInvoice($in);
        $ui->display('admin/plan/invoice.tpl');
        break;


    case 'print':
        $content = $_POST['content'];
        if (!empty($content)) {
            if ($_POST['nux'] == 'print') {
                //header("Location: nux://print?text=".urlencode($content));
                $ui->assign('nuxprint', "nux://print?text=" . urlencode($content));
            }
            $ui->assign('content', $content);
        } else {
            $id = _post('id');
            if (empty($id)) {
                $id = $routes['2'];
            }
            $d = Package::asPaid(ORM::for_table('tbl_transactions')->where('id', $id)->find_one());
            $ui->assign('in', $d);
            $ui->assign('date', Lang::dateAndTimeFormat($d['recharged_on'], $d['recharged_time']));
        }
        run_hook('print_invoice'); #HOOK
        $ui->display('admin/plan/invoice-print.tpl');
        break;

    case 'edit':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $id = $routes['2'];
        $d = ORM::for_table('tbl_user_recharges')->find_one($id);
        if ($d) {
            $ui->assign('d', $d);
            $p = ORM::for_table('tbl_plans')->find_one($d['plan_id']);
            if (in_array($admin['user_type'], array('SuperAdmin', 'Admin'))) {
                $ps = ORM::for_table('tbl_plans')
                    ->where('type', $d['type'])
                    ->find_many();
            } else {
                $ps = ORM::for_table('tbl_plans')
                    ->where("enabled", 1)
                    ->where('type', $d['type'])
                    ->find_many();
            }
            $ui->assign('p', $ps);
            // the plans by the router they are on, for the form: a plan belongs to one router, so changing the router is choosing a
            // plan there. The recharge's own router first, with its plan (which may have been moved to another router since)
            $here = Package::placeOf($p, $d);
            $enabledRouters = [];
            foreach (ORM::for_table('tbl_routers')->order_by_asc('name')->find_many() as $r) {
                $enabledRouters[(string) $r['name']] = (int) $r['enabled'] === 1;
            }
            $byRouter = [$here => []];
            $asOption = function ($x) use ($d) {
                return ['id' => (int) $x['id'], 'name' => (string) $x['name_plan'], 'price' => Lang::moneyFormat($x['price']), 'off' => (int) $x['enabled'] !== 1,
                    'postpaid' => $x['prepaid'] !== 'yes', 'now' => (int) $x['id'] === (int) $d['plan_id']];
            };
            if ($p && Package::placeOf($p) !== $here) {
                $byRouter[$here][] = $asOption($p);
            }
            foreach ($ps as $x) {
                $byRouter[Package::placeOf($x)][] = $asOption($x);
            }
            foreach ($enabledRouters as $name => $on) {
                $byRouter[$name] = $byRouter[$name] ?? [];
            }
            $places = [];
            foreach ($byRouter as $name => $list) {
                $name = (string) $name;
                $places[] = ['name' => $name, 'label' => $name === 'radius' ? 'RADIUS' : $name, 'plans' => $list, 'here' => $name === $here,
                    'off' => isset($enabledRouters[$name]) && !$enabledRouters[$name], 'missing' => $name !== 'radius' && !isset($enabledRouters[$name])];
            }
            // what was entered before a refused save, once
            $kept = $_SESSION['plan_edit_kept'] ?? null;
            unset($_SESSION['plan_edit_kept']);
            $ui->assign('v', is_array($kept) && (int) $kept['id'] === (int) $d['id'] ? $kept
                : ['router' => $here, 'plan' => (int) $d['plan_id'], 'expiration' => $d['expiration'], 'time' => $d['time']]);
            $ui->assign('places', $places);
            $ui->assign('places_json', json_encode($places, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE));
            $ui->assign('c', (int) $d['customer_id'] === 0 ? Package::voucherCustomer($d) : ORM::for_table('tbl_customers')->find_one($d['customer_id']));
            $ui->assign('add_plan', ['Hotspot' => 'services/add', 'PPPOE' => 'services/pppoe-add', 'VPN' => 'services/vpn-add'][$d['type']] ?? '');
            $ui->assign('is_live', $d['status'] == 'on' && strtotime($d['expiration'] . ' ' . $d['time']) > time());
            $ui->assign('_system_menu', 'plan');
            run_hook('view_edit_customer_plan'); #HOOK
            $ui->assign('_title', Lang::T('Edit Plan'));
            $ui->display('admin/plan/edit.tpl');
        } else {
            r2(getUrl('plan/list'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'delete':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $id = $routes['2'];
        $d = ORM::for_table('tbl_user_recharges')->find_one($id);
        if ($d) {
            run_hook('delete_customer_active_plan'); #HOOK
            $rmKey = 'rm_pending_' . (int) $d['id'];
            // the customer's credential lock (the one Sync and a password change take) is held from the pending mark until the recharge
            // is gone: nothing can send the access back in between. Released when the request ends, whatever path it takes
            if (!Package::passwordLock((int) $d['customer_id'], true, 10)) {
                r2(getUrl('plan/list'), 'e', Lang::T('The customer is being changed by another request right now. Try again in a moment.'));
            }
            $lockCid = (int) $d['customer_id'];
            register_shutdown_function(function () use ($lockCid) {
                Package::passwordLock($lockCid, false);
            });
            // read again under the lock: a recharge deleted, or moved to another customer, since it was first read is not removed
            // from what was read then. Its plan and customer as they are now are what the device is sent
            $d = ORM::for_table('tbl_user_recharges')->find_one($id);
            if (!$d || (int) $d['customer_id'] !== $lockCid) {
                r2(getUrl('plan/list'), 'e', Lang::T('This plan was changed meanwhile. Open the list again.'));
            }
            $p = ORM::for_table('tbl_plans')->find_one($d['plan_id']);
            // a voucher-only recharge (customer ID 0) has no customer row: its account is the voucher code, as Sync sends it.
            // Read straight from the table, not through User::_info(), which takes ID 0 as "the customer signed in to this browser"
            $c = (int) $d['customer_id'] === 0 ? Package::voucherCustomer($d) : ORM::for_table('tbl_customers')->find_one($d['customer_id']);
            $dvc = Package::getDevice($p);
            // (a recharge whose plan no longer exists has no device to take it off, as the customer delete does: only the row goes)
            if ($_app_stage != 'Demo' && $p) {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    // marked as being removed before the device is touched: Sync and a password change do not send the access back
                    // while it is taken off. Not recorded (or not readable back): nothing is removed
                    try {
                        if (!ORM::for_table('tbl_appconfig')->where('setting', $rmKey)->find_one()) {
                            $mk = ORM::for_table('tbl_appconfig')->create();
                            $mk->setting = $rmKey;
                            $mk->value = (string) time();
                            $mk->save();
                        }
                        $marked = (bool) ORM::for_table('tbl_appconfig')->where('setting', $rmKey)->find_one();
                    } catch (Throwable $e) {
                        $marked = false;
                    }
                    if (!$marked) {
                        r2(getUrl('plan/list'), 'e', Lang::T('The plan was not deleted: its removal could not be recorded. Try again.'));
                    }
                    $partial = null;
                    try {
                        // the account is on the router this recharge was made for (a plan moved since names another), and a
                        // username change still waiting for that device is sent first, so the removal finds the account that has
                        // access (a refused rename throws: nothing is deleted), as the customer's own deactivation does
                        $rp = Package::onRechargeRouter($p, $d);
                        if ((int) $d['customer_id'] > 0) {
                            Package::replayPendingRenames($rp, (int) $d['customer_id']);
                        }
                        $r = (new $p['device'])->remove_customer($c, $rp);
                        if (is_string($r) && $r !== '') {
                            $partial = $r; // MikrotikPppoe returns what it could not finish
                        }
                    } catch (Exception $e) {
                        // code 207: done on the router except a later step it refused: logged, and the action stands
                        if ($e->getCode() !== 207) {
                            throw $e;
                        }
                        $partial = $e->getMessage();
                    }
                    if ($partial !== null) {
                        // the access may still be usable (a static address not blocked, a fixed IP not cleared) and nothing else retries
                        // a deleted recharge: it is kept, so the removal can be tried again
                        try {
                            _log('[' . $c['username'] . '] remove incomplete, recharge kept: ' . $partial, 'Router');
                        } catch (Throwable $ignored) {
                        }
                        // the pending mark stays (written above): Sync does not send its access back meanwhile
                        r2(getUrl('plan/list'), 'w', Lang::T('The router did not finish taking the access off, so the plan was not deleted') . ': ' . htmlspecialchars($partial, ENT_QUOTES));
                    }
                } else {
                    // live mode: the access cannot be taken off without the driver, so nothing is deleted (the recharge is kept for
                    // an admin to delete again once the device is there)
                    r2(getUrl('plan/list'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $p['device'], ENT_QUOTES) . '. ' . Lang::T('The plan was not deleted.'));
                }
            }
            // the mark goes only once the recharge is gone (a failed delete throws and keeps it)
            if ($d->delete() === false) {
                r2(getUrl('plan/list'), 'e', Lang::T('The access was taken off, but the plan could not be deleted. Try again.'));
            }
            ORM::for_table('tbl_appconfig')->where('setting', $rmKey)->delete_many();
            Package::passwordLock((int) $d['customer_id'], false);
            _log('[' . $admin['username'] . ']: ' . 'Delete Plan for Customer ' . $c['username'] . '  [' . $in['plan_name'] . '][' . Lang::moneyFormat($in['price']) . ']', $admin['user_type'], $admin['id']);
            r2(getUrl('plan/list'), 's', Lang::T('Data Deleted Successfully'));
        }
        break;

    case 'disconnect':
        // ends an active plan's session on its router now (answered in JSON for the list's button); the plan stays as it is, so
        // the customer or voucher can sign in again at once
        $say = function ($ok, $msg) {
            header('Content-Type: application/json');
            die(json_encode(['ok' => $ok, 'message' => $msg]));
        };
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            $say(false, Lang::T('You do not have permission to access this page'));
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::check(_post('csrf_token'))) {
            $say(false, Lang::T('Invalid or Expired CSRF Token') . '. ' . Lang::T('Refresh the page and try again.'));
        }
        $d = ORM::for_table('tbl_user_recharges')->find_one((int) _post('id'));
        if (!$d || $d['status'] !== 'on') {
            $say(false, Lang::T('This plan is not active.'));
        }
        $p = ORM::for_table('tbl_plans')->find_one($d['plan_id']);
        $c = (int) $d['customer_id'] === 0 ? Package::voucherCustomer($d) : ORM::for_table('tbl_customers')->find_one($d['customer_id']);
        if (!$p || !$c) {
            $say(false, Lang::T('Data Not Found'));
        }
        if ($_app_stage == 'Demo') {
            $say(false, Lang::T('Disabled in demo mode'));
        }
        $dvc = Package::getDevice($p);
        if (!file_exists($dvc)) {
            $say(false, Lang::T('Devices Not Found') . ': ' . (string) $p['device']);
        }
        require_once $dvc;
        $device = new $p['device'];
        $who = (string) $c['username'];
        try {
            if (method_exists($device, 'disconnectCustomer')) {
                // RADIUS: a Disconnect-Request to the router the open session is on; its reply says whether the router ended it
                $replies = (array) $device->disconnectCustomer($p['device'] === 'Radius' ? RadiusAccount::now($c, $p['type']) : $who);
                if (!$replies) {
                    $say(false, $who . ': ' . Lang::T('no open RADIUS session was found, so there is nothing to disconnect.'));
                }
                // one reply per open session: each must be ended (radclient prints "Expected Disconnect-ACK got Disconnect-NAK" for a
                // refusal: only a received ACK counts)
                $failed = array_values(array_filter($replies, function ($one) {
                    return strpos((string) $one, 'Received Disconnect-ACK') === false;
                }));
                if ($failed) {
                    $all = implode("\n", $failed);
                    $why = preg_match('/Error-Cause = (\S+)/', $all, $m) ? $m[1] : (stripos($all, 'No reply') !== false ? Lang::T('no reply from the router') : Lang::T('no answer'));
                    $partly = count($failed) < count($replies);
                    _log('[' . $admin['username'] . ']: Disconnect of ' . $who . ' was refused for ' . count($failed) . ' of ' . count($replies) . ' sessions: ' . $why, $admin['user_type'], $admin['id']);
                    $say(false, $who . ': ' . ($partly
                        ? sprintf(Lang::T('%d of its %d sessions were not disconnected'), count($failed), count($replies))
                        : Lang::T('the router did not disconnect it')) . ' (' . $why . '). '
                        . Lang::T('Check that the router accepts RADIUS disconnects (/radius incoming set accept=yes) from this server.'));
                }
            } elseif (in_array((string) $p['device'], ['Voucher', 'RadiusRest', 'Dummy'], true) || !method_exists($device, 'disconnect_customer')) {
                // (these have no session of their own to end: their disconnect_customer() does nothing)
                $say(false, Lang::T('This plan\'s device cannot disconnect a session.'));
            } else {
                // a router device (Mikrotik API): the session is removed on the router this recharge is on
                $device->disconnect_customer($c, $d['routers']);
            }
        } catch (Throwable $e) {
            $say(false, $who . ': ' . $e->getMessage());
        }
        _log('[' . $admin['username'] . ']: Disconnected ' . $who . ' [' . $d['namebp'] . ']', $admin['user_type'], $admin['id']);
        $say(true, $who . ': ' . Lang::T('disconnected. They can sign in again at once.'));
        break;

    case 'edit-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }

        $msg = '';
        $id_plan = (int) _post('id_plan');
        $expiration = _post('expiration');
        $time = _post('time');
        $id = (int) _post('id');
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('plan/edit/') . $id, 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
        }

        $d = ORM::for_table('tbl_user_recharges')->find_one($id);
        if (!$d) {
            r2(getUrl('plan/list'), 'e', Lang::T('Data Not Found'));
        }
        // said on the form, which keeps what was entered: nothing was saved
        $refuse = function ($text) use ($id, $isApi) {
            if (empty($isApi)) {
                $_SESSION['plan_edit_kept'] = ['id' => $id, 'router' => _post('router'), 'plan' => (int) _post('id_plan'), 'expiration' => _post('expiration'), 'time' => _post('time')];
            }
            r2(getUrl('plan/edit/') . $id, 'e', $text);
        };

        $customer = (int) $d['customer_id'] === 0 ? Package::voucherCustomer($d) : User::_info($d['customer_id']);
        if (!$customer) {
            $refuse(Lang::T('Customer not found'));
        }
        $oldPlanID = $d['plan_id'];
        $newPlan = ORM::for_table('tbl_plans')->where('id', $id_plan)->find_one();

        if (!$newPlan) {
            $msg .= Lang::T('Plan Not Found') . '<br>';
        } elseif (strcasecmp((string) $newPlan['type'], (string) $d['type']) !== 0) {
            $msg .= Lang::T('Choose a plan of the same type') . ': ' . htmlspecialchars((string) $d['type'], ENT_QUOTES) . '<br>';
        }
        $expiryAt = DateTime::createFromFormat('!Y-m-d H:i:s', $expiration . ' ' . (preg_match('/^\d\d?:\d\d$/', $time) ? $time . ':00' : $time));
        $dateErrors = DateTime::getLastErrors();
        if (!$expiryAt || ($dateErrors && ($dateErrors['warning_count'] || $dateErrors['error_count']))) {
            $msg .= Lang::T('The expiry date or time is not valid') . '<br>';
        } else {
            $time = $expiryAt->format('H:i:s');
        }
        // the router chosen on the form (not sent by an older form or a script: the plan's own router then)
        $toRouter = isset($_POST['router']) ? _post('router') : null;
        // where the recharge is and where the chosen plan is: 'radius' for a RADIUS plan, also when an old row names a router
        $oldPlace = Package::placeOf(ORM::for_table('tbl_plans')->find_one($oldPlanID), $d);
        $newPlace = $newPlan ? Package::placeOf($newPlan) : '';
        // the same plan, on the router it was moved to since this recharge was made
        $followPlan = $newPlan && $toRouter !== null && $oldPlanID == $id_plan && $toRouter !== $oldPlace && $toRouter === $newPlace;
        if ($newPlan && $toRouter !== null && $toRouter !== $newPlace && !($oldPlanID == $id_plan && $toRouter === $oldPlace)) {
            $msg .= Lang::T('That plan is not on the chosen router') . '<br>';
        }

        if ($msg == '') {
            run_hook('edit_customer_plan'); // Hook 

            // whether the recharge had access before this edit (on, and not past its expiry): only then is its old plan given back
            // when the new one is refused. One that was off (or expired) is never provisioned by a rollback
            // the recharge's own expiry before this edit (not the one submitted for the new plan): checked again against the time
            // right before a rollback gives the old access back, so access that ran out meanwhile is not restored
            $oldExpiry = $d['expiration'] . ' ' . $d['time'];
            $oldExpiryAt = strtotime($oldExpiry);
            $oldStatus = (string) $d['status'];
            $oldEntitled = $oldStatus == 'on' && $oldExpiryAt > time();
            $newExpiryAt = strtotime($expiration . ' ' . $time);

            $d->expiration = $expiration;
            $d->time = $time;

            if ($d['status'] == 'off' && $newExpiryAt > time()) {
                $d->status = 'on';
            }

            $p = null;
            $routerMoved = false;
            // the router the recharge's access is on now, read before $d->routers is changed below: the old account is taken off,
            // and given back on a rollback, there (not on whatever router the old plan names now)
            $origTur = ['routers' => (string) $d['routers']];
            if ($newPlace === 'radius') {
                $d->routers = 'radius'; // an old row's router name is not kept
            }
            // another active recharge of this type the customer has on that router (vouchers used without an account share customer 0:
            // there the voucher code tells them apart)
            $otherActive = function ($router) use ($d) {
                // (a RADIUS plan's recharge is on 'radius', whatever router name an old row still has)
                $radiusPlans = 'plan_id IN (SELECT id FROM tbl_plans WHERE is_radius = 1)';
                $o = ORM::for_table('tbl_user_recharges')->where('customer_id', $d['customer_id'])
                    ->where_raw($router === 'radius' ? "(routers = ? OR $radiusPlans)" : "(routers = ? AND NOT $radiusPlans)", [$router])
                    ->where('type', $d['type'])->where('status', 'on')->where_not_equal('id', $d['id']);
                if ((int) $d['customer_id'] === 0) {
                    $o->where('username', $d['username']);
                }
                return $o->find_one();
            };
            $editUnlock = null;
            $editHold = function () use ($d, $id, $refuse, $oldPlanID, $origTur, $oldStatus, $oldExpiry, &$editUnlock, &$customer) {
                // the customer's lock a plan delete holds from its pending mark until the recharge is gone, held from here until
                // the recharge is saved: a delete cannot take the access off between the old access going and the new one being
                // added, and one that ran before this is seen in the recharge read again under it. Released when the request ends
                $editLockCid = (int) $d['customer_id'];
                if (!Package::passwordLock($editLockCid, true, 10)) {
                    $refuse(Lang::T('The customer is being changed by another request right now. Try again in a moment.'));
                }
                // released once: by the explicit release below, or at shutdown when the request ends before it
                $editLockHeld = true;
                $editUnlock = function () use ($editLockCid, &$editLockHeld) {
                    if ($editLockHeld) {
                        $editLockHeld = false;
                        Package::passwordLock($editLockCid, false);
                    }
                };
                register_shutdown_function($editUnlock);
                $turNow = ORM::for_table('tbl_user_recharges')->find_one((int) $d['id']);
                if (!$turNow || (int) $turNow['customer_id'] !== $editLockCid || (string) $turNow['plan_id'] !== (string) $oldPlanID
                    || (string) $turNow['routers'] !== $origTur['routers'] || (string) $turNow['status'] !== $oldStatus
                    || $turNow['expiration'] . ' ' . $turNow['time'] !== $oldExpiry
                    || ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $d['id'])->find_one()) {
                    $editUnlock();
                    r2(getUrl('plan/list'), 'e', Lang::T('This plan was changed meanwhile. Open the list again.'));
                }
                // and the customer: a password or username changed since the first read is the one the device is sent
                $customer = $editLockCid === 0 ? Package::voucherCustomer($turNow) : ORM::for_table('tbl_customers')->find_one($editLockCid);
                if (!$customer) {
                    $refuse(Lang::T('Customer not found'));
                }
            };
            $oldLeft = null; // why the old router's access could not be taken off, when the admin said to move without it
            if ($oldPlanID != $id_plan || $followPlan) {
                $d->plan_id = $newPlan['id'];
                $d->namebp = $newPlan['name_plan'];
                // the new plan's router by its id, taken before the device is called: a rename meanwhile is followed from this
                $newRouterId = Package::routerId($newPlace);
                // the router the recharge is saved with, active or not (provisioning below is only for an active one); a change
                // between plans of the same router keeps the value the recharge has
                if ($newPlace !== $oldPlace) {
                    $d->routers = $newPlace;
                    $routerMoved = true;
                }

                if ($d['status'] == 'on') {
                    // the new plan's driver found and loaded before anything is taken off the old router: a missing one stops here,
                    // with the customer's access left as it was
                    $newDvc = Package::getDevice($newPlan);
                    if ($_app_stage != 'Demo') {
                        if (!file_exists($newDvc)) {
                            $refuse(Lang::T("Devices Not Found"));
                        }
                        require_once $newDvc;
                        if (!class_exists((string) $newPlan['device'])) {
                            $refuse(Lang::T("Devices Not Found"));
                        }
                    }
                    if ($routerMoved && Package::routerOff($newPlan)) {
                        $refuse(Lang::T('That router is disabled (Network, Routers), so the customer was not moved') . ': ' . htmlspecialchars((string) $newPlan['routers'], ENT_QUOTES));
                    }
                    $editHold();
                    // an account the customer already has on the new router (another active recharge of the same kind there): seen
                    // before the old access is taken off, so the customer's access is left as it was
                    $destOther = $routerMoved || $oldStatus !== 'on' ? $otherActive($d['routers']) : null;
                    if ($destOther) {
                        // both would be one account on that router, and the one that ends first would take the other's access away
                        $refuse(Lang::T('This customer already has an active plan of this type on that router, so nothing was changed') . ': ' . htmlspecialchars((string) $destOther['namebp'], ENT_QUOTES));
                    }
                    $p = ORM::for_table('tbl_plans')->find_one($oldPlanID);
                    $dvc = Package::getDevice($p);
                    // the old plan as its device must be given it to reach the account: on the recharge's own router (read above)
                    $p = Package::onRechargeRouter($p, $origTur);
                    if ($_app_stage != 'Demo') {
                        if (file_exists($dvc)) {
                            require_once $dvc;
                            $p['plan_expired'] = 0;
                            $partial = null;
                            try {
                                $r = (new $p['device'])->remove_customer($customer, $p);
                                if ($r === false) {
                                    throw new Exception(Lang::T('The device did not take the access off'));
                                }
                                if (is_string($r) && $r !== '') {
                                    $partial = $r; // MikrotikPppoe returns what it could not finish
                                }
                            } catch (Throwable $e) {
                                // code 207: done on the router except a later step it refused
                                if ($e->getCode() !== 207 && !$routerMoved) {
                                    $refuse(Lang::T('The router did not take the old plan off, so the plan was not changed') . ': ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
                                }
                                $partial = $e->getMessage();
                            }
                            if ($partial !== null) {
                                try {
                                    _log('[' . $customer['username'] . '] remove: ' . $partial, 'Router');
                                } catch (Throwable $ignored) {
                                }
                                if ($routerMoved && _post('old_gone') === 'yes') {
                                    $oldLeft = $partial; // the old router is broken or replaced: moved without it, and said below
                                } elseif ($routerMoved) {
                                    // the access on the old router is not confirmed off (a step is left): the customer is not given the
                                    // new router on top of it, and the recharge keeps pointing at the old one, as the customer delete does
                                    $refuse(Lang::T('The old router did not finish taking the access off, so the plan was not moved') . ': ' . htmlspecialchars($partial, ENT_QUOTES)
                                        . '. ' . Lang::T('If that router is broken or gone, tick Move without the old router and save again.'));
                                }
                            }
                        } else {
                            $refuse(Lang::T("Devices Not Found"));
                        }
                    }

                    $dvc = $newDvc;
                    if ($_app_stage != 'Demo') {
                        // the driver class loaded before anything was taken off (above): not looked for on disk again, so the add
                        // always runs inside the rollback below
                        if (class_exists((string) $newPlan['device'])) {
                            // read again under the customer lock taken above: a recharge removed meanwhile is not given access
                            if (!ORM::for_table('tbl_user_recharges')->find_one((int) $d['id'])) {
                                r2(getUrl('plan/list'), 'e', Lang::T('This plan was changed meanwhile. Open the list again.'));
                            }
                            try {
                                // (a RADIUS device writes the expiry on the account: the one entered here, not a full period from now)
                                Package::withExpiry($newPlan['id'], $expiration . ' ' . $time, function () use ($newPlan, $customer) {
                                    Package::activated((new $newPlan['device'])->add_customer($customer, $newPlan));
                                });
                            } catch (Throwable $e) { // an Error too: the old access is restored the same way
                                // code 207: saved on the router, one later step refused (a fixed IP not cleared): the change stands, so it is
                                // saved here too, and logged for the admins; any other error stops as before
                                if ($e->getCode() !== 207) {
                                    // the old plan's access was taken off above and the recharge is not saved (it still names the old
                                    // plan): the old access is given back. If that fails too, the customer has neither, and Sync (which
                                    // sends the recharge as saved, the old plan) is the way back
                                    if ($p !== null && $_app_stage != 'Demo') {
                                        // moved to another router: the refused (or unanswered) add may have made part of the account
                                        // there. It is taken off the new router first, and the old access is given back only once that
                                        // is confirmed, so the customer is never left with access on both routers
                                        // On the same router the old plan takes the account's place when it is given back; when it is not
                                        // (it had ended) or is another device's, what was made is taken off as well
                                        $giveBack = $oldEntitled && $oldExpiryAt > time() && $oldLeft === null; // (not when the old router never took it off)
                                        if ($routerMoved || !$giveBack || (string) $p['device'] !== (string) $newPlan['device']) {
                                            $left = null;
                                            try {
                                                // made by this attempt (no other active recharge there, seen above): removed outright, not
                                                // moved to an expired profile
                                                $cleanPlan = clone $newPlan;
                                                $cleanPlan['plan_expired'] = 0;
                                                $r = (new $newPlan['device'])->remove_customer($customer, $cleanPlan);
                                                if ($r === false) {
                                                    throw new Exception(Lang::T('The device did not take the access off'));
                                                }
                                                if (is_string($r) && $r !== '') {
                                                    $left = $r;
                                                }
                                            } catch (Throwable $rmErr) {
                                                $left = $rmErr->getMessage();
                                            }
                                            if ($left !== null) {
                                                try {
                                                    _log('[' . $customer['username'] . '] change plan incomplete: the new plan was refused (' . $e->getMessage() . ') and what it may have made on the new router could not be confirmed removed (' . $left . '), so the old access was not restored. Check the new router, then use Sync on the customer.', 'Router');
                                                } catch (Throwable $ignored) {
                                                }
                                                if (!$oldEntitled) {
                                                    $refuse(htmlspecialchars($e->getMessage(), ENT_QUOTES) . '. '
                                                        . Lang::T('It is still ended here, but the router may have part of the account: check it there and remove it, or save again when the router answers.'));
                                                }
                                                $refuse(htmlspecialchars($e->getMessage(), ENT_QUOTES) . '. ' . Lang::T('The account could not be confirmed removed from the new router, so the old plan was not restored: check that router, then use Sync on the customer.'));
                                            }
                                        }
                                        try {
                                            if ($giveBack && $oldExpiryAt > time()) { // (it may have ended while the new router was cleared)
                                                // the old plan as it is now, on the router the access was taken off (the recharge's own)
                                                $restorePlan = ORM::for_table('tbl_plans')->find_one($oldPlanID);
                                                if ($restorePlan) {
                                                    Package::getDevice($restorePlan);
                                                    $restorePlan = Package::onRechargeRouter($restorePlan, $origTur);
                                                }
                                                Package::withExpiry($oldPlanID, date('Y-m-d H:i:s', $oldExpiryAt), function () use ($p, $customer, $restorePlan) {
                                                    Package::activated((new $p['device'])->add_customer($customer, $restorePlan ?: $p));
                                                });
                                            }
                                        } catch (Throwable $restoreErr) {
                                            try {
                                                _log('[' . $customer['username'] . '] change plan incomplete: the new plan was refused (' . $e->getMessage() . ') and the old access could not be restored (' . $restoreErr->getMessage() . '). Use Sync on the customer to send the old plan again.', 'Router');
                                            } catch (Throwable $ignored) {
                                            }
                                            $refuse(htmlspecialchars($e->getMessage(), ENT_QUOTES) . '. ' . Lang::T('The old plan could not be restored on its router either: use Sync on the customer to send it again.'));
                                        }
                                    }
                                    $refuse(Lang::T('The new plan was refused, so nothing was changed') . ': ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
                                }
                                // best effort: a log that cannot be written must not stop the plan change from being saved below
                                try {
                                    _log('[' . $customer['username'] . '] change plan' . ': ' . $e->getMessage(), 'Router');
                                } catch (Throwable $ignored) {
                                }
                                $devicePartial = $e->getMessage(); // reported to the admin below; the customer is not told it is all done
                            }
                        } else {
                            throw new Exception(Lang::T("Devices Not Found"));
                        }
                    }
                }
            } elseif ($d['status'] == 'on' && $newPlan['device'] !== 'Voucher' && $_app_stage != 'Demo' && $newExpiryAt > time()
                && (!$oldEntitled || $newExpiryAt !== $oldExpiryAt)) {
                // the same plan with another expiry. It is sent to the device when the plan had ended (its access was taken off, or is
                // about to be), and when the device keeps the expiry itself (RADIUS; on a MikroTik the cron ends the plan, so there a
                // running plan needs nothing). An expiry moved into the past is left to the cron, which takes the access off
                $dvc = Package::getDevice($newPlan); // first: a legacy plan's device is filled in, which the checks below read
                $sendPlan = Package::onRechargeRouter($newPlan, $origTur);
                if (!$oldEntitled || stripos((string) $newPlan['device'], 'Mikrotik') !== 0) {
                    if (!file_exists($dvc)) {
                        $refuse(Lang::T("Devices Not Found"));
                    }
                    require_once $dvc;
                    if (!class_exists((string) $newPlan['device'])) {
                        $refuse(Lang::T("Devices Not Found"));
                    }
                    if (Package::routerOff($sendPlan)) {
                        $refuse(Lang::T('That router is disabled (Network, Routers), so the plan was not turned on again') . ': ' . htmlspecialchars((string) $sendPlan['routers'], ENT_QUOTES));
                    }
                    $editHold();
                    if ($oldStatus !== 'on') {
                        // the customer may have another plan running there since: this one would take its place on their account
                        $other = $otherActive($d['routers']);
                        if ($other) {
                            $refuse(Lang::T('This customer already has an active plan of this type on that router, so nothing was changed') . ': ' . htmlspecialchars((string) $other['namebp'], ENT_QUOTES));
                        }
                    }
                    try {
                        // its access was taken off when it ended: made again as a renewal does. A running one keeps its account
                        // (and what it has used), which only gets the new expiry
                        Package::withExpiry($newPlan['id'], $expiration . ' ' . $time, function () use ($newPlan, $sendPlan, $customer, $oldStatus, $d) {
                            $device = new $newPlan['device'];
                            if ($oldStatus === 'on' && method_exists($device, 'sync_customer')) {
                                $d->save(); // a sync sends the recharge as it is saved
                                Package::activated($device->sync_customer($customer, $sendPlan));
                            } else {
                                Package::activated($device->add_customer($customer, $sendPlan));
                            }
                        });
                    } catch (Throwable $e) {
                        if ($e->getCode() !== 207 && $oldStatus !== 'on') {
                            // the refused add may have made part of the account: ended again as the cron ends a plan
                            $left = null;
                            try {
                                $r = (new $newPlan['device'])->remove_customer($customer, $sendPlan);
                                if ($r === false) {
                                    throw new Exception(Lang::T('The device did not take the access off'));
                                }
                                if (is_string($r) && $r !== '') {
                                    $left = $r;
                                }
                            } catch (Throwable $rmErr) {
                                $left = $rmErr->getMessage();
                            }
                            if ($left !== null) {
                                try {
                                    _log('[' . $customer['username'] . '] turning the plan on again failed (' . $e->getMessage() . ') and what it may have made on ' . $d['routers'] . ' could not be confirmed removed (' . $left . '). Check the account there.', 'Router');
                                } catch (Throwable $ignored) {
                                }
                                $refuse(Lang::T('The plan could not be turned on again') . ': ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '. '
                                    . Lang::T('It is still ended here, but the router may have part of the account: check it there and remove it, or save again when the router answers.'));
                            }
                            $refuse(Lang::T('The plan could not be turned on again, so nothing was changed') . ': ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
                        }
                        try {
                            _log('[' . $customer['username'] . '] change expiry: ' . $e->getMessage(), 'Router');
                        } catch (Throwable $ignored) {
                        }
                        $devicePartial = $e->getMessage(); // saved; said to the admin below, with Sync to send it again
                    }
                }
            }

            if ($routerMoved && $newPlace !== 'radius' && empty($newRouterId)) {
                // no router had the plan's name when it was read (renamed meanwhile): the plan as it is now says which router it is on
                $freshPlan = ORM::for_table('tbl_plans')->where('id', $id_plan)->find_one();
                if ($freshPlan && Package::routerId($freshPlan['routers'])) {
                    $d->routers = $freshPlan['routers'];
                }
            }
            $planName = $d['namebp'];
            $d->save();
            if ($routerMoved) {
                // the router was renamed while this was saved: the row follows it (by id, see Package)
                Package::followRename('tbl_user_recharges', $d->id(), (string) $newPlan['routers'], (int) $newPlan['id'], $newRouterId ?? null);
            }
            if (isset($editUnlock)) {
                $editUnlock(); // saved: a delete waiting for the customer may go on
            }

            // Send  Notifications (not while a router step is unfinished: the customer is not told the new plan is fully in place)
            if (isset($_POST['notify']) && $_POST['notify'] == true && empty($devicePartial)) {
                $oldPlan = $oldPlanID != $id_plan ? ORM::for_table('tbl_plans')->find_one($oldPlanID) : null;
                if ($routerMoved && ($oldPlanID == $id_plan || ($oldPlan && $oldPlan['name_plan'] === $planName))) {
                    // the same plan at another place: neither a new plan nor more time
                    $notifyMessage = Lang::T('Dear') . ' [[name]], ' . Lang::T('your') . ' ' . $planName . ' '
                        . ((string) $d['routers'] === 'radius' ? Lang::T('has been moved to another connection point') : Lang::T('has been moved to') . ' ' . $d['routers'])
                        . '. ' . Lang::T('It is active until') . ' [[expiry]].';
                } elseif ($oldPlanID != $id_plan) {
                    $oldPlan = ORM::for_table('tbl_plans')->find_one($oldPlanID);
                    $oldPlanName = $oldPlan ? $oldPlan['name_plan'] : 'Old Plan';
                    $notifyMessage = Lang::getNotifText('plan_change_message');
                    if (empty($notifyMessage)) {
                        $notifyMessage = Lang::T('Great news') . ', [[name]]! ' .
                            Lang::T('Your plan has been successfully upgraded from ') . ' [[old_plan]] ' .
                            Lang::T('to') . ' [[new_plan]]. ' .
                            Lang::T('You can now enjoy seamless internet access until') . ' [[expiry]]. ' .
                            Lang::T('Thank you for choosing') . ' [[company]] ' .
                            Lang::T('for your internet needs') . ', ' .
                            Lang::T('Enjoy enhanced features and benefits starting today') . '!';
                    } else {
                        $notifyMessage = Lang::getNotifText('plan_change_message');
                    }
                    $notifyMessage = str_replace('[[old_plan]]', $oldPlanName, $notifyMessage);
                    $notifyMessage = str_replace('[[new_plan]]', $planName, $notifyMessage);
                } else {
                    $notifyMessage = Lang::getNotifText('edit_expiry_message');
                    if (empty($notifyMessage)) {
                        $notifyMessage = Lang::T('Dear') . ' [[name]], ' .
                            Lang::T('your') . ' [[plan]] ' .
                            Lang::T('has been extended! You can now enjoy seamless internet access until') . ' [[expiry]]. ' .
                            Lang::T('Thank you for choosing') . ' [[company]] ' .
                            Lang::T('for your internet needs') . '!';
                    } else {
                        $notifyMessage = Lang::getNotifText('edit_expiry_message');
                    }
                    $notifyMessage = str_replace('[[plan]]', $planName, $notifyMessage);
                }

                $notifyMessage = str_replace('[[company]]', $config['CompanyName'], $notifyMessage);
                $notifyMessage = str_replace('[[name]]', $customer['fullname'], $notifyMessage);
                $notifyMessage = str_replace('[[username]]', $customer['username'], $notifyMessage);
                $notifyMessage = str_replace('[[expiry]]', date('M d, Y h:i:s', strtotime($expiration . ' ' . $time)), $notifyMessage);

                $subject = $planName . ' ' . Lang::T('Expiry Extension Notification');

                $channels = [
                    'sms' => [
                        'enabled' => isset($_POST['sms']),
                        'method' => 'sendSMS',
                        'args' => [$customer['phonenumber'], $notifyMessage]
                    ],
                    'whatsapp' => [
                        'enabled' => isset($_POST['wa']),
                        'method' => 'sendWhatsapp',
                        'args' => [$customer['phonenumber'], $notifyMessage]
                    ],
                    'email' => [
                        'enabled' => isset($_POST['mail']),
                        'method' => 'Message::sendEmail',
                        'args' => [$customer['email'], $subject, $notifyMessage, $d['email']]
                    ],
                    'inbox' => [
                        'enabled' => isset($_POST['inbox']),
                        'method' => 'Message::addToInbox',
                        'args' => [$customer['id'], $subject, $notifyMessage, 'Admin']
                    ],
                    'push' => [
                        'enabled' => isset($_POST['push']),
                        'method' => 'Message::sendPush',
                        'args' => [$customer['id'], $subject, $notifyMessage]
                    ],
                ];

                foreach ($channels as $channel => $message) {
                    if ($message['enabled']) {
                        try {
                            call_user_func_array($message['method'], $message['args']);
                            _log("Notification sent to {$customer['username']} via: " . implode(', ', array_keys(array_filter($channels, fn($c) => $c['enabled']))));
                        } catch (Exception $e) {
                            _log("Failed to send notify message via $channel: " . $e->getMessage());
                        }
                    }
                }
            }

            $price = isset($p['price']) ? Lang::moneyFormat($p['price']) : '';
            _log('[' . $admin['username'] . ']: Edit Plan for Customer ' . $d['username'] . ' to [' . $d['namebp'] . "][$price]"
                . ($routerMoved ? ', router ' . $origTur['routers'] . ' to ' . $d['routers'] : ''), $admin['user_type'], $admin['id']);
            if ($oldLeft !== null) {
                r2(getUrl('plan/list'), 'w', Lang::T('The customer was moved, but the old router still has the account') . ' (' . htmlspecialchars($origTur['routers'] . ': ' . $oldLeft, ENT_QUOTES) . '). '
                    . Lang::T('If that router is used again, remove the account from it.'));
            }
            if (!empty($devicePartial)) {
                r2(getUrl('plan/list'), 'w', Lang::T('Data Updated, but the router update is incomplete') . ': ' . htmlspecialchars($devicePartial, ENT_QUOTES) . '. ' . Lang::T('Use Sync to send it again.'));
            }
            r2(getUrl('plan/list'), 's', Lang::T('Data Updated Successfully'));
        } else {
            $refuse($msg);
        }
        break;

    case 'voucher':
        $ui->assign('_title', Lang::T('Voucher Cards'));
        $search = _req('search');
        $router = _req('router');
        $customer = _req('customer');
        $plan = _req('plan');
        $status = _req('status');
        $batch_name = _req('batch_name');
        // made: the vouchers one Add Vouchers form created (voucher-post records their ids for a day under the form's hash)
        $made = _req('made');
        $madeIds = $voucherFormIds($made) ?? [];
        // a form still being handled: no record yet while the request creating it holds the form's claim (voucher-post's
        // phpnuxbill_voucher_<hash> lock). Shown as pending, not as gone; once it resolves the same link shows its vouchers
        $madePending = false;
        if ($made !== '' && empty($madeIds) && preg_match('/^[0-9a-f]{40}$/', $made)) {
            if (ORM::for_table('tbl_appconfig')->where('setting', 'voucher_form_' . $made)->find_one()) {
                // written since the first read (the form finished meanwhile): its vouchers are shown
                $madeIds = $voucherFormIds($made) ?? [];
            } else {
                try {
                    $madePending = ORM::getDb()->query('SELECT IS_USED_LOCK(' . ORM::getDb()->quote('phpnuxbill_voucher_' . $made) . ')')->fetchColumn() !== null;
                } catch (Throwable $e) {
                    $madePending = false;
                }
                if (!$madePending) {
                    // the claim is not held (any more): the form may have written its record and let go between the read above
                    // and the lock check, so the record is read once more before the batch is said to be unavailable
                    $madeIds = $voucherFormIds($made) ?? [];
                }
            }
        }
        // a batch link whose record is gone (kept a day) or never existed: say so, rather than showing every voucher as if it
        // were that batch. Only a request without made= shows the whole list.
        $madeGone = $made !== '' && empty($madeIds) && !$madePending;
        if ($madePending) {
            // (no list entry of its own: said as the page's notice)
            $ui->assign('notify', Lang::T('These vouchers are still being created. Wait a minute and look for them in this list before sending the form again.'));
            $ui->assign('notify_t', 'w');
        }
        $madeReq = ($madeGone || $madePending) ? $made : ''; // the batch asked for, kept for the search form while it is unavailable
        if (empty($madeIds)) {
            $made = '';
        }
        $ui->assign('made', $made);
        $ui->assign('made_gone', $madeGone);
        $ui->assign('made_pending', $madePending);
        // Print for exactly that batch (named or not): print-voucher checks the same access as the usual print
        $ui->assign('made_print', $made !== '' ? getUrl('plan/print-voucher&made=' . $made) : '');
        $ui->assign('made_req', $madeReq);

        $ui->assign('batch_name', $batch_name);
        $ui->assign('router', $router);
        $ui->assign('customer', $customer);
        $ui->assign('status', $status);
        $ui->assign('plan', $plan);
        $ui->assign('_system_menu', 'cards');

        $query = ORM::for_table('tbl_plans')
            ->inner_join('tbl_voucher', ['tbl_plans.id', '=', 'tbl_voucher.id_plan']);

        if (!empty($router)) {
            $query->where('tbl_voucher.routers', $router);
        }

        if ($status == '1' || $status == '0') {
            $query->where('tbl_voucher.status', $status);
        }

        if (!empty($plan)) {
            $query->where('tbl_voucher.id_plan', $plan);
        }

        if (!empty($customer)) {
            $query->where('tbl_voucher.user', $customer);
        }

        if (!empty($batch_name)) {
            $query->where('tbl_voucher.batch_name', $batch_name);
        }

        if (!empty($madeIds)) {
            $query->where_in('tbl_voucher.id', $madeIds);
        } elseif ($madeGone || $madePending) {
            $query->where_raw('1 = 0');
        }

        // only a size the page offers (the list's own choices): any other cookie value is dropped, not saved or used as a page size,
        // and a saved setting that is not one of them is not used as the fallback either (the default, 10, is)
        $perPageChoices = ['10', '25', '50', '100', '200', '500', '1000'];
        if (isset($_COOKIE['voucher_per_page']) && !in_array((string) $_COOKIE['voucher_per_page'], $perPageChoices, true)) {
            unset($_COOKIE['voucher_per_page']);
        }
        $configPerPage = in_array((string) ($config['voucher_per_page'] ?? ''), $perPageChoices, true) ? (string) $config['voucher_per_page'] : '';
        if (!empty($_COOKIE['voucher_per_page']) && $_COOKIE['voucher_per_page'] != $configPerPage) {
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'voucher_per_page')->find_one();
            if ($d) {
                $d->value = $_COOKIE['voucher_per_page'];
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'voucher_per_page';
                $d->value = $_COOKIE['voucher_per_page'];
                $d->save();
            }
        }
        if ($configPerPage !== '' && empty($_COOKIE['voucher_per_page'])) {
            $_COOKIE['voucher_per_page'] = $configPerPage;
            setcookie('voucher_per_page', $configPerPage, time() + (86400 * 30), "/");
        }

        $ui->assign('cookie', $_COOKIE['voucher_per_page'] ?? '10');

        $per_page = !empty($_COOKIE['voucher_per_page']) ? $_COOKIE['voucher_per_page'] : ($configPerPage !== '' ? $configPerPage : '10');

        $append_url = "&search=" . urlencode($search) . "&router=" . urlencode($router) . "&customer=" . urlencode($customer) . "&plan=" . urlencode($plan) . "&status=" . urlencode($status) . "&batch_name=" . urlencode($batch_name) . ($made !== '' ? "&made=$made" : '');

        // option customers
        $ui->assign('customers', ORM::for_table('tbl_voucher')->distinct()->select("user")->whereNotEqual("user", '0')->findArray());
        // option plans
        $plns = ORM::for_table('tbl_voucher')->distinct()->select("id_plan")->findArray();
        if (count($plns) > 0) {
            $ui->assign('plans', ORM::for_table('tbl_plans')->selects(["id", 'name_plan'])->where_in('id', array_column($plns, 'id_plan'))->findArray());
        } else {
            $ui->assign('plans', []);
        }
        $ui->assign('routers', array_column(ORM::for_table('tbl_voucher')->distinct()->select("routers")->findArray(), 'routers'));

        if ($search != '') {
            if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
                $query->where_like('tbl_voucher.code', "%$search%");
            } else if ($admin['user_type'] == 'Agent') {
                $sales = [];
                $sls = ORM::for_table('tbl_users')->select('id')->where('root', $admin['id'])->findArray();
                foreach ($sls as $s) {
                    $sales[] = $s['id'];
                }
                $sales[] = $admin['id'];
                $query->where_in('generated_by', $sales)
                    ->where_like('tbl_voucher.code', "%$search%");
            }
        } else {
            if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            } else if ($admin['user_type'] == 'Agent') {
                $sales = [];
                $sls = ORM::for_table('tbl_users')->select('id')->where('root', $admin['id'])->findArray();
                foreach ($sls as $s) {
                    $sales[] = $s['id'];
                }
                $sales[] = $admin['id'];
                $query->where_in('generated_by', $sales);
            }
        }
        $d = Paginator::findMany($query, ["search" => $search], $per_page, $append_url);
        // extract admin
        $admins = [];
        foreach ($d as $k) {
            if (!empty($k['generated_by'])) {
                $admins[] = $k['generated_by'];
            }
        }
        if (count($admins) > 0) {
            $adms = ORM::for_table('tbl_users')->where_in('id', $admins)->find_many();
            unset($admins);
            foreach ($adms as $adm) {
                $tipe = $adm['user_type'];
                if ($tipe == 'Sales') {
                    $tipe = ' [S]';
                } else if ($tipe == 'Agent') {
                    $tipe = ' [A]';
                } else {
                    $tipe == '';
                }
                $admins[$adm['id']] = $adm['fullname'] . $tipe;
            }
        }

        $batches = ORM::for_table('tbl_voucher')
            ->select('batch_name')
            ->select('created_at')
            ->distinct()
            ->where_not_equal('batch_name', '')
            ->order_by_desc('created_at')
            ->find_many();
        $ui->assign('batches', $batches);
        $ui->assign('admins', $admins);
        $ui->assign('d', $d);
        $ui->assign('search', $search);
        $ui->assign('page', $page);
        run_hook('view_list_voucher'); #HOOK
        $ui->display('admin/voucher/list.tpl');
        break;

    case 'add-voucher':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $ui->assign('_title', Lang::T('Add Vouchers'));
        // (every customer was read here for a 'c' the voucher form never used: on a large site that ran out of memory)
        $p = ORM::for_table('tbl_plans')->where('enabled', '1')->find_many();
        $ui->assign('p', $p);
        $r = ORM::for_table('tbl_routers')->where('enabled', '1')->find_many();
        $ui->assign('r', $r);
        $ui->assign('csrf_token', Csrf::generateAndStoreToken());
        $ui->assign('voucher_max', $voucherMax);
        run_hook('view_add_voucher'); #HOOK
        $ui->display('admin/voucher/add.tpl');
        break;

    case 'remove-voucher':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $time3months = strtotime('-3 months');
        $d = ORM::for_table('tbl_voucher')->where_equal('status', '1')
            ->where_raw("UNIX_TIMESTAMP(used_date) < $time3months")
            ->findMany();
        if ($d) {
            $jml = 0;
            foreach ($d as $v) {
                if (!ORM::for_table('tbl_user_recharges')->where_equal("method", 'Voucher - ' . $v['code'])->findOne()) {
                    $v->delete();
                    $jml++;
                }
            }
            r2(getUrl('plan/voucher'), 's', "$jml " . Lang::T('Data Deleted Successfully'));
        }
    case 'print-voucher':
        $from_id = _post('from_id');
        $planid = _post('planid');
        $pagebreak = _post('pagebreak');
        $limit = _post('limit');
        $vpl = _post('vpl');
        $batch = _post('batch');
        $group = _post('group');
        $selected_datetime = _post('selected_datetime');

        if (empty($vpl))
            $vpl = 3;
        if ($pagebreak < 1)
            $pagebreak = 12;
        // whether the form gave a limit of its own (a batch print below keeps it, even one smaller than the batch)
        $limitSent = (int) $limit >= 1;
        if ($limit < 1)
            $limit = $pagebreak * 2;
        if (empty($from_id))
            $from_id = 0;

        $v = ORM::for_table('tbl_plans')
            ->left_outer_join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
            ->where('tbl_voucher.status', '0');

        $vc = ORM::for_table('tbl_plans')
            ->left_outer_join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
            ->where('tbl_voucher.status', '0');

        if ($planid > 0) {
            $v = $v->where('tbl_plans.id', $planid);
            $vc = $vc->where('tbl_plans.id', $planid);
        }

        if ($from_id > 0) {
            $v = $v->where_gt('tbl_voucher.id', $from_id);
            $vc = $vc->where_gt('tbl_voucher.id', $from_id);
        }

        // made: exactly the vouchers one Add Vouchers form created (named or not), from its record. Read only; the access check
        // below (an Agent or Sales sees only their own and their team's codes) applies as to any print
        $printMade = _req('made');
        if ($printMade !== '') {
            $printIds = $voucherFormIds($printMade);
            if ($printIds) {
                $v = $v->where_in('tbl_voucher.id', $printIds);
                $vc = $vc->where_in('tbl_voucher.id', $printIds);
                // the whole batch when no limit was given; a limit the form sent is kept as it is
                if (!$limitSent) {
                    $limit = count($printIds);
                }
            } else {
                $v = $v->where_raw('1 = 0');
                $vc = $vc->where_raw('1 = 0');
            }
        }

        if (!empty($group)) {
            if ($group == 'datetime' && !empty($selected_datetime)) {
                $timestamp = strtotime($selected_datetime);
                if ($timestamp === false) {
                    throw new Exception("Invalid date format provided.");
                }
                $dateFilter = date('Y-m-d', $timestamp);
                $v = $v->where_raw("DATE(tbl_voucher.created_at) = ?", [$dateFilter]);
                $vc = $vc->where_raw("DATE(tbl_voucher.created_at) = ?", [$dateFilter]);
            } elseif ($group == 'batch' && !empty($batch)) {
                switch ($batch) {
                    case 'all':
                        $v = $v->where_not_equal('tbl_voucher.batch_name', '');
                        $vc = $vc->where_not_equal('tbl_voucher.batch_name', '');
                        break;
                    default:
                        $v = $v->where('tbl_voucher.batch_name', $batch);
                        $vc = $vc->where('tbl_voucher.batch_name', $batch);
                        break;
                }
            }
        }

        // Limit only to main query
        $v = $v->limit($limit);

        // Admin vs non-admin check
        if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            $v = $v->find_many();
            $vc = $vc->count();
        } else {
            $sales = [$admin['id']];
            $sls = ORM::for_table('tbl_users')->select('id')->where('root', $admin['id'])->findArray();
            foreach ($sls as $s) {
                $sales[] = $s['id'];
            }
            $v = $v->where_in('generated_by', $sales)->find_many();
            $vc = $vc->where_in('generated_by', $sales)->count();
        }

        // Voucher template and data
        $template = file_get_contents("pages/Voucher.html");
        $template = str_replace('[[company_name]]', $config['CompanyName'], $template);

        $voucher = [];
        $n = 1;
        foreach ($v as $vs) {
            $temp = $template;
            $temp = str_replace('[[qrcode]]', '<img src="' . htmlspecialchars(APP_URL . '/qrcode/?data=' . rawurlencode($vs['code']), ENT_QUOTES) . '" alt="">', $temp);
            $temp = str_replace('[[price]]', Lang::moneyFormat($vs['price']), $temp);
            $temp = str_replace('[[voucher_code]]', $vs['code'], $temp);
            $temp = str_replace('[[plan]]', $vs['name_plan'], $temp);
            $temp = str_replace('[[counter]]', $n, $temp);
            $voucher[] = $temp;
            $n++;
        }

        // Additional data for the view
        $plans = ORM::for_table('tbl_plans')->find_many();

        $createdate = ORM::for_table('tbl_voucher')
            ->select_expr(
                "CASE WHEN DATE(created_at) = CURDATE() THEN 'Today' ELSE DATE(created_at) END",
                'created_datetime'
            )
            ->select_expr('COUNT(*)', 'voucher_count')
            ->group_by('created_datetime')
            ->order_by_desc('created_datetime')
            ->find_array();

        $batches = ORM::for_table('tbl_voucher')
            ->select('batch_name')
            ->select('created_at')
            ->distinct()
            ->where_not_equal('batch_name', '')
            ->order_by_desc('created_at')
            ->find_many();

        $ui->assign('_title', Lang::T('Hotspot Voucher'));
        $ui->assign('from_id', $from_id);
        $ui->assign('vpl', $vpl);
        $ui->assign('pagebreak', $pagebreak);
        $ui->assign('plans', $plans);
        $ui->assign('limit', $limit);
        $ui->assign('planid', $planid);
        $ui->assign('createdate', $createdate);
        $ui->assign('voucher', $voucher);
        $ui->assign('vc', $vc);
        $ui->assign('selected_datetime', $selected_datetime);
        $ui->assign('batches', $batches);
        $ui->assign('selected_batch', $batch);
        $ui->assign('made', (string) $printMade); // the batch printed, kept by the page's form
        $ui->assign('group', $group);
        $ui->assign('jml', 0);

        run_hook('view_print_voucher'); #HOOK
        $ui->display('admin/print/voucher.tpl');
        break;
    case 'voucher-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('plan/add-voucher/'), 'e', 'You cannot perform this action in demo mode');
        }

        $type = _post('type');
        $plan = _post('plan');
        $voucher_format = _post('voucher_format');
        $prefix = _post('prefix');
        $server = _post('server');
        $numbervoucher = _post('numbervoucher');
        $lengthcode = _post('lengthcode');
        $printNow = _post('print_now', 'no');
        $voucherPerPage = _post('voucher_per_page', '36');
        $batch_name = _post('batch_name', '');

        if (!Csrf::check(_post('csrf_token'))) {
            // A form sent again after its CSRF token expired, whose batch this session already made: show that batch. This only
            // reads (nothing is created or changed), and needs the form's token, which only this session was given and which
            // names a batch that is recorded as finished; every other request with a bad CSRF token is refused as before.
            $replayToken = (string) _post('svoucher');
            $replayHash = $replayToken !== '' ? substr(hash('sha256', $replayToken), 0, 40) : '';
            // the session's proof that it completed this form (voucher_forms_done, kept as long as the batch record) counts as well
            // as the issued token, which App::getToken() prunes after an hour. Only to find a batch already made: never to write
            $replayDone = $replayHash !== '' && (int) ($_SESSION['voucher_forms_done'][$replayHash] ?? 0) >= time() - 86400;
            if ($replayToken !== '' && (isset($_SESSION['app_tokens'][$replayToken]) || $replayDone)) {
                if ($voucherFormIds($replayHash)) {
                    r2(getUrl('plan/voucher&made=' . $replayHash), 'w',
                        Lang::T('These vouchers were created already, the form was sent twice. They are in this list.'));
                }
            }
            r2(getUrl('plan/add-voucher/'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
        }
        // the form's one-time token: a batch is created once. Sent again (the answer to a large batch was lost, a reload of the
        // page), it goes to the batch already made instead of making a second one
        $svoucher = (string) _post('svoucher');
        // a form without its token is refused before anything else: it would skip the claim below, the check that the token was
        // given out by this session, and the record of the finished form. (A token this session never gave out is refused below,
        // once a batch already made for it has been looked for.)
        if ($svoucher === '') {
            r2(getUrl('plan/add-voucher/'), 'e', Lang::T('This form has expired. Open it again to create the vouchers.'));
        }
        $made = App::getTokenValue($svoucher);
        $claim = null;
        // a form whose batch was saved is recorded in the database, in the same transaction as its vouchers: the record cannot
        // be lost the way a session value can (a session store that does not lock lets another request's older copy replace it)
        // (the hash also names the form in the list's address, so a repeat shows exactly the vouchers this form made)
        $formHash = substr(hash('sha256', $svoucher), 0, 40);
        $formKey = 'voucher_form_' . $formHash;
        if (empty($made) && $svoucher !== '') {
            // claimed for this request with a database lock, so it holds whatever stores the sessions: the same form sent again
            // while this one is still creating its batch is answered as a repeat, not given a second batch. Released once the
            // batch is saved, and by the database when the request ends in any other way.
            $claim = 'phpnuxbill_voucher_' . substr(hash('sha256', $svoucher), 0, 40);
            try {
                $lock = ORM::getDb()->query('SELECT GET_LOCK(' . ORM::getDb()->quote($claim) . ', 0)')->fetchColumn();
                // 1: claimed, 0: another request holds it; NULL (or no row) is an error, not a contention
                if ($lock === null || $lock === false) {
                    throw new Exception('GET_LOCK returned NULL');
                }
                $got = (int) $lock === 1;
            } catch (Throwable $e) {
                // no claim to be had: nothing else is sure to keep two sends of this form apart (a session store may not lock),
                // so no batch is made rather than perhaps two
                r2(getUrl('plan/add-voucher/'), 'e', Lang::T('The vouchers could not be created now. Try again in a moment.'));
            }
            if ($got) {
                // let go on every way out, whatever ends the request (a refused form, an error): explicitly, not left to the
                // connection closing, which a persistent connection never does. Released twice is harmless (the second does nothing)
                register_shutdown_function(function () use ($claim) {
                    try {
                        ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($claim) . ')');
                    } catch (Throwable $e) {
                    }
                });
            }
            if (!$got) {
                // the same form is being handled right now: its batch is not made yet, and may still fail
                // by the form's hash, named or not: the list says it is pending until this form's record is written, then shows it
                r2(getUrl('plan/voucher&made=' . $formHash), 'w',
                    Lang::T('These vouchers are still being created. Wait a minute and look for them in this list before sending the form again.'));
            }
            // with the claim held, the record is the answer: a request that finished this form wrote it before letting go
            $rec = ORM::for_table('tbl_appconfig')->where('setting', $formKey)->find_one();
            if ($rec) {
                $made = json_decode((string) $rec['value'], true) ?: ['batch' => ''];
            }
        }
        if (!empty($made)) {
            // a router renamed while that batch was written: following the rename is done again here (it is idempotent, and
            // touches only codes still under a name no router has), in case the first request's follow failed
            $rec = $rec ?? ORM::for_table('tbl_appconfig')->where('setting', $formKey)->find_one();
            $saved = $rec ? json_decode((string) $rec['value'], true) : null;
            // the record is kept a day, as the voucher list reads it: an older one is not announced, nor acted on
            $savedFresh = is_array($saved) && time() - (int) ($saved['at'] ?? 0) <= 86400;
            // and the replay writes only for a form this session was given (the same check as for a new batch, below)
            $sessionIssued = $svoucher !== '' && isset($_SESSION['app_tokens'][$svoucher]);
            if ($savedFresh && $sessionIssued && !empty($saved['ids']) && !empty($saved['rid'])) {
                // best effort: the batch is saved and is shown whatever this does (never made again)
                try {
                    Package::followRename('tbl_voucher', $saved['ids'], (string) ($saved['server'] ?? ''), (int) ($saved['plan'] ?? 0), (int) $saved['rid']);
                } catch (Throwable $e) {
                    try {
                        _log('Voucher batch ' . $formHash . ': router rename not followed: ' . $e->getMessage(), 'Voucher');
                    } catch (Throwable $ignored) {
                    }
                }
            }
            if (!is_array($saved) || empty($saved['ids']) || !$savedFresh) {
                // marked finished but no usable record of the batch: never made again for this token, and not reported as shown
                r2(getUrl('plan/voucher&made=' . $formHash), 'w',
                    Lang::T('The link to that batch of vouchers is no longer available. Look for them in the full list.'));
            }
            r2(getUrl('plan/voucher&made=' . $formHash), 'w',
                Lang::T('These vouchers were created already, the form was sent twice. They are in this list.'));
        }
        // the form's token must have been given out by this session, and recently: the record of a finished form is kept a day
        // only, so a much older form sent again (its record removed) would otherwise make its batch a second time
        if ($svoucher !== '') {
            $issued = $_SESSION['app_tokens'][$svoucher] ?? null;
            if ($issued === null || time() - (int) $issued > 86400) {
                r2(getUrl('plan/add-voucher/'), 'e', Lang::T('This form has expired. Open it again to create the vouchers.'));
            }
        }

        $msg = '';
        if (empty($type) || empty($plan) || empty($server) || empty($numbervoucher) || empty($lengthcode)) {
            $msg .= Lang::T('All fields are required') . '<br>';
        }
        if (!Validator::UnsignedNumber($numbervoucher)) {
            $msg .= 'The Number of Vouchers must be a number' . '<br>';
        } elseif ($numbervoucher > $voucherMax) {
            $msg .= Lang::T('You can create at most') . ' ' . $voucherMax . ' ' . Lang::T('vouchers at a time') . '<br>';
        }
        if (!Validator::UnsignedNumber($lengthcode)) {
            $msg .= "The Length Code must be a number<br>";
        } elseif ($lengthcode > 32) {
            $msg .= Lang::T('The Length Code can be 32 at most') . '<br>';
        } elseif ($lengthcode < 4) {
            $msg .= Lang::T('The Length Code must be at least 4') . '<br>';
        } elseif ($voucher_format == 'numbers' && $lengthcode < 6) {
            $msg .= "The Length Code must be more than 6 for numbers<br>";
        }
        // the prefix is printed on vouchers and typed by customers: keep it to letters, digits, - and _
        if ($prefix !== '' && !preg_match('/^[A-Za-z0-9_-]{1,20}$/', $prefix)) {
            $msg .= Lang::T('The prefix can only have letters, numbers, - and _ (20 at most)') . '<br>';
        }
        // the router's own id, read in one statement with the check that the plan is still on the router chosen: the form names the
        // router only, and a rename since the form was opened (or another router given that name) would otherwise put the codes
        // on a router other than the one picked. A rename after this is followed to that same router only (see Package).
        $serverId = null;
        if ($msg == '' && !ORM::for_table('tbl_plans')->find_one($plan)) {
            $msg .= Lang::T('Plan Not Found') . '<br>';
        } elseif ($msg == '' && $server === 'radius') {
            // RADIUS is not a free choice: only a plan that is itself RADIUS-backed can have its codes there
            $pl = ORM::for_table('tbl_plans')->find_one($plan);
            if (!$pl || (int) $pl['is_radius'] !== 1) {
                $msg .= Lang::T('The router or the plan was changed since this form was opened. Open it again to create the vouchers.') . '<br>';
            }
        } elseif ($msg == '' && $server !== 'radius') {
            // a RADIUS-backed plan is never a router plan here, whatever its routers column still holds (its codes go to 'radius')
            $st = ORM::getDb()->prepare('SELECT r.id FROM tbl_plans p JOIN tbl_routers r ON r.name = p.routers WHERE p.id = ? AND p.routers = ? AND p.is_radius = 0');
            $st->execute([(int) $plan, $server]);
            $rids = $st->fetchAll(PDO::FETCH_COLUMN);
            if (!$rids) {
                $msg .= Lang::T('The router or the plan was changed since this form was opened. Open it again to create the vouchers.') . '<br>';
            } elseif (count($rids) === 1) {
                $serverId = (int) $rids[0];
            } else {
                // routers sharing one name: the codes could land on either, so none are made until one is renamed
                $msg .= Lang::T('More than one router has this plan\'s router name. Rename one of them first.') . '<br>';
            }
        }

        if ($msg == '') {
            // thousands of codes to draw and check, rows to save (and their print page) can take longer than the usual 30 seconds
            if ($numbervoucher > 1000) {
                @set_time_limit(300);
            }
            run_hook('create_voucher'); // HOOK
            $vouchers = [];
            $newVoucherIds = [];

            // Codes are drawn at random. Ones that already exist (with this prefix) are skipped here, and the database
            // refuses a repeat (unique index on tbl_voucher.code), so a code taken by a request running at the same
            // moment is caught when it is inserted and replaced by a new one.
            $makeCode = function () use ($voucher_format, $lengthcode) {
                if ($voucher_format == 'numbers') {
                    return generateUniqueNumericVouchers(1, $lengthcode)[0];
                }
                $code = strtoupper(substr(md5(random_bytes(16)), 0, $lengthcode));
                if ($voucher_format == 'low') {
                    return strtolower($code);
                }
                return $voucher_format == 'rand' ? Lang::randomUpLowCase($code) : $code;
            };
            // the column compares without case, so "abc" and "ABC" count as the same code
            $key = fn($c) => strtolower("$prefix$c");
            $vouchers = [];
            $tries = 0;
            while (count($vouchers) < $numbervoucher && $tries < 20) {
                $tries++;
                $need = $numbervoucher - count($vouchers);
                $batch = [];
                if ($voucher_format == 'numbers') {
                    $batch = generateUniqueNumericVouchers($need, $lengthcode);
                } else {
                    for ($i = 0; $i < $need; $i++) {
                        $batch[] = $makeCode();
                    }
                }
                $taken = array_flip(array_map('strtolower', array_column(ORM::for_table('tbl_voucher')->select('code')
                    ->where_in('code', array_map(fn($c) => "$prefix$c", $batch))->find_array(), 'code')));
                foreach ($batch as $c) {
                    if (!isset($taken[$key($c)])) {
                        $vouchers[$key($c)] = $c;
                    }
                }
            }
            $vouchers = array_values($vouchers);
            if (count($vouchers) < $numbervoucher) {
                r2(getUrl('plan/add-voucher/'), 'e', Lang::T('Not enough unused codes at this length, use a longer Length Code'));
            }
            $inBatch = array_flip(array_map($key, $vouchers));

            ORM::raw_execute('START TRANSACTION');
            // The plan and its router checked again inside the transaction, their rows share-locked until the commit: a plan edit
            // (services.php) or a router rename/delete waits for this batch, and one that committed since the check above is seen
            // here, so the codes are never committed for a router the plan has left
            try {
                if ($server === 'radius') {
                    $st = ORM::getDb()->prepare('SELECT p.id FROM tbl_plans p WHERE p.id = ? AND p.is_radius = 1 AND p.enabled = 1 LOCK IN SHARE MODE');
                    $st->execute([(int) $plan]);
                    $stillValid = (bool) $st->fetchAll(PDO::FETCH_COLUMN);
                } else {
                    // every router of that name, enabled or not: a disabled router sharing the name makes it ambiguous too
                    $st = ORM::getDb()->prepare('SELECT r.id, r.enabled FROM tbl_plans p JOIN tbl_routers r ON r.name = p.routers WHERE p.id = ? AND p.routers = ? AND p.is_radius = 0 AND p.enabled = 1 LOCK IN SHARE MODE');
                    $st->execute([(int) $plan, $server]);
                    $nowRows = $st->fetchAll(PDO::FETCH_ASSOC);
                    // still exactly one router of that name, the one chosen, and it is enabled
                    $stillValid = $serverId !== null && count($nowRows) === 1 && (int) $nowRows[0]['id'] === $serverId
                        && (int) $nowRows[0]['enabled'] === 1;
                }
            } catch (Throwable $e) {
                ORM::raw_execute('ROLLBACK');
                throw $e;
            }
            if (!$stillValid) {
                ORM::raw_execute('ROLLBACK');
                r2(getUrl('plan/add-voucher/'), 'e', Lang::T('The router or the plan was changed since this form was opened. Open it again to create the vouchers.'));
            }
            $committed = false;
            try {
                foreach ($vouchers as $code) {
                    for ($attempt = 1;; $attempt++) {
                        try {
                            $d = ORM::for_table('tbl_voucher')->create();
                            $d->type = $type;
                            $d->routers = $server;
                            $d->id_plan = $plan;
                            $d->code = "$prefix$code";
                            $d->user = '0';
                            $d->status = '0';
                            $d->generated_by = $admin['id'];
                            $d->batch_name = $batch_name;
                            $d->save();
                            $newVoucherIds[] = $d->id();
                            break;
                        } catch (PDOException $e) {
                            // 1062 / SQLSTATE 23000: that code was taken meanwhile. A failed INSERT does not undo the
                            // transaction, so draw another code and try again.
                            $duplicate = (string) $e->getCode() === '23000' || (int) ($e->errorInfo[1] ?? 0) === 1062;
                            if (!$duplicate || $attempt >= 10) {
                                throw $e;
                            }
                            do {
                                $code = $makeCode();
                            } while (isset($inBatch[$key($code)]));
                            $inBatch[$key($code)] = true;
                        }
                    }
                }
                // the prefix is remembered only for a batch that is made: saved in the batch's transaction, so a rejected or
                // rolled-back batch leaves the saved prefix as it was
                if (!empty($prefix)) {
                    $pd = ORM::for_table('tbl_appconfig')->where('setting', 'voucher_prefix')->find_one();
                    if (!$pd) {
                        $pd = ORM::for_table('tbl_appconfig')->create();
                        $pd->setting = 'voucher_prefix';
                    }
                    $pd->value = $prefix;
                    $pd->save();
                }
                $done = ['batch' => $batch_name, 'n' => count($newVoucherIds), 'at' => time()];
                if ($svoucher !== '') {
                    // committed together with the vouchers: both are saved, or neither. The ids let the list show exactly these.
                    $recValue = json_encode($done + ['ids' => array_map('intval', $newVoucherIds), 'server' => $server,
                        'plan' => (int) $plan, 'rid' => $serverId]);
                    $rec = ORM::for_table('tbl_appconfig')->create();
                    $rec->setting = $formKey;
                    $rec->value = $recValue;
                    // read back before the commit: a record that was not saved whole (a value column too small on an old
                    // database that truncates instead of refusing) rolls the batch back rather than leave it unaccounted for
                    if ($recValue === false || $rec->save() === false
                        || (string) (ORM::for_table('tbl_appconfig')->where('id', $rec->id())->find_one()['value'] ?? '') !== $recValue) {
                        throw new Exception(Lang::T('The voucher batch record could not be saved. Nothing was created.'));
                    }
                }
                ORM::raw_execute('COMMIT');
                $committed = true;
                // a router renamed while the batch was written: its codes follow the plan to the new name (see Package). Best
                // effort: the batch is committed, so a failure here is logged and the batch is still recorded and shown (a resend
                // of the form follows the rename again)
                try {
                    Package::followRename('tbl_voucher', $newVoucherIds, $server, $plan, $serverId);
                } catch (Throwable $e) {
                    try {
                        _log('Voucher batch ' . $formHash . ': router rename not followed: ' . $e->getMessage(), 'Voucher');
                    } catch (Throwable $ignored) {
                    }
                }
                if ($svoucher !== '') {
                    App::setToken($svoucher, $done); // (the quick answer for a repeat from this browser)
                    // proof that this session completed the form, for as long as its batch record lives (a day), apart from the
                    // issued tokens App::getToken() prunes after an hour: lets a resend whose CSRF token expired find the batch
                    // (read only, never a new write). Bounded: older than a day goes, and at most 200 are kept
                    $doneForms = is_array($_SESSION['voucher_forms_done'] ?? null) ? $_SESSION['voucher_forms_done'] : [];
                    foreach ($doneForms as $h => $at) {
                        if ((int) $at < time() - 86400) {
                            unset($doneForms[$h]);
                        }
                    }
                    $doneForms[$formHash] = time();
                    $_SESSION['voucher_forms_done'] = array_slice($doneForms, -200, null, true);
                }
                if ($claim !== null) {
                    try {
                        ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($claim) . ')');
                    } catch (Throwable $e) {
                    }
                }
            } catch (Throwable $e) {
                try {
                    ORM::raw_execute('ROLLBACK');
                    // Before the commit nothing of this batch may stay (the tables are InnoDB, so the rollback takes all of it; this
                    // also removes rows a non-transactional table would have kept), so a retry starts the whole batch afresh and
                    // cannot double it. The completion record is written only inside the transaction, so a retry finds none. After
                    // the commit the batch is final and is kept: a retry is answered with it. (A fatal error or timeout drops the
                    // connection, and the database rolls the open transaction back.)
                    if (!$committed && !empty($newVoucherIds)) {
                        ORM::for_table('tbl_voucher')->where_in('id', array_map('intval', $newVoucherIds))->where('status', '0')->where('user', '0')->delete_many();
                    }
                    if (!$committed && $svoucher !== '') {
                        ORM::for_table('tbl_appconfig')->where('setting', $formKey)->delete_many();
                    }
                } catch (Throwable $e2) {
                }
                if ($claim !== null) {
                    try {
                        ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($claim) . ')');
                    } catch (Throwable $e2) {
                    }
                }
                throw $e;
            }
            // records of forms older than a day are not needed: a form's page is not sent again that long after
            // a bounded sample of the records, on about one submission in ten: the payloads are not all loaded each time
            try {
                if (random_int(1, 10) !== 1) {
                    throw new Exception('skipped');
                }
                foreach (ORM::for_table('tbl_appconfig')->where_like('setting', 'voucher\_form\_%')->order_by_asc('id')->limit(200)->find_many() as $old) {
                    $v = json_decode((string) $old['value'], true);
                    if (!is_array($v) || (int) ($v['at'] ?? 0) < time() - 86400) {
                        $old->delete();
                    }
                }
            } catch (Throwable $e) {
            }

            if ($printNow == 'yes' && count($newVoucherIds) > 0) {
                $template = file_get_contents("pages/Voucher.html");
                $template = str_replace('[[company_name]]', $config['CompanyName'], $template);

                $vouchersToPrint = ORM::for_table('tbl_voucher')
                    ->left_outer_join('tbl_plans', ['tbl_plans.id', '=', 'tbl_voucher.id_plan'])
                    ->where_in('tbl_voucher.id', $newVoucherIds)
                    ->find_many();

                $voucherHtmls = [];
                $n = 1;

                foreach ($vouchersToPrint as $vs) {
                    $temp = $template;
                    $temp = str_replace('[[qrcode]]', '<img src="' . htmlspecialchars(APP_URL . '/qrcode/?data=' . rawurlencode($vs['code']), ENT_QUOTES) . '" alt="">', $temp);
                    $temp = str_replace('[[price]]', Lang::moneyFormat($vs['price']), $temp);
                    $temp = str_replace('[[voucher_code]]', $vs['code'], $temp);
                    $temp = str_replace('[[plan]]', $vs['name_plan'], $temp);
                    $temp = str_replace('[[counter]]', $n, $temp);
                    $voucherHtmls[] = $temp;
                    $n++;
                }

                $vc = count($voucherHtmls);
                $ui->assign('voucher', $voucherHtmls);
                $ui->assign('vc', $vc);
                $ui->assign('jml', 0);
                $ui->assign('from_id', 0);
                $ui->assign('vpl', '3');
                $ui->assign('pagebreak', $voucherPerPage);
                // this batch (its record, written with the vouchers above): the page's form sends it back, so changing the layout
                // prints this batch again rather than every voucher
                $ui->assign('made', $formHash);
                $ui->display('admin/print/voucher.tpl');
                exit; // the printed page is the answer; no redirect after it
            }

            if ($numbervoucher == 1) {
                r2(getUrl('plan/voucher-view/') . $d->id(), 's', Lang::T('Create Vouchers Successfully'));
            }

            r2(getUrl('plan/voucher&made=' . $formHash), 's', Lang::T('Create Vouchers Successfully'));
        } else {
            r2(getUrl('plan/add-voucher/'), 'e', $msg);
        }
        break;

    case 'voucher-delete-many':
        header('Content-Type: application/json');

        $admin = Admin::_info();

        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            echo json_encode(['status' => 'error', 'message' => Lang::T('You do not have permission to access this page')]);
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $voucherIds = json_decode($_POST['voucherIds'], true);

            if (is_array($voucherIds) && !empty($voucherIds)) {
                $voucherIds = array_map('intval', $voucherIds);

                try {
                    ORM::for_table('tbl_voucher')
                        ->where_in('id', $voucherIds)
                        ->delete_many();
                } catch (Exception $e) {
                    echo json_encode(['status' => 'error', 'message' => Lang::T('Failed to delete vouchers.')]);
                    exit;
                }

                // Return success response
                echo json_encode(['status' => 'success', 'message' => Lang::T("Vouchers Deleted Successfully.")]);
                exit;
            } else {
                echo json_encode(['status' => 'error', 'message' => Lang::T("Invalid or missing voucher IDs.")]);
                exit;
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => Lang::T("Invalid request method.")]);
        }
        break;

    case 'voucher-view':
        $id = $routes[2];
        if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            $voucher = ORM::for_table('tbl_voucher')->find_one($id);
        } else {
            $sales = [];
            $sls = ORM::for_table('tbl_users')->select('id')->where('root', $admin['id'])->findArray();
            foreach ($sls as $s) {
                $sales[] = $s['id'];
            }
            $sales[] = $admin['id'];
            $voucher = ORM::for_table('tbl_voucher')
                ->find_one($id);
            if (!in_array($voucher['generated_by'], $sales)) {
                r2(getUrl('plan/voucher/'), 'e', Lang::T('Voucher Not Found'));
            }
        }
        if (!$voucher) {
            r2(getUrl('plan/voucher/'), 'e', Lang::T('Voucher Not Found'));
        }
        $plan = ORM::for_table('tbl_plans')->find_one($voucher['id_plan']);
        if ($voucher && $plan) {
            $content = Lang::pad($config['CompanyName'], ' ', 2) . "\n";
            $content .= Lang::pad($config['address'], ' ', 2) . "\n";
            $content .= Lang::pad($config['phone'], ' ', 2) . "\n";
            $content .= Lang::pad("", '=') . "\n";
            $content .= Lang::pads('ID', $voucher['id'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Code'), $voucher['code'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Plan Name'), $plan['name_plan'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Type'), $voucher['type'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Plan Price'), Lang::moneyFormat($plan['price']), ' ') . "\n";
            $content .= Lang::pads(Lang::T('Sales'), $admin['fullname'] . ' #' . $admin['id'], ' ') . "\n";
            $content .= Lang::pad("", '=') . "\n";
            $content .= Lang::pad($config['note'], ' ', 2) . "\n";
            $ui->assign('print', $content);
            $config['printer_cols'] = 30;
            $content = Lang::pad($config['CompanyName'], ' ', 2) . "\n";
            $content .= Lang::pad($config['address'], ' ', 2) . "\n";
            $content .= Lang::pad($config['phone'], ' ', 2) . "\n";
            $content .= Lang::pad("", '=') . "\n";
            $content .= Lang::pads('ID', $voucher['id'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Code'), $voucher['code'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Plan Name'), $plan['name_plan'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Type'), $voucher['type'], ' ') . "\n";
            $content .= Lang::pads(Lang::T('Plan Price'), Lang::moneyFormat($plan['price']), ' ') . "\n";
            $content .= Lang::pads(Lang::T('Sales'), $admin['fullname'] . ' #' . $admin['id'], ' ') . "\n";
            $content .= Lang::pad("", '=') . "\n";
            $content .= Lang::pad($config['note'], ' ', 2) . "\n";
            $ui->assign('_title', Lang::T('View'));
            $ui->assign('whatsapp', urlencode("```$content```"));
            $ui->display('admin/voucher/view.tpl');
        } else {
            r2(getUrl('plan/voucher/'), 'e', Lang::T('Voucher Not Found'));
        }
        break;
    case 'voucher-delete':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $id = $routes['2'];
        run_hook('delete_voucher'); #HOOK
        $d = ORM::for_table('tbl_voucher')->find_one($id);
        if ($d) {
            $d->delete();
            r2(getUrl('plan/voucher'), 's', Lang::T('Data Deleted Successfully'));
        }
        break;

    case 'refill':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $ui->assign('xfooter', $select2_customer);
        $ui->assign('_title', Lang::T('Refill Account'));
        run_hook('view_refill'); #HOOK
        $ui->display('admin/plan/refill.tpl');

        break;

    case 'refill-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('plan/refill'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $code = Text::alphanumeric(_post('code'), "-_.,");
        $user = ORM::for_table('tbl_customers')->where('id', _post('id_customer'))->find_one();
        $v1 = ORM::for_table('tbl_voucher')->whereRaw('BINARY code = ?', [$code])->where('status', 0)->find_one();

        run_hook('refill_customer'); #HOOK
        // the customer chosen must still exist: a missing one is never redeemed as a voucher on its own (customer ID 0)
        if (!$user) {
            r2(getUrl('plan/refill'), 'e', Lang::T('Customer not found'));
        }
        if ($v1) {
            // the customer's newest transaction before the redemption: a partial one is told apart by whether it made one of its own
            // by the customer's id (the invoice the recharge writes carries it), not the username a rename may change meanwhile
            $trxBefore = (int) (ORM::for_table('tbl_transactions')->where('user_id', $user['id'])->max('id') ?: 0);
            $redeemed = Package::redeemVoucher($v1, $user['id'], $user['username'], $code);
            if ($redeemed === Package::REDEEM_PARTIAL) {
                // the voucher is used and cannot be redeemed again, but its activation did not finish (logged for the admins): not
                // shown as a success, and not as a failure to retry. Its own invoice is shown only when the recharge wrote one
                $in = ORM::for_table('tbl_transactions')->where('user_id', $user['id'])->where('method', 'Voucher - ' . $code)
                    ->where_gt('id', $trxBefore)->order_by_desc('id')->find_one();
                try {
                    _log('[' . $admin['username'] . ']: Refill ' . $user['username'] . ' with voucher #' . $v1['id'] . ' did not finish', $admin['user_type'], $admin['id']);
                } catch (Throwable $ignored) {
                }
                $syncHint = in_array($admin['user_type'], ['SuperAdmin', 'Admin']) ? Lang::T('Use Sync on the customer to send it again.') : Lang::T('Ask an administrator to run Sync to send it again.');
                if ($in) {
                    // the recharge and its invoice are saved; what is left is the access on the router
                    r2(getUrl('plan/view/') . $in['id'], 'w', Lang::T('The voucher was used and the recharge saved, but the access may not have reached the router') . '. ' . $syncHint);
                }
                // no transaction was made: the plan may be only partly recorded, and no invoice exists to show
                r2(getUrl('plan/refill'), 'w', Lang::T('The voucher was used, but the recharge did not finish and no invoice was made') . '. '
                    . Lang::T("Check the customer's active plan and finish the recharge by hand; the voucher cannot be redeemed again."));
            }
            if ($redeemed) {
                // redeemVoucher() has already marked the voucher used: the stale row is not written again
                $in = ORM::for_table('tbl_transactions')->where('username', $user['username'])->order_by_desc('id')->find_one();
                Package::createInvoice($in);
                $ui->display('admin/plan/invoice.tpl');
            } else {
                r2(getUrl('plan/refill'), 'e', "Failed to refill account");
            }
        } else {
            r2(getUrl('plan/refill'), 'e', Lang::T('Voucher Not Valid'));
        }
        break;
    case 'deposit':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $ui->assign('_title', Lang::T('Refill Balance'));
        $ui->assign('xfooter', $select2_customer);
        if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            $ui->assign('p', ORM::for_table('tbl_plans')->where('type', 'Balance')->find_many());
        } else {
            $ui->assign('p', ORM::for_table('tbl_plans')->where('enabled', '1')->where('type', 'Balance')->find_many());
        }
        run_hook('view_deposit'); #HOOK
        $ui->display('admin/plan/deposit.tpl');
        break;
    case 'deposit-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent', 'Sales'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('plan/deposit'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $user = _post('id_customer');
        $amount = _post('amount');
        $plan = _post('id_plan');
        $note = _post('note');
        $svoucher = _req('svoucher');
        $c = ORM::for_table('tbl_customers')->find_one($user);
        // A form already done shows its invoice again. Its record is a row of its own (deposit_form_<hash of the form's one-time
        // token>), written in the same database transaction as the credit and holding the transaction that credit made: never the
        // session's marks, which other forms share (a recharge's username, an extend's recharge id, a voucher batch) and which a
        // session store can lose. Kept a day (see the cleanup below); the form itself expires after an hour
        $svoucher = is_string($svoucher) ? $svoucher : '';
        $depKey = preg_match('/^[0-9a-f]{32}$/', $svoucher) ? 'deposit_form_' . substr(hash('sha256', $svoucher), 0, 40) : '';
        // [whether the form is recorded as done, its transaction (a Balance one) or null]
        $depDone = function () use ($depKey, $admin) {
            if ($depKey === '') {
                return [false, null];
            }
            $rec = ORM::for_table('tbl_appconfig')->where('setting', $depKey)->find_one();
            $v = $rec ? json_decode((string) $rec['value'], true) : null;
            if (!is_array($v) || (int) ($v['admin'] ?? 0) !== (int) $admin['id']) {
                return [false, null];
            }
            $in = (int) ($v['trx'] ?? 0) > 0 ? ORM::for_table('tbl_transactions')->find_one((int) $v['trx']) : null;
            return [true, ($in && $in['type'] === 'Balance') ? $in : null];
        };
        $showDone = function ($in) use ($ui) {
            if (!$in) {
                r2(getUrl('plan/deposit'), 'w', Lang::T('This deposit was made already, the form was sent twice. Its invoice could not be found.'));
            }
            Package::createInvoice($in);
            $ui->display('admin/plan/invoice.tpl');
            die();
        };
        list($wasDone, $doneIn) = $depDone();
        if ($wasDone) {
            $showDone($doneIn);
        }
        // a form done by an earlier version, which marked it in the session only (App::setVoucher(), with the transaction id):
        // answered as done, never credited again
        $legacyMark = $svoucher !== '' ? App::getVoucherValue($svoucher) : '';
        if ($legacyMark !== '' && $legacyMark !== null && $legacyMark !== false) {
            $legacyIn = ctype_digit((string) $legacyMark) ? ORM::for_table('tbl_transactions')->find_one((int) $legacyMark) : null;
            $showDone(($legacyIn && $legacyIn['type'] === 'Balance') ? $legacyIn : null);
        }
        // only a form this session gave out and has not used (App::getToken() in deposit.tpl) may credit: an expired or unknown one
        // is refused before anything is written, whether or not the CSRF check is on (an API call has no such form)
        if (empty($isApi) && !App::checkToken($svoucher)) {
            r2(getUrl('plan/deposit'), 'e', Lang::T('This form has expired. Open it again.'));
        }
        // The credit and the form's record, saved together or not at all. Sends of the same form are taken one at a time (a
        // database lock named after the form), and the record is read again once the lock is held: a send that finished meanwhile
        // is answered with its invoice. A call without a form token (an API deposit) has no record, as before
        $credit = function ($plan) use ($c, $admin, $note, $depKey, $depDone, $showDone) {
            $lock = $depKey !== '' ? 'phpnuxbill_dep_' . substr($depKey, 13) : null;
            $release = function () use ($lock) {
                if ($lock !== null) {
                    try {
                        ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($lock) . ')');
                    } catch (Throwable $e) {
                    }
                }
            };
            if ($lock !== null) {
                try {
                    $got = ORM::getDb()->query('SELECT GET_LOCK(' . ORM::getDb()->quote($lock) . ', 10)')->fetchColumn();
                } catch (Throwable $e) {
                    $got = null;
                }
                if ((string) $got !== '1') {
                    r2(getUrl('plan/deposit'), 'e', Lang::T('This form is being handled by another request right now. Look for the deposit in the transactions before sending it again.'));
                }
                register_shutdown_function($release);
                list($wasDone, $doneIn) = $depDone();
                if ($wasDone) {
                    $release();
                    $showDone($doneIn);
                }
            }
            // the customer's receipt is not sent by rechargeBalance() inside the transaction: it goes once the credit and the form's
            // record have committed, so a rollback never leaves a receipt for nothing
            $balanceBefore = null;
            ORM::raw_execute('START TRANSACTION');
            try {
                // the customer's row locked first (before any other read of this transaction): a deposit sent for the same customer at
                // the same time waits here, then reads the balance this one committed, so neither credit overwrites the other
                $lk = ORM::getDb()->prepare('SELECT balance FROM tbl_customers WHERE id = ? FOR UPDATE');
                $lk->execute([(int) ($c['id'] ?? 0)]);
                $locked = $lk->fetch(PDO::FETCH_ASSOC);
                if (!$locked) {
                    throw new Exception('Failed to refill account');
                }
                $cNow = ORM::for_table('tbl_customers')->find_one((int) $c['id']);
                if (!$cNow) {
                    throw new Exception('Failed to refill account');
                }
                $balanceBefore = $cNow['balance'];
                $rec = null;
                if ($depKey !== '') {
                    $rec = ORM::for_table('tbl_appconfig')->create();
                    $rec->setting = $depKey;
                    $rec->value = json_encode(['trx' => 0, 'admin' => (int) $admin['id'], 'at' => time()]);
                    if ($rec->save() === false) {
                        throw new Exception(Lang::T('The deposit could not be recorded. Nothing was credited.'));
                    }
                }
                $trxId = (int) Package::rechargeBalance($cNow, $plan, "Deposit", $admin['fullname'], $note, false);
                if ($trxId <= 0) {
                    throw new Exception('Failed to refill account');
                }
                if ($rec) {
                    $rec->value = json_encode(['trx' => $trxId, 'admin' => (int) $admin['id'], 'at' => time()]);
                    if ($rec->save() === false) {
                        throw new Exception(Lang::T('The deposit could not be recorded. Nothing was credited.'));
                    }
                }
                ORM::raw_execute('COMMIT');
            } catch (Throwable $e) {
                try {
                    ORM::raw_execute('ROLLBACK');
                } catch (Throwable $e2) {
                }
                $release();
                throw $e;
            }
            $release();
            // committed: the customer's receipt now (best effort: the credit stands whatever the message does)
            try {
                $inv = ORM::for_table('tbl_transactions')->find_one($trxId);
                Package::sendBalanceReceipt($cNow, $plan, $inv ? $inv['invoice'] : '', 'Deposit', $admin['fullname'], $balanceBefore);
            } catch (Throwable $e) {
            }
            // records older than a day are not needed (the form expires after an hour): a bounded sample, on about one deposit in ten
            try {
                if (random_int(1, 10) === 1) {
                    foreach (ORM::for_table('tbl_appconfig')->where_like('setting', 'deposit\_form\_%')->order_by_asc('id')->limit(200)->find_many() as $old) {
                        $ov = json_decode((string) $old['value'], true);
                        if (!is_array($ov) || (int) ($ov['at'] ?? 0) < time() - 86400) {
                            $old->delete();
                        }
                    }
                }
            } catch (Throwable $e) {
            }
            return $trxId;
        };

        run_hook('deposit_customer'); #HOOK
        if (!empty($user) && strlen($amount) > 0 && $amount != 0) {
            $plan = [];
            $plan['name_plan'] = Lang::T('Balance');
            $plan['price'] = $amount;
            $trxId = $credit($plan);
            if ($trxId > 0) {
                // the form's token is consumed (checkToken() refuses it from now on); a retry is answered from the record above
                if ($svoucher !== '') {
                    App::setToken($svoucher, $trxId);
                }
                $in = ORM::for_table('tbl_transactions')->find_one($trxId);
                Package::createInvoice($in);
                $ui->display('admin/plan/invoice.tpl');
            } else {
                r2(getUrl('plan/deposit'), 'e', "Failed to refill account");
            }
        } else if (!empty($user) && !empty($plan)) {
            $p = ORM::for_table('tbl_plans')->find_one($plan);
            $trxId = $credit($p);
            if ($trxId > 0) {
                // the form's token is consumed (checkToken() refuses it from now on); a retry is answered from the record above
                if ($svoucher !== '') {
                    App::setToken($svoucher, $trxId);
                }
                $in = ORM::for_table('tbl_transactions')->find_one($trxId);
                Package::createInvoice($in);
                $ui->display('admin/plan/invoice.tpl');
            } else {
                r2(getUrl('plan/deposit'), 'e', "Failed to refill account");
            }
        } else {
            r2(getUrl('plan/deposit'), 'e', "All field is required");
        }
        break;
    case 'extend':
        $id = $routes[2];
        $days = $routes[3];
        $svoucher = (string) ($_GET['svoucher'] ?? '');
        // a link from this session's own Active list only (the token it gives out): a link made elsewhere cannot extend a plan in
        // a signed-in admin's name
        if ($svoucher === '' || !isset($_SESSION['app_tokens'][$svoucher])) {
            r2(getUrl('plan'), 'e', Lang::T('This link has expired. Open the list again and extend from there.'));
        }
        if ($svoucher !== '') {
            // the page's one token is shared by all its rows: bound here to this recharge and these days, so extending another
            // recharge from the same page is not taken for this one, and a retry of the same link still is
            $svoucher .= '_' . substr(hash('sha256', (int) $id . '|' . (int) $days), 0, 12);
        }
        $extDone = App::getVoucherValue($svoucher);
        if ($extDone) {
            // the earlier try's result (a mark made before results were kept holds the recharge id only)
            if (is_array($extDone) && !empty($extDone['partial'])) {
                r2(getUrl('plan'), 'w', Lang::T('Extend already done') . ': ' . htmlspecialchars((string) $extDone['expiration'], ENT_QUOTES) . '. '
                    . Lang::T('The router update is incomplete for') . ': ' . htmlspecialchars((string) $extDone['partial'], ENT_QUOTES) . '. '
                    . (in_array($admin['user_type'], ['SuperAdmin', 'Admin']) ? Lang::T('Use Sync to send it again.') : Lang::T('Ask an administrator to run Sync to send it again.')));
            }
            r2(getUrl('plan'), 's', is_array($extDone) && !empty($extDone['expiration'])
                ? Lang::T('Extend already done') . ': ' . htmlspecialchars((string) $extDone['expiration'], ENT_QUOTES)
                : "Extend already done");
        }
        $tur = ORM::for_table('tbl_user_recharges')->find_one($id);
        if (!$tur) {
            r2(getUrl('plan'), 'e', Lang::T('Account Not Found'));
        }
        // the customer's lock that a plan or customer delete holds through its removal (and Sync takes), held from here through the
        // save below: a delete cannot take the access off between the checks and the provisioning, and the recharge is read again
        // under it. Released when the request ends, whatever path it takes
        $extCid = (int) $tur['customer_id'];
        if (!Package::passwordLock($extCid, true, 10)) {
            r2(getUrl('plan'), 'e', Lang::T('The customer is being changed by another request right now. Try again in a moment.'));
        }
        register_shutdown_function(function () use ($extCid) {
            Package::passwordLock($extCid, false);
        });
        $tur = ORM::for_table('tbl_user_recharges')->find_one($id);
        if (!$tur || (int) $tur['customer_id'] !== $extCid) {
            r2(getUrl('plan'), 'e', Lang::T('This plan was changed meanwhile. Open the list again.'));
        }
        $status = $tur['status'];
        if (ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $tur['id'])->find_one()) {
            // a delete that did not finish taking the access off (it is kept for a retry): never given access again here, and an
            // earlier try's provisioning marker no longer describes the router (the removal may have taken that access off)
            if ($svoucher !== '') {
                unset($_SESSION[$svoucher . ':provisioned']);
            }
            r2(getUrl('plan'), 'e', Lang::T('This plan is being deleted: finish the delete (delete it again) before extending.'));
        }
        if ($status == 'off') {
            if (strtotime($tur['expiration'] . ' ' . $tur['time']) > time()) {
                // not expired
                $expiration = date('Y-m-d', strtotime($tur['expiration'] . " +$days day"));
            } else {
                //expired
                $expiration = date('Y-m-d', strtotime(" +$days day"));
            }
            // The link's completion marker is set only once the recharge is saved, so until then the extend can be tried again.
            // $provKey remembers that the device was already set up by an earlier try of this link whose save failed: that try
            // is reconciled by saving the recharge, not by provisioning the device a second time.
            $provKey = $svoucher !== '' ? $svoucher . ':provisioned' : '';
            $c = ORM::for_table('tbl_customers')->findOne($tur['customer_id']);
            if ($c) {
                $p = ORM::for_table('tbl_plans')->find_one($tur['plan_id']);
                if ($p) {
                    // the marker holds what was provisioned (recharge, plan, router) and the expiry it was given: valid only for the
                    // same three, and then the expiry is the one first worked out (not worked out again on the retry)
                    // what the device is given for this customer: a changed username or password since the earlier try means the
                    // marker no longer describes the router, and it is provisioned again
                    // the address too, for the drivers that give the device one (a changed address means the device holds the old one)
                    // (the device resolved first: a plan saved without one is filled in from its type, as when it is provisioned)
                    Package::getDevice($p);
                    $usesIp = in_array((string) $p['device'], ['MikrotikPppoe', 'MikrotikVpn', 'MikrotikStatic'], true);
                    $credOf = function ($c) use ($usesIp) {
                        return hash('sha256', $c['username'] . "\0" . $c['password'] . "\0" . $c['pppoe_username'] . "\0" . $c['pppoe_password']
                            . ($usesIp ? "\0" . $c['pppoe_ip'] : ''));
                    };
                    $credHash = $credOf($c);
                    // the router's endpoint (its address, which holds the API port) as it is now: a router moved to another address
                    // since the earlier try has not got this customer, so the marker no longer describes it and it is provisioned again
                    $endpointOf = function ($p) {
                        $r = ORM::for_table('tbl_routers')->select('ip_address')->where('name', (string) $p['routers'])->find_one();
                        return $r ? hash('sha256', (string) $r['ip_address']) : '';
                    };
                    $endpointNow = $endpointOf($p);
                    // what the device was given from the plan (its settings, the profile it is provisioned with, and the bandwidth
                    // that profile carries): a plan edited since the earlier try means the router holds the old settings
                    $planSigOf = function ($p) {
                        $bw = !empty($p['id_bw']) ? ORM::for_table('tbl_bandwidth')->find_one((int) $p['id_bw']) : null;
                        return hash('sha256', json_encode([$p->as_array(), $bw ? $bw->as_array() : null]));
                    };
                    $planSigNow = $planSigOf($p);
                    $extendPartial = null; // an unfinished router step (code 207) of the provisioning: kept in the marker, so a retry still says it
                    $mark = $provKey !== '' ? ($_SESSION[$provKey] ?? null) : null;
                    $alreadyProvisioned = is_array($mark) && (string) $mark['id'] === (string) $id
                        && (string) $mark['plan'] === (string) $tur['plan_id'] && (string) $mark['router'] === (string) $p['routers']
                        && hash_equals((string) ($mark['endpoint'] ?? "\0none"), $endpointNow) // (a mark made before this was recorded is not reused)
                        && hash_equals((string) ($mark['planSig'] ?? "\0none"), $planSigNow) // the plan's device settings and profile, unchanged
                        // the recharge is as it was (not renewed and expired again, or deactivated, since): its expiry date and time
                        && (string) ($mark['prev'] ?? '') === (string) $tur['expiration'] && (string) ($mark['prevt'] ?? '') === (string) $tur['time']
                        && strtotime($mark['expiration'] . ' ' . $tur['time']) > time() // a mark whose expiry has passed is not reused
                        && hash_equals((string) ($mark['cred'] ?? ''), $credHash); // the customer's login is the one the device was given
                    if (!$alreadyProvisioned && $provKey !== '') {
                        unset($_SESSION[$provKey]);
                    }
                    if ($alreadyProvisioned) {
                        $expiration = $mark['expiration'];
                        $extendPartial = !empty($mark['partial']) ? (string) $mark['partial'] : null;
                    }
                    if ($_app_stage != 'Demo' && !$alreadyProvisioned) {
                        try {
                            $dvc = Package::getDevice($p);
                            if (!file_exists($dvc)) {
                                throw new Exception(Lang::T("Devices Not Found"));
                            }
                            require_once $dvc;
                            global $isChangePlan;
                            $isChangePlan = true;
                            $extDev = new $p['device'];
                            $extDev->add_customer($c, $p);
                        } catch (Throwable $e) {
                            // code 207: saved on the router, one later step refused (a fixed IP not cleared): the change stands, so it is
                            // saved here too, and logged for the admins; any other error (a missing device file too) stops, with
                            // nothing marked as done and nothing saved, so the admin can try the extend again
                            if ($e->getCode() !== 207) {
                                App::clearVoucher($svoucher);
                                unset($_SESSION[$provKey]);
                                throw $e;
                            }
                            $extendPartial = $e->getMessage();
                            try {
                                _log('[' . $c['username'] . '] extend' . ': ' . $e->getMessage(), 'Router');
                            } catch (Throwable $ignored) { // best effort: the extension is saved below whatever the log does
                            }
                        }
                        if ($provKey !== '') {
                            // what the device was given: read again, as provisioning may have saved values of its own (a VPN
                            // address allocated just now), so a retry compares with what is on the router
                            $cNow = ORM::for_table('tbl_customers')->findOne($tur['customer_id']);
                            // a login changed by another request while the device was set up may not be what the device got: no
                            // marker then, so a retry provisions again rather than skip it on credentials the router never received
                            $loginOf = function ($x) {
                                return [(string) $x['username'], (string) $x['password'], (string) $x['pppoe_username'], (string) $x['pppoe_password']];
                            };
                            $markOk = !$cNow || $loginOf($cNow) === $loginOf($c);
                            // likewise the address, where the device uses it: one saved before (A) and another now (B) means another
                            // request changed it while the device was given A, so B is not recorded as provisioned (a retry sends it). A
                            // change from no address counts too, unless the VPN driver says it saved that very address during this attempt
                            if ($cNow && $usesIp && (string) $cNow['pppoe_ip'] !== (string) $c['pppoe_ip']) {
                                $ownIp = isset($extDev) && $p['device'] === 'MikrotikVpn' && property_exists($extDev, 'provisionedIp')
                                    && (string) $extDev->provisionedIp !== '' && (string) $extDev->provisionedIp === (string) $cNow['pppoe_ip'];
                                if (!$ownIp) {
                                    $markOk = false;
                                }
                            }
                            if ($cNow) {
                                $credHash = $credOf($cNow);
                            }
                        }
                        if ($provKey !== '' && !$markOk) {
                            unset($_SESSION[$provKey]);
                        } elseif ($provKey !== '') {
                            $_SESSION[$provKey] = ['id' => $id, 'plan' => $tur['plan_id'], 'router' => $p['routers'], 'expiration' => $expiration, 'prev' => $tur['expiration'], 'prevt' => $tur['time'], 'cred' => $credHash, 'endpoint' => $endpointNow, 'planSig' => $planSigNow, 'partial' => $extendPartial];
                        }
                    }
                    $tur->expiration = $expiration;
                    $tur->status = "on";
                    if ($tur->save() === false) {
                        // not saved: the link is not done and the marker stays, so a retry reconciles instead of provisioning again
                        throw new Exception(Lang::T('The extension could not be saved. Try again.'));
                    }
                    // saved: now the link is done
                    if ($svoucher !== '') {
                        // the result is kept with the mark, so a retry of this link is answered with it (a partial router step too)
                        App::setVoucher($svoucher, ['id' => (int) $id, 'expiration' => $expiration, 'partial' => $extendPartial]);
                        unset($_SESSION[$provKey]);
                    }
                } else {
                    r2(getUrl('plan'), 's', "Plan not found");
                }
            } else {
                r2(getUrl('plan'), 's', "Customer not found");
            }
            Message::sendTelegram("#u$tur[username] #id$tur[customer_id]  #extend by $admin[fullname] #" . $p['type'] . " \n" . $p['name_plan'] .
                "\nLocation: " . $p['routers'] .
                "\nCustomer: " . $c['fullname'] .
                "\nNew Expired: " . Lang::dateAndTimeFormat($expiration, $tur['time']));
            _log("$admin[fullname] extend Customer $tur[customer_id] $tur[username] #$tur[customer_id] for $days days", $admin['user_type'], $admin['id']);
            if (!empty($extendPartial)) {
                // saved, but a router step is unfinished: not reported as complete
                r2(getUrl('plan'), 'w', "Extend until $expiration. " . Lang::T('The router update is incomplete for') . ': ' . htmlspecialchars((string) $extendPartial, ENT_QUOTES) . '. '
                    // Sync is for SuperAdmin and Admin only: anyone else is told to ask one of them
                    . (in_array($admin['user_type'], ['SuperAdmin', 'Admin']) ? Lang::T('Use Sync to send it again.') : Lang::T('Ask an administrator to run Sync to send it again.')));
            }
            r2(getUrl('plan'), 's', "Extend until $expiration");
        } else {
            r2(getUrl('plan'), 's', "Customer is not expired yet");
        }
        break;
    default:
        $ui->assign('_title', Lang::T('Customer'));
        $search = _req('search'); // the tabs and the pagination links carry it in the address
        $status = _req('status');
        $router = _req('router');
        $plan = _req('plan');
        $append_url = "&search=" . urlencode($search)
            . "&status=" . urlencode($status)
            . "&router=" . urlencode($router)
            . "&plan=" . urlencode($plan);
        $ui->assign('append_url', $append_url);
        $ui->assign('plan', $plan);
        $ui->assign('status', $status);
        $ui->assign('router', $router);
        $ui->assign('search', $search);
        $ui->assign('routers', array_column(ORM::for_table('tbl_user_recharges')->distinct()->select("routers")->whereNotEqual('routers', '')->findArray(), 'routers'));

        $plns = ORM::for_table('tbl_user_recharges')->distinct()->select("plan_id")->findArray();
        $ids = array_column($plns, 'plan_id');
        if (count($ids)) {
            $ui->assign('plans', ORM::for_table('tbl_plans')->select("id")->select('name_plan')->where_id_in($ids)->findArray());
        } else {
            $ui->assign('plans', []);
        }
        $query = ORM::for_table('tbl_user_recharges')->order_by_desc('id');

        if ($search != '') {
            $query->where_like("username", "%$search%");
        }
        if (!empty($router)) {
            $query->where('routers', $router);
        }
        if (!empty($plan)) {
            $query->where('plan_id', $plan);
        }
        // online: active plans whose customer is connected now (Check if Customer Online, CustomerOnline)
        $onlineCheck = ($config['check_customer_online'] ?? '') == 'yes';
        if ($status === 'online' && !$onlineCheck) {
            $status = '';
        }
        if ($status === 'online') {
            $query->where_in('id', CustomerOnline::onlineRechargeIds() ?: [0]);
        } elseif (!empty($status) && $status != '-') {
            $query->where('status', $status);
        }
        // how many recharges each tab holds
        $counts = ['on' => 0, 'off' => 0];
        foreach (ORM::for_table('tbl_user_recharges')->raw_query('SELECT status, COUNT(*) AS n FROM tbl_user_recharges GROUP BY status')->find_array() as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $ui->assign('counts', $counts);
        $d = Paginator::findMany($query, ['search' => $search], 25, $append_url) ?: []; // (null when nothing matches)
        run_hook('view_list_billing'); #HOOK
        $ui->assign('d', $d);
        // the Fair Usage Policy step each plan on the page is on (Fup), shown beside its name
        $ui->assign('fup_states', Fup::states(array_map(function ($x) {
            return $x['id'];
        }, is_array($d) ? $d : iterator_to_array($d))));
        $ui->assign('usage_on', DataUsage::enabled());
        $ui->assign('usage', DataUsage::periods($d));
        $ui->assign('online_check', $onlineCheck);
        $ui->assign('status', $status);
        $ui->display('admin/plan/active.tpl');
        break;
}
