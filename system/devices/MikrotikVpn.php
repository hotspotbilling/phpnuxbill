<?php

use PEAR2\Net\RouterOS;

class MikrotikVpn
{
    // set while sync_customer() runs: a change the router refuses is thrown, so the sync counts that customer as not sent
    private $strict = false;
    // the address this object saved for the customer during its last add_customer() (reserved or claimed), '' when none: a caller
    // that sees the customer's address change can tell its own provisioning from another request's change
    public $provisionedIp = '';
    // set while remove_customer() applies the expired plan: only the secret's profile is changed, no address is reserved and
    // no port forward is touched, so a full pool never keeps an expired customer on their paid profile
    private $expiring = false;
    // set while add_customer() holds the one lock for every VPN request (a database that cannot hold two locks at once)
    private $allLock = false;
    // optional check (a callable) asked under the customer's lock, right before a missing secret is made: false makes nothing
    // (a password change for a recharge that may have expired while this waited for the lock)
    public $addGuard = null;

    // change_username(): the .id of the record whose rename was sent (null until the write is sent), so a caller whose call failed
    // can tell a lookup that failed (nothing renamed) from a write whose answer was lost, and undo only that very record
    public $renameWrite = null;

    // update_plan() / add_plan(): the router's .id of the profile this call renamed or made, set before the rename is sent (and from
    // the add's answer), null when none. services.php keeps it in its rename note, so a retry updates that very profile and no other
    public $planWrite = null;

    // update_plan(): called with the profile's .id just before a rename is sent (services.php records its recovery note there, so a
    // request that dies after the router took the rename still leaves the note naming that profile). A throw stops the rename
    public $beforePlanWrite = null;

    /** The code of an exception for a partial update: the secret was saved, a later step was refused (like MikrotikPppoe) */
    const PARTIAL = 207;

    // match fields an operator may add to a forward to restrict who reaches it: copied when a forward is replaced. A forward
    // with any other field set (one not in NAT_KNOWN either) is never replaced: its full match cannot be copied
    const NAT_MATCH = ['src-address', 'src-address-list', 'src-port', 'src-mac-address', 'src-address-type', 'in-interface',
        'in-interface-list', 'dst-address-list', 'dst-address-type', 'connection-state', 'connection-type', 'connection-mark',
        'packet-mark', 'routing-mark', 'ipsec-policy', 'hotspot', 'time', 'tls-host', 'layer7-protocol', 'content'];
    // the fields a forward is made of (set here), and those that only describe it (counters, flags, logging)
    const NAT_KNOWN = ['.id', '.nextid', 'comment', 'chain', 'action', 'protocol', 'dst-port', 'dst-address', 'to-addresses',
        'to-ports', 'disabled', 'dynamic', 'invalid', 'bytes', 'packets', 'log', 'log-prefix'];

    function description()
    {
        return [
            'title' => 'Mikrotik Vpn',
            'description' => 'To handle connection between PHPNuxBill with Mikrotik VPN',
            'author' => 'agstr',
            'url' => [
                'Github' => 'https://github.com/agstrxyz',
                'Telegram' => 'https://t.me/agstrxyz',
                'Youtube' => 'https://www.youtube.com/@agstrxyz',
                'Donate' => 'https://paypal.me/ibnux'
            ]
        ];
    }

    function add_customer($customer, $plan)
    {
        $this->provisionedIp = '';
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        // this router may hold VPN secrets from now on: recorded (by its id, which a rename keeps) before anything is sent, so an
        // address hold is let go only once this router is asked too, even after its VPN plans and recharges are gone (holdStillUsed())
        if ((int) ($mikrotik['id'] ?? 0) > 0) {
            $seenKey = 'vpn_router_' . (int) $mikrotik['id'];
            if (!ORM::for_table('tbl_appconfig')->where('setting', $seenKey)->find_one()) {
                $seen = ORM::for_table('tbl_appconfig')->create();
                $seen->setting = $seenKey;
                $seen->value = (string) time();
                $seen->save();
            }
        }
        // one request at a time for this customer on this router (a database lock, so on every PHP worker), whether or not an
        // address is already reserved: the reservation and the secret are looked at again under it, so two requests at once
        // never both create the secret, nor does one release an address the other has just used
        // On a database that releases the lock it holds when it takes another (MySQL before 5.7.5, MariaDB before 10.0.2) the
        // address and port locks taken below would free this one: there, one lock covers every VPN request instead.
        $nested = self::nestedLocks();
        $lock = $nested ? self::customerLock($plan['routers'], $customer['id'], (int) ($mikrotik['id'] ?? 0)) : 'phpnuxbill_vpn_all';
        if (!$this->dbLock($lock)) {
            throw new Exception(Lang::T('This customer is being set up on the router by another request. Try again in a moment.'));
        }
        $this->allLock = !$nested;
        try {
            $this->provision($client, $customer, $plan);
            if ($this->expiring) {
                // the sessions are ended under the same lock as the profile change: a sync or recharge cannot restore the paid profile
                // and a new session between the two, only to have that session disconnected here
                $dropErr = $this->dropActive($client, $customer);
                if ($dropErr !== null) {
                    throw new Exception(Lang::T('the active session could not be disconnected') . ': ' . $dropErr->getMessage(), self::PARTIAL, $dropErr);
                }
            }
        } finally {
            $this->allLock = false;
            $this->dbUnlock($lock);
        }
    }

    /**
     * The name of the lock add_customer() holds for this customer on this router: keyed by the router's saved id (resolved from
     * its name when not given), which a rename keeps, so provisioning, removal and an address edit agree on it whatever name they
     * were given. A name no router has (deleted meanwhile) is keyed by the name.
     */
    private static function customerLock($router, $customerId, $routerId = 0)
    {
        $routerId = (int) $routerId;
        if ($routerId <= 0) {
            $r = ORM::for_table('tbl_routers')->select('id')->where('name', (string) $router)->find_one();
            $routerId = $r ? (int) $r['id'] : 0;
        }
        $key = $routerId > 0 ? 'id:' . $routerId : 'name:' . $router;
        return 'phpnuxbill_vpn_c_' . substr(sha1($key . '|' . $customerId), 0, 32);
    }

    /**
     * For an edit of a customer's saved address: the locks provisioning takes, in the same order (the customer's lock on each of
     * these routers, then the address lock; where locks cannot be nested, the one lock for every VPN request). Held while the
     * new address is checked and saved, so the old one is never freed while a provisioning still uses it, and no reservation
     * hands out the new one at the same time. Returns the names taken, or false when one was not got in time (none held then).
     */
    public static function lockAddressEdit($customerId, array $routers)
    {
        if (self::nestedLocks()) {
            $names = [];
            foreach (array_unique(array_map('strval', $routers)) as $r) {
                $names[] = self::customerLock($r, $customerId);
            }
            $names = array_values(array_unique($names)); // two names of one router (renamed between recharges) are one lock
            sort($names);
            $names[] = 'phpnuxbill_vpn_ip';
        } else {
            $names = ['phpnuxbill_vpn_all'];
        }
        $dev = new self();
        $held = [];
        foreach ($names as $n) {
            if (!$dev->dbLock($n)) {
                self::unlockAddressEdit($held);
                return false;
            }
            $held[] = $n;
        }
        return $held;
    }

    /** Release what lockAddressEdit() took */
    public static function unlockAddressEdit($held)
    {
        $dev = new self();
        foreach (array_reverse((array) $held) as $n) {
            $dev->dbUnlock($n);
        }
    }

    /**
     * Keep an address that has just left a customer's saved record unavailable to checkIpAddr() until the router's secret has
     * been changed (releaseHeld()), or for $ttl seconds when that is not confirmed (a failed or partial device update): the
     * database save alone does not free it, the old secret may still use it. Call under the locks lockAddressEdit() took.
     */
    public static function holdAddress($ip, $ttl = 21600)
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return;
        }
        $row = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_held_' . $ip)->find_one();
        if (!$row) {
            $row = ORM::for_table('tbl_appconfig')->create();
            $row->setting = 'vpn_held_' . $ip;
        }
        $row->value = (string) (time() + (int) $ttl);
        $row->save();
        // held again (a customer just moved off it): routers found clean before may hold the old secret now, so the scan starts over.
        // A new generation first: a scan of the earlier one still running saves its progress under its own generation, which is
        // never read for this one (recheckHolds())
        $gen = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_heldgen_' . $ip)->find_one();
        if (!$gen) {
            $gen = ORM::for_table('tbl_appconfig')->create();
            $gen->setting = 'vpn_heldgen_' . $ip;
        }
        $gen->value = bin2hex(random_bytes(8));
        $gen->save();
        ORM::for_table('tbl_appconfig')->where('setting', 'vpn_heldscan_' . $ip)->delete_many();
    }

    /**
     * The router's secret no longer uses the address. A session that connected with it keeps it until it reconnects (changing the
     * secret does not end it), so the hold is not deleted here: it is made due now, and recheckHolds() lets it go only once no
     * router has a secret or an active session on the address.
     */
    public static function releaseHeld($ip)
    {
        $row = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_held_' . trim((string) $ip))->find_one();
        if ($row && (int) $row['value'] > time()) {
            $row->value = (string) time();
            $row->save();
        }
    }

    /** add_customer() under the customer's lock */
    private function provision($client, $customer, $plan)
    {
        global $isChangePlan;
        // the address saved for this customer now (another request may have reserved, adopted or released one since $customer
        // was read): only the address is taken from the database, the caller's other changes are kept
        // (only for a customer with an id: a voucher-only recharge comes as an array without one, and find_one() with no id would
        // read the first customer of the table)
        $fresh = (int) ($customer['id'] ?? 0) > 0 ? ORM::for_table('tbl_customers')->find_one((int) $customer['id']) : false;
        if ($fresh) {
            // and the credentials as saved now: a password reset that finished while this waited for the lock is not overwritten on
            // the router with the value the caller read earlier
            foreach (['pppoe_ip', 'password', 'pppoe_password'] as $col) {
                if (is_object($customer)) {
                    $customer->$col = (string) $fresh[$col];
                } else {
                    $customer[$col] = (string) $fresh[$col];
                }
            }
        }
        // the lookup must have been accepted in every mode: a refused one is thrown, never taken for "no secret" (and one made on it)
        $cidName = '';
        $cid = $this->getIdByCustomer($customer, $client, true, $cidName);
        if (empty($cid)) {
            if (is_callable($this->addGuard) && !call_user_func($this->addGuard)) {
                return; // no longer allowed to bring the account back (asked again now, after the lock and the lookup)
            }
            $this->addVpnUser($client, $plan, $customer);
        } else {
            $setRequest = new RouterOS\Request('/ppp/secret/set');
            $setRequest->setArgument('numbers', $cid);
            // the expired plan changes the profile only: the secret's name and password stay as they are
            if ($this->expiring) {
                // (nothing else is written here)
            } elseif (!empty($customer['pppoe_password'])) {
                $setRequest->setArgument('password', $customer['pppoe_password']);
            } else {
                $setRequest->setArgument('password', $customer['password']);
            }
            if ($this->expiring) {
                // (name left as it is)
            } elseif (!empty($customer['pppoe_username'])) {
                $setRequest->setArgument('name', $customer['pppoe_username']);
            } else {
                $setRequest->setArgument('name', $customer['username']);
            }
            // a secret the router has but whose address was never saved here (its port forwards failed after it was added):
            // the address it was given is kept, and the forwards are finished below
            $resume = '';
            // the expired plan changes only the profile: the address on the router is left as it is
            $keepAddr = $this->expiring;
            // the secret could not be read and no address is saved: its forwards cannot be checked
            $addrUnknown = false;
            if (empty($customer['pppoe_ip']) && !$this->expiring) {
                $readRequest = new RouterOS\Request('/ppp/secret/print');
                $readRequest->setQuery(RouterOS\Query::where('.id', $cid));
                $readRes = $client->sendSync($readRequest);
                if (($readErr = RouterApi::error($readRes)) !== null) {
                    // the secret could not be read, so whether it has a fixed address is unknown: a sync stops here, otherwise the
                    // address on the router is left as it is (never overwritten with the default)
                    if ($this->strict) {
                        throw new Exception($readErr);
                    }
                    $keepAddr = true;
                    $addrUnknown = true;
                } else {
                    $given = (string) self::prop($readRes, 'remote-address');
                    if (filter_var($given, FILTER_VALIDATE_IP) && $given !== '0.0.0.0') {
                        $resume = $given;
                    }
                }
            }
            $reserved = '';
            $oldType = $customer['service_type'];
            // an address reserved by an earlier request of this customer whose outcome was never confirmed (see autoPending())
            $pending = (!$this->expiring && !empty($customer['pppoe_ip']) && self::autoPending($customer, (string) $customer['pppoe_ip']))
                ? (string) $customer['pppoe_ip'] : '';
            if (!$this->expiring) {
                // who holds the address is settled before the secret is changed: an address saved for another customer as
                // well (an edit, say) is not written, nor are forwards made to it; one the router gave this secret is saved
                // for this customer first (under the address lock), unless another customer holds it
                if (!empty($customer['pppoe_ip']) && $this->heldByOther($customer, (string) $customer['pppoe_ip'])) {
                    throw new Exception(Lang::T('This IP address is already saved for another customer') . ': ' . $customer['pppoe_ip']);
                }
                if ($resume !== '' && !$this->claimIp($customer, $resume)) {
                    // nothing is sent: it is reported to be sorted out by hand
                    throw new Exception(Lang::T('The address of this VPN secret on the router is saved for another customer') . ': ' . $resume);
                }
            }
            $wroteAddr = '';
            if ($this->expiring) {
                // the expired plan changes only the profile: no address is written, not even the saved one
            } elseif (!empty($customer['pppoe_ip'])) {
                $setRequest->setArgument('remote-address', $customer['pppoe_ip']);
                $wroteAddr = (string) $customer['pppoe_ip'];
            } elseif ($resume !== '') {
                $setRequest->setArgument('remote-address', $resume);
                $wroteAddr = $resume;
            } elseif (!$keepAddr && ORM::for_table('tbl_port_pool')->where('routers', $plan['routers'])->find_one()) {
                // read, and it has no fixed address (0.0.0.0), on a router whose customers get port forwards: one is reserved
                // from the pool and given to it, so the forwards can be made (none free: thrown, never passed as done without them)
                $reserved = $this->reserveIp($plan, $customer);
                $setRequest->setArgument('remote-address', $reserved);
                $wroteAddr = $reserved;
            } elseif (!$keepAddr) {
                // read, and it has no fixed address, and no forwards are needed: the default
                $setRequest->setArgument('remote-address', '0.0.0.0');
            }
            $setRequest->setArgument('profile', $plan['name_plan']);
            if (!$this->expiring) {
                $setRequest->setArgument('comment', self::ownerComment($customer));
            }
            // (no answer is thrown by sendSync() and keeps a reserved address, like addVpnUser())
            $res = $client->sendSync($setRequest);
            if (($err = RouterApi::error($res)) !== null) {
                // a refusal is thrown on every path (not only in a sync, nor only for a new address): the customer is not
                // disconnected and the update is not reported as done, the expired plan's included
                $auto = $reserved !== '' ? $reserved : $pending;
                if ($auto !== '') {
                    // refused: the address goes back to the pool only when the secret is confirmed to have no fixed address (the
                    // refused change was not applied); when it has the reserved one, or that cannot be read, it is kept
                    $now = $this->secretAddress($client, $cid);
                    if ($now === '' || $now === '0.0.0.0') {
                        $this->dropReservation($customer, $auto, $oldType, (string) $plan['routers']);
                    }
                }
                throw new Exception(Lang::T('The router refused the VPN secret') . ': ' . $err);
            }
            $taken = true;
            // the router took the secret: the reservation is confirmed only by a write of the reserved address itself (a profile-only
            // write, the expired plan's included, confirms nothing), on the router the reservation was made for
            self::autoConfirm($customer, $wroteAddr, (string) $plan['routers']);
            // a secret written with the customer's saved address is a VPN customer's: a type an earlier add could not save (its
            // customer record update failed after the router took the secret) is saved now, a failure being a partial result
            $typeErr = null;
            if (!$this->expiring && $wroteAddr !== '' && (int) ($customer['id'] ?? 0) > 0) {
                try {
                    $tr = ORM::for_table('tbl_customers')->find_one((int) $customer['id']);
                    if ($tr && (string) $tr['service_type'] !== 'VPN' && (string) $tr['pppoe_ip'] === $wroteAddr) {
                        $row = self::writable($customer);
                        $row->service_type = 'VPN';
                        if ($row->save() === false) {
                            throw new Exception(Lang::T('the customer record could not be saved'));
                        }
                    }
                } catch (Throwable $e) {
                    $typeErr = new Exception(Lang::T('Saved on the router, but the customer record could not be updated (Sync customers finishes it)') . ': ' . $e->getMessage(), self::PARTIAL, $e instanceof Exception ? $e : null);
                }
            }
            // (an address reserved just now is saved on the customer's row, which an array $customer does not reflect)
            $addr = !empty($customer['pppoe_ip']) ? (string) $customer['pppoe_ip'] : ($reserved !== '' ? $reserved : $resume);
            // the forwards are checked against the router each time, not inferred from the saved address: one refused before is
            // added now, and one already there (by its comment) is not added again. Only once the router took the change above:
            // a refused secret gets no forwards. The expired plan touches no forwards.
            $natErr = null;
            if ($addr !== '' && $taken && !$this->expiring) {
                $natErr = $this->natAfterSave($client, $plan, $customer, $addr);
            } elseif ($addrUnknown && $taken && ORM::for_table('tbl_port_pool')->where('routers', $plan['routers'])->find_one()) {
                // the profile was changed, but the secret's address is unknown, so its forwards could not be checked
                $natErr = new Exception(Lang::T('Saved, but the address of this VPN secret could not be read, so its port forwards were not checked'), self::PARTIAL);
            }
            $discErr = null;
            if (isset($isChangePlan) && $isChangePlan) {
                // only names verified as this customer's: the one its secret was found under (the portal name of a secret moved to
                // the dial name just now included, so its sessions still end), and the dial name only once the router took this
                // secret under it (names are unique there, so that secret is this one). Every session is tried; a failure here never
                // replaces the partial result recorded above
                $sessNames = [$cidName];
                if (!$this->expiring) {
                    $sessNames[] = !empty($customer['pppoe_username']) ? (string) $customer['pppoe_username'] : (string) $customer['username'];
                }
                foreach (array_unique(array_filter($sessNames)) as $sessName) {
                    try {
                        $this->removeVpnActive($client, $sessName);
                    } catch (Exception $e) {
                        $discErr = $discErr ?? $e;
                    }
                }
            }
            if ($typeErr !== null) {
                $natErr = $natErr === null ? $typeErr : new Exception($typeErr->getMessage() . '; ' . $natErr->getMessage(), self::PARTIAL, $typeErr);
            }
            if ($natErr !== null) {
                if ($discErr !== null) {
                    $natErr = new Exception($natErr->getMessage() . '; ' . Lang::T('the active session could not be disconnected') . ': ' . $discErr->getMessage(), (int) $natErr->getCode(), $natErr->getPrevious() ?? $natErr);
                }
                throw $natErr;
            }
            if ($discErr !== null) {
                // the secret is saved: a session that could not be ended is a partial result, with the cause kept
                throw new Exception($discErr->getMessage(), self::PARTIAL, $discErr);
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
        return $res;
    }

    function remove_customer($customer, $plan)
    {
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table("tbl_plans")->find_one($plan['plan_expired']);
            if ($p) {
                // services.php does not check that the expired plan is on this plan's router (only its form lists them so): the
                // customer's secret is on the paid plan's router, so the expired profile is applied there, never on another one
                // (which would leave the paid secret as it is and make a second one)
                if ((string) $p['routers'] !== (string) $plan['routers']) {
                    $p = clone $p;
                    $p->routers = (string) $plan['routers'];
                }
                // the expired profile may not be on this router (made on the expired plan's own one, or removed there by hand): made
                // here first, a refusal thrown, so the secret is never pointed at a profile the router does not have
                $this->ensureProfile($client, $p);
                $this->expiring = true;
                try {
                    $this->add_customer($customer, $p);
                } finally {
                    $this->expiring = false;
                }
                // (the sessions were ended inside add_customer(), under the customer's lock: a failure there is a partial result, 207)
                return;
            }
        }
        // the same lock add_customer() takes for this customer on this router (where locks cannot be nested, the one lock for
        // every VPN request): a sync cannot make the forwards for a secret between this removing the secret and its forwards
        $nested = self::nestedLocks();
        $lock = $nested ? self::customerLock($plan['routers'], $customer['id'], (int) ($mikrotik['id'] ?? 0)) : 'phpnuxbill_vpn_all';
        if (!$this->dbLock($lock)) {
            throw new Exception(Lang::T('This customer is being set up on the router by another request. Try again in a moment.'));
        }
        try {
            // only the names that are this customer's (ownedNames()): another customer's secret or session of the same name is
            // never removed. Each step is tried whatever the others did (a refused lookup, secret removal or forward listing
            // stops none of the rest), and the first failure is thrown once all have been tried, so the cleanup is retried
            $first = null;
            $names = [];
            $rejected = [];
            try {
                $this->ownedNames($client, $customer, $names, $rejected);
            } catch (Exception $e) {
                $first = $e; // the names checked before the refusal are still cleaned up
            }
            // names verified as this customer's by an earlier attempt whose session removal failed: once their secret is gone they
            // can no longer be verified, so they are kept (tbl_appconfig) until their sessions are ended
            $keptRow = null;
            $retry = []; // kept names that could not be looked up now: kept for the next attempt, their sessions left alone
            if ((int) ($customer['id'] ?? 0) > 0) {
                // kept under the router's id, which a rename does not change; a list kept under its name by an earlier version is
                // read too, and moved to the id
                $routerId = (int) ($mikrotik['id'] ?? 0);
                $legacyKey = 'vpn_rm_names_' . (int) $customer['id'] . '_' . substr(sha1((string) $plan['routers']), 0, 16);
                $keptKey = $routerId > 0 ? 'vpn_rm_names_' . (int) $customer['id'] . '_r' . $routerId : $legacyKey;
                $keptRow = ORM::for_table('tbl_appconfig')->where('setting', $keptKey)->find_one();
                $legacyRow = $keptKey !== $legacyKey ? ORM::for_table('tbl_appconfig')->where('setting', $legacyKey)->find_one() : null;
                $kept = array_merge((array) json_decode($keptRow ? (string) $keptRow['value'] : '', true), (array) json_decode($legacyRow ? (string) $legacyRow['value'] : '', true));
                foreach (array_unique(array_filter($kept, 'is_string')) as $n) {
                    if ($n === '' || isset($names[$n]) || isset($rejected[$n])) {
                        continue;
                    }
                    // used only once a lookup shows its secret is gone, or still this customer's: a name now another customer's
                    // (the login was reused) is dropped from the list and their sessions are never ended; one that cannot be looked
                    // up now is kept for the next attempt
                    try {
                        $pr = new RouterOS\Request('/ppp/secret/print');
                        $pr->setQuery(RouterOS\Query::where('name', $n));
                        $res = $client->sendSync($pr);
                        if (($err = RouterApi::error($res)) !== null) {
                            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
                        }
                        $sid = (string) self::prop($res, '.id');
                        if ($sid === '') {
                            $names[$n] = '';
                        } elseif ($this->commentOwner(self::prop($res, 'comment'), $customer) === 'mine') {
                            $names[$n] = $sid;
                        }
                    } catch (Exception $e) {
                        $retry[] = $n;
                        $first = $first ?? $e;
                    }
                }
                if ($names || $retry) {
                    if (!$keptRow) {
                        $keptRow = ORM::for_table('tbl_appconfig')->create();
                        $keptRow->setting = $keptKey;
                    }
                    $keptRow->value = json_encode(array_values(array_unique(array_merge(array_map('strval', array_keys($names)), $retry))));
                    if ($keptRow->save() !== false && $legacyRow) {
                        $legacyRow->delete();
                    }
                }
            }
            foreach ($names as $name => $id) {
                if ($id === '') {
                    continue; // none: already gone
                }
                try {
                    $removeRequest = new RouterOS\Request('/ppp/secret/remove');
                    $removeRequest->setArgument('numbers', $id);
                    if (($err = RouterApi::error($client->sendSync($removeRequest))) !== null) {
                        throw new Exception(Lang::T('The router refused the command') . ': ' . $err); // still there: not done
                    }
                } catch (Exception $e) {
                    $first = $first ?? $e;
                }
            }
            // the forwards once, whatever the secrets did
            try {
                $this->rmNat($client, $customer['id']);
            } catch (Exception $e) {
                $first = $first ?? $e;
            }
            $dropErr = $this->dropActive($client, $customer, array_keys($names));
            if ($dropErr === null && !$retry && $keptRow && $keptRow->id()) {
                $keptRow->delete(); // every session of the kept names is ended
            }
            if ($first === null && $dropErr !== null) {
                $first = $dropErr;
            }
            if ($first !== null) {
                throw $first;
            }
        } finally {
            $this->dbUnlock($lock);
        }
    }

    /**
     * Ends the sessions of the customer's names, each tried whatever the other did; the first failure (or null). $names: names
     * already confirmed as this customer's; otherwise they are looked up (ownedNames()), and a refused lookup is the failure
     * returned, after the sessions of the names confirmed before it are ended.
     */
    private function dropActive($client, $customer, $names = null)
    {
        $first = null;
        if ($names === null) {
            $owned = [];
            try {
                $this->ownedNames($client, $customer, $owned);
            } catch (Exception $e) {
                $first = $e;
            }
            $names = array_keys($owned);
        }
        foreach (array_unique(array_filter(array_map('strval', $names))) as $name) {
            try {
                $this->removeVpnActive($client, $name);
            } catch (Exception $e) {
                $first = $first ?? $e;
            }
        }
        return $first;
    }

    public function change_username($plan, $from, $to, $onlyId = null)
    {
        $this->renameWrite = null;
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $from));
        $cid = $this->secretId($client, $from, true); // a refused lookup is thrown
        if ($onlyId !== null && (string) $cid !== (string) $onlyId) {
            return; // (an undo) the secret under that name is not the one renamed: nothing to put back
        }
        if (!empty($cid)) {
            $this->renameWrite = (string) $cid;
            $setRequest = new RouterOS\Request('/ppp/secret/set');
            $setRequest->setArgument('numbers', $cid);
            $setRequest->setArgument('name', $to);
            // a refused rename is thrown, so the caller does not go on as if it had worked
            if (($err = RouterApi::error($client->sendSync($setRequest))) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            try {
                $this->removeVpnActive($client, $from);
            } catch (Exception $e) {
                try {
                    _log('VPN ' . $from . ': ' . $e->getMessage(), 'Router');
                } catch (Throwable $ignored) { // diagnostic only: the router has taken the rename, which the caller must keep
                }
            }
            if ($onlyId === null) {
                try {
                    $this->adoptLegacyForwards($client, $plan, (string) $cid, (string) $from, (string) $to);
                } catch (Throwable $e) {
                    try {
                        _log('VPN ' . $to . ': ' . $e->getMessage(), 'Router');
                    } catch (Throwable $ignored) { // diagnostic only: the rename stands, addNat() leaves unconverted rules alone
                    }
                }
            }
        }
    }

    /**
     * After a username change: forwards made before the customer id was added to their comment carry only the username, which
     * addNat() no longer recognises once it has changed. Each one tagged with the old username is given the customer-id tag, but
     * only when it is verifiably this customer's: the old name is nobody's login now, the renamed secret points at the customer's
     * saved address, and the rule is the service's forward of the customer's one reserved port to that address. Any other rule
     * is left as it is.
     */
    private function adoptLegacyForwards($client, $plan, $cid, $from, $to)
    {
        if ($from === '' || $to === '' || $from === $to || $cid === '') {
            return;
        }
        $custs = ORM::for_table('tbl_customers')->where('username', $to)->find_many();
        if (count($custs) !== 1) {
            return; // not a portal username change (or not one customer): the forwards' username tag is unchanged
        }
        $cust = $custs[0];
        $addr = trim((string) $cust['pppoe_ip']);
        if (!filter_var($addr, FILTER_VALIDATE_IP)) {
            return;
        }
        // a rule tagged with a name someone still logs in with may be theirs
        if (ORM::for_table('tbl_customers')->select('id')->where_raw('(username = ? OR pppoe_username = ?)', [$from, $from])->find_one()) {
            return;
        }
        // the renamed secret is this customer's at their saved address
        if ($this->secretAddress($client, $cid) !== $addr) {
            return;
        }
        $pool = ORM::for_table('tbl_port_pool')->where('routers', $plan['routers'])->find_one();
        $pub = $pool ? trim((string) $pool['public_ip']) : '';
        if (!filter_var($pub, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return;
        }
        $rules = $this->natRules($client, $addr, $cust);
        if (!$rules) {
            return; // none, or the forwards could not be read
        }
        $toPorts = ['Winbox' => '8291', 'Web' => '80', 'Api' => '8728'];
        foreach ($toPorts as $svc => $tp) {
            $ports = [];
            foreach (ORM::for_table('tbl_customers_fields')->where('customer_id', $cust['id'])->where('field_name', $svc)->find_many() as $cf) {
                $v = trim((string) $cf['field_value']);
                $ports[preg_match('/^\d{1,5}$/', $v) ? (string) (int) $v : '?' . $v] = true;
            }
            if (count($ports) !== 1) {
                continue; // no reserved port, or more than one: nothing is known to be this service's forward
            }
            $dst = (string) array_key_first($ports);
            if ($dst[0] === '?') {
                continue;
            }
            foreach ($rules as $r) {
                if ($r['comment'] !== $svc . ' || ' . $from || $r['to-addresses'] !== $addr || $r['dst-port'] !== $dst
                    || $r['dst-address'] !== $pub || $r['to-ports'] !== $tp || $r['protocol'] !== 'tcp'
                    || $r['action'] !== 'dst-nat' || $r['chain'] !== 'dstnat') {
                    continue;
                }
                $set = new RouterOS\Request('/ip/firewall/nat/set');
                $set->setArgument('numbers', $r['.id']);
                $set->setArgument('comment', $svc . ' || ' . $to . ' || ' . $cust['id']);
                if (($err = RouterApi::error($client->sendSync($set))) !== null) {
                    throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
                }
            }
        }
    }

    function add_plan($plan, $checked = false)
    {
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $mikrotik = $this->info($plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);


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
        $pool = ORM::for_table("tbl_pool")->where("pool_name", $plan['pool'])->find_one();
        $addRequest = new RouterOS\Request('/ppp/profile/add');
        $res = $client->sendSync(
            $addRequest
                ->setArgument('name', $plan['name_plan'])
                ->setArgument('local-address', (!empty($pool['local_ip'])) ? $pool['local_ip'] : $pool['pool_name'])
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
        $printRequest = new RouterOS\Request('/ppp/profile/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $plan['name_plan']));
        $res = $client->sendSync($printRequest);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        if ((string) self::prop($res, '.id') === '') {
            $this->add_plan($plan, true);
        }
    }

    /**
     * The .id of the customer's secret. $checked (by default: during a sync) throws the router's refusal of a lookup (a !trap),
     * so a refusal is never taken for "no such secret" and no secret is made on it; empty means the router has none.
     */
    function getIdByCustomer($customer, $client, $checked = null, &$foundName = null)
    {
        $foundName = ''; // the name the returned secret was found under (verified as this customer's), '' when none
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $checked = $checked ?? $this->strict;
        // the explicit dial login first (the name the secret is made under), so a portal-named secret of someone else is not mistaken
        // for it; the portal username when there is none, and as the fallback only for a secret that is this customer's
        if (!empty($customer['pppoe_username'])) {
            $id = $this->dialSecretId($client, $customer['pppoe_username'], $customer, $checked);
            if (!empty($id)) {
                $foundName = (string) $customer['pppoe_username'];
                return $id;
            }
            $id = $this->ownSecretId($client, $customer['username'], $customer, $checked);
            $foundName = !empty($id) ? (string) $customer['username'] : '';
            return $id;
        }
        $id = $this->dialSecretId($client, $customer['username'], $customer, $checked);
        $foundName = !empty($id) ? (string) $customer['username'] : '';
        return $id;
    }

    /**
     * The .id of the secret under the customer's dial name, unless it is someone else's: its comment names another customer, or it
     * names nobody and another customer has that name as their login. A secret no one else can claim is this one's (as before).
     * Another's is never changed: '' is returned, and adding one of that name is refused by the router.
     */
    private function dialSecretId($client, $name, $customer, $checked)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $id = self::prop($res, '.id');
        if (empty($id)) {
            return $id;
        }
        $owner = $this->commentOwner(self::prop($res, 'comment'), $customer);
        if ($owner === 'other' || ($owner === '' && $this->loginOfOther($name, $customer))) {
            return '';
        }
        return $id;
    }

    /**
     * The .id of the secret under the portal name when its comment says it is this customer's (commentOwner()). Another customer's
     * secret is never taken (empty); one whose owner cannot be told is a conflict (409), neither adopted nor doubled.
     */
    private function ownSecretId($client, $name, $customer, $checked)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setQuery(RouterOS\Query::where('name', $name));
        $res = $client->sendSync($printRequest);
        if ($checked && ($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $id = self::prop($res, '.id');
        if (empty($id)) {
            return '';
        }
        $owner = $this->commentOwner(self::prop($res, 'comment'), $customer);
        if ($owner === 'mine') {
            return $id;
        }
        if ($owner === 'other' || $this->loginOfOther($name, $customer)) {
            return ''; // another customer's: left alone
        }
        // whose it is cannot be told (no owner in its comment, or an older comment that does not name this customer exactly): it
        // may be this customer's secret from before, so it is neither adopted nor has a second one made beside it
        throw new Exception(Lang::T('A VPN secret named') . ' "' . $name . '" ' . Lang::T('exists on the router but is not recognised as this customer\'s. Nothing was changed: fix its comment or rename it there, then use Sync.'), 409);
    }

    /**
     * Who a secret's comment says it belongs to: 'mine', 'other', or '' when it cannot be told. A comment written since the owner's
     * id was added ends in " | cid:<id>" (ownerComment()), which decides it. An older one ("full name | email | plans") is this
     * customer's only when its first two fields are exactly their full name and email (never a prefix) and no other customer has
     * the same two.
     */
    private function commentOwner($comment, $customer)
    {
        $comment = (string) $comment;
        $cid = (int) ($customer['id'] ?? 0);
        if (preg_match('/ \| #?cid:(\d+)$/' /* MikrotikPppoe writes "#cid:" */, $comment, $m)) {
            return ($cid > 0 && (int) $m[1] === $cid) ? 'mine' : 'other';
        }
        $f = explode(' | ', $comment);
        if (count($f) < 2 || trim($f[0]) === '' || $f[0] !== (string) $customer['fullname'] || $f[1] !== (string) $customer['email']) {
            return '';
        }
        $same = ORM::for_table('tbl_customers')->select('id')->where_not_equal('id', $cid)
            ->where('fullname', (string) $customer['fullname'])->where('email', (string) $customer['email'])->find_one();
        return $same ? '' : 'mine';
    }

    /** Whether another customer has $name as their dial login or portal username */
    private function loginOfOther($name, $customer)
    {
        return (bool) ORM::for_table('tbl_customers')->select('id')->where_not_equal('id', (int) ($customer['id'] ?? 0))
            ->where_raw('(pppoe_username = ? OR username = ?)', [$name, $name])->find_one();
    }

    /** The comment written on a secret: full name | email | plans, and the owner's id last (read by commentOwner()) */
    private static function ownerComment($customer)
    {
        $c = $customer['fullname'] . ' | ' . $customer['email'] . ' | ' . implode(', ', User::getBillNames($customer['id'] ?? 0));
        return (int) ($customer['id'] ?? 0) > 0 ? $c . ' | cid:' . (int) $customer['id'] : $c;
    }

    /**
     * The customer's names whose secret and sessions are theirs to remove, as name => .id of its secret ('' when there is none).
     * The dial name (pppoe_username, or the portal username when there is none) is theirs unless its secret's comment names
     * someone else, or, with no owner in the comment, another customer has that name as a login. The portal name beside a dial
     * login is theirs only when its secret's comment names them. A refused lookup is thrown, with the names checked before it
     * kept in $names.
     */
    private function ownedNames($client, $customer, &$names = [], &$rejected = [])
    {
        $names = [];
        $rejected = []; // names whose secret is there and is someone else's (not merely absent)
        $dial = !empty($customer['pppoe_username']) ? (string) $customer['pppoe_username'] : (string) $customer['username'];
        $cands = [$dial => true];
        if (!empty($customer['pppoe_username']) && (string) $customer['username'] !== '' && (string) $customer['username'] !== $dial) {
            $cands[(string) $customer['username']] = false;
        }
        foreach ($cands as $name => $isDial) {
            $printRequest = new RouterOS\Request('/ppp/secret/print');
            $printRequest->setQuery(RouterOS\Query::where('name', $name));
            $res = $client->sendSync($printRequest);
            if (($err = RouterApi::error($res)) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            $id = (string) self::prop($res, '.id');
            $owner = $id !== '' ? $this->commentOwner(self::prop($res, 'comment'), $customer) : '';
            if ($owner === 'mine' || ($owner === '' && $isDial && !$this->loginOfOther($name, $customer))) {
                $names[$name] = $id;
            } elseif ($id !== '') {
                $rejected[$name] = true;
            }
        }
        return $names;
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
        return self::prop($res, '.id');
    }

    /**
     * A property of the first data item (!re) of a reply, as a string; null when there is none. Read by going through the
     * items, as RouterApi::error() moves the collection's pointer (getProperty() on the collection reads the current item).
     */
    private static function prop($res, $name)
    {
        foreach ($res as $r) {
            if ($r->getType() === RouterOS\Response::TYPE_DATA) {
                return RouterApi::text($r->getProperty($name));
            }
        }
        return null;
    }

    function update_plan($old_name, $new_plan)
    {
        $this->planWrite = null;
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $mikrotik = $this->info($new_plan['routers']);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);

        $printRequest = new RouterOS\Request(
            '/ppp profile print .proplist=.id',
            RouterOS\Query::where('name', $old_name['name_plan'])
        );
        // a refused lookup is thrown: it is never taken for "no such profile", so no second profile is added on it
        $printRes = $client->sendSync($printRequest);
        if (($err = RouterApi::error($printRes)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
        }
        $profileID = self::prop($printRes, '.id');
        if (empty($profileID) && $old_name['name_plan'] !== $new_plan['name_plan']) {
            // a retry after the profile was renamed already (or created under the new name): the existing one is updated, not added again
            $printNew = new RouterOS\Request('/ppp profile print .proplist=.id', RouterOS\Query::where('name', $new_plan['name_plan']));
            $newRes = $client->sendSync($printNew);
            if (($err = RouterApi::error($newRes)) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err);
            }
            $profileID = self::prop($newRes, '.id');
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
            if (!empty(trim($bw['burst']))) {
                $rate .= ' ' . $bw['burst'];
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
                    ->setArgument('local-address', (!empty($pool['local_ip'])) ? $pool['local_ip'] : $pool['pool_name'])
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
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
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

    function add_pool($pool)
    {
        if (self::isDemo()) {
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

    function update_pool($old_pool, $new_pool)
    {
        if (self::isDemo()) {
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

    function remove_pool($pool)
    {
        if (self::isDemo()) {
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
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $mikrotik = $this->info($router_name);
        $client = $this->getClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
        $printRequest = new RouterOS\Request(
            '/ppp active print',
            RouterOS\Query::where('user', $customer['username'])
        );
        return $client->sendSync($printRequest)->getProperty('.id');
    }

    function info($name)
    {
        return ORM::for_table('tbl_routers')->where('name', $name)->find_one();
    }

    /** The demo stage ("Demo", "demo", with spaces around it or not): no router is ever asked anything */
    private static function isDemo()
    {
        global $_app_stage;
        return strcasecmp(trim((string) $_app_stage), 'demo') === 0;
    }

    function getClient($ip, $user, $pass)
    {
        if (self::isDemo()) {
            return null;
        }
        [$host, $port] = RouterAddress::split($ip); // "host:port", or "[IPv6]:port"
        return RouterApi::deviceClient($host, $user, $pass, $port); // every read time-limited
    }

    function removeVpnUser($client, $username, $cstid)
    {
        if (self::isDemo()) {
            return null;
        }
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        //$printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $res = $client->sendSync($printRequest);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $err); // a refused lookup is not "no secret"
        }
        $id = self::prop($res, '.id'); // read from the data reply itself, whatever the collection's pointer
        if (!empty($id)) { // none: already gone, and the forwards below are still cleared
            $removeRequest = new RouterOS\Request('/ppp/secret/remove');
            $removeRequest->setArgument('numbers', $id);
            if (($err = RouterApi::error($client->sendSync($removeRequest))) !== null) {
                throw new Exception(Lang::T('The router refused the command') . ': ' . $err); // the secret is still there: not a done removal
            }
        }
        $this->rmNat($client, $cstid);
    }

    function addVpnUser($client, $plan, $customer)
    {
        if (self::isDemo()) {
            return null; // no client in the demo stage: nothing is sent
        }
        $setRequest = new RouterOS\Request('/ppp/secret/add');
        $setRequest->setArgument('service', 'any');
        $setRequest->setArgument('profile', $plan['name_plan']);
        $setRequest->setArgument('comment', self::ownerComment($customer));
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
        // called under the customer's lock (add_customer()), with the reservation already looked at again
        $ips = (string) $customer['pppoe_ip'];
        $oldType = $customer['service_type'];
        $reserved = false;
        if ($ips === '' && !$this->expiring) {
            // the new address is saved for this customer before the router is asked: it is then never handed to another
            // customer, whether the secret below is taken, refused or its answer is lost. Released only when the router refuses
            // the secret: after no answer it is kept, and the next add_customer() first looks for the secret
            // (getIdByCustomer()) and either updates it or adds it again with this same address. None left: no secret is made
            // (it would have no fixed address, and no forwards could point at it).
            $ips = $this->reserveIp($plan, $customer);
            $reserved = true;
        }
        // an address an earlier request reserved and never confirmed counts as reserved for a refusal below
        $autoRes = $reserved || (!$this->expiring && $ips !== '' && self::autoPending($customer, $ips));
        if ($this->expiring) {
            // the expired plan writes no address, not even the saved one
            $ips = '';
        } elseif (!$reserved && $this->heldByOther($customer, $ips)) {
            // an address saved for another customer as well: no secret is made with it, nor forwards to it
            throw new Exception(Lang::T('This IP address is already saved for another customer') . ': ' . $ips);
        }
        if (!is_string($ips) || !filter_var($ips, FILTER_VALIDATE_IP)) {
            if (!$this->expiring) {
                throw new Exception(Lang::T('No free IP address is left in the pool') . ' ' . $plan['pool']);
            }
            // the expired plan: the secret is made without a fixed address rather than not at all
            $ips = '';
        } else {
            $setRequest->setArgument('remote-address', $ips);
        }
        // the secret first: the port forwards (and the ports reserved for them) are made only for a customer the router took,
        // so a refused secret leaves no rules pointing at an address that was never given out
        $res = $client->sendSync($setRequest);
        if (($err = RouterApi::error($res)) !== null) {
            if ($autoRes && $ips !== '') {
                $this->releaseIp($client, $customer, $ips, $oldType, (string) $plan['routers']);
            }
            // thrown (not only during a sync), so a recharge records it and sends its alert instead of passing as done
            throw new Exception(Lang::T('The router refused the VPN secret') . ': ' . $err);
        }
        self::autoConfirm($customer, $ips, (string) $plan['routers']); // confirmed by the address the router took ('' when the expired plan wrote none: the marker stays)
        $rowErr = null;
        if (!$reserved && $ips !== '') {
            // a customer who already had an address: only the type is saved, as before. Forwards are not tracked here: each
            // later add_customer() checks them on the router and adds the missing ones.
            // the router has taken the secret: a save that fails is a partial result (207), never an ordinary failure, and the
            // next add_customer() finds the secret and saves the type then (provision())
            try {
                $row = self::writable($customer);
                $row->service_type = 'VPN';
                $row->pppoe_ip = $ips;
                if ($row->save() === false) {
                    throw new Exception(Lang::T('the customer record could not be saved'));
                }
            } catch (Throwable $e) {
                $rowErr = new Exception(Lang::T('Saved on the router, but the customer record could not be updated (Sync customers finishes it)') . ': ' . $e->getMessage(), self::PARTIAL, $e instanceof Exception ? $e : null);
            }
        }
        if ($this->expiring || $ips === '') {
            if ($rowErr !== null) {
                throw $rowErr;
            }
            return; // the expired plan touches no forwards
        }
        $natErr = $this->natAfterSave($client, $plan, $customer, $ips);
        if ($rowErr !== null) {
            throw $natErr === null ? $rowErr : new Exception($rowErr->getMessage() . '; ' . $natErr->getMessage(), self::PARTIAL, $rowErr);
        }
        if ($natErr !== null) {
            throw $natErr;
        }
    }

    /**
     * addNat() once the secret is saved: null when every forward is in place; otherwise a partial update (PARTIAL), during a
     * sync too, as the secret stands. The cause (a refusal, or an exception) is kept as the previous exception.
     */
    private function natAfterSave($client, $plan, $customer, $addr)
    {
        $msg = Lang::T('Saved, but a port forward for this customer could not be made');
        try {
            if ($this->addNat($client, $plan, $customer, $addr)) {
                return null;
            }
            $cause = new Exception(Lang::T('The router refused a port forward for this customer'));
        } catch (Throwable $e) {
            $cause = $e;
        }
        return new Exception($msg . ': ' . $cause->getMessage(), self::PARTIAL, $cause);
    }

    /**
     * An address reserved automatically (reserveIp()) is marked in tbl_appconfig (vpn_auto_<customer id> = address|expiry) until
     * the router has taken the secret, so a later request can tell it from an address an admin assigned. The mark is short-lived.
     */
    private static function autoSet($customer, $ip, $type = '', $router = '')
    {
        try {
            $key = 'vpn_auto_' . (int) $customer['id'];
            $row = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
            if (!$row) {
                $row = ORM::for_table('tbl_appconfig')->create();
                $row->setting = $key;
            }
            // address|expiry|the service type before the reservation|the router asked: a retry gives back the original type, and
            // only on the router the reservation was made for (another one cannot tell whether this router took the secret)
            $row->value = $ip . '|' . (time() + 21600) . '|' . str_replace('|', '', (string) $type) . '|' . str_replace('|', '', (string) $router);
            $row->save();
        } catch (Throwable $e) {
        }
    }

    /** Whether $ip is this customer's reservation still waiting for the router's confirmation */
    private static function autoPending($customer, $ip)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_auto_' . (int) $customer['id'])->find_one();
            if (!$row) {
                return false;
            }
            $f = array_pad(explode('|', (string) $row['value']), 5, '');
            [$addr, $until] = $f;
            if ((int) $until < time()) {
                $row->delete();
                return false;
            }
            // confirmed by another router (autoConfirm()): no longer waiting, but kept so the reserving router cannot release it
            return $f[4] !== 'confirmed' && $addr === (string) $ip;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** [type, router] a reservation was made with, or ['', ''] when none was recorded (an older one) */
    private static function autoMeta($customer, $ip)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_auto_' . (int) $customer['id'])->find_one();
            if ($row) {
                $f = array_pad(explode('|', (string) $row['value']), 4, '');
                if ($f[0] === (string) $ip) {
                    return [$f[2], $f[3]];
                }
            }
        } catch (Throwable $e) {
        }
        return ['', ''];
    }

    /** Clears the reservation marker only when $addr is the reserved address and the router is the one it was made for */
    private static function autoConfirm($customer, $addr, $router)
    {
        $addr = trim((string) $addr);
        if ($addr === '' || !self::autoPending($customer, $addr)) {
            return;
        }
        [, $savedRouter] = self::autoMeta($customer, $addr);
        if ($savedRouter !== '' && $savedRouter !== (string) $router) {
            // another router took the reserved address: the marker now records that router's confirmed use, so the reserving
            // router's rollback (dropReservation(), which only acts for the router recorded) cannot free an address in use
            try {
                $row = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_auto_' . (int) $customer['id'])->find_one();
                if ($row) {
                    $f = array_pad(explode('|', (string) $row['value']), 5, '');
                    if ($f[0] === $addr) {
                        $f[3] = str_replace('|', '', (string) $router);
                        $f[4] = 'confirmed';
                        $row->value = implode('|', array_slice($f, 0, 5));
                        $row->save();
                    }
                }
            } catch (Throwable $e) {
            }
            return;
        }
        self::autoClear($customer);
    }

    private static function autoClear($customer)
    {
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_auto_' . (int) $customer['id'])->find_one();
            if ($row) {
                $row->delete();
            }
        } catch (Throwable $e) {
        }
    }

    /** Whether another customer has this address saved */
    private function heldByOther($customer, $ip)
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return false;
        }
        if (ORM::for_table('tbl_customers')->where('pppoe_ip', $ip)->where_not_equal('id', $customer['id'])->find_one()) {
            return true;
        }
        // an address another customer was moved off stays reserved (holdAddress) while no row has it: not this customer's to take
        // unless it is the one they have saved themselves
        return $ip !== trim((string) ($customer['pppoe_ip'] ?? ''))
            && (bool) ORM::for_table('tbl_appconfig')->where('setting', 'vpn_held_' . $ip)->find_one();
    }

    /**
     * Reserve a free address from the plan's pool for this customer and save it (with the VPN type) before the router is asked.
     * One reservation at a time across every pool and router (a database lock): pools are not checked for overlap and an
     * address is free only when no customer holds it, so two requests drawing from overlapping pools would otherwise both pick
     * the same address. The lock is held only until the address is saved. Thrown when the lock is not got or none is free.
     */
    private function reserveIp($plan, $customer)
    {
        $this->recheckHolds(); // routers are asked here, before the global address lock is taken
        $lock = 'phpnuxbill_vpn_ip';
        if (!$this->lockIn($lock)) {
            throw new Exception(Lang::T('Another customer is being given an address from this pool. Try again in a moment.'));
        }
        try {
            $row = self::writable($customer); // before an address is picked: one without a customer record is never reserved
            $ips = $this->checkIpAddr($plan['pool'], $row['id']);
            if (!is_string($ips) || !filter_var($ips, FILTER_VALIDATE_IP)) {
                throw new Exception(Lang::T('No free IP address is left in the pool') . ' ' . $plan['pool']);
            }
            $before = (string) $row->service_type;
            $row->service_type = 'VPN';
            $row->pppoe_ip = $ips;
            if ($row->save() === false) {
                // a save that reports failure without throwing: the address is not reserved, so nothing is sent to the router
                throw new Exception(Lang::T('The address could not be reserved for this customer. Try again in a moment.'));
            }
            self::autoSet($customer, $ips, $before, (string) $plan['routers']);
            $this->provisionedIp = (string) $ips;
            return $ips;
        } finally {
            $this->unlockIn($lock);
        }
    }

    /**
     * Save, under the same lock as reserveIp(), an address the router already gave this customer's secret, unless another
     * customer holds it (false then, and nothing is saved). Thrown when the lock is not got.
     */
    private function claimIp($customer, $ips)
    {
        $lock = 'phpnuxbill_vpn_ip';
        if (!$this->lockIn($lock)) {
            throw new Exception(Lang::T('Another customer is being given an address from this pool. Try again in a moment.'));
        }
        try {
            $other = ORM::for_table('tbl_customers')
                ->where('pppoe_ip', $ips)
                ->where_not_equal('id', $customer['id'])
                ->find_one();
            if ($other) {
                return false;
            }
            // an address an admin moved another customer off stays held until the router lets go of it: not adopted either
            if (ORM::for_table('tbl_appconfig')->where('setting', 'vpn_held_' . trim((string) $ips))->find_one()) {
                return false;
            }
            $row = self::writable($customer); // thrown when there is no customer record to save the address on
            // saved only while the customer has no address (or already this one): the same customer provisioned on another router
            // at once (another customer lock) may have claimed or been given one since this read it as empty, and that address,
            // which the other router's secret uses, is never replaced. The saved value is read back to tell who won
            $st = ORM::getDb()->prepare("UPDATE tbl_customers SET service_type = 'VPN', pppoe_ip = ? WHERE id = ? AND (pppoe_ip = '' OR pppoe_ip IS NULL OR pppoe_ip = ?)");
            $st->execute([(string) $ips, (int) $row['id'], (string) $ips]);
            $now = ORM::for_table('tbl_customers')->select('pppoe_ip')->find_one((int) $row['id']);
            if (!$now) {
                throw new Exception(Lang::T('The address could not be saved for this customer.')); // never provision with an address that is not recorded
            }
            if (trim((string) $now['pppoe_ip']) !== trim((string) $ips)) {
                throw new Exception(Lang::T('This customer was given another address by another request meanwhile') . ': ' . $now['pppoe_ip'] . '. ' . Lang::T('Nothing was sent: use Sync customers.'));
            }
            if (is_object($customer)) {
                // the caller's row shows what is saved (as reserveIp() does)
                $customer->service_type = 'VPN';
                $customer->pppoe_ip = $ips;
            }
            $this->provisionedIp = (string) $ips;
            return true;
        } finally {
            $this->unlockIn($lock);
        }
    }

    /** The remote-address of the secret with this .id ('' when it has none); null when it cannot be read or is not there */
    private function secretAddress($client, $cid)
    {
        $readRequest = new RouterOS\Request('/ppp/secret/print');
        $readRequest->setQuery(RouterOS\Query::where('.id', $cid));
        try {
            $res = $client->sendSync($readRequest);
        } catch (Throwable $e) {
            return null;
        }
        if (RouterApi::error($res) !== null) {
            return null;
        }
        foreach ($res as $r) {
            if ($r->getType() === RouterOS\Response::TYPE_DATA) {
                return trim((string) RouterApi::text($r->getProperty('remote-address')));
            }
        }
        return null;
    }

    /**
     * Give back an address reserved by reserveIp() after the router refused the secret, once it is certain the address is not in
     * use: it is still this customer's saved address, and the router has no secret for the customer (when that cannot be read,
     * the address is kept).
     */
    private function releaseIp($client, $customer, $ips, $oldType, $router = null)
    {
        $fresh = ORM::for_table('tbl_customers')->find_one($customer['id']);
        if (!$fresh || (string) $fresh['pppoe_ip'] !== (string) $ips) {
            return;
        }
        foreach (array_unique(array_filter([(string) $customer['username'], (string) $customer['pppoe_username']])) as $name) {
            $printRequest = new RouterOS\Request('/ppp/secret/print');
            $printRequest->setArgument('.proplist', '.id');
            $printRequest->setQuery(RouterOS\Query::where('name', $name));
            try {
                $res = $client->sendSync($printRequest);
            } catch (Throwable $e) {
                return;
            }
            if (RouterApi::error($res) !== null || !empty(self::prop($res, '.id'))) {
                return;
            }
        }
        // and no secret at all uses the address (a secret under another name, say)
        $useRequest = new RouterOS\Request('/ppp/secret/print');
        $useRequest->setArgument('.proplist', '.id');
        $useRequest->setQuery(RouterOS\Query::where('remote-address', $ips));
        try {
            $res = $client->sendSync($useRequest);
        } catch (Throwable $e) {
            return;
        }
        if (RouterApi::error($res) !== null || !empty(self::prop($res, '.id'))) {
            return;
        }
        $this->dropReservation($customer, $ips, $oldType, $router);
    }

    /** Give the reserved address back (and the old type), while it is still this customer's saved address */
    private function dropReservation($customer, $ips, $oldType, $router = null)
    {
        [$savedType, $savedRouter] = self::autoMeta($customer, $ips);
        if ($router !== null && $savedRouter !== '' && $savedRouter !== (string) $router) {
            return; // reserved for another router, which may have taken the secret: kept until that one is reconciled
        }
        if ($savedType !== '') {
            $oldType = $savedType; // the type before the first attempt, not the one a retry found
        }
        $fresh = ORM::for_table('tbl_customers')->find_one($customer['id']);
        if (!$fresh || (string) $fresh['pppoe_ip'] !== (string) $ips) {
            return;
        }
        $row = self::writable($customer);
        $row->service_type = $oldType;
        $row->pppoe_ip = '';
        $row->save();
        self::autoClear($customer);
    }

    /**
     * The customer as a row that can be saved: the ORM row itself when given one (so the caller sees what is saved), otherwise
     * (an array, as Sync and a voucher recharge pass) the row read again by its id. Thrown when there is no customer record to
     * save an address on (a voucher-only recharge).
     */
    private static function writable($customer)
    {
        if (is_object($customer)) {
            return $customer;
        }
        $id = (int) ($customer['id'] ?? 0);
        $row = $id > 0 ? ORM::for_table('tbl_customers')->find_one($id) : false;
        if (!$row) {
            throw new Exception(Lang::T('This VPN account has no customer record, so no address can be saved for it'));
        }
        return $row;
    }

    /**
     * The port forwards on the router that point to this address, and this customer's own forwards (by the id at the end of
     * their comment) wherever they point (an older address), as arrays of their fields; null when the router refused to list
     * them (an empty list is no forwards at all)
     */
    private function natRules($client, $addr, $cust)
    {
        $natRequest = new RouterOS\Request('/ip/firewall/nat/print');
        $natRequest->setQuery(RouterOS\Query::where('chain', 'dstnat'));
        $res = $client->sendSync($natRequest);
        if (RouterApi::error($res) !== null) {
            return null;
        }
        $owned = '/^(Winbox|Api|Web) \|\| .* \|\| ' . preg_quote((string) $cust['id'], '/') . '$/';
        $rules = [];
        foreach ($res as $nat) {
            if ($nat->getType() === RouterOS\Response::TYPE_DATA) {
                $row = [];
                foreach (array_merge(['.id', 'comment', 'chain', 'action', 'protocol', 'dst-port', 'dst-address', 'to-addresses', 'to-ports', 'disabled', 'log', 'log-prefix'], self::NAT_MATCH) as $k) {
                    $row[$k] = (string) RouterApi::text($nat->getProperty($k));
                }
                // RouterOS says a flag "true"/"false" over the API, some versions "yes"/"no": one form here
                $row['disabled'] = in_array(strtolower(trim($row['disabled'])), ['true', 'yes'], true) ? 'true' : 'false';
                // a field set on it that is neither copied nor known (another match, a newer RouterOS one): it cannot be
                // replaced by a copy
                $row['@uncopied'] = [];
                foreach ($nat->getIterator() as $k => $v) {
                    $k = (string) $k;
                    if (!in_array($k, self::NAT_KNOWN, true) && !in_array($k, self::NAT_MATCH, true)
                        && trim((string) RouterApi::text($v)) !== '') {
                        $row['@uncopied'][] = $k;
                    }
                }
                // by address only when there is one: an empty address would match every forward without a to-address
                if (((string) $addr !== '' && $row['to-addresses'] === (string) $addr) || preg_match($owned, $row['comment'])) {
                    $rules[] = $row;
                }
            }
        }
        return $rules;
    }

    function removeVpnActive($client, $username)
    {
        if (self::isDemo()) {
            return null;
        }
        $onlineRequest = new RouterOS\Request('/ppp/active/print');
        $onlineRequest->setArgument('.proplist', '.id');
        $onlineRequest->setQuery(RouterOS\Query::where('name', $username));
        $res = $client->sendSync($onlineRequest);
        // a refusal is reported as a partial update (the secret was saved before this), never taken for done
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception($err, self::PARTIAL);
        }
        // every matching session (a customer can be connected more than once), each one tried; the first refusal is reported after all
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
        foreach ($ids as $i => $one) { // none: no active session, nothing to remove
            $removeRequest = new RouterOS\Request('/ppp/active/remove');
            $removeRequest->setArgument('numbers', $one);
            try {
                $err = RouterApi::error($client->sendSync($removeRequest));
            } catch (Exception $e) {
                // no answer, or the connection closed (RouterApi's 408 / 503): nothing more can be sent on it, so the sessions
                // after this one are not tried, and that is said; any other error leaves the connection usable
                $err = $e->getMessage();
                if (in_array($e->getCode(), [408, 503], true)) {
                    $left = count($ids) - $i - 1;
                    $first = ($first ?? $err) . ($left > 0 ? '; ' . $left . ' ' . Lang::T('other session(s) were not tried') : '');
                    break;
                }
            }
            if ($err !== null) {
                $first = $first ?? $err;
            }
        }
        if ($first !== null) {
            throw new Exception($first, self::PARTIAL);
        }
    }


    function addIpToAddressList($client, $ip, $listName, $comment = '')
    {
        if (self::isDemo()) {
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
        if (self::isDemo()) {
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

    /**
     * Nothing is done (and nothing read) when the router has no port pool; with one whose public address is not valid, nothing
     * is sent and false is returned. $rules: the forwards already on the router for this address (natRules(); read here when
     * false), or null when they could not be read. A forward
     * that is there, enabled and as it should be is left alone; one of this customer's (by the id in its comment) that differs
     * (an old public port, disabled) is changed in place, or, when that is refused, replaced by a new one that is removed only
     * after the new one is taken. Returns whether every forward is in place: false when the rules could not be read (nothing
     * is added then, so nothing is doubled), when a port could not be reserved, or when the router refused a change (a refusal
     * comes back as a !trap reply, not as an exception).
     */
    function addNat($client, $plan, $cust, $ips, $rules = false)
    {
        if (self::isDemo()) {
            return true;
        }
        $ip = ORM::for_table('tbl_port_pool')
            ->where('routers', $plan['routers'])
            ->find_one();
        if (!$ip) {
            return true; // no port pool for this router: its customers get no forwards
        }
        $pub = trim((string) $ip['public_ip']);
        if (!filter_var($pub, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { // the NAT rules below are IPv4 only
            if ($this->strict) {
                throw new Exception(Lang::T('The port pool of this router has no valid public IP address'));
            }
            return false;
        }
        if ($rules === false) {
            $rules = $this->natRules($client, $ips, $cust);
        }
        if ($rules === null) {
            if ($this->strict) {
                throw new Exception(Lang::T('The port forwards on the router could not be read'));
            }
            return false;
        }
        $ok = true;
        $this->reservePorts($cust['id'], $plan['routers'], ['Winbox', 'Api', 'Web']);
        $tcf = ORM::for_table('tbl_customers_fields')
            ->where('customer_id', $cust['id'])
            ->find_many();
        $toPorts = ['Winbox' => '8291', 'Web' => '80', 'Api' => '8728'];
        // all three forwards are needed: one whose port could not be reserved (the range is full) is missing, and is tried
        // again next time (the ports already reserved are kept)
        // one reservation per service, settled before any rule is changed: each service is handled once, with that one port.
        // Two rows for a service with different ports (or a value that is not a port) are a conflict: that service's rules
        // are left as they are and it is reported, never changed by one row and then undone by the other
        $wanted = [];
        foreach ($tcf as $cf) {
            $name = (string) $cf['field_name'];
            if (isset($toPorts[$name])) {
                // a port value as the router is given it ("05000" is 5000), so two rows of one service with the same port agree;
                // anything else is kept as saved and reported as not a port below
                $v = trim((string) $cf['field_value']);
                $wanted[$name][preg_match('/^\d{1,5}$/', $v) ? (string) (int) $v : $v] = true;
            }
        }
        // a saved port shared by two services of this customer, or saved for another customer, is a conflict settled before any rule
        // is changed: those services get no forward, and the ones to correct are reported (thrown after the others are done)
        // every saved port of every service is a claim, a service with two rows (itself left as it is) included: a service sharing
        // one of those ports is left as it is too, never given the port the other one still claims
        $portUse = [];
        foreach ($toPorts as $cmnt => $tp) {
            foreach (array_keys($wanted[$cmnt] ?? []) as $pk) {
                // compared as the router will be given it ("0080" is port 80), so two services cannot both claim one public port
                $pk = (string) $pk;
                $portUse[preg_match('/^\d{1,5}$/', $pk) ? (string) (int) $pk : $pk][$cmnt] = true;
            }
        }
        $conflicts = [];
        foreach ($portUse as $port => $svcs) {
            $svcs = array_keys($svcs);
            $shared = count($svcs) > 1;
            // another customer's claim matters only for a service that would be reconciled (one saved port)
            if (!$shared && count($wanted[$svcs[0]]) === 1) {
                $q = ORM::for_table('tbl_customers_fields')->where_in('field_name', array_keys($toPorts))
                    ->where_not_equal('customer_id', $cust['id']);
                if (preg_match('/^\d{1,5}$/', (string) $port)) {
                    // another customer's port saved as "05000" or " 5000" is the same port as 5000
                    // (whitespace as PHP's trim() takes it off, tabs and line breaks included, not only spaces)
                    $q->where_raw("field_value REGEXP '^[[:space:]]*[0-9]{1,5}[[:space:]]*$' AND CAST(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(field_value, ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(11), ''), CHAR(12), ''), CHAR(13), '') AS UNSIGNED) = ?", [(int) $port]);
                } else {
                    $q->where('field_value', $port);
                }
                $shared = (bool) $q->find_one();
            }
            if ($shared) {
                foreach ($svcs as $svc) {
                    $conflicts[$svc] = $port;
                }
            }
        }
        foreach ($toPorts as $cmnt => $tp) {
            if (isset($conflicts[$cmnt])) {
                $ok = false;
                continue;
            }
            if (empty($wanted[$cmnt])) {
                $ok = false; // missing: tried again next time
                continue;
            }
            if (count($wanted[$cmnt]) !== 1) {
                $ok = false;
                continue;
            }
            $dst = (string) array_key_first($wanted[$cmnt]);
            if (!preg_match('/^\d{1,5}$/', $dst) || (int) $dst < 1 || (int) $dst > 65535) {
                $ok = false;
                continue;
            }
            $dst = (string) (int) $dst;
            // a forward is this customer's by the id at the end of its comment, which stays when the username changes
            $want = $cmnt . ' || ' . $cust['username'] . ' || ' . $cust['id'];
            $mine = '/^' . preg_quote($cmnt . ' || ', '/') . '.* \|\| ' . preg_quote((string) $cust['id'], '/') . '$/';
            // forwards made before the id was added carry only the username
            $legacy = $cmnt . ' || ' . $cust['username'];
            $exact = function ($r) use ($dst, $tp, $pub, $ips) {
                return $r['disabled'] !== 'true' && $r['chain'] === 'dstnat' && $r['action'] === 'dst-nat' && $r['protocol'] === 'tcp'
                    && $r['dst-port'] === $dst && $r['to-ports'] === $tp && $r['dst-address'] === $pub
                    && (!isset($r['to-addresses']) || $r['to-addresses'] === (string) $ips);
            };
            $keep = null;   // the forward that is in place
            $stale = [];    // this customer's forwards that differ from it, or second copies
            $old = [];      // username-only forwards that are exactly this customer's reserved port to this address
            foreach ($rules as $r) {
                if (preg_match($mine, $r['comment'])) {
                    if ($keep === null && $exact($r)) {
                        $keep = $r;
                    } else {
                        $stale[] = $r;
                    }
                } elseif ($r['comment'] === $legacy && (!isset($r['to-addresses']) || $r['to-addresses'] === (string) $ips)) {
                    // made before the id was added: this customer's too, as it has their username and service and points at
                    // their address (every rule here does). As it should be, it is kept; otherwise (an old public port, say)
                    // it is changed or removed like their other forwards, so a port given to someone else later is not
                    // claimed twice
                    if ($exact($r)) {
                        $old[] = $r;
                    } else {
                        $stale[] = $r;
                    }
                }
                // any other forward (another comment, or a username-only one to another address) is not known to be this
                // customer's, and is left untouched
            }
            if ($keep === null && $old) {
                // an older forward that is exactly as it should be: kept, and given the id in its comment (if the router
                // refuses that, it still works and is tried again next time)
                $keep = array_shift($old);
                $setRequest = new RouterOS\Request('/ip/firewall/nat/set');
                $setRequest->setArgument('numbers', $keep['.id']);
                $setRequest->setArgument('comment', $want);
                $client->sendSync($setRequest);
            }
            if ($keep === null && $stale) {
                // this customer's forward, but not as it should be (an old public port, disabled): changed in place, so the
                // forward is never missing
                $setRequest = new RouterOS\Request('/ip/firewall/nat/set');
                $res = $client->sendSync(
                    $setRequest
                        ->setArgument('numbers', $stale[0]['.id'])
                        ->setArgument('chain', 'dstnat')
                        ->setArgument('protocol', 'tcp')
                        ->setArgument('dst-port', $dst)
                        ->setArgument('action', 'dst-nat')
                        ->setArgument('to-addresses', $ips)
                        ->setArgument('to-ports', $tp)
                        ->setArgument('dst-address', $pub)
                        ->setArgument('disabled', 'no')
                        ->setArgument('comment', $want)
                );
                if (RouterApi::error($res) === null) {
                    $keep = array_shift($stale);
                }
            }
            if ($keep === null && $stale && !empty($stale[0]['@uncopied'])) {
                // it could not be changed in place, and a copy would lose a match it has (it could then be reached by more
                // than it is now): the old one stays as it is, and the repair is reported as not done
                $ok = false;
                continue;
            }
            if ($keep === null) {
                $addRequest = new RouterOS\Request('/ip/firewall/nat/add');
                $addRequest
                    ->setArgument('chain', 'dstnat')
                    ->setArgument('protocol', 'tcp')
                    ->setArgument('dst-port', $dst)
                    ->setArgument('action', 'dst-nat')
                    ->setArgument('to-addresses', $ips)
                    ->setArgument('to-ports', $tp)
                    ->setArgument('dst-address', $pub)
                    ->setArgument('comment', $want);
                // replacing a forward of this customer's: the operator's restrictions on it (who may reach it) go on the new
                // one too; if the router refuses that, the old one stays as it is (below)
                $keep = ['@uncopied' => []];
                if ($stale) {
                    foreach (self::NAT_MATCH as $k) {
                        if (isset($stale[0][$k]) && $stale[0][$k] !== '') {
                            $addRequest->setArgument($k, $stale[0][$k]);
                            $keep[$k] = $stale[0][$k];
                        }
                    }
                    // the old rule's logging goes on the replacement too (a refusal of either keeps the old rule, below)
                    foreach (['log', 'log-prefix'] as $k) {
                        if (isset($stale[0][$k]) && $stale[0][$k] !== '') {
                            $addRequest->setArgument($k, $stale[0][$k]);
                        }
                    }
                    // the replacement takes the original's place in the chain (rule order decides which rule matches first)
                    $addRequest->setArgument('place-before', $stale[0]['.id']);
                }
                $res = $client->sendSync($addRequest);
                if (RouterApi::error($res) !== null) {
                    // refused (a placement included): the forwards already there are kept as they are (an old one is better
                    // than none), and the repair is reported as incomplete
                    $ok = false;
                    $keep = null;
                    continue;
                }
            }
            // the intended forward is confirmed in place: only now are the other copies of this customer's removed
            // only a rule with the same match conditions as the one in place (every NAT_MATCH field, src-address included) is
            // demonstrably the same forward; one that differs, or whose full match cannot be compared, is kept and reported
            $sameMatch = function ($r) use ($keep) {
                if (!empty($r['@uncopied']) || !empty($keep['@uncopied'])) {
                    return false;
                }
                foreach (self::NAT_MATCH as $k) {
                    if ((string) ($r[$k] ?? '') !== (string) ($keep[$k] ?? '')) {
                        return false;
                    }
                }
                return true;
            };
            foreach (array_merge($stale, $old) as $r) {
                if (!$sameMatch($r)) {
                    $ok = false;
                    continue;
                }
                $removeRequest = new RouterOS\Request('/ip/firewall/nat/remove');
                $removeRequest->setArgument('numbers', $r['.id']);
                if (RouterApi::error($client->sendSync($removeRequest)) !== null) {
                    $ok = false;
                }
            }
        }
        if ($conflicts) {
            $list = [];
            foreach ($conflicts as $svc => $port) {
                $list[] = $svc . ' ' . $port;
            }
            throw new Exception(Lang::T('These saved ports are shared with another service or customer and were not forwarded, correct them') . ': ' . implode(', ', $list));
        }
        return $ok;
    }

    function rmNat($client, $cstid)
    {
        if (self::isDemo()) {
            return null;
        }

        $cst = ORM::for_table('tbl_customers')->find_one($cstid);
        if (!$cst) {
            return;
        }
        // the forwards to the customer's address and the customer's own (by the id at the end of the comment), wherever they point
        // (an older address too); refusals are thrown, so the cleanup is retried
        $rules = $this->natRules($client, (string) $cst['pppoe_ip'], $cst);
        if ($rules === null) {
            throw new Exception(Lang::T('The port forwards on the router could not be read'));
        }
        $first = null;
        foreach ($rules as $r) {
            if ($r['.id'] === '') {
                continue;
            }
            $removeRequest = new RouterOS\Request('/ip/firewall/nat/remove');
            $removeRequest->setArgument('numbers', $r['.id']);
            if (($err = RouterApi::error($client->sendSync($removeRequest))) !== null) {
                $first = $first ?? $err; // the others are still tried
            }
        }
        if ($first !== null) {
            throw new Exception(Lang::T('The router refused the command') . ': ' . $first);
        }
    }

    /** A database lock (GET_LOCK), so one PHP worker at a time hands out from the same range; false when not got in time */
    private function dbLock($name, $wait = 30)
    {
        try {
            $db = self::lockDb();
            if ($db === null) {
                return false;
            }
            return (int) $db->query('SELECT GET_LOCK(' . $db->quote($name) . ', ' . (int) $wait . ')')->fetchColumn() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function dbUnlock($name)
    {
        try {
            $db = self::lockDb();
            if ($db !== null) {
                $db->query('SELECT RELEASE_LOCK(' . $db->quote($name) . ')');
            }
        } catch (Throwable $e) {
        }
    }

    /**
     * The connection this driver's locks are taken on. Where the database keeps every lock a connection holds, the app's own.
     * Where taking a lock frees the one already held (nestedLocks() false), a connection of its own: a caller holding another
     * named lock on the app's connection (a customer's password lock, say) keeps it while VPN provisioning takes and releases
     * its locks. null when that connection cannot be opened (no lock is then reported as got).
     */
    private static function lockDb()
    {
        if (self::nestedLocks()) {
            return ORM::getDb();
        }
        static $own = null, $failed = false;
        if ($own === null && !$failed) {
            try {
                // never persistent: a persistent handle could be the app's own session, whose locks this one must not touch
                $opts = (array) (ORM::get_config('driver_options') ?: []);
                $opts[PDO::ATTR_PERSISTENT] = false;
                $own = new PDO(ORM::get_config('connection_string'), ORM::get_config('username'), ORM::get_config('password'), $opts);
                $own->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            } catch (Throwable $e) {
                $own = null;
                $failed = true;
            }
        }
        return $own;
    }

    /** A lock taken while add_customer() holds its own: none is needed when that one already covers every VPN request */
    private function lockIn($name)
    {
        return $this->allLock ? true : $this->dbLock($name);
    }

    private function unlockIn($name)
    {
        if (!$this->allLock) {
            $this->dbUnlock($name);
        }
    }

    /**
     * Whether the database keeps the locks a connection holds when it takes another (MySQL 5.7.5+, MariaDB 10.0.2+). Before
     * that, GET_LOCK() released the lock already held, so locks must never be nested there. Unknown: taken as no.
     */
    public static function nestedLocks()
    {
        static $ok = null;
        if ($ok === null) {
            try {
                $v = (string) ORM::getDb()->query('SELECT VERSION()')->fetchColumn();
            } catch (Throwable $e) {
                $v = '';
            }
            $maria = stripos($v, 'mariadb') !== false;
            if ($maria) {
                $v = preg_replace('/^5\.5\.5-/', '', $v); // the prefix some MariaDB builds report
            }
            if (preg_match('/^(\d+)\.(\d+)\.(\d+)/', $v, $m)) {
                $n = [(int) $m[1], (int) $m[2], (int) $m[3]];
                $ok = $n >= ($maria ? [10, 0, 2] : [5, 7, 5]);
            } else {
                $ok = false;
            }
        }
        return $ok;
    }

    /** One free value, at random, from $candidates that are not keys of $taken; null when every one is taken */
    private static function pickFree(array $candidates, array $taken)
    {
        $free = [];
        foreach ($candidates as $c) {
            if (!isset($taken[$c])) {
                $free[] = $c;
            }
        }
        return $free ? $free[random_int(0, count($free) - 1)] : null;
    }

    /**
     * Reserve a public port for this customer's forward ($portn: Winbox, Api or Web) from the router's port pool, unless one is
     * reserved already (see reservePorts()).
     */
    function checkPort($id, $portn, $router)
    {
        $this->reservePorts($id, $router, [$portn]);
    }

    /**
     * Reserve a public port from the router's port pool for each of this customer's services ($names: Winbox, Api, Web) that has
     * none. One request at a time across every router (a database lock): a port counts as taken whatever router it is on, and a
     * customer's port is looked up by customer and service only, so two requests at once (two customers, or the same one being
     * moved between routers) would otherwise take the same free port, or both add a row for that service. The ports in use in
     * the range are read once under the lock and the set is kept up to date as each service takes one, so the customer fields
     * are not read again for every service. Every free port in the range is tried, not only a few drawn at random; with none
     * left (or the lock not got in time) nothing is reserved, and addNat() reports the missing forward.
     */
    function reservePorts($id, $router, array $names)
    {
        $ports = ORM::for_table('tbl_port_pool')
            ->where('routers', $router)
            ->find_one();
        if (empty($ports)) {
            return;
        }
        // one port, or two separated by a single hyphen (spaces allowed around them); anything else is not read
        if (!preg_match('/^\s*(\d{1,5})\s*(?:-\s*(\d{1,5})\s*)?$/', (string) $ports['range_port'], $range)) {
            return;
        }
        $lo = (int) $range[1];
        $hi = isset($range[2]) && $range[2] !== '' ? (int) $range[2] : $lo;
        if ($lo < 1 || $hi > 65535 || $lo > $hi) {
            return;
        }
        $lock = 'phpnuxbill_vpn_port';
        if (!$this->lockIn($lock)) {
            return;
        }
        try {
            // read under the lock: a port another request has just reserved is seen
            $have = [];
            foreach (ORM::for_table('tbl_customers_fields')->select('field_name')->where('customer_id', $id)->where_in('field_name', $names)->find_array() as $row) {
                $have[$row['field_name']] = true;
            }
            $missing = array_values(array_filter($names, function ($n) use ($have) {
                return !isset($have[$n]);
            }));
            if (!$missing) {
                return;
            }
            // a port is taken when any field holds it, as before (MySQL compares a text value that starts with digits as that
            // number): read once, only those in the range
            $taken = [];
            $rows = ORM::for_table('tbl_customers_fields')
                ->select('field_value')
                ->where_raw("field_value REGEXP '^[[:space:]]*[0-9]'")
                ->find_array();
            foreach ($rows as $row) {
                $n = (int) trim($row['field_value']);
                if ($n >= $lo && $n <= $hi) {
                    $taken[$n] = true;
                }
            }
            foreach ($missing as $portn) {
                $portr = self::pickFree(range($lo, $hi), $taken);
                if ($portr === null) {
                    return; // none left: the others cannot get one either
                }
                $cf = ORM::for_table('tbl_customers_fields')->create();
                $cf->customer_id = $id;
                $cf->field_name = $portn;
                $cf->field_value = $portr;
                $cf->save();
                $taken[$portr] = true; // the next service does not take it
            }
        } finally {
            $this->unlockIn($lock);
        }
    }

    /**
     * A free address from the pool for a customer who has none (null when they have one, or none is left). Called while the
     * address lock is held (reserveIp()). Every address in the range is considered, not only a few drawn at random.
     */
    /**
     * Whether any router of a VPN plan still has a secret or an active session on $ip, or cannot be asked (then it counts as used): an expired hold
     * is let go only once every router has been read and none uses the address.
     */
    private function holdStillUsed($ip, $until = null, array &$cleared = [])
    {
        $names = [];
        // every router a VPN customer was ever sent to (add_customer() records it): one whose VPN plans and recharges have all gone
        // (deleted or moved without their secrets confirmed removed) may still have a secret or session on the address
        foreach (ORM::for_table('tbl_appconfig')->where_like('setting', 'vpn\\_router\\_%')->find_many() as $row) {
            $r = ORM::for_table('tbl_routers')->select('name')->find_one((int) substr((string) $row['setting'], 11));
            if ($r && (string) $r['name'] !== '') {
                $names[(string) $r['name']] = true;
            }
        }
        foreach (ORM::for_table('tbl_plans')->select('routers')->where('type', 'VPN')->where_not_equal('routers', '')->find_array() as $row) {
            $names[(string) $row['routers']] = true;
        }
        // a router whose last VPN plan was moved or deleted may still hold secrets: its recharges keep it asked
        foreach (ORM::for_table('tbl_user_recharges')->distinct()->select('routers')->where('type', 'VPN')->where_not_equal('routers', '')->find_array() as $row) {
            $names[(string) $row['routers']] = true;
        }
        // the caller's time budget, given to each router (connection and every answer): a scan it cuts short is inconclusive,
        // and the address counts as used (the hold is kept), so it is let go only once every router has said it is unused
        $left = function () use ($until) {
            return $until === null ? null : $until - microtime(true);
        };
        foreach (array_keys($names) as $name) {
            if ($left() !== null && $left() < 1) {
                return true;
            }
            try {
                $m = $this->info($name);
                if (!$m) {
                    return true; // the router cannot be read: counted as using the address
                }
                // the router's endpoint as it is now (its id, address and login): a clean result is for the device found there
                $rev = substr(sha1((int) $m['id'] . '|' . (string) $m['ip_address'] . '|' . (string) $m['username']), 0, 16);
                if (isset($cleared[$name]) && $cleared[$name] === $rev) {
                    continue; // found clean by an earlier scan of this hold (cut short by its time budget), at this same endpoint
                }
                if ($left() === null) {
                    $client = $this->getClient($m['ip_address'], $m['username'], $m['password']);
                } else {
                    $secs = max(1, (int) floor($left()));
                    [$host, $port] = RouterAddress::split($m['ip_address']);
                    $client = RouterApi::deviceClient($host, $m['username'], $m['password'], $port, $secs, $secs);
                }
                $req = new RouterOS\Request('/ppp/secret/print');
                $req->setArgument('.proplist', '.id');
                $req->setQuery(RouterOS\Query::where('remote-address', $ip));
                $res = $client->sendSync($req);
                if (RouterApi::error($res) !== null || !empty(self::prop($res, '.id'))) {
                    return true;
                }
                if ($left() !== null && $left() <= 0) {
                    return true; // out of time before the sessions were asked
                }
                // a session still connected with the address (its secret was changed, the session was not ended) uses it too
                $act = new RouterOS\Request('/ppp/active/print');
                $act->setArgument('.proplist', '.id');
                $act->setQuery(RouterOS\Query::where('address', $ip));
                $res = $client->sendSync($act);
                if (RouterApi::error($res) !== null || !empty(self::prop($res, '.id'))) {
                    return true;
                }
                $cleared[$name] = $rev;
            } catch (Throwable $e) {
                return true;
            }
        }
        return false;
    }

    /**
     * Expired address holds: each is asked of the routers (no lock held), then let go only if no router uses the address and the
     * hold still has the value it had when the check began (an edit that held it again meanwhile is kept); a used one is
     * extended by ten minutes the same way.
     */
    /** The due address holds looked at (recheckHolds()), for the cron: an address held after a manual change is let go in time */
    public static function reconcileHolds()
    {
        (new self())->recheckHolds();
    }

    private function recheckHolds()
    {
        if (self::isDemo()) {
            return; // the demo stage never reaches a saved router, here neither (the scan builds its clients itself)
        }
        // bounded: the due holds that have waited longest first, at most 50 and about 20 seconds of router questions per call (each
        // can take the routers' timeouts). A hold checked moves on (extended, or gone), so the next call reaches the ones after it
        $until = microtime(true) + 20;
        $due = ORM::for_table('tbl_appconfig')->where_like('setting', 'vpn_held\\_%')
            ->where_raw('CAST(value AS UNSIGNED) <= ?', [time()])->order_by_expr('CAST(value AS UNSIGNED) ASC')->limit(50)->find_many();
        foreach ($due as $held) {
            if (microtime(true) >= $until) {
                break;
            }
            $seen = (string) $held['value'];
            if ((int) $seen > time()) {
                continue;
            }
            $key = (string) $held['setting'];
            $heldIp = substr($key, 9);
            // the routers an earlier scan of this hold found clean before its time ran out (each with the endpoint it was read at):
            // kept across extensions, so a scan longer than one call's budget goes on from where it stopped instead of starting at
            // the first router every time. Only progress of the hold's current generation (holdAddress()) counts
            $scanKey = 'vpn_heldscan_' . $heldIp;
            $genKey = 'vpn_heldgen_' . $heldIp;
            $genRow = ORM::for_table('tbl_appconfig')->where('setting', $genKey)->find_one();
            $gen = $genRow ? (string) $genRow['value'] : '';
            $scanRow = ORM::for_table('tbl_appconfig')->where('setting', $scanKey)->find_one();
            $scanSeen = $scanRow ? (string) $scanRow['value'] : null;
            $cleared = [];
            $progress = $scanSeen !== null ? json_decode($scanSeen, true) : null;
            if (is_array($progress) && isset($progress['g'], $progress['d']) && (string) $progress['g'] === $gen && is_array($progress['d'])) {
                foreach ($progress['d'] as $n => $rev) {
                    $cleared[(string) $n] = (string) $rev;
                }
            }
            $before = $cleared;
            try {
                $used = $this->holdStillUsed($heldIp, $until, $cleared);
            } catch (Throwable $e) {
                $used = true;
            }
            // whether the hold is still the one scanned: neither held again (a new generation) nor changed meanwhile
            $sameGen = function () use ($genKey, $gen) {
                $g = ORM::for_table('tbl_appconfig')->where('setting', $genKey)->find_one();
                return ($g ? (string) $g['value'] : '') === $gen;
            };
            if ($used) {
                ORM::raw_execute('UPDATE tbl_appconfig SET value = ? WHERE setting = ? AND value = ?', [(string) (time() + 600), $key, $seen]);
                $extended = ORM::get_last_statement()->rowCount() > 0;
                if ($extended && $cleared !== $before) {
                    try {
                        // saved only while the generation scanned is still the hold's: an older scan never publishes progress
                        // after a renewed hold replaced it (and, tagged with its generation, is never read for the new one)
                        if ($sameGen()) {
                            $value = json_encode(['g' => $gen, 'd' => $cleared]);
                            if ($scanSeen === null) {
                                $scanRow = ORM::for_table('tbl_appconfig')->create();
                                $scanRow->setting = $scanKey;
                                $scanRow->value = $value;
                                $scanRow->save();
                            } else {
                                ORM::raw_execute('UPDATE tbl_appconfig SET value = ? WHERE setting = ? AND value = ?', [$value, $scanKey, $scanSeen]);
                            }
                        }
                    } catch (Throwable $e) {
                        // progress not kept: the next scan only starts over
                    }
                }
            } else {
                ORM::raw_execute('DELETE FROM tbl_appconfig WHERE setting = ? AND value = ?', [$key, $seen]);
                if (ORM::get_last_statement()->rowCount() > 0 && $sameGen()) {
                    // this generation's hold is gone: its progress (only the row read, never one saved for a newer generation) and
                    // its generation go too
                    if ($scanSeen !== null) {
                        ORM::raw_execute('DELETE FROM tbl_appconfig WHERE setting = ? AND value = ?', [$scanKey, $scanSeen]);
                    }
                    ORM::raw_execute('DELETE FROM tbl_appconfig WHERE setting = ? AND value = ?', [$genKey, $gen]);
                }
            }
        }
    }

    function checkIpAddr($pname, $id)
    {
        $c = ORM::for_table('tbl_customers')->find_one($id);
        if (!empty($c['pppoe_ip'])) {
            return null;
        }
        $ipp = ORM::for_table('tbl_pool')
            ->where('pool_name', $pname)
            ->find_one();
        $ip_r = explode('-', (string) ($ipp ? $ipp['range_ip'] : ''));
        if (count($ip_r) !== 2 || !filter_var(trim($ip_r[0]), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !filter_var(trim($ip_r[1]), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        // every address from the start to the end of the range, across the last part's boundaries too (10.0.0.250-10.0.1.5),
        // and never one outside it; written the other way round, the range is read from the lower to the higher address
        // unsigned values (on 32-bit PHP ip2long() gives a negative one above 127.255.255.255)
        $a = self::ipUnsigned(trim($ip_r[0]));
        $b = self::ipUnsigned(trim($ip_r[1]));
        $from = min($a, $b);
        $to = max($a, $b);
        $taken = [];
        foreach (ORM::for_table('tbl_customers')->select('pppoe_ip')->where_not_equal('pppoe_ip', '')->find_array() as $row) {
            $taken[trim((string) $row['pppoe_ip'])] = true;
        }
        // an address an admin has just moved a customer off stays taken until the router's secret has let go of it
        foreach (ORM::for_table('tbl_appconfig')->where_like('setting', 'vpn_held\\_%')->find_many() as $held) {
            $heldIp = substr((string) $held['setting'], 9);
            // held, expired or not: no router is asked here (this runs under the global address lock); expired ones are looked at
            // by recheckHolds() before the lock is taken, and an address not yet confirmed free stays taken
            $taken[$heldIp] = true;
        }
        // the whole range is walked, from a random address and wrapping, until a free one is found (no cap on the range's size)
        $size = $to - $from + 1;
        $start = random_int(0, (int) min($size - 1, PHP_INT_MAX));
        for ($i = 0; $i < $size; $i++) {
            $off = $start + $i;
            if ($off >= $size) {
                $off -= $size;
            }
            $ipStr = self::unsignedToIp($from + $off);
            if (!isset($taken[$ipStr])) {
                return $ipStr;
            }
        }
        return null;

    }

    /** An IPv4 address as an unsigned number (an int on 64-bit PHP, a float above 2^31 on 32-bit) */
    private static function ipUnsigned($ip)
    {
        $n = ip2long($ip);
        return $n < 0 ? $n + 4294967296 : $n;
    }

    private static function unsignedToIp($n)
    {
        if (PHP_INT_SIZE === 4 && $n >= 2147483648) {
            $n -= 4294967296;
        }
        return long2ip((int) $n);
    }
}
