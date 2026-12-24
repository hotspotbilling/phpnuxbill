<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Maintained by https://t.me/focuslinkstech
 **/

/**
 * RADIUS REST (radius.php, rad_acct): which plan a login or a session is for, and what counts against that plan's limits.
 *
 * A customer can have a Hotspot and a PPPoE plan at once on the same login. Each plan is checked by its own limit and against its own
 * sessions: a PPPoE session under the customer's PPPoE username counts too. A customer with one plan has all sessions counted for it,
 * whatever service they are of.
 */
class RestUsage
{
    /** The service of a plan type: a VPN is dialled as PPPoE is */
    public static function service($type)
    {
        return $type === 'Hotspot' ? 'Hotspot' : 'PPPOE';
    }

    /**
     * The service a session (a row of rad_acct: username, nasporttype, service) is of: 'PPPOE', 'Hotspot', or '' when it does not
     * tell. $dialled: the customer's PPPoE username when it is another than the login. The service saved with the session is what the
     * router said (sentService()). Only without it, for a REST mapping that does not send framedProtocol, is it judged by the name
     * dialled and the port's type: a MikroTik sends Ethernet for PPPoE and Wireless for a Hotspot, unless its hotspot profile says
     * otherwise. Either login name can dial PPPoE, so the main one alone does not make it a Hotspot session: that is left untold.
     */
    public static function ofSession($row, $dialled)
    {
        if (($row['service'] ?? '') !== '') {
            return $row['service'];
        }
        if ($dialled !== '' && strcasecmp((string) $row['username'], $dialled) === 0) {
            return 'PPPOE';
        }
        $port = (string) $row['nasporttype'];
        if (stripos($port, 'Wireless') === 0 || $port === '19') {
            return 'Hotspot';
        }
        if (stripos($port, 'Ethernet') === 0 || $port === '15') {
            return 'PPPOE';
        }
        return '';
    }

    /** The service the REST mapping says this request is for: framedProtocol is PPP for a dialled connection and empty for a hotspot; '' when it is not sent */
    public static function sentService()
    {
        if (!isset($_REQUEST['framedProtocol'])) {
            return '';
        }
        return in_array(strtoupper(_req('framedProtocol')), ['PPP', '1'], true) ? 'PPPOE' : 'Hotspot';
    }

    /** The service column in a query of rad_acct ('' while the database update that adds it has not run) */
    public static function column()
    {
        return RadiusSessions::hasService() ? 'service' : "''";
    }

    /**
     * The service a login (an authorize request) is for, '' when it does not tell. $customer: the account found for it, $byPppoe: it
     * was let in by the PPPoE password, which is another than the account's own
     */
    public static function ofLogin($username, $customer, $byPppoe)
    {
        $service = self::ofSession(['username' => $username, 'nasporttype' => _req('nasPortType', _req('nasporttype')), 'service' => self::sentService()],
            self::dialled($customer));
        if ($service === '' && $byPppoe !== null) {
            $service = $byPppoe ? 'PPPOE' : 'Hotspot';
        }
        return $service;
    }

    /**
     * The customer's PPPoE username when it is another than the login and signs this customer in, otherwise ''. Usernames are not
     * unique: radius.php looks a name up as a login first, then as a PPPoE username, the oldest active customer first
     */
    public static function dialled($customer)
    {
        $name = trim((string) ($customer['pppoe_username'] ?? ''));
        if ($name === '' || strcasecmp($name, (string) $customer['username']) === 0) {
            return '';
        }
        if (ORM::for_table('tbl_customers')->where('username', $name)->count()) {
            return '';
        }
        $first = ORM::for_table('tbl_customers')->select('id')->where('pppoe_username', $name)->where('status', 'Active')->order_by_asc('id')->find_one();
        return $first && (int) $first['id'] !== (int) ($customer['id'] ?? 0) ? '' : $name;
    }

    private static function dialledOf($tur)
    {
        if ((int) $tur['customer_id'] <= 0) {
            return ''; // a voucher
        }
        $c = ORM::for_table('tbl_customers')->select('id')->select('username')->select('pppoe_username')->find_one((int) $tur['customer_id']);
        return $c ? self::dialled($c) : '';
    }

    private static function start($tur)
    {
        return $tur['recharged_on'] . ' ' . $tur['recharged_time'];
    }

    private static function end($tur)
    {
        return $tur['expiration'] . ' ' . $tur['time'];
    }

    /**
     * The recharge a login is checked against: a running one before an ended one, then the one of the login's service, then the newest.
     * (More than one row: a Hotspot and a PPPoE plan, or an old one next to the new one.)
     */
    public static function recharge($username, $service = '')
    {
        $q = ORM::for_table('tbl_user_recharges')
            ->where_raw("username = ? AND BINARY username = ?", [$username, $username]) // the index, then the exact match
            ->where('routers', 'radius')
            ->order_by_expr("status = 'on' DESC");
        if ($service !== '') {
            $q->order_by_expr($service === 'Hotspot' ? "type = 'Hotspot' DESC" : "type <> 'Hotspot' DESC");
        }
        return $q->order_by_desc('id')->find_one();
    }

    /** The recharge of the other service on the same login that ran in this one's period (a running one first), or null */
    private static function other($tur)
    {
        $o = ORM::for_table('tbl_user_recharges')->where('username', $tur['username'])->where('customer_id', $tur['customer_id'])->where('routers', 'radius')
            ->where_raw(self::service($tur['type']) === 'Hotspot' ? "type <> 'Hotspot'" : "type = 'Hotspot'")
            ->where_raw('TIMESTAMP(expiration, time) > ?', [self::start($tur)])
            ->order_by_expr("status = 'on' DESC")->order_by_desc('id')->find_one();
        return $o ?: null;
    }

    /**
     * When a plan of $other's service ran beside $tur: a list of [from, to]. A renewal moves the recharge's own start, so the purchases
     * say the times before it, each until it ended or the next one took its place
     */
    private static function ran($tur, $other)
    {
        $from = self::start($other);
        $list = [];
        if ($from > self::start($tur) && (int) $tur['customer_id'] > 0) {
            $rows = ORM::for_table('tbl_transactions')->select_many('recharged_on', 'recharged_time', 'expiration', 'time')
                ->where('user_id', $tur['customer_id'])->where('routers', 'radius')
                ->where_raw(self::service($other['type']) === 'Hotspot' ? "type = 'Hotspot'" : "type NOT IN ('Hotspot', 'Balance')")
                ->where_raw('TIMESTAMP(expiration, time) > ? AND TIMESTAMP(recharged_on, recharged_time) < ?', [self::start($tur), $from])
                ->order_by_desc('recharged_on')->order_by_desc('recharged_time')->find_array();
            $next = $from;
            foreach ($rows as $t) {
                $list[] = [self::start($t), min(self::end($t), $next)];
                $next = self::start($t);
            }
        }
        $list[] = [$from, $other['status'] === 'on' ? '9999-12-31 23:59:59' : self::end($other)];
        return $list;
    }

    /** Whether a session is counted for $tur. $alone: no plan of the other service ran when it began */
    private static function counts($tur, $other, $service, $alone)
    {
        if (!$other || $alone || $service === self::service($tur['type'])) {
            return true;
        }
        // it does not tell its service: the newest plan of the time, as DataUsage does
        return $service === '' && (int) $tur['id'] > (int) $other['id'];
    }

    /** [bytes, seconds] used in this recharge's period */
    public static function used($tur)
    {
        $dialled = self::dialledOf($tur);
        $other = self::other($tur);
        $names = $dialled === '' ? [$tur['username']] : [$tur['username'], $dialled];
        $beside = array_map(function ($p) {
            return 'dateAdded BETWEEN ' . ORM::get_db()->quote($p[0]) . ' AND ' . ORM::get_db()->quote($p[1]);
        }, $other ? self::ran($tur, $other) : []);
        $rows = ORM::for_table('rad_acct')->select('username')->select('nasporttype')->select_expr(self::column(), 'service')
            ->select_expr($beside ? 'NOT (' . implode(' OR ', $beside) . ')' : '1', 'alone')
            ->select_expr('COALESCE(SUM(acctinputoctets + acctoutputoctets), 0)', 'bytes')
            ->select_expr('COALESCE(SUM(acctsessiontime), 0)', 'seconds')
            ->where_in('username', $names)
            ->where_raw('dateAdded >= ? AND dateAdded <= ?', [self::start($tur), self::end($tur)])
            ->group_by('username')->group_by('nasporttype')->group_by('alone')->group_by_expr(self::column() === 'service' ? 'rad_acct.service' : 'username')
            ->find_array();
        $bytes = 0;
        $seconds = 0;
        foreach ($rows as $r) {
            if (self::counts($tur, $other, self::ofSession($r, $dialled), (bool) $r['alone'])) {
                $bytes += (int) $r['bytes'];
                $seconds += (int) $r['seconds'];
            }
        }
        return [$bytes, $seconds];
    }

    /** The open sessions that take up one of this plan's shared devices: rows with macaddr */
    public static function open($tur)
    {
        $rows = ORM::for_table('rad_acct')
            ->select('macaddr')->select('username')->select('nasporttype')->select_expr(self::column(), 'service') // not whole accounting rows on every authorize
            ->where_raw(
                "username = ? AND BINARY username = ? AND (acctStatusType = 'Start' OR acctStatusType = 'Interim-Update' OR acctStatusType IS NULL)",
                [$tur['username'], $tur['username']]
            )
            ->find_array();
        if (!$rows || !($other = self::other($tur)) || $other['status'] !== 'on') {
            return $rows;
        }
        // the customer's PPPoE connection is not a device of the Hotspot plan
        $dialled = self::dialledOf($tur);
        return array_values(array_filter($rows, function ($r) use ($tur, $other, $dialled) {
            return RestUsage::counts($tur, $other, RestUsage::ofSession($r, $dialled), false);
        }));
    }

    /** The id of the login's newest running recharge that is (or is not) a Hotspot one, 0 when there is none */
    private static function newest($customer, $hotspot)
    {
        return (int) ORM::for_table('tbl_user_recharges')->where('username', $customer['username'])->where('routers', 'radius')->where('status', 'on')
            ->where_raw($hotspot ? "type = 'Hotspot'" : "type <> 'Hotspot'")->max('id');
    }

    /** Whether a plan of the other service than $plan runs on the same login */
    public static function otherRuns($customer, $plan)
    {
        return self::newest($customer, self::service($plan['type']) !== 'Hotspot') > 0;
    }

    /**
     * A plan is being taken off: its sessions are set to zero. Those of a plan of the other service that still runs are left as they
     * are; one that does not tell its service is this plan's when it is counted for it (counts())
     */
    public static function clear($customer, $plan)
    {
        $mine = self::service($plan['type']);
        $dialled = self::dialled($customer);
        $other = self::newest($customer, $mine !== 'Hotspot');
        $unknown = $other && self::newest($customer, $mine === 'Hotspot') > $other;
        $rows = ORM::for_table('rad_acct')->where_in('username', $dialled === '' ? [$customer['username']] : [$customer['username'], $dialled])->find_many();
        foreach ($rows as $r) {
            if ($other) {
                $service = self::ofSession($r, $dialled);
                if ($service === '' ? !$unknown : $service !== $mine) {
                    continue;
                }
            }
            $r->acctOutputOctets = 0;
            $r->acctInputOctets = 0;
            $r->save();
        }
    }
}
