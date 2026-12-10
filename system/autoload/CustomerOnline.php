<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * Who is online now (Settings > Miscellaneous > Check if Customer Online), for many customers at once: each router is
 * asked once for its hotspot and PPP sessions (and its simple queues when a static plan is on it), and RADIUS once for
 * its open sessions, instead of one router connection per customer. The answer is kept 30 seconds (Redis when it is on,
 * else a private file), so the customer list, its Online tab and a customer's page share it.
 */
class CustomerOnline
{
    const TTL = 30;

    /** RADIUS devices: online is an open accounting session */
    const RADIUS_DEVICES = ['Radius', 'RadiusALE', 'RadiusChillispot', 'RadiusRest'];

    /** MikroTik devices, and the session list on the router each one is online in */
    const ROUTER_LISTS = ['MikrotikHotspot' => 'hotspot', 'MikrotikPppoe' => 'ppp', 'MikrotikVpn' => 'ppp', 'MikrotikStatic' => 'queue'];

    /**
     * State per customer id: ['state' => 'online'|'offline'|'error'|'none', 'message' => text]. none: no active plan;
     * error: a router of theirs did not answer (and no other plan of theirs is online).
     */
    public static function statuses(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['state' => 'none', 'message' => ''];
        }
        if (!$ids) {
            return $out;
        }
        $plans = self::activePlans($ids);
        if (!$plans) {
            return $out;
        }
        $customers = [];
        foreach (ORM::for_table('tbl_customers')->select_many('id', 'username', 'pppoe_username')->where_in('id', array_keys($plans))->find_array() as $c) {
            $customers[(int) $c['id']] = $c;
        }
        $snap = self::snapshot();
        foreach ($plans as $cid => $list) {
            if (isset($customers[$cid])) {
                $out[$cid] = self::stateOf($customers[$cid], $list, $snap);
            }
        }
        return $out;
    }

    /** One customer on one plan (a customer's page, the active plans list): the same states as statuses() */
    public static function forPlan($customer, $plan): array
    {
        if (!$customer || !$plan) {
            return ['state' => 'none', 'message' => ''];
        }
        $device = self::deviceOf($plan);
        return self::stateOf(
            ['id' => $customer['id'], 'username' => $customer['username'], 'pppoe_username' => $customer['pppoe_username'] ?? ''],
            [['device' => $device, 'router' => (string) $plan['routers'], 'plan' => $plan]],
            self::snapshot()
        );
    }

    /**
     * State per recharge id (the active customers list, a row a plan): online on that plan's router or RADIUS; none for
     * one that has ended. A voucher's (customer id 0) is found by its username.
     */
    public static function recharges(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $out = [];
        if (!$ids) {
            return $out;
        }
        $rows = ORM::for_table('tbl_user_recharges')->select_many('id', 'customer_id', 'username', 'plan_id', 'routers', 'status')->where_in('id', $ids)->find_array();
        // their plans and customers in one query each, not one a row
        $plans = [];
        $planIds = array_values(array_unique(array_map(function ($r) { return (int) $r['plan_id']; }, $rows)));
        if ($planIds) {
            foreach (ORM::for_table('tbl_plans')->where_in('id', $planIds)->find_many() as $p) {
                $plans[(int) $p['id']] = $p;
            }
        }
        $customers = [];
        $customerIds = array_values(array_filter(array_unique(array_map(function ($r) { return (int) $r['customer_id']; }, $rows))));
        if ($customerIds) {
            foreach (ORM::for_table('tbl_customers')->select_many('id', 'username', 'pppoe_username')->where_in('id', $customerIds)->find_array() as $c) {
                $customers[(int) $c['id']] = $c;
            }
        }
        $snap = null;
        foreach ($rows as $r) {
            $out[(int) $r['id']] = ['state' => 'none', 'message' => ''];
            $p = $plans[(int) $r['plan_id']] ?? null;
            if ($r['status'] !== 'on' || !$p) {
                continue;
            }
            $c = $customers[(int) $r['customer_id']] ?? null;
            $who = $c ? ['id' => $c['id'], 'username' => $c['username'], 'pppoe_username' => $c['pppoe_username']]
                : ['id' => 0, 'username' => $r['username'], 'pppoe_username' => ''];
            $snap = $snap ?? self::snapshot();
            $out[(int) $r['id']] = self::stateOf($who, [['device' => self::deviceOf($p), 'router' => (string) ($r['routers'] ?: $p['routers']), 'plan' => $p]], $snap);
        }
        return $out;
    }

    /** The ids of every active plan (recharge) whose customer is online on it now (the active customers' Online tab) */
    public static function onlineRechargeIds(): array
    {
        $ids = [];
        $all = array_map('intval', array_column(ORM::for_table('tbl_user_recharges')->select('id')->where('status', 'on')->find_array(), 'id'));
        foreach (array_chunk($all, 1000) as $chunk) {
            foreach (self::recharges($chunk) as $id => $st) {
                if ($st['state'] === 'online') {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    /** The ids of every customer online now (the Online tab) */
    public static function onlineIds(): array
    {
        $ids = [];
        foreach (array_chunk(array_keys(self::activePlans(null)), 1000) as $chunk) {
            foreach (self::statuses($chunk) as $id => $s) {
                if ($s['state'] === 'online') {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    /** customer id => their active plans [['device', 'router', 'plan']]; null: every customer with one */
    private static function activePlans(?array $ids): array
    {
        $q = ORM::for_table('tbl_user_recharges')->select_many('customer_id', 'plan_id', 'routers')->where('status', 'on');
        if ($ids !== null) {
            $q->where_in('customer_id', $ids);
        }
        $rows = $q->find_array();
        $planIds = array_values(array_unique(array_map(function ($r) {
            return (int) $r['plan_id'];
        }, $rows)));
        $planRows = [];
        foreach (array_chunk($planIds, 1000) as $chunk) {
            foreach (ORM::for_table('tbl_plans')->where_in('id', $chunk)->find_many() as $p) {
                $planRows[(int) $p['id']] = $p;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $p = $planRows[(int) $r['plan_id']] ?? null;
            if (!$p) {
                continue;
            }
            $out[(int) $r['customer_id']][] = ['device' => self::deviceOf($p), 'router' => (string) ($r['routers'] ?: $p['routers']), 'plan' => $p];
        }
        return $out;
    }

    /** The plan's device class (a legacy plan's is filled in by Package::getDevice, as everywhere else) */
    private static function deviceOf($plan): string
    {
        if (empty($plan['device'])) {
            Package::getDevice($plan);
        }
        return (string) $plan['device'];
    }

    private static function stateOf(array $c, array $plans, array $snap): array
    {
        $names = array_values(array_filter([strtolower((string) $c['username']), strtolower((string) ($c['pppoe_username'] ?? ''))]));
        $error = '';
        $checked = false;
        foreach ($plans as $p) {
            $device = $p['device'];
            if (in_array($device, self::RADIUS_DEVICES, true)) {
                $checked = true;
                // the sources that can hold the plan's sessions: RadiusRest's only rad_acct; the others' FreeRADIUS's radacct, or
                // rad_acct when FreeRADIUS sends its accounting to radius.php (which stores it whatever the plan's device)
                $sources = $device === 'RadiusRest' ? ['rest'] : ['mysql', 'rest'];
                foreach ($sources as $source) {
                    foreach ($names as $n) {
                        if (isset($snap['radius'][$source][$n])) {
                            return ['state' => 'online', 'message' => ''];
                        }
                    }
                }
                // not found, and a source of its sessions could not be read: not known to be offline
                foreach ($sources as $source) {
                    if (isset($snap['radius_failed'][$source])) {
                        $error = $snap['radius_failed'][$source];
                        break;
                    }
                }
                continue;
            }
            if (isset(self::ROUTER_LISTS[$device])) {
                $checked = true;
                $r = $snap['routers'][$p['router']] ?? null;
                if ($r === null || isset($r['error'])) {
                    $error = $r['error'] ?? Lang::T('Router not found');
                    continue;
                }
                foreach ($names as $n) {
                    if (isset($r[self::ROUTER_LISTS[$device]][$n])) {
                        return ['state' => 'online', 'message' => ''];
                    }
                }
                continue;
            }
            // another device (a plugin's): its own check, one call for this customer
            $state = self::askDevice($device, $c, $p);
            if ($state === true) {
                return ['state' => 'online', 'message' => ''];
            }
            if ($state === false) {
                $checked = true;
            } elseif (is_string($state)) {
                $error = $state;
            }
        }
        if ($error !== '') {
            return ['state' => 'error', 'message' => $error];
        }
        return $checked ? ['state' => 'offline', 'message' => ''] : ['state' => 'none', 'message' => ''];
    }

    /** true, false, null (the device cannot tell) or an error message */
    private static function askDevice(string $device, array $c, array $p)
    {
        global $_app_stage;
        if ($device === '' || $device === 'Voucher' || $_app_stage == 'Demo') {
            return null;
        }
        try {
            $file = Package::getDevice($p['plan'], false);
            if (!$file || $file === 'none' || !file_exists($file)) {
                return null;
            }
            require_once $file;
            if (!class_exists($device) || !method_exists($device, 'online_customer')) {
                return null;
            }
            $full = $c['id'] ? ORM::for_table('tbl_customers')->find_one($c['id']) : null;
            return (bool) (new $device())->online_customer($full ?: ['username' => $c['username'], 'pppoe_username' => $c['pppoe_username']], $p['router']);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * Everyone online, kept TTL seconds: ['radius' => ['rest' => [username => true], 'mysql' => [...]], 'routers' => [router name => ['hotspot' =>
     * [user => true], 'ppp' => [...], 'queue' => [...]] or ['error' => message]]]. Usernames lowercase.
     */
    public static function snapshot(): array
    {
        $compute = function () {
            return self::compute();
        };
        if (class_exists('RedisCache') && RedisCache::isConnected()) {
            $res = RedisCache::remember('customers_online_v2', self::TTL, $compute);
        } else {
            $res = RedisCache::rememberFile('customers_online_v2', self::TTL, $compute);
        }
        return is_array($res) ? $res : self::compute();
    }

    private static function compute(): array
    {
        global $config;
        // radius_failed: a source that is set up but could not be read ('rest' or 'mysql' => message), so its customers show
        // an error rather than offline
        $out = ['radius' => ['rest' => [], 'mysql' => []], 'radius_failed' => [], 'routers' => []];

        // RADIUS: REST sessions (rad_acct, in PHPNuxBill's own database) and FreeRADIUS's own (radacct, only with RADIUS
        // set up), each on its own so one failing keeps the other
        try {
            foreach (ORM::for_table('rad_acct')->select('username')->distinct()
                ->where_raw("(acctstatustype = 'Start' OR acctstatustype = 'Interim-Update' OR acctstatustype IS NULL)")->find_array() as $r) {
                $out['radius']['rest'][strtolower((string) $r['username'])] = true;
            }
        } catch (Throwable $e) {
            $out['radius_failed']['rest'] = Lang::T('RADIUS sessions could not be read') . ': ' . $e->getMessage();
        }
        if (!empty($config['radius_enable'])) {
            $failed = '';
            foreach ([['radacct', 'radius'], ['radacct', null]] as [$tbl, $conn]) {
                try {
                    $q = $conn ? ORM::for_table($tbl, $conn) : ORM::for_table($tbl);
                    foreach ($q->select('username')->distinct()->where_null('acctstoptime')->find_array() as $r) {
                        $out['radius']['mysql'][strtolower((string) $r['username'])] = true;
                    }
                    $failed = '';
                    break;
                } catch (Throwable $e) {
                    $failed = $failed ?: $e->getMessage(); // the RADIUS connection's own error, the one that matters
                }
            }
            if ($failed !== '') {
                $out['radius_failed']['mysql'] = Lang::T('RADIUS sessions could not be read') . ': ' . $failed;
            }
        }

        // routers: only those with an active MikroTik plan, and only the lists those plans need
        $need = [];
        foreach (self::activePlans(null) as $list) {
            foreach ($list as $p) {
                if (isset(self::ROUTER_LISTS[$p['device']])) {
                    $need[$p['router']][self::ROUTER_LISTS[$p['device']]] = true;
                }
            }
        }
        foreach ($need as $name => $lists) {
            $out['routers'][$name] = self::askRouter((string) $name, array_keys($lists));
        }
        return $out;
    }

    private static function askRouter(string $name, array $lists): array
    {
        global $_app_stage;
        $r = ORM::for_table('tbl_routers')->where('name', $name)->find_one();
        if (!$r) {
            return ['error' => Lang::T('Router not found')];
        }
        if (!$r['enabled']) {
            return ['error' => Lang::T('Router disabled')];
        }
        if ($_app_stage == 'Demo') {
            return [];
        }
        $commands = ['hotspot' => ['/ip/hotspot/active/print', 'user'], 'ppp' => ['/ppp/active/print', 'name'], 'queue' => ['/queue/simple/print', 'name']];
        try {
            $client = Mikrotik::getClient($r['ip_address'], $r['username'], $r['password'], null, 3);
            if (!$client) {
                return ['error' => Lang::T('Router not answering')];
            }
            $got = [];
            foreach ($lists as $list) {
                [$command, $field] = $commands[$list];
                $req = new PEAR2\Net\RouterOS\Request($command);
                $req->setArgument('.proplist', $field);
                $got[$list] = [];
                foreach ($client->sendSync($req) as $resp) {
                    if ($resp->getType() === PEAR2\Net\RouterOS\Response::TYPE_DATA) {
                        $got[$list][strtolower((string) $resp->getProperty($field))] = true;
                    }
                }
            }
            return $got;
        } catch (Throwable $e) {
            return ['error' => Lang::T('Router not answering') . ': ' . $e->getMessage()];
        }
    }
}
