<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Maintained by https://t.me/focuslinkstech
 **/

/**
 * Data usage: how much every customer with an active Hotspot or PPPoE plan uploads and downloads, added up by the cron (run())
 * and kept in this database, so nothing a router forgets (a reboot, a renewed account, a cleared RADIUS session) lowers it.
 *
 *  - tbl_data_usage: the totals per day and customer (chart, report).
 *  - tbl_data_usage_period: the totals of each recharge's present period ("used this period").
 *  - tbl_data_usage_counter: what each counter showed at the last count. Only the difference is added; a counter that went back
 *    started again from nothing, so all it shows is new.
 *
 * A customer's Hotspot and PPPoE plans on RADIUS share one login: each session is counted for the plan of its own service (kind()).
 *
 * Read from: RADIUS sessions (radacct, or rad_acct for RADIUS REST), or the router itself for MikrotikHotspot (the user's and its
 * open sessions' bytes) and MikrotikPppoe (the session's interface). Fair Usage Policy (Fup) keeps a count of its own.
 */
class DataUsage
{
    /** device => where its RADIUS sessions are */
    const RADIUS = ['Radius' => 'radacct', 'RadiusALE' => 'radacct', 'RadiusChillispot' => 'radacct', 'RadiusRest' => 'rad_acct'];
    const ROUTER = ['MikrotikHotspot', 'MikrotikPppoe'];

    /** Sessions that ended this long before the last run are not read again */
    const WINDOW = 172800;
    /** The first run also reads the finished sessions of this long before it */
    const FIRST_WINDOW = 3456000;
    /** All routers together, for one run */
    const RUN_SECONDS = 240;

    const TABLES = [
        'tbl_data_usage' => "CREATE TABLE IF NOT EXISTS `tbl_data_usage` (`day` date NOT NULL, `customer_id` int NOT NULL DEFAULT 0, `username` varchar(64) NOT NULL DEFAULT '', `type` varchar(16) NOT NULL DEFAULT '', `routers` varchar(64) NOT NULL DEFAULT '', `upload` bigint unsigned NOT NULL DEFAULT 0, `download` bigint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`day`, `customer_id`, `username`, `type`, `routers`), KEY `customer_day` (`customer_id`, `day`), KEY `username_day` (`username`, `day`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'tbl_data_usage_period' => "CREATE TABLE IF NOT EXISTS `tbl_data_usage_period` (`recharge_id` int NOT NULL, `period` varchar(32) NOT NULL DEFAULT '', `since` datetime DEFAULT NULL, `upload` bigint unsigned NOT NULL DEFAULT 0, `download` bigint unsigned NOT NULL DEFAULT 0, `updated_at` datetime DEFAULT NULL, PRIMARY KEY (`recharge_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'tbl_data_usage_counter' => "CREATE TABLE IF NOT EXISTS `tbl_data_usage_counter` (`ckey` varchar(96) NOT NULL, `upload` bigint unsigned NOT NULL DEFAULT 0, `download` bigint unsigned NOT NULL DEFAULT 0, `sessions` mediumtext, `last_at` decimal(16,4) NOT NULL DEFAULT 0, PRIMARY KEY (`ckey`), KEY `last_at` (`last_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin",
    ];

    // ---------------------------------------------------------------- settings

    public static function enabled()
    {
        global $config;
        return ($config['data_usage'] ?? 'yes') !== 'no';
    }

    /** Seconds given to one router in a run */
    public static function timeout()
    {
        global $config;
        $t = (int) ($config['data_usage_timeout'] ?? 0);
        return $t > 0 ? max(5, min(60, $t)) : 20;
    }

    /** Days kept (0: for ever) */
    public static function keepDays()
    {
        global $config;
        $d = $config['data_usage_keep_days'] ?? '';
        return is_numeric($d) ? max(0, min(3650, (int) $d)) : 400;
    }

    /** The tables (made here too, so a site that has not run the update yet still works) */
    public static function ensureTables()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $db = ORM::get_db();
        $have = $db->query("SHOW TABLES LIKE 'tbl\\_data\\_usage%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (self::TABLES as $name => $sql) {
            if (!in_array($name, $have, true)) {
                if ($db->inTransaction()) {
                    throw new Exception('The data usage tables are not there yet, and making them now would end the open transaction.');
                }
                $db->exec($sql);
            }
        }
        $done = true;
    }

    private static function query($sql, array $values = [])
    {
        $st = ORM::get_db()->prepare($sql);
        $st->execute($values);
        return $st;
    }

    private static function marks(array $a)
    {
        return implode(',', array_fill(0, count($a), '?'));
    }

    /** When counting was turned on (epoch), 0 when it has not begun */
    public static function since()
    {
        return (int) self::query("SELECT value FROM tbl_appconfig WHERE setting = 'data_usage_since'")->fetchColumn();
    }

    // ---------------------------------------------------------------- the cron's part

    /**
     * Count every active plan once. $say(string) gets one line per problem. Never throws for one customer or one router: each is
     * reported and the rest go on. Returns whether the RADIUS sessions were all read and saved (true when counting is off): when
     * not, they are read again at the next run and must not be removed before it (cron.php).
     */
    public static function run(callable $say)
    {
        global $_app_stage;
        if (strcasecmp((string) $_app_stage, 'demo') === 0) {
            return true;
        }
        if (!self::enabled()) {
            // turned on again, it starts afresh: what was used while it was off belongs to no day
            self::query("DELETE FROM tbl_appconfig WHERE setting IN ('data_usage_since', 'data_usage_last')");
            return true;
        }
        self::ensureTables();
        $now = time();
        $since = self::since();
        if (!$since) {
            $since = $now;
            self::query("DELETE FROM tbl_appconfig WHERE setting = 'data_usage_since'");
            self::query("INSERT INTO tbl_appconfig (setting, value) VALUES ('data_usage_since', ?)", [$now]);
        }
        $from = self::from($now);

        $radius = [];
        $routers = [];
        // (ended plans as far back as the sessions are read: after the cron was off for days, theirs are still found)
        foreach (self::recharges('', [], $from) as $r) {
            if (isset(self::RADIUS[$r['device']])) {
                $radius[self::RADIUS[$r['device']]][] = $r;
            } elseif (in_array($r['device'], self::ROUTER, true) && $r['live']) {
                $routers[$r['routers']][$r['device']][] = $r;
            }
        }
        $complete = true;
        foreach ($radius as $table => $list) {
            try {
                $complete = self::countRadius($table, $list, $from, $since, $say) && $complete;
            } catch (Throwable $e) {
                $complete = false; // read again from the same time at the next run
                $say('RADIUS: ' . $e->getMessage());
            }
        }
        // in another order each run: when the time is used up, it is not always the same routers that are left out
        $names = array_map('strval', array_keys($routers));
        shuffle($names);
        $until = RouterApi::now() + self::RUN_SECONDS;
        foreach ($names as $i => $name) {
            if (RouterApi::now() >= $until) {
                $say('the time for this run is used up: ' . (count($names) - $i) . ' router(s) are counted at the next run.');
                break;
            }
            try {
                self::countRouter($name, $routers[$name], $until, $since, $say);
            } catch (Throwable $e) {
                $say($name . ': ' . $e->getMessage());
            }
        }
        if ($complete) {
            self::query("DELETE FROM tbl_appconfig WHERE setting = 'data_usage_last'");
            self::query("INSERT INTO tbl_appconfig (setting, value) VALUES ('data_usage_last', ?)", [$now]);
        }
        self::prune($now);
        return $complete;
    }

    /** Finished RADIUS sessions are read back to this time: some way before the last complete run */
    private static function from($now)
    {
        $last = (int) self::query("SELECT value FROM tbl_appconfig WHERE setting = 'data_usage_last'")->fetchColumn();
        return $last ? max(min($last, $now) - self::WINDOW, $now - self::FIRST_WINDOW) : $now - self::FIRST_WINDOW;
    }

    private static function prune($now)
    {
        if (($keep = self::keepDays()) > 0) {
            self::query('DELETE FROM tbl_data_usage WHERE day < ? LIMIT 5000', [date('Y-m-d', $now - $keep * 86400)]);
        }
        self::query('DELETE FROM tbl_data_usage_counter WHERE last_at < ? LIMIT 5000', [$now - 100 * 86400]);
        self::query('DELETE p FROM tbl_data_usage_period p LEFT JOIN tbl_user_recharges r ON r.id = p.recharge_id WHERE r.id IS NULL');
    }

    /**
     * The Hotspot, PPPoE and VPN recharges that are active or ended after $endedAfter (their last session may have been reported after
     * that), each with its plan's device, the customer's PPPoE name, its period's start and "live" (still running)
     */
    private static function recharges($where, array $values, $endedAfter)
    {
        $now = time();
        $out = [];
        // (a PPPoE account of its own in FreeRADIUS: RadiusAccount)
        $own = RadiusAccount::ready();
        $q = self::query("SELECT " . ($own ? "IF(p.device = 'Radius', COALESCE(a.username, ''), '')" : "''") . " AS own, r.id, r.customer_id, r.username, r.plan_id, r.type, r.routers, r.status, r.recharged_on, r.recharged_time, r.expiration, r.time,
                p.device, c.pppoe_username, IF(p.device = 'RadiusRest' AND c.pppoe_username <> '' AND NOT EXISTS (SELECT 1 FROM tbl_customers l WHERE l.username = c.pppoe_username)
                    AND COALESCE((SELECT MIN(f.id) FROM tbl_customers f WHERE f.pppoe_username = c.pppoe_username AND f.status = 'Active'), c.id) = c.id, c.pppoe_username, '') AS alias
            FROM tbl_user_recharges r JOIN tbl_plans p ON p.id = r.plan_id LEFT JOIN tbl_customers c ON c.id = r.customer_id AND r.customer_id > 0
            " . ($own ? 'LEFT JOIN tbl_radius_accounts a ON a.customer_id = r.customer_id AND r.customer_id > 0' : '') . "
            WHERE r.type IN ('Hotspot', 'PPPOE', 'VPN') AND r.expiration >= ? $where ORDER BY r.id", array_merge([date('Y-m-d', $endedAfter)], $values));
        $devices = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((string) $r['device'] === '') {
                // a plan from before the column: Package works its device out (and saves it)
                $pid = (int) $r['plan_id'];
                if (!isset($devices[$pid])) {
                    $p = ORM::for_table('tbl_plans')->find_one($pid);
                    if ($p) {
                        Package::getDevice($p);
                    }
                    $devices[$pid] = $p ? (string) $p['device'] : '';
                }
                $r['device'] = $devices[$pid];
            }
            $end = strtotime($r['expiration'] . ' ' . $r['time']);
            $r['live'] = $r['status'] === 'on' && $end > $now;
            $r['end'] = (int) $end;
            if (!$r['live'] && $end < $endedAfter) {
                continue;
            }
            $r['period'] = $r['recharged_on'] . ' ' . $r['recharged_time'];
            $r['start'] = (int) strtotime($r['period']);
            $r['routers'] = (string) $r['routers'];
            $out[] = $r;
        }
        return $out;
    }

    /** Whose traffic it is: the customer, or the voucher's code */
    private static function owner($r)
    {
        return (int) $r['customer_id'] > 0 ? 'c' . (int) $r['customer_id'] : 'v' . $r['username'];
    }

    // ---------------------------------------------------------------- RADIUS

    /**
     * Called by a RADIUS device just before it clears an account's sessions (a plan starts): what they hold that was not counted
     * yet is saved first. Never throws: a recharge does not fail for it.
     */
    public static function beforeClear($username, $table)
    {
        global $_app_stage;
        try {
            if (!self::enabled() || strcasecmp((string) $_app_stage, 'demo') === 0) {
                return;
            }
            if (!($since = self::since())) {
                return; // counting has not begun (nor are its tables made here: this can be inside a caller's transaction)
            }
            self::ensureTables();
            $list = array_values(array_filter(self::recharges('AND r.username = ?', [$username], time() - self::FIRST_WINDOW), function ($r) use ($table) {
                return (self::RADIUS[$r['device']] ?? '') === $table;
            }));
            if ($list) {
                self::countRadius($table, $list, self::from(time()), $since, function ($line) {
                    throw new Exception($line);
                }, 5);
            }
        } catch (Throwable $e) {
            _log('Data usage of ' . $username . ' was not counted before its RADIUS sessions were cleared: ' . $e->getMessage(), 'Error');
        }
    }

    /**
     * Called by MikrotikHotspot and MikrotikPppoe just before they remove or remake a customer's account, or end its session (an
     * expiry, a renewal, a plan taken off): the router forgets its counters then, so what was used since the last count is saved
     * first. Never throws, and gives up in a few seconds.
     */
    public static function beforeRemove($customer, $plan)
    {
        global $_app_stage;
        try {
            if (!self::enabled() || strcasecmp((string) $_app_stage, 'demo') === 0) {
                return;
            }
            if (!($since = self::since())) {
                return; // counting has not begun (nor are its tables made here: this can be inside a caller's transaction)
            }
            self::ensureTables();
            $list = array_values(array_filter(self::recharges('AND r.username = ? AND r.routers = ?', [$customer['username'], $plan['routers']], time() - self::WINDOW),
                function ($r) use ($plan) {
                    return $r['device'] === $plan['device'] && $r['type'] === $plan['type'];
                }));
            if ($list) {
                $r = end($list);
                self::countRouter($r['routers'], [$r['device'] => [$r]], RouterApi::now() + 6, $since, function ($line) {
                    throw new Exception($line);
                }, true);
            }
        } catch (Throwable $e) {
            _log('Data usage of ' . $customer['username'] . ' since the last count was not saved before the router forgot it: ' . $e->getMessage(), 'Error');
        }
    }

    /**
     * Called by MikrotikHotspot once a customer's hotspot user was made (again), or its counters were set to zero: they count from
     * nothing now, even when they show more than before by the next count. $ended: its open sessions were ended while there was no
     * user their bytes could go to; otherwise they go on, each with its own count. Never throws.
     */
    public static function restarted($customer, $router, $ended = false)
    {
        global $_app_stage;
        try {
            if (!self::enabled() || strcasecmp((string) $_app_stage, 'demo') === 0) {
                return;
            }
            if (!self::since()) {
                return; // (as beforeClear())
            }
            self::ensureTables();
            $rid = (int) self::query('SELECT id FROM tbl_routers WHERE name = ?', [$router])->fetchColumn();
            $cid = (int) self::query('SELECT id FROM tbl_customers WHERE username = ?', [$customer['username']])->fetchColumn();
            // (last_at: a reading that began before this is of the old counters, and is dropped by save())
            self::retry(function () use ($rid, $cid, $customer, $ended) {
                self::query('UPDATE tbl_data_usage_counter SET upload = 0, download = 0' . ($ended ? ", sessions = ''" : '')
                    . ', last_at = GREATEST(last_at, ?) WHERE ckey IN (?, ?) AND last_at > 0',
                    [self::clock(), "hs|$rid|c$cid", "hs|$rid|v" . $customer['username']]);
            });
        } catch (Throwable $e) {
            _log('Data usage of ' . $customer['username'] . ': the new start of its counters was not saved: ' . $e->getMessage(), 'Error');
        }
    }

    /**
     * Do it while no other process reads and saves the same counters: a reading saved after a later one would be taken for a counter
     * that began again. (A file lock: taking a database lock can free those a recharge holds, on an older database.)
     */
    private static function alone($name, $wait, callable $do)
    {
        global $CACHE_PATH;
        $file = rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'data_usage_' . $name . '.lock';
        // the cron and the web server can be two users: either one can lock a file the other has made
        $h = @fopen($file, 'c');
        if ($h) {
            @chmod($file, 0666);
        } else {
            $h = @fopen($file, 'r');
        }
        if (!$h) {
            throw new Exception('the lock file ' . basename($file) . ' could not be opened in system/cache');
        }
        try {
            $until = microtime(true) + $wait;
            while (!flock($h, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $until) {
                    throw new Exception('another process is still counting');
                }
                usleep(20000);
            }
            return $do();
        } finally {
            fclose($h); // lets the lock go
        }
    }

    /** Returns whether everything was saved */
    private static function countRadius($table, array $list, $from, $since, callable $say, $wait = 60)
    {
        return self::alone($table, $wait, function () use ($table, $list, $from, $since, $say) {
            return self::readRadius($table, $list, $from, $since, $say);
        });
    }

    private static function readRadius($table, array $list, $from, $since, callable $say)
    {
        $owners = [];
        $byName = [];
        $dialled = [];
        foreach ($list as $r) {
            $o = self::owner($r);
            $owners[$o]['recharges'][] = $r;
            // a customer's login is theirs, whoever else has the name (a voucher, a PPPoE username)
            $n = mb_strtolower((string) $r['username']);
            $byName[$n] = $o[0] === 'c' ? $o : $byName[$n] ?? $o;
            // the name dialled, which RADIUS REST keeps (alias: when it signs this customer in, as RestUsage::dialled()), with any plan
            $name = (string) ($table === 'rad_acct' ? $r['alias'] : $r['own']);
            if ($name !== '') {
                $dialled[$o] = $name;
            }
        }
        foreach ($dialled as $o => $name) {
            $byName[mb_strtolower($name)] = $byName[mb_strtolower($name)] ?? $o;
        }
        $now = time();
        $read = self::clock();
        foreach (array_chunk(array_map('strval', array_keys($byName)), 500) as $chunk) {
            foreach (self::sessions($table, $chunk, $from) as $s) {
                $o = $byName[mb_strtolower((string) $s['username'])] ?? null;
                if ($o === null) {
                    continue;
                }
                $start = (int) strtotime((string) $s['started']);
                $seen = strtotime((string) $s['updated']) ?: $now;
                $owners[$o]['sessions'][$s['sid']] = [
                    'start' => $start, 'up' => max(0, (int) $s['up']), 'down' => max(0, (int) $s['down']),
                    // traffic belongs to the day the session last reported it, whenever the cron reads it
                    'day' => date('Y-m-d', max($now - self::FIRST_WINDOW, min($now, $seen))),
                    // finished before counting began: its day is known when it lasted a day at most
                    'past' => $s['closed'] && $seen - $start <= 86400,
                    'kind' => self::kind($s, $dialled[$o] ?? ''),
                ];
            }
        }
        $items = [];
        foreach ($owners as $o => $d) {
            // the plans that run now, then the last ended one of a service that has none running (its last session can be reported
            // late); each session goes to one of them (planOf())
            $plans = [];
            foreach (array_reverse($d['recharges']) as $r) {
                if ($r['live']) {
                    $plans[] = $r;
                }
            }
            foreach (array_reverse($d['recharges']) as $r) {
                if (!$r['live'] && !in_array($r['type'], array_column($plans, 'type'), true)) {
                    $plans[] = $r;
                }
            }
            $items[] = ['key' => $table . '|' . $o, 'at' => $now, 'read' => $read, 'user' => null, 'sessions' => $d['sessions'] ?? [], 'keep' => true, 'whole' => true, 'from' => $from,
                'recharges' => $plans];
        }
        return self::record($items, $since, $say);
    }

    /**
     * Which service a RADIUS session is of: 'PPPOE', 'Hotspot', or '' when it does not tell. $dialled: the customer's PPPoE name
     * when it is another than the login. In FreeRADIUS's own table a PPPoE session is a framed one (PPP).
     */
    private static function kind($s, $dialled)
    {
        if (isset($s['protocol'])) {
            if (($dialled !== '' && strcasecmp((string) $s['username'], $dialled) === 0) || strcasecmp($s['protocol'], 'PPP') === 0 || stripos($s['service'], 'Framed') === 0) {
                return 'PPPOE';
            }
            return $s['protocol'] . $s['service'] . $s['port'] !== '' ? 'Hotspot' : '';
        }
        return RestUsage::ofSession($s, $dialled); // as the limit is checked
    }

    /** Which of the item's plans a part of the traffic is for: the one of its service, otherwise the first */
    private static function planOf(array $recharges, $kind, $start)
    {
        if ($kind !== '') {
            foreach ($recharges as $n => $r) {
                // (a session that began after a plan had ended is not that plan's)
                if (RestUsage::service($r['type']) === $kind && (!empty($r['live']) || $start <= $r['end'])) {
                    return $n;
                }
            }
        }
        return 0;
    }

    /** The accounts' open sessions, and those that ended or were updated since $from */
    private static function sessions($table, array $names, $from)
    {
        $from = date('Y-m-d H:i:s', $from);
        if ($table === 'rad_acct') {
            // keyed as the table's own unique key: a session keeps its count when its row is made again
            return self::query("SELECT username, LEFT(MD5(CONCAT(username, '|', nasipaddress, '|', acctsessionid)), 20) AS sid, dateAdded AS started, dateUpdated AS updated,
                    acctstatustype IN ('Stop', 'Stale') AS closed, nasporttype, " . RestUsage::column() . " AS service, acctinputoctets AS up, acctoutputoctets AS down
                FROM rad_acct WHERE username IN (" . self::marks($names) . ") AND (COALESCE(acctstatustype, '') NOT IN ('Stop', 'Stale') OR dateUpdated >= ?)",
                array_merge($names, [$from]))->fetchAll(PDO::FETCH_ASSOC);
        }
        // (UNIX_TIMESTAMP: FreeRADIUS writes the times by the database's clock, which may be in another time zone than PHP)
        return ORM::for_table('radacct', 'radius')->select('username')
            ->select_expr("IF(acctuniqueid <> '', acctuniqueid, CONCAT('#', radacctid))", 'sid')->select_expr("CONCAT('@', UNIX_TIMESTAMP(acctstarttime))", 'started')
            ->select_expr("CONCAT('@', UNIX_TIMESTAMP(COALESCE(acctstoptime, acctupdatetime)))", 'updated')->select_expr('acctstoptime IS NOT NULL', 'closed')
            ->select_expr("COALESCE(framedprotocol, '')", 'protocol')->select_expr("COALESCE(servicetype, '')", 'service')->select_expr("COALESCE(nasporttype, '')", 'port')
            ->select('acctinputoctets', 'up')->select('acctoutputoctets', 'down')
            ->where_in('username', $names)->where_raw('(acctstoptime IS NULL OR acctstoptime >= ?)', [$from])->find_array();
    }

    // ---------------------------------------------------------------- MikroTik

    /** $one: only the customer of the one recharge in $devices is read, not the whole router */
    private static function countRouter($name, array $devices, $runUntil, $since, callable $say, $one = false)
    {
        $row = ORM::for_table('tbl_routers')->where('name', $name)->find_one();
        if (!$row || !$row['enabled']) {
            return;
        }
        self::alone('router_' . (int) $row['id'], $one ? 3 : 10, function () use ($row, $name, $devices, $runUntil, $since, $say, $one) {
            self::readRouter($row, $name, $devices, $runUntil, $since, $say, $one);
        });
    }

    private static function readRouter($row, $name, array $devices, $runUntil, $since, callable $say, $one)
    {
        $until = min($runUntil, RouterApi::now() + self::timeout());
        [$c, $why] = RouterApi::connect($row['ip_address'], $row['username'], $row['password'], min(5, max(1, $until - RouterApi::now())));
        if (!$c) {
            $say($name . ': ' . $why);
            return;
        }
        foreach ($devices as $device => $list) {
            $hs = $device === 'MikrotikHotspot';
            $read = self::clock();
            $login = $one ? self::login($list[0], $hs) : null;
            $booted = $hs ? self::booted($c, $until) : 0;
            $users = $hs ? self::readHotspot($c, $until, $login) : self::readPppoe($c, $until, $login);
            $at = time();
            $items = [];
            $seen = [];
            foreach ($list as $r) {
                $login = self::login($r, $hs);
                $key = ($hs ? 'hs' : 'ppp') . '|' . (int) $row['id'] . '|' . self::owner($r);
                if (!isset($users[$login]) || !empty($users[$login]['unsure']) || isset($seen[$key])) {
                    continue; // not on the router, or a session ended while it was read: counted at the next run
                }
                $seen[$key] = true;
                $u = $users[$login];
                $items[] = ['key' => $key, 'at' => $at, 'read' => $read, 'user' => $hs ? ['start' => $r['start'], 'up' => $u['up'], 'down' => $u['down']] : null,
                    'sessions' => $u['sessions'], 'keep' => false, 'whole' => $hs, 'booted' => $booted, 'recharges' => [$r]];
            }
            self::record($items, $since, $say);
        }
    }

    /** When the router started (epoch), 0 when it does not say */
    private static function booted($c, $until)
    {
        try {
            $up = self::seconds(RouterApi::rows($c, '/system/resource/print', ['uptime'], $until)[0]['uptime'] ?? '');
            return $up ? time() - $up : 0;
        } catch (Throwable $e) {
            if ($e->getCode() !== 403) {
                throw $e; // (403: refused, the connection is still good)
            }
            return 0;
        }
    }

    /** The name the customer's account has on the router */
    private static function login($r, $hs)
    {
        return !$hs && (string) $r['pppoe_username'] !== '' ? (string) $r['pppoe_username'] : (string) $r['username'];
    }

    /**
     * Every hotspot user's bytes (or only $login's): its ended sessions' (on the user) and its open sessions' (each on its own). bytes-in is what the
     * router received from the customer: the upload. A session that ends while these are read moves from one to the other, so the
     * open ones are read before and after the users, and a user whose sessions differ is left for the next run.
     */
    private static function readHotspot($c, $until, $login = null)
    {
        $user = $login === null ? [] : ['user' => $login];
        $active = RouterApi::rows($c, '/ip/hotspot/active/print', ['.id', 'user', 'uptime', 'bytes-in', 'bytes-out'], $until, [], $user);
        $at = time();
        $users = [];
        foreach (RouterApi::rows($c, '/ip/hotspot/user/print', ['name', 'bytes-in', 'bytes-out'], $until, [], $login === null ? [] : ['name' => $login]) as $u) {
            $users[(string) $u['name']] = ['up' => (int) $u['bytes-in'], 'down' => (int) $u['bytes-out'], 'sessions' => [], 'after' => []];
        }
        foreach ($active as $a) {
            if (isset($users[(string) $a['user']])) {
                $users[(string) $a['user']]['sessions'][(string) $a['.id']] = ['start' => $at - self::seconds($a['uptime']), 'up' => (int) $a['bytes-in'], 'down' => (int) $a['bytes-out']];
            }
        }
        foreach (RouterApi::rows($c, '/ip/hotspot/active/print', ['.id', 'user'], $until, [], $user) as $a) {
            if (isset($users[(string) $a['user']])) {
                $users[(string) $a['user']]['after'][] = (string) $a['.id'];
            }
        }
        foreach ($users as $n => $u) {
            $before = array_map('strval', array_keys($u['sessions']));
            sort($before);
            sort($u['after']);
            $users[$n]['unsure'] = $before !== $u['after'];
        }
        return $users;
    }

    /**
     * Every PPPoE session's bytes (or only $login's), on its interface. rx is what the router received from the customer: the upload.
     * That is <pppoe-NAME>, made for the session and gone with it, told by its number and the time the session began (after a reboot
     * the router gives the same numbers again); or one an admin made for the user under any name, which stays and whose counters
     * run on from session to session (start 0).
     */
    private static function readPppoe($c, $until, $login = null)
    {
        $up = [];
        foreach (RouterApi::rows($c, '/ppp/active/print', ['name', 'uptime'], $until, [], $login === null ? [] : ['name' => $login]) as $a) {
            $up[(string) $a['name']] = time() - self::seconds($a['uptime']);
        }
        $users = [];
        foreach ($up as $n => $start) {
            $users[$n] = ['sessions' => []];
        }
        if (!$users) {
            return $users;
        }
        // whose each interface is: the PPPoE server's own list says it
        $of = [];
        foreach (RouterApi::rows($c, '/interface/pppoe-server/print', ['name', 'user'], $until, [], $login === null ? [] : ['user' => $login]) as $i) {
            if ((string) $i['user'] !== '') {
                $of[(string) $i['name']] = (string) $i['user'];
            }
        }
        $names = $login === null ? [null] : array_unique(array_merge(['<pppoe-' . $login . '>'], array_map('strval', array_keys($of))));
        foreach ($names as $name) {
            foreach (RouterApi::rows($c, '/interface/print', ['.id', 'name', 'rx-byte', 'tx-byte'], $until, [], $name === null ? ['type' => 'pppoe-in'] : ['name' => $name]) as $i) {
                $made = preg_match('/^<pppoe-(.+)>$/', (string) $i['name'], $m);
                $user = $of[(string) $i['name']] ?? ($made ? $m[1] : '');
                if (isset($users[$user])) {
                    $users[$user]['sessions'][(string) $i['.id']] = ['start' => $made ? $up[$user] : 0, 'up' => (int) $i['rx-byte'], 'down' => (int) $i['tx-byte']];
                }
            }
        }
        return $users;
    }

    /** The time now, finer than a second: which of two readings of a counter is the later one */
    private static function clock()
    {
        return number_format(microtime(true), 4, '.', '');
    }

    /** A RouterOS duration (1w2d3h4m5s) in seconds */
    public static function seconds($text)
    {
        $n = 0;
        if (preg_match_all('/(\d+)(ms|w|d|h|m|s)/', (string) $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $p) {
                $n += (int) $p[1] * ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1, 'ms' => 0][$p[2]];
            }
        }
        return $n;
    }

    // ---------------------------------------------------------------- counting

    /**
     * What was used since the last count. $state: the saved counter (null: none yet); $item: what the source shows now. Returns
     * [parts, upload, download, sessions]: the parts are [up, down, start, day or null, first (not seen before), past, kind], the rest is
     * what to save as the counter.
     */
    public static function difference($state, array $item)
    {
        $old = $state ? (json_decode((string) $state['sessions'], true) ?: []) : [];
        $parts = [];
        $now = [];
        foreach ($item['sessions'] as $id => $s) {
            $o = $old[$id] ?? null;
            // on a router the same number with another beginning is another session (the uptime is whole seconds, so allow some)
            if ($o && !$item['keep'] && abs($o[0] - $s['start']) > 30) {
                $o = null;
            }
            $up = $s['up'];
            $down = $s['down'];
            if ($o && $item['keep'] && $up === 0 && $down === 0) {
                // a RADIUS session set to zero (RADIUS REST does it for a new period): it goes on from where it was, and its next
                // report has the whole session again
                $now[$id] = [$o[0], $o[1], $o[2], $item['at']];
                unset($old[$id]);
                continue;
            }
            if ($o && $up >= $o[1] && $down >= $o[2]) {
                $up -= $o[1];
                $down -= $o[2];
            }
            // (otherwise it is new, or its counter began again: all of it is new traffic)
            $parts[] = [$up, $down, $s['start'], $s['day'] ?? null, !$o, !empty($s['past']), $s['kind'] ?? ''];
            $now[$id] = [$o ? $o[0] : $s['start'], $s['up'], $s['down'], $item['at']];
            unset($old[$id]);
        }
        $userUp = 0;
        $userDown = 0;
        if ($item['user']) {
            $userUp = $item['user']['up'];
            $userDown = $item['user']['down'];
            $up = $userUp;
            $down = $userDown;
            $again = $state && ($up < (int) $state['upload'] || $down < (int) $state['download']); // the user's counters began again
            if ($state && !$again) {
                $up -= (int) $state['upload'];
                $down -= (int) $state['download'];
            }
            // the sessions that ended since then are in the user's bytes now: what was counted of them while they were open is not
            // counted again. Not after a reboot: the sessions were cut off by it and the user's counters start from nothing. An
            // account made again (restarted()) while its session went on gets that session's bytes when it ends: when the user shows
            // less than the sessions had, they had ended before it
            $endedUp = array_sum(array_column($old, 1));
            $endedDown = array_sum(array_column($old, 2));
            if (($item['booted'] ?? 0) <= (float) ($state['last_at'] ?? 0) && $up >= $endedUp && $down >= $endedDown) {
                $up -= $endedUp;
                $down -= $endedDown;
            }
            $parts[] = [max(0, $up), max(0, $down), $item['user']['start'], null, !$state, false, ''];
        }
        if ($item['keep']) {
            // sessions not read this time are remembered for a while: one can still be corrected or reported late
            foreach ($old as $id => $o) {
                if ($o[3] > $item['at'] - self::FIRST_WINDOW) {
                    $now[$id] = $o;
                }
            }
        }
        return [$parts, $userUp, $userDown, $now];
    }

    /** Whether every session is as it was at the last count */
    private static function same($state, array $new)
    {
        $strip = function ($list) {
            $out = [];
            foreach ((array) $list as $id => $s) {
                $out[(string) $id] = [$s[1], $s[2]];
            }
            ksort($out);
            return $out;
        };
        return (int) $state['upload'] === $new[1] && (int) $state['download'] === $new[2]
            && $strip(json_decode((string) $state['sessions'], true)) === $strip($new[3]);
    }

    /** Count these items: those with nothing new are only marked as counted, the others are saved. Returns whether all of them were */
    private static function record(array $items, $since, callable $say)
    {
        $all = true;
        foreach (array_chunk($items, 300) as $chunk) {
            $states = [];
            $keys = array_column($chunk, 'key');
            foreach (self::query('SELECT * FROM tbl_data_usage_counter WHERE ckey IN (' . self::marks($keys) . ')', $keys)->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $states[$s['ckey']] = $s;
            }
            $ids = [];
            foreach ($chunk as $i) {
                foreach ($i['recharges'] as $r) {
                    $ids[] = (int) $r['id'];
                }
            }
            $periods = self::query('SELECT recharge_id, period FROM tbl_data_usage_period WHERE recharge_id IN (' . self::marks($ids) . ')', $ids)->fetchAll(PDO::FETCH_KEY_PAIR);
            // a plan renewed since the list was read (a slow router): what was read may be the new period's, and saving it under the
            // old one would lose it. Left as it is, counter too, for the next run (checked after the reading: a renewal that comes
            // later than this leaves the reading wholly the old period's)
            $present = self::query("SELECT id, CONCAT(recharged_on, ' ', recharged_time) FROM tbl_user_recharges WHERE id IN (" . self::marks($ids) . ')', $ids)->fetchAll(PDO::FETCH_KEY_PAIR);
            $count = count($chunk);
            $chunk = array_filter($chunk, function ($i) use ($present) {
                foreach ($i['recharges'] as $r) {
                    if (($present[(int) $r['id']] ?? $r['period']) !== $r['period']) {
                        return false;
                    }
                }
                return true;
            });
            $all = $all && count($chunk) === $count;
            $new = [];
            $idle = [];
            $idleIds = [];
            $at = 0;
            $read = 0;
            foreach ($chunk as $i) {
                $s = $states[$i['key']] ?? null;
                $diff = $s ? self::difference($s, $i) : null;
                // (the same numbers can still be new traffic: another session that has used as much as the one before it)
                $quiet = $s && (int) $s['last_at'] >= $since && self::same($s, $diff) && array_sum(array_column($diff[0], 0)) + array_sum(array_column($diff[0], 1)) === 0;
                foreach ($i['recharges'] as $r) {
                    $quiet = $quiet && ($periods[(int) $r['id']] ?? '') === $r['period'];
                }
                if ($quiet) {
                    $idle[] = $i['key'];
                    $at = $i['at'];
                    $read = $i['read'];
                    foreach ($i['recharges'] as $r) {
                        $idleIds[] = (int) $r['id'];
                    }
                    continue;
                }
                $new[] = $i;
            }
            $all = self::saveAll($new, $since, $say) && $all;
            if ($idle) {
                self::retry(function () use ($idle, $idleIds, $read, $at) {
                    self::query('UPDATE tbl_data_usage_counter SET last_at = GREATEST(last_at, ?) WHERE ckey IN (' . self::marks($idle) . ')', array_merge([$read], $idle));
                    self::query('UPDATE tbl_data_usage_period SET updated_at = ? WHERE recharge_id IN (' . self::marks($idleIds) . ')', array_merge([date('Y-m-d H:i:s', $at)], $idleIds));
                });
            }
        }
        return $all;
    }

    /** Save many in one go (far quicker than one at a time); when that fails, one by one, so only the one at fault is left out. Returns whether all were saved */
    private static function saveAll(array $items, $since, callable $say)
    {
        $db = ORM::get_db();
        if (count($items) > 1 && !$db->inTransaction()) {
            try {
                self::retry(function () use ($db, $items, $since) {
                    $db->beginTransaction();
                    try {
                        foreach ($items as $i) {
                            self::save($i, $since);
                        }
                        $db->commit();
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        throw $e;
                    }
                });
                return true;
            } catch (Throwable $e) {
                // nothing of them was saved
            }
        }
        $all = true;
        foreach ($items as $i) {
            try {
                self::retry(function () use ($i, $since) {
                    self::save($i, $since);
                });
            } catch (Throwable $e) {
                $all = false;
                $say($i['recharges'][0]['username'] . ': ' . $e->getMessage()); // nothing of it was saved: counted at the next run
            }
        }
        return $all;
    }

    /** Do it again when the database chose it as the loser of a deadlock (two processes at once): it was undone whole */
    private static function retry(callable $do)
    {
        for ($n = 1;; $n++) {
            try {
                $do();
                return;
            } catch (PDOException $e) {
                if ($n >= 4 || (string) $e->getCode() !== '40001' || ORM::get_db()->inTransaction()) {
                    throw $e;
                }
                usleep(20000 * $n);
            }
        }
    }

    /** Count one item and save its totals and its counter together, all or nothing */
    private static function save(array $item, $since)
    {
        $db = ORM::get_db();
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        } else {
            // in a transaction of the caller's (vouchers sold and activated by a plugin): it goes on when this fails, and must not
            // commit half of it
            $db->exec('SAVEPOINT data_usage');
        }
        try {
            // the counter's row is locked and read again: the cron and a recharge can count the same customer at once
            $lock = 'SELECT * FROM tbl_data_usage_counter WHERE ckey = ? FOR UPDATE';
            $state = self::query($lock, [$item['key']])->fetch(PDO::FETCH_ASSOC);
            if (!$state) {
                self::query("INSERT IGNORE INTO tbl_data_usage_counter (ckey, sessions, last_at) VALUES (?, '', 0)", [$item['key']]);
                $state = self::query($lock, [$item['key']])->fetch(PDO::FETCH_ASSOC);
            }
            if (!$state || (int) $state['last_at'] === 0) {
                $state = null;
            }
            if ($state && (float) $state['last_at'] > (float) $item['read']) {
                // a later reading was saved while this one waited (a recharge and the cron at once): this one shows less, which would
                // be taken for a counter that began again
                if ($own) {
                    $db->commit();
                }
                return;
            }
            $lastAt = $state ? (int) $state['last_at'] : 0;
            $new = self::difference($state, $item);
            $today = date('Y-m-d', $item['at']);
            $dayOf = function ($p) use ($lastAt, $since, $today) {
                [, , $start, $day, $first, $past] = $p;
                // traffic from before counting began has no known day, unless it is all of one day
                $known = $first ? ($start >= $since || date('Y-m-d', $start) === $today || $past) : $lastAt >= $since;
                return $known ? ($day ?? $today) : null;
            };

            $mine = [];
            foreach ($new[0] as $p) {
                $mine[self::planOf($item['recharges'], $p[6], $p[2])][] = $p;
            }
            foreach ($item['recharges'] as $n => $r) {
                $days = [];
                foreach ($mine[$n] ?? [] as $p) {
                    if (($day = $dayOf($p)) !== null && $p[0] + $p[1] > 0) {
                        $days[$day] = [($days[$day][0] ?? 0) + $p[0], ($days[$day][1] ?? 0) + $p[1]];
                    }
                }
                foreach ($days as $day => $t) {
                    self::query('INSERT INTO tbl_data_usage (day, customer_id, username, type, routers, upload, download) VALUES (?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE upload = upload + VALUES(upload), download = download + VALUES(download)',
                        [$day, (int) $r['customer_id'], mb_substr((string) $r['username'], 0, 64), (string) $r['type'], mb_substr($r['routers'], 0, 64), $t[0], $t[1]]);
                }
            }

            foreach ($item['recharges'] as $n => $r) {
                $row = self::query('SELECT * FROM tbl_data_usage_period WHERE recharge_id = ? FOR UPDATE', [(int) $r['id']])->fetch(PDO::FETCH_ASSOC);
                $fresh = !$row || $row['period'] !== $r['period'];
                $up = $fresh ? 0 : (int) $row['upload'];
                $down = $fresh ? 0 : (int) $row['download'];
                foreach ($mine[$n] ?? [] as $p) {
                    // a counter that runs on over a renewal: what it added since the last count is this period's only when that
                    // count was in this period too
                    if ($p[2] >= $r['start'] - 60 || ($lastAt >= $r['start'] && $dayOf($p) !== null)) {
                        $up += $p[0];
                        $down += $p[1];
                    }
                }
                $from = $row && !$fresh ? $row['since'] : null;
                if ($from === null) {
                    // from when this period's usage is known: a PPPoE session tells nothing of those before it
                    $begin = $r['start'];
                    if (!$item['whole'] && $begin < $since && $lastAt < $begin) {
                        $begin = max($begin, min(array_merge([$item['at']], array_filter(array_column($item['sessions'], 'start')))));
                    }
                    // (RADIUS sessions are read back to a certain time only)
                    $from = date('Y-m-d H:i:s', max($begin, $item['from'] ?? 0));
                }
                self::query('INSERT INTO tbl_data_usage_period (recharge_id, period, since, upload, download, updated_at) VALUES (?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE period = VALUES(period), since = VALUES(since), upload = VALUES(upload), download = VALUES(download), updated_at = VALUES(updated_at)',
                    [(int) $r['id'], $r['period'], $from, $up, $down, date('Y-m-d H:i:s', $item['at'])]);
            }
            self::query('UPDATE tbl_data_usage_counter SET upload = ?, download = ?, sessions = ?, last_at = ? WHERE ckey = ?',
                [$new[1], $new[2], json_encode((object) $new[3]), $item['read'], $item['key']]);
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            } elseif (!$own) {
                try {
                    $db->exec('ROLLBACK TO SAVEPOINT data_usage');
                } catch (Throwable $gone) {
                    // (a deadlock has undone the whole transaction already)
                }
            }
            throw $e;
        }
    }

    // ---------------------------------------------------------------- reading it back

    /**
     * What these recharges (rows of tbl_user_recharges) used in their present period, by recharge id: upload, download, total, since,
     * updated_at, partial (counting began after the period did). One that was not counted yet is missing.
     */
    public static function periods($recharges)
    {
        $want = [];
        foreach ($recharges as $r) {
            $want[(int) $r['id']] = $r['recharged_on'] . ' ' . $r['recharged_time'];
        }
        if (!$want || !self::enabled()) {
            return [];
        }
        try {
            self::ensureTables();
            $out = [];
            $ids = array_keys($want);
            foreach (self::query('SELECT * FROM tbl_data_usage_period WHERE recharge_id IN (' . self::marks($ids) . ')', $ids)->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $id = (int) $p['recharge_id'];
                if ($p['period'] === $want[$id]) {
                    $p['total'] = (int) $p['upload'] + (int) $p['download'];
                    $p['partial'] = strtotime((string) $p['since']) > strtotime($p['period']) + 600;
                    $out[$id] = $p;
                }
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * The plan's data limit in bytes for this customer, as the customer is really cut off by it, null when it has none. RADIUS REST
     * limits every type of plan and counts a GB as 1024 MB (radius.php); the others limit Hotspot plans, with a GB of 1000 MB and
     * what a plugin adds.
     */
    public static function limit($plan, $customer)
    {
        if (!$plan || $plan['typebp'] !== 'Limited' || !in_array($plan['limit_type'], ['Data_Limit', 'Both_Limit'], true)) {
            return null;
        }
        if (self::binary($plan)) {
            return (int) Text::convertDataUnit($plan['data_limit'], $plan['data_unit']);
        }
        if ($plan['type'] !== 'Hotspot') {
            return null;
        }
        $bytes = $plan['data_limit'] . ($plan['data_unit'] == 'GB' ? '000000000' : '000000');
        return (int) customer_data_limit($bytes, $customer, $plan, (string) $plan['device']);
    }

    /** Whether the plan's limit is in units of 1024 */
    private static function binary($plan)
    {
        return $plan['device'] === 'RadiusRest';
    }

    /**
     * The bytes a login has against its limit in FreeRADIUS's own table: of all its sessions, whatever their service, because that is
     * how the limit is checked there (the Max-Data check of docker/freeradius/default). RADIUS REST counts each plan's own (RestUsage)
     */
    private static function counted($r)
    {
        $row = ORM::for_table('radacct', 'radius')->select_expr('COALESCE(SUM(acctinputoctets), 0) + COALESCE(SUM(acctoutputoctets), 0)', 'used')
            ->where('username', $r['username'])->find_one();
        return $row ? (int) $row['used'] : 0;
    }

    /**
     * For the customer's card and the admin's customer page: ['plans' => [...], 'chart' => chart()], or null when counting is off.
     * Each plan: name, type, usage (periods(), null: not counted yet), limit, left, percent, shared (another plan's usage counts
     * towards this limit too: left is less than limit - usage), binary (show it in units of 1024, as its limit is). The router is left out: customers are
     * not told how they are connected (a router's API or RADIUS), and the API gives them this as JSON
     */
    public static function forCustomer($customer, $days = 30)
    {
        if (!self::enabled()) {
            return null;
        }
        try {
            self::ensureTables();
            $all = self::query("SELECT r.*, p.device FROM tbl_user_recharges r LEFT JOIN tbl_plans p ON p.id = r.plan_id WHERE r.customer_id = ? AND r.type IN ('Hotspot', 'PPPOE', 'VPN') ORDER BY r.id DESC", [(int) $customer['id']])->fetchAll(PDO::FETCH_ASSOC);
            $list = array_values(array_filter($all, function ($r) {
                return $r['status'] === 'on';
            }));
            $used = self::periods($list);
            $plans = [];
            foreach ($list as $r) {
                $plan = ORM::for_table('tbl_plans')->find_one($r['plan_id']);
                if (!$plan || (!isset(self::RADIUS[$plan['device']]) && !in_array($plan['device'], self::ROUTER, true))) {
                    continue; // a device whose traffic is not counted
                }
                $u = $used[(int) $r['id']] ?? null;
                $limit = self::limit($plan, $customer);
                $against = $u ? $u['total'] : 0;
                $shared = false;
                $table = self::RADIUS[$plan['device']] ?? '';
                if ($limit !== null && $u && $u['partial'] && $table !== '') {
                    // counting began later than the period: what is left goes by the sessions, as the cut-off does
                    $against = max($against, $table === 'rad_acct' ? RestUsage::used($r)[0] : self::counted($r));
                }
                if ($limit !== null && $u && $table === 'radacct') {
                    foreach ($all as $o) {
                        // a plan of the other service on the same login, running at some time in this one's period
                        if ($o['type'] !== $r['type'] && (self::RADIUS[$o['device']] ?? '') === $table && $o['username'] === $r['username']
                            && $o['expiration'] . ' ' . $o['time'] > $r['recharged_on'] . ' ' . $r['recharged_time']) {
                            $against = max($against, self::counted($r));
                            $shared = $against > $u['total'];
                            break;
                        }
                    }
                }
                $plans[] = ['id' => (int) $r['id'], 'name' => $r['namebp'], 'type' => $r['type'], 'usage' => $u, 'limit' => $limit,
                    'left' => $limit !== null && $u ? max(0, $limit - $against) : null,
                    'percent' => $limit && $u ? min(100, round($against / $limit * 100, 1)) : null,
                    'shared' => $shared, 'binary' => $limit !== null && self::binary($plan)];
            }
            $rows = self::query('SELECT day, SUM(upload) AS upload, SUM(download) AS download FROM tbl_data_usage WHERE customer_id = ? AND day >= ? GROUP BY day',
                [(int) $customer['id'], date('Y-m-d', strtotime('-' . ($days - 1) . ' days'))])->fetchAll(PDO::FETCH_ASSOC);
            return ['plans' => $plans, 'chart' => self::chart($rows, date('Y-m-d', strtotime('-' . ($days - 1) . ' days')), date('Y-m-d'))];
        } catch (Throwable $e) {
            _log('Data usage: ' . $e->getMessage(), 'Error');
            return null;
        }
    }

    /**
     * One customer's usage from $from to $to ($type: Hotspot, PPPOE, VPN or '' for all), for their Data Usage page: chart, monthly
     * (the chart is by month), types (those they have used), average (per day counted), busiest (day and total, or null). Null
     * when it cannot be read.
     */
    public static function details($customer, $from, $to, $type = '')
    {
        try {
            self::ensureTables();
            $id = (int) $customer['id'];
            $v = [$id, $from, $to];
            if ($type !== '') {
                $v[] = $type;
            }
            $rows = self::query('SELECT day, SUM(upload) AS upload, SUM(download) AS download FROM tbl_data_usage WHERE customer_id = ? AND day BETWEEN ? AND ?'
                . ($type !== '' ? ' AND type = ?' : '') . ' GROUP BY day ORDER BY day', $v)->fetchAll(PDO::FETCH_ASSOC);
            $chart = self::chart($rows, $from, $to);
            $busiest = null;
            foreach ($rows as $r) {
                $total = (int) $r['upload'] + (int) $r['download'];
                if ($total > 0 && (!$busiest || $total > $busiest['total'])) {
                    $busiest = ['day' => $r['day'], 'total' => $total];
                }
            }
            // the days before counting began are not days without traffic: they do not lower the average
            $begin = max($from, min($chart['since'], $rows ? $rows[0]['day'] : $chart['since']));
            $days = $begin <= $to ? (int) round((strtotime($to . ' 12:00') - strtotime($begin . ' 12:00')) / 86400) + 1 : 1;
            return ['chart' => $chart, 'monthly' => strlen($chart['days'][0]['day']) === 7, 'busiest' => $busiest, 'average' => $chart['total'] / $days,
                'types' => self::query('SELECT DISTINCT type FROM tbl_data_usage WHERE customer_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN)];
        } catch (Throwable $e) {
            _log('Data usage: ' . $e->getMessage(), 'Error');
            return null;
        }
    }

    /** Rows of day, upload and download as a chart: every day from $from to $to, with the heights in per cent of the axis */
    public static function chart(array $rows, $from, $to)
    {
        $by = array_column($rows, null, 'day');
        $since = self::since();
        $first = $since ? date('Y-m-d', $since) : date('Y-m-d');
        $days = [];
        $up = 0;
        $down = 0;
        $max = 0;
        for ($t = strtotime($from . ' 12:00'); $t <= strtotime($to . ' 12:00'); $t = strtotime('+1 day', $t)) {
            $d = date('Y-m-d', $t);
            $u = (int) ($by[$d]['upload'] ?? 0);
            $n = (int) ($by[$d]['download'] ?? 0);
            // a day before counting began with nothing on it is not a day without traffic
            $days[] = ['day' => $d, 'label' => date('j M', $t), 'upload' => $u, 'download' => $n, 'total' => $u + $n, 'unknown' => $d < $first && $u + $n === 0];
            $up += $u;
            $down += $n;
            $max = max($max, $u + $n);
        }
        // a long range is drawn by month: hundreds of bars cannot be read
        if (count($days) > 92) {
            $months = [];
            foreach ($days as $d) {
                $m = substr($d['day'], 0, 7);
                $months[$m] = $months[$m] ?? ['day' => $m, 'label' => date('M Y', strtotime($m . '-01')), 'upload' => 0, 'download' => 0, 'total' => 0, 'unknown' => true];
                foreach (['upload', 'download', 'total'] as $k) {
                    $months[$m][$k] += $d[$k];
                }
                $months[$m]['unknown'] = $months[$m]['unknown'] && $d['unknown'];
            }
            $days = array_values($months);
            $max = max(array_column($days, 'total'));
        }
        $axis = self::niceMax($max);
        foreach ($days as $i => $d) {
            $days[$i]['up_h'] = $axis ? round($d['upload'] / $axis * 100, 2) : 0;
            $days[$i]['down_h'] = $axis ? round($d['download'] / $axis * 100, 2) : 0;
        }
        return ['days' => $days, 'upload' => $up, 'download' => $down, 'total' => $up + $down, 'axis' => $axis, 'since' => $first, 'late' => $first > $from];
    }

    /** The axis' end: the next 1, 2 or 5 of its size */
    private static function niceMax($bytes)
    {
        if ($bytes <= 0) {
            return 0;
        }
        $p = pow(10, floor(log10($bytes)));
        foreach ([1, 2, 5, 10] as $m) {
            if ($bytes <= $m * $p) {
                return $m * $p;
            }
        }
        return 10 * $p;
    }

    /**
     * The report: who used the most. $f: from, to (dates), type, router, q (part of a name). Returns [one page of the customers,
     * heaviest first; how many there are; chart() of all of them together]
     */
    public static function report(array $f, $offset, $limit)
    {
        self::ensureTables();
        $where = 'u.day BETWEEN ? AND ?';
        $v = [$f['from'], $f['to']];
        if ($f['type'] !== '') {
            $where .= ' AND u.type = ?';
            $v[] = $f['type'];
        }
        if ($f['router'] !== '') {
            $where .= ' AND u.routers = ?';
            $v[] = $f['router'];
        }
        if ($f['q'] !== '') {
            $like = '%' . addcslashes($f['q'], '\\%_') . '%';
            $where .= ' AND (u.username LIKE ? OR c.username LIKE ? OR c.fullname LIKE ?)';
            array_push($v, $like, $like, $like);
        }
        $join = 'FROM tbl_data_usage u LEFT JOIN tbl_customers c ON c.id = u.customer_id AND u.customer_id > 0 WHERE ' . $where;
        // a customer is one line whatever name each day was saved under (the present one is shown); a voucher is its code
        $group = "u.customer_id, IF(u.customer_id > 0, '', u.username)";
        $rows = self::query("SELECT u.customer_id, COALESCE(MAX(c.username), MAX(u.username)) AS username, MAX(c.fullname) AS fullname, MAX(c.id) AS found,
                GROUP_CONCAT(DISTINCT u.type ORDER BY u.type SEPARATOR ', ') AS types, GROUP_CONCAT(DISTINCT u.routers ORDER BY u.routers SEPARATOR ', ') AS routers,
                SUM(u.upload) AS upload, SUM(u.download) AS download, SUM(u.upload + u.download) AS total
            $join GROUP BY $group ORDER BY total DESC, username LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset, $v)->fetchAll(PDO::FETCH_ASSOC);
        $count = (int) self::query("SELECT COUNT(*) FROM (SELECT 1 $join GROUP BY $group) x", $v)->fetchColumn();
        $days = self::query("SELECT u.day, SUM(u.upload) AS upload, SUM(u.download) AS download $join GROUP BY u.day", $v)->fetchAll(PDO::FETCH_ASSOC);
        return [$rows, $count, self::chart($days, $f['from'], $f['to'])];
    }

    /** Bytes as people read them, in the units plans are sold in (1 GB = 1000 MB; $binary: 1024 MB) */
    public static function format($bytes, $binary = false)
    {
        $b = max(0, (float) $bytes);
        $ltr = Rtl::active() ? "\u{200E}" : ''; // in a right-to-left page the unit still follows the number
        $k = $binary ? 1024 : 1000;
        foreach (['TB' => $k ** 4, 'GB' => $k ** 3, 'MB' => $k ** 2, 'KB' => $k] as $unit => $size) {
            if ($b >= $size) {
                $n = $b / $size;
                return $ltr . round($n, $n >= 100 ? 0 : ($n >= 10 ? 1 : 2)) . ' ' . $unit;
            }
        }
        return $ltr . (int) $b . ' B';
    }
}
