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
// $routerLock(true, false) returns false instead of going back (Sync, which carries on with the next plan).
$routerLock = function ($on, $back = null) {
    $db = ORM::getDb();
    if (!$on) {
        try { $db->query("SELECT RELEASE_LOCK('phpnuxbill_router_endpoint')"); } catch (Throwable $e) { /* released when the request ends */ }
        return true;
    }
    try {
        $got = (int) $db->query("SELECT GET_LOCK('phpnuxbill_router_endpoint', 15)")->fetchColumn() === 1;
    } catch (Throwable $e) {
        $got = false;
    }
    if (!$got && $back !== false) {
        r2($back, 'e', Lang::T('The routers are being changed right now. Try again in a moment.'));
    }
    return $got;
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
// it go, after the save and the device's update. $routerId (the add form's router_id): the router's id when the form was
// drawn; under the lock, the router the name now points at must be that same router, so a name that was renamed away and
// taken over by another router while the form was open is refused instead of provisioning the plan on the other router.
$planRouterLock = function ($plan, $back = null, $routerId = '') use ($routerLock, $planRouterCheck) {
    if ($plan === null) {
        $routerLock(false);
        return;
    }
    if (!empty($plan['is_radius']) || strcasecmp((string) $plan['type'], 'Balance') === 0 || (string) $plan['routers'] === '') {
        return;
    }
    $routerLock(true, $back);
    $planRouterCheck($plan, $back);
    if ((string) $routerId !== '') {
        $byId = ORM::for_table('tbl_routers')->find_one((int) $routerId);
        if (!$byId || (string) $byId['name'] !== (string) $plan['routers']) {
            $routerLock(false);
            r2($back, 'e', Lang::T('The router assignment changed while this form was open. Reload the page and try again.'));
        }
    }
};

// Saves an edited plan (and drops its cached RADIUS copy)
$planSave = function ($d) {
    $d->save();
    if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
};

// The router's profile follows the plan's name. The device is sent the change BEFORE the plan is saved ($save), so a recharge or a
// Sync (which take no router lock) never reads a new name the router refuses: on a 409 (the new name is a profile on the router that
// this plan did not make) the whole edit is rejected and nothing is saved, and nothing ever had the new name. When the device call fails
// otherwise, the plan is saved and the name the router still has (X) is kept in tbl_appconfig, so the next save (X changed to Y,
// then Y saved again) tells the device to change X to Y instead of Y to Y; the note goes when a device call succeeds.
// The note also says which name it was made for (__target) and the router's .id of the profile that save renamed or made (__pid,
// from the device's planWrite) and the router it is on (__router): Package::renameAuthorized() lets a retry update a profile already
// under the new name only when it is that very profile. $save false (Sync): the plan is not saved, only the device and the note are brought up to date.
// $planCommitted: set once the plan row is saved and committed (also when the device call then fails), so what is saved with the
// plan (its Fair Usage Policy) follows it only then
$planCommitted = false;
$planUpdateDevice = function ($d, $old, $save = true) use ($planSave, &$planCommitted) {
    $planCommitted = false;
    $key = 'plan_rename_pending_' . (int) $d['id'];
    $note = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
    $from = $old;
    $snapshot = $old->as_array();
    $pendingTarget = null; // the name an earlier, unfinished save sent the profile to (__target), with its .id (__pid)
    $pendingPid = null;
    $pendingRouter = null;
    if ($note) {
        $saved = json_decode((string) $note['value'], true);
        if (is_array($saved) && isset($saved['name_plan'])) {
            $from = ORM::for_table('tbl_plans')->create();
            $snapshot = [];
            foreach ($saved as $k => $v) {
                if (strpos((string) $k, '__') !== 0) {
                    $from->$k = $v;
                    $snapshot[$k] = $v;
                }
            }
            $pendingTarget = isset($saved['__target']) ? (string) $saved['__target'] : null;
            $pendingPid = (isset($saved['__pid']) && (string) $saved['__pid'] !== '') ? (string) $saved['__pid'] : null;
            $pendingRouter = isset($saved['__router']) ? (string) $saved['__router'] : (string) ($saved['routers'] ?? '');
        }
    }
    // the note: the source snapshot, the name the profile is meant to have, the profile's .id and the router it is on
    $noteValue = function ($snapshot, $target, $pid) use ($d) {
        return json_encode($snapshot + ['__target' => (string) $target, '__pid' => $pid, '__router' => (string) $d['routers']]);
    };
    $dev = new $d['device'];
    $target = (string) $d['name_plan']; // the name the profile is being sent to by the call under way
    $noteBefore = $note ? (string) $note['value'] : null; // what the note said before this call (restored on a 409)
    $noteTouched = false;
    // just before the device sends a rename (the lookups are done, the profile's .id is known): the note is written with the source
    // snapshot, the target name and that .id, so a request that dies after the router took the rename leaves the note behind
    // naming that very profile. It stays until the plan is saved (the device and the database agree), then goes
    if (property_exists($dev, 'beforePlanWrite')) {
        $dev->beforePlanWrite = function ($pid) use (&$note, &$snapshot, &$target, &$noteTouched, $key, $noteValue) {
            $made = !$note;
            if ($made) {
                $note = ORM::for_table('tbl_appconfig')->create();
                $note->setting = $key;
            }
            try {
                $note->value = $noteValue($snapshot, $target, (string) $pid);
                $note->save();
            } catch (Throwable $w) {
                if ($made) {
                    $note = null; // never stored: the failure path below makes the note itself
                }
                throw $w; // the rename is not sent
            }
            $noteTouched = true;
        };
    }
    try {
        // an earlier save sent the profile (that very .id) to another name than the one asked for now, and may have been taken: that
        // rename is finished first (the device finds the profile under either name, and adopts it under the pending name only by its
        // .id), so this rename moves that same profile on instead of adding a second one under the new name
        if ($pendingPid !== null && $pendingTarget !== null && $pendingTarget !== (string) $d['name_plan']
            && $pendingTarget !== (string) $from['name_plan'] && $pendingRouter === (string) $d['routers']) {
            $target = $pendingTarget;
            $mid = clone $d;
            $mid->name_plan = $pendingTarget;
            $dev->update_plan($from, $mid);
            // the profile is under the pending name now: that is where this rename starts from
            $from = clone $from;
            $from->name_plan = $pendingTarget;
            $snapshot['name_plan'] = $pendingTarget;
            $target = (string) $d['name_plan'];
        }
        $dev->update_plan($from, $d);
    } catch (Throwable $e) {
        if ((int) $e->getCode() === 409) {
            // the new name is someone else's profile and the router took none of this edit (the rename is refused before or by the
            // set that would carry the other settings too): the whole edit is rejected and nothing is saved, so the database never
            // holds settings the router does not have. The recovery note is left as it was before this call: it still describes
            // where the profile is (an earlier rename this call finished first leaves it under that note's target, as the note
            // says), and a note written just before the refused rename is taken back (it would let a later save overwrite that
            // other profile)
            if ($noteTouched) {
                if ($noteBefore === null) {
                    $note->delete();
                } else {
                    $note->value = $noteBefore;
                    $note->save();
                }
            }
            throw $e;
        }
        // a write this call sent (a rename, or a profile made) names the profile now meant for this name: the note is made or
        // brought up to date with it (the source snapshot is kept). When nothing was sent, an existing note still describes the
        // last profile written and stays as it is; without one, a note with no profile id keeps the source name and authorises nothing
        $wrote = property_exists($dev, 'planWrite') ? $dev->planWrite : null;
        $wrote = ($wrote !== null && (string) $wrote !== '') ? (string) $wrote : null;
        $writeNote = !$note || $wrote !== null;
        // the plan and its note are saved together (one transaction): both or neither, so the plan never names a profile the
        // router does not have without the note that says where it still is
        $db = ORM::getDb();
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            if ($save) {
                $d->save();
            }
            if ($writeNote) {
                if (!$note) {
                    $note = ORM::for_table('tbl_appconfig')->create();
                    $note->setting = $key;
                }
                $note->value = $noteValue($snapshot, $target, $wrote);
                $note->save();
            }
            if ($own) {
                $db->commit();
            }
            $planCommitted = $save && $own; // (in a caller's transaction it is the caller's commit that decides)
        } catch (Throwable $w) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $w;
        }
        if ($save && class_exists('RedisCache')) {
            RedisCache::del('rad:plan:' . (int) $d['id']); // only once the save is committed
        }
        throw $e;
    }
    if ($save) {
        // the router has taken the rename: the note says so (with the profile's .id) before the plan is saved, so a save that fails
        // leaves it for the next save or Sync to finish from, instead of the plan naming a profile the router no longer has
        $wrote = property_exists($dev, 'planWrite') ? $dev->planWrite : null;
        if ($wrote !== null && (string) $wrote !== '' && (string) $from['name_plan'] !== (string) $d['name_plan']) {
            if (!$note) {
                $note = ORM::for_table('tbl_appconfig')->create();
                $note->setting = $key;
            }
            $note->value = $noteValue($snapshot, $d['name_plan'], (string) $wrote);
            $note->save();
        }
        $planSave($d);
        $planCommitted = true;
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
        // it writes to the routers: only a POST from the list page's own form (the session's token in the body), never a link
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            r2(getUrl('services/' . $kind), 'e', Lang::T('Invalid request'));
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('services/' . $kind), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $plans = ORM::for_table('tbl_plans')->select('id')->where('type', $types[$kind])->find_many();
        $log = '';
        foreach ($plans as $listed) {
            if ($_app_stage == 'demo') {
                continue;
            }
            // each plan under the router lock (the one a plan edit and a router rename or delete take), read again under it: the
            // profile goes to the router the plan names at that moment, and that router's name cannot change or be taken over by
            // another router before the device has looked it up. Busy, that plan fails and the next ones are still sent
            if (!$routerLock(true, false)) {
                $log .= 'FAILED : #' . (int) $listed['id'] . ' | ' . Lang::T('The routers are being changed right now. Try again in a moment.') . '<br>';
                continue;
            }
            $label = '#' . (int) $listed['id'];
            // each plan on its own: anything that fails for this plan (resolving its driver, reading its note, the router's answer)
            // fails that plan only, and the next ones are still sent
            try {
                $plan = ORM::for_table('tbl_plans')->where('type', $types[$kind])->find_one((int) $listed['id']);
                if (!$plan) {
                    continue; // deleted (or changed kind) meanwhile: nothing to send
                }
                $label = htmlspecialchars($plan['name_plan'] . ', ' . $plan['device'], ENT_QUOTES);
                $dvc = Package::getDevice($plan);
                $label = htmlspecialchars($plan['name_plan'] . ', ' . $plan['device'], ENT_QUOTES); // the device it was resolved to
                if (!file_exists($dvc)) {
                    $log .= "FAILED : $label | Device Not Found<br>";
                    continue;
                }
                // a plan on a router (not RADIUS) whose router is no longer there is not sent to whatever router has the name
                if (empty($plan['is_radius']) && (string) $plan['routers'] !== '' && !ORM::for_table('tbl_routers')->where('name', (string) $plan['routers'])->find_one()) {
                    $log .= "FAILED : $label | " . Lang::T('Router not found') . "<br>";
                    continue;
                }
                // a rename of this plan the router has not taken yet (plan_rename_pending_<id>): its profile is still under the old
                // name, so it is renamed from there (the guarded update an edit makes) rather than a second profile added under the
                // new name; the note goes only once that succeeds. Otherwise the profile is added
                $pending = ORM::for_table('tbl_appconfig')->where('setting', 'plan_rename_pending_' . (int) $plan['id'])->find_one();
                require_once $dvc;
                if ($pending) {
                    $planUpdateDevice($plan, $plan, false);
                } else {
                    try {
                        (new $plan['device'])->add_plan($plan, true);
                    } catch (Throwable $e) {
                        if (stripos($e->getMessage(), 'already have') === false) {
                            throw $e;
                        }
                        // a profile under this name is on the router already, but its settings may not be the plan's: it is only
                        // done once it has been brought to the plan's settings (the update an edit that keeps the name sends). A
                        // refusal of that is a failure, never reported as done
                        (new $plan['device'])->update_plan($plan, $plan);
                    }
                }
                $log .= "DONE : $label<br>";
            } catch (Throwable $e) {
                $log .= "FAILED : $label | " . htmlspecialchars($e->getMessage(), ENT_QUOTES) . "<br>";
            } finally {
                $routerLock(false);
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
            $ui->assign('fup', Fup::forPlan($d['id']));
            run_hook('view_edit_plan'); #HOOK
            $ui->display('admin/hotspot/edit.tpl');
        } else {
            r2(getUrl('services/hotspot'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'delete':
        $id = $routes['2'];
        // under the lock a plan edit takes to check the plan it falls back to (whatever its kind, RADIUS too): a plan still named as
        // another plan's expired plan is not deleted, and an edit naming this one waits until it is gone (and is then refused)
        $routerLock(true, getUrl('services/hotspot'));
        // everything under the lock is in the try: the lock is let go exactly once however it ends, before any redirect
        $delErr = null;
        $deleted = false;
        try {
            $d = ORM::for_table('tbl_plans')->find_one($id);
            if ($d && ($ref = ORM::for_table('tbl_plans')->where('plan_expired', (int) $d['id'])->where_not_equal('id', (int) $d['id'])->find_one())) {
                $delErr = Lang::T('This plan is the expired plan of another plan, change that plan first') . ': ' . htmlspecialchars((string) $ref['name_plan'], ENT_QUOTES);
            } elseif ($d && ORM::for_table('tbl_appconfig')->where('setting', 'plan_rename_pending_' . (int) $d['id'])->find_one()) {
                // a rename the router has not taken yet: its profile may still be under the old name, which removing the plan's
                // current name would leave behind. Kept until Sync (or a save) has brought the router up to date
                $delErr = Lang::T('A rename of this plan has not reached the router yet. Use Sync first, then delete it.');
            } elseif ($d) {
                run_hook('delete_plan'); #HOOK
                $dvc = Package::getDevice($d);
                if ($_app_stage != 'demo') {
                    if (!file_exists($dvc)) {
                        // live mode with no driver: the profile cannot be removed, so the plan is not deleted either
                        throw new Exception(Lang::T("Devices Not Found"));
                    }
                    require_once $dvc;
                    (new $d['device'])->remove_plan($d);
                }
                $d->delete();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
                $deleted = true;
            }
        } finally {
            $routerLock(false); // let go however the device call ends
        }
        if ($delErr !== null) {
            r2(getUrl('services/hotspot'), 'e', $delErr);
        }
        if ($deleted) {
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
        // Fair Usage Policy (Fup): checked with the rest of the form, saved once the plan is
        [$fupCfg, $fupErr] = Fup::fromPost();
        if ($fupErr !== '') {
            $msg .= $fupErr . '<br>';
        }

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
            // live mode: the plan's driver must be there before the plan is saved, or it would be saved and reported as created
            // with no profile ever provisioned
            if (strcasecmp((string) $_app_stage, 'demo') !== 0 && $planDeviceMissing($d)) {
                r2(getUrl('services/add'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $d['device'], ENT_QUOTES) . '. ' . Lang::T('Nothing was saved'));
            }
            // the router chosen is checked by its id too (router_id), under the lock: a name reused by another router meanwhile is refused
            $planRouterLock($d, getUrl('services/add'), _post('router_id'));
            $d->save();
            Fup::save($d->id(), $fupCfg);

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    if (($addErr = $planAddDevice($d)) !== null) {
                        r2(getUrl('services/edit/') . $d->id(), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the router refused the profile') . ': ' . htmlspecialchars($addErr, ENT_QUOTES) . '. ' . Lang::T('Fix it on the router, then use Sync.'));
                    }
                } else {
                    // the driver went away after the check above: the plan is saved, its profile is not, and that is said
                    $planRouterLock(null);
                    r2(getUrl('services/edit/') . $d->id(), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the profile was not provisioned') . ': ' . Lang::T('Devices Not Found') . '. ' . Lang::T('Fix it on the router, then use Sync.'));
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
        // a RADIUS plan takes it too: a delete (under the same lock) could otherwise remove the plan and its RADIUS group between
        // the read and the device write, which would put the group back for a plan that is gone. Only a balance plan (no device)
        // goes without, unless it is given a plan to fall back to, which a delete must not remove before this is saved.
        // Read first to tell, and read again under the lock
        $pre = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if (!$pre || strcasecmp((string) $pre['type'], 'Balance') !== 0 || $plan_expired > 0) {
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
        // Fair Usage Policy (Fup): checked with the rest of the form, saved once the plan is
        [$fupCfg, $fupErr] = Fup::fromPost();
        if ($fupErr !== '') {
            $msg .= $fupErr . '<br>';
        }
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
            // the device is sent the change first, and the plan saved after it ($planUpdateDevice); the lock is let go however that
            // ends, an exception included (a lock left held would outlive the request on a persistent connection)
            try {
                $dvc = Package::getDevice($d, false);
                if ($_app_stage != 'demo' && file_exists($dvc)) {
                    require_once $dvc;
                    $planUpdateDevice($d, $old);
                } else {
                    $planSave($d);
                }
                // with the plan's other fields, under the same lock (not reached when the router refused the change)
                $fupSaved = true;
                Fup::save($d['id'], $fupCfg);
            } catch (Throwable $e) {
                if ((int) $e->getCode() !== 409) {
                    // the device call failed otherwise: the plan was saved all the same ($planUpdateDevice), and its policy is saved
                    // with it, but only when the plan's save was committed
                    if (empty($fupSaved) && $planCommitted) {
                        Fup::save($d['id'], $fupCfg);
                    }
                    throw $e;
                }
                $planRename409 = $e->getMessage(); // the router refused the new name: the whole edit was rejected
            } finally {
                $routerLock(false); // held until the device has the change
            }
            if (isset($planRename409)) {
                r2(getUrl('services/edit/') . (int) _post('id'), 'e', htmlspecialchars($planRename409, ENT_QUOTES) . ' ' . Lang::T('Nothing was saved'));
            }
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
            $ui->assign('fup', Fup::forPlan($d['id']));
            run_hook('view_edit_ppoe'); #HOOK
            $ui->display('admin/pppoe/edit.tpl');
        } else {
            r2(getUrl('services/pppoe'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'pppoe-delete':
        $id = $routes['2'];
        // under the lock a plan edit takes to check the plan it falls back to (whatever its kind, RADIUS too): a plan still named as
        // another plan's expired plan is not deleted, and an edit naming this one waits until it is gone (and is then refused)
        $routerLock(true, getUrl('services/pppoe'));
        // everything under the lock is in the try: the lock is let go exactly once however it ends, before any redirect
        $delErr = null;
        $deleted = false;
        try {
            $d = ORM::for_table('tbl_plans')->find_one($id);
            if ($d && ($ref = ORM::for_table('tbl_plans')->where('plan_expired', (int) $d['id'])->where_not_equal('id', (int) $d['id'])->find_one())) {
                $delErr = Lang::T('This plan is the expired plan of another plan, change that plan first') . ': ' . htmlspecialchars((string) $ref['name_plan'], ENT_QUOTES);
            } elseif ($d && ORM::for_table('tbl_appconfig')->where('setting', 'plan_rename_pending_' . (int) $d['id'])->find_one()) {
                // a rename the router has not taken yet: its profile may still be under the old name, which removing the plan's
                // current name would leave behind. Kept until Sync (or a save) has brought the router up to date
                $delErr = Lang::T('A rename of this plan has not reached the router yet. Use Sync first, then delete it.');
            } elseif ($d) {
                run_hook('delete_ppoe'); #HOOK
                $dvc = Package::getDevice($d);
                if ($_app_stage != 'demo') {
                    if (!file_exists($dvc)) {
                        // live mode with no driver: the profile cannot be removed, so the plan is not deleted either
                        throw new Exception(Lang::T("Devices Not Found"));
                    }
                    require_once $dvc;
                    (new $d['device'])->remove_plan($d);
                }
                $d->delete();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
                $deleted = true;
            }
        } finally {
            $routerLock(false); // let go however the device call ends
        }
        if ($delErr !== null) {
            r2(getUrl('services/pppoe'), 'e', $delErr);
        }
        if ($deleted) {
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
        // Fair Usage Policy (Fup): checked with the rest of the form, saved once the plan is
        [$fupCfg, $fupErr] = Fup::fromPost();
        if ($fupErr !== '') {
            $msg .= $fupErr . '<br>';
        }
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
            // live mode: the plan's driver must be there before the plan is saved, or it would be saved and reported as created
            // with no profile ever provisioned
            if (strcasecmp((string) $_app_stage, 'demo') !== 0 && $planDeviceMissing($d)) {
                r2(getUrl('services/pppoe-add'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $d['device'], ENT_QUOTES) . '. ' . Lang::T('Nothing was saved'));
            }
            // the router chosen is checked by its id too (router_id), under the lock: a name reused by another router meanwhile is refused
            $planRouterLock($d, getUrl('services/pppoe-add'), _post('router_id'));
            $d->save();
            Fup::save($d->id(), $fupCfg);

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    if (($addErr = $planAddDevice($d)) !== null) {
                        r2(getUrl('services/pppoe'), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the router refused the profile') . ': ' . htmlspecialchars($addErr, ENT_QUOTES) . '. ' . Lang::T('Fix it on the router, then use Sync.'));
                    }
                } else {
                    // the driver went away after the check above: the plan is saved, its profile is not, and that is said
                    $planRouterLock(null);
                    r2(getUrl('services/pppoe'), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the profile was not provisioned') . ': ' . Lang::T('Devices Not Found') . '. ' . Lang::T('Fix it on the router, then use Sync.'));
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
        // a RADIUS plan takes it too: a delete (under the same lock) could otherwise remove the plan and its RADIUS group between
        // the read and the device write, which would put the group back for a plan that is gone. Only a balance plan (no device)
        // goes without, unless it is given a plan to fall back to, which a delete must not remove before this is saved.
        // Read first to tell, and read again under the lock
        $pre = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if (!$pre || strcasecmp((string) $pre['type'], 'Balance') !== 0 || $plan_expired > 0) {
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
        // Fair Usage Policy (Fup): checked with the rest of the form, saved once the plan is
        [$fupCfg, $fupErr] = Fup::fromPost();
        if ($fupErr !== '') {
            $msg .= $fupErr . '<br>';
        }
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
            // the device is sent the change first, and the plan saved after it ($planUpdateDevice); the lock is let go however that
            // ends, an exception included (a lock left held would outlive the request on a persistent connection)
            try {
                $dvc = Package::getDevice($d, false);
                if ($_app_stage != 'demo' && file_exists($dvc)) {
                    require_once $dvc;
                    $planUpdateDevice($d, $old);
                } else {
                    $planSave($d);
                }
                // with the plan's other fields, under the same lock (not reached when the router refused the change)
                $fupSaved = true;
                Fup::save($d['id'], $fupCfg);
            } catch (Throwable $e) {
                if ((int) $e->getCode() !== 409) {
                    // the device call failed otherwise: the plan was saved all the same ($planUpdateDevice), and its policy is saved
                    // with it, but only when the plan's save was committed
                    if (empty($fupSaved) && $planCommitted) {
                        Fup::save($d['id'], $fupCfg);
                    }
                    throw $e;
                }
                $planRename409 = $e->getMessage(); // the router refused the new name: the whole edit was rejected
            } finally {
                $routerLock(false); // held until the device has the change
            }
            if (isset($planRename409)) {
                r2(getUrl('services/pppoe-edit/') . (int) _post('id'), 'e', htmlspecialchars($planRename409, ENT_QUOTES) . ' ' . Lang::T('Nothing was saved'));
            }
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
        // under the lock a plan edit takes to check the plan it falls back to (whatever its kind, RADIUS too): a plan still named as
        // another plan's expired plan is not deleted, and an edit naming this one waits until it is gone (and is then refused)
        $routerLock(true, getUrl('services/vpn'));
        // everything under the lock is in the try: the lock is let go exactly once however it ends, before any redirect
        $delErr = null;
        $deleted = false;
        try {
            $d = ORM::for_table('tbl_plans')->find_one($id);
            if ($d && ($ref = ORM::for_table('tbl_plans')->where('plan_expired', (int) $d['id'])->where_not_equal('id', (int) $d['id'])->find_one())) {
                $delErr = Lang::T('This plan is the expired plan of another plan, change that plan first') . ': ' . htmlspecialchars((string) $ref['name_plan'], ENT_QUOTES);
            } elseif ($d && ORM::for_table('tbl_appconfig')->where('setting', 'plan_rename_pending_' . (int) $d['id'])->find_one()) {
                // a rename the router has not taken yet: its profile may still be under the old name, which removing the plan's
                // current name would leave behind. Kept until Sync (or a save) has brought the router up to date
                $delErr = Lang::T('A rename of this plan has not reached the router yet. Use Sync first, then delete it.');
            } elseif ($d) {
                run_hook('delete_vpn'); #HOOK
                $dvc = Package::getDevice($d);
                if ($_app_stage != 'demo') {
                    if (!file_exists($dvc)) {
                        // live mode with no driver: the profile cannot be removed, so the plan is not deleted either
                        throw new Exception(Lang::T("Devices Not Found"));
                    }
                    require_once $dvc;
                    (new $d['device'])->remove_plan($d);
                }
                $d->delete();
                if (class_exists('RedisCache')) { RedisCache::del('rad:plan:' . (int) $d['id']); }
                $deleted = true;
            }
        } finally {
            $routerLock(false); // let go however the device call ends
        }
        if ($delErr !== null) {
            r2(getUrl('services/vpn'), 'e', $delErr);
        }
        if ($deleted) {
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
            // live mode: the plan's driver must be there before the plan is saved, or it would be saved and reported as created
            // with no profile ever provisioned
            if (strcasecmp((string) $_app_stage, 'demo') !== 0 && $planDeviceMissing($d)) {
                r2(getUrl('services/vpn-add'), 'e', Lang::T('Devices Not Found') . ': ' . htmlspecialchars((string) $d['device'], ENT_QUOTES) . '. ' . Lang::T('Nothing was saved'));
            }
            // the router chosen is checked by its id too (router_id), under the lock: a name reused by another router meanwhile is refused
            $planRouterLock($d, getUrl('services/vpn-add'), _post('router_id'));
            $d->save();

            $dvc = Package::getDevice($d);
            if ($_app_stage != 'demo') {
                if (file_exists($dvc)) {
                    require_once $dvc;
                    if (($addErr = $planAddDevice($d)) !== null) {
                        r2(getUrl('services/vpn'), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the router refused the profile') . ': ' . htmlspecialchars($addErr, ENT_QUOTES) . '. ' . Lang::T('Fix it on the router, then use Sync.'));
                    }
                } else {
                    // the driver went away after the check above: the plan is saved, its profile is not, and that is said
                    $planRouterLock(null);
                    r2(getUrl('services/vpn'), 'w', Lang::T('Data Created Successfully') . ', ' . Lang::T('but the profile was not provisioned') . ': ' . Lang::T('Devices Not Found') . '. ' . Lang::T('Fix it on the router, then use Sync.'));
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
        // a RADIUS plan takes it too: a delete (under the same lock) could otherwise remove the plan and its RADIUS group between
        // the read and the device write, which would put the group back for a plan that is gone. Only a balance plan (no device)
        // goes without, unless it is given a plan to fall back to, which a delete must not remove before this is saved.
        // Read first to tell, and read again under the lock
        $pre = ORM::for_table('tbl_plans')->where('id', $id)->find_one();
        if (!$pre || strcasecmp((string) $pre['type'], 'Balance') !== 0 || $plan_expired > 0) {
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
            // the device is sent the change first, and the plan saved after it ($planUpdateDevice); the lock is let go however that
            // ends, an exception included (a lock left held would outlive the request on a persistent connection)
            try {
                $dvc = Package::getDevice($d, false);
                if ($_app_stage != 'demo' && file_exists($dvc)) {
                    require_once $dvc;
                    $planUpdateDevice($d, $old);
                } else {
                    $planSave($d);
                }
            } catch (Throwable $e) {
                if ((int) $e->getCode() !== 409) {
                    throw $e;
                }
                $planRename409 = $e->getMessage(); // the router refused the new name: the whole edit was rejected
            } finally {
                $routerLock(false); // held until the device has the change
            }
            if (isset($planRename409)) {
                r2(getUrl('services/vpn-edit/') . (int) _post('id'), 'e', htmlspecialchars($planRename409, ENT_QUOTES) . ' ' . Lang::T('Nothing was saved'));
            }
            r2(getUrl('services/vpn'), 's', Lang::T('Data Updated Successfully'));
        } else {
            $routerLock(false);
            r2(getUrl('services/vpn-edit/') . $id, 'e', $msg);
        }
        break;
    default:
        $ui->display('admin/404.tpl');
}
