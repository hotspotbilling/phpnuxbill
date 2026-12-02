<?php

use PEAR2\Net\RouterOS;

class MikrotikStatic
{
    // set while remove_customer() puts the expired plan on: only then is the address left on the Expired list. A plan that is
    // also some plan's expiry fallback can be bought directly, and that renewal must take the address off the list
    private $expiring = false;

    public function sync_customer($customer, $plan)
    {
        // the cron's expiry takes this per-customer lock across taking the access off and marking the recharge off: held here from
        // the recharge check to the last router write, so an expiry cannot fall between them and have its block undone. Taken only
        // where the database keeps the locks a connection already holds (a caller holding it, the router sync, takes it again)
        $lock = null;
        if ((int) $customer['id'] > 0 && (class_exists('MikrotikVpn') || DeviceLoader::load('MikrotikVpn')) && MikrotikVpn::nestedLocks()) {
            $lock = 'phpnuxbill_exp_c_' . (int) $customer['id'];
            try {
                $got = (int) ORM::getDb()->query('SELECT GET_LOCK(' . ORM::getDb()->quote($lock) . ', 5)')->fetchColumn() === 1;
            } catch (Throwable $e) {
                $got = false;
            }
            if (!$got) {
                throw new Exception(Lang::T('The customer is being changed by another request right now: nothing was sent. Try again in a moment.'));
            }
        }
        try {
            $this->syncLocked($customer, $plan, $lock !== null);
        } finally {
            if ($lock !== null) {
                try {
                    ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($lock) . ')');
                } catch (Throwable $e) {
                }
            }
        }
    }

    private function syncLocked($customer, $plan, $guarded = true)
    {
        // only an active, unexpired recharge of this plan is sent: an expired one (the cron has not turned it off yet) would otherwise
        // recreate the queue and take the address off the Expired list
        $t = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])->where('status', 'on')->find_one();
        if (!$t || strtotime($t['expiration'] . ' ' . $t['time']) <= time()) {
            throw new Exception(Lang::T('The customer has no active recharge of this plan: nothing was sent.'), 409);
        }
        $addErr = null;
        try {
            $this->add_customer($customer, $plan); // every refusal is thrown by add_customer() itself
        } catch (Exception $e) {
            if ($guarded) {
                throw $e;
            }
            $addErr = $e; // it may have changed access already (a queue saved, the address taken off the list): reconciled below first
        }
        // a plan change or a router move (plan.php, a recharge onto another plan) updates this same recharge row with no lock shared
        // with this sync, after its own device writes: one saved while this was sent means what was written is the old plan's. It is
        // taken back (the old router's access taken off again, or the current plan's queue sent again on the same router) and the
        // sync of this customer is refused, never counted as done
        $now = ORM::for_table('tbl_user_recharges')->find_one($t['id']);
        $moved = $now && ((string) $now['plan_id'] !== (string) $t['plan_id'] || (string) $now['routers'] !== (string) $t['routers']);
        if ($moved && $now['status'] === 'on') {
            $fixErr = null;
            try {
                // an entitlement that has expired meanwhile is given nothing: the stale access written above is taken off
                if ((string) $now['routers'] !== (string) $t['routers'] || strtotime($now['expiration'] . ' ' . $now['time']) <= time()) {
                    $this->remove_customer($customer, $plan);
                } else {
                    $np = ORM::for_table('tbl_plans')->find_one($now['plan_id']);
                    if ($np && (string) $np['device'] === 'MikrotikStatic' && (string) $np['routers'] === (string) $plan['routers']) {
                        $this->add_customer($customer, $np);
                    } elseif ($np && (string) $np['device'] !== 'MikrotikStatic') {
                        // moved to another driver's plan on this router (plan.php took the Static access off before adding the new
                        // one): the queue written above is stale, and is taken off as that plan change did (no expired plan applied)
                        $old = clone $plan;
                        $old['plan_expired'] = 0;
                        $this->remove_customer($customer, $old);
                    }
                }
            } catch (Exception $e) {
                $fixErr = $e;
            }
            throw new Exception(Lang::T('The recharge was changed by another request while it was sent: run the sync again.')
                . ($fixErr !== null ? ' ' . $fixErr->getMessage() : ''), 409, $fixErr ?? $addErr);
        }
        if (!$guarded) {
            // no shared lock with the cron's expiry on this database (nested locks are not kept): an expiry that took the access off
            // between the check above and the writes is looked for now, and its removal done again, so the address is not left
            // off the Expired list for a recharge that is off
            if (!$now || $now['status'] !== 'on' || strtotime($now['expiration'] . ' ' . $now['time']) <= time()) {
                $removeErr = null;
                try {
                    $this->remove_customer($customer, $plan);
                } catch (Exception $e) {
                    $removeErr = $e;
                }
                // a renewal shares no lock with this either, and sends its access before it saves the recharge: one saved while
                // the access was being taken off is read now, and this plan's access given back, so the renewal is not undone
                $again = ORM::for_table('tbl_user_recharges')->find_one($t['id']);
                if ($again && $again['status'] === 'on' && strtotime($again['expiration'] . ' ' . $again['time']) > time()
                    && (string) $again['plan_id'] === (string) $t['plan_id'] && (string) $again['routers'] === (string) $t['routers']) {
                    $this->add_customer($customer, $plan); // a refusal is thrown as this sync's result
                    // read once more after the access was given back: a change saved meanwhile (moved, expired, turned off) means
                    // what was just written is not this recharge's any more, so it is taken off again and the sync is refused
                    $last = ORM::for_table('tbl_user_recharges')->find_one($t['id']);
                    if (!$last || $last['status'] !== 'on' || strtotime($last['expiration'] . ' ' . $last['time']) <= time()
                        || (string) $last['plan_id'] !== (string) $t['plan_id'] || (string) $last['routers'] !== (string) $t['routers']) {
                        $fixErr = null;
                        try {
                            $np = null;
                            if ($last && $last['status'] === 'on' && strtotime($last['expiration'] . ' ' . $last['time']) > time()
                                && (string) $last['routers'] === (string) $t['routers']) {
                                $np = ORM::for_table('tbl_plans')->find_one($last['plan_id']);
                            }
                            if ($np && (string) $np['device'] === 'MikrotikStatic' && (string) $np['routers'] === (string) $plan['routers']) {
                                $this->add_customer($customer, $np); // the newer plan on the same router: its access, not none
                            } else {
                                $this->remove_customer($customer, $plan);
                            }
                        } catch (Exception $e) {
                            $fixErr = $e;
                        }
                        throw new Exception(Lang::T('The recharge was changed by another request while it was sent: run the sync again.')
                            . ($fixErr !== null ? ' ' . $fixErr->getMessage() : ''), 409, $fixErr ?? $addErr);
                    }
                    if ($addErr !== null) {
                        throw $addErr;
                    }
                    return;
                }
                if ($removeErr !== null) {
                    throw $removeErr;
                }
                throw new Exception(Lang::T('The customer has no active recharge of this plan: nothing was sent.'), 409, $addErr);
            }
        }
        if ($addErr !== null) {
            throw $addErr; // still eligible: the original result (a partial 207 included) stands
        }
    }

    // show Description
    public function description()
    {
        return [
            'title' => 'Mikrotik STATIC',
            'description' => 'To handle connection between PHPNuxBill with Mikrotik STATIC',
            'author' => 'Gerandonk',
            'url' => [
                'Github' => 'https://github.com/gerandonk/Mikrotik-StaticIP',
                'Telegram' => 'https://t.me/sklitinov',
                'Donate' => 'https://paypal.me/sklitinov'
            ]
        ];
    }

    public function add_customer($customer, $plan)
    {
        global $isChangePlan;
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $cid = $this->getIdByCustomer($customer, $client, true); // a refused lookup is thrown, never taken for a missing queue
        $isExp = $this->expiring;
        if (empty($cid)) {
            //customer not exists, add it
            $this->addStaticUser($client, $plan, $customer, $isExp);
        } else {
            $bw = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
            $unitdown = $bw['rate_down_unit'] == 'Kbps' ? 'K' : 'M';
            $unitup = $bw['rate_up_unit'] == 'Kbps' ? 'K' : 'M';
            $rate = $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown;
            if (!empty(trim($bw['burst']))) {
                $rate .= ' ' . $bw['burst'];
            }
            //$setRequest = new RouterOS\Request('/ip/dhcp-server/lease/set');
            $setRequest = new RouterOS\Request('/queue/simple/set');
            $setRequest->setArgument('numbers', $cid);
            if (!empty($customer['pppoe_username'])) {
                $setRequest->setArgument('name', $customer['pppoe_username']);
            } else {
                $setRequest->setArgument('name', $customer['username']);
            }
            $setRequest->setArgument('target', $customer['pppoe_ip']);
            $setRequest->setArgument('max-limit', $rate);
            $setRequest->setArgument('comment', $plan['name_plan'] . ' | ' . $customer['fullname'] . ' | ' . $customer['email'] . ' | ' . implode(', ', User::getBillNames($customer['id'])));
            // the expired entry is cleared only once the router has taken the queue change: a refused change keeps it blocked
            $this->queueWritten($client->sendSync($setRequest));
            if (!$isExp) {
                $this->clearExpired($client, $customer['pppoe_ip']);
            }
        }
    }

    /**
     * A queue add or set the router refused (a !trap) is thrown as a failed provisioning, in every mode (not only during a sync):
     * nothing was saved, so the customer stays on the Expired list and no cleanup follows.
     */
    private function queueWritten($res)
    {
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        return $res;
    }

    /**
     * Take the customer's address off the Expired list, after the queue for it is in place. A cleanup the router refuses or does
     * not answer is thrown as a partial update (MikrotikPppoe::PARTIAL), in every mode: the queue was saved, the address may
     * still be blocked.
     */
    private function clearExpired($client, $ip)
    {
        try {
            $err = $this->removeIpFromAddressList($client, $ip);
        } catch (Exception $e) {
            // no answer (the connection is dropped): the queue was saved, whether the address left the list is not known
            throw new Exception(Lang::T('Saved, but the address could not be taken off the Expired list') . ': ' . $e->getMessage(), 207, $e);
        }
        if ($err !== null) {
            throw new Exception(Lang::T('Saved, but the address could not be taken off the Expired list') . ': ' . $err, 207);
        }
    }

    public function remove_customer($customer, $plan)
    {
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table("tbl_plans")->find_one($plan['plan_expired']);
            if ($p) {
                // the customer's account is on the paid plan's router: the expired profile is applied there (as MikrotikVpn does), so the
                // account changed and the sessions ended below are on one router, never a second account made on another
                if ((string) $p['routers'] !== (string) $plan['routers']) {
                    $p = clone $p;
                    $p->routers = (string) $plan['routers'];
                }
                // the address goes on the Expired list even when the expired plan's queue was refused (thrown below)
                $queueErr = null;
                $this->expiring = true;
                try {
                    $this->add_customer($customer, $p);
                } catch (Exception $e) {
                    $queueErr = $e;
                } finally {
                    $this->expiring = false;
                }
                $listErr = $this->expiredListAdd($client, $customer);
                if ($queueErr !== null) {
                    if ($listErr !== null) {
                        // both refused: both are said
                        throw new Exception($queueErr->getMessage() . '; ' . Lang::T('the address could not be put on the Expired list') . ': ' . $listErr, (int) $queueErr->getCode(), $queueErr);
                    }
                    throw $queueErr;
                }
                $this->throwListPartial($listErr);
                return;
            }
        }
        $listErr = $this->expiredListAdd($client, $customer);
        // the queue lookups and removals are read: an absent queue is a removal done, a refused one is not
        // each name is tried whatever happened to the other, and a connection that dropped is made again once
        $mikrotikRow = $mikrotik;
        $tryRemove = function ($name) use (&$client, $mikrotikRow) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    return $this->removeStaticUser($client, $name);
                } catch (Exception $e) {
                    $lost = in_array($e->getCode(), [408, 503], true); // no answer, or closed (RouterApi)
                    if ($lost && $attempt === 0) {
                        try {
                            $client = $this->getClient($mikrotikRow['ip_address'], $mikrotikRow['username'], $mikrotikRow['password']);
                            continue;
                        } catch (Exception $e2) {
                            return $e->getMessage();
                        }
                    }
                    return $e->getMessage();
                }
            }
            return null;
        };
        $queueErr = $tryRemove($customer['username']);
        if (!empty($customer['pppoe_username'])) {
            // tried whatever the first one answered; both refusals are said
            $second = $tryRemove($customer['pppoe_username']);
            if ($second !== null) {
                $queueErr = $queueErr === null ? $second : $queueErr . '; ' . $second;
            }
        }
        if ($queueErr !== null) {
            // not a partial result (207): the queue is still there. Both results are said when the list add failed too
            throw new Exception(Lang::T('The customer\'s queue could not be removed') . ': ' . $queueErr
                . ($listErr !== null ? '; ' . Lang::T('the address could not be put on the Expired list') . ': ' . $listErr : ''));
        }
        $this->throwListPartial($listErr); // the queues are gone, only the address is not blocked: a partial result
    }

    /** The router's refusal of the address-list add (or the lost connection's message), null when the address is on the list */
    private function expiredListAdd($client, $customer)
    {
        try {
            return $this->addIpToAddressList($client, $customer['pppoe_ip'], 'Expired', $customer['username']);
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    private function throwListPartial($listErr)
    {
        if ($listErr !== null) {
            throw new Exception(Lang::T('Saved, but the address could not be put on the Expired list') . ': ' . $listErr, 207);
        }
    }

    // customer change username
    public function change_username($plan, $from, $to)
    {
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        //check if customer exists
        $cid = $this->queueId($client, $from, true);
        if (!empty($cid)) {
            $setRequest = new RouterOS\Request('/queue/simple/set');
            $setRequest->setArgument('numbers', $cid);
            $setRequest->setArgument('name', $to);
            // a refused rename is thrown, so the caller does not go on as if it had worked
            $this->queueWritten($client->sendSync($setRequest));
        }
    }

    public function add_plan($plan)
    {
    }

    /**
     * Function to ID by username from Mikrotik. A lookup the router refuses (a !trap) is thrown (unless $checked is false), so a
     * refusal is never taken for "no such queue" and no queue is made on it; empty means the router answered and has none.
     */
    public function getIdByCustomer($customer, $client, $checked = true)
    {
        $id = $this->queueId($client, $customer['username'], $checked);
        if (empty($id) && !empty($customer['pppoe_username'])) {
            $id = $this->queueId($client, $customer['pppoe_username'], $checked);
        }
        return $id;
    }

    /** The .id of the queue with this name (empty when none); with $checked, the router's refusal is thrown */
    private function queueId($client, $name, $checked)
    {
        $printRequest = new RouterOS\Request('/queue/simple/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        if ($res instanceof RouterOS\ResponseCollection) {
            $res->rewind(); // error() iterated the replies: back to the first, for getProperty()
        }
        return $res->getProperty('.id');
    }

    public function update_plan($old_name, $new_plan)
    {
    }

    function remove_plan($plan)
    {
    }

    public function add_pool($pool)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $mikrotik = $this->info($pool['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $addRequest = new RouterOS\Request('/ip/pool/add');
        $client->sendSync(
            $addRequest
                ->setArgument('name', $pool['pool_name'])
                ->setArgument('ranges', $pool['range_ip'])
        );
    }

    public function update_pool($old_pool, $new_pool)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $mikrotik = $this->info($new_pool['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ip pool print .proplist=.id',
            RouterOS\Query::where('name', $old_pool['pool_name'])
        );
        $poolID = $client->sendSync($printRequest)->getProperty('.id');
        if (empty($poolID)) {
            $this->add_pool($new_pool);
        } else {
            $setRequest = new RouterOS\Request('/ip/pool/set');
            $client->sendSync(
                $setRequest
                    ->setArgument('numbers', $poolID)
                    ->setArgument('name', $new_pool['pool_name'])
                    ->setArgument('ranges', $new_pool['range_ip'])
            );
        }
    }

    public function remove_pool($pool)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $mikrotik = $this->info($pool['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ip pool print .proplist=.id',
            RouterOS\Query::where('name', $pool['pool_name'])
        );
        $poolID = $client->sendSync($printRequest)->getProperty('.id');
        $removeRequest = new RouterOS\Request('/ip/pool/remove');
        $client->sendSync(
            $removeRequest
                ->setArgument('numbers', $poolID)
        );
    }


    public function online_customer($customer, $router_name)
    {
        $mikrotik = $this->info($router_name);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/queue simple print',
            RouterOS\Query::where('name', $customer['username'])
        );
        return $client->sendSync($printRequest)->getProperty('.id');
    }

    public function info($name)
    {
        return ORM::for_table('tbl_routers')->where('name', $name)->find_one();
    }

    public function getClient($ip, $user, $pass)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        [$host, $port] = RouterAddress::split($ip); // "host:port", or "[IPv6]:port"
        return RouterApi::deviceClient($host, $user, $pass, $port); // every read time-limited
    }

    public function removeStaticUser($client, $username)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $printRequest = new RouterOS\Request('/queue/simple/print');
        //$printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $res = $client->sendSync($printRequest);
        if (($err = RouterApi::error($res)) !== null) {
            return $err;
        }
        if ($res instanceof RouterOS\ResponseCollection) {
            $res->rewind(); // error() iterated the replies: the first one is read below (as queueId() does)
        }
        $id = $res->getProperty('.id');
        if (empty($id)) {
            return null; // no such queue: nothing to remove
        }
        $removeRequest = new RouterOS\Request('/queue/simple/remove');
        $removeRequest->setArgument('numbers', $id);
        return RouterApi::error($client->sendSync($removeRequest));
    }

    public function addStaticUser($client, $plan, $customer, $isExp = false)
    {
        $bw = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
        $unitdown = $bw['rate_down_unit'] == 'Kbps' ? 'K' : 'M';
        $unitup = $bw['rate_up_unit'] == 'Kbps' ? 'K' : 'M';
        $rate = $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown;
        if (!empty(trim($bw['burst']))) {
            $rate .= ' ' . $bw['burst'];
        }
        $setRequest = new RouterOS\Request('/queue/simple/add');
        if (!empty($customer['pppoe_username'])) {
            $setRequest->setArgument('name', $customer['pppoe_username']);
        } else {
            $setRequest->setArgument('name', $customer['username']);
        }
        $setRequest->setArgument('target', $customer['pppoe_ip']);
        $setRequest->setArgument('max-limit', $rate);
        $setRequest->setArgument('comment', $plan['name_plan'] . ' | ' . $customer['fullname'] . ' | ' . $customer['email'] . ' | ' . implode(', ', User::getBillNames($customer['id'])));
        // the queue first: the customer leaves the Expired list only once the router has confirmed the queue that limits them
        $this->queueWritten($client->sendSync($setRequest));
        if (!$isExp) {
            $this->clearExpired($client, $customer['pppoe_ip']);
        }
    }

    public function removeStaticActive($client, $username)
    {
    }

    public function getIpStaticUser($client, $username)
    {
    }

    /** RouterOS keeps a single-address entry as the bare address: "10.0.0.5/32" (accepted by the customer form) is looked for as "10.0.0.5" */
    private static function listAddress($ip)
    {
        $ip = trim((string) $ip);
        return preg_match('~^([0-9.]+)/32$~', $ip, $m) ? $m[1] : $ip;
    }

    public function addIpToAddressList($client, $ip, $listName, $comment = '')
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $ip = self::listAddress($ip);
        $addRequest = new RouterOS\Request('/ip/firewall/address-list/add');
        $err = RouterApi::error($client->sendSync(
            $addRequest
                ->setArgument('address', $ip)
                ->setArgument('comment', $comment)
                ->setArgument('list', $listName)
        ));
        // an address already on the list is what was asked for
        if ($err !== null && stripos($err, 'already have') !== false) {
            // ... but only an enabled entry blocks anything: one left disabled is switched on, and a refusal of that is returned
            $find = new RouterOS\Request('/ip/firewall/address-list/print');
            $find->setArgument('.proplist', '.id,disabled');
            $find->setQuery(RouterOS\Query::where('address', $ip)->andWhere('list', $listName));
            $res = $client->sendSync($find);
            if (($e2 = RouterApi::error($res)) !== null) {
                return $e2;
            }
            $disabledId = null;
            foreach ($res as $r) {
                if ($r->getType() !== RouterOS\Response::TYPE_DATA) {
                    continue;
                }
                // RouterOS writes a boolean as true/false (the API) or yes/no (some versions): both spellings of "disabled" count
                if (!in_array(strtolower((string) RouterApi::text($r->getProperty('disabled'))), ['true', 'yes'], true)) {
                    return null; // an enabled entry is there
                }
                $disabledId = $disabledId ?? $r->getProperty('.id');
            }
            if ($disabledId === null) {
                return $err; // told it exists, yet none is listed: not established
            }
            $enable = new RouterOS\Request('/ip/firewall/address-list/enable');
            return RouterApi::error($client->sendSync($enable->setArgument('numbers', $disabledId)));
        }
        return $err; // the router's refusal, or null when added
    }

    public function removeIpFromAddressList($client, $ip, $listName = 'Expired')
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $ip = self::listAddress($ip);
        // only the entry for this address on this list: the same address on another list is left alone
        $printRequest = new RouterOS\Request(
            '/ip firewall address-list print .proplist=.id',
            RouterOS\Query::where('address', $ip)->andWhere('list', $listName)
        );
        $res = $client->sendSync($printRequest);
        if (($err = RouterApi::error($res)) !== null) {
            return $err;
        }
        // every entry for this address on this list (RouterOS accepts duplicates, a disabled one among them is harmless but is taken
        // off too): one left behind would keep the address blocked. Each is tried; the first refusal is returned after all.
        $ids = [];
        foreach ($res as $r) {
            if ($r->getType() === RouterOS\Response::TYPE_DATA) {
                $one = RouterApi::text($r->getProperty('.id'));
                if ($one !== null && $one !== '') {
                    $ids[] = $one;
                }
            }
        }
        $first = null;
        foreach ($ids as $one) { // none: not on the list, nothing to take off
            $removeRequest = new RouterOS\Request('/ip/firewall/address-list/remove');
            $err = RouterApi::error($client->sendSync($removeRequest->setArgument('numbers', $one)));
            $first = $first ?? $err;
        }
        return $first;
    }
}
