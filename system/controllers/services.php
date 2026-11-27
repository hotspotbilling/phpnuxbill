<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/
_admin();
$ui->assign('_title', Lang::T('Hotspot Plans'));
$ui->assign('_system_menu', 'services');

$action = $routes['1'];
$ui->assign('_admin', $admin);

if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
    _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
}

// A plan saved with a router: the router is checked to still be there under the same lock the router page takes to delete or
// rename one (routers.php $endpointLock), so a plan cannot be saved pointing at a router that a delete running at the same time
// removes. The lock is held until the plan has also been sent to its device, so the router's name still means the router that
// was checked while the device looks it up (a rename, or a name taken over by another router, waits until then).
// $routerLock(true, back) takes the lock (back with an error when the routers are busy), $routerLock(false) lets it go.
$routerLock = function ($on, $back = null) {
    $db = ORM::getDb();
    if (!$on) {
        try { $db->query("SELECT RELEASE_LOCK('phpnuxbill_router_endpoint')"); } catch (Throwable $e) { /* released when the request ends */ }
        return;
    }
    try {
        $got = (int) $db->query("SELECT GET_LOCK('phpnuxbill_router_endpoint', 15)")->fetchColumn() === 1;
    } catch (Throwable $e) {
        $got = false;
    }
    if (!$got) {
        r2($back, 'e', Lang::T('The routers are being changed right now. Try again in a moment.'));
    }
};
// With the lock held: the plan's router is still there (the lock is let go and the admin sent back when it is not).
$planRouterCheck = function ($plan, $back) use ($routerLock) {
    // A RADIUS or balance plan uses no router, whatever its routers column holds; any other plan is checked by name,
    // even a router that happens to be called "radius" or "balance".
    if (!empty($plan['is_radius']) || strcasecmp((string) $plan['type'], 'Balance') === 0) {
        return;
    }
    $name = (string) $plan['routers'];
    if ($name === '') {
        return; // no router chosen: nothing to check
    }
    if (!ORM::for_table('tbl_routers')->where('name', $name)->find_one()) {
        $routerLock(false);
        r2($back, 'e', Lang::T('Router not found'));
    }
};
// $planRouterLock(plan, back) takes the lock and checks (a plan that uses no router takes none); $planRouterLock(null) lets
// it go, after the save and the device's update.
$planRouterLock = function ($plan, $back = null) use ($routerLock, $planRouterCheck) {
    if ($plan === null) {
        $routerLock(false);
        return;
    }
    if (!empty($plan['is_radius']) || strcasecmp((string) $plan['type'], 'Balance') === 0 || (string) $plan['routers'] === '') {
        return;
    }
    $routerLock(true, $back);
    $planRouterCheck($plan, $back);
};

// The router's profile follows the plan's name. When the device call fails after the plan was saved, the name the router still
// has (X) is kept in tbl_appconfig, so the next save (X changed to Y, then Y saved again) tells the device to change X to Y
// instead of Y to Y; the note goes when a device call succeeds.
$planUpdateDevice = function ($d, $old) {
    $key = 'plan_rename_pending_' . (int) $d['id'];
    $note = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
    $from = $old;
    if ($note) {
        $saved = json_decode((string) $note['value'], true);
        if (is_array($saved) && isset($saved['name_plan'])) {
            $from = ORM::for_table('tbl_plans')->create();
            foreach ($saved as $k => $v) {
                if ($k !== '__target') {
                    $from->$k = $v;
                }
            }
        }
    }
    try {
        (new $d['device'])->update_plan($from, $d);
    } catch (Throwable $e) {
        if ((int) $e->getCode() === 409) {
            // the new name is a profile on the router that this plan did not make: no note is written (its __target would let a
            // later save overwrite that profile), and the plan gets its old name back, so a later save does not look that profile
            // up under its own name and change it as if it were the plan's
            if ((string) $old['name_plan'] !== (string) $d['name_plan']) {
                $d->name_plan = $old['name_plan'];
                $d->save();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
            }
            throw $e;
        }
        if (!$note) {
            $note = ORM::for_table('tbl_appconfig')->create();
            $note->setting = $key;
            // the note says which profile name it was made for (Package::renameAuthorized): it never authorises another one
            $note->value = json_encode($old->as_array() + ['__target' => (string) $d['name_plan']]);
            $note->save();
        }
        throw $e;
    }
    if ($note) {
        $note->delete();
    }
};

// Live mode, before an edit is saved: true when the plan's driver cannot run. Resolved as at run time (DeviceLoader): a blank device
// is filled from the plan's type first, and a name the loader does not know is refused even if a file of that name exists
$planDeviceMissing = function ($d) {
    Package::getDevice($d, false);
    $slug = (string) $d['device'];
    return $slug === '' || DeviceLoader::runFile($slug) === null;
};

// A new plan's profile is sent with the router's answer read: a refusal is said to the admin (the plan is saved already, Sync
// sends it again), never reported as a plain success. The router lock is let go either way. Returns the error, or null.
$planAddDevice = function ($d) use ($planRouterLock) {
    try {
        (new $d['device'])->add_plan($d, true);
    } catch (Throwable $e) {
        $planRouterLock(null);
        return $e->getMessage();
    }
    return null;
};

// The plan a plan falls back to when it expires is applied to the customer's account on this plan's router (the devices put its
// profile there): it must be a plan of that same router (or RADIUS for a RADIUS plan), as the edit form lists them. '' when it is.
$planExpiredCheck = function ($d, $expiredId) {
    if ((int) $expiredId <= 0) {
        return '';
    }
    $e = ORM::for_table('tbl_plans')->find_one((int) $expiredId);
    if (!$e || (int) $e['id'] === (int) $d['id']) {
        return Lang::T('The expired plan was not found') . '<br>';
    }
    // and of the same type (a Hotspot plan falls back to a Hotspot plan): the device applies it as its own kind of account
    $sameKind = (string) $e['type'] === (string) $d['type']
        && (!empty($d['is_radius']) ? !empty($e['is_radius']) : (empty($e['is_radius']) && (string) $e['routers'] === (string) $d['routers']));
    return $sameKind ? '' : Lang::T('The expired plan must be of the same type and on the same router as this plan') . '<br>';
};

switch ($action) {
    case 'sync':
        set_time_limit(-1);
        $types = ['hotspot' => 'Hotspot', 'pppoe' => 'PPPOE', 'vpn' => 'VPN'];
        $kind = (string) $routes['2'];
        if (!isset($types[$kind])) {
            r2(getUrl('services/hotspot'), 'w', 'Unknown command');
        }
        // it writes to the routers: only from the list page's own link (the session's token), never from a link elsewhere
        if (!Csrf::check(_req('csrf_token'))) {
            r2(getUrl('services/' . $kind), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $plans = ORM::for_table('tbl_plans')->where('type', $types[$kind])->find_many();
        $log = '';
        foreach ($plans as $plan) {
            $dvc = Package::getDevice($plan);
            if ($_app_stage == 'demo') {
                continue;
            }
            $label = htmlspecialchars($plan['name_plan'] . ', ' . $plan['device'], ENT_QUOTES);
            if (!file_exists($dvc)) {
                $log .= "FAILED : $label | Device Not Found<br>";
                continue;
            }
            // each plan on its own: the router's answer is read (a refusal is a failure, a profile already there is done), and a
            // router that cannot be reached fails that plan only, the next ones are still sent
            try {
                require_once $dvc;
                (new $plan['device'])->add_plan($plan, true);
                $log .= "DONE : $label<br>";
            } catch (Throwable $e) {
                if (stripos($e->getMessage(), 'already have') !== false) {
                    $log .= "DONE : $label<br>"; // the profile is on the router already
                } else {
                    $log .= "FAILED : $label | " . htmlspecialchars($e->getMessage(), ENT_QUOTES) . "<br>";
                }
            }
        }
        r2(getUrl('services/' . $kind), strpos($log, 'FAILED') === false ? 's' : 'w', $log);
    case 'hotspot':
        $name = _req('name');
        $type1 = _req('type1');
        $type2 = _req('type2');
        $type3 = _req('type3');
        $bandwidth = _req('bandwidth');
        $valid = _req('valid');
        $device = _req('device');
        $status = _req('status');
        $router = _req('router');
        $ui->assign('type1', $type1);
        $ui->assign('type2', $type2);
        $ui->assign('type3', $type3);
        $ui->assign('bandwidth', $bandwidth);
        $ui->assign('valid', $valid);
        $ui->assign('device', $device);
        $ui->assign('status', $status);
        $ui->assign('name', $name);
        $ui->assign('router', $router);

        $append_url = "&type1=" . urlencode($type1)
            . "&type2=" . urlencode($type2)
            . "&type3=" . urlencode($type3)
            . "&bandwidth=" . urlencode($bandwidth)
            . "&valid=" . urlencode($valid)
            . "&device=" . urlencode($device)
            . "&status=" . urlencode($status)
            . "&router=" . urlencode($router);

        $bws = ORM::for_table('tbl_plans')->distinct()->select("id_bw")->where('tbl_plans.type', 'Hotspot')->findArray();
        $ids = array_column($bws, 'id_bw');
        if (count($ids)) {
            $ui->assign('bws', ORM::for_table('tbl_bandwidth')->select("id")->select('name_bw')->where_id_in($ids)->findArray());
        } else {
            $ui->assign('bws', []);
        }
        $ui->assign('type2s', ORM::for_table('tbl_plans')->getEnum("plan_type"));
        $ui->assign('type3s', ORM::for_table('tbl_plans')->getEnum("typebp"));
        $ui->assign('valids', ORM::for_table('tbl_plans')->getEnum("validity_unit"));
        $ui->assign('routers', array_column(ORM::for_table('tbl_plans')->distinct()->select("routers")->where('tbl_plans.type', 'Hotspot')->whereNotEqual('routers', '')->findArray(), 'routers'));
        $devices = [];
        $devices = DeviceLoader::names();
        $ui->assign('devices', $devices);
        $query = ORM::for_table('tbl_bandwidth')
            ->left_outer_join('tbl_plans', array('tbl_bandwidth.id', '=', 'tbl_plans.id_bw'))
            ->where('tbl_plans.type', 'Hotspot');

        if (!empty($type1)) {
            $query->where('tbl_plans.prepaid', $type1);
        }
        if (!empty($type2)) {
            $query->where('tbl_plans.plan_type', $type2);
        }
        if (!empty($type3)) {
            $query->where('tbl_plans.typebp', $type3);
        }
        if (!empty($bandwidth)) {
            $query->where('tbl_plans.id_bw', $bandwidth);
        }
        if (!empty($valid)) {
            $query->where('tbl_plans.validity_unit', $valid);
        }
        if (!empty($router)) {
            if ($router == 'radius') {
                $query->where('tbl_plans.is_radius', '1');
            } else {
                $query->where('tbl_plans.routers', $router);
            }
        }
        if (!empty($device)) {
            $query->where('tbl_plans.device', $device);
        }
        if (in_array($status, ['0', '1'])) {
            $query->where('tbl_plans.enabled', $status);
        }
        if ($name != '') {
            $query->where_like('tbl_plans.name_plan', '%' . $name . '%');
        }
        $d = Paginator::findMany($query, ['name' => $name], 20, $append_url);
        $ui->assign('d', $d);
        run_hook('view_list_plans'); #HOOK
        $ui->display('admin/hotspot/list.tpl');
        break;
    case 'add':
        $d = ORM::for_table('tbl_bandwidth')->find_many();
        $ui->assign('d', $d);
        $r = ORM::for_table('tbl_routers')->find_many();
        $ui->assign('r', $r);
        $devices = [];
        $devices = DeviceLoader::names();
        $ui->assign('devices', $devices);
        run_hook('view_add_plan'); #HOOK
        $ui->display('admin/hotspot/add.tpl');
        break;

    case 'edit':
        $id = $routes['2'];
        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            if (empty($d['device'])) {
                if ($d['is_radius']) {
                    $d->device = 'Radius';
                } else {
                    $d->device = 'MikrotikHotspot';
                }
                $d->save();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
            }
            $ui->assign('d', $d);
            $b = ORM::for_table('tbl_bandwidth')->find_many();
            $ui->assign('b', $b);
            $devices = [];
            $devices = DeviceLoader::names();
            $ui->assign('devices', $devices);
            //select expired plan
            if ($d['is_radius']) {
                $exps = ORM::for_table('tbl_plans')->selects('id', 'name_plan')->where('type', 'Hotspot')->where("is_radius", 1)->findArray();
            } else {
                $exps = ORM::for_table('tbl_plans')->selects('id', 'name_plan')->where('type', 'Hotspot')->where("routers", $d['routers'])->findArray();
            }
            $ui->assign('exps', $exps);
            run_hook('view_edit_plan'); #HOOK
            $ui->display('admin/hotspot/edit.tpl');
        } else {
            r2(getUrl('services/hotspot'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'delete':
        $id = $routes['2'];

        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            run_hook('delete_plan'); #HOOK
            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    (new $d['device'])->remove_plan($d);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $d->delete();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            r2(getUrl('services/hotspot'), 's', Lang::T('Data Deleted Successfully'));
        }
        break;

    case 'add-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/add'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $name = _post('name');
        $plan_type = _post('plan_type'); //Personal / Business
        $radius = _post('radius');
        $typebp = _post('typebp');
        $limit_type = _post('limit_type');
        $time_limit = (int) _post('time_limit'); // integer columns: a strict MySQL refuses ''
        $time_unit = _post('time_unit');
        $data_limit = (int) _post('data_limit');
        $data_unit = _post('data_unit');
        $id_bw = _post('id_bw');
        $price = _post('price');
        $sharedusers = max(1, (int) _post('sharedusers', 1)); // 0 would turn every login away
        $validity = _post('validity');
        $validity_unit = _post('validity_unit');
        $routers = _post('routers');
        $device = _post('device');
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');
        $expired_date = _post('expired_date');

        $msg = '';
        if (Validator::UnsignedNumber($validity) == false) {
            $msg .= 'The validity must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '' or $id_bw == '' or $price == '' or $validity == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }
        if (empty($radius)) {
            if ($routers == '') {
                $msg .= Lang::T('All field is required') . '<br>';
            }
        }
        $d = ORM::for_table('tbl_plans')->where('name_plan', $name)->where('type', 'Hotspot')->find_one();
        if ($d) {
            $msg .= Lang::T('Name Plan Already Exist') . '<br>';
        }

        run_hook('add_plan'); #HOOK

        if ($msg == '') {
            // Create new plan
            $d = ORM::for_table('tbl_plans')->create();
            $d->name_plan = $name;
            $d->id_bw = $id_bw;
            $d->price = $price; // Set price with or without tax based on configuration
            $d->type = 'Hotspot';
            $d->typebp = $typebp;
            $d->plan_type = $plan_type;
            $d->limit_type = $limit_type;
            $d->time_limit = $time_limit;
            $d->time_unit = $time_unit;
            $d->data_limit = $data_limit;
            $d->data_unit = $data_unit;
            $d->validity = $validity;
            $d->validity_unit = $validity_unit;
            $d->shared_users = $sharedusers;
            if (!empty($radius)) {
                $d->is_radius = 1;
                $d->routers = '';
            } else {
                $d->is_radius = 0;
                $d->routers = $routers;
            }
            $d->enabled = $enabled;
            $d->prepaid = $prepaid;
            $d->device = $device;
            if ($prepaid == 'no') {
                if ($expired_date > 28 || $expired_date < 1) {
                    $expired_date = 20;
                }
                $d->expired_date = $expired_date;
            } else {
                $d->expired_date = 20;
            }
            $planRouterLock($d, getUrl('services/add'));
            $d->save();

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    if (($addErr = $planAddDevice($d)) !== null) {
                        r2(getUrl('services/edit/') . $d->id(), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the router refused the profile') . ': ' . htmlspecialchars($addErr, ENT_QUOTES) . '. ' . Lang::T('Fix it on the router, then use Sync.'));
                    }
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $planRouterLock(null); // held until the device has the plan
            r2(getUrl('services/edit/') . $d->id(), 's', Lang::T('Data Created Successfully'));
        } else {
            r2(getUrl('services/add'), 'e', $msg);
        }
        break;


    case 'edit-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/edit/') . (int) _post('id'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $id = _post('id');
        $name = _post('name');
        $plan_type = _post('plan_type');
        $id_bw = _post('id_bw');
        $typebp = _post('typebp');
        $price = _post('price');
        $price_old = _post('price_old');
        $limit_type = _post('limit_type');
        $time_limit = (int) _post('time_limit'); // integer columns: a strict MySQL refuses ''
        $time_unit = _post('time_unit');
        $data_limit = (int) _post('data_limit');
        $data_unit = _post('data_unit');
        $sharedusers = max(1, (int) _post('sharedusers', 1)); // 0 would turn every login away
        $validity = _post('validity');
        $validity_unit = _post('validity_unit');
        $plan_expired = (int) _post('plan_expired', 0);
        $device = _post('device');
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');
        $routers = _post('routers');
        $on_login = _post('on_login');
        $on_logout = _post('on_logout');
        $expired_date = _post('expired_date');
        $msg = '';
        if (Validator::UnsignedNumber($validity) == false) {
            $msg .= 'The validity must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '' or $id_bw == '' or $price == '' or $validity == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }
        // the lock first, and then the plan and its old snapshot: what is checked, saved and sent to the device is the plan as
        // it is now, a router rename or delete (which takes the same lock) coming wholly before or after it
        // a RADIUS plan uses no router: it takes no router lock. Read first to tell, and read again under the lock
        $pre = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if (!$pre || (empty($pre['is_radius']) && strcasecmp((string) $pre['type'], 'Balance') !== 0)) {
            $routerLock(true, getUrl('services/edit/') . (int) _post('id'));
        }
        $d = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        $old = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if ($d) {
            $msg .= $planExpiredCheck($d, $plan_expired);
        }
        if ($d) {
        } else {
            $msg .= Lang::T('Data Not Found') . '<br>';
        }

        if ($price_old <= $price) {
            $price_old = '';
        }

        run_hook('edit_plan'); #HOOK
        if ($msg == '') {
            $b = ORM::for_table('tbl_bandwidth')->where('id', $id_bw)->find_one();
            if ($b['rate_down_unit'] == 'Kbps') {
                $unitdown = 'K';
                $raddown = '000';
            } else {
                $unitdown = 'M';
                $raddown = '000000';
            }
            if ($b['rate_up_unit'] == 'Kbps') {
                $unitup = 'K';
                $radup = '000';
            } else {
                $unitup = 'M';
                $radup = '000000';
            }
            $rate = $b['rate_up'] . $unitup . "/" . $b['rate_down'] . $unitdown;
            $radiusRate = $b['rate_up'] . $radup . '/' . $b['rate_down'] . $raddown . '/' . $b['burst'];

            $rate = trim($rate . " " . $b['burst']);

            $d->name_plan = $name;
            $d->id_bw = $id_bw;
            $d->price = $price; // Set price with or without tax based on configuration
            $d->price_old = $price_old;
            $d->typebp = $typebp;
            $d->limit_type = $limit_type;
            $d->time_limit = $time_limit;
            $d->time_unit = $time_unit;
            $d->data_limit = $data_limit;
            $d->plan_type = $plan_type;
            $d->data_unit = $data_unit;
            $d->validity = $validity;
            $d->validity_unit = $validity_unit;
            $d->shared_users = $sharedusers;
            $d->plan_expired = $plan_expired;
            $d->enabled = $enabled;
            $d->prepaid = $prepaid;
            $d->on_login = $on_login;
            $d->on_logout = $on_logout;
            $d->device = $device;
            if ($prepaid == 'no') {
                if ($expired_date > 28 || $expired_date < 1) {
                    $expired_date = 20;
                }
                $d->expired_date = $expired_date;
            } else {
                $d->expired_date = 20;
            }
            // the router the plan names now (the lock is held) must still be there
            $planRouterCheck($d, getUrl('services/edit/') . (int) _post('id'));
            // live mode: the device driver must be there before the change is saved, or the rename would be saved and reported as done
            if (strcasecmp((string) $_app_stage, 'demo') !== 0 && $planDeviceMissing($d)) {
                $routerLock(false);
                r2(getUrl('services/edit/') . (int) _post('id'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $d['device'], ENT_QUOTES) . '. ' . Lang::T('Nothing was saved'));
            }
            $d->save();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    $planUpdateDevice($d, $old);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $routerLock(false); // held until the device has the change
            r2(getUrl('services/hotspot'), 's', Lang::T('Data Updated Successfully'));
        } else {
            $routerLock(false);
            r2(getUrl('services/edit/') . $id, 'e', $msg);
        }
        break;

    case 'pppoe':
        $ui->assign('_title', Lang::T('PPPOE Plans'));

        $name = _post('name');
        $name = _req('name');
        $type1 = _req('type1');
        $type2 = _req('type2');
        $type3 = _req('type3');
        $bandwidth = _req('bandwidth');
        $valid = _req('valid');
        $device = _req('device');
        $status = _req('status');
        $router = _req('router');
        $ui->assign('type1', $type1);
        $ui->assign('type2', $type2);
        $ui->assign('type3', $type3);
        $ui->assign('bandwidth', $bandwidth);
        $ui->assign('valid', $valid);
        $ui->assign('device', $device);
        $ui->assign('status', $status);
        $ui->assign('name', $name);
        $ui->assign('router', $router);

        $append_url = "&type1=" . urlencode($type1)
            . "&type2=" . urlencode($type2)
            . "&type3=" . urlencode($type3)
            . "&bandwidth=" . urlencode($bandwidth)
            . "&valid=" . urlencode($valid)
            . "&device=" . urlencode($device)
            . "&status=" . urlencode($status)
            . "&router=" . urlencode($router);

        $bws = ORM::for_table('tbl_plans')->distinct()->select("id_bw")->where('tbl_plans.type', 'PPPOE')->findArray();
        $ids = array_column($bws, 'id_bw');
        if (count($ids)) {
            $ui->assign('bws', ORM::for_table('tbl_bandwidth')->select("id")->select('name_bw')->where_id_in($ids)->findArray());
        } else {
            $ui->assign('bws', []);
        }
        $ui->assign('type2s', ORM::for_table('tbl_plans')->getEnum("plan_type"));
        $ui->assign('type3s', ORM::for_table('tbl_plans')->getEnum("typebp"));
        $ui->assign('valids', ORM::for_table('tbl_plans')->getEnum("validity_unit"));
        $ui->assign('routers', array_column(ORM::for_table('tbl_plans')->distinct()->select("routers")->whereNotEqual('routers', '')->findArray(), 'routers'));
        $devices = [];
        $devices = DeviceLoader::names();
        $ui->assign('devices', $devices);
        $query = ORM::for_table('tbl_bandwidth')
            ->left_outer_join('tbl_plans', array('tbl_bandwidth.id', '=', 'tbl_plans.id_bw'))
            ->where('tbl_plans.type', 'PPPOE');
        if (!empty($type1)) {
            $query->where('tbl_plans.prepaid', $type1);
        }
        if (!empty($type2)) {
            $query->where('tbl_plans.plan_type', $type2);
        }
        if (!empty($type3)) {
            $query->where('tbl_plans.typebp', $type3);
        }
        if (!empty($bandwidth)) {
            $query->where('tbl_plans.id_bw', $bandwidth);
        }
        if (!empty($valid)) {
            $query->where('tbl_plans.validity_unit', $valid);
        }
        if (!empty($router)) {
            if ($router == 'radius') {
                $query->where('tbl_plans.is_radius', '1');
            } else {
                $query->where('tbl_plans.routers', $router);
            }
        }
        if (!empty($device)) {
            $query->where('tbl_plans.device', $device);
        }
        if (in_array($status, ['0', '1'])) {
            $query->where('tbl_plans.enabled', $status);
        }
        if ($name != '') {
            $query->where_like('tbl_plans.name_plan', '%' . $name . '%');
        }
        $d = Paginator::findMany($query, ['name' => $name], 20, $append_url);

        $ui->assign('d', $d);
        run_hook('view_list_ppoe'); #HOOK
        $ui->display('admin/pppoe/list.tpl');
        break;

    case 'pppoe-add':
        $ui->assign('_title', Lang::T('PPPOE Plans'));
        $d = ORM::for_table('tbl_bandwidth')->find_many();
        $ui->assign('d', $d);
        $r = ORM::for_table('tbl_routers')->find_many();
        $ui->assign('r', $r);
        $devices = [];
        $devices = DeviceLoader::names();
        $ui->assign('devices', $devices);
        run_hook('view_add_ppoe'); #HOOK
        $ui->display('admin/pppoe/add.tpl');
        break;

    case 'pppoe-edit':
        $ui->assign('_title', Lang::T('PPPOE Plans'));
        $id = $routes['2'];
        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            if (empty($d['device'])) {
                if ($d['is_radius']) {
                    $d->device = 'Radius';
                } else {
                    $d->device = 'MikrotikPppoe';
                }
                $d->save();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
            }
            $ui->assign('d', $d);
            $p = ORM::for_table('tbl_pool')->where('routers', ($d['is_radius']) ? 'radius' : $d['routers'])->find_many();
            $ui->assign('p', $p);
            $b = ORM::for_table('tbl_bandwidth')->find_many();
            $ui->assign('b', $b);
            $r = [];
            if ($d['is_radius']) {
                $r = ORM::for_table('tbl_routers')->find_many();
            }
            $ui->assign('r', $r);
            $devices = [];
            $devices = DeviceLoader::names();
            $ui->assign('devices', $devices);
            //select expired plan
            if ($d['is_radius']) {
                $exps = ORM::for_table('tbl_plans')->selects('id', 'name_plan')->where('type', 'PPPOE')->where("is_radius", 1)->findArray();
            } else {
                $exps = ORM::for_table('tbl_plans')->selects('id', 'name_plan')->where('type', 'PPPOE')->where("routers", $d['routers'])->findArray();
            }
            $ui->assign('exps', $exps);
            run_hook('view_edit_ppoe'); #HOOK
            $ui->display('admin/pppoe/edit.tpl');
        } else {
            r2(getUrl('services/pppoe'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'pppoe-delete':
        $id = $routes['2'];

        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            run_hook('delete_ppoe'); #HOOK

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    (new $d['device'])->remove_plan($d);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $d->delete();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            r2(getUrl('services/pppoe'), 's', Lang::T('Data Deleted Successfully'));
        }
        break;

    case 'pppoe-add-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/pppoe-add'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $name = _post('name_plan');
        $plan_type = _post('plan_type');
        $radius = _post('radius');
        $id_bw = _post('id_bw');
        $price = _post('price');
        $validity = _post('validity');
        $validity_unit = _post('validity_unit');
        $routers = _post('routers');
        $device = _post('device');
        $pool = _post('pool_name');
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');
        $expired_date = _post('expired_date');


        $msg = '';
        if (Validator::UnsignedNumber($validity) == false) {
            $msg .= 'The validity must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '' or $id_bw == '' or $price == '' or $validity == '' or $pool == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }
        if (empty($radius)) {
            if ($routers == '') {
                $msg .= Lang::T('All field is required') . '<br>';
            }
        }

        $d = ORM::for_table('tbl_plans')->where('name_plan', $name)->find_one();
        if ($d) {
            $msg .= Lang::T('Name Plan Already Exist') . '<br>';
        }
        run_hook('add_ppoe'); #HOOK
        if ($msg == '') {
            $b = ORM::for_table('tbl_bandwidth')->where('id', $id_bw)->find_one();
            if ($b['rate_down_unit'] == 'Kbps') {
                $unitdown = 'K';
                $raddown = '000';
            } else {
                $unitdown = 'M';
                $raddown = '000000';
            }
            if ($b['rate_up_unit'] == 'Kbps') {
                $unitup = 'K';
                $radup = '000';
            } else {
                $unitup = 'M';
                $radup = '000000';
            }
            $rate = $b['rate_up'] . $unitup . "/" . $b['rate_down'] . $unitdown;
            $radiusRate = $b['rate_up'] . $radup . '/' . $b['rate_down'] . $raddown . '/' . $b['burst'];
            $rate = trim($rate . " " . $b['burst']);
            $d = ORM::for_table('tbl_plans')->create();
            $d->type = 'PPPOE';
            $d->name_plan = $name;
            $d->id_bw = $id_bw;
            $d->price = $price;
            $d->plan_type = $plan_type;
            $d->validity = $validity;
            $d->validity_unit = $validity_unit;
            $d->pool = $pool;
            if (!empty($radius)) {
                $d->is_radius = 1;
                $d->routers = '';
            } else {
                $d->is_radius = 0;
                $d->routers = $routers;
            }
            if ($prepaid == 'no') {
                if ($expired_date > 28 || $expired_date < 1) {
                    $expired_date = 20;
                }
                $d->expired_date = $expired_date;
            } else {
                $d->expired_date = 0;
            }
            $d->enabled = $enabled;
            $d->prepaid = $prepaid;
            $d->device = $device;
            $planRouterLock($d, getUrl('services/pppoe-add'));
            $d->save();

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    if (($addErr = $planAddDevice($d)) !== null) {
                        r2(getUrl('services/pppoe'), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the router refused the profile') . ': ' . htmlspecialchars($addErr, ENT_QUOTES) . '. ' . Lang::T('Fix it on the router, then use Sync.'));
                    }
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $planRouterLock(null); // held until the device has the plan
            r2(getUrl('services/pppoe'), 's', Lang::T('Data Created Successfully'));
        } else {
            r2(getUrl('services/pppoe-add'), 'e', $msg);
        }
        break;

    case 'edit-pppoe-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/pppoe-edit/') . (int) _post('id'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $id = _post('id');
        $plan_type = _post('plan_type');
        $name = _post('name_plan');
        $id_bw = _post('id_bw');
        $price = _post('price');
        $price_old = _post('price_old');
        $validity = _post('validity');
        $validity_unit = _post('validity_unit');
        $routers = _post('routers');
        $device = _post('device');
        $pool = _post('pool_name');
        $plan_expired = (int) _post('plan_expired', 0);
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');
        $expired_date = _post('expired_date');
        $on_login = _post('on_login');
        $on_logout = _post('on_logout');

        $msg = '';
        if (Validator::UnsignedNumber($validity) == false) {
            $msg .= 'The validity must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '' or $id_bw == '' or $price == '' or $validity == '' or $pool == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }

        if ($price_old <= $price) {
            $price_old = '';
        }

        // the lock first, and then the plan and its old snapshot: what is checked, saved and sent to the device is the plan as
        // it is now, a router rename or delete (which takes the same lock) coming wholly before or after it
        // a RADIUS plan uses no router: it takes no router lock. Read first to tell, and read again under the lock
        $pre = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if (!$pre || (empty($pre['is_radius']) && strcasecmp((string) $pre['type'], 'Balance') !== 0)) {
            $routerLock(true, getUrl('services/pppoe-edit/') . (int) _post('id'));
        }
        $d = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        $old = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if ($d) {
            $msg .= $planExpiredCheck($d, $plan_expired);
        }
        // the router cannot be changed after the package is saved: it stays as the database has it (read under the lock, so a
        // rename is followed). The form sends it back as shown; a value left out keeps it, and a different one is refused
        if ($d && empty($d['is_radius']) && $routers !== '' && (string) $routers !== (string) $d['routers']) { // (a RADIUS plan has no router: its form may send one)
            $msg .= Lang::T('The router assignment changed while this form was open. Reload the page and try again.') . '<br>';
        }
        if ($d) {
        } else {
            $msg .= Lang::T('Data Not Found') . '<br>';
        }
        run_hook('edit_ppoe'); #HOOK
        if ($msg == '') {
            $b = ORM::for_table('tbl_bandwidth')->where('id', $id_bw)->find_one();
            if ($b['rate_down_unit'] == 'Kbps') {
                $unitdown = 'K';
                $raddown = '000';
            } else {
                $unitdown = 'M';
                $raddown = '000000';
            }
            if ($b['rate_up_unit'] == 'Kbps') {
                $unitup = 'K';
                $radup = '000';
            } else {
                $unitup = 'M';
                $radup = '000000';
            }
            $rate = $b['rate_up'] . $unitup . "/" . $b['rate_down'] . $unitdown;
            $radiusRate = $b['rate_up'] . $radup . '/' . $b['rate_down'] . $raddown . '/' . $b['burst'];
            $rate = trim($rate . " " . $b['burst']);

            $d->name_plan = $name;
            $d->id_bw = $id_bw;
            $d->price = $price;
            $d->price_old = $price_old;
            $d->plan_type = $plan_type;
            $d->validity = $validity;
            $d->validity_unit = $validity_unit;
            $d->pool = $pool;
            $d->plan_expired = $plan_expired;
            $d->enabled = $enabled;
            $d->prepaid = $prepaid;
            $d->device = $device;
            $d->on_login = $on_login;
            $d->on_logout = $on_logout;
            if ($prepaid == 'no') {
                if ($expired_date > 28 || $expired_date < 1) {
                    $expired_date = 20;
                }
                $d->expired_date = $expired_date;
            } else {
                $d->expired_date = 0;
            }
            // the router the plan names now (the lock is held) must still be there
            $planRouterCheck($d, getUrl('services/pppoe-edit/') . (int) _post('id'));
            // live mode: the device driver must be there before the change is saved, or the rename would be saved and reported as done
            if (strcasecmp((string) $_app_stage, 'demo') !== 0 && $planDeviceMissing($d)) {
                $routerLock(false);
                r2(getUrl('services/pppoe-edit/') . (int) _post('id'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $d['device'], ENT_QUOTES) . '. ' . Lang::T('Nothing was saved'));
            }
            $d->save();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    $planUpdateDevice($d, $old);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $routerLock(false); // held until the device has the change
            r2(getUrl('services/pppoe'), 's', Lang::T('Data Updated Successfully'));
        } else {
            $routerLock(false);
            r2(getUrl('services/pppoe-edit/') . $id, 'e', $msg);
        }
        break;
    case 'balance':
        $ui->assign('_title', Lang::T('Balance Plans'));
        $name = _post('name');
        if ($name != '') {
            $query = ORM::for_table('tbl_plans')->where('tbl_plans.type', 'Balance')->where_like('tbl_plans.name_plan', '%' . $name . '%');
            $d = Paginator::findMany($query, ['name' => $name]);
        } else {
            $query = ORM::for_table('tbl_plans')->where('tbl_plans.type', 'Balance');
            $d = Paginator::findMany($query);
        }

        $ui->assign('d', $d);
        run_hook('view_list_balance'); #HOOK
        $ui->display('admin/balance/list.tpl');
        break;
    case 'balance-add':
        $ui->assign('_title', Lang::T('Balance Plans'));
        run_hook('view_add_balance'); #HOOK
        $ui->display('admin/balance/add.tpl');
        break;
    case 'balance-edit':
        $ui->assign('_title', Lang::T('Balance Plans'));
        $id = $routes['2'];
        $d = ORM::for_table('tbl_plans')->find_one($id);
        $ui->assign('d', $d);
        run_hook('view_edit_balance'); #HOOK
        $ui->display('admin/balance/edit.tpl');
        break;
    case 'balance-delete':
        $id = $routes['2'];

        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            run_hook('delete_balance'); #HOOK
            $d->delete();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
            r2(getUrl('services/balance'), 's', Lang::T('Data Deleted Successfully'));
        }
        break;
    case 'balance-edit-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/balance-edit/') . (int) _post('id'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $id = _post('id');
        $name = _post('name');
        $price = _post('price');
        $price_old = _post('price_old');
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');

        $msg = '';
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }

        $d = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if ($d) {
        } else {
            $msg .= Lang::T('Data Not Found') . '<br>';
        }
        if ($price_old <= $price) {
            $price_old = '';
        }
        run_hook('edit_ppoe'); #HOOK
        if ($msg == '') {
            $d->name_plan = $name;
            $d->price = $price;
            $d->enabled = $enabled;
            $d->price_old = $price_old;
            $d->prepaid = 'yes';
            $d->save();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            r2(getUrl('services/balance'), 's', Lang::T('Data Updated Successfully'));
        } else {
            r2(getUrl('services/balance-edit/') . $id, 'e', $msg);
        }
        break;
    case 'balance-add-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/balance-add'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $name = _post('name');
        $price = _post('price');
        $enabled = _post('enabled');

        $msg = '';
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }

        $d = ORM::for_table('tbl_plans')->where('name_plan', $name)->find_one();
        if ($d) {
            $msg .= Lang::T('Name Plan Already Exist') . '<br>';
        }
        run_hook('add_ppoe'); #HOOK
        if ($msg == '') {
            $d = ORM::for_table('tbl_plans')->create();
            $d->type = 'Balance';
            $d->name_plan = $name;
            $d->id_bw = 0;
            $d->price = $price;
            $d->validity = 0;
            $d->validity_unit = 'Months';
            $d->routers = '';
            $d->pool = '';
            $d->enabled = $enabled;
            $d->prepaid = 'yes';
            $d->save();

            r2(getUrl('services/balance'), 's', Lang::T('Data Created Successfully'));
        } else {
            r2(getUrl('services/balance-add'), 'e', $msg);
        }
        break;
    case 'vpn':
        $ui->assign('_title', Lang::T('VPN Plans'));

        $name = _post('name');
        $name = _req('name');
        $type1 = _req('type1');
        $type2 = _req('type2');
        $type3 = _req('type3');
        $bandwidth = _req('bandwidth');
        $valid = _req('valid');
        $device = _req('device');
        $status = _req('status');
        $router = _req('router');
        $ui->assign('type1', $type1);
        $ui->assign('type2', $type2);
        $ui->assign('type3', $type3);
        $ui->assign('bandwidth', $bandwidth);
        $ui->assign('valid', $valid);
        $ui->assign('device', $device);
        $ui->assign('status', $status);
        $ui->assign('name', $name);
        $ui->assign('router', $router);

        $append_url = "&type1=" . urlencode($type1)
            . "&type2=" . urlencode($type2)
            . "&type3=" . urlencode($type3)
            . "&bandwidth=" . urlencode($bandwidth)
            . "&valid=" . urlencode($valid)
            . "&device=" . urlencode($device)
            . "&status=" . urlencode($status)
            . "&router=" . urlencode($router);

        $bws = ORM::for_table('tbl_plans')->distinct()->select("id_bw")->where('tbl_plans.type', 'VPN')->findArray();
        $ids = array_column($bws, 'id_bw');
        if (count($ids)) {
            $ui->assign('bws', ORM::for_table('tbl_bandwidth')->select("id")->select('name_bw')->where_id_in($ids)->findArray());
        } else {
            $ui->assign('bws', []);
        }
        $ui->assign('type2s', ORM::for_table('tbl_plans')->getEnum("plan_type"));
        $ui->assign('type3s', ORM::for_table('tbl_plans')->getEnum("typebp"));
        $ui->assign('valids', ORM::for_table('tbl_plans')->getEnum("validity_unit"));
        $ui->assign('routers', array_column(ORM::for_table('tbl_plans')->distinct()->select("routers")->whereNotEqual('routers', '')->findArray(), 'routers'));
        $devices = [];
        $devices = DeviceLoader::names();
        $ui->assign('devices', $devices);
        $query = ORM::for_table('tbl_bandwidth')
            ->left_outer_join('tbl_plans', array('tbl_bandwidth.id', '=', 'tbl_plans.id_bw'))
            ->where('tbl_plans.type', 'VPN');
        if (!empty($type1)) {
            $query->where('tbl_plans.prepaid', $type1);
        }
        if (!empty($type2)) {
            $query->where('tbl_plans.plan_type', $type2);
        }
        if (!empty($type3)) {
            $query->where('tbl_plans.typebp', $type3);
        }
        if (!empty($bandwidth)) {
            $query->where('tbl_plans.id_bw', $bandwidth);
        }
        if (!empty($valid)) {
            $query->where('tbl_plans.validity_unit', $valid);
        }
        if (!empty($router)) {
            if ($router == 'radius') {
                $query->where('tbl_plans.is_radius', '1');
            } else {
                $query->where('tbl_plans.routers', $router);
            }
        }
        if (!empty($device)) {
            $query->where('tbl_plans.device', $device);
        }
        if (in_array($status, ['0', '1'])) {
            $query->where('tbl_plans.enabled', $status);
        }
        if ($name != '') {
            $query->where_like('tbl_plans.name_plan', '%' . $name . '%');
        }
        $d = Paginator::findMany($query, ['name' => $name], 20, $append_url);

        $ui->assign('d', $d);
        run_hook('view_list_vpn'); #HOOK
        $ui->display('admin/vpn/list.tpl');
        break;

    case 'vpn-add':
        $ui->assign('_title', Lang::T('VPN Plans'));
        $d = ORM::for_table('tbl_bandwidth')->find_many();
        $ui->assign('d', $d);
        $r = ORM::for_table('tbl_routers')->find_many();
        $ui->assign('r', $r);
        $devices = [];
        $devices = DeviceLoader::names();
        $ui->assign('devices', $devices);
        run_hook('view_add_vpn'); #HOOK
        $ui->display('admin/vpn/add.tpl');
        break;

    case 'vpn-edit':
        $ui->assign('_title', Lang::T('VPN Plans'));
        $id = $routes['2'];
        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            if (empty($d['device'])) {
                if ($d['is_radius']) {
                    $d->device = 'Radius';
                } else {
                    $d->device = 'MikrotikVpn';
                }
                $d->save();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
            }
            $ui->assign('d', $d);
            $p = ORM::for_table('tbl_pool')->where('routers', ($d['is_radius']) ? 'radius' : $d['routers'])->find_many();
            $ui->assign('p', $p);
            $b = ORM::for_table('tbl_bandwidth')->find_many();
            $ui->assign('b', $b);
            $r = [];
            if ($d['is_radius']) {
                $r = ORM::for_table('tbl_routers')->find_many();
            }
            $ui->assign('r', $r);
            $devices = [];
            $devices = DeviceLoader::names();
            $ui->assign('devices', $devices);
            //select expired plan
            if ($d['is_radius']) {
                $exps = ORM::for_table('tbl_plans')->selects('id', 'name_plan')->where('type', 'VPN')->where("is_radius", 1)->findArray();
            } else {
                $exps = ORM::for_table('tbl_plans')->selects('id', 'name_plan')->where('type', 'VPN')->where("routers", $d['routers'])->findArray();
            }
            $ui->assign('exps', $exps);
            run_hook('view_edit_vpn'); #HOOK
            $ui->display('admin/vpn/edit.tpl');
        } else {
            r2(getUrl('services/vpn'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'vpn-delete':
        $id = $routes['2'];

        $d = ORM::for_table('tbl_plans')->find_one($id);
        if ($d) {
            run_hook('delete_vpn'); #HOOK

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    (new $d['device'])->remove_plan($d);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $d->delete();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            r2(getUrl('services/vpn'), 's', Lang::T('Data Deleted Successfully'));
        }
        break;

    case 'vpn-add-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/vpn-add'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $name = _post('name_plan');
        $plan_type = _post('plan_type');
        $radius = _post('radius');
        $id_bw = _post('id_bw');
        $price = _post('price');
        $validity = _post('validity');
        $validity_unit = _post('validity_unit');
        $routers = _post('routers');
        $device = _post('device');
        $pool = _post('pool_name');
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');
        $expired_date = _post('expired_date');


        $msg = '';
        if (Validator::UnsignedNumber($validity) == false) {
            $msg .= 'The validity must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '' or $id_bw == '' or $price == '' or $validity == '' or $pool == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }
        if (empty($radius)) {
            if ($routers == '') {
                $msg .= Lang::T('All field is required') . '<br>';
            }
        }

        $d = ORM::for_table('tbl_plans')->where('name_plan', $name)->find_one();
        if ($d) {
            $msg .= Lang::T('Name Plan Already Exist') . '<br>';
        }
        run_hook('add_vpn'); #HOOK
        if ($msg == '') {
            $b = ORM::for_table('tbl_bandwidth')->where('id', $id_bw)->find_one();
            if ($b['rate_down_unit'] == 'Kbps') {
                $unitdown = 'K';
                $raddown = '000';
            } else {
                $unitdown = 'M';
                $raddown = '000000';
            }
            if ($b['rate_up_unit'] == 'Kbps') {
                $unitup = 'K';
                $radup = '000';
            } else {
                $unitup = 'M';
                $radup = '000000';
            }
            $rate = $b['rate_up'] . $unitup . "/" . $b['rate_down'] . $unitdown;
            $radiusRate = $b['rate_up'] . $radup . '/' . $b['rate_down'] . $raddown . '/' . $b['burst'];
            $rate = trim($rate . " " . $b['burst']);
            $d = ORM::for_table('tbl_plans')->create();
            $d->type = 'VPN';
            $d->name_plan = $name;
            $d->id_bw = $id_bw;
            $d->price = $price;
            $d->plan_type = $plan_type;
            $d->validity = $validity;
            $d->validity_unit = $validity_unit;
            $d->pool = $pool;
            if (!empty($radius)) {
                $d->is_radius = 1;
                $d->routers = '';
            } else {
                $d->is_radius = 0;
                $d->routers = $routers;
            }
            if ($prepaid == 'no') {
                if ($expired_date > 28 || $expired_date < 1) {
                    $expired_date = 20;
                }
                $d->expired_date = $expired_date;
            } else {
                $d->expired_date = 0;
            }
            $d->enabled = $enabled;
            $d->prepaid = $prepaid;
            $d->device = $device;
            $planRouterLock($d, getUrl('services/vpn-add'));
            $d->save();

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    if (($addErr = $planAddDevice($d)) !== null) {
                        r2(getUrl('services/vpn'), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the router refused the profile') . ': ' . htmlspecialchars($addErr, ENT_QUOTES) . '. ' . Lang::T('Fix it on the router, then use Sync.'));
                    }
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $planRouterLock(null); // held until the device has the plan
            r2(getUrl('services/vpn'), 's', Lang::T('Data Created Successfully'));
        } else {
            r2(getUrl('services/vpn-add'), 'e', $msg);
        }
        break;

    case 'edit-vpn-post':
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/vpn-edit/') . (int) _post('id'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $id = _post('id');
        $plan_type = _post('plan_type');
        $name = _post('name_plan');
        $id_bw = _post('id_bw');
        $price = _post('price');
        $price_old = _post('price_old');
        $validity = _post('validity');
        $validity_unit = _post('validity_unit');
        $routers = _post('routers');
        $device = _post('device');
        $pool = _post('pool_name');
        $plan_expired = (int) _post('plan_expired', 0);
        $enabled = _post('enabled');
        $prepaid = _post('prepaid');
        $expired_date = _post('expired_date');
        $on_login = _post('on_login');
        $on_logout = _post('on_logout');

        $msg = '';
        if (Validator::UnsignedNumber($validity) == false) {
            $msg .= 'The validity must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($price) == false) {
            $msg .= 'The price must be a number' . '<br>';
        }
        if ($name == '' or $id_bw == '' or $price == '' or $validity == '' or $pool == '') {
            $msg .= Lang::T('All field is required') . '<br>';
        }

        if($price_old<=$price){
            $price_old = '';
        }

        // the lock first, and then the plan and its old snapshot: what is checked, saved and sent to the device is the plan as
        // it is now, a router rename or delete (which takes the same lock) coming wholly before or after it
        // a RADIUS plan uses no router: it takes no router lock. Read first to tell, and read again under the lock
        $pre = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if (!$pre || (empty($pre['is_radius']) && strcasecmp((string) $pre['type'], 'Balance') !== 0)) {
            $routerLock(true, getUrl('services/vpn-edit/') . (int) _post('id'));
        }
        $d = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        $old = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if ($d) {
            $msg .= $planExpiredCheck($d, $plan_expired);
        }
        // the router cannot be changed after the package is saved: it stays as the database has it (read under the lock, so a
        // rename is followed). The form sends it back as shown; a value left out keeps it, and a different one is refused
        if ($d && empty($d['is_radius']) && $routers !== '' && (string) $routers !== (string) $d['routers']) { // (a RADIUS plan has no router: its form may send one)
            $msg .= Lang::T('The router assignment changed while this form was open. Reload the page and try again.') . '<br>';
        }
        if ($d) {
        } else {
            $msg .= Lang::T('Data Not Found') . '<br>';
        }
        run_hook('edit_vpn'); #HOOK
        if ($msg == '') {
            $b = ORM::for_table('tbl_bandwidth')->where('id', $id_bw)->find_one();
            if ($b['rate_down_unit'] == 'Kbps') {
                $unitdown = 'K';
                $raddown = '000';
            } else {
                $unitdown = 'M';
                $raddown = '000000';
            }
            if ($b['rate_up_unit'] == 'Kbps') {
                $unitup = 'K';
                $radup = '000';
            } else {
                $unitup = 'M';
                $radup = '000000';
            }
            $rate = $b['rate_up'] . $unitup . "/" . $b['rate_down'] . $unitdown;
            $radiusRate = $b['rate_up'] . $radup . '/' . $b['rate_down'] . $raddown . '/' . $b['burst'];
            $rate = trim($rate . " " . $b['burst']);

            $d->name_plan = $name;
            $d->id_bw = $id_bw;
            $d->price = $price;
            $d->price_old = $price_old;
            $d->plan_type = $plan_type;
            $d->validity = $validity;
            $d->validity_unit = $validity_unit;
            $d->pool = $pool;
            $d->plan_expired = $plan_expired;
            $d->enabled = $enabled;
            $d->prepaid = $prepaid;
            $d->device = $device;
            $d->on_login = $on_login;
            $d->on_logout = $on_logout;
            if ($prepaid == 'no') {
                if ($expired_date > 28 || $expired_date < 1) {
                    $expired_date = 20;
                }
                $d->expired_date = $expired_date;
            } else {
                $d->expired_date = 0;
            }
            // the router the plan names now (the lock is held) must still be there
            $planRouterCheck($d, getUrl('services/vpn-edit/') . (int) _post('id'));
            // live mode: the device driver must be there before the change is saved, or the rename would be saved and reported as done
            if (strcasecmp((string) $_app_stage, 'demo') !== 0 && $planDeviceMissing($d)) {
                $routerLock(false);
                r2(getUrl('services/vpn-edit/') . (int) _post('id'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $d['device'], ENT_QUOTES) . '. ' . Lang::T('Nothing was saved'));
            }
            $d->save();
            if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    $planUpdateDevice($d, $old);
                } else {
                    new Exception(Lang::T("Devices Not Found"));
                }
            }
            $routerLock(false); // held until the device has the change
            r2(getUrl('services/vpn'), 's', Lang::T('Data Updated Successfully'));
        } else {
            $routerLock(false);
            r2(getUrl('services/vpn-edit/') . $id, 'e', $msg);
        }
        break;
    default:
        $ui->display('admin/404.tpl');
}
