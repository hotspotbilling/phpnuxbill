<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * This is Core, don't modification except you want to contribute
 * better create new plugin
 **/

class Radius
{
    // while customers are moved between accounts (RadiusAccount::move()): the routers that gave no reply to a disconnect, which are not
    // waited for again in this request; null: every disconnect is sent
    public static $silent = null;

    // set by customerUpsert() when it wrote the configured credential back over a deactivation placeholder (see undoReactivation)
    private $reactivated = false;

    // set while sync_customer() re-sends the active recharge: the same period, so its usage records (radacct) are kept and the
    // counters go on from what was used, instead of starting the allowance again
    private $keepUsage = false;

    // with $keepUsage: when the recharge's period started, in the RADIUS database's own time (read once, so the usage counted and the
    // records kept are the same ones). Only the usage records from then on are the period's: older ones (a renewal whose write
    // failed did not clear them) are left out of the counters and removed. Measured back from the database's own clock, so a time
    // zone of PHP's that differs from the database's does not move the boundary
    private $periodStart = null;

    // show Description
    function description()
    {
        return [
            'title' => 'Radius',
            'description' => 'Radius system with Mysql/Mariadb as database',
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
        $p = ORM::for_table('tbl_plans')
            ->where('id', $plan['id'])
            ->findOne();

        $date_only = date("Y-m-d");
        if ($p['validity_unit'] == 'Period') {
            // if customer has attribute Expired Date use it
            $day_exp = User::getAttribute("Expired Date", $customer['id']);
            if (!$day_exp) {
                // if customer no attribute Expired Date use plan expired date
                $day_exp = 20;
                if ($p['prepaid'] == 'no') {
                    $day_exp = $p['expired_date'];
                }
                if (empty($day_exp)) {
                    $day_exp = 20;
                }
            }
        }

        if ($p['validity_unit'] == 'Months') {
            $date_exp = date("Y-m-d", strtotime('+' . $p['validity'] . ' month'));
            $time = date("H:i:s");
        } else if ($p['validity_unit'] == 'Period') {
            $current_date = new DateTime($date_only);
            $exp_date = clone $current_date;
            $exp_date->modify('first day of next month');
            $exp_date->setDate($exp_date->format('Y'), $exp_date->format('m'), $day_exp);

            $min_days = 7 * $p['validity'];
            $max_days = 35 * $p['validity'];

            $days_until_exp = $exp_date->diff($current_date)->days;

            // If less than min_days away, move to the next period
            while ($days_until_exp < $min_days) {
                $exp_date->modify('+1 month');
                $days_until_exp = $exp_date->diff($current_date)->days;
            }

            // If more than max_days away, move to the previous period
            while ($days_until_exp > $max_days) {
                $exp_date->modify('-1 month');
                $days_until_exp = $exp_date->diff($current_date)->days;
            }

            // Final check to ensure we're not less than min_days or in the past
            if ($days_until_exp < $min_days || $exp_date <= $current_date) {
                $exp_date->modify('+1 month');
            }

            // Adjust for multiple periods
            if ($p['validity'] > 1) {
                $exp_date->modify('+' . ($p['validity'] - 1) . ' months');
            }

            $date_exp = $exp_date->format('Y-m-d');
            $time = "23:59:59";
        } else if ($p['validity_unit'] == 'Days') {
            $datetime = explode(' ', date("Y-m-d H:i:s", strtotime('+' . $p['validity'] . ' day')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        } else if ($p['validity_unit'] == 'Hrs') {
            $datetime = explode(' ', date("Y-m-d H:i:s", strtotime('+' . $p['validity'] . ' hour')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        } else if ($p['validity_unit'] == 'Mins') {
            $datetime = explode(' ', date("Y-m-d H:i:s", strtotime('+' . $p['validity'] . ' minute')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        }

        if ($p && !$this->customerAddPlan($customer, $plan, Package::dispatchExpiry($plan['id']) ?? $date_exp . ' ' . $time)) {
            throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $customer['username']);
        }
    }

    function sync_customer($customer, $plan)
    {
        // the cron's expiry takes this per-customer lock (a voucher's recharge: customer 0) from its re-read to marking the recharge
        // off: held here from the recharge check to the last write, so an expiry cannot fall in between and then be undone by this
        // sync. Taken only where the database keeps the locks a connection already holds (as MikrotikStatic)
        $lock = null;
        if ((class_exists('MikrotikVpn') || DeviceLoader::load('MikrotikVpn')) && MikrotikVpn::nestedLocks()) {
            $lock = 'phpnuxbill_exp_c_' . (int) ($customer['id'] ?? 0);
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
            $this->syncLocked($customer, $plan);
        } finally {
            if ($lock !== null) {
                try {
                    ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($lock) . ')');
                } catch (Throwable $e) {
                }
            }
        }
    }

    private function syncLocked($customer, $plan)
    {
        // the expiry of this plan's active recharge (another active plan of the same username has its own); any active one
        // of the username when this plan has none
        // this customer's own rows only: a voucher recharge (customer 0) may share the username, and its expiry is not this
        // customer's to be given (a voucher customer, Package::voucherCustomer(), has id 0 and so reads exactly those). The latest
        // expiry first, so an expired row the cron has not switched off yet does not hide a live one
        $t = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])->where('status', 'on')
            ->where('customer_id', (int) ($customer['id'] ?? 0))
            // a recharge whose delete did not finish taking the access off (rm_pending_) gives no expiry
            ->where_raw("NOT EXISTS (SELECT 1 FROM tbl_appconfig a WHERE a.setting = CONCAT('rm_pending_', tbl_user_recharges.id))")
            ->order_by_desc('expiration')->order_by_desc('time')->findOne();
        if (!$t) {
            // only an active recharge of the requested plan is sent: another plan's expiry must not be provisioned under this one
            throw new Exception(Lang::T('The customer has no active recharge of this plan: nothing was sent.'), 409); // 409: replaced meanwhile
        }
        // expired since the caller checked it (the boundary counts as expired): nothing is disconnected, cleared or written
        if (strtotime($t['expiration'] . ' ' . $t['time']) <= time()) {
            throw new Exception(Lang::T('The customer has no active recharge of this plan: nothing was sent.'), 409);
        }
        $date_exp = $t['expiration'];
        $time = $t['time'];
        $this->keepUsage = true;
        $start = strtotime($t['recharged_on'] . ' ' . $t['recharged_time']);
        $this->periodStart = null;
        if ($start !== false && $start <= time()) {
            $st = ORM::get_db('radius')->prepare('SELECT DATE_SUB(NOW(), INTERVAL ? SECOND)');
            $st->execute([time() - $start]);
            $this->periodStart = (string) $st->fetchColumn();
        }
        try {
            $ok = $this->customerAddPlan($customer, $plan, $date_exp . ' ' . $time);
        } finally {
            $this->keepUsage = false;
            $this->periodStart = null;
        }
        if (!$ok) {
            throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $customer['username']);
        }
    }

    function remove_customer($customer, $plan)
    {
        $dial = RadiusAccount::isDial($plan['type']);
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table("tbl_plans")->find_one($plan['plan_expired']);
            if ($p) {
                if (!$this->customerAddPlan($customer, $p, '', $dial)) {
                    throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $customer['username']);
                }
                return;
            }
            // the expired plan was deleted since: there is nothing to move the account to, so it is deactivated, as with no
            // expired plan at all (otherwise the paid plan's access would stay while the recharge is marked off)
        }
        if (RadiusAccount::pending($customer)) {
            $this->removeUnsettled($customer, $plan, $dial);
            return;
        }
        $this->customerDeactivate(RadiusAccount::login($customer, $plan['type']), true);
        if (RadiusAccount::unfinished($customer)) {
            // the login's account may still hold the PPPoE plan: given back before the plan is called ended
            $dial ? $this->restoreLogin($customer) : RadiusAccount::unfinished($customer, false);
        }
    }

    /** remove_customer() for a customer whose PPPoE account (RadiusAccount) is still to be made or given up: the other plan stays */
    private function removeUnsettled($customer, $plan, $dial)
    {
        $main = (string) $customer['username'];
        $other = RadiusAccount::live($customer, !$dial);
        $other = $other && RadiusAccount::device($other) === 'Radius' ? $other : null;
        if (!$dial) {
            $held = $other ? null : $this->heldPlan(RadiusAccount::saved((int) $customer['id']));
            $this->place($customer, $plan, false); // the PPPoE plan leaves the login's account first
            $this->customerDeactivate($main, true);
            RadiusAccount::unfinished($customer, false);
            if ($held && RadiusAccount::name($customer) === '' && !(new self())->customerAddPlan($customer, $held, '', true)) {
                throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $main);
            }
            if ($other && RadiusAccount::name($customer) === '') {
                (new self())->syncLocked($customer, $other); // given up: the login's account is the PPPoE plan's now
            }
            return;
        }
        $had = RadiusAccount::saved((int) $customer['id']) !== '';
        if ($had) {
            $this->giveUpAccount($customer);
        }
        if (!$other) {
            $this->customerDeactivate($main, true);
        } elseif (!$had) {
            (new self())->syncLocked($customer, $other); // the shared account becomes the Hotspot plan's alone
            $own = RadiusAccount::saved((int) $customer['id']);
            if ($own !== '') {
                $this->customerDeactivate($own, true); // (the plan being ended still counted as live, and was moved by that)
            }
        }
    }

    public function change_username($plan, $from, $to)
    {
        if ((string) $from === (string) $to) {
            return; // nothing to move: the marker and the rows are already under that name
        }
        // the accounts of PPPoE usernames (RadiusAccount). Between one and the login nothing is renamed: the login's account may be
        // the Hotspot plan's, so the account is made or given up when the plan is sent next (place())
        $own = RadiusAccount::owner($from);
        $of = $own ?: RadiusAccount::owner($to);
        $c = $of ? ORM::for_table('tbl_customers')->find_one($of) : null;
        if ($c && (string) $c['username'] === (string) ($own ? $to : $from)) {
            return;
        }
        if (!$own && RadiusAccount::on() && RadiusAccount::isDial($plan['type'])) {
            $c = ORM::for_table('tbl_customers')->where('username', $from)->find_one();
            if ($c && RadiusAccount::name($c) === (string) $to) {
                return;
            }
        }
        // never onto a name that is somebody else's: their account's rows would be taken for this customer's (and deleted with it)
        if ($own && $c && (RadiusAccount::taken($c, $to) || ORM::for_table('tbl_customers')->where('username', $to)->where_not_equal('id', $own)->count())) {
            throw new Exception(Lang::T('The PPPoE username is also another customer\'s, so the RADIUS account was not renamed') . ': ' . $to);
        }
        // the deactivation marker belongs to the username: it follows the rename, or a placeholder password would lose it. The new
        // name's marker is written before the rows move, and the old one is removed only once they have moved: a placeholder is
        // never left under either name without one
        // The marker keeps its value (the placeholder it recorded, which customerPassword() compares the row with); a marker the new
        // name already has is left as it is
        $fromMarker = $this->deactivatedMarker($from);
        $moveMarker = $fromMarker !== null;
        $madeToMarker = false;
        // the new name's own marker, when it names another placeholder, is set to the one the moving credential holds: otherwise
        // customerPassword() would not recognise it and write the configured password to an account not fully provisioned
        $toMarker = $moveMarker ? $this->deactivatedMarker($to) : null;
        if ($moveMarker && $toMarker !== $fromMarker) {
            if (!$this->deactivatedMarker($to, true, $fromMarker)) {
                throw new Exception('The deactivation marker for ' . $to . ' could not be saved: ' . $from . ' was not renamed.');
            }
            $madeToMarker = true;
        }
        // the credential rows move in one statement: all of them or none, so a failure never leaves the account split between the two
        // names (the caller's undo, or the pending rename Sync replays, then finds every row under one name)
        try {
            $moved = ORM::raw_execute('UPDATE radcheck SET username = ? WHERE username = ?', [$to, $from], 'radius')
                && ORM::get_last_statement()->rowCount() > 0;
            if (!$moved) {
                // no row moved: with no credential row left under the old name (a replay of a rename already done, or an account
                // with no radcheck rows) it goes on and the group membership still moves; rows still under the old name are a rename
                // that did not happen
                $moved = $this->getTableCustomer()->where_equal('username', $from)->count() === 0;
                if ($moved && $madeToMarker && $toMarker !== null) {
                    // already done before: the new name's own marker is the valid one, put back as it was
                    $this->deactivatedMarker($to, true, $toMarker);
                    $madeToMarker = false;
                }
            }
        } catch (Throwable $e) {
            // the outcome may not be known (the answer lost after the statement ran): the rows as they are now decide, so a marker
            // made for the new name is never removed from credentials that did move
            try {
                $moved = $this->getTableCustomer()->where_equal('username', $from)->count() === 0
                    && $this->getTableCustomer()->where_equal('username', $to)->count() > 0;
            } catch (Throwable $ignored) {
                throw $e; // not known either way: nothing is undone, the caller reports the failure
            }
        }
        if (!$moved) {
            if ($madeToMarker) {
                // nothing moved: the new name's marker goes back to what it was (none, or its own placeholder)
                $toMarker === null ? $this->deactivatedMarker($to, false) : $this->deactivatedMarker($to, true, $toMarker);
            }
            throw new Exception('The RADIUS account ' . $from . ' could not be renamed to ' . $to . '.');
        }
        if ($moveMarker) {
            $this->deactivatedMarker($from, false);
        }
        $c = $this->getTableUserPackage()->where_equal('username', $from)->findMany();
        if ($c) {
            foreach ($c as $u) {
                $u->username = $to;
                $u->save();
            }
        }
        if ($own) {
            ORM::raw_execute('UPDATE radreply SET username = ? WHERE username = ?', [$to, $from], 'radius');
            RadiusAccount::save($own, $to);
            // the session open under the old name is ended, and what it used goes on counting under the new one
            $this->disconnectCustomer($from);
            $before = $this->getTableAcct()->where_equal('username', $to)->count() > 0;
            $this->sessionsTo($from, $to, false);
            if ($before && $c) {
                $this->recount($c); // (records an earlier account of that name left are not this one's use)
            }
        }
    }

    function add_plan($plan)
    {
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
        $rates = explode('/', $rate);

        // cek jika punya burst
        if (!empty(trim($bw['burst']))) {
            $ratos = $rate . ' ' . $bw['burst'];
        } else {
            $ratos = $rates[0] . '/' . $rates[1];
        }

        $this->upsertPackage($plan['id'], 'Ascend-Data-Rate', $this->stringToInteger($rates[1]), ':=');
        $this->upsertPackage($plan['id'], 'Ascend-Xmit-Rate', $this->stringToInteger($rates[1]), ':=');
        $this->upsertPackage($plan['id'], 'Mikrotik-Rate-Limit', $ratos, ':=');
    }

    function stringToInteger($str)
    {
        return str_replace('G', '000000000', str_replace('M', '000000', str_replace('K', '000', $str)));
    }

    function update_plan($old_name, $plan)
    {
        $this->add_plan($plan);
    }

    function remove_plan($plan)
    {
        // Delete Plan
        $this->getTablePackage()->where_equal('plan_id', $plan['id'])->delete_many();
        // Reset User Plan
        $c = $this->getTableUserPackage()->where_equal('groupname', "plan_" . $plan['id'])->findMany();
        if ($c) {
            foreach ($c as $u) {
                $u->groupname = '';
                $u->save();
            }
        }
    }

    function online_customer($customer, $router_name) {}

    function connect_customer($customer, $ip, $mac_address, $router_name) {}

    function disconnect_customer($customer, $router_name)
    {
        $this->disconnectCustomer($customer['username']);
        $own = RadiusAccount::saved((int) ($customer['id'] ?? 0));
        if ($own !== '') {
            $this->disconnectCustomer($own);
        }
    }

    public function getTableNas()
    {
        return ORM::for_table('nas', 'radius');
    }
    public function getTableAcct()
    {
        return ORM::for_table('radacct', 'radius');
    }
    public function getTableCustomer()
    {
        return ORM::for_table('radcheck', 'radius');
    }

    public function getTableCustomerAttr()
    {
        return ORM::for_table('radreply', 'radius');
    }

    public function getTablePackage()
    {
        return ORM::for_table('radgroupreply', 'radius');
    }

    public function getTableUserPackage()
    {
        return ORM::for_table('radusergroup', 'radius');
    }

    public function nasAdd($name, $ip, $ports, $secret, $routers = "", $description = "", $type = 'other', $server = null, $community = null)
    {
        $n = $this->getTableNas()->create();
        $n->nasname = $ip;
        $n->shortname = $name;
        $n->type = $type;
        $n->ports = $ports;
        $n->secret = $secret;
        $n->description = $description;
        $n->server = $server;
        $n->community = $community;
        $n->routers = $routers;
        $n->save();
        return $n->id();
    }

    public function nasUpdate($id, $name, $ip, $ports, $secret, $routers = "", $description = "", $type = 'other', $server = null, $community = null)
    {
        $n = $this->getTableNas()->find_one($id);
        if (empty($n)) {
            return false;
        }
        $n->nasname = $ip;
        $n->shortname = $name;
        $n->type = $type;
        $n->ports = $ports;
        $n->secret = $secret;
        $n->description = $description;
        $n->server = $server;
        $n->community = $community;
        $n->routers = $routers;
        return $n->save();
    }

    public function customerDeactivate($username, $radiusDisconnect = true)
    { {
            global $radius_pass;
            $r = $this->getTableCustomer()->where_equal('username', $username)->whereEqual('attribute', 'Cleartext-Password')->findOne();
            if ($r) {
                // no need to delete, because it will make ID got higher
                // we just change the password
                // the marker first: a placeholder is never left without one (a renewal tells a deactivated account by it)
                // the marker as it was (its value, or null when there was none): put back exactly if the password is not replaced
                $priorMarker = $this->deactivatedMarker($username);
                // the marker records the very placeholder written, so it is told apart from a real password of the same form
                $placeholder = md5(time() . $username . $radius_pass);
                if (!$this->deactivatedMarker($username, true, $placeholder)) {
                    throw new Exception('The deactivation marker for ' . $username . ' could not be saved: the account was not deactivated.');
                }
                $r->value = $placeholder;
                try {
                    $savedOk = $r->save() !== false;
                } catch (Throwable $saveErr) {
                    // the outcome is not known: the row as it is now decides whether the placeholder went in
                    $savedOk = false;
                    try {
                        $now = $this->getTableCustomer()->where_equal('username', $username)->whereEqual('attribute', 'Cleartext-Password')->findOne();
                        $savedOk = $now && (string) $now['value'] === (string) $placeholder;
                    } catch (Throwable $ignored) {
                        // cannot be read: the new marker is kept (a placeholder may be there; a marker on a live row is the lesser harm)
                        throw $saveErr;
                    }
                }
                if (!$savedOk) {
                    if ($priorMarker === null) {
                        // the password is unchanged: the marker this attempt made is removed
                        $this->deactivatedMarker($username, false);
                    } else {
                        // one set before goes back to the value it had (the row may still hold that earlier placeholder, which
                        // customerPassword() tells apart by it). Not put back: the marker is set to the older form ('1'), under
                        // which any 32-character hex value that is not the configured credential counts as a placeholder, so the
                        // earlier placeholder still in the row is never taken for a live password
                        if (!$this->deactivatedMarker($username, true, $priorMarker) && !$this->deactivatedMarker($username, true, '1')) {
                            _log('RADIUS deactivation marker of ' . $username . ' could not be put back: check the account', 'Error');
                        }
                    }
                    throw new Exception('The password of ' . $username . ' could not be replaced: the account was not deactivated.');
                }
                if ($radiusDisconnect)
                    return $this->disconnectCustomer($username);
            } elseif ($radiusDisconnect) {
                // no credential row to replace: a session that is still open is ended all the same, so a recharge marked off by the
                // caller does not leave it connected
                return $this->disconnectCustomer($username);
            }
        }
        return '';
    }

    /**
     * The deactivation marker of an account (tbl_appconfig): set when customerDeactivate() replaced the password, cleared when the
     * configured one is written back. $set true sets it, false clears it, null reads it (the value, or null when absent). The value is
     * the placeholder written ($value), or '1' for a marker of an older version that did not record it.
     */
    private function deactivatedMarker($username, $set = null, $value = null)
    {
        $key = 'radius_deactivated_' . md5((string) $username);
        $row = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
        if ($set === null) {
            return $row ? (string) $row['value'] : null;
        }
        if ($set && (!$row || ($value !== null && (string) $row['value'] !== (string) $value))) {
            if (!$row) {
                $row = ORM::for_table('tbl_appconfig')->create();
                $row->setting = $key;
            }
            $row->value = $value !== null ? (string) $value : '1';
            return $row->save() !== false;
        } elseif (!$set && $row) {
            $row->delete();
        }
        return $set ? true : null;
    }

    public function customerDelete($username)
    {
        // the marker goes only once the credential rows are gone: kept while a placeholder may still be there, and removed after,
        // so a later account under the same username does not inherit it
        if ($this->getTableCustomer()->where_equal('username', $username)->delete_many() !== false) {
            $this->deactivatedMarker($username, false);
        }
        $this->getTableUserPackage()->where_equal('username', $username)->delete_many();
        $this->getTableCustomerAttr()->where_equal('username', $username)->delete_many();
    }

    /**
     * Before $plan is written: brings the customer's PPPoE account (RadiusAccount) where it belongs. 'new': the PPPoE plan being
     * written now gets one for the first time, 'named': it gets one under another name, '': nothing more to do (settle()).
     */
    private function place($customer, $plan, $dial)
    {
        if (!RadiusAccount::pending($customer)) {
            return '';
        }
        $main = (string) $customer['username'];
        $want = RadiusAccount::name($customer);
        $had = RadiusAccount::saved((int) $customer['id']) !== '';
        $left = RadiusAccount::unfinished($customer); // the login's account is still to be given back (settle())
        if ($had && $want !== '' && !$dial && !(($live = RadiusAccount::live($customer, true)) && RadiusAccount::device($live) === 'Radius')) {
            // no PPPoE plan runs that would be written under the new name: the account (ended, or on the plan for expired customers) moves
            $this->change_username($plan, RadiusAccount::saved((int) $customer['id']), $want);
            return '';
        }
        if ($had) {
            $this->giveUpAccount($customer, $want);
        }
        if ($want === '') {
            return '';
        }
        if ($dial) {
            if (!$had) {
                // what the PPPoE connection used so far goes with it, so it no longer counts against the Hotspot plan
                $this->disconnectCustomer($main);
                DataUsage::beforeClear($main, 'radacct');
                $this->sessionsTo($main, $want, true);
            }
            return $had && !$left ? 'named' : 'new';
        }
        // the Hotspot plan is about to be written to the account a live PPPoE plan is still in: that one moves out first, or nothing
        // is written (it would take the PPPoE plan's access away)
        $other = RadiusAccount::live($customer, true);
        if ($other && RadiusAccount::device($other) === 'Radius') {
            try {
                (new self())->syncLocked($customer, $other);
            } catch (Throwable $e) {
                if ($e->getCode() !== 409) { // (409: it has ended meanwhile, and there is nothing to move)
                    throw new Exception(Lang::T('The PPPoE plan could not be moved to its own RADIUS account, so nothing was changed') . ': ' . $e->getMessage(), 0, $e);
                }
            }
        }
        return '';
    }

    /**
     * After a plan was written to its account. $placed (place()): the PPPoE plan's own account is recorded, and when it is a new
     * one the login's is given back to the Hotspot plan. A giving back that failed before is done again when either plan is sent.
     */
    private function settle($customer, $login, $placed, $dial)
    {
        try {
            if ($placed === '') {
                if (RadiusAccount::unfinished($customer)) {
                    if ($dial) {
                        $this->restoreLogin($customer);
                    } else {
                        $this->recount($customer); // the Hotspot plan was just written there
                        RadiusAccount::unfinished($customer, false);
                    }
                }
                return;
            }
            if ($placed === 'new') {
                RadiusAccount::unfinished($customer, true); // until restoreLogin() is through
            }
            RadiusAccount::save((int) $customer['id'], $login);
            $placed === 'new' ? $this->restoreLogin($customer) : $this->recount($customer);
        } catch (Throwable $e) {
            _log('The PPPoE plan of ' . $customer['username'] . ' has its own RADIUS account (' . $login . '), but the move is not finished: ' . $e->getMessage(), 'Error');
        }
    }

    /** The login's account, which held the PPPoE plan, is the Hotspot plan's alone, or signs nobody in. Throws when it fails */
    public function restoreLogin($customer)
    {
        $main = (string) $customer['username'];
        $hotspot = RadiusAccount::live($customer, false);
        if ($hotspot) {
            if (RadiusAccount::device($hotspot) === 'Radius') {
                (new self())->syncLocked($customer, $hotspot);
            }
        } elseif ($this->deactivatedMarker($main) === null && !$this->onHotspotPlan($main)) {
            $this->customerDeactivate($main, true);
        }
        $this->recount($customer);
        RadiusAccount::unfinished($customer, false);
    }

    /**
     * An account is never written over another customer's: a PPPoE username that has its own account, and was then given to someone as
     * their login, goes back to its customer's login first
     */
    private function freeAccount($customer, $login)
    {
        $holder = RadiusAccount::owner($login);
        if (!$holder || $holder === (int) ($customer['id'] ?? 0) || !ORM::for_table('tbl_customers')->where('id', $holder)->count()) {
            return;
        }
        $err = RadiusAccount::move($holder);
        if ($err !== '' || RadiusAccount::owner($login) === $holder) {
            throw new Exception(Lang::T('This username is another customer\'s PPPoE username in RADIUS, so nothing was changed') . ': ' . $login . ($err !== '' ? ' (' . $err . ')' : ''));
        }
    }

    /** The plan an account that can sign in is on, null when there is none: with no live recharge, that is the plan for expired customers */
    public function heldPlan($username)
    {
        if ((string) $username === '' || $this->deactivatedMarker($username) !== null) {
            return null;
        }
        $g = $this->getTableUserPackage()->where_equal('username', $username)->where_like('groupname', 'plan\\_%')->find_one();
        return $g ? (ORM::for_table('tbl_plans')->find_one((int) substr($g['groupname'], 5)) ?: null) : null;
    }

    /** Whether an account is in a Hotspot plan's group with no live recharge: that is the plan for expired customers, which stays */
    private function onHotspotPlan($username)
    {
        foreach ($this->getTableUserPackage()->where_equal('username', $username)->where_like('groupname', 'plan\\_%')->find_array() as $g) {
            $p = ORM::for_table('tbl_plans')->find_one((int) substr($g['groupname'], 5));
            if ($p && !RadiusAccount::isDial($p['type'])) {
                return true;
            }
        }
        return false;
    }

    /** Deletes the customer's own PPPoE account; its sessions go to the account that takes over ($to, or the login's) */
    public function giveUpAccount($customer, $to = '')
    {
        $own = RadiusAccount::saved((int) $customer['id']);
        if ($own === '') {
            return;
        }
        $this->disconnectCustomer($own);
        DataUsage::beforeClear((string) $customer['username'], 'radacct');
        $this->sessionsTo($own, $to !== '' ? $to : (string) $customer['username'], false);
        $this->customerDelete($own);
        RadiusAccount::forget((int) $customer['id']);
        $this->recount($customer);
    }

    /** The accounting of one account goes on under another; $dialled: only its PPPoE sessions */
    private function sessionsTo($from, $to, $dialled)
    {
        ORM::raw_execute('UPDATE radacct SET username = ? WHERE username = ?' . ($dialled ? " AND (framedprotocol = 'PPP' OR servicetype LIKE 'Framed%')" : ''), [$to, $from], 'radius');
    }

    /** The Fair Usage Policy goes on from what each account's sessions hold now, so sessions that changed account are not counted twice */
    private function recount($customer)
    {
        foreach (ORM::for_table('tbl_user_recharges')->where('customer_id', (int) $customer['id'])->where('status', 'on')->find_many() as $r) {
            $row = $this->getTableAcct()->where_equal('username', RadiusAccount::now($customer, $r['type']))
                ->select_expr('COALESCE(SUM(acctinputoctets + acctoutputoctets), 0)', 'b')->find_one();
            ORM::raw_execute("UPDATE tbl_fup f JOIN tbl_plans p ON p.id = f.plan_id SET f.last_raw = ? WHERE f.recharge_id = ? AND p.device = 'Radius'",
                [(int) ($row['b'] ?? 0), (int) $r['id']]);
        }
    }

    /**
     * When add a plan to Customer, use this. $dial: whether it is written for the customer's PPPoE connection (the plan's type says,
     * unless it is the plan an expired PPPoE customer is moved to)
     */
    public function customerAddPlan($customer, $plan, $expired = '', $dial = null)
    {
        $this->reactivated = false;
        $dial = $dial ?? RadiusAccount::isDial($plan['type']);
        $login = RadiusAccount::login($customer, $dial ? 'PPPOE' : 'Hotspot');
        try {
            return $this->customerAddPlanRun($customer, $plan, $expired, $dial, $login);
        } catch (Throwable $e) {
            // a write that threw after the credential was restored over a placeholder: deactivated again, as for a refused one
            $this->undoReactivation($login);
            throw $e;
        }
    }

    private function customerAddPlanRun($customer, $plan, $expired, $dial, $login)
    {
        global $config;
        // the bandwidth is checked before anything is written: a malformed burst leaves the account exactly as it was
        $rate = $this->bandwidthRate($customer, $plan);
        if ($rate === false) {
            return false;
        }
        // the data limit too (a plugin may add to it, customer_data_limit): a lookup that fails throws here, before anything is written
        $datalimit = null;
        if ($plan['type'] == 'Hotspot' && $plan['typebp'] == "Limited" && in_array($plan['limit_type'], ['Data_Limit', 'Both_Limit'], true)) {
            $datalimit = ($plan['data_unit'] == 'GB') ? $plan['data_limit'] . "000000000" : $plan['data_limit'] . "000000";
            $datalimit = customer_data_limit($datalimit, $customer, $plan, 'Radius');
        }
        $this->freeAccount($customer, $login);
        $placed = $this->place($customer, $plan, $dial);
        // a sync keeps the usage records: Max-All-Session is counted against all of the session time in them, so the time already
        // spent online is added to the time left, or the account would be cut off before it expires (read before anything is written)
        $usedTime = 0;
        if ($this->keepUsage && $expired != '') {
            // an open session counts up to now, not to its last update: the disconnect below ends it, and its Stop record then
            // writes the whole time, which the counter reads at the next sign-in
            $q = $this->getTableAcct()->where_equal('username', $login)->select_expr(
                'COALESCE(SUM(CASE WHEN acctstoptime IS NULL THEN GREATEST(COALESCE(acctsessiontime, 0), TIMESTAMPDIFF(SECOND, acctstarttime, NOW())) ELSE acctsessiontime END), 0)',
                'used'
            );
            if ($this->periodStart !== null) {
                $q->where_raw('acctstarttime >= ?', [$this->periodStart]); // this period's only
            }
            $row = $q->find_one();
            $usedTime = $row ? (int) $row['used'] : 0;
        }
        if ($this->customerUpsert($customer, $plan, $login)) {
            // the plan's group and the expiry are what the account is provisioned by: a refused write of either is reported (false)
            $saved = true;
            // a Fair Usage Policy group (fup_*, Fup) is not the plan's: the plan starts at its own speed, and the cron gives the step
            // back if this period has reached one
            $this->getTableUserPackage()->where_equal('username', $login)->where_like('groupname', 'fup\\_%')->delete_many();
            $p = $this->getTableUserPackage()->where_equal('username', $login)->findOne();
            if ($p) {
                // if exists
                // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                //$this->delAtribute($login, 'Session-Timeout', 3600); // 3600 = 1 hour
                $this->delAtribute($this->getTableCustomer(), 'Max-All-Session', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'Max-Data', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'Mikrotik-Rate-Limit', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'WISPr-Session-Terminate-Time', 'username', $login);
                $p->groupname = "plan_" . $plan['id'];
                $saved = $p->save() !== false && $saved;
            } else {
                $p = $this->getTableUserPackage()->create();
                $p->username = $login;
                $p->groupname = "plan_" . $plan['id'];
                $p->priority = 1;
                $saved = $p->save() !== false && $saved;
            }


            $saved = $this->addBandwidth($customer, $plan, $rate, $login) && $saved;

            if ($plan['type'] == 'Hotspot' && $plan['typebp'] == "Limited") {
                if ($plan['limit_type'] == "Time_Limit") {
                    if ($plan['time_unit'] == 'Hrs')
                        $timelimit = $plan['time_limit'] * 60 * 60;
                    else
                        $timelimit = $plan['time_limit'] * 60;
                    // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                    //$this->upsertCustomer($login, 'Session-Timeout', 3600); // 3600 = 1 hour
                    $saved = $this->upsertCustomer($login, 'Max-All-Session', $timelimit) && $saved;
                } else if ($plan['limit_type'] == "Data_Limit") {
                    $saved = $this->upsertCustomer($login, 'Max-Data', $datalimit) && $saved;
                } else if ($plan['limit_type'] == "Both_Limit") {
                    if ($plan['time_unit'] == 'Hrs')
                        $timelimit = $plan['time_limit'] * 60 * 60;
                    else
                        $timelimit = $plan['time_limit'] * 60;
                    // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                    //$this->upsertCustomer($login, 'Session-Timeout', 3600); // 3600 = 1 hour
                    $saved = $this->upsertCustomer($login, 'Max-All-Session', $timelimit) && $saved;
                    // Mikrotik Spesific
                    $saved = $this->upsertCustomer($login, 'Max-Data', $datalimit) && $saved;
                }
            } else {
                // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                //$this->delAtribute($login, 'Session-Timeout', 3600); // 3600 = 1 hour
                $this->delAtribute($this->getTableCustomer(), 'Max-All-Session', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'Max-Data', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'Mikrotik-Rate-Limit', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'WISPr-Session-Terminate-Time', 'username', $login);
            }

            // expired user
            if ($expired != '') {
                //extend session time only if the plan are the same
                // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                //$this->upsertCustomer($login, 'Session-Timeout', 3600); // 3600 = 1 hour
                $saved = $this->upsertCustomer($login, 'Max-All-Session', strtotime($expired) - time() + $usedTime) && $saved;
                $saved = $this->upsertCustomer($login, 'Expiration', date('d M Y H:i:s', strtotime($expired))) && $saved;

                // Mikrotik Spesific
                $saved = $this->upsertCustomer(
                    $login,
                    'WISPr-Session-Terminate-Time',
                    date('Y-m-d', strtotime($expired)) . 'T' . date('H:i:s', strtotime($expired)) . Timezone::getTimeOffset($config['timezone'])
                ) && $saved;
            } else {
                $this->delAtribute($this->getTableCustomer(), 'Max-All-Session', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'Expiration', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'Mikrotik-Rate-Limit', 'username', $login);
                $this->delAtribute($this->getTableCustomer(), 'WISPr-Session-Terminate-Time', 'username', $login);
            }

            if ($plan['type'] == 'PPPOE') {
                if (!empty($customer['pppoe_ip']) && $expired != '') {
                    $saved = $this->upsertCustomerAttr($login, 'Framed-Pool', $plan['pool'], ':=') && $saved;
                    $saved = $this->upsertCustomerAttr($login, 'Framed-IP-Address', $customer['pppoe_ip'], ':=') && $saved;
                    $saved = $this->upsertCustomerAttr($login, 'Framed-IP-Netmask', '255.255.255.0', ':=') && $saved;
                } else {
                    $saved = $this->upsertCustomerAttr($login, 'Framed-Pool', $plan['pool'], ':=') && $saved;
                }
            }
            if ($saved) {
                $this->reactivated = false; // fully provisioned: a later throw (the disconnect) is no reason to deactivate it
                // only once every write is in: the session is ended so the customer signs in again under the new plan, and the
                // accounting (what time and data limits are counted against) starts afresh for a new period. A sync of the same
                // period keeps it, so what was used still counts. A failed write keeps both: the operation is retried (Sync), and
                // the usage recorded so far is not lost to it
                $this->disconnectCustomer($login);
                DataUsage::beforeClear($customer['username'], 'radacct'); // (its totals are kept: DataUsage)
                if (!$this->keepUsage) {
                    $this->getTableAcct()->where_equal('username', $login)->delete_many();
                } elseif ($this->periodStart !== null) {
                    // a sync: what came before this period goes (a renewal whose write failed left it), so the renewed allowance
                    // is not counted against the last period's usage. The same boundary as the time counted above
                    $this->getTableAcct()->where_equal('username', $login)
                        ->where_raw('acctstarttime < ?', [$this->periodStart])->delete_many();
                }
                $this->settle($customer, $login, $placed, $dial);
            } else {
                $this->undoReactivation($login);
            }
            return $saved;
        }
        $this->undoReactivation($login);
        return false;
    }

    /**
     * An activation that did not finish: when customerUpsert() wrote the configured credential back over a deactivation
     * placeholder, the account is deactivated again, so it cannot sign in with a group, limits or expiry that were not written
     * (an earlier plan's, still in place). Sync writes it all again and restores the credential then. An account that was
     * already live is left as it is (it signed in before this attempt).
     */
    private function undoReactivation($username)
    {
        if (!$this->reactivated) {
            return;
        }
        $this->reactivated = false;
        try {
            // with the disconnect: a session signed in with the credential while it was briefly back is ended too
            $this->customerDeactivate($username, true);
        } catch (Throwable $e) {
            _log('RADIUS account ' . $username . ' was not fully provisioned and could not be deactivated again: ' . $e->getMessage(), 'Error');
        }
    }


    /** Whether the username has another live RADIUS dial (PPPOE / VPN) recharge, which shares its Cleartext-Password row */
    private function sharesLiveDialPlan($customer, $plan)
    {
        $turs = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('status', 'on')
            ->where_in('type', ['PPPOE', 'VPN'])->where_not_equal('plan_id', $plan['id'])
            // a recharge whose delete is in progress (rm_pending_) no longer shares the credential
            ->where_raw("NOT EXISTS (SELECT 1 FROM tbl_appconfig a WHERE a.setting = CONCAT('rm_pending_', tbl_user_recharges.id))")
            ->find_many();
        foreach ($turs as $tur) {
            if (strtotime($tur['expiration'] . ' ' . $tur['time']) <= time()) {
                continue;
            }
            $p = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
            if ($p && RadiusAccount::device($p) === 'Radius' && RadiusAccount::name($customer) !== '') {
                continue; // it has its own account (RadiusAccount)
            }
            if ($p && (!empty($p['is_radius']) || stripos((string) $p['device'], 'Radius') === 0)) {
                return true;
            }
        }
        return false;
    }

    public function customerUpsert($customer, $plan, $login = null) //Update or Insert customer plan
    {
        $login = $login ?? RadiusAccount::login($customer, $plan['type']);
        $own = $login !== (string) $customer['username']; // the PPPoE username's own account
        // renewing a VPN keeps the password it already dials with (changed through customerPassword()), but only while the account
        // is live: with no active recharge the row holds what customerDeactivate() overwrote, and the configured credential is restored
        $row = $plan['type'] === 'VPN' ? $this->getTableCustomer()->where_equal('username', $login)->whereEqual('attribute', 'Cleartext-Password')->find_one() : null;
        // customerDeactivate() leaves a 32-character hex placeholder (an md5) as the password: a row holding one was taken off by a
        // remove-then-add (a plan change), not renewed, and the configured credential is restored whatever the old recharge says
        // (a marker kept apart from the password, set by customerDeactivate(): a live credential is never mistaken for it by its format).
        // The marker is read for every plan type: a PPPoE or Hotspot account activated again clears it too
        $markVal = $this->deactivatedMarker($login);
        $marked = $markVal !== null;
        // the credential this plan writes (below): the dial password for PPPoE / VPN, the portal password for a hotspot plan unless it
        // shares the one row with a live dial plan. Used both to tell a placeholder from the live credential and for the write
        if ($own || in_array($plan['type'], ['PPPOE', 'VPN'], true)) {
            $configured = empty($customer['pppoe_password']) ? $customer['password'] : $customer['pppoe_password'];
        } else {
            $configured = $customer['password'];
            if (!empty($customer['pppoe_password']) && (string) $customer['pppoe_password'] !== (string) $customer['password'] && $this->sharesLiveDialPlan($customer, $plan)) {
                $configured = $customer['pppoe_password'];
            }
        }
        // whether a credential value is the deactivation placeholder: the very one the marker recorded, or (a marker of an older
        // version, '1', or none: a placeholder written before markers existed) a value of exactly 32 lowercase hex characters that is
        // not the configured credential, as customerPassword() tells them apart. The marker alone proves nothing: an activation whose
        // clean-up of it failed leaves it on a live credential
        $isPlaceholder = function ($v) use ($markVal, $configured) {
            if ($markVal !== null && preg_match('/^[0-9a-f]{32}$/', $markVal)) {
                return (string) $v === $markVal;
            }
            return preg_match('/^[0-9a-f]{32}$/', (string) $v) && (string) $v !== (string) $configured;
        };
        $placeholder = $row && $isPlaceholder($row['value']);
        // the credential as it is before this write (for every plan type): only a real placeholder there is a restoration
        // (read for an unmarked account too: a placeholder written before markers existed is recognised by its form)
        $preRow = $row ?: $this->getTableCustomer()->where_equal('username', $login)->whereEqual('attribute', 'Cleartext-Password')->find_one();
        $wasPlaceholder = $preRow && $isPlaceholder($preRow['value']);
        // kept only while a VPN recharge of the username is unexpired and its plan is on RADIUS (as sharesLiveDialPlan()): an
        // expired one, or one on a router's own VPN, does not dial with this row
        $vpnLive = false;
        if ($row && !$placeholder) {
            $turs = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('status', 'on')->where('type', 'VPN')->find_many();
            foreach ($turs as $tur) {
                if (strtotime($tur['expiration'] . ' ' . $tur['time']) <= time()) {
                    continue;
                }
                $vp = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
                if ($vp && (!empty($vp['is_radius']) || stripos((string) $vp['device'], 'Radius') === 0)) {
                    $vpnLive = true;
                    break;
                }
            }
        }
        $ok = true;
        // the credential may be written back over a placeholder: until the plan's group, limits and expiry are written too the account
        // could sign in under an earlier plan's, so customerAddPlan() deactivates it again if any of them fails or throws
        // (undoReactivation). Recorded before the write, so a write that commits and then throws is compensated too
        $this->reactivated = $wasPlaceholder && !$vpnLive;
        if ($vpnLive) {
            // kept
        } else {
            // a dialled connection: the dial password; a hotspot plan: as Package::sendPassword (see $configured above)
            $ok = $this->upsertCustomer($login, 'Cleartext-Password', $configured) && $ok;
        }
        if ($ok && $marked) {
            $this->deactivatedMarker($login, false); // the configured credential is back (written, never kept)
        }
        // a write that was refused without throwing is a failure the caller sees, never a success with the old credential
        $ok = $this->upsertCustomer($login, 'Simultaneous-Use', ($plan['type'] == 'PPPOE') ? 1 : $plan['shared_users']) && $ok;
        // Mikrotik Spesific
        $ok = $this->upsertCustomer($login, 'Port-Limit', ($plan['type'] == 'PPPOE') ? 1 : $plan['shared_users']) && $ok;
        $ok = $this->upsertCustomer($login, 'Mikrotik-Wireless-Comment', $customer['fullname']) && $ok;
        return $ok;
    }

    /**
     * Only the account's sign-in password (the Cleartext-Password row), for a password change: the plan's other attributes
     * (Simultaneous-Use, Port-Limit, limits, expiry, group) and the accounting are left as they are
     */
    public function customerPassword($customer, $plan)
    {
        if (RadiusAccount::unsettled($customer)) {
            // the PPPoE account is still to be made or given up: the plan is sent whole, with the new password
            $this->sync_customer($customer, $plan);
            return true;
        }
        $login = RadiusAccount::login($customer, $plan['type']);
        // a deactivated account keeps its placeholder: writing the password would let it sign in again. The new password is
        // in the customer's record, and is written when the account is activated again (customerUpsert())
        if ($this->deactivatedMarker($login) !== null) {
            // ... unless this plan's recharge is live (the only case a password is sent: Package::sendPassword() asks first): then the
            // marker was left by an activation whose clean-up of it failed, the account dials with its configured credential, and
            // keeping the old one while saying the change was made would be wrong. The marker is cleared once the password is written
            $live = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])
                ->where('status', 'on')->where_raw('TIMESTAMP(expiration, time) > ?', [date('Y-m-d H:i:s')])->find_one();
            if (!$live) {
                return true;
            }
            $cur = $this->getTableCustomer()->where_equal('username', $login)->whereEqual('attribute', 'Cleartext-Password')->find_one();
            $configured = (in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])) ? $customer['pppoe_password'] : $customer['password'];
            // as below: a hotspot plan sharing the one row with a live dial plan keeps the dial password
            if (!in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])
                && (string) $customer['pppoe_password'] !== (string) $customer['password'] && $this->sharesLiveDialPlan($customer, $plan)) {
                $configured = $customer['pppoe_password'];
            }
            // the placeholder the marker recorded; a marker of an older version ('1') did not record it, and then a 32-character
            // hex value that is not the configured credential is taken for one
            $markVal = (string) $this->deactivatedMarker($login);
            $isPlaceholder = preg_match('/^[0-9a-f]{32}$/', $markVal)
                ? ($cur && (string) $cur['value'] === $markVal)
                : ($cur && preg_match('/^[0-9a-f]{32}$/', (string) $cur['value']) && (string) $cur['value'] !== (string) $configured);
            if ($isPlaceholder) {
                // the row still holds the placeholder: nothing was changed. With the plan's group in place the account is not a
                // pending activation but an incomplete one, and the change is reported as not done (Sync restores it)
                return !$this->placeholderNeedsSync($customer, $plan, $login);
            }
            if (!$this->upsertCustomer($login, 'Cleartext-Password', $configured)) {
                return false;
            }
            $this->deactivatedMarker($login, false);
            return true;
        }
        $pass = (in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])) ? $customer['pppoe_password'] : $customer['password'];
        // as customerUpsert(): a hotspot plan sharing the one Cleartext-Password row with a live dial (PPPoE / VPN) plan writes the
        // dial password, or the change would break the connection the dial plan uses
        if (!in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])
            && (string) $customer['pppoe_password'] !== (string) $customer['password'] && $this->sharesLiveDialPlan($customer, $plan)) {
            $pass = $customer['pppoe_password'];
        }
        // a placeholder written before markers existed (32 lowercase hex characters that are not the configured credential, as
        // customerUpsert() tells them apart) is not overwritten: restoring it is left to full provisioning (Sync)
        $cur = $this->getTableCustomer()->where_equal('username', $login)->whereEqual('attribute', 'Cleartext-Password')->find_one();
        if ($cur && preg_match('/^[0-9a-f]{32}$/', (string) $cur['value']) && (string) $cur['value'] !== (string) $pass) {
            return !$this->placeholderNeedsSync($customer, $plan, $login);
        }
        return $this->upsertCustomer($login, 'Cleartext-Password', $pass);
    }

    /**
     * Whether a placeholder left in the Cleartext-Password row is an incomplete update rather than a pending activation: this
     * plan's recharge is live and the account already has its group (plan_<id>), so only a Sync puts the credential back
     */
    private function placeholderNeedsSync($customer, $plan, $login)
    {
        $live = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])
            ->where('status', 'on')->where_raw('TIMESTAMP(expiration, time) > ?', [date('Y-m-d H:i:s')])->find_one();
        if (!$live) {
            return false;
        }
        return $this->getTableUserPackage()->where_equal('username', $login)
            ->where_equal('groupname', 'plan_' . $plan['id'])->count() > 0;
    }

    private function delAtribute($table, $attribute, $key, $value)
    {
        $r = $table->where_equal($key, $value)->whereEqual('attribute', $attribute)->findOne();
        if ($r) $r->delete();
    }

    /**
     * To insert or update existing plan
     */
    private function upsertPackage($plan_id, $attr, $value, $op = ':=')
    {
        $r = $this->getTablePackage()->where_equal('plan_id', $plan_id)->whereEqual('attribute', $attr)->find_one();
        if (!$r) {
            $r = $this->getTablePackage()->create();
            $r->groupname = "plan_" . $plan_id;
            $r->plan_id = $plan_id;
        }
        $r->attribute = $attr;
        $r->op = $op;
        $r->value = $value;
        return $r->save();
    }

    /**
     * To insert or update existing customer
     */
    public function upsertCustomer($username, $attr, $value, $op = ':=')
    {
        $r = $this->getTableCustomer()->where_equal('username', $username)->whereEqual('attribute', $attr)->find_one();
        if (!$r) {
            $r = $this->getTableCustomer()->create();
            $r->username = $username;
        }
        $r->attribute = $attr;
        $r->op = $op;
        $r->value = $value;
        // the result of the write: a rejected one that does not throw is a failure the caller can see
        return $r->save() !== false;
    }
    /**
     * To insert or update existing customer Attribute
     */
    public function upsertCustomerAttr($username, $attr, $value, $op = ':=')
    {
        $r = $this->getTableCustomerAttr()->where_equal('username', $username)->whereEqual('attribute', $attr)->find_one();
        if (!$r) {
            $r = $this->getTableCustomerAttr()->create();
            $r->username = $username;
        }
        $r->attribute = $attr;
        $r->op = $op;
        $r->value = $value;
        return $r->save() !== false;
    }

    public function disconnectCustomer($username)
    {
        return $this->toSession($username, 'disconnect', '', self::$silent);
    }

    /**
     * Change the speed of the account's open sessions (a CoA-Request with Mikrotik-Rate-Limit to each), without ending them: the
     * Fair Usage Policy (Fup) uses it. true: every session's router took it; false: one refused or did not answer; null: no open
     * session. $noReply, when given, holds the routers that gave no reply (by address): one in it is not sent to again (it counts as
     * not answering), so a router that is down holds a run of many changes only once.
     */
    public function coaRate($username, $rate, ?array &$noReply = null)
    {
        $res = $this->toSession($username, 'coa', ', Mikrotik-Rate-Limit = "' . addcslashes((string) $rate, "\"\\") . '"', $noReply);
        if (!$res) {
            return null;
        }
        foreach ($res as $one) {
            if (strpos($one, 'Received CoA-ACK') === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Send radclient $command (disconnect or coa), with $extra pairs, to the NAS of each of the account's open sessions (a hotspot
     * account may have several, on more than one router): one entry per session, with what each of its NAS answered. $noReply: see
     * coaRate()
     */
    private function toSession($username, $command, $extra = '', ?array &$noReply = null)
    {
        global $_app_stage, $config;
        if ($_app_stage == 'demo') {
            return null;
        }
        $result = [];
        foreach ($this->getTableAcct()->where_raw("acctstoptime IS NULL")->where('username', $username)->find_many() as $act) {
            /**
             * Fix loop to all Nas but still detecting Hotspot Multylogin from other Nas
             */
            $nas = $this->getTableNas()->where('nasname', $act['nasipaddress'])->find_many();
            if (!$nas) {
                // a session on a router missing from the NAS list: reported as not reached (never as done)
                $result[] = $act['nasipaddress'] . ': not in the NAS list (No reply)';
                continue;
            }
            // every value goes to the shell quoted: a username or secret with a quote in it cannot run a command. The username is
            // also quoted for radclient (a comma or space in it would split the attribute list), and the address is sent only when
            // it is one: a hotspot refuses a disconnect without it ("no ip provided"), so the reply says why
            $pairs = 'User-Name = "' . addcslashes((string) $username, "\"\\") . '"';
            if (filter_var((string) $act['framedipaddress'], FILTER_VALIDATE_IP)) {
                $pairs .= ', Framed-IP-Address = ' . $act['framedipaddress'];
            }
            $pairs .= $extra;
            $out = [];
            foreach ($nas as $n) {
                set_time_limit(30); // radclient waits for each router in turn
                $port = 3799;
                if (!empty($n['ports'])) {
                    $port = $n['ports'];
                }
                // a NAS with no public IP is reached for CoA at another address (host:port);
                // its IP address stays what RADIUS requests come from
                $target = trim($n['nasname']) . ":$port";
                $coa = trim((string) ($config['radius_coa_' . $n['id']] ?? ''));
                if ($coa !== '' && preg_match('/^[A-Za-z0-9.-]{1,253}:(\d{1,5})$/', $coa, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 65535) {
                    $target = $coa;
                }
                // a speed change (the cron sends them, many in a run) waits 2 seconds, twice, for a router that does not answer,
                // instead of radclient's 3 seconds, 5 times
                $wait = $command === 'coa' ? '-t 2 -r 2 ' : '';
                if ($noReply !== null && isset($noReply[$target])) {
                    $out[] = $n['nasname'] . ': not sent, it gave no reply earlier in this run (No reply)';
                    continue;
                }
                $said = (string) @shell_exec('echo ' . escapeshellarg($pairs) . ' | radclient -x ' . $wait . escapeshellarg($target) . ' ' . ($command === 'coa' ? 'coa' : 'disconnect') . ' ' . escapeshellarg((string) $n['secret']) . ' 2>&1');
                if ($noReply !== null && strpos($said, 'Received') === false && stripos($said, 'No reply') !== false) {
                    $noReply[$target] = true;
                }
                $out[] = $n['nasname'] . ': ' . $said;
            }
            $result[] = implode("\n", $out);
        }
        return $result;
    }

    public function addBandwidth($customer, $plan, $rate = null, $login = null)
    {
        $rate = $rate ?? $this->bandwidthRate($customer, $plan);
        return $rate !== false && $this->upsertCustomer($login ?? $customer['username'], 'Mikrotik-Rate-Limit', $rate);
    }

    /** The plan's Mikrotik-Rate-Limit value, burst included; false when the bandwidth's burst is malformed (logged) */
    public function bandwidthRate($customer, $plan)
    {
        $bw = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
        $unitdown = ($bw['rate_down_unit'] == 'Kbps') ? 'K' : 'M';
        $unitup = ($bw['rate_up_unit'] == 'Kbps') ? 'K' : 'M';

        $rate = $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown;
        $burstText = trim((string) $bw['burst']);
        if ($burstText !== '') {
            // the burst as the bandwidth form saves it, MikroTik's rate-limit after the rate: burst-limit, burst-threshold,
            // burst-time, priority, limit-at (such as "4M/8M 1536K/3M 16/16 8 1M/2M"). Each rate is one value or upload/download
            // (a number with K, M or G, or none); the time is seconds, with or without a unit ("8", "8s", "8s/8s"). Trailing
            // fields may be left out, as MikroTik allows
            $one = '\d+(?:\.\d+)?[kKmMgG]?';
            $ratePart = '/^' . $one . '(?:\/' . $one . ')?$/';
            $patterns = [$ratePart, $ratePart, '/^\d+[smhSMH]?(?:\/\d+[smhSMH]?)?$/', '/^[1-8]$/', $ratePart];
            $parts = preg_split('/\s+/', $burstText);
            $valid = count($parts) <= count($patterns);
            foreach ($parts as $i => $part) {
                if (!$valid || !preg_match($patterns[$i], $part)) {
                    $valid = false;
                    break;
                }
            }
            if ($valid && isset($parts[4])) {
                // the minimum rate (limit-at, optional) may not be more than the rate itself, upload and download each
                $bits = function ($v) {
                    $mul = ['k' => 1e3, 'm' => 1e6, 'g' => 1e9];
                    $u = strtolower(substr($v, -1));
                    return isset($mul[$u]) ? (float) substr($v, 0, -1) * $mul[$u] : (float) $v;
                };
                $base = explode('/', $bw['rate_up'] . $unitup . '/' . $bw['rate_down'] . $unitdown);
                $min = explode('/', $parts[4]);
                $min = [$min[0], $min[1] ?? $min[0]];
                // (a rate of 0 is no limit: any minimum fits under it)
                if (($bits($base[0]) > 0 && $bits($min[0]) > $bits($base[0])) || ($bits($base[1]) > 0 && $bits($min[1]) > $bits($base[1]))) {
                    $valid = false;
                }
            }
            if (!$valid) {
                // not written: the rate would go without its burst, or with one the router misreads. Reported as a failure, so the
                // caller does not say the plan was provisioned (the bandwidth's burst needs correcting)
                _log("Unexpected burst format for customer " . $customer['username'] . ': ' . $burstText);
                return false;
            }
            return $rate . ' ' . implode(' ', $parts);
        }
        return $rate;
    }
}
