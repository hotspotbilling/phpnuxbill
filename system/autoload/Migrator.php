<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * Applies the database changes in system/updates.json and remembers, in the database itself, which ones are done.
 *
 * - The record is the table tbl_migrations (one row per statement), so restoring a database backup restores its own record, and clearing
 *   the cache folder cannot make the history run again.
 * - A new install and an existing site are given a baseline: everything up to the version they are on counts as applied, so only newer
 *   changes run.
 * - Each statement is recorded as it finishes, so a request that dies halfway resumes where it stopped.
 * - The run stops at the first real error. Nothing after it runs until it is fixed, because later changes may depend on it.
 *
 * Plain PDO only: it has to work while the rest of the program is being replaced (update.php) and from the command line.
 */
class Migrator
{
    /** MySQL answers these when a change is already in place: harmless on a re-run. */
    const ALREADY = [1050, 1060, 1061, 1068, 1091];

    private $db;
    private $updates = [];
    private $locked = false;
    private $updatesFile;

    public function __construct(PDO $db, $updatesFile)
    {
        $this->db = $db;
        $this->updatesFile = (string) $updatesFile;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // an EXECUTE of a guarded statement can answer with a result set (the "nothing to do" branch is a SELECT); it must not block the next query
        $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $data = is_file($updatesFile) ? json_decode((string) file_get_contents($updatesFile), true) : [];
        $this->updates = is_array($data) ? $data : [];
        uksort($this->updates, 'version_compare'); // oldest first, whatever order the file is in
    }

    public function ensureTable()
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS tbl_migrations (
            id int(11) NOT NULL AUTO_INCREMENT,
            version varchar(32) NOT NULL,
            position int(11) NOT NULL,
            stmt_hash char(40) NOT NULL,
            status enum('ok','skipped','baseline','failed') NOT NULL,
            error text DEFAULT NULL,
            applied_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY version_position (version, position)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function versions()
    {
        return array_keys($this->updates);
    }

    /** True when nothing has ever been recorded: a site that has not used this record yet. */
    public function isEmpty()
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM tbl_migrations')->fetchColumn() === 0;
    }

    /**
     * Give a site its starting point. Versions in $doneVersions (an older record) and every version up to $upToVersion count as applied.
     * Only does anything while the record is empty, so it is safe to call before every run.
     *
     * @return int number of versions marked
     */
    public function baseline($upToVersion, array $doneVersions = [])
    {
        // Creating the record table is DDL and commits implicitly: inside a transaction of the caller's it would commit their work. Refuse before
        // any DDL runs.
        if ($this->db->inTransaction()) {
            throw new LogicException('Migrator::baseline() cannot be called inside a database transaction, because creating the record table would commit it.');
        }
        // a starting point that is not a version number ("the previous version") would cover nothing, so the whole history would run again
        if ($upToVersion !== '' && !preg_match('/^\d+(\.\d+)*$/', (string) $upToVersion)) {
            throw new InvalidArgumentException('Migrator::baseline() needs a version number such as 2026.11.7, not "' . $upToVersion . '".');
        }
        $this->ensureTable(); // DDL commits implicitly, so it stays outside the transaction below
        if (!$this->lock()) {
            throw new RuntimeException('Another database update is running. Wait for it to finish, then try again.');
        }
        // all or nothing: a baseline cut off halfway would leave the record non-empty, so a later call would never complete it
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            if (!$this->isEmpty()) {
                if ($own) {
                    $this->db->commit();
                }
                return 0;
            }
            $n = 0;
            // A marker row, so that the record is no longer empty even when no version is covered (an unknown starting point, or one older than
            // every migration): the next run then knows a starting point was chosen. Statement positions start at 0, so -1 never matches one.
            $this->record(substr(($upToVersion !== '' ? $upToVersion : 'none'), 0, 32), -1, 'baseline', 'baseline', null);
            foreach ($this->updates as $version => $queries) {
                $isDone = in_array((string) $version, array_map('strval', $doneVersions), true)
                    || ($upToVersion !== '' && preg_match('/^\d/', $upToVersion) && version_compare((string) $version, $upToVersion, '<='));
                if ($isDone) {
                    foreach (array_values($queries) as $pos => $q) {
                        $this->record($version, $pos, $q, 'baseline', null);
                    }
                    $n++;
                }
            }
            if ($own) {
                $this->db->commit();
            }
            return $n;
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } finally {
            $this->unlock();
        }
    }

    /** The first Ultimate version. The changes before it are Legacy's: some of them undo newer ones, so they never run again on a guess. */
    private const ULTIMATE = '2025.8.15';

    /** Made by an old version for a page that is switched off: a new install does not have it, so it is not missed. */
    private const UNUSED = ['tbl_invoices'];

    /** Whether the database step of an update still has to run here: changes are pending, or nothing was ever recorded. Changes nothing. */
    public function unfinished()
    {
        return !$this->db->query("SHOW TABLES LIKE 'tbl\\_migrations'")->fetchColumn() || $this->isEmpty() || $this->todo() !== [];
    }

    /** The tables ('t'), columns ('t.c') and indexes ('t#i') this database has, in lower case, as keys. */
    private function schema()
    {
        $have = [];
        foreach ($this->db->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_NUM) as [$t, $c]) {
            $have[strtolower($t)] = $have[strtolower("$t.$c")] = true;
        }
        foreach ($this->db->query('SELECT DISTINCT TABLE_NAME, INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_NUM) as [$t, $i]) {
            $have[strtolower("$t#$i")] = true;
        }
        return $have;
    }

    /**
     * What a statement (or the statement inside a SET @s guard) makes and takes away, named as in schema().
     *
     * @return array [list of what it makes, [what it takes away => its new name, or '' when it is dropped]]
     */
    private static function effects($sql)
    {
        $makes = $gone = [];
        if (preg_match('/^\s*(CREATE|DROP)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?(\w+)/i', $sql, $m)) {
            if (strtoupper($m[1]) === 'CREATE') {
                $makes[] = strtolower($m[2]);
            } else {
                $gone[strtolower($m[2])] = '';
            }
        } elseif (preg_match_all('/ALTER\s+TABLE\s+`?(\w+)`?((?:(?!ALTER\s+TABLE).)*)/is', $sql, $alters, PREG_SET_ORDER)) {
            foreach ($alters as [, $t, $body]) {
                $t = strtolower($t);
                preg_match_all('/\bADD\s+(?:COLUMN\s+)?(?:IF\s+NOT\s+EXISTS\s+)?`(\w+)`/i', $body, $cols);
                preg_match_all('/\bADD\s+(?:UNIQUE\s+)?(?:KEY|INDEX)\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $body, $keys);
                preg_match_all('/\bCHANGE\s+(?:COLUMN\s+)?`(\w+)`\s+`(\w+)`/i', $body, $renames, PREG_SET_ORDER);
                preg_match_all('/\bDROP\s+(?:COLUMN\s+)?`(\w+)`/i', $body, $drops);
                foreach ($cols[1] as $c) {
                    $makes[] = strtolower("$t.$c");
                }
                foreach ($keys[1] as $k) {
                    $makes[] = strtolower("$t#$k");
                }
                foreach ($renames as [, $from, $to]) {
                    if (strcasecmp($from, $to) !== 0) {
                        $makes[] = strtolower("$t.$to");
                        $gone[strtolower("$t.$from")] = strtolower("$t.$to");
                    }
                }
                foreach ($drops[1] as $c) {
                    $gone[strtolower("$t.$c")] = '';
                }
            }
        }
        return [$makes, $gone];
    }

    /**
     * For every version, what shows that its changes really ran: the columns and indexes no earlier version makes. Not on the tables
     * Ultimate adds, which the program also makes by itself when it needs them, nor on the FreeRADIUS tables, which a site may not have.
     */
    private function proofs()
    {
        $own = $made = $proof = [];
        foreach ($this->updates as $version => $queries) {
            foreach ($queries as $q) {
                foreach (self::effects($q)[0] as $thing) {
                    if (version_compare((string) $version, self::ULTIMATE, '>=') && strpbrk($thing, '.#') === false) {
                        $own[$thing] = true;
                    }
                    if (!isset($made[$thing])) {
                        $made[$thing] = true;
                        $proof[$version][] = $thing;
                    }
                }
            }
        }
        foreach ($proof as $version => $things) {
            $proof[$version] = array_values(array_filter($things, function ($thing) use ($own) {
                $t = strtok($thing, '.#');
                return !isset($own[$t]) && !preg_match('/^(nas$|rad)/', $t);
            }));
        }
        return $proof;
    }

    /**
     * The recorded changes that have to run after all, because this database does not have what they make: an update that hid its errors,
     * or a starting point chosen by a version number, records changes that are not there. Only looked for when a table or column is
     * missing. What was only assumed ('baseline') and cannot be seen in the tables (a change of data, of a column's type) runs again only
     * when nothing shows that its update ever ran, so that settings changed since then are not touched.
     *
     * @param array $done "version#position" => [hash, status], as recorded
     * @return array "version#position" => true
     */
    private function reopened(array $done)
    {
        $last = []; // what every change together leaves in the database: thing => whether it is recorded as made
        $have = $this->schema();
        foreach ($this->updates as $version => $queries) {
            foreach (array_values($queries) as $pos => $q) {
                [$makes, $gone] = self::effects($q);
                foreach ($gone as $thing => $to) {
                    if ($to === '' || isset($have[$to])) {
                        unset($last[$thing]);
                    }
                }
                foreach ($makes as $thing) {
                    $last[$thing] = isset($done[$version . '#' . $pos]);
                }
            }
        }
        $tables = $columns = $indexes = [];
        foreach (array_diff_key(array_filter($last), $have) as $thing => $x) {
            $t = strtok($thing, '.#');
            if ($t === $thing) {
                if (!in_array($t, self::UNUSED, true) && !preg_match('/^(nas$|rad)/', $t)) { // the FreeRADIUS tables exist only on a site that installed them
                    $tables[] = $t;
                }
            } elseif (isset($have[$t])) {
                if (strpos($thing, '#') !== false) {
                    $indexes[$thing] = true;
                } else {
                    $columns[] = explode('.', $thing);
                }
            }
        }
        if (!$tables && !$columns) {
            return [];
        }
        $proof = $this->proofs();
        $assumed = function ($version) use ($done) {
            return ($done[$version . '#0'][1] ?? '') === 'baseline';
        };
        // whether a version ran before the record was started: by its own proof, else by that of the versions after it (they run in
        // order), else by that of the ones before it
        $ran = function ($version) use ($proof, $assumed, $have) {
            $after = $before = [];
            foreach ($proof as $v => $things) {
                if (version_compare((string) $v, self::ULTIMATE, '>=') && $assumed($v)) {
                    if (version_compare((string) $v, (string) $version, '>')) {
                        $after = array_merge($after, $things);
                    } else {
                        $before = array_merge($before, $things);
                    }
                }
            }
            return array_intersect_key(array_flip(($proof[$version] ?? []) ?: ($after ?: $before)), $have) !== [];
        };
        $names = function ($word, $sql) {
            return preg_match('/\b' . $word . '\b/i', $sql) === 1;
        };
        $out = $met = [];
        foreach ($this->updates as $version => $queries) {
            $queries = array_values($queries);
            foreach (self::groups($queries) as $group) {
                $sql = implode("\n", array_intersect_key($queries, array_flip($group)));
                $makes = self::effects($sql)[0];
                $met += array_flip($makes); // what names a missing thing counts from the change that makes it on: before it, it cannot run
                $again = false;
                foreach ($tables as $t) {
                    $again = $again || (isset($met[$t]) && $names($t, $sql));
                }
                if (!$again && ($done[$version . '#' . $group[0]][1] ?? '') === 'baseline') {
                    foreach ($columns as [$t, $c]) {
                        $again = $again || (isset($met["$t.$c"]) && $names($t, $sql) && $names($c, $sql));
                    }
                    if (!$again && version_compare((string) $version, self::ULTIMATE, '>=')) {
                        $gap = array_intersect_key(array_flip($makes), $indexes) !== [];
                        // a guarded index can be missing on purpose (another one does its work), so that alone proves nothing
                        $again = $gap && count($group) === 1 || ($gap || !$makes) && !$ran($version);
                    }
                }
                foreach ($again ? $group : [] as $pos) {
                    if (isset($done[$version . '#' . $pos])) {
                        $out[$version . '#' . $pos] = true;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The version a Legacy database without any record is at, read from its tables and columns: the last version before the first
     * Ultimate one whose additions are all there. An earlier addition that is missing stays pending (reopened()). '' when this is not a
     * Legacy database, or it cannot be told.
     */
    public function legacyVersion()
    {
        $have = $this->schema();
        if (isset($have['tbl_push_subscriptions']) || isset($have['tbl_referral_relationships'])) {
            return '';
        }
        return $this->versionOf($have, false);
    }

    /**
     * The version a database without any record is at, read from what it has, for when nothing else tells it. From the first Ultimate
     * version on it stops at the first one that is not all there, and what comes after runs (again). '' when it cannot be told.
     */
    public function schemaVersion()
    {
        return $this->versionOf($this->schema(), true);
    }

    private function versionOf(array $have, $ultimate)
    {
        $at = '';
        foreach ($this->proofs() as $version => $things) {
            $later = version_compare((string) $version, self::ULTIMATE, '>=');
            if ($later && !$ultimate) {
                break;
            }
            if ($things && !array_diff_key(array_flip($things), $have)) {
                $at = (string) $version;
            } elseif ($things && $later) {
                break;
            }
        }
        return $at;
    }

    /**
     * The starting point written by an older updater as text ("the previous version") instead of a version number. It covered no version,
     * so the whole history counts as pending; running it would let old changes undo newer ones. Returns that text, or null when all is well.
     */
    public function badBaseline()
    {
        $st = $this->db->query("SELECT version FROM tbl_migrations WHERE status = 'baseline' AND position = -1");
        foreach ($st ? $st->fetchAll(PDO::FETCH_COLUMN) : [] as $v) {
            if ($v !== 'none' && !preg_match('/^\d+(\.\d+)*$/', (string) $v)) {
                return (string) $v;
            }
        }
        return null;
    }

    /** How to repair a bad starting point (the update page has a Repair button that does the same). */
    public static function badBaselineHelp($filesVersion = '')
    {
        return 'The list of database updates already done is damaged, so old updates look unfinished. Open update.php in the browser and '
            . 'press "Repair the list", or from the command line run: php system/cron/migrate.php --repair=VERSION, where VERSION is the '
            . 'version this database was last fully updated to. Find it out first (the version before your last update, or the last one '
            . 'that finished): a version that is too new marks unfinished database updates as done.';
    }

    /**
     * Repair a bad starting point: replace the marker with $version and count every update up to it as done. Updates the record shows
     * as run (ok or skipped) stay as they are, so a repair to an earlier version never makes them pending again; a failed one up to
     * $version is taken as in place. Runs under the migration lock and in one transaction, and only while the starting point is bad, so
     * it can never touch a good record.
     *
     * @return bool false when there was nothing to repair
     */
    public function repairBaseline($version)
    {
        if (!preg_match('/^\d+(\.\d+)*$/', (string) $version)) {
            throw new InvalidArgumentException('Enter a version number such as 2026.11.7.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Migrator::repairBaseline() cannot be called inside a database transaction.');
        }
        $this->ensureTable(); // DDL commits implicitly, so it stays outside the transaction below
        if (!$this->lock()) {
            throw new RuntimeException('Another database update is running. Wait for it to finish, then try again.');
        }
        try {
            if ($this->badBaseline() === null) { // checked again under the lock: another request may have repaired it
                return false;
            }
            $this->db->beginTransaction();
            try {
                $this->db->exec("DELETE FROM tbl_migrations WHERE status = 'baseline' AND position = -1");
                $this->record(substr((string) $version, 0, 32), -1, 'baseline', 'baseline', null);
                $kept = [];
                foreach ($this->db->query("SELECT version, position FROM tbl_migrations WHERE status IN ('ok', 'skipped')") as $r) {
                    $kept[$r['version'] . '#' . $r['position']] = true;
                }
                foreach ($this->updates as $v => $queries) {
                    if (version_compare((string) $v, (string) $version, '>')) {
                        continue;
                    }
                    foreach (array_values($queries) as $pos => $q) {
                        if (empty($kept[$v . '#' . $pos])) {
                            $this->record($v, $pos, $q, 'baseline', null); // new, or a failed one taken as in place
                        }
                    }
                }
                $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack(); // the record stays exactly as it was
                }
                throw $e;
            }
            return true;
        } finally {
            $this->unlock();
        }
    }

    /**
     * @return array of [version, position, sql] not yet applied, in the order they will run. It includes the recorded changes a run
     *               takes up again (reopened()); nothing is changed by asking
     */
    public function pending()
    {
        $this->ensureTable();
        return $this->todo();
    }

    /** The changes on record: "version#position" => [hash, status]. A failed one is not done. */
    private function done()
    {
        $done = [];
        foreach ($this->db->query("SELECT version, position, stmt_hash, status FROM tbl_migrations WHERE status <> 'failed' AND position >= 0") as $r) {
            $done[$r['version'] . '#' . $r['position']] = [$r['stmt_hash'], $r['status']];
        }
        return $done;
    }

    /** @param array|null $done the record to go by; null: the one in the database */
    private function todo($done = null)
    {
        $done = $done ?? $this->done();
        $done = array_diff_key($done, $this->reopened($done));
        $out = [];
        foreach ($this->updates as $version => $queries) {
            $queries = array_values($queries);
            foreach (self::groups($queries) as $group) {
                // an edited statement counts as new: it runs again (the "already there" codes keep that harmless)
                $todo = false;
                foreach ($group as $pos) {
                    if (($done[$version . '#' . $pos][0] ?? null) !== sha1($queries[$pos])) {
                        $todo = true;
                    }
                }
                // a SET @s / PREPARE / EXECUTE / DEALLOCATE group lives in one connection, so it runs again as a whole, never from the middle
                foreach ($todo ? $group : [] as $pos) {
                    $out[] = [(string) $version, $pos, $queries[$pos]];
                }
            }
        }
        return $out;
    }

    /** Positions of a version's statements, grouped: a SET @var ... DEALLOCATE PREPARE run is one group, anything else stands alone. */
    private static function groups(array $queries)
    {
        $groups = [];
        $cur = null;
        foreach ($queries as $pos => $q) {
            if ($cur === null && preg_match('/^\s*SET\s+@\w+\s*=/i', $q) && isset($queries[$pos + 1]) && preg_match('/^\s*PREPARE\b/i', $queries[$pos + 1])) {
                $cur = [];
            }
            if ($cur !== null) {
                $cur[] = $pos;
                if (preg_match('/^\s*(DEALLOCATE|DROP)\s+PREPARE\b/i', $q)) {
                    $groups[] = $cur;
                    $cur = null;
                }
                continue;
            }
            $groups[] = [$pos];
        }
        if ($cur !== null) {
            $groups[] = $cur; // an unfinished group at the end of a version
        }
        return $groups;
    }

    /**
     * Put the customer side into maintenance mode (the setting the admin can switch in Settings) while tables change, and remember that
     * this was done here so resume() only undoes what pause() did. Staff pages are not affected. Does nothing if the mode is already on.
     */
    public function pause()
    {
        // read and marked under the migration lock (the one resume() takes): two runs started together cannot both find no mark, and
        // the second take the first one's maintenance mode for the admin's own
        if (!$this->lock()) {
            throw new RuntimeException('Another database update is running. Wait for it to finish, then try again.');
        }
        try {
            $cfg = $this->setting('maintenance_mode');
            $mark = $this->setting('update_set_maintenance');
            if ($mark === null) {
                if ($cfg === '1') {
                    // the admin's own maintenance mode: left as it is, but the update is still marked as running ('2'), so the RADIUS
                    // accounting writer queues its packets meanwhile (RadiusSessions::schemaReady())
                    $this->setSetting('update_set_maintenance', '2');
                } else {
                    // both or neither: maintenance switched on without the mark would never be lifted by resume() (it would look
                    // like the admin's own), and the mark without maintenance would lift a mode nobody set
                    $own = !$this->db->inTransaction();
                    if ($own) {
                        $this->db->beginTransaction();
                    }
                    try {
                        $this->setSetting('maintenance_mode', '1');
                        $this->setSetting('update_set_maintenance', '1');
                        if ($own) {
                            $this->db->commit();
                        }
                    } catch (Throwable $e) {
                        if ($own && $this->db->inTransaction()) {
                            $this->db->rollBack();
                        }
                        throw $e;
                    }
                }
            }
        } finally {
            $this->unlock();
        }
        // Accounting writes that began before the mark was set are waited for: a replay of queued packets (it holds the ".run" lock and
        // checks the mark before every write) and live ones from radius.php and the cron (they hold the ".write" lock shared, and check
        // the mark once they hold it, RadiusSessions::writeLock()). Once both are got here, every later write sees the mark and queues.
        // The files are found from this file's place (system/cache), not through RadiusSessions: the updaters load no autoloader.
        // Not got within a minute (or a lock file that cannot be opened): the update does not start; the mark stays, so accounting keeps
        // being queued, and the next run tries again.
        $queue = dirname($this->updatesFile) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'radius_acct_retry.jsonl';
        foreach (['.run', '.write'] as $suffix) {
            $fh = @fopen($queue . $suffix, 'c');
            if (!$fh && is_file($queue . $suffix)) {
                // made by another user (the cron's, when it is not the web server's) and not writable for this one: a lock needs no
                // write access, so it is opened for reading, and the update waits for the writers all the same
                $fh = @fopen($queue . $suffix, 'r');
            }
            $got = false;
            if ($fh) {
                $until = microtime(true) + 60;
                while (!($got = flock($fh, LOCK_EX | LOCK_NB)) && microtime(true) < $until) {
                    usleep(50000);
                }
                if ($got) {
                    flock($fh, LOCK_UN);
                }
                fclose($fh);
            }
            if (!$got) {
                throw new RuntimeException('RADIUS accounting is still being written (' . basename($queue . $suffix) . ' is busy or cannot be opened in system/cache): the database update was not started. Try again in a moment.');
            }
        }
    }

    /** Lift the maintenance mode set by pause(); a mode the admin switched on themselves is left alone. */
    public function resume()
    {
        // only by the run that holds the migration lock, and only once nothing is left: a caller that finished (and let the lock go)
        // must not lift the mark while another run has started meanwhile
        if (!$this->lock()) {
            return;
        }
        try {
            if ($this->pending()) {
                return;
            }
            $this->lift();
        } finally {
            $this->unlock();
        }
    }

    private function lift()
    {
        $mark = $this->setting('update_set_maintenance');
        if ($mark === '1') {
            $this->setSetting('maintenance_mode', '0');
        }
        if ($mark !== null) {
            $this->db->exec("DELETE FROM tbl_appconfig WHERE setting = 'update_set_maintenance'");
        }
    }

    private function setting($name)
    {
        $st = $this->db->prepare('SELECT value FROM tbl_appconfig WHERE setting = ?');
        $st->execute([$name]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function setSetting($name, $value)
    {
        if ($this->setting($name) === null) {
            $this->db->prepare('INSERT INTO tbl_appconfig (setting, value) VALUES (?, ?)')->execute([$name, $value]);
        } else {
            $this->db->prepare('UPDATE tbl_appconfig SET value = ? WHERE setting = ?')->execute([$value, $name]);
        }
    }

    /**
     * What a run would do, for a look before anything changes: the statements that would run, the tables they touch with their size,
     * whether the database account may change tables, and the free disk space where the data lives.
     *
     * @param string|null $updatesFile an updates.json to look at instead of the installed one (the package that is about to be installed)
     * @param string|null $from        the version the site is on, for a site with no record yet
     * @return array count, tables [name => [rows, mb]], problems (strings that should stop the update), warnings (worth reading, never stop it), free_mb (null when unknown)
     */
    public function preflight($updatesFile = null, $from = null)
    {
        $other = $updatesFile ? new self($this->db, $updatesFile) : $this;
        $out = ['count' => 0, 'tables' => [], 'problems' => [], 'warnings' => [], 'free_mb' => null];
        try {
            $grants = implode(' ', $this->db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN));
            $all = (bool) preg_match('/\\bALL PRIVILEGES\\b/i', $grants);
            $missing = [];
            foreach (['ALTER', 'CREATE', 'DROP', 'INDEX'] as $priv) {
                if (!$all && !preg_match('/\\b' . $priv . '\\b/i', $grants)) {
                    $missing[] = $priv;
                }
            }
            // only a warning: SHOW GRANTS does not show roles or privileges held through other accounts, so it can be wrong
            if ($missing) {
                $out['warnings'][] = 'The database account does not appear to have ' . implode(', ', $missing) . ' permission, which the changes need.';
            }
        } catch (PDOException $e) {
            // grants cannot be read on this server: the run itself will report a refused statement
        }
        try {
            $this->ensureTable();
        } catch (PDOException $e) {
            // without its record table the run cannot start, and what is pending is unknown: the check is incomplete, so it must stop the update
            $out['problems'][] = 'The migration record table cannot be created or read, so the database changes cannot be checked or applied: ' . $e->getMessage();
            return $out;
        }
        $names = [];
        $maybe = []; // tables a guarded change may rebuild: which branch runs is only known when it runs
        $done = null;
        if ($from !== null && $from !== '' && $this->isEmpty()) {
            // a site with no record yet starts from the version it is on (a Legacy one from what its tables say, as the update does)
            $done = [];
            $from = $other->legacyVersion() ?: $from;
            foreach ($other->updates as $v => $queries) {
                foreach (version_compare((string) $v, $from, '<=') ? array_values($queries) : [] as $pos => $q) {
                    $done[$v . '#' . $pos] = [sha1($q), 'baseline'];
                }
            }
        }
        foreach ($other->todo($done) as [$v, $pos, $sql]) {
            $out['count']++;
            if (preg_match('/^\s*(?:ALTER\s+TABLE|UPDATE|DELETE\s+FROM|INSERT\s+(?:IGNORE\s+)?INTO|CREATE\s+(?:UNIQUE\s+)?INDEX\s+\S+\s+ON|TRUNCATE\s+TABLE|RENAME\s+TABLE)\s+`?(\w+)`?/i', $sql, $m)) {
                $names[strtolower($m[1])] = true;
            }
            // a guarded change (SET @s = IF(..., 'ALTER TABLE x ...', 'SELECT 1'), run by PREPARE) names its table inside the text: it
            // may rebuild it, or pick the no-op branch (a table that does not exist on this site is left out by the size query below)
            if (preg_match('/^\s*SET\s+@\w+\s*=/i', $sql) && preg_match_all('/(?:ALTER\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX\s+\S+\s+ON)\s+`?(\w+)`?/i', $sql, $mm)) {
                foreach ($mm[1] as $t) {
                    $maybe[strtolower($t)] = true;
                }
            }
        }
        $all = $names + $maybe;
        $sure = []; // sizes of the tables that are certainly rebuilt
        if ($all) {
            $in = implode(',', array_fill(0, count($all), '?'));
            $st = $this->db->prepare("SELECT TABLE_NAME, TABLE_ROWS, (DATA_LENGTH + INDEX_LENGTH) / 1048576 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) IN ($in)");
            $st->execute(array_keys($all));
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $rows, $mb]) {
                $out['tables'][$t] = [(int) $rows, round((float) $mb, 1)];
                if (isset($names[strtolower($t)])) {
                    $sure[] = round((float) $mb, 1);
                }
            }
            uasort($out['tables'], function ($a, $b) {
                return $b[1] <=> $a[1];
            });
        }
        if ($out['count'] > 0) {
            try {
                $dir = (string) $this->db->query('SELECT @@datadir')->fetchColumn();
                $free = $dir !== '' && is_dir($dir) ? @disk_free_space($dir) : false;
                if ($free !== false) {
                    $out['free_mb'] = (int) round($free / 1048576);
                    // changing a table rewrites it, so the biggest table has to fit again beside the original. Only a table that is
                    // certainly rebuilt stops the update; one a guarded change may leave alone is a warning
                    $big = $sure ? max($sure) : 0;
                    $maybeBig = $out['tables'] ? max(array_column($out['tables'], 1)) : 0;
                    if ($out['free_mb'] < $big * 1.2 + 50) {
                        $out['problems'][] = 'Free disk space where the database lives (' . $out['free_mb'] . ' MB) is less than the largest table to change needs (about ' . (int) ceil($big * 1.2 + 50) . ' MB).';
                    } elseif ($out['free_mb'] < $maybeBig * 1.2 + 50) {
                        $out['warnings'][] = 'Free disk space where the database lives (' . $out['free_mb'] . ' MB) may be less than the largest table a change could rebuild needs (about ' . (int) ceil($maybeBig * 1.2 + 50) . ' MB), if that change is not already in place.';
                    }
                }
            } catch (PDOException $e) {
                // the data folder is not visible from here (a remote database): skip the check
            }
        }
        return $out;
    }

    /** The statements that failed last time, for the report. */
    public function failures()
    {
        $this->ensureTable();
        return $this->db->query("SELECT version, position, error FROM tbl_migrations WHERE status = 'failed' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Run the pending statements.
     *
     * @param int|null $seconds stop after the version that is running when this many seconds have passed (a web request must not run
     *                          for ever); a version is never cut in half, because its statements can depend on each other
     * @param callable|null $progress called with (version, position, sql, result) after each statement
     * @return array applied, skipped, remaining, failed (null or [version, position, sql, error]), locked
     */
    public function run($seconds = null, $progress = null)
    {
        $res = ['applied' => 0, 'skipped' => 0, 'remaining' => 0, 'failed' => null, 'locked' => false];
        $this->ensureTable();
        if (!$this->lock()) {
            $res['locked'] = true;
            return $res;
        }
        try {
            $started = time();
            // what is taken up again leaves the record first, so a run cut off halfway still finds all of it
            $undo = $this->db->prepare('DELETE FROM tbl_migrations WHERE version = ? AND position = ?');
            foreach ($this->reopened($this->done()) as $key => $x) {
                $undo->execute(explode('#', $key));
            }
            $pending = $this->pending();
            $byVersion = [];
            foreach ($pending as $p) {
                $byVersion[$p[0]][] = $p;
            }
            foreach ($byVersion as $version => $items) {
                if ($seconds !== null && time() - $started >= $seconds) {
                    break;
                }
                foreach ($items as [$v, $pos, $sql]) {
                    try {
                        try {
                            $r = $this->db->query($sql);
                        } catch (PDOException $e) {
                            // MySQL does not know MariaDB's ADD INDEX IF NOT EXISTS; without it, an index that is there answers 1061
                            $plain = preg_replace('/\b(ADD\s+(?:INDEX|KEY))\s+IF\s+NOT\s+EXISTS\b/i', '$1', $sql);
                            if ((int) ($e->errorInfo[1] ?? 0) !== 1064 || $plain === $sql) {
                                throw $e;
                            }
                            $r = $this->db->query($plain);
                        }
                        if ($r) {
                            $r->closeCursor();
                        }
                        $this->record($v, $pos, $sql, 'ok', null);
                        $res['applied']++;
                        $result = 'ok';
                    } catch (PDOException $e) {
                        $why = $this->ignorable($sql, $e);
                        if ($why === '') {
                            $this->record($v, $pos, $sql, 'failed', $e->getMessage());
                            $res['failed'] = [$v, $pos, $sql, $e->getMessage()];
                            if ($progress) {
                                $progress($v, $pos, $sql, 'failed');
                            }
                            break 2; // nothing after a real error runs
                        }
                        $this->record($v, $pos, $sql, 'skipped', $why);
                        $res['skipped']++;
                        $result = 'skipped';
                    }
                    if ($progress) {
                        $progress($v, $pos, $sql, $result);
                    }
                }
            }
        } finally {
            $this->unlock();
        }
        $res['remaining'] = count($this->pending());
        return $res;
    }

    /** '' when the error is a real one, otherwise why it can be skipped. */
    private function ignorable($sql, PDOException $e)
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        if (in_array($code, self::ALREADY, true)) {
            return 'already applied';
        }
        // dropping what is already gone
        if ($code === 1051 && preg_match('/^\s*DROP\s+TABLE\b/i', $sql)) {
            return 'already applied';
        }
        // a repeated INSERT; for an ALTER a duplicate means real duplicate data that blocks a unique key, which must not be hidden
        if ($code === 1062 && preg_match('/^\s*INSERT\b/i', $sql)) {
            return 'already applied';
        }
        // the FreeRADIUS tables (nas, rad...) exist only on a site that installed them
        if ($code === 1146 && preg_match('/\.(nas|rad[a-z_]*)\b/i', $e->getMessage())) {
            return 'optional FreeRADIUS table is not installed';
        }
        return '';
    }

    private function record($version, $pos, $sql, $status, $error)
    {
        $st = $this->db->prepare('INSERT INTO tbl_migrations (version, position, stmt_hash, status, error, applied_at) VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE stmt_hash = VALUES(stmt_hash), status = VALUES(status), error = VALUES(error), applied_at = VALUES(applied_at)');
        $st->execute([(string) $version, (int) $pos, sha1($sql), $status, $error]);
    }

    /** Only one run at a time, from any entry point (the web updater, the command line). */
    private function lockName()
    {
        // GET_LOCK is server-wide, so the name carries the schema: sites sharing one MySQL server can migrate at the same time (name <= 64 chars)
        return 'pnb_migrate_' . md5((string) $this->db->query('SELECT DATABASE()')->fetchColumn());
    }

    private function lock()
    {
        $this->locked = (int) $this->db->query("SELECT GET_LOCK('" . $this->lockName() . "', 0)")->fetchColumn() === 1;
        return $this->locked;
    }

    private function unlock()
    {
        if ($this->locked) {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->lockName() . "')")->fetchColumn();
            $this->locked = false;
        }
    }
}
