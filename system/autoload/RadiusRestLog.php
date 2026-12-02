<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * The log of the FreeRADIUS REST endpoint (radius.php): what could not be done while an accounting packet or a login was answered.
 * One JSON line per event in system/logs/ (a cache clean-up does not touch it), so it works without the FreeRADIUS
 * MySQL tables, without waiting for the database (the very thing that may be failing), and without holding the router's answer:
 * appending a line is a single short write. The file is rotated at 5 MB (the older half is kept as the same name with .1).
 * Shown in Logs > Radius REST.
 *
 * Protection: system/logs/.htaccess denies the folder on Apache. Servers that ignore .htaccess (nginx, for one) need the same rule in
 * their own configuration (deny /system/logs/). As a second layer the file name carries a secret part made from the database
 * password, so the address cannot be guessed where the folder is not denied. It is a name, not an access control: a log that
 * must not be readable by anyone on the web belongs outside the web root.
 */
class RadiusRestLog
{
    const MAX_BYTES = 5242880;

    /**
     * Where the log is written: system/logs/ (denied over HTTP, and not touched when the cache is cleared). Where that folder is
     * not writable the cache folder is used (denied over HTTP too, by system/cache/.htaccess), under the same secret name, which
     * does not survive a cache clean-up.
     */
    public static function file(): string
    {
        global $CACHE_PATH, $root_path;
        $logs = rtrim((string) $root_path, '/\\') . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR . 'logs';
        if (is_dir($logs) && is_writable($logs)) {
            return $logs . DIRECTORY_SEPARATOR . 'radius_rest.' . self::secret() . '.log';
        }
        return rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'radius_rest.' . self::secret() . '.log';
    }

    /** The primary (hashed) log path, whether or not it is the one written to now: kept in the read/clear inventory */
    private static function hashedFile(): string
    {
        global $root_path;
        return rtrim((string) $root_path, '/\\') . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'radius_rest.' . self::secret() . '.log';
    }

    /**
     * The lock every change to the log (append, rotate, clear) and every read of the files is made under: a file of its own, never
     * rotated. Always in the cache folder, whichever folder holds the log: every process (the web server, the cron) must take the
     * same lock, and only the cache folder is writable for all of them (a logs folder one of them cannot write would otherwise send
     * it to another lock). The cache clean-up (dashboard refresh) deletes only *.temp files, so the lock is not removed under a
     * writer. $waitMs: how long to wait for it at most (null: as long as it takes). Null when it is not held.
     */
    private static function lockHandle(?int $waitMs = null)
    {
        global $CACHE_PATH;
        $h = @fopen(rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'radius_rest.lock', 'c');
        if (!$h) {
            return null;
        }
        $held = false;
        if ($waitMs === null) {
            $held = flock($h, LOCK_EX);
        } else {
            $until = microtime(true) + $waitMs / 1000;
            while (!($held = flock($h, LOCK_EX | LOCK_NB)) && microtime(true) < $until) {
                usleep(5000);
            }
        }
        if (!$held) {
            fclose($h);
            return null;
        }
        return $h;
    }

    /** The secret part of the file name (see the class note): stable for one installation */
    private static function secret(): string
    {
        global $db_pass, $db_user, $db_name;
        return substr(hash('sha256', 'radius_rest|' . $db_pass . '|' . $db_user . '|' . $db_name), 0, 16);
    }

    /** The name used before the secret part existed: still read (and cleared) so nothing written there is lost */
    private static function plainFile(): string
    {
        global $root_path;
        return rtrim((string) $root_path, '/\\') . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'radius_rest.log';
    }

    /** Where earlier versions kept it: still read (and cleared), so nothing written there is lost */
    private static function legacyFile(): string
    {
        global $CACHE_PATH;
        return rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'radius_rest.log';
    }

    /**
     * @return string[] every file that can hold entries, newest first: the current one, then any other secret-named log in the logs
     * and cache folders (one written under an earlier database password, say), then the fixed names of earlier versions
     */
    private static function files(): array
    {
        global $CACHE_PATH, $root_path;
        $f = self::file();
        $hashed = self::hashedFile();
        $all = [$f, $f . '.1', $hashed, $hashed . '.1'];
        $logs = rtrim((string) $root_path, '/\\') . DIRECTORY_SEPARATOR . 'system' . DIRECTORY_SEPARATOR . 'logs';
        foreach ([$logs, rtrim((string) $CACHE_PATH, '/\\')] as $dir) {
            foreach (@scandir($dir) ?: [] as $n) {
                // a rotated half (.log.1) is found too when its current file is gone
                if (preg_match('/^(radius_rest\.[0-9a-f]{16}\.log)(?:\.1)?$/', $n, $m)) {
                    array_push($all, $dir . DIRECTORY_SEPARATOR . $m[1], $dir . DIRECTORY_SEPARATOR . $m[1] . '.1');
                }
            }
        }
        array_push($all, self::plainFile(), self::plainFile() . '.1', self::legacyFile(), self::legacyFile() . '.1');
        return array_values(array_unique($all));
    }

    /**
     * $level: 'error' or 'info'. $context: any of username, session, nas, status (what the request carried). Never throws.
     */
    public static function write(string $level, string $message, array $context = []): void
    {
        try {
            $file = self::file();
            $row = ['at' => date('Y-m-d H:i:s'), 'level' => $level === 'info' ? 'info' : 'error', 'message' => mb_substr($message, 0, 1000)];
            foreach (['username', 'session', 'nas', 'status'] as $k) {
                if (isset($context[$k]) && (string) $context[$k] !== '') {
                    $row[$k] = mb_substr((string) $context[$k], 0, 128);
                }
            }
            $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line === false) {
                return;
            }
            // written while the router waits for its answer: the lock is waited for briefly (another writer holds it for one short
            // write), and the line is given up rather than holding the answer
            $lock = self::lockHandle(250);
            if (!$lock) {
                return;
            }
            try {
                clearstatcache(true, $file);
                if ((int) @filesize($file) > self::MAX_BYTES && !@rename($file, $file . '.1')) {
                    // not rotated: nothing more is appended past the limit (tried again with the next line); said in the PHP error log
                    @error_log('[RADIUS] REST log ' . basename($file) . ' is over ' . self::MAX_BYTES . ' bytes and could not be rotated: line not written: ' . mb_substr($message, 0, 300));
                    return;
                }
                // a+ (writes still always go to the end): the last byte can be read, to see that the file ends with a whole line
                // (a file this process may write but not read is still appended to, without that check)
                $canRead = true;
                $fh = @fopen($file, 'a+b');
                if (!$fh) {
                    $canRead = false;
                    $fh = @fopen($file, 'ab');
                }
                if (!$fh) {
                    return;
                }
                $before = (int) (fstat($fh)['size'] ?? 0);
                $line .= "\n";
                if ($canRead && $before > 0 && fseek($fh, -1, SEEK_END) === 0 && fread($fh, 1) !== "\n") {
                    // the tail of an earlier write that could not be taken back (or was cut off): ended here first, so it stays one
                    // unreadable line of its own (skipped when read) and this record starts on a line of its own
                    $line = "\n" . $line;
                }
                if (@fwrite($fh, $line) !== strlen($line)) {
                    // a partial record would corrupt the next line: back to what was there. If that fails, the partial record is
                    // ended with a line break now, still under the lock (and if that fails too, the next append ends it, above)
                    if (!@ftruncate($fh, $before)) {
                        @fwrite($fh, "\n");
                    }
                    fflush($fh);
                } else {
                    fflush($fh);
                }
                fclose($fh);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable $e) {
        }
    }

    /**
     * The newest entries first, at most $limit after skipping the first $offset, the ones that contain $q (any field, no matter the
     * case) and, when given, of $level. $total is set to how many entries match in all (for the pager): every line is looked at,
     * but only the page asked for is kept. $busy is set to true (and nothing is read) when the writers' lock could not be got in
     * time: a rotation could be under way, so the page is to be asked again in a moment.
     * @return array<int,array<string,string>>
     */
    public static function read(int $limit = 300, string $q = '', string $level = '', int $offset = 0, &$total = null, &$busy = null): array
    {
        $total = 0;
        $busy = false;
        $offset = max(0, $offset);
        $keep = $offset + max(0, $limit); // only the newest this many matches are ever held: memory stays bounded
        // Every matching entry of every file is ordered by time (newest first; within one second, the earlier file of files() and
        // then the later line first), so the page holds the newest entries whichever file (logs folder, cache fallback, rotated)
        // has them. The files are opened, and their sizes noted, under the writers' lock (a short wait at most): a rotation only
        // renames, so an open file keeps its lines and nothing moves between two of them while they are read. They are read after
        // the lock is let go, line by line, up to the size they had then. Not got in time, nothing is read (busy: asked again).
        $handles = [];
        $lock = self::lockHandle(1000);
        if (!$lock) {
            $busy = true;
            return [];
        }
        try {
            foreach (self::files() as $file) {
                if (is_file($file) && ($h = @fopen($file, 'rb'))) {
                    $handles[] = [$h, (int) (fstat($h)['size'] ?? 0)];
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $cmp = function ($a, $b) {
            return strcmp((string) $b[0]['at'], (string) $a[0]['at']) ?: ($a[1] <=> $b[1]) ?: ($b[2] <=> $a[2]);
        };
        $best = [];
        foreach ($handles as $fi => [$h, $size]) {
            $ln = 0;
            while (ftell($h) < $size && ($line = fgets($h)) !== false) {
                $ln++;
                $r = json_decode(rtrim($line, "\r\n"), true);
                if (!is_array($r) || !isset($r['at'], $r['message'])) {
                    continue;
                }
                if ($level !== '' && ($r['level'] ?? '') !== $level) {
                    continue;
                }
                if ($q !== '' && mb_stripos(implode(' ', array_map('strval', $r)), $q, 0, 'UTF-8') === false) {
                    continue;
                }
                $total++;
                if ($keep === 0) {
                    continue;
                }
                $best[] = [$r, $fi, $ln];
                if (count($best) >= 2 * $keep + 64) {
                    usort($best, $cmp);
                    $best = array_slice($best, 0, $keep);
                }
            }
            fclose($h);
        }
        usort($best, $cmp);
        $rows = array_map(function ($e) {
            return $e[0];
        }, array_slice($best, $offset, max(0, $limit)));
        return $rows;
    }

    /** Empties the log (and its rotated half) */
    public static function clear(): bool
    {
        $ok = true;
        $lock = self::lockHandle();
        if (!$lock) {
            return false; // without the lock a writer could be rotating or appending: nothing is deleted
        }
        foreach (self::files() as $file) {
            if (is_file($file) && !@unlink($file)) {
                $ok = false;
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
        return $ok;
    }
}
