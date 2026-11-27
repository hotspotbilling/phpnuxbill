<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * Closing RADIUS sessions that stopped sending accounting updates (Settings > General > Clear Stale Sessions), for both
 * kinds of RADIUS: REST (table rad_acct, written by radius.php) and MySQL (table radacct, written by FreeRADIUS's sql module).
 * Run by the main cron (cron.php) on every run, and, optionally, by system/cron/cleanup_stale_sessions.php for a site whose main cron runs less often than every 5 minutes
 * more often. One conditional UPDATE per table: the stale test and the change happen together, so a session that sends an
 * update meanwhile is not closed by mistake, and no row is read into PHP.
 */
class RadiusSessions
{
    /** Longest stale timeout in minutes (7 days): keeps the cutoff arithmetic inside valid date ranges */
    const MAX_STALE_MINUTES = 10080;

    /**
     * The minutes of inactivity after which a session is stale, or 0 when closing is off. "Clear Stale Sessions" with its
     * timeout; a site that only had the former REST-only "Interim-Update" minutes set keeps those (the setting was merged
     * into this one, and is replaced the next time the settings are saved).
     */
    public static function staleMinutes(array $config): int
    {
        if ((string) ($config['clear_stale_sessions'] ?? '') === '1') {
            // an empty, zero or negative timeout would make every open session look stale and disconnect everyone
            $timeout = (int) ($config['stale_session_timeout'] ?? 10);
            return $timeout < 1 ? 10 : min(self::MAX_STALE_MINUTES, $timeout);
        }
        return min(self::MAX_STALE_MINUTES, max(0, (int) ($config['frrest_interim_update'] ?? 0)));
    }

    /**
     * Close the stale sessions: rad_acct always, radacct only with Clear Stale Sessions on (see $includeMysql). Returns ['closed' => number, 'failed' => bool, 'lines' => [text]]; never
     * throws. A table that does not exist (REST without radacct, or the other way round) is skipped, not an error.
     */
    public static function closeStale(int $minutes, ?bool $includeMysql = null): array
    {
        global $config;
        // the MySQL table is only touched when "Clear Stale Sessions" was explicitly set to Yes: the former REST-only
        // Interim-Update minutes (frrest_interim_update) apply to rad_acct alone
        $includeMysql ??= ((string) ($config['clear_stale_sessions'] ?? '') === '1');
        $out = ['closed' => 0, 'failed' => false, 'lines' => []];
        if ($minutes < 1) {
            return $out;
        }
        $seconds = $minutes * 60;

        // REST sessions. Stale = no accounting update since the cutoff; a session that never sent an Interim-Update only has
        // dateAdded, so the router's interim interval must be shorter than the timeout. radius.php writes these dates with
        // PHP date() in the app timezone, so the cutoff is made the same way (MySQL NOW() could be in another timezone).
        $cutoff = date('Y-m-d H:i:s', time() - $seconds);
        // updates still queued (the database was busy and a replay has not written them): an older row does not show that a
        // session is gone, so the REST sessions are left as they are until the queue is written
        // The queue is checked and the sessions closed under the queue's own lock: radius.php appends a packet under it, so an update
        // queued while this runs is either seen here (nothing is closed) or comes after the close: it can no longer slip in between
        // the check and the close. (A session closed here has the status Stale, not Stop: a NAS that was only late or
        // unreachable and then sends an update for the session reopens it and its usage goes on being counted, while a Stop sent by
        // the NAS stays final.)
        $qlock = @fopen(self::queueFile() . '.lock', 'c');
        $gotLock = $qlock && flock($qlock, LOCK_EX | LOCK_NB);
        try {
            if (!$qlock) {
                // the lock file itself could not be opened (permissions, full disk): not another process holding it. REST sessions are
                // left alone (the queue cannot be checked), and the failure is reported
                $out['failed'] = true;
                $out['lines'][] = 'REST: the accounting queue lock file could not be opened (' . self::queueFile() . '.lock); stale sessions are not closed';
            } elseif (!$gotLock) {
                $out['lines'][] = 'REST: the accounting queue is being written; stale sessions are checked on the next run';
            } else {
                // updates still queued (the database was busy and a replay has not written them): an older row does not show that a
                // session is gone, so the REST sessions are left as they are until the queue is written
                $queued = self::hasQueued();
                if ($queued) {
                    $out['lines'][] = 'REST: accounting updates are still queued; stale sessions are not closed until they are written';
                }
                $queued || self::close(
                    $out,
                    'REST',
                    'rad_acct',
                    null,
                    'acctstatustype = ?',
                    ['Stale'],
                    // a row with receivedAt (epoch microseconds, set by radius.php) is judged by it, not by the date text; an older row by its dates
                    "(acctstatustype IN (?, ?) OR acctstatustype IS NULL) AND IF(receivedAt IS NOT NULL AND receivedAt > ?, receivedAt < ?, COALESCE(dateUpdated, dateAdded) > ? AND COALESCE(dateUpdated, dateAdded) < ?)",
                    ['Start', 'Interim-Update', 946684800000000, (time() - $seconds) * 1000000, '2000-01-01 00:00:00', $cutoff]
                );
            }
        } finally {
            if ($qlock) {
                if ($gotLock) {
                    flock($qlock, LOCK_UN);
                }
                fclose($qlock);
            }
        }

        // MySQL RADIUS sessions, in the separate "radius" database when one is configured. FreeRADIUS fills these dates
        // itself, so the cutoff is computed by MySQL. The stop time is the last update: the session ended when the NAS went quiet.
        if (!$includeMysql) {
            return $out;
        }
        $connection = (class_exists('SystemInfo') && SystemInfo::radiusConnectionConfigured()) ? 'radius' : null;
        self::close(
            $out,
            'MySQL',
            'radacct',
            $connection,
            "acctstoptime = acctupdatetime, acctterminatecause = CASE WHEN acctterminatecause = '' THEN ? ELSE acctterminatecause END",
            ['Lost-Carrier'],
            "acctstoptime IS NULL AND acctupdatetime IS NOT NULL AND acctupdatetime < (NOW() - INTERVAL ? SECOND)",
            [$seconds]
        );
        return $out;
    }

    /**
     * An Accounting-On or Accounting-Off from a NAS (it booted, or its RADIUS accounting was switched on or off): none of the sessions
     * it had open before that packet exist on it any more. They are closed as Stale, not Stop: a NAS that sends one without having
     * dropped its users (a change to its RADIUS settings, say) goes on sending updates for them, and the next one reopens the session.
     * receivedAt is moved to the packet's time, so an update received before it (a queued one replayed later) cannot reopen it; only
     * one received after it can. The packet's time is also kept for the NAS (resetMark()), so a queued packet received before it
     * that is replayed later and finds no row is stored as Stale, never as a live session (saveAccounting()). $nas is the session
     * key's NAS (the address, or the NAS-Identifier for a NAS without one); $nasid, given when $nas is that identifier, also closes
     * the rows stored before the upgrade with a blank address and this identifier. Returns how many sessions were closed; throws on a
     * database error (then nothing is changed).
     */
    public static function closeNas(string $nas, int $receivedAt, string $nasid = ''): int
    {
        $nas = mb_substr(self::normalizeNas($nas), 0, 45);
        if ($nas === '' || $receivedAt < 1) {
            return 0; // no NAS identity: closing "every session with a blank NAS" would hit other routers
        }
        $nasidRaw = trim($nasid);
        $nasid = mb_substr($nasidRaw, 0, 32); // as the column holds it
        $db = ORM::get_db();
        $db->beginTransaction();
        try {
            // the mark first (kept at its highest), then the rows: a replayed packet's insert reads the mark in its own statement
            $key = self::resetMark($nas);
            $up = $db->prepare('UPDATE tbl_appconfig SET value = GREATEST(CAST(value AS UNSIGNED), CAST(? AS UNSIGNED)) WHERE setting = ?');
            $up->execute([$receivedAt, $key]);
            $has = $db->prepare('SELECT COUNT(*) FROM tbl_appconfig WHERE setting = ?');
            $has->execute([$key]);
            if ((int) $has->fetchColumn() === 0) {
                $db->prepare('INSERT INTO tbl_appconfig (setting, value) VALUES (?, ?)')->execute([$key, (string) $receivedAt]);
            }
            $stmt = $db->prepare("UPDATE rad_acct SET acctstatustype = 'Stale', receivedAt = ?
                WHERE (nasipaddress = ? OR (? <> '' AND (nasipaddress = '' OR nasipaddress = ?) AND nasid = ?))
                  AND (acctstatustype IN ('Start', 'Interim-Update') OR acctstatustype IS NULL)
                  AND COALESCE(receivedAt, 0) < ?");
            // (rows kept under the identifier itself, as stored before it was hashed, are closed too)
            if (!$stmt || !$stmt->execute([$receivedAt, $nas, $nasid, mb_substr($nasidRaw, 0, 45), $nasid, $receivedAt])) {
                throw new RuntimeException('rad_acct update failed');
            }
            $closed = $stmt->rowCount();
            $db->commit();
            return $closed;
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** The tbl_appconfig key holding when a NAS last sent Accounting-On or -Off (epoch microseconds; see closeNas()) */
    public static function resetMark(string $nas): string
    {
        return 'radius_nas_reset_' . md5(mb_strtolower(mb_substr(self::normalizeNas($nas), 0, 45)));
    }

    /**
     * One spelling for a NAS address:an IPv6 address in its shortest lowercase form (2001:0DB8::1 and 2001:db8:0:0:0:0:0:1 are one
     * NAS, and the unique session key compares text), an IPv4 address or a NAS-Identifier as it is.
     */
    /**
     * The session key for a NAS that sends only a NAS-Identifier: "id:" and the SHA-1 of the whole identifier (43 characters, fits the
     * address column). Never the identifier cut to the column, so two long identifiers sharing a prefix stay two NASes, and never
     * an address (an IP has no "id:" start), so an identifier cannot collide with one. '' for no identifier.
     */
    public static function nasIdKey($id): string
    {
        $id = trim((string) $id);
        return $id === '' ? '' : 'id:' . sha1($id);
    }

    public static function normalizeNas($v): string
    {
        $v = trim((string) $v);
        if (strpos($v, ':') !== false && filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && ($bin = @inet_pton($v)) !== false) {
            return (string) inet_ntop($bin);
        }
        return $v;
    }

    /**
     * The NAS key for a packet that carries only a NAS-Identifier: '' when a session of that username and id was stored with a blank
     * address before the upgrade (its Stop then closes that row), otherwise the identifier (cut to the column). Throws when the
     * lookup cannot be made, so the caller can keep the question open (see radius.php and replayAccounting).
     */
    public static function legacyNasAddress(string $username, string $sessionId, string $nasid): string
    {
        $nasid = trim($nasid);
        if ($nasid === '') {
            return '';
        }
        $key = self::nasIdKey($nasid);
        // a session stored before the identifier was hashed is under the identifier itself (cut to the column): it keeps that key
        $raw = mb_substr($nasid, 0, 45);
        // the nasid column holds 32 characters: a longer identifier is stored cut, and is compared cut
        $known = ORM::for_table('rad_acct')->select('nasipaddress')
            ->where('username', $username)->where('acctsessionid', $sessionId)
            ->where('nasid', mb_substr($nasid, 0, 32))->where_in('nasipaddress', ['', $raw, $key])
            ->order_by_desc('nasipaddress')->find_one();
        return $known ? (string) $known['nasipaddress'] : $key;
    }

    /**
     * Write one REST accounting packet to rad_acct (radius.php, and the replay of queued ones). One statement keyed on the
     * unique (username, acctsessionid, nasipaddress): Acct-Session-Id is only unique per NAS, so two routers can send the
     * same pair. A new session is added, a known one updated, atomically. $p holds the columns of the INSERT below;
     * acctstatustype is null for an unknown type (the stored one is kept). A replayed packet only changes a row it is newer
     * than: "receivedAt" (microseconds since the epoch, taken when radius.php received the packet) orders packets that
     * arrive within one second, which dateUpdated cannot; a row from before that column falls back to dateUpdated.
     * dateAdded only ever moves earlier, so a queued Start replayed after an Interim restores the real start time without
     * touching the newer counters or status. Throws on any failure.
     */
    public static function saveAccounting(array $p, bool $replay = false): void
    {
        $cols = ['acctsessionid', 'username', 'realm', 'nasid', 'nasipaddress', 'nasportid', 'nasporttype', 'framedipaddress',
            'acctsessiontime', 'acctinputoctets', 'acctoutputoctets', 'acctstatustype', 'macaddr', 'dateAdded', 'dateUpdated', 'receivedAt'];
        if (empty($p['receivedAt'])) {
            // a packet queued before the column existed: its date is the best order there is
            $p['receivedAt'] = (int) strtotime((string) ($p['dateUpdated'] ?? '')) * 1000000;
        }
        $p['receivedAt'] = (int) $p['receivedAt'];
        // values longer than their rad_acct column are cut (strict mode would refuse the whole packet, and a replay would never succeed)
        foreach (['acctsessionid' => 64, 'username' => 64, 'realm' => 128, 'nasid' => 32, 'nasportid' => 32, 'nasporttype' => 32, 'macaddr' => 50, 'framedipaddress' => 15] as $col => $max) {
            if (isset($p[$col]) && is_string($p[$col]) && mb_strlen($p[$col]) > $max) {
                $p[$col] = mb_substr($p[$col], 0, $max);
            }
        }
        $p['nasipaddress'] = mb_substr(self::normalizeNas($p['nasipaddress'] ?? ''), 0, 45); // also for packets queued before the spelling was unified
        $db = ORM::get_db();
        // the packet's own type (a literal, not VALUES(acctstatustype): a replayed packet may be stored as Stale, below)
        $type = $p['acctstatustype'] ?? null;
        $t = $type === null ? 'NULL' : $db->quote((string) $type);
        $curStop = "COALESCE(acctstatustype, '') = 'Stop'";
        $newer = 'IF(receivedAt IS NOT NULL, VALUES(receivedAt) >= receivedAt, VALUES(dateUpdated) >= COALESCE(dateUpdated, dateAdded))';
        // Live and replayed packets alike only change a row they are newer than (by receivedAt): a Start retried by the NAS or an
        // older packet that arrives late never turns the counters back.
        // A Start for a session that is already stored (the NAS's resend, or an Interim that came first) only inserts or restores the
        // start date (below): a later receivedAt is no proof that its zero counters are newer than the usage already recorded.
        // A session the NAS stopped is final: only a Stop changes it (a newer one, a correction). A Stop also replaces a row that is
        // not stopped yet, whatever its receivedAt: it carries the final usage. A session the stale cleanup closed (status Stale, not
        // Stop) is different: an update from it shows it was alive, so it is reopened by the newer-packet rule.
        $apply = "((COALESCE({$t}, '') = 'Stop' AND (NOT {$curStop} OR {$newer}))"
            . " OR ({$newer} AND COALESCE({$t}, '') NOT IN ('Start', 'Stop') AND NOT {$curStop}))";
        // MySQL applies the assignments in order, and a later one reads the columns the earlier ones changed. receivedAt goes first:
        // set, it makes $newer true for the rest exactly when the packet applied, so every later column takes the same decision.
        // acctstatustype goes last, as $apply and the counter guards read the status the row had.
        $set = [
            'receivedAt' => 'VALUES(receivedAt)',
            'acctinputoctets' => 'VALUES(acctinputoctets)',
            'acctoutputoctets' => 'VALUES(acctoutputoctets)',
            'acctsessiontime' => 'VALUES(acctsessiontime)',
            'framedipaddress' => 'VALUES(framedipaddress)',
            'dateUpdated' => 'VALUES(dateUpdated)',
            'acctstatustype' => 'COALESCE(VALUES(acctstatustype), acctstatustype)',
        ];
        $parts = [];
        foreach ($set as $col => $expr) {
            $parts[] = "{$col} = IF({$apply}, {$expr}, {$col})";
        }
        // independent of which packet owns the counters: the earlier start is restored
        $parts[] = 'dateAdded = LEAST(dateAdded, VALUES(dateAdded))';
        $values = [];
        $marks = [];
        foreach ($cols as $col) {
            if ($col === 'acctstatustype' && $replay) {
                // a queued packet received before its NAS last sent Accounting-On/Off (closeNas()) is about a session that NAS has
                // dropped: stored as Stale, never as a live one. The mark is read inside this statement, so a closeNas() that commits
                // first is seen here, and one that comes after finds (and closes) the row this writes. A Stop stays a Stop.
                $nasKey = (string) $p['nasipaddress'] !== '' ? (string) $p['nasipaddress'] : self::nasIdKey($p['nasid'] ?? '');
                $marks[] = "IF(COALESCE(?, '') <> 'Stop' AND CAST(? AS UNSIGNED) < COALESCE((SELECT MAX(CAST(value AS UNSIGNED)) FROM tbl_appconfig WHERE setting = ?), 0), 'Stale', ?)";
                array_push($values, $type, $p['receivedAt'], self::resetMark($nasKey), $type);
                continue;
            }
            $marks[] = '?';
            $values[] = $p[$col] ?? null;
        }
        $stmt = $db->prepare('INSERT INTO rad_acct (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', $marks) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $parts));
        // the connection throws on errors (PDO::ERRMODE_EXCEPTION); a false result is treated the same, never as saved
        if (!$stmt || !$stmt->execute($values)) {
            throw new RuntimeException('rad_acct write failed: ' . implode(' ', $stmt ? $stmt->errorInfo() : ORM::get_db()->errorInfo()));
        }
    }

    /** True while accounting packets wait in the retry queue (or its snapshots) */
    public static function hasQueued(): bool
    {
        clearstatcache(true);
        $file = self::queueFile();
        if (@scandir(dirname($file)) === false) {
            return true; // the folder could not be listed: snapshots cannot be ruled out, so the queue is taken as not empty
        }
        return (int) @filesize($file) > 0 || self::snapshots($file) !== [];
    }

    /**
     * The accounting packets that could not be written, waiting for replayAccounting() (one JSON object per line). It lives
     * in system/cache, which system/cache/.htaccess denies to the web (and sits outside any public directory a deployment
     * that maps only the repository root does not serve: keep that folder denied in other web servers too).
     */
    public static function queueFile(): string
    {
        global $CACHE_PATH;
        return rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'radius_acct_retry.jsonl';
    }

    /**
     * Keep a packet that could not be written, so the router can still be answered and nothing is lost. True when it is
     * on disk, complete. Above 50 MB (a long database outage) only Stop packets are kept: they carry a session's final usage,
     * while a Start or Interim-Update is superseded by the next one. Never throws.
     */
    public static function queueAccounting(array $p): bool
    {
        $lock = null;
        try {
            $file = self::queueFile();
            $line = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line === false) {
                return false;
            }
            $line .= "\n";
            // the lock file is separate from the queue: the replay swaps files under it, and an append must never go to a
            // file that was just replaced
            // waited for 1.5 s at most: the cron holds this lock while it closes stale sessions or removes old ones, and the router
            // is waiting for its answer. Not taken in time, the packet is not queued (a Stop is then refused, so the NAS resends it)
            $lock = @fopen($file . '.lock', 'c');
            if (!$lock || !self::lockWithin($lock, 1500)) {
                return false;
            }
            clearstatcache(true, $file);
            // the size of the spool as a whole: the file being appended to and the snapshots still waiting for the replay
            $spool = (int) @filesize($file);
            foreach (self::snapshots($file) as $snap) {
                $spool += (int) @filesize($snap);
            }
            // a Stop has more room than the rest, but not unlimited: the spool shares the disk with the application
            if ($spool > (($p['acctstatustype'] ?? null) === 'Stop' ? 200 : 50) * 1024 * 1024) {
                return false;
            }
            $fh = @fopen($file, 'ab');
            if (!$fh) {
                return false;
            }
            $before = (int) (fstat($fh)['size'] ?? 0);
            $written = @fwrite($fh, $line);
            // flushed to the disk, not just to the system's cache: a Stop answered as queued must survive a crash or power loss
            $ok = $written === strlen($line) && fflush($fh) && (!function_exists('fsync') || @fsync($fh));
            if (!$ok) {
                // an incomplete line would corrupt the next one: back to what was there
                @ftruncate($fh, $before);
            }
            fclose($fh);
            return $ok;
        } catch (Throwable $e) {
            return false;
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** An exclusive lock on $fh, waited for at most $ms milliseconds (never blocks longer): true once it is held */
    public static function lockWithin($fh, int $ms): bool
    {
        $until = microtime(true) + $ms / 1000;
        do {
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                return true;
            }
            usleep(10000);
        } while (microtime(true) < $until);
        return false;
    }

    /**
     * Write the queued accounting packets, oldest first, at most $max per run. Meant for the cron. What radius.php queued is
     * moved, by one rename under the queue's lock, into a snapshot file of its own (never appended to an older one, so an
     * interrupted handoff leaves every accepted record in an intact file); the snapshots are replayed oldest first, each read
     * line by line (never loaded whole). What is not processed stays on disk, in the same order, in its own snapshot for the next
     * run: packets beyond the bound or after a run of failures (streamed on, their sessions not held back), packets that failed
     * (retried with a growing delay, and the later packets of the same session wait behind them, while other sessions go on),
     * and packets queued meanwhile. A line that is not a packet is dropped. Returns ['replayed' => n, 'failed' => n]. Never
     * throws; a second run at the same time returns at once.
     */
    public static function replayAccounting(int $max = 20000): array
    {
        $out = ['replayed' => 0, 'failed' => 0];
        $file = self::queueFile();
        clearstatcache(true);
        if ((int) @filesize($file) === 0 && !self::snapshots($file)) {
            return $out;
        }
        $run = null;
        try {
            $run = @fopen($file . '.run', 'c');
            if (!$run || !flock($run, LOCK_EX | LOCK_NB)) {
                return $out; // another run is working on the snapshots
            }
            if (!self::takeIncoming($file)) {
                // what radius.php queued since stays in the queue file, whole, for the next run's handoff; the snapshots already
                // taken are older than it, so replaying them now keeps the order
                RadiusSessions::logQuietly('Accounting queue: the newest queued packets could not be moved for replay (' . basename($file) . '); they are tried on the next run');
            }
            $state = ['blocked' => [], 'tried' => 0, 'streak' => 0, 'now' => time(), 'max' => $max, 'stop' => false];
            foreach (self::snapshots($file) as $snap) {
                self::replaySnapshot($snap, $state, $out);
                // the bound reached, or the database most likely down: the rest of this snapshot was kept as it was, and the later
                // snapshots are left untouched for the next run (not read and written back)
                if ($state['stop'] || $state['tried'] >= $state['max'] || $state['streak'] >= 25) {
                    break;
                }
            }
            if ($out['replayed'] > 0 || $out['failed'] > 0) {
                try {
                    _log("RADIUS accounting queue: {$out['replayed']} packet(s) written, {$out['failed']} still waiting", 'CRON');
                    RadiusRestLog::write($out['failed'] > 0 ? 'error' : 'info', "Accounting queue replayed by the cron: {$out['replayed']} packet(s) written, {$out['failed']} still waiting");
                } catch (Throwable $ignored) {
                }
            }
        } catch (Throwable $e) {
        } finally {
            if (is_resource($run)) {
                flock($run, LOCK_UN);
                fclose($run);
            }
        }
        return $out;
    }

    /** A database error that repeating cannot fix: the data itself is refused (SQLSTATE class 22, out of range / too long / bad value) */
    private static function permanentFailure(Throwable $e): bool
    {
        if (!($e instanceof PDOException)) {
            return false;
        }
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        $code = (int) ($e->errorInfo[1] ?? 0);
        return strpos($state, '22') === 0 || in_array($code, [1264, 1265, 1292, 1366, 1406], true);
    }

    /** Appends a packet line to the quarantine file (system/cache, web-denied) for review; true when written and flushed */
    private static function quarantine(string $line): bool
    {
        $qfile = self::queueFile() . '.quarantine';
        clearstatcache(true, $qfile);
        // bounded: past 10 MB the file becomes the ".1" one (replacing the previous ".1", whose records are lost), so the two
        // together never exceed about 20 MB
        if ((int) @filesize($qfile) > 10 * 1024 * 1024) {
            if (!@rename($qfile, $qfile . '.1')) {
                // not rotated: nothing is added past the limit (the packet stays in the queue and is tried again)
                self::logQuietly('Quarantine of rejected accounting packets is over 10 MB and could not be rotated (' . basename($qfile) . '): packets the database refuses stay in the queue');
                return false;
            }
            self::logQuietly('Quarantine of rejected accounting packets is over 10 MB: the oldest records were removed (kept: ' . basename($qfile) . '.1)');
        }
        $fh = @fopen($qfile, 'ab');
        if (!$fh) {
            return false;
        }
        $line = rtrim($line, "\r\n") . "\n";
        $before = (int) (fstat($fh)['size'] ?? 0);
        // written whole and synced to the disk, or taken back: the caller drops the packet from the queue on true
        $ok = @fwrite($fh, $line) === strlen($line) && fflush($fh) && (!function_exists('fsync') || @fsync($fh));
        if (!$ok) {
            @ftruncate($fh, $before);
        }
        fclose($fh);
        return $ok;
    }

    /** The snapshot files of the queue, oldest first (a snapshot of the former single-file format first) */
    private static function snapshots(string $file): array
    {
        $dir = dirname($file);
        $base = basename($file);
        $names = @scandir($dir) ?: [];
        $snaps = [];
        foreach ($names as $n) {
            if (strpos($n, $base . '.snap.') === 0 && substr($n, -4) !== '.new') {
                $snaps[] = $n;
            }
        }
        sort($snaps, SORT_STRING); // the names carry the time they were taken
        if (is_file($file . '.replay')) {
            array_unshift($snaps, $base . '.replay');
        }
        return array_map(function ($n) use ($dir) {
            return $dir . DIRECTORY_SEPARATOR . $n;
        }, $snaps);
    }

    /** Replays one snapshot, leaving what was not written in it (see replayAccounting()). $state is shared by all snapshots of the run */
    private static function replaySnapshot(string $snap, array &$state, array &$out): void
    {
        $tmp = $snap . '.new';
        $in = $left = null;
        try {
            $in = @fopen($snap, 'rb');
            $left = @fopen($tmp, 'wb');
            if (!$in || !$left) {
                $state['stop'] = true;
                return;
            }
            $kept = 0;       // bytes written to $left
            $keepOk = true;  // every write to it complete
            $keep = function (string $line) use ($left, &$kept, &$keepOk) {
                $line = rtrim($line, "\r\n") . "\n";
                $n = @fwrite($left, $line);
                if ($n !== strlen($line)) {
                    $keepOk = false;
                }
                $kept += (int) $n;
            };
            while (($line = fgets($in, 1048576)) !== false) {
                if (substr($line, -1) !== "\n" && !feof($in)) {
                    // longer than any packet: not one. Drop it up to its end.
                    while (($rest = fgets($in, 1048576)) !== false && substr($rest, -1) !== "\n") {
                    }
                    continue;
                }
                if (trim($line) === '') {
                    continue;
                }
                $p = json_decode($line, true);
                if (!is_array($p) || !isset($p['username'], $p['acctsessionid']) || (string) $p['username'] === '' || (string) $p['acctsessionid'] === '') {
                    continue;
                }
                // the unique index compares with a case-insensitive collation that ignores trailing spaces (utf8mb4_general_ci): the
                // parts are folded alike and kept as a tuple, so no delimiter inside one can make two sessions look like one
                $fold = function ($v) {
                    $v = rtrim((string) $v, ' ');
                    // utf8mb4_general_ci also treats an accented letter as its plain one (Café = Cafe): accents are taken off before the case is folded
                    if (class_exists('Normalizer') && ($d = Normalizer::normalize($v, Normalizer::FORM_D)) !== false) {
                        $v = preg_replace('/\p{Mn}+/u', '', $d) ?? $v;
                    }
                    return mb_strtolower($v);
                };
                // the NAS spelled as the writer stores it (saveAccounting), so equivalent IPv6 spellings share one key; kept that way
                // when the packet is written back for a retry
                $p['nasipaddress'] = self::normalizeNas($p['nasipaddress'] ?? '');
                // the row a packet writes is keyed by its NAS address, which for a NAS that sends only its identifier is either that
                // identifier or, for a session stored before the upgrade, a blank address: which one is decided only when the
                // packet is written (legacyNasAddress()). Both are held under the identifier here, so a later packet of the same row
                // never gets past an earlier one that is waiting
                $nasid = trim((string) ($p['nasid'] ?? ''));
                $byId = (string) $p['nasipaddress'] === '' || !empty($p['_nasid_unresolved'])
                    || ($nasid !== '' && in_array((string) $p['nasipaddress'], [mb_substr($nasid, 0, 45), self::nasIdKey($nasid)], true));
                $nasKey = $byId ? $nasid : $p['nasipaddress'];
                $key = json_encode([$fold($nasKey), $fold($p['username']), $fold($p['acctsessionid'])], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                // held back behind an earlier packet of its session that is waiting
                if (isset($state['blocked'][$key])) {
                    $keep($line);
                    continue;
                }
                // over the bound, or the database is most likely down: streamed on unchanged, and its session is not held back
                // (nothing is being replayed any more, so there is no later packet to keep in order)
                if ($state['tried'] >= $state['max'] || $state['streak'] >= 25) {
                    $keep($line);
                    continue;
                }
                if ((int) ($p['_next'] ?? 0) > $state['now']) {
                    $state['blocked'][$key] = true; // still backing off: this session's later packets wait too
                    $keep($line);
                    continue;
                }
                $state['tried']++; // a Stop counts like any other: the bound holds for every packet
                try {
                    if (!empty($p['_nasid_unresolved'])) {
                        // the lookup for a blank-address row of the old format failed when this was received: made now
                        $p['nasipaddress'] = self::legacyNasAddress((string) $p['username'], (string) $p['acctsessionid'], (string) ($p['nasid'] ?? ''));
                        unset($p['_nasid_unresolved']);
                    }
                    self::saveAccounting($p, true);
                    $out['replayed']++;
                    $state['streak'] = 0;
                } catch (Throwable $e) {
                    if (self::permanentFailure($e)) {
                        // a packet the database will never take (bad data): set aside for the operator, so it neither retries for
                        // ever nor holds back stale cleanup. Dropped from the queue only once it is safely in the quarantine file.
                        if (self::quarantine($line)) {
                            continue;
                        }
                    }
                    $out['failed']++;
                    $state['streak']++;
                    $state['blocked'][$key] = true;
                    $p['_tries'] = (int) ($p['_tries'] ?? 0) + 1;
                    $p['_next'] = $state['now'] + min(3600, 60 * (2 ** min(6, $p['_tries'] - 1)));
                    $again = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    $keep($again !== false ? $again : $line); // kept, a Stop included
                }
            }
            $complete = feof($in); // false: fgets() stopped on a read error, not at the end of the file
            fclose($in);
            $in = null;
            if (!$complete) {
                // part of the snapshot was never read: it stays as it is (replaying it again is harmless), nothing is replaced
                $state['stop'] = true;
                fclose($left);
                $left = null;
                @unlink($tmp);
                return;
            }
            $synced = $keepOk && @fflush($left) && (!function_exists('fsync') || @fsync($left));
            fclose($left);
            $left = null;
            if (!$synced) {
                $state['stop'] = true;
                @unlink($tmp); // the snapshot stays as it was: its packets are tried again (a replay is harmless to repeat)
                return;
            }
            if ($kept === 0) {
                @unlink($tmp);
                @unlink($snap);
            } elseif (!@rename($tmp, $snap)) {
                $state['stop'] = true;
                @unlink($tmp);
            }
        } finally {
            foreach ([$in, $left] as $h) {
                if (is_resource($h)) {
                    fclose($h);
                }
            }
        }
    }

    /**
     * Move what radius.php queued into a snapshot file of its own, under the queue's lock (so no packet is being appended
     * meanwhile): one rename, so the record file is either still whole in the queue or whole in the snapshot, and later packets
     * start a new queue file at once. Nothing is copied under the lock. False when it could not be done.
     */
    private static function takeIncoming(string $file): bool
    {
        $lock = @fopen($file . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            return false;
        }
        try {
            clearstatcache(true);
            if ((int) @filesize($file) === 0) {
                return true;
            }
            $snap = $file . '.snap.' . sprintf('%020d', (int) round(microtime(true) * 1000000)) . bin2hex(random_bytes(3));
            return @rename($file, $snap);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function close(array &$out,string $label, string $table, ?string $connection, string $setSql, array $setParams, string $where, array $params): void
    {
        try {
            $sample = self::sample($table, $connection, $where, $params);
            $db = $connection ? ORM::get_db($connection) : ORM::get_db();
            $stmt = $db->prepare("UPDATE {$table} SET {$setSql} WHERE {$where}");
            $stmt->execute(array_merge($setParams, $params));
            $closed = $stmt->rowCount();
            $out['closed'] += $closed;
            if ($closed > 0) {
                $out['lines'][] = "Closed {$closed} stale {$label} session(s)";
                // one summary line per run, not one per session: the first run after an outage can close thousands
                try {
                    _log("Cleaned up {$closed} stale {$label} session(s)" . ($sample !== '' ? " (e.g. {$sample})" : ''), 'CRON');
                } catch (Throwable $ignored) {
                }
            }
        } catch (Throwable $e) {
            if (self::tableMissing($e)) {
                return;
            }
            // connection refused, access denied, bad column...: a real problem
            $out['failed'] = true;
            $out['lines'][] = "Error cleaning up {$table}: " . $e->getMessage();
            try {
                _log("Error cleaning up stale {$label} sessions: " . $e->getMessage(), 'CRON');
            } catch (Throwable $ignored) {
            }
        }
    }

    /** A line in the RADIUS REST log; never throws */
    private static function logQuietly(string $text): void
    {
        try {
            RadiusRestLog::write('error', $text);
        } catch (Throwable $ignored) {
        }
    }

    /** Only "table does not exist" (MySQL 1146 / SQLSTATE 42S02) means the table was never created */
    private static function tableMissing(Throwable $e): bool
    {
        if (!($e instanceof PDOException)) {
            return false;
        }
        return (isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1146) || (string) $e->getCode() === '42S02';
    }

    /** A few usernames of the sessions about to be closed, for the log line only */
    private static function sample(string $table, ?string $connection, string $where, array $params): string
    {
        try {
            $query = $connection ? ORM::for_table($table, $connection) : ORM::for_table($table);
            $rows = $query->select('username')->where_raw($where, $params)->limit(10)->find_array();
            return implode(', ', array_unique(array_column($rows, 'username')));
        } catch (Throwable $e) {
            return '';
        }
    }
}
