<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_auth();
$ui->assign('_title', Lang::T('Dashboard'));

$user = User::_info();
$ui->assign('_user', $user);

if (_post('home_action') === 'renewal') {
    if (!Csrf::check(_post('csrf_token'))) {
        r2(getUrl('home'), 'e', Lang::T('Invalid or Expired CSRF Token'));
    }
    $renewal = _post('renewal');
    if (!in_array($renewal, ['0', '1'], true)) {
        r2(getUrl('home'), 'e', Lang::T('Invalid request'));
    }
    $user->auto_renewal = $renewal;
    $user->save();
}

if (_post('send') == 'balance') {
    if ($config['enable_balance'] != 'yes' || $config['allow_balance_transfer'] != 'yes') {
        r2(getUrl('home'), 'd', Lang::T('Failed, balance is not available'));
    }
    if (!Csrf::check(_post('csrf_token'))) {
        r2(getUrl('home'), 'e', Lang::T('Invalid or Expired CSRF Token'));
    }
    if ($user['status'] != 'Active') {
        _alert(Lang::T('This account status') . ' : ' . Lang::T($user['status']), 'danger', "");
    }

    $targetName = trim((string) _post('username'));
    if ($targetName === '') {
        r2(getUrl('home'), 'd', Lang::T('Username not found'));
    }
    $target = ORM::for_table('tbl_customers')->where('username', $targetName)->find_one();
    if (!$target) {
        r2(getUrl('home'), 'd', Lang::T('Username not found'));
    }
    if ((int) $target['id'] === (int) $user['id'] || $targetName === $user['username']) {
        r2(getUrl('home'), 'd', Lang::T('Cannot send to yourself'));
    }

    // Strict amount: digits with at most 2 decimals, matching decimal(15,2).
    $rawBalance = $_POST['balance'] ?? '';
    if (!is_string($rawBalance) || !preg_match('/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/', $rawBalance)) {
        r2(getUrl('home'), 'e', Lang::T('Invalid amount'));
    }
    $amountParts = explode('.', $rawBalance);
    $amountCents = (int) $amountParts[0] * 100 + (int) str_pad($amountParts[1] ?? '', 2, '0');
    $balance = $amountCents / 100;
    if ($balance <= 0) {
        r2(getUrl('home'), 'e', Lang::T('Invalid amount'));
    }
    // Hard cap for a single transfer, independent of the stored balance.
    $maxTransfer = 1000000;
    if ($balance > $maxTransfer) {
        r2(getUrl('home'), 'e', Lang::T('Maximum transfer is') . ' ' . Lang::moneyFormat($maxTransfer));
    }
    if (!empty($config['minimum_transfer']) && $balance < (float) $config['minimum_transfer']) {
        r2(getUrl('home'), 'd', Lang::T('Minimum Transfer') . ' ' . Lang::moneyFormat($config['minimum_transfer']));
    }
    if ((float) $user['balance'] < $balance) {
        r2(getUrl('home'), 'd', Lang::T('insufficient balance'));
    }

    $db = ORM::get_db();
    $senderBalance = 0;
    $targetBalance = 0;
    try {
        $db->beginTransaction();
        // Lock both rows in primary key order so concurrent transfers cannot overspend.
        $stmt = $db->prepare('SELECT id, balance FROM tbl_customers WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
        $stmt->execute([(int) $user['id'], (int) $target['id']]);
        $locked = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $locked[(int) $row['id']] = $row['balance'];
        }
        if (!isset($locked[(int) $user['id']], $locked[(int) $target['id']])) {
            throw new RuntimeException('Customer no longer exists');
        }
        $toCents = static function ($value) {
            $negative = substr((string) $value, 0, 1) === '-';
            $parts = explode('.', ltrim((string) $value, '-'));
            $cents = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
            return $negative ? -$cents : $cents;
        };
        $senderCents = $toCents($locked[(int) $user['id']]);
        $targetCents = $toCents($locked[(int) $target['id']]);
        $senderBalance = $senderCents / 100;
        $targetBalance = $targetCents / 100;
        if ($senderCents < $amountCents || $targetCents > 999999999999999 - $amountCents) {
            throw new RuntimeException('Insufficient balance at commit time');
        }
        $amountSql = intdiv($amountCents, 100) . '.' . str_pad((string) ($amountCents % 100), 2, '0', STR_PAD_LEFT);
        $stmt = $db->prepare('UPDATE tbl_customers SET balance = balance - ? WHERE id = ?');
        $stmt->execute([$amountSql, (int) $user['id']]);
        $stmt = $db->prepare('UPDATE tbl_customers SET balance = balance + ? WHERE id = ?');
        $stmt->execute([$amountSql, (int) $target['id']]);
        //sender
        $d = ORM::for_table('tbl_payment_gateway')->create();
        $d->username = $user['username'];
        $d->gateway = $target['username'];
        $d->plan_id = 0;
        $d->plan_name = 'Send Balance';
        $d->routers_id = 0;
        $d->routers = 'balance';
        $d->price = $amountSql;
        $d->payment_method = "Customer";
        $d->payment_channel = "Balance";
        $d->created_date = date('Y-m-d H:i:s');
        $d->paid_date = date('Y-m-d H:i:s');
        $d->expired_date = date('Y-m-d H:i:s');
        $d->pg_url_payment = 'balance';
        $d->status = 2;
        if (!$d->save()) {
            throw new RuntimeException('Sender ledger write failed');
        }
        //receiver
        $d = ORM::for_table('tbl_payment_gateway')->create();
        $d->username = $target['username'];
        $d->gateway = $user['username'];
        $d->plan_id = 0;
        $d->plan_name = 'Receive Balance';
        $d->routers_id = 0;
        $d->routers = 'balance';
        $d->price = $amountSql;
        $d->payment_method = "Customer";
        $d->payment_channel = "Balance";
        $d->created_date = date('Y-m-d H:i:s');
        $d->paid_date = date('Y-m-d H:i:s');
        $d->expired_date = date('Y-m-d H:i:s');
        $d->pg_url_payment = 'balance';
        $d->status = 2;
        if (!$d->save()) {
            throw new RuntimeException('Receiver ledger write failed');
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('PHPNuxBill balance transfer failed: ' . $e->getMessage());
        r2(getUrl('home'), 'e', Lang::T('Sending balance failed, no changes were made'));
    }

    // Notifications run after commit and may never undo the transfer.
    try {
        Message::sendBalanceNotification($user, $target, $balance, ($senderBalance - $balance), Lang::getNotifText('balance_send'), $config['user_notification_payment'] ?? '');
        Message::sendBalanceNotification($target, $user, $balance, ($targetBalance + $balance), Lang::getNotifText('balance_received'), $config['user_notification_payment'] ?? '');
        Message::sendTelegram("#u$user[username] send balance to #u$target[username] \n" . Lang::moneyFormat($balance));
    } catch (Throwable $e) {
        error_log('PHPNuxBill balance transfer notification failed: ' . $e->getMessage());
    }
    r2(getUrl('home'), 's', Lang::T('Sending balance success'));
} else if (_post('send') == 'plan') {
    if ($user['status'] != 'Active') {
        _alert(Lang::T('This account status') . ' : ' . Lang::T($user['status']), 'danger', "");
    }
    $actives = ORM::for_table('tbl_user_recharges')
        ->where('username', _post('username'))
        ->find_many();
    // Batch-load routers by name (was one query per active package).
    $routerNames = [];
    foreach ($actives as $active) {
        if (!empty($active['routers'])) {
            $routerNames[$active['routers']] = true;
        }
    }
    $routersByName = [];
    if (!empty($routerNames)) {
        foreach (ORM::for_table('tbl_routers')->where_in('name', array_keys($routerNames))->find_many() as $r) {
            $routersByName[$r['name']] = $r;
        }
    }
    foreach ($actives as $active) {
        $router = $routersByName[$active['routers']] ?? null;
        if ($router) {
            r2(getUrl('order/send/$router[id]/$active[plan_id]&u=') . trim(_post('username')), 's', Lang::T('Review package before recharge'));
        }
    }
    r2(getUrl('home'), 'w', Lang::T('Your friend do not have active package'));
}


// Sync plan to router
if (_post('home_action') === 'sync' && !empty(_post('sync'))) {
    if (!Csrf::check(_post('csrf_token'))) {
        r2(getUrl('home'), 'e', Lang::T('Invalid or Expired CSRF Token'));
    }
    // Batch-load plans/customers for this user's bills (was 2 queries per bill).
    $planIds = [];
    $customerIds = [];
    foreach ($_bill as $tur) {
        $planIds[$tur['plan_id']] = true;
        $customerIds[$tur['customer_id']] = true;
    }
    $plans = [];
    if (!empty($planIds)) {
        foreach (ORM::for_table('tbl_plans')->where_in('id', array_keys($planIds))->find_many() as $pl) {
            $plans[$pl['id']] = $pl;
        }
    }
    $customers = [];
    if (!empty($customerIds)) {
        foreach (ORM::for_table('tbl_customers')->where_in('id', array_keys($customerIds))->find_many() as $cu) {
            $customers[$cu['id']] = $cu;
        }
    }
    foreach ($_bill as $tur) {
        if ($tur['status'] == 'on') {
            $p = $plans[$tur['plan_id']] ?? null;
            if ($p) {
                $c = $customers[$tur['customer_id']] ?? null;
                if ($c) {
                    $dvc = Package::getDevice($p);
                    if ($_app_stage != 'demo') {
                        if (file_exists($dvc)) {
                            require_once $dvc;
                            if (method_exists($dvc, 'sync_customer')) {
                                (new $p['device'])->sync_customer($c, $p);
                            }else{
                                (new $p['device'])->add_customer($c, $p);
                            }
                        } else {
                            new Exception(Lang::T("Devices Not Found"));
                        }
                    }
                    $log .= "DONE : $tur[namebp], $tur[type], $tur[routers]<br>";
                } else {
                    $log .= "Customer NOT FOUND : $tur[namebp], $tur[type], $tur[routers]<br>";
                }
            } else {
                $log .= "PLAN NOT FOUND : $tur[namebp], $tur[type], $tur[routers]<br>";
            }
        }
    }
    r2(getUrl('home'), 's', $log);
}

if (isset($_GET['recharge']) && !empty($_GET['recharge'])) {
    if ($user['status'] != 'Active') {
        _alert(Lang::T('This account status') . ' : ' . Lang::T($user['status']), 'danger', "");
    }
    if (!empty(App::getTokenValue(_get('stoken')))) {
        r2(getUrl('voucher/invoice/'));
        die();
    }
    $bill = ORM::for_table('tbl_user_recharges')->where('id', $_GET['recharge'])->where('username', $user['username'])->findOne();
    if ($bill) {
        if ($bill['routers'] == 'radius') {
            $router = 'radius';
        } else {
            $routers = ORM::for_table('tbl_routers')->where('name', $bill['routers'])->find_one();
            $router = $routers['id'];
        }
        r2(getUrl("order/gateway/$router/$bill[plan_id]"));
    }
} else if (_post('home_action') === 'extend' && !empty(_post('extend'))) {
    if (!Csrf::check(_post('csrf_token'))) {
        r2(getUrl('home'), 'e', Lang::T('Invalid or Expired CSRF Token'));
    }
    if ($user['status'] != 'Active') {
        _alert(Lang::T('This account status') . ' : ' . Lang::T($user['status']), 'danger', "");
    }
    if (!$config['extend_expired']) {
        r2(getUrl('home'), 'e', "cannot extend");
    }
    if (!empty(App::getTokenValue(_post('stoken')))) {
        r2(getUrl('home'), 'e', "You already extend");
    }
    $id = _post('extend');
    $tur = ORM::for_table('tbl_user_recharges')->where('customer_id', $user['id'])->where('id', $id)->find_one();
    if ($tur) {
        $m = date("m");
        $path = $CACHE_PATH . DIRECTORY_SEPARATOR . "extends" . DIRECTORY_SEPARATOR;
        if (!file_exists($path)) {
            mkdir($path);
        }
        $path .= $user['id'] . ".txt";
        if (file_exists($path)) {
            // is already extend
            $last = file_get_contents($path);
            if ($last == $m) {
                r2(getUrl('home'), 'e', "You already extend for this month");
            }
        }
        if ($tur['status'] != 'on') {
            $p = ORM::for_table('tbl_plans')->findOne($tur['plan_id']);
            $dvc = Package::getDevice($p);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    global $isChangePlan;
                    $isChangePlan = true;
                    (new $p['device'])->add_customer($user, $p);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }

            // make customer cannot extend again
            $days = $config['extend_days'];
            $expiration = date('Y-m-d', strtotime(" +$days day"));
            $tur->expiration = $expiration;
            $tur->status = "on";
            $tur->save();
            App::setToken(_post('stoken'), $id);
            file_put_contents($path, $m);
            _log("Customer $tur[customer_id] $user[fullname] ($tur[username]) extend for $days days", "Customer", $user['id']);
            Message::sendTelegram("#u$user[username] ($user[fullname]) #id$tur[customer_id] #extend #" . $p['type'] . " \n" . $p['name_plan'] .
                "\nLocation: " . $p['routers'] .
                "\nCustomer: " . $user['fullname'] .
                "\nNew Expired: " . Lang::dateAndTimeFormat($expiration, $tur['time']));
            r2(getUrl('home'), 's', "Extend until $expiration");
        } else {
            r2(getUrl('home'), 'e', "Plan is not expired");
        }
    } else {
        r2(getUrl('home'), 'e', "Plan Not Found or Not Active");
    }
} else if (_post('home_action') === 'deactivate' && !empty(_post('deactivate'))) {
    if (!Csrf::check(_post('csrf_token'))) {
        r2(getUrl('home'), 'e', Lang::T('Invalid or Expired CSRF Token'));
    }
    $bill = ORM::for_table('tbl_user_recharges')->where('id', _post('deactivate'))->where('username', $user['username'])->findOne();
    if ($bill) {
        $p = ORM::for_table('tbl_plans')->where('id', $bill['plan_id'])->find_one();
        $dvc = Package::getDevice($p);
        if ($_app_stage != 'demo') {
            if (file_exists($dvc)) {
                require_once $dvc;
                (new $p['device'])->remove_customer($user, $p);
            } else {
                new Exception(Lang::T("Devices Not Found"));
            }
        }
        $bill->status = 'off';
        $bill->expiration = date('Y-m-d');
        $bill->time = date('H:i:s');
        $bill->save();
        _log('User ' . $bill['username'] . ' Deactivate ' . $bill['namebp'], 'Customer', $bill['customer_id']);
        Message::sendTelegram('User u' . $bill['username'] . ' Deactivate ' . $bill['namebp']);
        r2(getUrl('home'), 's', 'Success deactivate ' . $bill['namebp']);
    } else {
        r2(getUrl('home'), 'e', 'No Active Plan');
    }
}

if (!empty($_SESSION['nux-mac']) && !empty($_SESSION['nux-ip'] && $_c['hs_auth_method'] != 'hchap')) {
    $ui->assign('nux_mac', $_SESSION['nux-mac']);
    $ui->assign('nux_ip', $_SESSION['nux-ip']);
    $bill = ORM::for_table('tbl_user_recharges')->where('id', $_GET['id'])->where('username', $user['username'])->findOne();
    $p = ORM::for_table('tbl_plans')->where('id', $bill['plan_id'])->find_one();
    $dvc = Package::getDevice($p);
    if ($_app_stage != 'demo') {
        if (file_exists($dvc)) {
            require_once $dvc;
            if ($_GET['mikrotik'] == 'login') {
                (new $p['device'])->connect_customer($user, $_SESSION['nux-ip'], $_SESSION['nux-mac'], $bill['routers']);
                r2(getUrl('home'), 's', Lang::T('Login Request successfully'));
            } else if ($_GET['mikrotik'] == 'logout') {
                (new $p['device'])->disconnect_customer($user, $bill['routers']);
                r2(getUrl('home'), 's', Lang::T('Logout Request successfully'));
            }
        } else {
            new Exception(Lang::T("Devices Not Found"));
        }
    }
}

if (!empty($_SESSION['nux-mac']) && !empty($_SESSION['nux-ip'] && !empty($_SESSION['nux-hostname']) && $_c['hs_auth_method'] == 'hchap')) {
    $apkurl = (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'onoff') || $_SERVER['SERVER_PORT'] == 443) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
    $ui->assign('nux_mac', $_SESSION['nux-mac']);
    $ui->assign('nux_ip', $_SESSION['nux-ip']);
    $keys = explode('-', $_SESSION['nux-key']);
    $ui->assign('hostname', $_SESSION['nux-hostname']);
    $ui->assign('apkurl', $apkurl);
    $ui->assign('key1', $keys[0]);
    $ui->assign('key2', $keys[1]);
    $ui->assign('hchap', $_GET['hchap']);
    $ui->assign('logged', $_GET['logged']);
    if ($_app_stage != 'demo') {
        if ($_GET['mikrotik'] == 'login') {
            r2(getUrl('home&hchap=true'), 's', Lang::T('Login Request successfully'));
        }
        $getmsg = $_GET['msg'];
        ///get auth notification from mikrotik
        if ($getmsg == 'Connected') {
            $msg .= Lang::T($getmsg);
            r2(getUrl('home&logged=1'), 's', $msg);
        } else if ($getmsg) {
            $msg .= Lang::T($getmsg);
            r2(getUrl('home'), 's', $msg);
        }
    }
}

if (!empty($_SESSION['nux-mac']) && !empty($_SESSION['nux-ip'] && !empty($_SESSION['nux-hostname']) && $_c['hs_auth_method'] == 'hchap')) {
    $apkurl = (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'onoff') || $_SERVER['SERVER_PORT'] == 443) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
    $ui->assign('nux_mac', $_SESSION['nux-mac']);
    $ui->assign('nux_ip', $_SESSION['nux-ip']);
    $keys = explode('-', $_SESSION['nux-key']);
    $ui->assign('hostname', $_SESSION['nux-hostname']);
    $ui->assign('apkurl', $apkurl);
    $ui->assign('key1', $keys[0]);
    $ui->assign('key2', $keys[1]);
    $ui->assign('hchap', $_GET['hchap']);
    $ui->assign('logged', $_GET['logged']);
    if ($_app_stage != 'demo') {
        if ($_GET['mikrotik'] == 'login') {
            r2(getUrl('home&hchap=true'), 's', Lang::T('Login Request successfully'));
        }
        $getmsg = $_GET['msg'];
        ///get auth notification from mikrotik
        if ($getmsg == 'Connected') {
            $msg .= Lang::T($getmsg);
            r2(getUrl('home&logged=1'), 's', $msg);
        } else if ($getmsg) {
            $msg .= Lang::T($getmsg);
            r2(getUrl('home'), 's', $msg);
        }
    }
}


$widgets = ORM::for_table('tbl_widgets')->where("enabled", 1)->where('user', 'Customer')->order_by_asc("orders")->findArray();
$ui->assign('csrf_token', Csrf::generateAndStoreToken());
$count = count($widgets);
for ($i = 0; $i < $count; $i++) {
    try{
        if(file_exists($WIDGET_PATH . DIRECTORY_SEPARATOR . 'customer' . DIRECTORY_SEPARATOR . $widgets[$i]['widget'].".php")){
            require_once $WIDGET_PATH . DIRECTORY_SEPARATOR . 'customer' . DIRECTORY_SEPARATOR . $widgets[$i]['widget'].".php";
            $widgets[$i]['content'] = (new $widgets[$i]['widget'])->getWidget($widgets[$i]);
        }else{
            $widgets[$i]['content'] = "Widget not found";
        }
    } catch (Throwable $e) {
        error_log(sprintf("PHPNuxBill customer widget exception: %s in %s:%d\n%s", $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()));
        $widgets[$i]['content'] = Lang::T('Widget could not be loaded');
    }
}

$ui->assign('widgets', $widgets);

$ui->assign('code', alphanumeric(_get('code'), "-"));

run_hook('view_customer_dashboard'); #HOOK
$ui->display('customer/dashboard.tpl');
