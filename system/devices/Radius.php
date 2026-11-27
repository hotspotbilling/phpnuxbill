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

        if ($p && !$this->customerAddPlan($customer, $plan, $date_exp . ' ' . $time)) {
            throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $customer['username']);
        }
    }

    function sync_customer($customer, $plan)
    {
        // the expiry of this plan's active recharge (another active plan of the same username has its own); any active one
        // of the username when this plan has none
        // this customer's own row first (a voucher recharge, customer 0, may share the username)
        $t = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])->where('status', 'on')
            ->order_by_expr('customer_id = ' . (int) ($customer['id'] ?? 0) . ' DESC')->findOne();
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
        if (!$this->customerAddPlan($customer, $plan, $date_exp . ' ' . $time)) {
            throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $customer['username']);
        }
    }

    function remove_customer($customer, $plan)
    {
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table("tbl_plans")->find_one($plan['plan_expired']);
            if ($p && !$this->customerAddPlan($customer, $p)) {
                throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $customer['username']);
            }
        } else {
            $this->customerDeactivate($customer['username'], true);
        }
    }

    public function change_username($plan, $from, $to)
    {
        // the deactivation marker belongs to the username: it follows the rename, or a placeholder password would lose it. The new
        // name's marker is written before the rows move, and the old one is removed only once they have moved: a placeholder is
        // never left under either name without one
        $moveMarker = $this->deactivatedMarker($from) !== null;
        if ($moveMarker && !$this->deactivatedMarker($to, true)) {
            throw new Exception('The deactivation marker for ' . $to . ' could not be saved: ' . $from . ' was not renamed.');
        }
        // the credential rows move in one statement: all of them or none, so a failure never leaves the account split between the two
        // names (the caller's undo, or the pending rename Sync replays, then finds every row under one name)
        if (!ORM::raw_execute('UPDATE radcheck SET username = ? WHERE username = ?', [$to, $from], 'radius')) {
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
                $hadMarker = $this->deactivatedMarker($username) !== null;
                // the marker records the very placeholder written, so it is told apart from a real password of the same form
                $placeholder = md5(time() . $username . $radius_pass);
                if (!$this->deactivatedMarker($username, true, $placeholder)) {
                    throw new Exception('The deactivation marker for ' . $username . ' could not be saved: the account was not deactivated.');
                }
                $r->value = $placeholder;
                if ($r->save() === false) {
                    if (!$hadMarker) {
                        // the password is unchanged: the marker this attempt made is removed. One set before is kept (the row
                        // may still hold an earlier placeholder)
                        $this->deactivatedMarker($username, false);
                    }
                    throw new Exception('The password of ' . $username . ' could not be replaced: the account was not deactivated.');
                }
                if ($radiusDisconnect)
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
     * When add a plan to Customer, use this
     */
    public function customerAddPlan($customer, $plan, $expired = '')
    {
        global $config;
        if ($this->customerUpsert($customer, $plan)) {
            // the plan's group and the expiry are what the account is provisioned by: a refused write of either is reported (false)
            $saved = true;
            $p = $this->getTableUserPackage()->where_equal('username', $customer['username'])->findOne();
            if ($p) {
                // if exists
                // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                //$this->delAtribute($customer['username'], 'Session-Timeout', 3600); // 3600 = 1 hour
                $this->delAtribute($this->getTableCustomer(), 'Max-All-Session', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'Max-Data', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'Mikrotik-Rate-Limit', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'WISPr-Session-Terminate-Time', 'username', $customer['username']);
                $p->groupname = "plan_" . $plan['id'];
                $saved = $p->save() !== false && $saved;
            } else {
                $p = $this->getTableUserPackage()->create();
                $p->username = $customer['username'];
                $p->groupname = "plan_" . $plan['id'];
                $p->priority = 1;
                $saved = $p->save() !== false && $saved;
            }


            $saved = $this->addBandwidth($customer, $plan) && $saved;

            if ($plan['type'] == 'Hotspot' && $plan['typebp'] == "Limited") {
                if ($plan['limit_type'] == "Time_Limit") {
                    if ($plan['time_unit'] == 'Hrs')
                        $timelimit = $plan['time_limit'] * 60 * 60;
                    else
                        $timelimit = $plan['time_limit'] * 60;
                    // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                    //$this->upsertCustomer($customer['username'], 'Session-Timeout', 3600); // 3600 = 1 hour
                    $saved = $this->upsertCustomer($customer['username'], 'Max-All-Session', $timelimit) && $saved;
                } else if ($plan['limit_type'] == "Data_Limit") {
                    if ($plan['data_unit'] == 'GB')
                        $datalimit = $plan['data_limit'] . "000000000";
                    else
                        $datalimit = $plan['data_limit'] . "000000";
                    $saved = $this->upsertCustomer($customer['username'], 'Max-Data', $datalimit) && $saved;
                } else if ($plan['limit_type'] == "Both_Limit") {
                    if ($plan['time_unit'] == 'Hrs')
                        $timelimit = $plan['time_limit'] * 60 * 60;
                    else
                        $timelimit = $plan['time_limit'] * 60;
                    // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                    //$this->upsertCustomer($customer['username'], 'Session-Timeout', 3600); // 3600 = 1 hour
                    $saved = $this->upsertCustomer($customer['username'], 'Max-All-Session', $timelimit) && $saved;
                    if ($plan['data_unit'] == 'GB')
                        $datalimit = $plan['data_limit'] . "000000000";
                    else
                        $datalimit = $plan['data_limit'] . "000000";
                    // Mikrotik Spesific
                    $saved = $this->upsertCustomer($customer['username'], 'Max-Data', $datalimit) && $saved;
                }
            } else {
                // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                //$this->delAtribute($customer['username'], 'Session-Timeout', 3600); // 3600 = 1 hour
                $this->delAtribute($this->getTableCustomer(), 'Max-All-Session', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'Max-Data', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'Mikrotik-Rate-Limit', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'WISPr-Session-Terminate-Time', 'username', $customer['username']);
            }

            $this->disconnectCustomer($customer['username']);
            $this->getTableAcct()->where_equal('username', $customer['username'])->delete_many();
            // expired user
            if ($expired != '') {
                //extend session time only if the plan are the same
                // session timeout [it reset everyday, am still making my research] we can use it for something like 1H/Day - since it reset daily, and Max-All-Session clear everything
                //$this->upsertCustomer($customer['username'], 'Session-Timeout', 3600); // 3600 = 1 hour
                $saved = $this->upsertCustomer($customer['username'], 'Max-All-Session', strtotime($expired) - time()) && $saved;
                $saved = $this->upsertCustomer($customer['username'], 'Expiration', date('d M Y H:i:s', strtotime($expired))) && $saved;

                // Mikrotik Spesific
                $saved = $this->upsertCustomer(
                    $customer['username'],
                    'WISPr-Session-Terminate-Time',
                    date('Y-m-d', strtotime($expired)) . 'T' . date('H:i:s', strtotime($expired)) . Timezone::getTimeOffset($config['timezone'])
                ) && $saved;
            } else {
                $this->delAtribute($this->getTableCustomer(), 'Max-All-Session', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'Expiration', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'Mikrotik-Rate-Limit', 'username', $customer['username']);
                $this->delAtribute($this->getTableCustomer(), 'WISPr-Session-Terminate-Time', 'username', $customer['username']);
            }

            if ($plan['type'] == 'PPPOE') {
                if (!empty($customer['pppoe_ip']) && $expired != '') {
                    $saved = $this->upsertCustomerAttr($customer['username'], 'Framed-Pool', $plan['pool'], ':=') && $saved;
                    $saved = $this->upsertCustomerAttr($customer['username'], 'Framed-IP-Address', $customer['pppoe_ip'], ':=') && $saved;
                    $saved = $this->upsertCustomerAttr($customer['username'], 'Framed-IP-Netmask', '255.255.255.0', ':=') && $saved;
                } else {
                    $saved = $this->upsertCustomerAttr($customer['username'], 'Framed-Pool', $plan['pool'], ':=') && $saved;
                }
            }
            return $saved;
        }
        return false;
    }


    /** Whether the username has another live RADIUS dial (PPPOE / VPN) recharge, which shares its Cleartext-Password row */
    private function sharesLiveDialPlan($customer, $plan)
    {
        $turs = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('status', 'on')
            ->where_in('type', ['PPPOE', 'VPN'])->where_not_equal('plan_id', $plan['id'])->find_many();
        foreach ($turs as $tur) {
            if (strtotime($tur['expiration'] . ' ' . $tur['time']) <= time()) {
                continue;
            }
            $p = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
            if ($p && (!empty($p['is_radius']) || stripos((string) $p['device'], 'Radius') === 0)) {
                return true;
            }
        }
        return false;
    }

    public function customerUpsert($customer, $plan) //Update or Insert customer plan
    {
        // renewing a VPN keeps the password it already dials with (changed through customerPassword()), but only while the account
        // is live: with no active recharge the row holds what customerDeactivate() overwrote, and the configured credential is restored
        $row = $plan['type'] === 'VPN' ? $this->getTableCustomer()->where_equal('username', $customer['username'])->whereEqual('attribute', 'Cleartext-Password')->find_one() : null;
        // customerDeactivate() leaves a 32-character hex placeholder (an md5) as the password: a row holding one was taken off by a
        // remove-then-add (a plan change), not renewed, and the configured credential is restored whatever the old recharge says
        // (a marker kept apart from the password, set by customerDeactivate(): a live credential is never mistaken for it by its format).
        // The marker is read for every plan type: a PPPoE or Hotspot account activated again clears it too
        $marked = $this->deactivatedMarker($customer['username']) !== null;
        $placeholder = $row && $marked;
        if ($row && !$placeholder) {
            // a placeholder written before markers existed (an upgrade between the removal and the addition) has none: a row of
            // exactly 32 lowercase hex characters that is not the configured credential is taken for one. customerPassword()
            // writes the configured credential, so a live row matches it; one that does not is restored either way
            $configured = empty($customer['pppoe_password']) ? $customer['password'] : $customer['pppoe_password'];
            $placeholder = preg_match('/^[0-9a-f]{32}$/', (string) $row['value']) && (string) $row['value'] !== (string) $configured;
        }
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
        if ($vpnLive) {
            // kept
        } elseif (in_array($plan['type'], ['PPPOE', 'VPN'], true)) { // a dialled connection: the dial password
            $ok = $this->upsertCustomer($customer['username'], 'Cleartext-Password', (empty($customer['pppoe_password'])) ? $customer['password'] : $customer['pppoe_password']) && $ok;
        } else {
            // as Package::sendPassword: a hotspot plan that shares the account's one Cleartext-Password row with a live dial
            // (PPPoE / VPN) plan keeps the dial password, or its renewal would break the connection the dial plan uses
            $pass = $customer['password'];
            if (!empty($customer['pppoe_password']) && (string) $customer['pppoe_password'] !== (string) $customer['password'] && $this->sharesLiveDialPlan($customer, $plan)) {
                $pass = $customer['pppoe_password'];
            }
            $ok = $this->upsertCustomer($customer['username'], 'Cleartext-Password', $pass) && $ok;
        }
        if ($ok && $marked) {
            $this->deactivatedMarker($customer['username'], false); // the configured credential is back (written, never kept)
        }
        // a write that was refused without throwing is a failure the caller sees, never a success with the old credential
        $ok = $this->upsertCustomer($customer['username'], 'Simultaneous-Use', ($plan['type'] == 'PPPOE') ? 1 : $plan['shared_users']) && $ok;
        // Mikrotik Spesific
        $ok = $this->upsertCustomer($customer['username'], 'Port-Limit', ($plan['type'] == 'PPPOE') ? 1 : $plan['shared_users']) && $ok;
        $ok = $this->upsertCustomer($customer['username'], 'Mikrotik-Wireless-Comment', $customer['fullname']) && $ok;
        return $ok;
    }

    /**
     * Only the account's sign-in password (the Cleartext-Password row), for a password change: the plan's other attributes
     * (Simultaneous-Use, Port-Limit, limits, expiry, group) and the accounting are left as they are
     */
    public function customerPassword($customer, $plan)
    {
        // a deactivated account keeps its placeholder: writing the password would let it sign in again. The new password is
        // in the customer's record, and is written when the account is activated again (customerUpsert())
        if ($this->deactivatedMarker($customer['username']) !== null) {
            // ... unless this plan's recharge is live (the only case a password is sent: Package::sendPassword() asks first): then the
            // marker was left by an activation whose clean-up of it failed, the account dials with its configured credential, and
            // keeping the old one while saying the change was made would be wrong. The marker is cleared once the password is written
            $live = ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('plan_id', $plan['id'])
                ->where('status', 'on')->where_raw('TIMESTAMP(expiration, time) > ?', [date('Y-m-d H:i:s')])->find_one();
            if (!$live) {
                return true;
            }
            $cur = $this->getTableCustomer()->where_equal('username', $customer['username'])->whereEqual('attribute', 'Cleartext-Password')->find_one();
            $configured = (in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])) ? $customer['pppoe_password'] : $customer['password'];
            // as below: a hotspot plan sharing the one row with a live dial plan keeps the dial password
            if (!in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])
                && (string) $customer['pppoe_password'] !== (string) $customer['password'] && $this->sharesLiveDialPlan($customer, $plan)) {
                $configured = $customer['pppoe_password'];
            }
            // the placeholder the marker recorded; a marker of an older version ('1') did not record it, and then a 32-character
            // hex value that is not the configured credential is taken for one
            $markVal = (string) $this->deactivatedMarker($customer['username']);
            $isPlaceholder = preg_match('/^[0-9a-f]{32}$/', $markVal)
                ? ($cur && (string) $cur['value'] === $markVal)
                : ($cur && preg_match('/^[0-9a-f]{32}$/', (string) $cur['value']) && (string) $cur['value'] !== (string) $configured);
            if ($isPlaceholder) {
                return true; // the row still holds the placeholder: the activation itself did not finish, Sync restores it
            }
            if (!$this->upsertCustomer($customer['username'], 'Cleartext-Password', $configured)) {
                return false;
            }
            $this->deactivatedMarker($customer['username'], false);
            return true;
        }
        $pass = (in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])) ? $customer['pppoe_password'] : $customer['password'];
        // as customerUpsert(): a hotspot plan sharing the one Cleartext-Password row with a live dial (PPPoE / VPN) plan writes the
        // dial password, or the change would break the connection the dial plan uses
        if (!in_array($plan['type'], ['PPPOE', 'VPN'], true) && !empty($customer['pppoe_password'])
            && (string) $customer['pppoe_password'] !== (string) $customer['password'] && $this->sharesLiveDialPlan($customer, $plan)) {
            $pass = $customer['pppoe_password'];
        }
        return $this->upsertCustomer($customer['username'], 'Cleartext-Password', $pass);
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
        global $_app_stage, $config;
        if ($_app_stage == 'demo') {
            return null;
        }
        /**
         * Fix loop to all Nas but still detecting Hotspot Multylogin from other Nas
         */
        $act = ORM::for_table('radacct')->where_raw("acctstoptime IS NULL")->where('username', $username)->find_one();
        $nas = $this->getTableNas()->where('nasname', $act['nasipaddress'])->find_many();
        $count = count($nas) * 15;
        set_time_limit($count);
        $result = [];
        foreach ($nas as $n) {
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
            $result[] = $n['nasname'] . ': ' . @shell_exec("echo 'User-Name = $username,Framed-IP-Address = " . $act['framedipaddress'] . "' | radclient -x " . escapeshellarg($target) . " disconnect '" . $n['secret'] . "'");
        }
        return $result;
    }

    public function addBandwidth($customer, $plan)
    {
        $bw = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
        $unitdown = ($bw['rate_down_unit'] == 'Kbps') ? 'K' : 'M';
        $unitup = ($bw['rate_up_unit'] == 'Kbps') ? 'K' : 'M';

        // TODO Burst mode [ 2M/1M 256K/128K 128K/64K 1s 1 64K/32K]

        if (!empty(trim($bw['burst']))) {
            // burst format: 2M/1M 256K/128K 128K/64K 1s 1 64K/32K
            $pattern = '/(\d+[KM])\/(\d+[KM]) (\d+[KM])\/(\d+[KM]) (\d+) (\d+) (\d+[KM])\/(\d+[KM])/';
            preg_match($pattern, $bw['burst'], $matches);
            if (count($matches) == 9) {

                $burst = $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown . ' ' . $matches[1] . '/' . $matches[2] . ' ' . $matches[3] . '/' . $matches[4] . ' ' . $matches[5] . ' ' . $matches[6] . ' ' . $matches[7] . '/' . $matches[8];
                return $this->upsertCustomer($customer['username'], 'Mikrotik-Rate-Limit', $burst);
            } else {
                _log("Unexpected burst format for customer " . $customer['username']);
            }
        } else {
            //$this->upsertCustomer($customer['username'], 'Ascend-Data-Rate', $this->stringToInteger($bw['rate_up'] . $unitup) . "/" . $this->stringToInteger($bw['rate_down'] . $unitdown));
            return $this->upsertCustomer($customer['username'], 'Mikrotik-Rate-Limit', $bw['rate_up'] . $unitup . "/" . $bw['rate_down'] . $unitdown);
        }

        // (an unreadable burst is logged and leaves the rate as it was: not a failed write)
        return true;
    }
}
