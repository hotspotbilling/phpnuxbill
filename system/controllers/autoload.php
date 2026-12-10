<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * used for ajax
 **/

_admin();
$ui->assign('_title', Lang::T('Network'));
$ui->assign('_system_menu', 'network');

$action = $routes['1'];
$ui->assign('_admin', $admin);

/**
 * A customer's online state as a small labelled pill (CustomerOnline's states; styles.css .cust-online): Online,
 * Offline, or Can't check (a router not answering, RADIUS not readable) with the reason as the tooltip; nothing for no active plan.
 */
function autoload_online_badge(array $s)
{
    $labels = ['online' => Lang::T('Online'), 'offline' => Lang::T('Offline'), 'error' => Lang::T("Can't check")];
    if (!isset($labels[$s['state']])) {
        return '';
    }
    $title = htmlspecialchars($s['message'] !== '' ? $s['message'] : $labels[$s['state']], ENT_QUOTES);
    return '<span class="cust-online cust-online--' . $s['state'] . '" title="' . $title . '">' . htmlspecialchars($labels[$s['state']]) . '</span>';
}

switch ($action) {
    case 'pool':
        $routers = _get('routers');
        if (empty($routers)) {
            $d = ORM::for_table('tbl_pool')->find_many();
        } else {
            $d = ORM::for_table('tbl_pool')->where('routers', $routers)->find_many();
        }
        $ui->assign('routers', $routers);
        $ui->assign('d', $d);
        $ui->display('admin/autoload/pool.tpl');
        break;
    case 'bw_name':
        $bw = ORM::for_table('tbl_bandwidth')->select("name_bw")->find_one($routes['2']);
        echo $bw['name_bw'];
        die();
    case 'balance':
        $balance = ORM::for_table('tbl_customers')->select("balance")->find_one($routes['2'])['balance'];
        if ($routes['3'] == '1') {
            echo Lang::moneyFormat($balance);
        } else {
            echo $balance;
        }
        die();
    case 'server':
        $d = ORM::for_table('tbl_routers')->where('enabled', '1')->find_many();
        $ui->assign('d', $d);

        $ui->display('admin/autoload/server.tpl');
        break;
    case 'pppoe_ip_used':
        if (!empty(_get('ip'))) {
            $cs = ORM::for_table('tbl_customers')
                ->select("username")
                ->where_not_equal('id', _get('id'))
                ->where("pppoe_ip", _get('ip'))
                ->findArray();
            if (count($cs) > 0) {
                $c = array_column($cs, 'username');
                die(Lang::T("IP has been used by") . ' : ' . implode(", ", $c));
            }
        }
        die();
    case 'pppoe_username_used':
        if (!empty(_get('u'))) {
            $cs = ORM::for_table('tbl_customers')
                ->select("username")
                ->where_not_equal('id', _get('id'))
                ->where("pppoe_username", _get('u'))
                ->findArray();
            if (count($cs) > 0) {
                $c = array_column($cs, 'username');
                die(Lang::T("Username has been used by") . ' : ' . implode(", ", $c));
            }
        }
        die();
    case 'plan':
        $server = _post('server');
        $jenis = _post('jenis');
        if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            switch ($server) {
                case 'radius':
                    $d = ORM::for_table('tbl_plans')->where('is_radius', 1)->where('type', $jenis)->find_many();
                    break;
                case '':
                    break;
                default:
                    $d = ORM::for_table('tbl_plans')->where('routers', $server)->where('type', $jenis)->find_many();
                    break;
            }
        } else {
            switch ($server) {
                case 'radius':
                    $d = ORM::for_table('tbl_plans')->where('is_radius', 1)->where('type', $jenis)->find_many();
                    break;
                case '':
                    break;
                default:
                    $d = ORM::for_table('tbl_plans')->where('routers', $server)->where('type', $jenis)->find_many();
                    break;
            }
        }
        $ui->assign('d', $d);

        $ui->display('admin/autoload/plan.tpl');
        break;
    case 'customer_is_active':
        // one customer on one plan (their page, the active plans list): from the shared snapshot (CustomerOnline)
        $status = '';
        if ($config['check_customer_online'] == 'yes') {
            $c = ORM::for_table('tbl_customers')->where('username', $routes['2'])->find_one();
            $p = ORM::for_table('tbl_plans')->find_one($routes['3']);
            $status = autoload_online_badge(CustomerOnline::forPlan($c, $p));
        }
        echo $status;
        break;
    case 'customers_online':
        // the customer list: everyone on the page at once (ids=1,2,3), as JSON; the Online tab's count with it
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if ($config['check_customer_online'] != 'yes') {
            die(json_encode(['enabled' => false]));
        }
        // mode=customers: ids are customers (the customer list); mode=recharges: plans (the active customers list, a row a
        // plan). ids may be empty (a page with no rows: the count alone)
        $byRecharge = _get('mode') === 'recharges';
        $ids = array_slice(array_filter(array_map('intval', explode(',', (string) _get('ids')))), 0, 1000);
        $states = [];
        foreach (($byRecharge ? CustomerOnline::recharges($ids) : CustomerOnline::statuses($ids)) as $id => $st) {
            $states[$id] = ['state' => $st['state'], 'message' => $st['message'], 'html' => autoload_online_badge($st)];
        }
        die(json_encode(['enabled' => true, 'states' => (object) $states, 'online' => _get('count') ? count($byRecharge ? CustomerOnline::onlineRechargeIds() : CustomerOnline::onlineIds()) : null]));
    case 'plan_is_active':
        // the customer's plans (the customer list); whether they are online is shown beside their status (customers_online)
        $ds = ORM::for_table('tbl_user_recharges')->where('customer_id', $routes['2'])->find_array();
        if ($ds) {
            $ps = [];
            foreach ($ds as $d) {
                $title = htmlspecialchars('Expired ' . Lang::dateAndTimeFormat($d['expiration'], $d['time']), ENT_QUOTES);
                $ps[] = '<span class="label ' . ($d['status'] == 'on' ? 'label-primary' : 'label-danger') . ' m-1" title="' . $title . '">' . htmlspecialchars($d['namebp']) . '</span>';
            }
            echo implode("<br>", $ps);
        } else {
            die('');
        }
        break;
    case 'customer_select2':

        $s = _get('s');
        if (!is_string($s) || $s === '') {
            $c = ORM::for_table('tbl_customers')->limit(30)->find_many();
        } else {
            // bound value: addslashes is not a safe way to put text into SQL
            $like = '%' . addcslashes($s, '\\%_') . '%';
            $c = ORM::for_table('tbl_customers')->where_raw('(`username` LIKE ? OR `fullname` LIKE ? OR `phonenumber` LIKE ? OR `email` LIKE ?)', [$like, $like, $like, $like])->limit(30)->find_many();
        }
        header('Content-Type: application/json');
        $json = [];
        foreach ($c as $cust) {
            $json[] = [
                'id' => $cust['id'],
                'text' => $cust['username'] . ' - ' . $cust['fullname'] . ' - ' . $cust['email']
            ];
        }
        echo json_encode(['results' => $json]);
        die();
    default:
        $ui->display('admin/404.tpl');
}
