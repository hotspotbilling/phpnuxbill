<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Maintained by https://t.me/focuslinkstech
 **/

/**
 * A FreeRADIUS account of its own for a customer's PPPoE username (the Radius device, FreeRADIUS's own database).
 *
 * Without it a customer has one account there, under the login, which the Hotspot and the PPPoE plan share: the newest plan's speed,
 * limit and expiry replace the other's, and the PPPoE username is not used. With the setting on (Radius > PPPoE accounts), a
 * customer whose PPPoE username is another than the login gets a second account under it, for the PPPoE and VPN plans; the login's
 * own is the Hotspot plan's alone.
 *
 * tbl_radius_accounts holds the accounts made this way. A customer is moved when one of their plans is next sent to RADIUS, or
 * from the page. What the table says is where the account is now (now()); what the setting says is where it belongs (login()).
 */
class RadiusAccount
{
    /** tbl_appconfig: 'yes' on, 'no' the owner decided against it, absent: not decided (the dashboard then says who it is about) */
    const SETTING = 'radius_pppoe_account';

    private static $ready = null;

    /** Whether the database update that adds the table has run */
    public static function ready()
    {
        if (self::$ready === null) {
            try {
                ORM::get_db()->query('SELECT 1 FROM tbl_radius_accounts LIMIT 1');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on()
    {
        global $config;
        return ($config[self::SETTING] ?? '') === 'yes' && self::ready();
    }

    /** A plan that is dialled with the PPPoE username (as RestUsage::service()) */
    public static function isDial($type)
    {
        return in_array(strtoupper((string) $type), ['PPPOE', 'VPN'], true);
    }

    /** The customer's own PPPoE account as it was made, '' when there is none */
    public static function saved($customerId)
    {
        if ((int) $customerId <= 0 || !self::ready()) {
            return '';
        }
        $r = ORM::for_table('tbl_radius_accounts')->where('customer_id', (int) $customerId)->find_one();
        return $r ? (string) $r['username'] : '';
    }

    /** All of them: customer id => account */
    public static function all()
    {
        return self::ready() ? array_column(ORM::for_table('tbl_radius_accounts')->find_array(), 'username', 'customer_id') : [];
    }

    /** The customer an account was made for, 0 when it is not one of these */
    public static function owner($username)
    {
        if ((string) $username === '' || !self::ready()) {
            return 0;
        }
        $r = ORM::for_table('tbl_radius_accounts')->where('username', (string) $username)->find_one();
        return $r ? (int) $r['customer_id'] : 0;
    }

    public static function save($customerId, $username)
    {
        // (a row left by a customer deleted since gives way: name() has refused one that is somebody's)
        ORM::raw_execute('DELETE FROM tbl_radius_accounts WHERE username = ? AND customer_id <> ?', [$username, (int) $customerId]);
        ORM::raw_execute('INSERT INTO tbl_radius_accounts (customer_id, username, created_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE username = VALUES(username)',
            [(int) $customerId, $username, date('Y-m-d H:i:s')]);
    }

    public static function forget($customerId)
    {
        ORM::for_table('tbl_radius_accounts')->where('customer_id', (int) $customerId)->delete_many();
        self::unfinished(['id' => $customerId], false);
    }

    /**
     * Whether the PPPoE plan has its own account but the login's, which held it, is still to be given back to the Hotspot plan
     * (Radius::restoreLogin() failed; it is done again when a plan is sent, or from the page). $set: saves that
     */
    public static function unfinished($customer, $set = null)
    {
        $id = (int) ($customer['id'] ?? 0);
        if ($id <= 0 || !self::ready()) {
            return false;
        }
        $q = ORM::for_table('tbl_appconfig')->where('setting', 'radius_unfinished_' . $id);
        if ($set === false) {
            $q->delete_many();
        } elseif (!$q->count()) {
            if (!$set) {
                return false;
            }
            $row = ORM::for_table('tbl_appconfig')->create();
            $row->setting = 'radius_unfinished_' . $id;
            $row->value = date('Y-m-d H:i:s');
            $row->save();
        }
        return $set !== false;
    }

    /** The account the customer's PPPoE plans belong in, '' when they share the login's */
    public static function name($customer)
    {
        if (!self::on() || (int) ($customer['id'] ?? 0) <= 0) {
            return '';
        }
        $name = RestUsage::dialled($customer);
        return $name === '' || self::taken($customer, $name) ? '' : $name;
    }

    /** Whether the PPPoE username is also another customer's or a voucher's: two customers cannot have one account */
    public static function taken($customer, $name)
    {
        $id = (int) $customer['id'];
        if (strcasecmp(self::saved($id), $name) === 0) {
            return false; // it is this customer's already
        }
        $owner = self::owner($name);
        return ($owner && $owner !== $id && ORM::for_table('tbl_customers')->where('id', $owner)->count())
            || ORM::for_table('tbl_customers')->where('pppoe_username', $name)->where_not_equal('id', $id)->count()
            || ORM::for_table('tbl_user_recharges')->where('username', $name)->where('status', 'on')->where_not_equal('customer_id', $id)->count();
    }

    /** The account a plan of this type belongs in */
    public static function login($customer, $type)
    {
        $name = self::isDial($type) ? self::name($customer) : '';
        return $name !== '' ? $name : (string) $customer['username'];
    }

    /** The account a plan of this type is in now */
    public static function now($customer, $type)
    {
        $name = self::isDial($type) ? self::saved((int) ($customer['id'] ?? 0)) : '';
        return $name !== '' ? $name : (string) $customer['username'];
    }

    /** Whether the customer's PPPoE account is not where it belongs: still to be made, renamed or given up */
    public static function pending($customer)
    {
        return self::ready() && strcasecmp(self::name($customer), self::saved((int) ($customer['id'] ?? 0))) !== 0;
    }

    /** pending(), and there is something to move: a live PPPoE or VPN plan on the Radius device, or an account already made */
    public static function unsettled($customer)
    {
        if (!self::pending($customer)) {
            return false;
        }
        return self::saved((int) $customer['id']) !== '' || (($p = self::live($customer, true)) && self::device($p) === 'Radius');
    }

    /** The plan of the customer's newest live recharge in FreeRADIUS's database, dialled ($dial) or not; null when there is none */
    public static function live($customer, $dial)
    {
        $turs = ORM::for_table('tbl_user_recharges')->where('customer_id', (int) $customer['id'])->where('username', $customer['username'])->where('status', 'on')
            ->where_raw('TIMESTAMP(expiration, time) > ?', [date('Y-m-d H:i:s')])
            // one being taken off (rm_pending_) is not live
            ->where_raw("NOT EXISTS (SELECT 1 FROM tbl_appconfig a WHERE a.setting = CONCAT('rm_pending_', tbl_user_recharges.id))")
            ->order_by_desc('id')->find_many();
        foreach ($turs as $tur) {
            $p = ORM::for_table('tbl_plans')->find_one($tur['plan_id']);
            if ($p && self::isDial($p['type']) === (bool) $dial && in_array(self::device($p), ['Radius', 'RadiusALE', 'RadiusChillispot'], true)) {
                return $p;
            }
        }
        return null;
    }

    public static function device($plan)
    {
        if ((string) $plan['device'] === '') {
            Package::getDevice($plan); // a plan from before the column: works it out
        }
        return (string) $plan['device'];
    }

    // ---------------------------------------------------------------- Radius > PPPoE accounts

    /** The customers it is about: a PPPoE username of their own and a live PPPoE or VPN plan in FreeRADIUS, or an account already made */
    public static function customers()
    {
        return ORM::for_table('tbl_customers')->where_raw("((pppoe_username <> '' AND pppoe_username <> username AND EXISTS (
                SELECT 1 FROM tbl_user_recharges r JOIN tbl_plans p ON p.id = r.plan_id
                WHERE r.customer_id = tbl_customers.id AND r.status = 'on' AND TIMESTAMP(r.expiration, r.time) > ? AND r.type IN ('PPPOE', 'VPN')
                AND (p.device = 'Radius' OR (COALESCE(p.device, '') = '' AND p.is_radius = 1))))
            OR EXISTS (SELECT 1 FROM tbl_radius_accounts a WHERE a.customer_id = tbl_customers.id))", [date('Y-m-d H:i:s')]);
    }

    /** own: has the account; wait: still to be moved; back: to be put back on the login; taken: the name is somebody else's too; shared */
    public static function state($customer)
    {
        if (self::pending($customer)) {
            return self::name($customer) === '' ? 'back' : 'wait';
        }
        if (self::unfinished($customer)) {
            return 'wait';
        }
        if (self::saved((int) $customer['id']) !== '') {
            return 'own';
        }
        $name = RestUsage::dialled($customer);
        return $name === '' || self::taken($customer, $name) ? 'taken' : 'shared';
    }

    /** Puts one customer's plans in the accounts they belong in, keeping what was used. Returns '' or what went wrong */
    public static function move($customerId)
    {
        if (!Package::passwordLock((int) $customerId, true, 5)) {
            return Lang::T('This customer is being changed by another request. Try again in a moment.');
        }
        try {
            $c = ORM::for_table('tbl_customers')->find_one((int) $customerId);
            if (!$c || (!self::pending($c) && !self::unfinished($c))) {
                return '';
            }
            DeviceLoader::load('Radius');
            Radius::$silent = Radius::$silent ?? [];
            if (!self::pending($c)) {
                (new Radius())->restoreLogin($c);
                return '';
            }
            $dial = self::live($c, true);
            $hotspot = self::live($c, false);
            if (self::name($c) !== '') {
                if ($dial && self::device($dial) === 'Radius') {
                    (new Radius())->sync_customer($c, $dial); // (the Hotspot plan with it: Radius::settle())
                } elseif (($had = self::saved((int) $c['id'])) !== '') {
                    // its plan has ended and the PPPoE username was changed since: the account only gets its new name
                    (new Radius())->change_username(['type' => 'PPPOE'], $had, self::name($c));
                    if (self::unfinished($c)) {
                        (new Radius())->restoreLogin($c);
                    }
                }
            } else {
                // an ended PPPoE plan that left the customer on the plan for expired customers: the login has that one then, unless
                // it has a plan of its own
                $held = $dial || $hotspot || (new Radius())->heldPlan((string) $c['username']) ? null : (new Radius())->heldPlan(self::saved((int) $c['id']));
                if ($held) {
                    if (!(new Radius())->customerAddPlan($c, $held, '', true)) { // (gives the account up: Radius::place())
                        throw new Exception(Lang::T('The RADIUS account was not fully provisioned: some of its attributes may have been written, others not') . ': ' . $c['username']);
                    }
                    return '';
                }
                (new Radius())->giveUpAccount($c);
                // one account again: the newest plan is sent last, as if it had just been bought
                $plans = array_filter([$dial, $hotspot], function ($p) {
                    return $p && self::device($p) === 'Radius';
                });
                usort($plans, function ($a, $b) use ($c) {
                    return self::newest($c, $a) <=> self::newest($c, $b);
                });
                foreach ($plans as $p) {
                    (new Radius())->sync_customer($c, $p);
                }
            }
            return self::unsettled($c) || self::unfinished($c) ? Lang::T('The account could not be moved. See the logs.') : '';
        } catch (Throwable $e) {
            return $e->getMessage();
        } finally {
            Package::passwordLock((int) $customerId, false);
        }
    }

    private static function newest($customer, $plan)
    {
        return (int) ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->where('plan_id', $plan['id'])->where('status', 'on')->max('id');
    }
}
