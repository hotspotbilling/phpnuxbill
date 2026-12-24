<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/
_admin();
$ui->assign('_title', Lang::T('Plugin Manager'));
$ui->assign('_system_menu', 'settings');

$action = $routes['1'];
$ui->assign('_admin', $admin);


if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
    _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
}

// The NAS pages keep their list in the separate RADIUS database. When it is not set up (no RADIUS login in config.php, or
// RADIUS turned off in the settings), cannot be reached, or has no tables yet, a page says what is missing and how to set it
// up, instead of the database error. The connection is only made when config.php has the login and RADIUS is on (init.php);
// without it the database library falls back to a default that is not a real database.
$radiusProblem = function ($needRouters = true) {
    return SystemInfo::radiusProblem('nas', $needRouters);
};
// the routers column is needed only to save a NAS: the blank Add form, the list and a delete do not use it
if (($problem = $radiusProblem(in_array($action, ['nas-add-post', 'nas-edit-post'], true))) !== null) {
    $ui->assign('_system_menu', 'radius');
    $ui->assign('_title', Lang::T('RADIUS database'));
    $ui->assign('problem', $problem);
    $ui->display('admin/radius/not-ready.tpl');
    exit;
}

$routelyVpn = function () {
    // Routely (an optional plugin): the card that offers its VPN for a router with no public IP, and which addresses lead through it
    return function_exists('routely_vpn_core_info') ? routely_vpn_core_info() : ['installed' => function_exists('routely'), 'devices' => 0, 'addresses' => []];
};
$saveCoaNow = function ($nasId, $coa) {
    global $config;
    $key = 'radius_coa_' . (int) $nasId;
    $row = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
    if ($coa === '') {
        if ($row) {
            $row->delete();
        }
        unset($config[$key]);
        return true;
    }
    if (!$row) {
        $row = ORM::for_table('tbl_appconfig')->create();
        $row->setting = $key;
    }
    $row->value = $coa;
    $row->save();
    $config[$key] = $coa;
    return true;
};
/**
 * A NAS's CoA address (host:port) when it is not its IP address: a router with no public IP, reached through a forwarded port.
 * With Routely, an address is saved under the lock its automatic port moves take, so a move never runs past it, and only while
 * the forward still has it (a form opened before its port moved carries the old one). False: not saved (busy); 'left': not saved,
 * the address is no longer in use.
 */
$saveCoa = function ($nasId, $coa) use ($saveCoaNow) {
    if ($coa !== '' && function_exists('routely_vpn_locked')) {
        try {
            return routely_vpn_locked('routely_vpn_reach', function () use ($saveCoaNow, $nasId, $coa) {
                if (function_exists('routely_vpn_address_left') && routely_vpn_address_left($coa)) {
                    return 'left';
                }
                return $saveCoaNow($nasId, $coa);
            }, 15);
        } catch (Throwable $e) {
            return false;
        }
    }
    return $saveCoaNow($nasId, $coa);
};
$coaOk = function ($coa) {
    // host:port, the port 1 to 65535
    return $coa === '' || (preg_match('/^[A-Za-z0-9.-]{1,253}:(\d{1,5})$/', $coa, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 65535);
};

// the token of the PPPoE accounts page: it posts several times without a reload, and the core's csrf_token is replaced on every request
$accountsToken = function () {
    if (empty($_SESSION['rad_acc_token'])) {
        $_SESSION['rad_acc_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['rad_acc_token'];
};

switch ($action) {

    case 'pppoe-accounts': // a FreeRADIUS account of its own for customers with another PPPoE username (RadiusAccount)
        $ui->assign('_system_menu', 'radius');
        $ui->assign('_title', Lang::T('PPPoE accounts'));
        $rows = [];
        $total = 0;
        if (RadiusAccount::ready()) {
            $total = RadiusAccount::customers()->count();
            $page = Paginator::findMany(RadiusAccount::customers()->order_by_asc('username'), [], 50);
            // who is connected now with PPPoE, and under which name: a router that still dials the login has to be changed
            $names = [];
            foreach ($page as $c) {
                array_push($names, (string) $c['username'], (string) $c['pppoe_username']);
            }
            $dialled = [];
            foreach ($names ? ORM::for_table('radacct', 'radius')->distinct()->select('username')->where_in('username', $names)->where_null('acctstoptime')
                ->where_raw("(framedprotocol = 'PPP' OR servicetype LIKE 'Framed%')")->find_array() : [] as $r) {
                $dialled[mb_strtolower((string) $r['username'])] = true;
            }
            foreach ($page as $c) {
                $hotspot = RadiusAccount::live($c, false);
                $rows[] = ['id' => $c['id'], 'username' => $c['username'], 'fullname' => $c['fullname'], 'pppoe' => $c['pppoe_username'], 'state' => RadiusAccount::state($c),
                    'both' => (bool) $hotspot, 'by_login' => isset($dialled[mb_strtolower((string) $c['username'])]), 'by_pppoe' => isset($dialled[mb_strtolower((string) $c['pppoe_username'])])];
            }
        }
        $ui->assign('ready', RadiusAccount::ready());
        $ui->assign('on', RadiusAccount::on());
        $ui->assign('rows', $rows);
        $ui->assign('total', $total);
        $made = count(RadiusAccount::all());
        $ui->assign('to_move', RadiusAccount::on() ? ($total > $made && $total > count($rows)) || in_array('wait', array_column($rows, 'state'), true) : $made > 0);
        $ui->assign('token', $accountsToken());
        $ui->display('admin/radius/pppoe-accounts.tpl');
        break;
    case 'pppoe-accounts-save':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($accountsToken(), (string) _post('token'))) {
            r2(getUrl('radius/pppoe-accounts'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
        }
        if (strtolower((string) $_app_stage) === 'demo') {
            r2(getUrl('radius/pppoe-accounts'), 'e', Lang::T('Disabled in demo mode'));
        }
        $on = _post('on') === 'yes';
        if ($on && !RadiusAccount::ready()) {
            r2(getUrl('radius/pppoe-accounts'), 'e', Lang::T('Run the database update first.'));
        }
        if ($on && _post('sure') !== 'yes') {
            r2(getUrl('radius/pppoe-accounts'), 'e', Lang::T('Confirm that you have checked the list.'));
        }
        $d = ORM::for_table('tbl_appconfig')->where('setting', RadiusAccount::SETTING)->find_one() ?: ORM::for_table('tbl_appconfig')->create();
        $d->setting = RadiusAccount::SETTING;
        $d->value = $on ? 'yes' : 'no';
        $d->save();
        _log('[' . $admin['username'] . ']: ' . ($on ? 'PPPoE usernames get their own FreeRADIUS account' : 'PPPoE plans share the FreeRADIUS account of the login'), $admin['user_type'], $admin['id']);
        r2(getUrl(_post('from') === 'dashboard' ? 'dashboard' : 'radius/pppoe-accounts'), 's', Lang::T('Settings Saved Successfully'));
        break;
    case 'pppoe-accounts-move': // a few customers at a time, called again by the page until none are left
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($accountsToken(), (string) _post('token'))) {
            die(json_encode(['ok' => false, 'message' => Lang::T('Invalid or Expired CSRF Token')]));
        }
        if (strtolower((string) $_app_stage) === 'demo') {
            die(json_encode(['ok' => false, 'message' => Lang::T('Disabled in demo mode')]));
        }
        $after = (int) _post('after');
        $one = (int) _post('id');
        $until = time() + 10;
        $moved = 0;
        $errors = [];
        $more = false;
        if (RadiusAccount::ready()) {
            $q = RadiusAccount::customers()->order_by_asc('id');
            foreach (($one ? $q->where('id', $one) : $q->where_gt('id', $after)->limit(200))->find_many() as $c) {
                if (time() >= $until) {
                    $more = true;
                    break;
                }
                $more = !$one;
                $after = (int) $c['id'];
                if (!RadiusAccount::pending($c) && !RadiusAccount::unfinished($c)) {
                    continue;
                }
                $err = RadiusAccount::move($c['id']);
                if ($err === '') {
                    $moved++;
                } else {
                    $errors[] = $c['username'] . ': ' . $err;
                }
            }
        }
        if ($moved) {
            _log('[' . $admin['username'] . ']: ' . $moved . ' customers\' PPPoE accounts moved in FreeRADIUS', $admin['user_type'], $admin['id']);
        }
        die(json_encode(['ok' => true, 'moved' => $moved, 'errors' => $errors, 'after' => $after, 'more' => $more]));

    case 'nas-add':
        $ui->assign('_system_menu', 'radius');
        $ui->assign('_title', "Network Access Server");
        $ui->assign('routers', ORM::for_table('tbl_routers')->find_many());
        $ui->assign('routely_vpn', $routelyVpn());
        $ui->display('admin/radius/nas-add.tpl');
        break;
    case 'nas-add-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('radius/nas-add'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $shortname = _post('shortname');
        $nasname = _post('nasname');
        $secret = _post('secret');
        $ports = _post('ports', null);
        $type = _post('type', 'other');
        $server = _post('server', null);
        $community = _post('community', null);
        $description = _post('description');
        $routers = _post('routers');
        $msg = '';

        if (Validator::Length($shortname, 30, 2) == false) {
            $msg .= 'Name should be between 3 to 30 characters' . '<br>';
        }
        if (empty($ports)) {
            $ports = null;
        }
        if (empty($server)) {
            $server = null;
        }
        if (empty($community)) {
            $community = null;
        }
        if (empty($type)) {
            $type = null;
        }
        $d = ORM::for_table('nas', 'radius')->where('nasname', $nasname)->find_one();
        if ($d) {
            $msg .= 'NAS IP Exists<br>';
        }
        $coa = trim((string) _post('coa'));
        if (!$coaOk($coa)) {
            $msg .= Lang::T('CoA address must look like host:port, such as vpn1.example.com:34567') . '<br>';
        }
        if ($msg == '') {
            require_once $DEVICE_PATH . DIRECTORY_SEPARATOR . "Radius.php";
            $newId = (new Radius())->nasAdd($shortname, $nasname, $ports, $secret, $routers, $description, $type, $server, $community);
            if ($newId > 0) {
                $saved = $saveCoa($newId, $coa);
                if ($saved === 'left') {
                    r2(getUrl('radius/nas-edit/' . $newId), 'w', Lang::T('NAS added, but its CoA address was not saved: Routely moved that forward to a new port. Open Routely, VPN for its address now.'));
                }
                if (!$saved) {
                    r2(getUrl('radius/nas-edit/' . $newId), 'w', Lang::T('NAS added, but its CoA address was not saved (busy). Save it again.'));
                }
                r2(getUrl('radius/nas-list/'), 's', "NAS Added");
            } else {
                r2(getUrl('radius/nas-add/'), 'e', "NAS Added Failed");
            }
        } else {
            r2(getUrl('radius/nas-add'), 'e', $msg);
        }
        break;
    case 'nas-edit':
        $ui->assign('_system_menu', 'radius');
        $ui->assign('_title', "Network Access Server");

        $id  = $routes['2'];
        $d = ORM::for_table('nas', 'radius')->find_one($id);
        if (!$d) {
            $d = ORM::for_table('nas', 'radius')->where_equal('shortname', _get('name'))->find_one();
        }
        if ($d) {
            $ui->assign('routers', ORM::for_table('tbl_routers')->find_many());
            $ui->assign('d', $d);
            $ui->assign('routely_vpn', $routelyVpn());
            $ui->display('admin/radius/nas-edit.tpl');
        } else {
            r2(getUrl('radius/list'), 'e', Lang::T('Account Not Found'));
        }

        break;
    case 'nas-edit-post':
        $id  = $routes['2'];
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('radius/nas-edit/') . (int) $id, 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $shortname = _post('shortname');
        $nasname = _post('nasname');
        $secret = _post('secret');
        $ports = _post('ports', null);
        $type = _post('type', 'other');
        $server = _post('server', null);
        $community = _post('community', null);
        $description = _post('description');
        $routers = _post('routers');
        $msg = '';

        if (Validator::Length($shortname, 30, 2) == false) {
            $msg .= 'Name should be between 3 to 30 characters' . '<br>';
        }
        if (empty($ports)) {
            $ports = null;
        }
        if (empty($server)) {
            $server = null;
        }
        if (empty($community)) {
            $community = null;
        }
        if (empty($type)) {
            $type = null;
        }
        $coa = trim((string) _post('coa'));
        if (!$coaOk($coa)) {
            $msg .= Lang::T('CoA address must look like host:port, such as vpn1.example.com:34567') . '<br>';
        }
        if ($msg == '') {
            require_once $DEVICE_PATH . DIRECTORY_SEPARATOR . "Radius.php";
            if ((new Radius())->nasUpdate($id, $shortname, $nasname, $ports, $secret, $routers, $description, $type, $server, $community)) {
                $saved = $saveCoa($id, $coa);
                if ($saved === 'left') {
                    r2(getUrl('radius/nas-edit/' . $id), 'w', Lang::T('NAS saved, but its CoA address was not saved: Routely moved that forward to a new port. Open Routely, VPN for its address now.'));
                }
                if (!$saved) {
                    r2(getUrl('radius/nas-edit/' . $id), 'w', Lang::T('NAS saved, but its CoA address was not saved (busy). Save it again.'));
                }
                r2(getUrl('radius/list/'), 's', "NAS Saved");
            } else {
                r2(getUrl('radius/nas-add'), 'e', 'NAS NOT Exists');
            }
        } else {
            r2(getUrl('radius/nas-edit/') . (int) $id, 'e', $msg); // back to the NAS being edited, not an empty add form
        }
        break;
    case 'nas-delete':
        $id  = $routes['2'];
        $d = ORM::for_table('nas', 'radius')->find_one($id);
        if ($d) {
            $d->delete();
            $saveCoa($id, ''); // its CoA address goes with it
        } else {
            r2(getUrl('radius/nas-list'), 'e', 'NAS Not found');
        }
    default:
        $ui->assign('_system_menu', 'radius');
        $ui->assign('_title', "Network Access Server");
        $name = _post('name');
        if (empty($name)) {
            $query = ORM::for_table('nas', 'radius');
            $nas = Paginator::findMany($query);
        } else {
            $query = ORM::for_table('nas', 'radius')
                ->where_like('nasname', $search)
                ->where_like('shortname', $search)
                ->where_like('description', $search);
            $nas = Paginator::findMany($query, ['name' => $name]);
        }
        $ui->assign('name', $name);
        $ui->assign('nas', $nas);
        $ui->assign('routely_vpn', $routelyVpn());
        $ui->display('admin/radius/nas.tpl');
}
