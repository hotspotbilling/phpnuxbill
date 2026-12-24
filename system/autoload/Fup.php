<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 * 
 *  Maintained by https://t.me/focuslinkstech
 **/

/**
 * Fair Usage Policy: a plan's speed drops once a customer has used a set amount of data in the plan's period, in steps (the
 * first threshold, then any further tiers), and an off-peak window can multiply the speed and leave its traffic uncounted.
 *
 * Settings are kept per plan in tbl_meta (tbl_plans, "fup", JSON). The cron (run()) adds up each active recharge's usage every
 * run, keeps it in tbl_fup (one row per recharge, reset when the recharge starts a new period), and gives the customer the
 * speed of the step reached:
 *  - Radius: an extra group fup_<plan>_<step> (priority 0, so FreeRADIUS reads it instead of the plan's group) holds the speed
 *    for new logins, and a CoA-Request changes the open session's speed without ending it.
 *  - MikrotikHotspot / MikrotikPppoe: the user or secret is moved to a copy of the plan's profile with the new speed
 *    ("<plan> fup<plan id>-<step>", "n" added off-peak), and its open session is ended, as a router only applies a profile's
 *    speed at login.
 * Off-peak traffic left uncounted ("free") counts towards the FUP thresholds only (scope "fup"), or towards the plan's data
 * limit as well (scope "all": the limit is raised by what was used off-peak; a session takes the new limit at its next login).
 */
class Fup
{
    const DEVICES = ['Radius', 'MikrotikHotspot', 'MikrotikPppoe'];

    /** Read once per run (run() clears them): the plans' names, and the FUP groups written */
    private static $planNames = null;
    private static $groupsDone = [];

    /** A plan's settings, or null when it has none (or they are off) */
    public static function forPlan($planId)
    {
        // (read here, not through Meta::get(), which warns when a plan has no setting)
        $row = ORM::for_table('tbl_meta')->select('value')->where('tbl', 'tbl_plans')->where('tbl_id', (int) $planId)->where('name', 'fup')->find_one();
        $cfg = $row ? json_decode((string) $row['value'], true) : null;
        return is_array($cfg) && !empty($cfg['on']) && !empty($cfg['tiers']) ? $cfg : null;
    }

    /**
     * The settings posted by the plan form: [settings or null (off), error message or '']. Nothing is saved here: the
     * controller saves them with save() once the plan itself is saved.
     */
    public static function fromPost()
    {
        if (empty(_post('fup_enabled'))) {
            return [null, ''];
        }
        $num = function ($v) {
            $v = str_replace(',', '.', trim((string) $v));
            return is_numeric($v) ? (float) $v : null;
        };
        $unit = function ($v, $allowed, $default) {
            return in_array($v, $allowed, true) ? $v : $default;
        };
        $tiers = [];
        $err = [];
        $main = [
            'name' => '',
            't' => $num(_post('fup_threshold')), 'tu' => $unit(_post('fup_threshold_unit'), ['MB', 'GB'], 'GB'),
            'd' => $num(_post('fup_down')), 'du' => $unit(_post('fup_down_unit'), ['Kbps', 'Mbps'], 'Mbps'),
            'u' => $num(_post('fup_up')), 'uu' => $unit(_post('fup_up_unit'), ['Kbps', 'Mbps'], 'Mbps'),
        ];
        if (!$main['t'] || $main['t'] <= 0 || !$main['d'] || $main['d'] <= 0 || !$main['u'] || $main['u'] <= 0) {
            $err[] = Lang::T('Fair Usage Policy: enter the threshold, download speed and upload speed (each more than 0).');
        } else {
            $tiers[] = $main;
        }
        $names = (array) ($_POST['fup_tier_name'] ?? []);
        $tierUnits = (array) _post('fup_tier_threshold_unit', []);
        foreach ((array) ($_POST['fup_tier_threshold'] ?? []) as $i => $t) {
            $row = [
                'name' => mb_substr(trim((string) ($names[$i] ?? '')), 0, 40),
                't' => $num($t), 'tu' => $unit($tierUnits[$i] ?? '', ['MB', 'GB'], 'GB'),
                'd' => $num($_POST['fup_tier_down'][$i] ?? ''), 'du' => $unit($_POST['fup_tier_down_unit'][$i] ?? '', ['Kbps', 'Mbps'], 'Mbps'),
                'u' => $num($_POST['fup_tier_up'][$i] ?? ''), 'uu' => $unit($_POST['fup_tier_up_unit'][$i] ?? '', ['Kbps', 'Mbps'], 'Mbps'),
            ];
            if ($row['t'] === null && $row['d'] === null && $row['u'] === null) {
                continue; // a row left empty
            }
            if (!$row['t'] || $row['t'] <= 0 || !$row['d'] || $row['d'] <= 0 || !$row['u'] || $row['u'] <= 0) {
                $err[] = Lang::T('Fair Usage Policy: each tier needs a threshold, a download speed and an upload speed (each more than 0).');
                break;
            }
            $tiers[] = $row;
        }
        // the steps in the order they are reached, the FUP threshold first (the form shows the first one as it); two at the same
        // amount could never both apply
        $first = array_shift($tiers);
        usort($tiers, function ($a, $b) {
            return self::bytes($a) <=> self::bytes($b);
        });
        if ($first) {
            array_unshift($tiers, $first);
        }
        for ($i = 1; $i < count($tiers); $i++) {
            if (self::bytes($tiers[$i]) <= self::bytes($tiers[$i - 1])) {
                $err[] = Lang::T('Fair Usage Policy: each tier needs a higher threshold than the FUP threshold and the tier before it.');
                break;
            }
        }
        $cfg = ['on' => 1, 'tiers' => $tiers, 'night' => ['on' => 0]];
        if (!empty(_post('fup_night'))) {
            $start = trim((string) _post('fup_night_start'));
            $end = trim((string) _post('fup_night_end'));
            $mult = $num(_post('fup_night_multiplier'));
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) || $start === $end) {
                $err[] = Lang::T('Off-peak window: enter a start and an end time that differ.');
            }
            if ($mult === null || $mult < 0.1 || $mult > 10) {
                $err[] = Lang::T('Off-peak window: the speed multiplier must be between 0.1 and 10.');
            }
            $cfg['night'] = [
                'on' => 1, 'start' => $start, 'end' => $end, 'mult' => $mult === null ? 1 : round($mult, 2),
                'free' => empty(_post('fup_night_free')) ? 0 : 1,
                'scope' => _post('fup_night_scope') === 'all' ? 'all' : 'fup',
            ];
        }
        return $err ? [null, implode('<br>', array_unique($err))] : [$cfg, ''];
    }

    /** Save a plan's settings (null turns the policy off for it) */
    public static function save($planId, $cfg)
    {
        if ($cfg === null) {
            // (Meta::delete() cannot remove a row: it deletes through a query, which the ORM refuses)
            ORM::for_table('tbl_meta')->where('tbl', 'tbl_plans')->where('tbl_id', (int) $planId)->where('name', 'fup')->delete_many();
            return;
        }
        Meta::for('tbl_plans')->set((int) $planId, 'fup', json_encode($cfg));
    }

    /** A step's threshold in bytes (decimal units, as the plans' data limits) */
    public static function bytes(array $tier)
    {
        return (int) round((float) $tier['t'] * ($tier['tu'] === 'MB' ? 1e6 : 1e9));
    }

    /** kbit/s */
    private static function kbps($value, $unit)
    {
        return (int) round((float) $value * ($unit === 'Kbps' ? 1 : 1000));
    }

    /** A MikroTik rate-limit (upload/download) from kbit/s */
    public static function rate($upKbps, $downKbps)
    {
        $f = function ($k) {
            $k = max(1, (int) round($k));
            return $k % 1000 === 0 ? ($k / 1000) . 'M' : $k . 'k';
        };
        return $f($upKbps) . '/' . $f($downKbps);
    }

    /** Whether $time falls in the off-peak window (a window past midnight, such as 23:00 to 06:00, included) */
    public static function inWindow(array $night, $time = null)
    {
        if (empty($night['on'])) {
            return false;
        }
        $now = date('H:i', $time ?? time());
        $s = (string) $night['start'];
        $e = (string) $night['end'];
        return $s < $e ? ($now >= $s && $now < $e) : ($now >= $s || $now < $e);
    }

    /** Whether every minute from $from to $to is in the off-peak window (checked minute by minute; never for more than a day) */
    private static function allInWindow(array $night, $from, $to)
    {
        if ($from === false || $from > $to || $to - $from > 86400) {
            return false;
        }
        for ($t = $from; $t < $to; $t += 60) {
            if (!self::inWindow($night, $t)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The share (0 to 1) of the time from $from to $to that lies in the off-peak window: a sample's traffic is split by it, so bytes
     * used before the window started (or after it ended) are not taken for off-peak ones. Checked every minute (more coarsely over a
     * long gap, at most 288 checks)
     */
    private static function windowShare(array $night, $from, $to)
    {
        if ($from === false || $from >= $to) {
            return self::inWindow($night, $to) ? 1.0 : 0.0;
        }
        $step = max(60, (int) ceil(($to - $from) / 288));
        $in = 0;
        $all = 0;
        for ($t = $from; $t < $to; $t += $step) {
            $all++;
            if (self::inWindow($night, $t)) {
                $in++;
            }
        }
        return $all ? (float) ($in / $all) : 0.0;
    }

    /** The plan's own speed in kbit/s [up, down], from its bandwidth; null when it has none */
    private static function baseKbps($plan)
    {
        $bw = ORM::for_table('tbl_bandwidth')->find_one($plan['id_bw']);
        if (!$bw || (float) $bw['rate_up'] <= 0 || (float) $bw['rate_down'] <= 0) {
            return null;
        }
        return [self::kbps($bw['rate_up'], $bw['rate_up_unit']), self::kbps($bw['rate_down'], $bw['rate_down_unit'])];
    }

    /**
     * What a recharge should get now: [step (0 = the plan's speed), rate ('' = the plan's own), key]. $counted: bytes that count
     * towards the thresholds. The off-peak multiplier applies to the step's speed (the plan's speed without its burst at step 0).
     */
    public static function target(array $cfg, $plan, $counted, $night)
    {
        $step = 0;
        foreach ($cfg['tiers'] as $i => $t) {
            if ($counted >= self::bytes($t)) {
                $step = $i + 1;
            }
        }
        $mult = $night && !empty($cfg['night']['on']) ? (float) $cfg['night']['mult'] : 1.0;
        $boost = abs($mult - 1.0) > 0.001;
        if ($step === 0) {
            if (!$boost) {
                return [0, '', '0'];
            }
            $base = self::baseKbps($plan);
            if (!$base) {
                return [0, '', '0'];
            }
            [$up, $down] = $base;
        } else {
            $t = $cfg['tiers'][$step - 1];
            $up = self::kbps($t['u'], $t['uu']);
            $down = self::kbps($t['d'], $t['du']);
        }
        return [$step, self::rate($up * $mult, $down * $mult), $step . ($boost ? 'n' : '')];
    }

    /** The table of each recharge's count (made here too, so a site that has not run the update yet still works) */
    public static function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $db = ORM::get_db();
        if (!$db->query("SHOW TABLES LIKE 'tbl_fup'")->fetch()) {
            $db->exec(self::TABLE_SQL);
        }
        $done = true;
    }

    const TABLE_SQL = "CREATE TABLE IF NOT EXISTS `tbl_fup` (`recharge_id` int NOT NULL, `plan_id` int NOT NULL DEFAULT 0, `username` varchar(191) NOT NULL DEFAULT '', `period` varchar(32) NOT NULL DEFAULT '', `used` bigint unsigned NOT NULL DEFAULT 0, `offpeak` bigint unsigned NOT NULL DEFAULT 0, `last_raw` bigint unsigned NOT NULL DEFAULT 0, `session` varchar(64) NOT NULL DEFAULT '', `step` tinyint unsigned NOT NULL DEFAULT 0, `applied` varchar(64) NOT NULL DEFAULT '', `updated_at` datetime DEFAULT NULL, PRIMARY KEY (`recharge_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

    /** tbl_fup through the ORM: its key is recharge_id (an update by the default "id" would change nothing) */
    private static function table()
    {
        return ORM::for_table('tbl_fup')->use_id_column('recharge_id');
    }

    /** The FUP rows of these recharges, by recharge id (for the Active Plans list) */
    public static function states(array $rechargeIds)
    {
        $ids = array_values(array_filter(array_map('intval', $rechargeIds)));
        if (!$ids) {
            return [];
        }
        try {
            self::ensureTable();
            $out = [];
            foreach (self::table()->where_in('recharge_id', $ids)->find_array() as $r) {
                $out[(int) $r['recharge_id']] = $r;
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * The cron's part: count, choose and apply. $say(string) gets one line per change or problem. Never throws for one customer
     * or one router: each is reported and the rest go on.
     */
    public static function run(callable $say)
    {
        global $_app_stage;
        if (strcasecmp((string) $_app_stage, 'demo') === 0) {
            return;
        }
        self::ensureTable();
        self::$planNames = null;
        self::$groupsDone = [];
        $cfgs = [];
        foreach (ORM::for_table('tbl_meta')->where('tbl', 'tbl_plans')->where('name', 'fup')->find_array() as $m) {
            $c = json_decode((string) $m['value'], true);
            if (is_array($c) && !empty($c['on']) && !empty($c['tiers'])) {
                $cfgs[(int) $m['tbl_id']] = $c;
            }
        }
        $plans = [];
        if ($cfgs) {
            foreach (ORM::for_table('tbl_plans')->where_in('id', array_keys($cfgs))->find_many() as $p) {
                $dev = (string) $p['device'];
                if ($dev === '') {
                    Package::getDevice($p);
                    $dev = (string) $p['device'];
                }
                if (in_array($dev, self::DEVICES, true)) {
                    $plans[(int) $p['id']] = $p;
                }
            }
        }
        $now = time();
        $recharges = [];
        if ($plans) {
            foreach (ORM::for_table('tbl_user_recharges')->where('status', 'on')->where_in('plan_id', array_keys($plans))->find_many() as $r) {
                if (strtotime($r['expiration'] . ' ' . $r['time']) > $now) {
                    $recharges[(int) $r['id']] = $r;
                }
            }
        }
        $states = [];
        foreach (self::table()->find_many() as $s) {
            $states[(int) $s['recharge_id']] = $s;
        }

        // by device, then (MikroTik) by router
        $byDevice = ['Radius' => [], 'MikrotikHotspot' => [], 'MikrotikPppoe' => []];
        foreach ($recharges as $id => $r) {
            $byDevice[(string) $plans[(int) $r['plan_id']]['device']][$id] = $r;
        }
        $ctx = ['cfgs' => $cfgs, 'plans' => $plans, 'states' => $states, 'now' => $now, 'say' => $say, 'counted' => [], 'noReply' => [], 'own' => RadiusAccount::all()];
        if ($byDevice['Radius']) {
            try {
                self::runRadius($byDevice['Radius'], $ctx);
            } catch (Throwable $e) {
                $say('RADIUS: ' . $e->getMessage());
            }
        }
        foreach (['MikrotikHotspot', 'MikrotikPppoe'] as $dev) {
            $byRouter = [];
            foreach ($byDevice[$dev] as $id => $r) {
                $byRouter[(string) $r['routers']][$id] = $r;
            }
            foreach ($byRouter as $router => $list) {
                try {
                    self::runMikrotik($dev, $router, $list, $ctx);
                } catch (Throwable $e) {
                    $say($router . ': ' . $e->getMessage());
                }
            }
        }

        // (read again: a customer can have been moved to another account since the run began)
        $ctx['own'] = RadiusAccount::all();
        foreach ($recharges as $r) {
            $ctx['counted'][self::account($r, $ctx)] = true;
        }

        // rows of recharges that are no longer counted (ended, renewed into another plan, policy turned off): a RADIUS account still
        // in an FUP group is put back on its plan's speed
        $stale = array_diff(array_keys($states), array_keys($recharges));
        if ($stale) {
            $kept = self::restoreStale($stale, $ctx);
            $gone = array_values(array_diff($stale, $kept));
            if ($gone) {
                self::table()->where_in('recharge_id', $gone)->delete_many();
            }
        }
        self::radiusCleanup($byDevice['Radius'], $ctx);
    }

    /**
     * Count one recharge's new traffic. $raw: the device's counter now (bytes); $session: what tells one counter from the next
     * (a PPPoE session's interface; '' when the counter runs on across sessions). $carried: the device's counter when it was not
     * started again with the recharge's new period or plan (a PPPoE session that stays open, a RADIUS plan change in the same period;
     * null when it was, or is unknown). Returns the state row, saved by the caller.
     */
    private static function count($r, $raw, $session, array &$ctx, $carried = null)
    {
        $id = (int) $r['id'];
        $period = $r['recharged_on'] . ' ' . $r['recharged_time'];
        $s = $ctx['states'][$id] ?? null;
        $fresh = !$s || (string) $s['period'] !== $period || (int) $s['plan_id'] !== (int) $r['plan_id'];
        if ($fresh) {
            // a new recharge, or the same one renewed or moved to another plan: counted from nothing. What the device has now is all
            // this period's, unless its counter went on from before (then that is where the count starts, from now)
            $carry = $s && $carried !== null;
            if (!$s) {
                $s = self::table()->create();
                $s->recharge_id = $id;
            }
            $s->period = $period;
            $s->used = 0;
            $s->offpeak = 0;
            $s->last_raw = $carry ? (int) $carried : 0;
            $s->session = $session;
            $s->step = 0;
            $s->applied = $s['applied'] ?? '';
            if ($carry) {
                $s->updated_at = date('Y-m-d H:i:s', $ctx['now']);
            }
            $ctx['states'][$id] = $s;
        }
        $s->plan_id = (int) $r['plan_id'];
        $s->username = (string) $r['username'];
        if ($raw === null) {
            return $s; // nothing could be read: the count stays as it was (a new row keeps no count time until it is counted)
        }
        $last = (int) $s['last_raw'];
        // a counter that went back (the user was made again, a new session) starts over: all of it is new traffic
        $delta = ((string) $s['session'] !== (string) $session || $raw < $last) ? $raw : $raw - $last;
        $cfg = $ctx['cfgs'][(int) $r['plan_id']];
        $s->used = (int) $s['used'] + $delta;
        // the part of it used off-peak: by the share of the time since the last count that lies in the window. (What a first count
        // finds was used at times nobody knows: it counts, as traffic outside the window does, unless the whole time since the
        // period started lies in one off-peak window. A row never counted yet, as one whose first reads failed, has no count time)
        if (!empty($cfg['night']['free'])) {
            if ($fresh || empty($s['updated_at'])) {
                $share = self::allInWindow($cfg['night'], strtotime($period), $ctx['now']) ? 1.0 : 0.0;
            } else {
                $share = self::windowShare($cfg['night'], $s['updated_at'] ? strtotime((string) $s['updated_at']) : false, $ctx['now']);
            }
            $s->offpeak = min((int) $s['used'], (int) $s['offpeak'] + (int) round($delta * $share));
        }
        $s->last_raw = $raw;
        $s->session = $session;
        $s->updated_at = date('Y-m-d H:i:s', $ctx['now']); // the time of the last count (not of a run that could read nothing)
        return $s;
    }

    /** Whether count() has just made the row (nothing was applied for it yet) */
    private static function isFresh($s)
    {
        return $s->is_new();
    }

    /** Bytes that count towards the thresholds */
    private static function counted($s, array $cfg)
    {
        return max(0, (int) $s['used'] - (!empty($cfg['night']['free']) ? (int) $s['offpeak'] : 0));
    }

    /** The plan's data limit in bytes for this customer (as the device writes it), null when it has none */
    private static function hasDataLimit($plan)
    {
        return $plan['type'] === 'Hotspot' && $plan['typebp'] === 'Limited' && in_array($plan['limit_type'], ['Data_Limit', 'Both_Limit'], true);
    }

    private static function dataLimit($plan, $customer, $device)
    {
        if (!self::hasDataLimit($plan)) {
            return null;
        }
        $bytes = ($plan['data_unit'] == 'GB') ? $plan['data_limit'] . '000000000' : $plan['data_limit'] . '000000';
        return (int) customer_data_limit($bytes, $customer, $plan, $device);
    }

    private static function customerOf($r)
    {
        return (int) $r['customer_id'] === 0 ? Package::voucherCustomer($r) : ORM::for_table('tbl_customers')->find_one($r['customer_id']);
    }

    /**
     * The data limit the account should have now ($limit: the plan's; $current: what the device has), or null to leave it: raised by
     * the off-peak traffic while that is left out of the limit (scope "all"). Once it is no longer left out (the setting changed, or
     * the policy was turned off for the plan, $cfg null), a limit raised this way goes back to the plan's
     */
    private static function limitWanted($limit, $current, $s, $cfg)
    {
        $offpeak = (int) $s['offpeak'];
        if ($cfg && !empty($cfg['night']['free']) && ($cfg['night']['scope'] ?? 'fup') === 'all') {
            return $limit + $offpeak;
        }
        $current = (int) $current;
        return ($offpeak > 0 && $current > $limit && $current <= $limit + $offpeak) ? $limit : null;
    }

    private static function stepLog($r, $s, $target, array $cfg, array $ctx)
    {
        [$step, $rate] = $target;
        $gb = number_format(self::counted($s, $cfg) / 1e9, 2);
        $line = $r['username'] . ' [' . $r['namebp'] . ']: ' . ($rate === '' ? 'back to the plan\'s speed' : 'speed ' . $rate)
            . ($step > 0 ? ' (FUP step ' . $step . ', ' . $gb . ' GB counted)' : ($rate !== '' ? ' (off-peak)' : ''));
        ($ctx['say'])($line);
        if ((int) $s['step'] !== $step) {
            _log('[FUP] ' . $line, 'FUP', (int) $r['customer_id']);
        }
    }

    // ---------------------------------------------------------------- RADIUS

    private static function radiusDevice()
    {
        static $dev = null;
        if ($dev === null) {
            require_once Package::getDevice(['device' => 'Radius']);
            $dev = new Radius();
        }
        return $dev;
    }

    /** The FreeRADIUS account a recharge is in, as read into $ctx: a PPPoE one may have its own (RadiusAccount) */
    private static function account($r, array $ctx)
    {
        return (string) (RadiusAccount::isDial($r['type']) ? $ctx['own'][(int) $r['customer_id']] ?? $r['username'] : $r['username']);
    }

    /** account(), read now: under the customer's lock it stays so */
    private static function accountNow($r)
    {
        return RadiusAccount::now(['id' => (int) $r['customer_id'], 'username' => $r['username']], $r['type']);
    }

    private static function runRadius(array $list, array &$ctx)
    {
        $dev = self::radiusDevice();
        // the open sessions' new speed (CoA) is sent for at most this long in a run: a router that does not answer holds each request
        // for seconds, and the rest are sent at the next run (new logins already get the speed from the group). A router that gave
        // no reply is not sent to again in this run
        $coaUntil = time() + 120;
        $coaLate = false;
        $noReply = &$ctx['noReply'];
        // an account's recharges are handled together (one username can have more than one plan with a policy): it has one FUP group
        // and one speed, the slowest of theirs
        $byUser = [];
        foreach ($list as $r) {
            $byUser[self::account($r, $ctx)][] = $r;
        }
        foreach ($byUser as $user => $rs) {
            $user = (string) $user;
            // a plan change of the customer (a recharge) holds this lock: this account waits for the next run instead of being given
            // the old plan's group or speed after it (a voucher's recharge is never changed)
            $cids = array_values(array_unique(array_filter(array_map(function ($r) {
                return (int) $r['customer_id'];
            }, $rs))));
            sort($cids);
            $locked = [];
            foreach ($cids as $cid) {
                if (!Package::passwordLock($cid, true, 0)) {
                    break;
                }
                $locked[] = $cid;
            }
            try {
                if (count($locked) !== count($cids)) {
                    continue;
                }
                // read again under the lock: turned off, moved to another plan or renewed since the run began, it is left alone; in
                // another account now, it is counted there at the next run (its usage went with it: Radius::recount())
                $rs = array_filter($rs, function ($r) use ($user) {
                    return self::sameRecharge($r) && self::accountNow($r) === $user;
                });
                if (!$rs) {
                    continue;
                }
                // the account's bytes in its sessions (the Radius device clears them when a plan starts, and a sync keeps only this
                // period's), its FUP groups and the saved counts, all of now: a move or a renewal has changed them together
                $sum = $dev->getTableAcct()->select_expr('COALESCE(SUM(acctinputoctets + acctoutputoctets), 0)', 'b')->where('username', $user)->find_one();
                $raw = $sum ? (int) $sum['b'] : 0;
                $have = array_column($dev->getTableUserPackage()->where('username', $user)->where_like('groupname', 'fup\_%')->find_array(), 'groupname');
                foreach ($rs as $r) {
                    unset($ctx['states'][(int) $r['id']]);
                }
                foreach (self::table()->where_in('recharge_id', array_map('intval', array_column($rs, 'id')))->find_many() as $s) {
                    $ctx['states'][(int) $s['recharge_id']] = $s;
                }
                $items = [];
                foreach ($rs as $r) {
                    $plan = $ctx['plans'][(int) $r['plan_id']];
                    $cfg = $ctx['cfgs'][(int) $r['plan_id']];
                    // the sessions' bytes are cleared when a plan starts (a new period), not when the plan of the period is changed
                    $prev = $ctx['states'][(int) $r['id']] ?? null;
                    $samePeriod = $prev && (string) $prev['period'] === $r['recharged_on'] . ' ' . $r['recharged_time'];
                    $s = self::count($r, $raw, '', $ctx, $samePeriod ? $raw : null);
                    $target = self::target($cfg, $plan, self::counted($s, $cfg), self::inWindow($cfg['night'], $ctx['now']));
                    $items[] = [$r, $plan, $cfg, $s, $target];
                }
                if (!$items) {
                    continue;
                }
                $pick = null;
                foreach ($items as $it) {
                    if ($it[4][1] !== '' && ($pick === null || self::downKbps($dev, $it[4][1]) < self::downKbps($dev, $pick[4][1]))) {
                        $pick = $it;
                    }
                }
                [$r, $plan, $cfg, $s, $target] = $pick ?: $items[0];
                $rate = $pick ? $target[1] : '';
                $want = $pick ? 'fup_' . (int) $plan['id'] . '_' . $target[2] : null;
                if ($want !== null) {
                    self::radiusGroup($dev, $want, $rate);
                }
                // (a plan applied again, a Sync say, takes the account out of its FUP group: it is put back, and the speed sent again)
                $regroup = $have !== ($want ? [$want] : []);
                if ($regroup) {
                    $dev->getTableUserPackage()->where_equal('username', $user)->where_like('groupname', 'fup\_%')->delete_many();
                    if ($want !== null) {
                        $g = $dev->getTableUserPackage()->create();
                        $g->username = $user;
                        $g->groupname = $want;
                        $g->priority = 0; // read before the plan's group, which FreeRADIUS then skips
                        $g->save();
                    }
                }
                $send = $regroup && $want !== null;
                foreach ($items as $it) {
                    $send = $send || (string) $it[3]['applied'] !== $rate;
                }
                $res = true;
                if ($send) {
                    // the open session's speed changes now; new logins already get it from the group
                    $plain = $rate === '' ? $dev->bandwidthRate(self::customerOf($r), $plan) : $rate;
                    $late = time() >= $coaUntil;
                    $res = $plain && !$late ? $dev->coaRate($user, $plain, $noReply) : null;
                    self::stepLog($r, $s, [$target[0], $rate], $cfg, $ctx);
                    if ($late) {
                        if (!$coaLate) {
                            ($ctx['say'])('RADIUS: the time for changing open sessions in this run is used up; the rest are changed at the next run.');
                            $coaLate = true;
                        }
                        $res = false; // not applied yet: sent at the next run
                    } elseif ($res === false) {
                        // not recorded as applied, so the next run sends it again (the group is already right: it is not written again)
                        ($ctx['say'])($user . ': the router did not take the new speed for an open session (CoA); it is sent again at the next run, and applies at the next login.');
                    }
                }
                foreach ($items as [$r1, $plan1, $cfg1, $s1, $target1]) {
                    $s1->applied = $res === false ? ((string) $s1['applied'] === $rate ? '' : $s1['applied']) : $rate;
                    $s1->step = $target1[0];
                    $s1->save();
                    // off-peak traffic left out of the data limit too: the limit is raised by it (and put back once it is not)
                    self::radiusLimit($dev, $r1, $plan1, $s1, $cfg1);
                }
            } catch (Throwable $e) {
                ($ctx['say'])($user . ': ' . $e->getMessage());
            } finally {
                foreach ($locked as $cid) {
                    Package::passwordLock($cid, false);
                }
            }
        }
    }

    /** A speed's download part in kbit/s (to compare two speeds) */
    private static function downKbps($dev, $rate)
    {
        $parts = explode('/', explode(' ', trim((string) $rate))[0]);
        return (int) $dev->stringToInteger(strtoupper($parts[1] ?? $parts[0])) / 1000;
    }

    /** The account's Max-Data, as limitWanted() says */
    private static function radiusLimit($dev, $r, $plan, $s, $cfg)
    {
        if (!self::hasDataLimit($plan) || !($customer = self::customerOf($r))) {
            return;
        }
        $limit = self::dataLimit($plan, $customer, 'Radius');
        $row = $dev->getTableCustomer()->where_equal('username', (string) $r['username'])->where_equal('attribute', 'Max-Data')->find_one();
        $want = $row ? self::limitWanted($limit, $row['value'], $s, $cfg) : null;
        if ($want !== null && (string) $row['value'] !== (string) $want) {
            $row->value = (string) $want;
            $row->save();
        }
    }

    /** An FUP group's reply: the speed, written the way the Radius device writes a plan's */
    private static function radiusGroup($dev, $group, $rate)
    {
        if ((self::$groupsDone[$group] ?? null) === $rate) {
            return;
        }
        $down = (int) $dev->stringToInteger(strtoupper(explode('/', $rate)[1]));
        foreach (['Mikrotik-Rate-Limit' => $rate, 'Ascend-Data-Rate' => $down, 'Ascend-Xmit-Rate' => $down] as $attr => $value) {
            $row = $dev->getTablePackage()->where_equal('groupname', $group)->where_equal('attribute', $attr)->find_one();
            if (!$row) {
                $row = $dev->getTablePackage()->create();
                $row->groupname = $group;
                $row->attribute = $attr;
            }
            if ((string) $row['value'] !== (string) $value || (string) $row['op'] !== ':=') {
                $row->op = ':=';
                $row->value = (string) $value;
                $row->save();
            }
        }
        self::$groupsDone[$group] = $rate;
    }

    /** RADIUS accounts left in an FUP group whose recharge is no longer counted: back on their plan's speed */
    private static function radiusCleanup(array $counted, array $ctx)
    {
        try {
            $keep = [];
            foreach ($counted as $r) {
                $keep[self::account($r, $ctx)] = true;
            }
            $dev = self::radiusDevice();
            foreach ($dev->getTableUserPackage()->where_like('groupname', 'fup\_%')->find_many() as $g) {
                if (!isset($keep[(string) $g['username']])) {
                    ($ctx['say'])($g['username'] . ': FUP group removed (no plan with a Fair Usage Policy is active for it)');
                    $g->delete();
                }
            }
        } catch (Throwable $e) {
            // no RADIUS database here
        }
    }

    // ---------------------------------------------------------------- MikroTik

    private static function runMikrotik($dev, $router, array $list, array &$ctx)
    {
        $row = ORM::for_table('tbl_routers')->where('name', $router)->find_one();
        if (!$row || !$row['enabled']) {
            return;
        }
        [$c, $why] = RouterApi::connect($row['ip_address'], $row['username'], $row['password'], 5);
        if (!$c) {
            ($ctx['say'])($router . ': ' . $why);
            return;
        }
        $until = RouterApi::now() + 60;
        $hs = $dev === 'MikrotikHotspot';
        // one read of each list for the whole router
        $profiles = [];
        foreach (RouterApi::rows($c, $hs ? '/ip/hotspot/user/profile/print' : '/ppp/profile/print', array_merge(['.id', 'name', 'rate-limit'], self::COPIED[$hs ? 'hs' : 'ppp']), $until) as $p) {
            $profiles[(string) $p['name']] = $p;
        }
        $users = [];
        if ($hs) {
            // a user's total is its ended sessions' bytes (on the user) and its open ones' (on the session). A session that ends while
            // these are read moves from one to the other: the sessions are read before and after the users, and a user whose
            // sessions differ between the two reads is not counted in this run (its total would be short, or have that session twice)
            $before = RouterApi::rows($c, '/ip/hotspot/active/print', ['.id', 'user', 'bytes-in', 'bytes-out'], $until);
            foreach (RouterApi::rows($c, '/ip/hotspot/user/print', ['.id', 'name', 'profile', 'bytes-in', 'bytes-out', 'limit-bytes-total'], $until) as $u) {
                $users[(string) $u['name']] = $u + ['raw' => (int) $u['bytes-in'] + (int) $u['bytes-out'], 'sessions' => [], 'was' => [], 'unsure' => false];
            }
            foreach ($before as $a) {
                if (isset($users[(string) $a['user']])) {
                    $users[(string) $a['user']]['raw'] += (int) $a['bytes-in'] + (int) $a['bytes-out'];
                    $users[(string) $a['user']]['was'][] = $a['.id'];
                }
            }
            foreach (RouterApi::rows($c, '/ip/hotspot/active/print', ['.id', 'user'], $until) as $a) {
                if (isset($users[(string) $a['user']])) {
                    $users[(string) $a['user']]['sessions'][] = $a['.id'];
                }
            }
            foreach ($users as $n => $u) {
                $users[$n]['unsure'] = $u['was'] !== $u['sessions'];
            }
        } else {
            foreach (RouterApi::rows($c, '/ppp/secret/print', ['.id', 'name', 'profile'], $until) as $u) {
                $users[(string) $u['name']] = $u + ['raw' => 0, 'session' => '', 'sessions' => []];
            }
            foreach (RouterApi::rows($c, '/ppp/active/print', ['.id', 'name'], $until) as $a) {
                if (isset($users[(string) $a['name']])) {
                    $users[(string) $a['name']]['sessions'][] = $a['.id'];
                }
            }
            // a session's traffic is on its dynamic interface, <pppoe-NAME>, which is made afresh for each session
            foreach (RouterApi::rows($c, '/interface/print', ['.id', 'name', 'rx-byte', 'tx-byte'], $until, [], ['type' => 'pppoe-in']) as $i) {
                if (preg_match('/^<pppoe-(.+)>$/', (string) $i['name'], $m) && isset($users[$m[1]])) {
                    $users[$m[1]]['raw'] = (int) $i['rx-byte'] + (int) $i['tx-byte'];
                    $users[$m[1]]['session'] = (string) $i['.id'];
                }
            }
        }
        foreach ($list as $r) {
            // as for RADIUS: a recharge of the customer under way holds the lock, and this one waits for the next run
            $cid = (int) $r['customer_id'];
            if ($cid > 0 && !Package::passwordLock($cid, true, 0)) {
                continue;
            }
            try {
                if (!self::sameRecharge($r, true)) {
                    continue;
                }
                $plan = $ctx['plans'][(int) $r['plan_id']];
                $cfg = $ctx['cfgs'][(int) $r['plan_id']];
                $customer = self::customerOf($r);
                if (!$customer) {
                    continue;
                }
                $name = !$hs && !empty($customer['pppoe_username']) ? (string) $customer['pppoe_username'] : (string) $r['username'];
                $u = $users[$name] ?? null;
                if (!$u) {
                    continue; // not on the router (yet): nothing to count or change
                }
                // a counter that goes on from before a renewal or plan change: the hotspot user's sessions, a PPPoE session left open
                $open = $hs || $u['session'] !== '';
                $s = self::count($r, $hs ? ($u['unsure'] ? null : $u['raw']) : ($open ? $u['raw'] : null), $hs ? '' : $u['session'], $ctx, $open ? $u['raw'] : null);
                if (!$hs && $u['session'] === '') {
                    $s->session = ''; // offline: the next session's counter starts from nothing
                    $s->last_raw = 0;
                }
                $night = self::inWindow($cfg['night'], $ctx['now']);
                $target = self::target($cfg, $plan, self::counted($s, $cfg), $night);
                [$step, $rate, $key] = $target;
                $base = (string) $plan['name_plan'];
                $want = $rate === '' ? $base : self::profileName($plan, $key);
                $now = (string) $u['profile'];
                // only a user on this plan's profile (or one of this plan's FUP copies) is moved: one an admin put elsewhere is left alone,
                // and has no FUP speed (moved back to the plan's profile, it is counted and moved from there)
                $ours = $now === $base || self::isFupProfile($plan, $now);
                if (!$ours) {
                    $s->applied = '';
                    $s->step = 0;
                    $s->save();
                    continue;
                }
                // applied: the speed the open sessions have. It differs from the one wanted after a move whose sessions could not be
                // ended: those are ended at the next run
                $restart = false;
                $move = $now !== $want;
                if (!$move && $want !== $base) {
                    $restart = self::mikrotikProfile($c, $hs, $profiles, $base, $want, $rate, $until); // the copy's speed was changed (the plan's settings were edited)
                }
                $restart = $restart || $move || (!self::isFresh($s) && (string) $s['applied'] !== $rate); // (or a restart that did not go through before)
                $limitTo = null;
                if ($hs && self::hasDataLimit($plan)) {
                    $limitTo = self::limitWanted(self::dataLimit($plan, $customer, 'MikrotikHotspot'), $u['limit-bytes-total'], $s, $cfg);
                    $limitTo = $limitTo !== null && (string) $u['limit-bytes-total'] !== (string) $limitTo ? $limitTo : null;
                }
                // before the user is changed: read again, it is left for the next run if it was changed since the lists were read
                // (removed and made again by a recharge, moved to another profile)
                if (($restart || $limitTo !== null) && !self::sameUser($c, $hs, $name, $u, $until)) {
                    continue;
                }
                if ($move) {
                    if ($want !== $base) {
                        self::mikrotikProfile($c, $hs, $profiles, $base, $want, $rate, $until);
                    }
                    RouterApi::run($c, $hs ? '/ip/hotspot/user/set' : '/ppp/secret/set', ['numbers' => $u['.id'], 'profile' => $want], $until);
                    self::stepLog($r, $s, $target, $cfg, $ctx);
                }
                if ($restart && !self::endSessions($c, $hs, $u, $s, $until)) {
                    ($ctx['say'])($router . ' ' . $r['username'] . ': an open session could not be ended; it keeps the old speed until it is ended at the next run.');
                } else {
                    $s->applied = $rate;
                }
                $s->step = $step;
                $s->save();
                if ($limitTo !== null) {
                    RouterApi::run($c, '/ip/hotspot/user/set', ['numbers' => $u['.id'], 'limit-bytes-total' => (string) $limitTo], $until);
                }
            } catch (Throwable $e) {
                ($ctx['say'])($router . ' ' . $r['username'] . ': ' . $e->getMessage());
            } finally {
                if ($cid > 0) {
                    Package::passwordLock($cid, false);
                }
            }
        }
    }

    /**
     * Whether a recharge read at the start of the run is still the same now (under the customer's lock): on, on the same plan, in the
     * same period and ($router) on the same router
     */
    private static function sameRecharge($r, $router = false)
    {
        $now = ORM::for_table('tbl_user_recharges')->find_one($r['id']);
        return $now && $now['status'] === 'on' && (int) $now['plan_id'] === (int) $r['plan_id']
            && (string) $now['username'] === (string) $r['username']
            && $now['recharged_on'] . ' ' . $now['recharged_time'] === $r['recharged_on'] . ' ' . $r['recharged_time']
            && (!$router || (string) $now['routers'] === (string) $r['routers']);
    }

    /** Whether the router's user of this name is still the one read at the start of the run (the same item, on the same profile) */
    private static function sameUser($c, $hs, $name, array $u, $until)
    {
        $rows = RouterApi::rows($c, $hs ? '/ip/hotspot/user/print' : '/ppp/secret/print', ['.id', 'profile'], $until, [], ['name' => $name]);
        return count($rows) === 1 && (string) $rows[0]['.id'] === (string) $u['.id'] && (string) $rows[0]['profile'] === (string) $u['profile'];
    }

    /** The name of an FUP copy of a plan's profile ($key: the step, "n" added off-peak): the plan's id makes it this plan's own */
    private static function profileName($plan, $key)
    {
        return (string) $plan['name_plan'] . ' fup' . (int) $plan['id'] . '-' . $key;
    }

    /**
     * Whether a profile name is one of this plan's FUP copies: "<name> fup<plan id>-<step>", by the plan's id and that exact ending,
     * so a copy made before the plan was renamed (it carries the old name) is still known, and the user moves to the new name's
     * copy. A plan's own profile (a plan of that name) is never taken for one.
     */
    private static function isFupProfile($plan, $name)
    {
        return preg_match('/^.+ fup' . (int) $plan['id'] . '-\d+n?$/', (string) $name) === 1 && !isset(self::planNames()[(string) $name]);
    }

    /** The names of all plans (read once per run) */
    private static function planNames()
    {
        if (self::$planNames === null) {
            self::$planNames = [];
            foreach (ORM::for_table('tbl_plans')->select('name_plan')->find_array() as $p) {
                self::$planNames[(string) $p['name_plan']] = true;
            }
        }
        return self::$planNames;
    }

    /**
     * End a user's open sessions (a profile's speed is applied at login; PPPoE dials again at once). Returns false when one could
     * not be removed (it goes on at the old speed): the caller tries again at the next run, and a PPPoE session's count keeps its
     * baseline, so the session that is still running is not counted again.
     */
    private static function endSessions($c, $hs, array $u, $s, $until)
    {
        $ok = true;
        foreach ($u['sessions'] as $sid) {
            try {
                RouterApi::run($c, $hs ? '/ip/hotspot/active/remove' : '/ppp/active/remove', ['numbers' => $sid], $until);
            } catch (Throwable $e) {
                if (stripos($e->getMessage(), 'no such item') === false) {
                    $ok = false; // (no such item: it had already ended)
                }
            }
        }
        if ($ok && !$hs && $s) {
            $s->session = '';
            $s->last_raw = 0;
        }
        return $ok;
    }

    /**
     * The settings of a plan's profile that its FUP copies follow (the ones PHPNuxBill writes: the plan's shared users and
     * scripts, the PPPoE pool), besides the speed, which is the copy's own. The scripts may be emptied; an address is never
     */
    const COPIED = ['hs' => ['shared-users', 'on-login', 'on-logout'], 'ppp' => ['local-address', 'remote-address', 'on-up', 'on-down']];
    const MAY_BE_EMPTY = ['on-login', 'on-logout', 'on-up', 'on-down'];

    /**
     * The FUP copy of a plan's profile, made from it (copy-from) with the step's speed; the speed is kept up to date, and so are
     * the plan profile's other settings (COPIED: a plan edited after the copy was made, such as a new pool or script). Returns
     * whether the copy's speed was changed in this run (its users then sign in again to take it). A profile of that name that is
     * a plan's own (a plan was given the name) is never touched.
     */
    private static function mikrotikProfile($c, $hs, array &$profiles, $base, $name, $rate, $until)
    {
        if (isset(self::planNames()[$name])) {
            throw new Exception(Lang::T('A plan has the name of a Fair Usage Policy profile, which is left alone') . ': ' . $name);
        }
        $menu = $hs ? '/ip/hotspot/user/profile' : '/ppp/profile';
        if (!isset($profiles[$name])) {
            if (!isset($profiles[$base])) {
                throw new Exception(Lang::T('The plan\'s profile is not on the router') . ': ' . $base);
            }
            RouterApi::run($c, $menu . '/add', ['copy-from' => $profiles[$base]['.id'], 'name' => $name, 'rate-limit' => $rate], $until);
            $profiles[$name] = ['.id' => $name, 'name' => $name, 'rate-limit' => $rate, 'synced' => true] + $profiles[$base];
        } elseif (empty($profiles[$name]['synced'])) {
            // once per run for each copy
            $set = [];
            if ((string) $profiles[$name]['rate-limit'] !== $rate) {
                $set['rate-limit'] = $rate;
            }
            if (isset($profiles[$base])) {
                foreach (self::COPIED[$hs ? 'hs' : 'ppp'] as $f) {
                    $v = (string) ($profiles[$base][$f] ?? '');
                    if ($v !== (string) ($profiles[$name][$f] ?? '') && ($v !== '' || in_array($f, self::MAY_BE_EMPTY, true))) {
                        $set[$f] = $v;
                    }
                }
            }
            if ($set) {
                RouterApi::run($c, $menu . '/set', ['numbers' => $profiles[$name]['.id']] + $set, $until);
                $profiles[$name] = $set + $profiles[$name];
            }
            $profiles[$name]['synced'] = true;
            // a new speed: for every user of it in this run, not only the first (the other settings apply at the next login anyway)
            $profiles[$name]['changed'] = isset($set['rate-limit']);
        } elseif ((string) $profiles[$name]['rate-limit'] !== $rate) {
            RouterApi::run($c, $menu . '/set', ['numbers' => $profiles[$name]['.id'], 'rate-limit' => $rate], $until);
            $profiles[$name]['rate-limit'] = $rate;
            $profiles[$name]['changed'] = true;
        }
        return !empty($profiles[$name]['changed']);
    }

    /**
     * Recharges whose count is dropped (the run no longer counts them) but that are still active on the same plan, such as a plan
     * whose policy was turned off: a MikroTik user on one of its FUP copies goes back to the plan's profile, a raised data limit
     * goes back to the plan's, and a RADIUS session gets the plan's speed again. Returns the ids whose rows are kept, to try again
     * at the next run (a router that could not be reached).
     */
    private static function restoreStale(array $ids, array $ctx)
    {
        $kept = [];
        $byRouter = [];
        foreach (ORM::for_table('tbl_user_recharges')->where_in('id', $ids)->where('status', 'on')->find_many() as $r) {
            $s = $ctx['states'][(int) $r['id']] ?? null;
            if (!$s || (int) $r['plan_id'] !== (int) $s['plan_id'] || strtotime($r['expiration'] . ' ' . $r['time']) <= $ctx['now']) {
                continue; // ended, or on another plan now: the device has already set it up for that
            }
            $plan = ORM::for_table('tbl_plans')->find_one($r['plan_id']);
            if (!$plan) {
                continue;
            }
            $dev = (string) $plan['device'];
            if ($dev === '') {
                Package::getDevice($plan);
                $dev = (string) $plan['device'];
            }
            $cfg = self::forPlan($plan['id']);
            $cid = (int) $r['customer_id'];
            $locked = false;
            try {
                if ($dev === 'Radius') {
                    // under the customer's lock, as in runRadius(): a recharge under way is left to it, and this is tried at the next run
                    if ($cid > 0 && !($locked = Package::passwordLock($cid, true, 0))) {
                        $kept[] = (int) $r['id'];
                        continue;
                    }
                    $now = ORM::for_table('tbl_user_recharges')->find_one($r['id']);
                    if (!$now || $now['status'] !== 'on' || (int) $now['plan_id'] !== (int) $s['plan_id']) {
                        continue;
                    }
                    $rad = self::radiusDevice();
                    self::radiusLimit($rad, $r, $plan, $s, $cfg);
                    // (not while another counted recharge of the username keeps it in an FUP group). Its FUP group is removed by
                    // radiusCleanup(), so new logins get the plan's speed; a session the router did not change is tried again
                    $account = self::accountNow($r);
                    if ((string) $s['applied'] !== '' && !isset($ctx['counted'][$account]) && ($customer = self::customerOf($r)) && ($plain = $rad->bandwidthRate($customer, $plan))
                        && $rad->coaRate($account, $plain, $ctx['noReply']) === false) {
                        ($ctx['say'])($r['username'] . ': the router did not take the plan\'s speed for an open session (CoA); it is sent again at the next run.');
                        $kept[] = (int) $r['id'];
                    }
                } elseif ($dev === 'MikrotikHotspot' || $dev === 'MikrotikPppoe') {
                    $byRouter[$dev . "\n" . $r['routers']][] = [$r, $plan, $s, $cfg];
                }
            } catch (Throwable $e) {
                ($ctx['say'])($r['username'] . ': ' . $e->getMessage());
                $kept[] = (int) $r['id'];
            } finally {
                if ($locked) {
                    Package::passwordLock($cid, false);
                }
            }
        }
        foreach ($byRouter as $key => $list) {
            [$dev, $router] = explode("\n", $key, 2);
            $hs = $dev === 'MikrotikHotspot';
            try {
                $row = ORM::for_table('tbl_routers')->where('name', $router)->find_one();
                if (!$row) {
                    continue; // the router is gone: nothing left to put back
                }
                if (!$row['enabled']) {
                    // kept until it is turned on again
                    foreach ($list as $one) {
                        $kept[] = (int) $one[0]['id'];
                    }
                    continue;
                }
                [$c, $why] = RouterApi::connect($row['ip_address'], $row['username'], $row['password'], 5);
                if (!$c) {
                    throw new Exception($why);
                }
                $until = RouterApi::now() + 60;
                $users = [];
                foreach (RouterApi::rows($c, $hs ? '/ip/hotspot/user/print' : '/ppp/secret/print', ['.id', 'name', 'profile', 'limit-bytes-total'], $until) as $u) {
                    $users[(string) $u['name']] = $u + ['sessions' => []];
                }
                foreach (RouterApi::rows($c, $hs ? '/ip/hotspot/active/print' : '/ppp/active/print', ['.id', $hs ? 'user' : 'name'], $until) as $a) {
                    $who = (string) ($hs ? $a['user'] : $a['name']);
                    if (isset($users[$who])) {
                        $users[$who]['sessions'][] = $a['.id'];
                    }
                }
            } catch (Throwable $e) {
                ($ctx['say'])($router . ': ' . $e->getMessage());
                foreach ($list as $one) {
                    $kept[] = (int) $one[0]['id'];
                }
                continue;
            }
            foreach ($list as [$r, $plan, $s, $cfg]) {
                $cid = (int) $r['customer_id'];
                if ($cid > 0 && !Package::passwordLock($cid, true, 0)) {
                    $kept[] = (int) $r['id'];
                    continue;
                }
                try {
                    // read again under the lock: ended or moved to another plan or router since, the device has set it up for that
                    $now = ORM::for_table('tbl_user_recharges')->find_one($r['id']);
                    if (!$now || $now['status'] !== 'on' || (int) $now['plan_id'] !== (int) $s['plan_id'] || (string) $now['routers'] !== (string) $r['routers']) {
                        continue;
                    }
                    $customer = self::customerOf($r);
                    $name = !$hs && $customer && !empty($customer['pppoe_username']) ? (string) $customer['pppoe_username'] : (string) $r['username'];
                    $u = $users[$name] ?? null;
                    if (!$u) {
                        continue;
                    }
                    if (!self::sameUser($c, $hs, $name, $u, $until)) {
                        $kept[] = (int) $r['id']; // changed since it was read: tried again at the next run
                        continue;
                    }
                    $back = self::isFupProfile($plan, $u['profile']);
                    if ($back) {
                        RouterApi::run($c, $hs ? '/ip/hotspot/user/set' : '/ppp/secret/set', ['numbers' => $u['.id'], 'profile' => (string) $plan['name_plan']], $until);
                        ($ctx['say'])($r['username'] . ' [' . $r['namebp'] . ']: back to the plan\'s speed (no Fair Usage Policy now)');
                    }
                    // the sessions still at an FUP speed are ended (again, at the next run, if that did not go through)
                    if (($back || (string) $s['applied'] === 'x') && !self::endSessions($c, $hs, $u, null, $until)) {
                        $s->applied = 'x'; // (kept: not '' until its sessions are ended)
                        $s->save();
                        $kept[] = (int) $r['id'];
                    }
                    if ($hs && $customer && self::hasDataLimit($plan)) {
                        $w = self::limitWanted(self::dataLimit($plan, $customer, 'MikrotikHotspot'), $u['limit-bytes-total'], $s, $cfg);
                        if ($w !== null && (string) $u['limit-bytes-total'] !== (string) $w) {
                            RouterApi::run($c, '/ip/hotspot/user/set', ['numbers' => $u['.id'], 'limit-bytes-total' => (string) $w], $until);
                        }
                    }
                } catch (Throwable $e) {
                    ($ctx['say'])($router . ' ' . $r['username'] . ': ' . $e->getMessage());
                    $kept[] = (int) $r['id'];
                } finally {
                    if ($cid > 0) {
                        Package::passwordLock($cid, false);
                    }
                }
            }
        }
        return $kept;
    }
}
