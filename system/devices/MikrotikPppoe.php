<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * This is Core, don't modification except you want to contribute
 * better create new plugin
 **/

use PEAR2\Net\RouterOS;

class MikrotikPppoe
{
    // set while sync_customer() runs: a change the router refuses is thrown, so the sync counts that customer as not sent
    private $strict = false;

    /** The code of an exception for a partial update: the secret was saved, a later step was refused */
    const PARTIAL = 207;

    // the logins add_customer() verified as this customer's (the dial name, and the name the secret was found under): the
    // sessions remove_customer() ends after it, so a login of another customer's is never disconnected
    private $sessionNames = [];

    // the router info() was last asked for: the secrets looked up are on it
    private $routerName = null;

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
            'title' => 'Mikrotik PPPOE',
            'description' => 'To handle connection between PHPNuxBill with Mikrotik PPPOE',
            'author' => 'ibnux',
            'url' => [
                'Github' => 'https://github.com/hotspotbilling/phpnuxbill/',
                'Telegram' => 'https://t.me/phpnuxbill',
                'Donate' => 'https://paypal.me/ibnux'
            ]
        ];
    }

    function add_customer($customer, $plan)
    {
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        // the account is given a plan again: a login kept for an unfinished expiry clean-up is not this period's to end
        $this->loginsMarkClear($plan, $customer);
        $this->addCustomerOn($customer, $plan, $client, $mikrotik);
    }

    /**
     * add_customer() on a connection already open to the plan's router ($mikrotik its row, read once): remove_customer() uses it, so
     * the expired profile is written on the router it looked up, never on one a second lookup of the name could give
     */
    private function addCustomerOn($customer, $plan, $client, $mikrotik)
    {
        global $isChangePlan;
        $cid = self::getIdByCustomer($customer, $client, true, $foundName); // a refused lookup is thrown, never taken for a missing secret
        $isExp = ORM::for_table('tbl_plans')->select("id")->where('plan_expired', $plan['id'])->find_one();
        // the logins whose sessions are this customer's: the dial name the secret is saved under, and the name it was found under
        // (verified by getIdByCustomer) when that differs; RouterOS lists an active session by its login, so no other name is ended
        $dialName = !empty($customer['pppoe_username']) ? (string) $customer['pppoe_username'] : (string) $customer['username'];
        $this->sessionNames = array_values(array_unique(array_filter([$dialName, (string) $foundName])));
        if (empty($cid)) {
            //customer not exists, add it
            $this->addPpoeUser($client, $plan, $customer, $isExp);
        }else{
            $setRequest = new RouterOS\Request('/ppp/secret/set');
            $setRequest->setArgument('numbers', $cid);
            if (!empty($customer['pppoe_password'])) {
                $setRequest->setArgument('password', $customer['pppoe_password']);
            } else {
                $setRequest->setArgument('password', $customer['password']);
            }
            if (!empty($customer['pppoe_username'])) {
                $setRequest->setArgument('name', $customer['pppoe_username']);
            } else {
                $setRequest->setArgument('name', $customer['username']);
            }
            $unsetIP = false;
            if (!empty($customer['pppoe_ip']) && !$isExp){
                $setRequest->setArgument('remote-address', $customer['pppoe_ip']);
            } else {
                $unsetIP = true;
			}
            $setRequest->setArgument('profile', $plan['name_plan']);
            $setRequest->setArgument('comment', $this->secretComment($customer));
            $setRes = $this->checked($client->sendSync($setRequest));
            $setErr = RouterApi::error($setRes);
            $setTaken = $setErr === null;
            if (!$setTaken) {
                // a refused change (the expired profile included) stops here: no address is cleared, no session ended
                throw new Exception(Lang::T('The router refused the command') . ': ' . $setErr);
            }

            // the fixed IP is cleared only on a secret the router has just taken: after a refused change, nothing was saved
            $unsetErr = null;
            $unsetCause = null;
            $connLost = false;
            if ($unsetIP && $setTaken) {
                try {
                    // checked in every mode: a refusal is said below as a partial update, never as a failed (rolled back) one.
                    // "numbers" is the documented argument; the older code sent ".id", which RouterOS also takes: a refusal of
                    // one is tried again with the other, and the first refusal is the one reported if both are refused
                    $unsetErr = null;
                    foreach (['numbers', '.id'] as $idArg) {
                        $unsetRequest = new RouterOS\Request('/ppp/secret/unset');
                        $unsetRequest->setArgument($idArg, $cid);
                        $unsetRequest->setArgument('value-name', 'remote-address');
                        $e2 = RouterApi::error($client->sendSync($unsetRequest));
                        if ($e2 === null) {
                            $unsetErr = null;
                            break;
                        }
                        $unsetErr = $unsetErr ?? $e2;
                    }
                } catch (Exception $e) {
                    // no answer (the connection is dropped): the secret was saved, whether the address was cleared is not known;
                    // the disconnect below is still tried (on a new connection) before this is reported
                    $unsetErr = $e->getMessage();
                    $unsetCause = $e;
                    $connLost = true;
                }
            }


            //disconnect then: the secret is saved already, so a session that cannot be ended is not a failed update, but a partial
            // one: the old session keeps the old plan until it ends, and the callers do not retry it, so it is reported (code 207)
            // and the change is not taken as complete
            $discErr = null;
            if(isset($isChangePlan) && $isChangePlan){
                if ($connLost) {
                    try {
                        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    } catch (Exception $e) {
                        $unsetErr .= '; ' . Lang::T('the active session could not be disconnected') . ': ' . $e->getMessage();
                        $client = null;
                    }
                }
                $discErr = $client ? $this->dropSessions($client, $this->sessionNames, $mikrotik) : null;
            }
            if ($unsetErr !== null) {
                // the router took the secret change and refused (or did not answer) only the clear: the address is still to be cleared
                if ($discErr !== null) {
                    $unsetErr .= '; ' . Lang::T('the active session could not be disconnected') . ': ' . $discErr->getMessage();
                }
                throw new Exception(Lang::T('Saved, but the fixed IP address could not be cleared') . ': ' . $unsetErr, self::PARTIAL, $unsetCause);
            }
            if ($discErr !== null) {
                throw new Exception(Lang::T('Saved, but the active session could not be disconnected') . ': ' . $discErr->getMessage(), self::PARTIAL, $discErr);
            }
        }
    }

	function sync_customer($customer, $plan)
    {
        $this->strict = true;
        try {
            $this->add_customer($customer, $plan);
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

    function remove_customer($customer, $plan)
    {
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        DataUsage::beforeRemove($customer, $plan); // the session's counters go with it
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table("tbl_plans")->find_one($plan['plan_expired']);
            if($p){
                // the customer's account is on the paid plan's router: the expired profile is applied there (as MikrotikVpn does), so the
                // account changed and the sessions ended below are on one router, never a second account made on another
                if ((string) $p['routers'] !== (string) $plan['routers']) {
                    $p = clone $p;
                    $p->routers = (string) $plan['routers'];
                }
                // the expired profile may not be on this router (a pairing saved before services.php required the same router, or a
                // profile removed there by hand): made here first, a refusal thrown, and the secret keeps its paid profile until it is
                $this->ensureProfile($client, $p);
                $pending = null;
                $this->sessionNames = [];
                try {
                    $this->addCustomerOn($customer, $p, $client, $mikrotik); // this connection, this router row
                } catch (Exception $e) {
                    if ($e->getCode() !== self::PARTIAL) {
                        throw $e;
                    }
                    // the expired profile is on the secret, only the address clear is pending: the session is still ended below,
                    // and the message is returned so the cron keeps the recharge on (retried next run) until the clear succeeds
                    $pending = $e->getMessage();
                    try {
                        _log('PPPoE ' . $customer['username'] . ': ' . $pending, 'Router');
                    } catch (Throwable $ignored) { // diagnostic only: the session drop and the pending result below must still happen
                    }
                }
                // the logins add_customer() verified (the dial name the secret now has, and the one it was found under), and a
                // login an earlier run of this expiry verified before the secret was renamed (kept until its session is ended),
                // unless another customer has taken it since
                $names = $this->sessionNames;
                $mark = $this->loginsMark($customer, $plan);
                if ($mark !== null) {
                    foreach ($this->loginsMarkRead($mark) as $kept) {
                        if (!in_array($kept, $names, true) && !$this->otherClaimant($kept, $customer)) {
                            $names[] = $kept;
                        }
                    }
                    $dialName = !empty($customer['pppoe_username']) ? (string) $customer['pppoe_username'] : (string) $customer['username'];
                    if (array_diff($names, [$dialName])) {
                        $this->loginsMarkSave($mark, $names); // before the disconnect: a failure below leaves it for the retry
                    }
                }
                $e = $this->dropSessions($client, $names, $mikrotik);
                if ($e !== null) {
                    if ($pending === null) {
                        throw $e;
                    }
                    $pending .= '; ' . Lang::T('the active session could not be disconnected') . ': ' . $e->getMessage();
                } elseif ($mark !== null) {
                    $this->loginsMarkClear($plan, $customer); // every session is ended: no login left to keep
                }
                return $pending; // null when everything was done, else the partial result
            }
        }
        // each name's secret and each name's session is tried whatever another one did; the first failure is thrown after all
        // were attempted, so the caller keeps the recharge and a retry finishes what was refused. Only a secret that is this
        // customer's is removed (removePpoeUser checks it), and only the sessions of such a name, or of a name whose secret is gone
        // already (a retry): a name another customer's secret holds is left alone, session and all
        $first = null;
        $sessionNames = [];
        $unresolved = []; // a secret under one of the customer's logins whose owner could not be shown to be someone else's
        $dial = (string) ($customer['pppoe_username'] ?? '');
        foreach (array_unique(array_filter([(string) $customer['username'], $dial])) as $name) {
            try {
                // with a separate dial login, a secret under the portal name is removed only when its comment names this customer
                // (as ownSecretId() requires): one no customer claims may be anyone's, and is left alone with its session
                $portalOnly = $dial !== '' && $name !== $dial;
                $removed = $this->removePpoeUser($client, $name, $customer, $portalOnly);
                if ($removed === false) {
                    // unresolved only while its owner is unknown: one another customer claims (their login, or a "#cid:" naming
                    // them) is theirs, and waiting on it would keep this expiry open for ever
                    if (!$this->otherClaimant($name, $customer)) {
                        $q = new RouterOS\Request('/ppp/secret/print');
                        $q->setQuery(RouterOS\Query::where('name', $name));
                        $qr = $client->sendSync($q);
                        $qr->rewind();
                        if (RouterApi::error($qr) !== null || !self::commentNamesOther((string) RouterApi::text($qr->getProperty('comment')), $customer)) {
                            $unresolved[] = $name;
                        }
                    }
                    try {
                        _log('PPPoE ' . $customer['username'] . ': ' . Lang::T('A PPPoE secret named') . ' "' . $name . '" ' . Lang::T('is not this customer\'s and was left on the router'), 'Router');
                    } catch (Throwable $ignored) { // diagnostic only
                    }
                } elseif ($removed === true || !$this->otherClaimant($name, $customer)) {
                    // removed now, or no secret left (a retry) under a login no other customer has: this customer's session. A
                    // name another customer claims, with no secret to tell whose it is, is left connected
                    $sessionNames[] = $name;
                }
            } catch (Exception $e) {
                $first = $first ?? $e;
                if (in_array($e->getCode(), [408, 503], true)) {
                    try {
                        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    } catch (Exception $e2) {
                        $client = null;
                        break;
                    }
                }
            }
        }
        $dropErr = $client === null ? null : $this->dropSessions($client, $sessionNames, $mikrotik);
        $first = $first ?? $dropErr;
        if ($first !== null) {
            throw $first;
        }
        if ($unresolved) {
            // a secret left under the customer's login is not proven gone: the removal is unfinished (the callers keep the recharge on
            // and retry it), and the admin is told which one to check
            return Lang::T('A PPPoE secret named') . ' "' . implode('", "', $unresolved) . '" ' . Lang::T('is not this customer\'s and was left on the router');
        }
        return null;
    }

    // customer change username
    public function change_username($plan, $from, $to, $onlyId = null)
    {
        $this->renameWrite = null;
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        //check if customer exists
        $cid = $this->secretId($client, $from, true); // a refused lookup is thrown: nothing is renamed or assumed missing
        if ($onlyId !== null && (string) $cid !== (string) $onlyId) {
            return; // (an undo) the secret under that name is not the one renamed: nothing to put back
        }
        if (!empty($cid)) {
            $this->renameWrite = (string) $cid;
            $setRequest = new RouterOS\Request('/ppp/secret/set');
            $setRequest->setArgument('numbers', $cid);
            $setRequest->setArgument('name', $to);
            // a refused rename (the new name is taken, say) is thrown, so the caller does not go on as if it had worked
            try {
                $err = RouterApi::error($client->sendSync($setRequest));
            } catch (Exception $lost) {
                // The connection dropped (no answer, or closed: RouterApi's 408 and 503) before the reply: the router may have taken the
                // rename. Looked at on a new connection: the secret under the new name and none under the old one means it was done,
                // and then only the disconnect below is left; anything else is the original failure, so the caller can retry.
                if (!in_array($lost->getCode(), [408, 503], true)) {
                    throw $lost;
                }
                try {
                    $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    // the secret under the new name must be the very one renamed ($cid), not another one that has that name
                    $done = (string) $this->secretId($client, $to, true) === (string) $cid && empty($this->secretId($client, $from, true));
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
            //disconnect then (the rename stands if this fails: the session ends by itself on its next login)
            try {
                $this->removePpoeActive($client, $from);
            } catch (Exception $e) {
                try {
                    _log('PPPoE ' . $from . ': ' . $e->getMessage(), 'Router');
                } catch (Throwable $ignored) { // diagnostic only: the router has taken the rename, which the caller must keep
                }
            }
        }
    }

    /**
     * Ends the sessions of the given logins (names verified as the customer's by the caller), each one tried whatever the other
     * did; the first failure comes back (null when none), after every attempt
     */
    private function dropSessions($client, array $names, $mikrotik = null)
    {
        $first = null;
        foreach (array_unique(array_filter(array_map('strval', $names))) as $name) {
            if ($client === null) {
                break; // no connection to use any more: the first error says it
            }
            // after a lost connection the same login is listed again on a new one, once (a removal whose reply was lost then shows
            // as done); a refusal, or a second failure, is the result for this name
            for ($attempt = 0; $attempt < 2 && $client !== null; $attempt++) {
                try {
                    $this->removePpoeActive($client, $name);
                    break;
                } catch (Exception $e) {
                    $lost = $mikrotik && in_array($e->getCode(), [408, 503], true); // dropped: no answer, or closed (RouterApi)
                    if ($lost) {
                        try {
                            $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                        } catch (Exception $e2) {
                            $client = null;
                        }
                    }
                    if (!$lost || $attempt === 1 || $client === null) {
                        $first = $first ?? $e;
                        break;
                    }
                }
            }
        }
        return $first;
    }

    /** $client: an open connection to the plan's router (ensureProfile()), so the profile is made where the secret is changed */
    function add_plan($plan, $checked = false, $client = null)
    {
        if ($client === null) {
            $mikrotik = $this->info($plan['routers']);
            $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        }

        //Add Pool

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
        if(!empty(trim($bw['burst']))){
            $rate .= ' '.$bw['burst'];
        }
		if ($bw['rate_up'] == '0' || $bw['rate_down'] == '0') {
			$rate = '';
		}
        $pool = ORM::for_table("tbl_pool")->where("pool_name", $plan['pool'])->find_one();
        $addRequest = new RouterOS\Request('/ppp/profile/add');
        $res = $client->sendSync(
            $addRequest
                ->setArgument('name', $plan['name_plan'])
                ->setArgument('local-address', (!empty($pool['local_ip'])) ? $pool['local_ip']: $pool['pool_name'])
                ->setArgument('remote-address', $pool['pool_name'])
                ->setArgument('rate-limit', $rate)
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

    /** Makes the plan's profile on its router when there is none there (a refused lookup or add is thrown) */
    private function ensureProfile($client, $plan)
    {
        if ($client === null) {
            return; // the demo stage: nothing is sent
        }
        $printRequest = new RouterOS\Request('/ppp/profile/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $plan['name_plan']));
        $res = $client->sendSync($printRequest);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        if (empty($res->getProperty('.id'))) {
            $this->add_plan($plan, true, $client); // on this connection: no second lookup of the router
        }
    }

    /**
     * The marker (tbl_appconfig) of the logins an expiry clean-up still has sessions to end under: [setting, recharge stamp], keyed by
     * the router and the username, the stamp naming the active recharge (its id and when it was bought). Null when it cannot be read
     */
    private function loginsMark($customer, $plan)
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
        return [self::loginsMarkKey($plan['routers'], $customer['username']), (int) $t['id'] . ' ' . $t['recharged_on'] . ' ' . $t['recharged_time']];
    }

    private static function loginsMarkKey($router, $username)
    {
        return 'pppoe_exp_logins_' . md5((string) $router . "\0" . (string) $username);
    }

    /** The logins kept for this very recharge's clean-up (none for another recharge, or when unreadable) */
    private function loginsMarkRead($mark)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', $mark[0])->find_one();
        } catch (Throwable $e) {
            return [];
        }
        $v = $row ? json_decode((string) $row['value'], true) : null;
        if (!is_array($v) || ($v['r'] ?? null) !== $mark[1] || !is_array($v['names'] ?? null)) {
            return [];
        }
        return array_values(array_filter(array_map('strval', $v['names']), 'strlen'));
    }

    private function loginsMarkSave($mark, array $names)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', $mark[0])->find_one() ?: ORM::for_table('tbl_appconfig')->create();
            $row->setting = $mark[0];
            $row->value = json_encode(['r' => $mark[1], 'names' => array_values(array_unique($names))]);
            $row->save();
        } catch (Throwable $e) {
            try {
                _log('PPPoE: the logins of an unfinished expiry could not be recorded: ' . $e->getMessage(), 'Router');
            } catch (Throwable $ignored) {
            }
        }
    }

    private function loginsMarkClear($plan, $customer)
    {
        try {
            ORM::for_table('tbl_appconfig')->where('setting', self::loginsMarkKey($plan['routers'], $customer['username']))->delete_many();
        } catch (Throwable $e) {
            // a stale marker names another recharge (ignored), or its logins are rechecked (otherClaimant) before use
        }
    }

    /**
     * Function to ID by username from Mikrotik. $checked (by default: during a sync) throws the router's refusal of a lookup
     * (a !trap), so a refusal is never taken for "no such secret" and no secret is made on it; empty means the router answered
     * and has none.
     */
    function getIdByCustomer($customer, $client, $checked = null, &$found = null){
        $checked = $checked ?? $this->strict;
        // the dial login first when there is an explicit one (it is the name the secret is made under), so a portal-named secret
        // of someone else is not mistaken for it; the portal username when there is none, and as the legacy fallback.
        // $found is set to the name the secret was found under (null when none), a login verified as this customer's
        $found = null;
        $id = '';
        if (!empty($customer['pppoe_username'])) {
            $id = $this->explicitSecretId($client, $customer['pppoe_username'], $customer, $checked);
            $found = empty($id) ? null : (string) $customer['pppoe_username'];
        }
        if (empty($id)) {
            if (!empty($customer['pppoe_username'])) {
                // a dial login is set: a secret under the portal name is this customer's only when its comment (written by
                // addPpoeUser: full name | email | ... | #cid:id) says so; someone else's secret of that name is never taken for it
                $id = $this->ownSecretId($client, $customer['username'], $customer, $checked);
            } else {
                $id = $this->portalSecretId($client, $customer['username'], $customer, $checked);
            }
            $found = empty($id) ? null : (string) $customer['username'];
        }
        return $id;
    }

    /** The comment a secret is written with: "full name | email | bills", then " | #cid:<customer id>", the proof of whose it is */
    private function secretComment($customer)
    {
        return $customer['fullname'] . ' | ' . $customer['email'] . ' | ' . implode(', ', User::getBillNames($customer['id']))
            . ' | #cid:' . (int) $customer['id'];
    }

    /** The customer id a comment's "#cid:<id>" token names (its last field), null for an older comment without one */
    private static function commentCid($comment)
    {
        return preg_match('/(?:^| \| )#?cid:(\d+)$/' /* MikrotikVpn writes "cid:" */, (string) $comment, $m) ? (int) $m[1] : null;
    }

    /**
     * Whether a secret's comment names this customer. With a "#cid:" token, only that id counts. An older comment ("full name |
     * email | bills") counts when its first two fields are exactly this customer's full name and email (never a prefix: "Ann" is not
     * "Anne"), those are not both empty, and no other customer has the same two (then it cannot be told whose it is)
     */
    private function commentIsMine($comment, $customer)
    {
        $id = (int) ($customer['id'] ?? 0);
        $cid = self::commentCid($comment);
        if ($cid !== null) {
            return $id > 0 && $cid === $id;
        }
        $parts = explode(' | ', (string) $comment);
        if (count($parts) < 2 || $parts[0] !== (string) $customer['fullname'] || $parts[1] !== (string) $customer['email']) {
            return false;
        }
        if (trim($parts[0]) === '' && trim($parts[1]) === '') {
            return false;
        }
        $twin = ORM::for_table('tbl_customers')->select('id')->where_not_equal('id', $id)
            ->where('fullname', (string) $customer['fullname'])->where('email', (string) $customer['email'])->find_one();
        return !$twin;
    }

    /** Whether a comment's "#cid:" token names another customer who still exists (then the secret is theirs) */
    private static function commentNamesOther($comment, $customer)
    {
        $cid = self::commentCid($comment);
        return $cid !== null && $cid !== (int) ($customer['id'] ?? 0) && ORM::for_table('tbl_customers')->select('id')->find_one($cid);
    }

    /**
     * The .id of the secret under the customer's dial login. Not taken when its comment names someone else and another customer
     * has that name as their own login (dial or portal), or its "#cid:" token names another customer: that secret is theirs. A
     * secret whose comment names this customer, or that no other customer can claim, is this one's. $exists says whether a
     * secret of that name is there at all (so an empty result tells "gone" from "someone else's")
     */
    private function explicitSecretId($client, $name, $customer, $checked, &$exists = null, $mustBeMine = false)
    {
        $exists = false;
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $res->rewind();
        $id = $res->getProperty('.id');
        if (empty($id)) {
            return '';
        }
        $exists = true;
        $comment = (string) RouterApi::text($res->getProperty('comment'));
        if ($this->commentIsMine($comment, $customer)) {
            return $id;
        }
        if ($mustBeMine || self::commentNamesOther($comment, $customer)) {
            return ''; // ($mustBeMine: only a secret whose comment names this customer is taken)
        }
        return $this->otherClaimant($name, $customer) ? '' : $id;
    }

    /** The .id of the secret with this name when its comment names this customer (empty otherwise) */
    private function ownSecretId($client, $name, $customer, $checked)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $res->rewind();
        $id = $res->getProperty('.id');
        if (empty($id)) {
            return '';
        }
        $comment = (string) RouterApi::text($res->getProperty('comment'));
        if ($this->commentIsMine($comment, $customer)) {
            return $id;
        }
        if (self::commentNamesOther($comment, $customer)) {
            return ''; // its "#cid:" token names another customer: theirs, left alone
        }
        // a secret of that name whose owner cannot be established: another customer's own (their dial login or portal name) is left
        // alone, as before. Otherwise it may be this customer's secret from before comments named the owner (or the name or email
        // changed since), and a second secret would be made beside it: reported as a conflict, nothing is changed
        if ($this->otherClaimant($name, $customer)) {
            return '';
        }
        throw new Exception(Lang::T('A PPPoE secret named') . ' "' . $name . '" ' . Lang::T('exists on the router but is not recognised as this customer\'s. Nothing was changed: fix its comment or rename it there, then use Sync.'), 409);
    }

    /**
     * The .id of the secret under a customer's portal name (no separate dial login): empty when there is none, or when its
     * comment's "#cid:" token names another customer who still exists (theirs: never updated as this customer's). A secret with no
     * owner in its comment is taken, as before
     */
    private function portalSecretId($client, $name, $customer, $checked)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $res->rewind();
        $id = $res->getProperty('.id');
        if (empty($id)) {
            return '';
        }
        $comment = (string) RouterApi::text($res->getProperty('comment'));
        if (self::commentNamesOther($comment, $customer)) {
            return '';
        }
        // an older comment (no "#cid:") that does not name this customer, on a name another customer has as their login: theirs, left
        // alone (as explicitSecretId()); a secret no other customer can claim is this one's, as before
        if (!$this->commentIsMine($comment, $customer) && $this->otherClaimant($name, $customer)) {
            return '';
        }
        return $id;
    }

    /** The .id of the secret with this name (empty when none); with $checked, the router's refusal is thrown */
    private function secretId($client, $name, $checked)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $res->rewind(); // error() iterated the replies: back to the first, or getProperty() has no reply to read
        return $res->getProperty('.id');
    }

    function update_plan($old_name, $new_plan)
    {
        $this->planWrite = null;
        $mikrotik = $this->info($new_plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);

        $printRequest = new RouterOS\Request(
            '/ppp profile print .proplist=.id',
            RouterOS\Query::where('name', $old_name['name_plan'])
        );
        $resOld = $client->sendSync($printRequest);
        // a refused lookup is thrown: it is never taken for a missing profile (which would add or adopt one under the new name)
        if (($err = RouterApi::error($resOld)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        $resOld->rewind();
        $profileID = $resOld->getProperty('.id');
        if (empty($profileID) && $old_name['name_plan'] !== $new_plan['name_plan']) {
            // a retry after the profile was renamed already (or created under the new name): the existing one is updated
            $printNew = new RouterOS\Request('/ppp profile print .proplist=.id', RouterOS\Query::where('name', $new_plan['name_plan']));
            $resNew = $client->sendSync($printNew);
            if (($err = RouterApi::error($resNew)) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            $resNew->rewind();
            $profileID = $resNew->getProperty('.id');
            // a profile already under the new name is ours only when an earlier save of this plan failed after the rename (the note that
            // services.php keeps, plan_rename_pending_<id>): otherwise it is someone else's, and is reported, never overwritten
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
            if(!empty(trim($bw['burst']))){
                $rate .= ' '.$bw['burst'];
            }
			if ($bw['rate_up'] == '0' || $bw['rate_down'] == '0') {
				$rate = '';
			}
            $pool = ORM::for_table("tbl_pool")->where("pool_name", $new_plan['pool'])->find_one();
            // a rename onto a name another profile holds is reported (409), never sent: the plan's new name is then not published
            $nameTaken = function () use ($client, $new_plan, $profileID) {
                $q = new RouterOS\Request('/ppp profile print .proplist=.id', RouterOS\Query::where('name', $new_plan['name_plan']));
                $r = $client->sendSync($q);
                if (RouterApi::error($r) !== null) {
                    return false; // not known: the router's own answer to the rename decides
                }
                $r->rewind();
                $other = (string) RouterApi::text($r->getProperty('.id'));
                return $other !== '' && $other !== (string) $profileID;
            };
            $renaming = (string) $old_name['name_plan'] !== (string) $new_plan['name_plan'];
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
            $setRequest = new RouterOS\Request('/ppp/profile/set');
            $setRes = $client->sendSync(
                $setRequest
                    ->setArgument('numbers', $profileID)
                    ->setArgument('name', $new_plan['name_plan']) // the rename itself: secrets are provisioned with the saved name
                    ->setArgument('local-address', (!empty($pool['local_ip'])) ? $pool['local_ip']: $pool['pool_name'])
                    ->setArgument('remote-address', $pool['pool_name'])
                    ->setArgument('rate-limit', $rate)
                    ->setArgument('on-up', $new_plan['on_login'])
                    ->setArgument('on-down', $new_plan['on_logout'])
            );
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
            '/ppp profile print .proplist=.id',
            RouterOS\Query::where('name', $plan['name_plan'])
        );
        $profileID = $client->sendSync($printRequest)->getProperty('.id');

        $removeRequest = new RouterOS\Request('/ppp/profile/remove');
        $client->sendSync(
            $removeRequest
                ->setArgument('numbers', $profileID)
        );
    }

    function add_pool($pool){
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

    function update_pool($old_pool, $new_pool){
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

    function remove_pool($pool){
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


    function online_customer($customer, $router_name)
    {
        $mikrotik = $this->info($router_name);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ppp active print',
            RouterOS\Query::where('name', $customer['username'])
        );
        $id = $client->sendSync($printRequest)->getProperty('.id');
        if(empty($id)){
            $printRequest = new RouterOS\Request(
                '/ppp active print',
                RouterOS\Query::where('name', $customer['pppoe_username'])
            );
            $id = $client->sendSync($printRequest)->getProperty('.id');
        }
        return $id;
    }

    function info($name)
    {
        $this->routerName = (string) $name; // the router the secrets looked up next are on (see otherClaimant())
        return ORM::for_table('tbl_routers')->where('name', $name)->find_one();
    }

    /**
     * Whether another customer has $name as their own login (dial or portal). PPPoE logins are not unique across routers, so only a
     * customer with a recharge on the router being worked on (info()) can claim a secret there; with no router known, any customer.
     */
    private function otherClaimant($name, $customer)
    {
        $q = ORM::for_table('tbl_customers')->select('tbl_customers.id')->where_not_equal('tbl_customers.id', (int) ($customer['id'] ?? 0))
            ->where_raw('(tbl_customers.pppoe_username = ? OR tbl_customers.username = ?)', [$name, $name]);
        if ($this->routerName !== null && $this->routerName !== '') {
            $q->where_raw('EXISTS (SELECT 1 FROM tbl_user_recharges r WHERE r.customer_id = tbl_customers.id AND r.routers = ?)', [$this->routerName]);
        }
        return (bool) $q->find_one();
    }

    function getClient($ip, $user, $pass)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        [$host, $port] = RouterAddress::split($ip); // "host:port", or "[IPv6]:port"
        return RouterApi::deviceClient($host, $user, $pass, $port); // every read time-limited
    }

    /**
     * Removes the secret with this name. With $customer, only when it is that customer's (explicitSecretId(): its comment names
     * them, or no other customer can claim the name): true when removed, null when there is none (already gone, safe to retry),
     * false when the secret there belongs to someone else and was left alone. $mustBeMine: only a secret whose comment names the
     * customer is removed (a portal-named secret of a customer with a separate dial login)
     */
    function removePpoeUser($client, $username, $customer = null, $mustBeMine = false)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        if ($customer !== null) {
            $id = $this->explicitSecretId($client, $username, $customer, true, $exists, $mustBeMine); // a refused lookup is thrown
            if (empty($id)) {
                return $exists ? false : null;
            }
            $removeRequest = new RouterOS\Request('/ppp/secret/remove');
            $removeRequest->setArgument('numbers', $id);
            if (($err = RouterApi::error($client->sendSync($removeRequest))) !== null) {
                throw new Exception($err);
            }
            return true;
        }
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        //$printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $res = $client->sendSync($printRequest);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $id = $res->getProperty('.id'); // (error() leaves the collection at its first reply)
        if (empty($id)) {
            return null; // already gone (a retry of a removal that went through): nothing to remove, the rest of the cleanup goes on
        }
        $removeRequest = new RouterOS\Request('/ppp/secret/remove');
        $removeRequest->setArgument('numbers', $id);
        // a refused removal is thrown, so the retry workflow sees it
        if (($err = RouterApi::error($client->sendSync($removeRequest))) !== null) {
            throw new Exception($err);
        }
    }

    function addPpoeUser($client, $plan, $customer, $isExp = false)
    {
        $setRequest = new RouterOS\Request('/ppp/secret/add');
        $setRequest->setArgument('service', 'pppoe');
        $setRequest->setArgument('profile', $plan['name_plan']);
        $setRequest->setArgument('comment', $this->secretComment($customer));
        if (!empty($customer['pppoe_password'])) {
            $setRequest->setArgument('password', $customer['pppoe_password']);
        } else {
            $setRequest->setArgument('password', $customer['password']);
        }
        if (!empty($customer['pppoe_username'])) {
            $setRequest->setArgument('name', $customer['pppoe_username']);
        } else {
            $setRequest->setArgument('name', $customer['username']);
        }
        if (!empty($customer['pppoe_ip']) && !$isExp) {
            $setRequest->setArgument('remote-address', $customer['pppoe_ip']);
        }
        // a refused add is thrown in every mode (not only during a sync): the secret is not there, so nothing is done
        $res = $client->sendSync($setRequest);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
    }

    /**
     * Only adds the customer's secret (never changes one already there), the router's refusal thrown: a password change uses it
     * for a secret its lookup found missing, and on a refusal looks it up again rather than change its profile or address
     */
    function addPpoeUserChecked($client, $plan, $customer)
    {
        $isExp = ORM::for_table('tbl_plans')->select("id")->where('plan_expired', $plan['id'])->find_one();
        $this->addPpoeUser($client, $plan, $customer, $isExp);
    }

    function removePpoeActive($client, $username)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $onlineRequest = new RouterOS\Request('/ppp/active/print');
        $onlineRequest->setArgument('.proplist', '.id');
        // PPPoE sessions only: a PPTP/L2TP/SSTP session of the same login is not this driver's
        $onlineRequest->setQuery(RouterOS\Query::where('name', $username)->andWhere('service', 'pppoe'));
        $res = $client->sendSync($onlineRequest);
        // a refused lookup or removal is thrown (the callers that carry on after a partial result catch it); no session is a no-op
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        // every matching session (a customer can be connected more than once), not only the reply the collection points at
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
        foreach ($ids as $one) {
            $removeRequest = new RouterOS\Request('/ppp/active/remove');
            $removeRequest->setArgument('numbers', $one);
            if (($err = RouterApi::error($client->sendSync($removeRequest))) !== null) {
                $first = $first ?? $err; // the others are still tried
            }
        }
        if ($first !== null) {
            throw new Exception($first);
        }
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

    function addIpToAddressList($client, $ip, $listName, $comment = '')
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $addRequest = new RouterOS\Request('/ip/firewall/address-list/add');
        $client->sendSync(
            $addRequest
                ->setArgument('address', $ip)
                ->setArgument('comment', $comment)
                ->setArgument('list', $listName)
        );
    }

    function removeIpFromAddressList($client, $ip)
    {
        global $_app_stage;
        if ($_app_stage == 'Demo') {
            return null;
        }
        $printRequest = new RouterOS\Request(
            '/ip firewall address-list print .proplist=.id',
            RouterOS\Query::where('address', $ip)
        );
        $id = $client->sendSync($printRequest)->getProperty('.id');
        $removeRequest = new RouterOS\Request('/ip/firewall/address-list/remove');
        $client->sendSync(
            $removeRequest
                ->setArgument('numbers', $id)
        );
    }
}
