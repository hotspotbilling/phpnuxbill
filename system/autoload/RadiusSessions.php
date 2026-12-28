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
                // not while a database update changes rad_acct: the shared write lock first, then the update mark (see writeLock())
                $wl = $queued ? null : self::writeLock();
                $unknown = false;
                if (!$queued && (!$wl || self::updateBusy($unknown))) {
                    if ($unknown) {
                        // the update state could not be read (the database is most likely unreachable): rad_acct is left alone, as
                        // for an update, but this is a failure of the run, not a skip
                        $out['failed'] = true;
                        $out['lines'][] = 'REST: whether a database update is running could not be read; stale sessions are not closed';
                    } else {
                        $out['lines'][] = 'REST: a database update is running or unfinished; stale sessions are checked on the next run';
                    }
                    $queued = true;
                }
                try {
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
                } finally {
                    self::writeUnlock($wl);
                }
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
        $idKey = self::nasIdKey($nasidRaw); // the key of sessions this NAS sent with only its identifier
        $len = mb_strlen($nasidRaw);
        $db = ORM::get_db();
        $db->beginTransaction();
        try {
            // A reset that carries only the NAS-Identifier, from a NAS whose sessions are stored under its address (it sent
            // NAS-IP-Address with them): that address is used too, but only when it is verified. The whole identifier is in the
            // nasid column (shorter than it, so not a cut of a longer one), and exactly one address has rows with it: an identifier
            // that several addresses share (a router's default name) says nothing about which of them restarted
            $aliases = [];
            if ($idKey !== '' && $nas === $idKey && $len < 32) {
                $q = $db->prepare("SELECT DISTINCT nasipaddress FROM rad_acct WHERE nasid = ? AND nasipaddress <> '' AND nasipaddress NOT LIKE 'id:%' LIMIT 50");
                $q->execute([$nasidRaw]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $a) {
                    if (filter_var((string) $a, FILTER_VALIDATE_IP) !== false) {
                        $aliases[(string) $a] = true;
                    }
                }
                $aliases = count($aliases) === 1 ? array_keys($aliases) : [];
            }
            // the mark first (kept at its highest), then the rows: a replayed packet's insert reads the mark in its own statement.
            // Kept under the address, the identifier's key and the verified address, so a queued packet keyed any of these ways finds it
            foreach (array_unique(array_filter(array_merge([$nas, $idKey], $aliases), 'strlen')) as $markNas) {
                $key = self::resetMark($markNas);
                $up = $db->prepare('UPDATE tbl_appconfig SET value = GREATEST(CAST(value AS UNSIGNED), CAST(? AS UNSIGNED)) WHERE setting = ?');
                $up->execute([$receivedAt, $key]);
                $has = $db->prepare('SELECT COUNT(*) FROM tbl_appconfig WHERE setting = ?');
                $has->execute([$key]);
                if ((int) $has->fetchColumn() === 0) {
                    $db->prepare('INSERT INTO tbl_appconfig (setting, value) VALUES (?, ?)')->execute([$key, (string) $receivedAt]);
                }
            }
            // Rows of this NAS: under its key (the address, or the hash of its whole identifier), and the rows stored before the
            // upgrade under the identifier itself (cut to 45) or under a blank address with the identifier in nasid (cut to 32).
            // Those older ones are matched only when the stored value is the whole identifier: a cut one would also match another
            // NAS whose identifier starts the same, so it is left for the stale cleanup instead
            // shorter than the column only: a stored value as long as the column may be a longer identifier cut to it (another NAS's).
            // A row under the raw identifier counts as this NAS's only when its nasid says so too (the writer stored both): an address
            // column that merely equals the identifier text is another NAS's row
            $whole45 = ($len > 0 && $len < 45) ? 1 : 0;
            $whole32 = ($len > 0 && $len < 32) ? 1 : 0;
            $where = ['nasipaddress = ?', "(? <> '' AND nasipaddress = ?)", '(? = 1 AND nasipaddress = ? AND nasid = ?)', "(? = 1 AND nasipaddress = '' AND nasid = ?)"];
            $params = [$nas, $idKey, $idKey, $whole45, $nasidRaw, $nasid, $whole32, $nasid];
            // the other keys of the old format (legacyNasForms()), each with the identifier in nasid: the short hash of the whole
            // identifier, and the identifier cut to the former 15-character column
            foreach (array_diff(self::legacyNasForms($nasidRaw), ['', mb_substr($nasidRaw, 0, 45)]) as $form) {
                $where[] = '(nasipaddress = ? AND nasid = ?)';
                array_push($params, $form, $nasid);
            }
            if ($aliases) {
                $where[] = 'nasipaddress IN (' . implode(', ', array_fill(0, count($aliases), '?')) . ')';
                $params = array_merge($params, $aliases);
            }
            $stmt = $db->prepare("UPDATE rad_acct SET acctstatustype = 'Stale', receivedAt = ?
                WHERE (" . implode(' OR ', $where) . ")
                  AND (acctstatustype IN ('Start', 'Interim-Update') OR acctstatustype IS NULL)
                  AND COALESCE(receivedAt, 0) < ?");
            if (!$stmt || !$stmt->execute(array_merge([$receivedAt], $params, [$receivedAt]))) {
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
    /**
     * The session id as stored: up to 64 characters as they are, a longer one as its first 23 characters, "~" and the SHA-1 of the
     * whole id (64 in all), so two long ids sharing a prefix stay two sessions and the same id always gives the same key.
     */
    public static function sessionKey($id): string
    {
        $id = (string) $id;
        return mb_strlen($id) > 64 ? mb_substr($id, 0, 23) . '~' . sha1($id) : $id;
    }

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
     * address before the upgrade (its Stop then closes that row), the older key such a row has (legacyNasForms()), the NAS's verified
     * address when the session is stored under it, otherwise the identifier's key (nasIdKey()). Throws when the
     * lookup cannot be made, so the caller can keep the question open (see radius.php and replayAccounting).
     */
    public static function legacyNasAddress(string $username, string $sessionId, string $nasid, &$miss = null): string
    {
        $miss = false;
        $nasid = trim($nasid);
        if ($nasid === '') {
            return '';
        }
        $key = self::nasIdKey($nasid);
        // a session stored before the identifier was hashed is under one of the older keys (legacyNasForms()): it keeps that key
        // the nasid column holds 32 characters: a longer identifier is stored cut, and is compared cut. A blank-address row is told
        // apart only by that nasid, so it is taken only when the whole identifier fits it (a cut one may be another NAS's)
        $known = ORM::for_table('rad_acct')->select('nasipaddress')
            ->where('username', $username)->where('acctsessionid', self::sessionKey($sessionId))
            ->where('nasid', mb_substr($nasid, 0, 32))->where_in('nasipaddress', array_merge(self::legacyKeyForms($nasid), [$key]))
            ->order_by_desc('nasipaddress')->find_one();
        if ($known) {
            return (string) $known['nasipaddress'];
        }
        // A session the NAS started with its NAS-IP-Address and now reports with only its identifier (a Stop sent without the
        // address): the row under that address is this session's when it is verified as the same NAS. Its nasid holds the whole
        // identifier (shorter than the column, so not a cut of a longer one), and only one address has this session with it; a
        // row that merely has the same user and session id on another NAS is never taken
        if (mb_strlen($nasid) < 32) {
            $rows = ORM::for_table('rad_acct')->select('nasipaddress')->distinct()
                ->where('username', $username)->where('acctsessionid', self::sessionKey($sessionId))
                ->where('nasid', $nasid)->where_not_equal('nasipaddress', '')->limit(10)->find_array();
            $addrs = [];
            foreach ($rows as $r) {
                $a = (string) $r['nasipaddress'];
                if (filter_var($a, FILTER_VALIDATE_IP) !== false) {
                    $addrs[$a] = true;
                }
            }
            if (count($addrs) === 1) {
                return (string) array_key_first($addrs);
            }
        }
        $miss = true; // no row of this session found: the identifier's key, for a session not stored yet
        return $key;
    }

    /** legacyNasForms(), without the blank address when the identifier is too long for the nasid column to confirm it whole */
    private static function legacyKeyForms(string $nasid): array
    {
        $forms = self::legacyNasForms($nasid);
        return mb_strlen(trim($nasid)) < 32 ? $forms : array_values(array_filter($forms, 'strlen'));
    }

    /**
     * The NAS key for a packet that carries its NAS-IP-Address ($addr) and a NAS-Identifier: $addr, unless this session has no row
     * under $addr and was started with only the identifier (a Start without the address): then that row's key, so the Stop or
     * update closes it instead of adding a second row. The row counts as this NAS's only when its key is this identifier's hash, or
     * one of the older keys with this identifier in nasid (as legacyNasAddress()); a row of another NAS that merely has the same user
     * and session id is never taken. Throws when the lookup cannot be made (see radius.php and replayAccounting).
     */
    public static function addressedNasKey(string $username, string $sessionId, string $nasid, string $addr): string
    {
        $nasid = trim($nasid);
        $addr = mb_substr(self::normalizeNas($addr), 0, 45);
        if ($nasid === '' || $addr === '') {
            return $addr;
        }
        $key = self::nasIdKey($nasid);
        $rows = ORM::for_table('rad_acct')->select('nasipaddress')
            ->where('username', $username)->where('acctsessionid', self::sessionKey($sessionId))
            ->where_in('nasipaddress', array_values(array_unique(array_merge([$addr, $key], self::legacyKeyForms($nasid)))))
            ->where_raw('(nasipaddress = ? OR nasipaddress = ? OR nasid = ?)', [$addr, $key, mb_substr($nasid, 0, 32)])
            ->order_by_desc('nasipaddress')->limit(10)->find_array();
        $found = array_map('strval', array_column($rows, 'nasipaddress'));
        if (!$found || in_array($addr, $found, true)) {
            return $addr;
        }
        return in_array($key, $found, true) ? $key : $found[0];
    }

    /**
     * The NAS keys a session of a NAS that sends only its NAS-Identifier may have been stored under before the identifier was hashed
     * (nasIdKey()): a blank address, the identifier itself cut to the 45-character column, the short hash an identifier longer than
     * the former 15-character column was given ("h" and 14 hex digits of its MD5), and the identifier cut to that 15-character
     * column (a server that cut it rather than refusing it). The last is listed only when the whole identifier fits the nasid column
     * (under 32 characters), so the nasid a row is checked against confirms it. [''] for no identifier.
     */
    private static function legacyNasForms(string $nasid): array
    {
        $nasid = trim($nasid);
        if ($nasid === '') {
            return [''];
        }
        $forms = ['', mb_substr($nasid, 0, 45)];
        if (strlen($nasid) > 15) {
            $forms[] = 'h' . substr(md5($nasid), 0, 14); // as the writer of that time made it (strlen, on the trimmed identifier)
        }
        $len = mb_strlen($nasid);
        if ($len > 15 && $len < 32) {
            $forms[] = mb_substr($nasid, 0, 15);
        }
        return array_values(array_unique($forms));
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
        // the NAS whose reset mark a replayed packet is checked against, from the whole identifier (before the columns are cut
        // below): a session kept under a blank address or under the raw identifier (rows from before the upgrade) is keyed by
        // that for the row, but its NAS's reset is kept under the identifier's key (closeNas())
        $nasRaw = trim((string) ($p['nasid'] ?? ''));
        $addr = self::normalizeNas($p['nasipaddress'] ?? '');
        $markNas = ($addr === '' || ($nasRaw !== '' && $addr === mb_substr($nasRaw, 0, 45))) ? self::nasIdKey($nasRaw) : $addr;
        // a packet that carried its NAS-IP-Address (radius.php keeps it as _nas_addr, through the queue too) is that address's NAS:
        // its reset mark is the address's, even when the address text equals the NAS-Identifier or the row is kept under the
        // identifier's key (a session the NAS started without the address). The identifier's mark is only for a packet without one
        $given = self::normalizeNas($p['_nas_addr'] ?? '');
        if ($given !== '') {
            $markNas = $given;
        }
        $rawSession = (string) ($p['acctsessionid'] ?? '');
        $p['acctsessionid'] = self::sessionKey($rawSession); // before the cut below, which would drop the end of a long id
        // values longer than their rad_acct column are cut (strict mode would refuse the whole packet, and a replay would never succeed)
        foreach (['acctsessionid' => 64, 'username' => 64, 'realm' => 128, 'nasid' => 32, 'nasportid' => 32, 'nasporttype' => 32, 'macaddr' => 50, 'framedipaddress' => 15] as $col => $max) {
            if (isset($p[$col]) && is_string($p[$col]) && mb_strlen($p[$col]) > $max) {
                $p[$col] = mb_substr($p[$col], 0, $max);
            }
        }
        $p['nasipaddress'] = mb_substr(self::normalizeNas($p['nasipaddress'] ?? ''), 0, 45); // also for packets queued before the spelling was unified
        if (self::$hasSource) {
            // the address the packet came from to FreeRADIUS (nasSource in the REST mapping), when the column is there: kept apart from
            // the session key, which stays the NAS-IP-Address the router writes (the NAS list and disconnects go by that)
            $cols[] = 'nassource';
            $src = (string) ($p['nassource'] ?? '');
            $p['nassource'] = filter_var($src, FILTER_VALIDATE_IP) ? mb_substr(self::normalizeNas($src), 0, 45) : '';
        }
        if (self::$hasService) {
            // Hotspot or PPPOE, when the mapping sends framedProtocol (radius.php); '' when it does not tell
            $cols[] = 'service';
            $p['service'] = in_array($p['service'] ?? '', ['Hotspot', 'PPPOE'], true) ? $p['service'] : '';
        }
        $db = ORM::get_db();
        // a long session id may move an old row to its new key (legacyLongSession()): the move and the write below are one
        // transaction, so a write that fails leaves the row where it was
        $ownTx = false;
        if (mb_strlen($rawSession) > 64) {
            $ownTx = !$db->inTransaction() && $db->beginTransaction();
            try {
                $p['acctsessionid'] = self::legacyLongSession($p, $rawSession, $nasRaw);
            } catch (Throwable $e) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }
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
        if (self::$hasSource) {
            // a packet without it (a mapping not sending it yet) keeps the one saved; before acctstatustype, which $apply reads
            $set = array_slice($set, 0, -1, true) + ['nassource' => "COALESCE(NULLIF(VALUES(nassource), ''), nassource)"] + array_slice($set, -1, 1, true);
        }
        if (self::$hasService) {
            $set = array_slice($set, 0, -1, true) + ['service' => "COALESCE(NULLIF(VALUES(service), ''), service)"] + array_slice($set, -1, 1, true);
        }
        $parts = [];
        foreach ($set as $col => $expr) {
            $parts[] = "{$col} = IF({$apply}, {$expr}, {$col})";
        }
        // independent of which packet owns the counters: the earlier start is restored
        $parts[] = 'dateAdded = LEAST(dateAdded, VALUES(dateAdded))';
        $values = [];
        $marks = [];
        foreach ($cols as $col) {
            if ($col === 'acctstatustype') {
                // a packet (queued and replayed, or live but overtaken by a concurrent Accounting-On/Off) received before its NAS last
                // sent Accounting-On/Off (closeNas()) is about a session that NAS has dropped: stored as Stale, never as a live one.
                // One received after it is not touched by the mark. The mark is read inside this statement, so a closeNas() that commits
                // first is seen here, and one that comes after finds (and closes) the row this writes. A Stop stays a Stop.
                $marks[] = "IF(COALESCE(?, '') <> 'Stop' AND CAST(? AS UNSIGNED) < COALESCE((SELECT MAX(CAST(value AS UNSIGNED)) FROM tbl_appconfig WHERE setting = ?), 0), 'Stale', ?)";
                array_push($values, $type, $p['receivedAt'], self::resetMark($markNas), $type);
                continue;
            }
            $marks[] = '?';
            $values[] = $p[$col] ?? null;
        }
        $stmt = $db->prepare('INSERT INTO rad_acct (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', $marks) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $parts));
        // the connection throws on errors (PDO::ERRMODE_EXCEPTION); a false result is treated the same, never as saved
        try {
            if (!$stmt || !$stmt->execute($values)) {
                throw new RuntimeException('rad_acct write failed: ' . implode(' ', $stmt ? $stmt->errorInfo() : ORM::get_db()->errorInfo()));
            }
            if ($ownTx) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            // an unknown column (1054) or no table (1146): the readiness remembered was for a table that is no longer there as checked
            if ($e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [1054, 1146], true)) {
                self::forgetReady();
            }
            throw $e;
        }
    }

    /**
     * The key for a session id longer than 64 characters: always the hashed one (sessionKey()). Before the upgrade such an id was
     * stored as its first 64 characters; such a row, still open, with no row under the new key yet, and confirmed as this session by
     * what the packet carries (the same user and NAS, and the same MAC and address), is moved to the new key here, once. The
     * association is then kept in the row itself: later packets of this session find it under the new key whatever its status, and no
     * other id sharing the prefix can take that row any more. For a NAS that sends only its NAS-Identifier, the old row may be under a
     * blank address or the identifier itself (with the identifier in nasid): it is moved to the hashed NAS key the packet now uses.
     */
    private static function legacyLongSession(array $p, string $rawSession, string $nasidFull = ''): string
    {
        $key = self::sessionKey($rawSession);
        $mac = (string) ($p['macaddr'] ?? '');
        $ip = (string) ($p['framedipaddress'] ?? '');
        if ($mac === '' || $ip === '') {
            return $key; // nothing to confirm it by
        }
        $nas = (string) $p['nasipaddress'];
        $user = (string) $p['username'];
        if (ORM::for_table('rad_acct')->select('id')->where('username', $user)->where('acctsessionid', $key)->where('nasipaddress', $nas)->find_one()) {
            return $key;
        }
        $legacy = mb_substr($rawSession, 0, 64);
        $find = function ($addrs, $nasid = null) use ($user, $legacy, $mac, $ip) {
            $q = ORM::for_table('rad_acct')->select('id')->where('username', $user)->where('acctsessionid', $legacy)
                ->where_in('nasipaddress', $addrs)->where('macaddr', $mac)->where('framedipaddress', $ip)
                ->where_raw("(acctstatustype IS NULL OR acctstatustype IN ('Start', 'Interim-Update', 'Stale'))");
            if ($nasid !== null) {
                $q->where('nasid', $nasid);
            }
            return $q->find_one();
        };
        $row = $find([$nas]);
        // the same first 64 characters, user, MAC and address are not proof enough: a NAS whose ids differ only past the 64th
        // character (a counter at the end) gives the customer's next session the same prefix. The row is this session only when it
        // started when this packet says the session did (its receive time less the session time), within 10 minutes
        $sameStart = function ($r) use ($p) {
            if (!$r) {
                return null;
            }
            $full = ORM::for_table('rad_acct')->select('dateAdded')->find_one($r['id']);
            $began = $full ? strtotime((string) $full['dateAdded']) : false;
            $at = (int) intdiv((int) ($p['receivedAt'] ?? 0), 1000000) ?: (int) strtotime((string) ($p['dateUpdated'] ?? ''));
            $claimed = $at - (int) ($p['acctsessiontime'] ?? 0);
            return ($began !== false && $at > 0 && abs($began - $claimed) <= 600) ? $r : null;
        };
        $row = $sameStart($row);
        // the whole identifier (the nasid column of $p is already cut to 32): its hash and its 45-character form are made from it,
        // and only the nasid comparison uses the cut one
        $nasid = trim($nasidFull !== '' ? $nasidFull : (string) ($p['nasid'] ?? ''));
        if (!$row && $nasid !== '' && $nas === self::nasIdKey($nasid)) {
            $row = $sameStart($find(self::legacyNasForms($nasid), mb_substr($nasid, 0, 32)));
        }
        if ($row) {
            // the key of the row becomes the packet's (a concurrent insert under it makes this throw: the packet is then queued)
            ORM::raw_execute('UPDATE rad_acct SET acctsessionid = ?, nasipaddress = ? WHERE id = ? AND acctsessionid = ?', [$key, $nas, $row['id'], $legacy]);
        }
        return $key;
    }

    /** The longest queue line the replay reads, newline included, plus one (fgets() length): admission leaves room for the retry fields */
    const QUEUE_LINE_MAX = 1048576;

    /** Bumped when the accounting writer needs more of rad_acct, so a site that was ready is checked again */
    const SCHEMA = 1;

    /**
     * Whether rad_acct is ready for the accounting writer: no database update is running (update.php and migrate.php set
     * update_set_maintenance for the whole run, and leave it on when a statement fails), and the table has the receivedAt
     * column, the unique key on (username, acctsessionid, nasipaddress) and the 45-character nasipaddress. Until then
     * radius.php queues every packet and the replay waits, so the new writer never runs against the old schema (the new files
     * are in place before the database step runs). Once ready, that is remembered in system/cache, so a packet costs one
     * file check (the table itself is checked again once a minute). False when it cannot be told.
     */
    /** The migration generation schemaReady() last found ready in this request (null: not yet) */
    private static $ready = null;

    /**
     * Whether rad_acct has the nassource column (the 2026.12.23 update), as schemaReady() last found: the address each packet came
     * from to FreeRADIUS, which the REST mapping sends as nasSource. Optional: a table without it is still ready, and packets are
     * then written without it, so a site whose database update has not run yet goes on as before.
     */
    private static $hasSource = false;

    /** Whether it has the service column (the 2026.12.25 update): Hotspot or PPPOE. Optional as nassource is */
    private static $hasService = false;

    /** Whether rad_acct tells the service of a session (RestUsage, DataUsage) */
    public static function hasService(): bool
    {
        return self::schemaReady() && self::$hasService;
    }

    /**
     * rad_acct turned out not to fit the writer (a column or the table missing: a table restored on its own from an older backup):
     * the readiness remembered, in this request and in system/cache, is dropped, so the next packet checks the table again and is
     * queued until it fits.
     */
    private static function forgetReady(): void
    {
        global $CACHE_PATH;
        self::$ready = null;
        @unlink(rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'rad_acct_schema.ok');
    }

    public static function schemaReady(): bool
    {
        global $CACHE_PATH, $db_host, $db_name;
        $ready = &self::$ready;
        try {
            // the update mark, and the newest entry of the migration record: a database restored from a backup in place has the record
            // of that backup, so a readiness remembered for the newer schema is not trusted for it (it is checked again)
            [$busy, $generation] = self::updateState();
        } catch (Throwable $e) {
            return false;
        }
        if ($busy) {
            return false;
        }
        if ($ready === $generation) {
            return true;
        }
        self::$hasSource = false;
        self::$hasService = false;
        $mark = rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'rad_acct_schema.ok';
        // the marker names the database it was checked on: a site pointed at another database (or another server) checks again
        $markValue = self::SCHEMA . '|' . substr(sha1((string) $db_host . '|' . (string) $db_name), 0, 16) . '|' . $generation;
        // Trusted for a minute after the table was last checked, then checked again (writing the marker anew). A table replaced by one
        // that misses a column shows itself on the next write (forgetReady() on 1054/1146), but one without the unique key would take
        // duplicate rows without an error: this bounds how long that can go on, at the cost of one schema query a minute rather than
        // one per accounting packet. Until the check succeeds again, packets are queued.
        clearstatcache(true, $mark);
        $age = time() - (int) @filemtime($mark);
        // the marker ends with whether the optional nassource (|s1 or |s0) and service (v1 or v0) columns are there
        $seen = $age >= 0 && $age < 60 ? @file_get_contents($mark) : false;
        if (is_string($seen) && strpos($seen, $markValue . '|s') === 0 && preg_match('/\|s([01])v([01])$/D', $seen, $opt)) {
            self::$hasSource = $opt[1] === '1';
            self::$hasService = $opt[2] === '1';
            $ready = $generation;
            return true;
        }
        try {
            $db = ORM::getDb();
            $col = $db->query("SELECT
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct' AND COLUMN_NAME = 'receivedAt'),
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct' AND COLUMN_NAME = 'nasipaddress' AND CHARACTER_MAXIMUM_LENGTH >= 45),
                (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct' AND INDEX_NAME = 'unique_session_nas'),
                (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct' AND INDEX_NAME = 'unique_session_nas'
                    AND NON_UNIQUE = 0 AND SUB_PART IS NULL AND ((SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'username')
                    OR (SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'acctsessionid') OR (SEQ_IN_INDEX = 3 AND COLUMN_NAME = 'nasipaddress'))),
                (SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct'
                    AND NON_UNIQUE = 0 GROUP BY INDEX_NAME HAVING COUNT(*) = 2 AND SUM(COLUMN_NAME IN ('username', 'acctsessionid')) = 2) u),
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct' AND COLUMN_NAME = 'nassource'),
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rad_acct' AND COLUMN_NAME = 'service')")->fetch(PDO::FETCH_NUM);
        } catch (Throwable $e) {
            return false;
        }
        // unique_session_nas must be a unique key over exactly the three whole columns (not just an index of that name, nor one on a
        // prefix), and the old unique key on (username, acctsessionid) must be gone: it would refuse the same session from a second NAS
        if (!$col || (int) $col[0] < 1 || (int) $col[1] < 1 || (int) $col[2] !== 3 || (int) $col[3] !== 3 || (int) $col[4] !== 0) {
            return false;
        }
        self::$hasSource = (int) $col[5] > 0;
        self::$hasService = (int) $col[6] > 0;
        @file_put_contents($mark, $markValue . (self::$hasSource ? '|s1' : '|s0') . (self::$hasService ? 'v1' : 'v0'), LOCK_EX);
        $ready = $generation;
        return true;
    }

    /**
     * [whether a database update is running, the migration record's newest id] in one query. A site without the record table yet
     * gives '' for the second (the update mark is still read); throws when the database cannot be asked.
     */
    private static function updateState(): array
    {
        try {
            $row = ORM::get_db()->query("SELECT (SELECT COUNT(*) FROM tbl_appconfig WHERE setting = 'update_set_maintenance' AND value IN ('1', '2')),
                (SELECT COALESCE(MAX(id), 0) FROM tbl_migrations)")->fetch(PDO::FETCH_NUM);
            return [(int) $row[0] > 0, (string) $row[1]];
        } catch (Throwable $e) {
            return [self::updateRunning(), ''];
        }
    }

    /**
     * Whether a database update is running (true when that cannot be told): for writers that also run where rad_acct is absent.
     * $unknown is set to true when it could not be told (the true is then a precaution, not a confirmed update)
     */
    public static function updateBusy(&$unknown = null): bool
    {
        $unknown = false;
        try {
            return self::updateState()[0];
        } catch (Throwable $e) {
            $unknown = true;
            return true;
        }
    }

    /**
     * Held (shared) by every accounting write to rad_acct outside the replay: radius.php, closeNas(), the stale cleanup and the cron's
     * removal of old sessions. Migrator::pause() sets the update mark and then takes this lock exclusively once, so a write that holds
     * it either finished before the update began or, taking it after, sees the mark (schemaReady() is asked once it is held) and
     * stays away from the table. The handle, or null when it was not got within $ms (a database update is starting): the caller then
     * does not write. Released by writeUnlock(), or when the request ends.
     */
    public static function writeLock(int $ms = 1000)
    {
        $fh = @fopen(self::queueFile() . '.write', 'c');
        if (!$fh) {
            return null;
        }
        $until = microtime(true) + $ms / 1000;
        while (!flock($fh, LOCK_SH | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($fh);
                return null;
            }
            usleep(10000);
        }
        return $fh;
    }

    public static function writeUnlock($fh): void
    {
        if (is_resource($fh)) {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Whether a database update is running or did not finish (Migrator::pause() marks it '1', or '2' over the admin's own maintenance) */
    private static function updateRunning(): bool
    {
        return ORM::for_table('tbl_appconfig')->where('setting', 'update_set_maintenance')->where_in('value', ['1', '2'])->count() > 0;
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
            // the replay reads a line of up to QUEUE_LINE_MAX - 1 bytes (replaySnapshot), and a retry adds its counters to it: a record
            // without room for them would be dropped there, so it is not queued (a Stop is then refused with 503, and the NAS resends it)
            if (strlen($line) >= self::QUEUE_LINE_MAX - 256) {
                return false;
            }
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
            // opened for reading too (no append mode): the last byte is checked before writing. Only this lock's holder writes the
            // file, so the end found here stays the end
            $created = !is_file($file);
            $fh = @fopen($file, 'c+b');
            if (!$fh) {
                return false;
            }
            $before = (int) (fstat($fh)['size'] ?? 0);
            if ($before > 0) {
                // a record left incomplete (a write cut short by a crash or a full disk): a newline first ends it, so this packet starts
                // a line of its own instead of being joined to it (the replay drops the broken line, never this one). Every complete
                // record before it is left as it is
                if (fseek($fh, $before - 1) !== 0 || ($last = fread($fh, 1)) === false || strlen($last) !== 1) {
                    fclose($fh);
                    return false;
                }
                if ($last !== "\n") {
                    $line = "\n" . $line;
                }
            }
            if (fseek($fh, 0, SEEK_END) !== 0) {
                fclose($fh);
                return false;
            }
            $written = @fwrite($fh, $line);
            // flushed to the disk, not just to the system's cache: a Stop answered as queued must survive a crash or power loss
            $ok = $written === strlen($line) && fflush($fh) && (!function_exists('fsync') || @fsync($fh));
            if (!$ok) {
                // an incomplete line would corrupt the next one: back to what was there
                @ftruncate($fh, $before);
            }
            fclose($fh);
            // a file this made: its name must be on the disk too (the folder's entry synced), or a crash could lose the whole file. Not
            // synced: not reported as stored (the record stays; a Stop is then refused and resent, and a duplicate is harmless)
            return $ok && (!$created || self::syncDir(dirname($file)));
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
        $out = ['replayed' => 0, 'failed' => 0, 'quarantined' => 0, 'quarantined_stop' => 0];
        $file = self::queueFile();
        clearstatcache(true);
        if ((int) @filesize($file) === 0 && !self::snapshots($file)) {
            return $out;
        }
        if (!self::schemaReady()) {
            return $out; // a database update is running or unfinished: the packets wait for it (see schemaReady())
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
                if ($state['stop'] || !empty($state['halt']) || $state['tried'] >= $state['max'] || $state['streak'] >= 25) {
                    break;
                }
            }
            if ($out['replayed'] > 0 || $out['failed'] > 0 || $out['quarantined'] > 0) {
                try {
                    $q = $out['quarantined'] > 0 ? ", {$out['quarantined']} refused by the database and set aside ({$out['quarantined_stop']} Stop)" : '';
                    _log("RADIUS accounting queue: {$out['replayed']} packet(s) written, {$out['failed']} still waiting{$q}", 'CRON');
                    RadiusRestLog::write($out['failed'] > 0 || $out['quarantined'] > 0 ? 'error' : 'info', "Accounting queue replayed by the cron: {$out['replayed']} packet(s) written, {$out['failed']} still waiting{$q}");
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
        $created = !is_file($qfile);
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
        // the queue's copy is dropped on true: a file this made must have its name on the disk first (see queueAccounting())
        return $ok && (!$created || self::syncDir(dirname($qfile)));
    }

    /**
     * Makes the folder's entries (a file created or renamed in it) durable: true once synced. Windows has no way to sync a folder
     * (its file system records the entry with the file): true there. Elsewhere a folder that cannot be opened or synced is false.
     */
    private static function syncDir(string $dir): bool
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('fsync')) {
            return true;
        }
        $h = @fopen($dir, 'r');
        if (!$h) {
            return false;
        }
        $ok = @fsync($h);
        fclose($h);
        return (bool) $ok;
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
                // reported and counted as a failure (not a silent "nothing to do"); the snapshot is not touched, so the next run tries it
                // again. A ".new" file this made is removed
                self::logQuietly('Accounting queue: ' . basename(!$in ? $snap : $tmp) . ' could not be opened (' . (!$in ? 'reading' : 'writing')
                    . ', check the permissions of system/cache); its packets are tried on the next run');
                $out['failed']++;
                $state['stop'] = true;
                if ($left) {
                    fclose($left);
                    $left = null;
                    @unlink($tmp);
                }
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
            while (($line = fgets($in, self::QUEUE_LINE_MAX)) !== false) {
                if (substr($line, -1) !== "\n" && !feof($in)) {
                    // longer than any packet: not one. Drop it up to its end.
                    while (($rest = fgets($in, self::QUEUE_LINE_MAX)) !== false && substr($rest, -1) !== "\n") {
                    }
                    continue;
                }
                if (trim($line) === '') {
                    continue;
                }
                $p = json_decode($line, true);
                // an Accounting-On/Off that radius.php could not apply (closeNas()): it closes only the rows received before it, and a
                // packet received before it and replayed after finds its mark, so it is applied in any order and holds nothing back
                $isReset = is_array($p) && !empty($p['_reset']);
                if ($isReset) {
                    $keys = [];
                } else {
                    if (!is_array($p) || !isset($p['username'], $p['acctsessionid']) || (string) $p['username'] === '' || (string) $p['acctsessionid'] === '') {
                        continue;
                    }
                    // The unique index compares with utf8mb4_general_ci: case-insensitive, trailing spaces ignored, an accented letter equal
                    // to its plain one (Café = Cafe), ß equal to s, and every character outside the Basic Multilingual Plane equal to every
                    // other. PHP cannot repeat that exactly, so the key is made coarser instead, never finer: two values the database takes
                    // as one always share it. Trailing spaces go, and every letter and every character outside ASCII becomes "*" (one per
                    // character, as the collation compares one character with one); digits and punctuation, which only equal themselves,
                    // stay. Two different rows that share a key only wait for each other; two packets of one row never miss each other.
                    $fold = function ($v) {
                        $v = rtrim((string) $v, ' ');
                        // not valid UTF-8 (cannot happen after json_decode): one key for all such values, which is coarser still
                        return preg_replace('/[A-Za-z]|[^\x00-\x7F]/u', '*', $v) ?? '*';
                    };
                    // the NAS spelled as the writer stores it (saveAccounting); kept that way when the packet is written back for a retry
                    $p['nasipaddress'] = self::normalizeNas($p['nasipaddress'] ?? '');
                    // Held under the session the packet writes: (username, session id), folded as above and kept as a tuple, so no delimiter
                    // inside one can make two sessions look like one. The NAS is left out: a packet that carries only a NAS-Identifier may
                    // be written under a blank address, an older key of that identifier, its hash or the NAS's address (legacyNasAddress()
                    // decides it only when the packet is written), so every packet of a user and session id is kept in order whichever NAS
                    // row it ends up in. The username as saveAccounting() stores it (cut to its 64-character column)
                    $keys = [json_encode([$fold(mb_substr((string) $p['username'], 0, 64)), $fold(self::sessionKey($p['acctsessionid']))], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
                }
                $isBlocked = false;
                foreach ($keys as $k) {
                    $isBlocked = $isBlocked || isset($state['blocked'][$k]);
                }
                // held back behind an earlier packet of its session that is waiting
                if ($isBlocked) {
                    foreach ($keys as $k) {
                        $state['blocked'][$k] = true;
                    }
                    $keep($line);
                    continue;
                }
                // over the bound, or the database is most likely down: streamed on unchanged, and its session is not held back
                // (nothing is being replayed any more, so there is no later packet to keep in order)
                if (!empty($state['halt']) || $state['tried'] >= $state['max'] || $state['streak'] >= 25) {
                    $keep($line);
                    continue;
                }
                if ((int) ($p['_next'] ?? 0) > $state['now']) {
                    foreach ($keys as $k) {
                        $state['blocked'][$k] = true; // still backing off: this session's later packets wait too
                    }
                    $keep($line);
                    continue;
                }
                // a database update that began after this run started: nothing more is written (Migrator::pause() waits for
                // this run to end); this packet and the rest stay queued, in order, for the run after the update
                try {
                    $updating = self::updateRunning();
                } catch (Throwable $e) {
                    $updating = true;
                }
                if ($updating) {
                    $state['halt'] = true;
                    $keep($line);
                    continue;
                }
                $state['tried']++; // a Stop counts like any other: the bound holds for every packet
                try {
                    if ($isReset) {
                        self::closeNas((string) ($p['nas'] ?? ''), (int) ($p['receivedAt'] ?? 0), (string) ($p['nasid'] ?? ''));
                    } elseif (!empty($p['_nasid_unresolved'])) {
                        // the lookup for the NAS's row failed when this was received: made now. A packet with its address looks for an
                        // identifier-only row of its session, one with only the identifier for a blank-address row of the old format
                        // (looked up now, after the packets queued before it were applied: a miss now is a session not stored yet)
                        $given = (string) ($p['_nas_addr'] ?? '');
                        if ($given === '' && filter_var((string) $p['nasipaddress'], FILTER_VALIDATE_IP) !== false) {
                            $given = (string) $p['nasipaddress']; // queued before _nas_addr was kept
                        }
                        $p['nasipaddress'] = $given !== ''
                            ? self::addressedNasKey((string) $p['username'], (string) $p['acctsessionid'], (string) ($p['nasid'] ?? ''), $given)
                            : self::legacyNasAddress((string) $p['username'], (string) $p['acctsessionid'], (string) ($p['nasid'] ?? ''));
                        unset($p['_nasid_unresolved']);
                    }
                    if (!$isReset) {
                        self::saveAccounting($p, true);
                    }
                    $out['replayed']++;
                    $state['streak'] = 0;
                } catch (Throwable $e) {
                    if (self::permanentFailure($e)) {
                        // a packet the database will never take (bad data): set aside for the operator, so it neither retries for
                        // ever nor holds back stale cleanup. Dropped from the queue only once it is safely in the quarantine file.
                        if (self::quarantine($line)) {
                            $out['quarantined']++;
                            if (($p['acctstatustype'] ?? null) === 'Stop') {
                                $out['quarantined_stop']++; // a session's final usage that was refused: for the operator to enter by hand
                            }
                            continue;
                        }
                    }
                    $out['failed']++;
                    $state['streak']++;
                    foreach ($keys as $k) {
                        $state['blocked'][$k] = true;
                    }
                    $p['_tries'] = (int) ($p['_tries'] ?? 0) + 1;
                    $p['_next'] = $state['now'] + min(3600, 60 * (2 ** min(6, $p['_tries'] - 1)));
                    $again = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    // kept, a Stop included; as it was when the retry fields would take it past what the replay reads (it is then tried
                    // again on the next run, without the delay, rather than dropped as too long)
                    $keep($again !== false && strlen($again) + 1 < self::QUEUE_LINE_MAX ? $again : $line);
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
            } elseif (!self::syncDir(dirname($snap))) {
                // the new snapshot is in place but its entry may not be on the disk yet: a crash could bring the older one back (its
                // packets are then replayed again, which is harmless). Nothing more is replayed in this run
                $state['stop'] = true;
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
            // the queue's records now live only under the snapshot's name: that entry is made durable before it is reported as taken
            return @rename($file, $snap) && self::syncDir(dirname($snap));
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
