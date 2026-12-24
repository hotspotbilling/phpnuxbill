<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * This is Core, don't modification except you want to contribute
 * better create new plugin
 **/

use PEAR2\Net\RouterOS;

class MikrotikHotspot
{
    // set while sync_customer() runs: a change the router refuses is thrown, so the sync counts that customer as not sent
    private $strict = false;

    // change_username(): the .id of the record whose rename was sent (null until the write is sent), so a caller whose call failed
    // can tell a lookup that failed (nothing renamed) from a write whose answer was lost, and undo only that very record
    public $renameWrite = null;

    // update_plan() / add_plan(): the router's .id of the profile this call renamed or made, set before the rename is sent (and from
    // the add's answer), null when none. services.php keeps it in its rename note, so a retry updates that very profile and no other
    public $planWrite = null;

    // update_plan(): called with the profile's .id just before a rename is sent (services.php records its recovery note there, so a
    // request that dies after the router took the rename still leaves the note naming that profile). A throw stops the rename
    public $beforePlanWrite = null;

    // show Description
    function description()
    {
        return [
            'title' => 'Mikrotik Hotspot',
            'description' => 'To handle connection between PHPNuxBill with Mikrotik Hotspot',
            'author' => 'ibnux',
            'url' => [
                'Github' => 'https://github.com/hotspotbilling/phpnuxbill/',
                'Telegram' => 'https://t.me/phpnuxbill',
                'Donate' => 'https://paypal.me/ibnux'
            ]
        ];
    }


    /** A Limited plan must name a known limit type: otherwise it would be sent as unlimited (checked before the router is touched) */
    private function assertLimitType($plan)
    {
        if ($plan['typebp'] == 'Limited' && !in_array($plan['limit_type'], ['Time_Limit', 'Data_Limit', 'Both_Limit'], true)) {
            throw new Exception(Lang::T('The plan is Limited but has no valid limit type: nothing was sent to the router.'));
        }
    }

    function add_customer($customer, $plan)
    {
        $this->assertLimitType($plan);
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
		$isExp = ORM::for_table('tbl_plans')->select("id")->where('plan_expired', $plan['id'])->find_one();
        // the data limit (a plugin may add to it) is worked out before the old user is removed: a lookup that fails leaves it in place
        $dataLimit = $this->bytesLimit($plan, $customer);
        DataUsage::beforeRemove($customer, $plan); // its counters go with the user
        $this->removeHotspotUser($client, $customer['username']);
        $this->resetMarkClear($plan, $customer); // a new account: an expiry clean-up pending for the old one is not this one's
        $ended = $isExp && $this->removeHotspotActiveUser($client, $customer['username']);
        $this->addHotspotUser($client, $plan, $customer, $dataLimit, $ended);
    }
	
	function sync_customer($customer, $plan)
	{
		$this->strict = true;
		try {
			$this->syncCustomer($customer, $plan);
		} finally {
			$this->strict = false;
		}
	}

	/** A command's replies; during a sync, the router's refusal (a !trap) is thrown instead of passing unnoticed */
	private function checked($res)
	{
		if ($this->strict && ($err = RouterApi::error($res)) !== null) {
			throw new Exception($err);
		}
		if ($res instanceof RouterOS\ResponseCollection) {
			$res->rewind(); // error() iterated the replies: back to the first, for getProperty()
		}
		return $res;
	}

	/** The plan's limit-uptime as RouterOS writes it ("2:00:00", "00:30:00"), or null when the plan has no time limit */
	private function uptimeLimit($plan)
	{
		if ($plan['typebp'] != "Limited" || !in_array($plan['limit_type'], ['Time_Limit', 'Both_Limit'], true)) {
			return null;
		}
		return ($plan['time_unit'] == 'Hrs') ? $plan['time_limit'] . ":00:00" : "00:" . $plan['time_limit'] . ":00";
	}

	/** The plan's limit-bytes-total in bytes, or null when the plan has no data limit; for a customer, what the
	 *  customer_data_limit hook makes of it (data a plugin has added) */
	private function bytesLimit($plan, $customer = null)
	{
		if ($plan['typebp'] != "Limited" || !in_array($plan['limit_type'], ['Data_Limit', 'Both_Limit'], true)) {
			return null;
		}
		$bytes = ($plan['data_unit'] == 'GB') ? $plan['data_limit'] . "000000000" : $plan['data_limit'] . "000000";
		return $customer ? customer_data_limit($bytes, $customer, $plan, 'MikrotikHotspot') : $bytes;
	}

	/** What a sync writes: both limits, "0" (no limit) for one the plan has not, so an obsolete limit is cleared */
	private function planLimits($plan, $customer = null)
	{
		return ['limit-uptime' => $this->uptimeLimit($plan) ?? '0', 'limit-bytes-total' => $this->bytesLimit($plan, $customer) ?? '0'];
	}

	private function syncCustomer($customer, $plan)
	{
		$this->assertLimitType($plan);
		// the active recharge of this plan (not any recharge of the username, which may be a PPPoE one), looked for before the router
		// is contacted: a customer without one gets the 409 even when the router is offline
		// the recharge of this plan on the router the plan names now: another plan or router is not this sync's (no update of it)
		$t = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])->where('routers', $plan['routers'])->where('status', 'on')->find_one();
		if (!$t) {
			// a deliberate skip, said to the caller (409), so the sync is not counted as done
			throw new Exception(Lang::T('The customer has no active recharge of this plan: nothing was sent.'), 409);
		}
		$mikrotik = $this->info($plan['routers']);
		$client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
		if ($t) {
			$printRequest = new RouterOS\Request('/ip/hotspot/user/print');
			$printRequest->setArgument('.proplist', '.id');
			$printRequest->setQuery(RouterOS\Query::where('name', $customer['username']));
			// a refused lookup (!trap) is thrown here, before anything is removed or added; an empty answer means no such user
			$userInfo = $this->checked($client->sendSync($printRequest));
			$id = $userInfo->getProperty('.id');
			if (!empty($id)) {
				// an existing user is changed in place (never removed first), so its usage counters are kept; the plan's limits
				// are set too ("0" is no limit), so a plan whose limits changed is followed
				$setRequest = new RouterOS\Request('/ip/hotspot/user/set');
				$setRequest->setArgument('numbers', $id);
				$setRequest->setArgument('profile', $plan['name_plan']);
				$setRequest->setArgument('password', $customer['password']);
				foreach ($this->planLimits($plan, $customer) as $k => $v) {
					$setRequest->setArgument($k, $v);
				}
				$this->checked($client->sendSync($setRequest));
				$this->resetMarkClear($plan, $customer); // the paid profile is back: a later expiry resets the counters again
			} else {
				// a missing user only is made, and nothing is removed (the add is refused if one appeared meanwhile)
				$isExp = ORM::for_table('tbl_plans')->select("id")->where('plan_expired', $plan['id'])->find_one();
				// the data limit is worked out before any session is ended: a lookup that fails leaves them as they are
				$dataLimit = $this->bytesLimit($plan, $customer);
				$ended = $isExp && $this->removeHotspotActiveUser($client, $customer['username']);
				$this->addHotspotUserChecked($client, $plan, $customer, $dataLimit, $ended);
			}
		}
	}


    function remove_customer($customer, $plan)
    {
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        DataUsage::beforeRemove($customer, $plan); // its counters go with the user
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table("tbl_plans")->find_one($plan['plan_expired']);
            if($p){
                // the customer's account is on the paid plan's router: the expired profile is applied there (as MikrotikVpn does), so the
                // account changed and the sessions ended below are on one router, never a second account made on another
                if ((string) $p['routers'] !== (string) $plan['routers']) {
                    $p = clone $p;
                    $p->routers = (string) $plan['routers'];
                }
                $mark = $this->resetMark($customer, $plan, $p);
                $this->applyExpiredPlan($client, $customer, $p, $mark);
                // the expired profile is on: a session that could not be ended keeps the paid one until it does, so it is a partial
                // result (207), as below (no session left is nothing to do)
                try {
                    $this->removeHotspotActiveUser($client, $customer['username'], true);
                } catch (Exception $e) {
                    throw new Exception(Lang::T('The expired plan was applied, but the session could not be disconnected') . ': ' . $e->getMessage(), 207, $e);
                }
                $this->resetMarkClear($plan, $customer); // done: the next expiry starts afresh
                return;
            }
        }
        // the account first: a refused lookup or removal is thrown as a failure (the access is still there, the recharge stays on);
        // an account already gone is a removal done, so a retry carries on to the sessions
        $this->removeHotspotUser($client, $customer['username'], true);
        // then the sessions: the account is gone, but a refused disconnect leaves one connected, so it is a partial result (207)
        // that keeps the recharge on and is retried (no session left is nothing to do)
        try {
            $this->removeHotspotActiveUser($client, $customer['username'], true);
        } catch (Exception $e) {
            throw new Exception(Lang::T('The account was removed, but its session could not be disconnected') . ': ' . $e->getMessage(), 207, $e);
        }
    }

    /**
     * remove_customer(): the account moved to the expired plan's profile on this router without being removed first. The profile is
     * made there when it is missing (a refusal is thrown before the account is touched); an existing user is changed in place (its
     * profile and the plan's limits, its counters reset as a new user's would be), a missing one is added. Every refusal is thrown,
     * so the sessions are only ended once the account is on the expired plan.
     */
    private function applyExpiredPlan($client, $customer, $p, $mark = null)
    {
        $this->assertLimitType($p);
        $find = function ($command, $name) use ($client) {
            $q = new RouterOS\Request($command);
            $q->setArgument('.proplist', '.id');
            $q->setQuery(RouterOS\Query::where('name', $name));
            $r = $client->sendSync($q);
            if (($err = RouterApi::error($r)) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            $r->rewind();
            return (string) RouterApi::text($r->getProperty('.id'));
        };
        if ($find('/ip/hotspot/user/profile/print', $p['name_plan']) === '') {
            $this->add_plan($p, true, $client); // on this connection: no second lookup of the router
        }
        $id = $find('/ip/hotspot/user/print', $customer['username']);
        if ($id === '') {
            $this->addHotspotUserChecked($client, $p, $customer);
            return;
        }
        $set = new RouterOS\Request('/ip/hotspot/user/set');
        $set->setArgument('numbers', $id);
        $set->setArgument('profile', $p['name_plan']);
        $set->setArgument('password', $customer['password']); // the saved password, as a user added in the branch above gets
        foreach ($this->planLimits($p, $customer) as $k => $v) {
            $set->setArgument($k, $v);
        }
        if (($err = RouterApi::error($client->sendSync($set))) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        // a retry of this expiry (the disconnect failed after the reset went through) does not reset again: the usage counted
        // since then is the expired plan's own
        if ($mark !== null && $this->resetMarkDone($mark)) {
            return;
        }
        // the paid period's usage does not count against the expired plan's limits (a re-added user started from zero too)
        $reset = new RouterOS\Request('/ip/hotspot/user/reset-counters');
        $reset->setArgument('numbers', $id);
        if (($err = RouterApi::error($client->sendSync($reset))) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        DataUsage::restarted($customer, $p['routers']);
        if ($mark !== null) {
            $this->resetMarkSave($mark);
        }
    }

    /**
     * The marker (tbl_appconfig) saying the counters were reset for this expiry of the account: [setting, value], keyed by the router
     * and the username, valued by the recharge (its id and when it was bought) and the expired profile. Null when the active recharge
     * cannot be read (the counters are then reset, as before)
     */
    private function resetMark($customer, $plan, $p)
    {
        try {
            $t = ORM::for_table('tbl_user_recharges')->select('id')->select('recharged_on')->select('recharged_time')
                ->where('username', $customer['username'])->where('plan_id', $plan['id'])->where('routers', $plan['routers'])
                ->where('status', 'on')->order_by_desc('id')->find_one();
        } catch (Throwable $e) {
            return null;
        }
        if (!$t) {
            return null;
        }
        return [self::resetMarkKey($plan['routers'], $customer['username']),
            (int) $t['id'] . ' ' . $t['recharged_on'] . ' ' . $t['recharged_time'] . ' ' . $p['name_plan']];
    }

    private static function resetMarkKey($router, $username)
    {
        return 'hs_exp_reset_' . md5((string) $router . "\0" . (string) $username);
    }

    /** Whether this very expiry's reset is recorded as done (an unreadable marker is not: the counters are reset again) */
    private function resetMarkDone($mark)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', $mark[0])->find_one();
            return $row && (string) $row['value'] === $mark[1];
        } catch (Throwable $e) {
            return false;
        }
    }

    private function resetMarkSave($mark)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', $mark[0])->find_one() ?: ORM::for_table('tbl_appconfig')->create();
            $row->setting = $mark[0];
            $row->value = $mark[1];
            $row->save();
        } catch (Throwable $e) {
            try {
                _log('Hotspot: the counter reset of this expiry could not be recorded (a retry resets again): ' . $e->getMessage(), 'Router');
            } catch (Throwable $ignored) {
            }
        }
    }

    /** The account was given its paid plan again, or its expiry was finished: the next expiry resets the counters afresh */
    private function resetMarkClear($plan, $customer)
    {
        try {
            ORM::for_table('tbl_appconfig')->where('setting', self::resetMarkKey($plan['routers'], $customer['username']))->delete_many();
        } catch (Throwable $e) {
            // a stale marker names an older recharge or profile, or is cleared by the next finished expiry
        }
    }

    // customer change username
    public function change_username($plan, $from, $to, $onlyId = null)
    {
        $this->renameWrite = null;
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        //check if customer exists
        $printRequest = new RouterOS\Request('/ip/hotspot/user/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $from));
        $res = $client->sendSync($printRequest);
        // a refused lookup is thrown: carrying on would let the caller's add_customer() replace whatever user has the new name
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        $res->rewind(); // the existing user's reply, wherever the error check left the pointer
        $id = $res->getProperty('.id');
        if ($onlyId !== null && (string) $id !== (string) $onlyId) {
            return; // (an undo) the user under that name is not the one renamed: nothing to put back
        }

        if (!empty($id)) {
            $this->renameWrite = (string) $id;
            $setRequest = new RouterOS\Request('/ip/hotspot/user/set');
            $setRequest->setArgument('numbers', $id);
            $setRequest->setArgument('name', $to);
            // a refused rename (a user of the new name already there, say) stops the edit, and the old session stays connected
            try {
                $err = RouterApi::error($client->sendSync($setRequest));
            } catch (Exception $lost) {
                // the connection dropped before the answer (RouterApi's 408 / 503): the router may have taken the rename. Looked at
                // on a new connection: this very user under the new name and none under the old one means it was done; anything
                // else is the original failure (the caller undoes it, or keeps it for Sync)
                if (!in_array($lost->getCode(), [408, 503], true)) {
                    throw $lost;
                }
                try {
                    $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    $idOf = function ($name) use ($client) {
                        $q = new RouterOS\Request('/ip/hotspot/user/print');
                        $q->setArgument('.proplist', '.id');
                        $q->setQuery(RouterOS\Query::where('name', $name));
                        $r = $client->sendSync($q);
                        if (($e = RouterApi::error($r)) !== null) {
                            throw new Exception($e);
                        }
                        $r->rewind();
                        return (string) $r->getProperty('.id');
                    };
                    $done = $idOf($to) === (string) $id && $idOf($from) === '';
                } catch (Exception $check) {
                    $done = false;
                }
                if (!$done) {
                    throw $lost;
                }
                $err = null;
            }
            if ($err !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            // disconnect then: the rename stands if this fails (the session ends by itself on its next login)
            try {
                $this->removeHotspotActiveUser($client, $from, true);
            } catch (Exception $e) {
                try {
                    _log('Hotspot ' . $from . ': ' . $e->getMessage(), 'Router');
                } catch (Throwable $ignored) { // diagnostic only: the rename is done
                }
            }
        }
    }

    /** $client: an open connection to the plan's router (applyExpiredPlan()), so the profile is made where the account is changed */
    function add_plan($plan, $checked = false, $client = null)
    {
        if ($client === null) {
            $mikrotik = $this->info($plan['routers']);
            $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        }
        $bw = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
        if ($bw['rate_down_unit'] == 'Kbps') {
            $unitdown = 'K';
        } else {
            $unitdown = 'M';
        }
        if ($bw['rate_up_unit'] == 'Kbps') {
            $unitup = 'K';
        } else {
            $unitup = 'M';
        }
        $rate = $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown;
        if (!empty(trim($bw['burst']))) {
            $rate .= ' ' . $bw['burst'];
        }
		if ($bw['rate_up'] == '0' || $bw['rate_down'] == '0') {
			$rate = '';
		}
        $addRequest = new RouterOS\Request('/ip/hotspot/user/profile/add');
        $res = $client->sendSync(
            $addRequest
                ->setArgument('name', $plan['name_plan'])
                ->setArgument('shared-users', $plan['shared_users'])
                ->setArgument('rate-limit', $rate)
                ->setArgument('on-login', (string) $plan['on_login']) // as update_plan() sets them on an existing profile
                ->setArgument('on-logout', (string) $plan['on_logout'])
        );
        // an update that had to create the profile must not read as done when the router refused it (a plain add stays silent: Sync re-adds existing profiles)
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        if ($checked) {
            // the new profile's .id (the add's answer), so a later save can prove it is the one this plan made
            try {
                $ret = RouterApi::text($res->end()->getProperty('ret'));
                $this->planWrite = ($ret !== null && $ret !== '') ? (string) $ret : null;
                $res->rewind();
            } catch (Throwable $ignored) {
                // no id read: the profile is made, but cannot be proven ours later
            }
        }
    }

    function online_customer($customer, $router_name)
    {
        $mikrotik = $this->info($router_name);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ip hotspot active print',
            RouterOS\Query::where('user', $customer['username'])
        );
        $id =  $client->sendSync($printRequest)->getProperty('.id');
        return $id;
    }

    function connect_customer($customer, $ip, $mac_address, $router_name)
    {
        $mikrotik = $this->info($router_name);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $addRequest = new RouterOS\Request('/ip/hotspot/active/login');
        $client->sendSync(
            $addRequest
                ->setArgument('user', $customer['username'])
                ->setArgument('password', $customer['password'])
                ->setArgument('ip', $ip)
                ->setArgument('mac-address', $mac_address)
        );
    }

    function disconnect_customer($customer, $router_name)
    {
        $mikrotik = $this->info($router_name);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ip hotspot active print',
            RouterOS\Query::where('user', $customer['username'])
        );
        $id = $client->sendSync($printRequest)->getProperty('.id');
        $removeRequest = new RouterOS\Request('/ip/hotspot/active/remove');
        $client->sendSync(
            $removeRequest
                ->setArgument('numbers', $id)
        );
    }


    function update_plan($old_plan, $new_plan)
    {
        $this->planWrite = null;
        $mikrotik = $this->info($new_plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);

        $printRequest = new RouterOS\Request(
            '/ip hotspot user profile print .proplist=.id',
            RouterOS\Query::where('name', $old_plan['name_plan'])
        );
        $res = $client->sendSync($printRequest);
        // a refused lookup is thrown: only an answered one with no .id shows the source profile is missing (and a missing one is
        // then looked for under the new name, or made)
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        $res->rewind();
        $profileID = $res->getProperty('.id');
        if (empty($profileID) && $old_plan['name_plan'] !== $new_plan['name_plan']) {
            // a retry after the profile was renamed already (or created under the new name): the existing one is updated
            $printNew = new RouterOS\Request('/ip hotspot user profile print .proplist=.id', RouterOS\Query::where('name', $new_plan['name_plan']));
            $resNew = $client->sendSync($printNew);
            if (($err = RouterApi::error($resNew)) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            $resNew->rewind();
            $profileID = $resNew->getProperty('.id');
            // a profile already under the new name is ours only when an earlier save of this plan failed after the rename (the note that
            // services.php keeps, plan_rename_pending_<id>): otherwise it is someone else's, and is reported, never overwritten
            // (proven by the router's .id the note recorded when that rename or creation was sent)
            if (!empty($profileID) && !Package::renameAuthorized($new_plan, $profileID)) {
                throw new Exception(Lang::T('A profile named') . ' "' . $new_plan['name_plan'] . '" ' . Lang::T('already exists on the router and was not made by this plan, so nothing was changed. Rename or remove it there, or choose another plan name.'), 409);
            }
        }
        if (empty($profileID)) {
            $this->add_plan($new_plan, true);
        } else {
            $bw = ORM::for_table("tbl_bandwidth")->find_one($new_plan['id_bw']);
            if ($bw['rate_down_unit'] == 'Kbps') {
                $unitdown = 'K';
            } else {
                $unitdown = 'M';
            }
            if ($bw['rate_up_unit'] == 'Kbps') {
                $unitup = 'K';
            } else {
                $unitup = 'M';
            }
            $rate = $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown;
            if (!empty(trim($bw['burst']))) {
                $rate .= ' ' . $bw['burst'];
            }
			if ($bw['rate_up'] == '0' || $bw['rate_down'] == '0') {
				$rate = '';
			}
            // a rename onto a name another profile holds is reported (409), never sent: the plan's new name is then not published
            $nameTaken = function () use ($client, $new_plan, $profileID) {
                $q = new RouterOS\Request('/ip hotspot user profile print .proplist=.id', RouterOS\Query::where('name', $new_plan['name_plan']));
                $r = $client->sendSync($q);
                if (RouterApi::error($r) !== null) {
                    return false; // not known: the router's own answer to the rename decides
                }
                $r->rewind();
                $other = (string) RouterApi::text($r->getProperty('.id'));
                return $other !== '' && $other !== (string) $profileID;
            };
            $renaming = (string) $old_plan['name_plan'] !== (string) $new_plan['name_plan'];
            $taken409 = function () use ($new_plan) {
                return new Exception(Lang::T('A profile named') . ' "' . $new_plan['name_plan'] . '" ' . Lang::T('already exists on the router and was not made by this plan, so nothing was changed. Rename or remove it there, or choose another plan name.'), 409);
            };
            if ($renaming && $nameTaken()) {
                throw $taken409();
            }
            // recorded before it is sent: an answer lost after the router took the rename still names the profile renamed
            if ($renaming && is_callable($this->beforePlanWrite)) {
                call_user_func($this->beforePlanWrite, (string) $profileID);
            }
            $this->planWrite = (string) $profileID;
            $setRequest = new RouterOS\Request('/ip/hotspot/user/profile/set');
            $setRes = $client->sendSync(
                $setRequest
                    ->setArgument('numbers', $profileID)
                    ->setArgument('name', $new_plan['name_plan'])
                    ->setArgument('shared-users', $new_plan['shared_users'])
                    ->setArgument('rate-limit', $rate)
                    ->setArgument('on-login', $new_plan['on_login'])
                    ->setArgument('on-logout', $new_plan['on_logout'])
            );
            // a refusal is thrown, so the caller keeps its recovery note instead of treating the update as done
            if (($err = RouterApi::error($setRes)) !== null) {
                if ($renaming && $nameTaken()) {
                    throw $taken409(); // taken meanwhile: the router refused the rename for that
                }
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
        }
    }

    function remove_plan($plan)
    {
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ip hotspot user profile print .proplist=.id',
            RouterOS\Query::where('name', $plan['name_plan'])
        );
        $profileID = $client->sendSync($printRequest)->getProperty('.id');
        $removeRequest = new RouterOS\Request('/ip/hotspot/user/profile/remove');
        $client->sendSync(
            $removeRequest
                ->setArgument('numbers', $profileID)
        );
    }

    function info($name)
    {
        return ORM::for_table('tbl_routers')->where('name', $name)->find_one();
    }

    function getClient($ip, $user, $pass, $port = null, $timeout = 8)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        if ($port) {
            // an explicit port: only the host is taken from the saved address, so a port saved there that is not valid does not stop it
            $host = RouterAddress::host($ip);
            $p = $port;
        } else {
            [$host, $p] = RouterAddress::split($ip); // "host:port", or "[IPv6]:port"; null port is the default API port
        }
        // $timeout holds for the connection and for each command's answer (the read limit would otherwise be 30 seconds)
        return RouterApi::deviceClient($host, $user, $pass, $p, $timeout, $timeout);
    }

    /** $throw: the router's refusal of the lookup or the removal is thrown, and a user already absent is nothing to remove */
    function removeHotspotUser($client, $username, $throw = false)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $printRequest = new RouterOS\Request(
            '/ip hotspot user print .proplist=.id',
            RouterOS\Query::where('name', $username)
        );
        if ($throw) {
            $res = $client->sendSync($printRequest);
            if (($err = RouterApi::error($res)) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            $res->rewind();
            $userID = RouterApi::text($res->getProperty('.id'));
            if ($userID === null || $userID === '') {
                return null; // no such user: already removed
            }
            $removeRequest = new RouterOS\Request('/ip/hotspot/user/remove');
            if (($err = RouterApi::error($client->sendSync($removeRequest->setArgument('numbers', $userID)))) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            return null;
        }
        $userID = $client->sendSync($printRequest)->getProperty('.id');
        $removeRequest = new RouterOS\Request('/ip/hotspot/user/remove');
        $client->sendSync(
            $removeRequest
                ->setArgument('numbers', $userID)
        );
    }

    /** $dataLimit: the limit-bytes-total already worked out (add_customer(), before it removed the old user); false works it out here.
     *  $ended: the customer's sessions were ended before this (DataUsage::restarted()) */
    function addHotspotUser($client, $plan, $customer, $dataLimit = false, $ended = false)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $this->assertLimitType($plan); // no caller may send a Limited plan with an unknown limit type as unlimited
        $addRequest = new RouterOS\Request('/ip/hotspot/user/add');
        $addRequest
            ->setArgument('name', $customer['username'])
            ->setArgument('profile', $plan['name_plan'])
            ->setArgument('password', $customer['password'])
            ->setArgument('comment', $customer['fullname'] . ' | ' . implode(', ', User::getBillNames($customer['id'])))
            ->setArgument('email', $customer['email']);
        // a new user only gets the limits the plan has (a plan with none, or a Limited one with an unknown type, adds no limit)
        if (($timelimit = $this->uptimeLimit($plan)) !== null) {
            $addRequest->setArgument('limit-uptime', $timelimit);
        }
        if (($datalimit = $dataLimit !== false ? $dataLimit : $this->bytesLimit($plan, $customer)) !== null) {
            $addRequest->setArgument('limit-bytes-total', $datalimit);
        }
        // a refused add is thrown in every mode: add_customer() removes the old user first, so a rejected add must not read as done
        $res = $client->sendSync($addRequest);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        if ($res instanceof RouterOS\ResponseCollection) {
            $res->rewind();
        }
        DataUsage::restarted($customer, $plan['routers'], $ended);
    }

    /**
     * addHotspotUser() with the router's refusal thrown (a user of that name already there, say), whether or not a sync runs.
     * Nothing is removed first, unlike add_customer().
     */
    function addHotspotUserChecked($client, $plan, $customer, $dataLimit = false, $ended = false)
    {
        $this->assertLimitType($plan); // a Limited plan with no valid limit type would be made as unlimited: refused before the router is touched
        $was = $this->strict;
        $this->strict = true;
        try {
            $this->addHotspotUser($client, $plan, $customer, $dataLimit, $ended);
        } finally {
            $this->strict = $was;
        }
    }

    function setHotspotUser($client, $user, $pass)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $printRequest = new RouterOS\Request('/ip/hotspot/user/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $user));
        $id = $client->sendSync($printRequest)->getProperty('.id');

        $setRequest = new RouterOS\Request('/ip/hotspot/user/set');
        $setRequest->setArgument('numbers', $id);
        $setRequest->setArgument('password', $pass);
        $client->sendSync($setRequest);
    }

    function setHotspotUserPackage($client, $username, $plan_name)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $printRequest = new RouterOS\Request('/ip/hotspot/user/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $id = $client->sendSync($printRequest)->getProperty('.id');

        $setRequest = new RouterOS\Request('/ip/hotspot/user/set');
        $setRequest->setArgument('numbers', $id);
        $setRequest->setArgument('profile', $plan_name);
        $client->sendSync($setRequest);
    }

    /** Returns whether no session is left: the router refused nothing */
    function removeHotspotActiveUser($client, $username, $throw = false)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $onlineRequest = new RouterOS\Request('/ip/hotspot/active/print');
        $onlineRequest->setArgument('.proplist', '.id');
        $onlineRequest->setQuery(RouterOS\Query::where('user', $username));
        // in a sync a refused lookup or removal is thrown (checked()), so a later success cannot mask it
        $res = $client->sendSync($onlineRequest);
        // $throw: the router's refusal of the lookup or the removal is thrown, whatever the mode (the caller logs it)
        $err = RouterApi::error($res);
        if ($throw && $err !== null) {
            throw new Exception($err);
        }
        $clean = $err === null;
        $this->checked($res);
        // every matching session (a customer can be connected on more than one device), not only the reply the collection points at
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
        foreach ($ids as $one) { // none: no active session, nothing to remove
            $removeRequest = new RouterOS\Request('/ip/hotspot/active/remove');
            $removeRequest->setArgument('numbers', $one);
            $res = $client->sendSync($removeRequest);
            $err = RouterApi::error($res);
            $clean = $clean && $err === null;
            if ($throw && $err !== null) {
                $first = $first ?? $err; // the others are still tried
                continue;
            }
            $this->checked($res);
        }
        if ($first !== null) {
            throw new Exception($first);
        }
        return $clean;
    }

    function getIpHotspotUser($client, $username)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $printRequest = new RouterOS\Request(
            '/ip hotspot active print',
            RouterOS\Query::where('user', $username)
        );
        return $client->sendSync($printRequest)->getProperty('address');
    }
}
