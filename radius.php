<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill)
 *  by https://t.me/ibnux
 *
 * Authorize
 *    - Voucher activation
 * Authenticate
 *    - is it allow to login
 * Accounting
 *    - log
 **/


header("Content-Type: application/json");

// Accounting is most of the traffic (every online user, every interim update) and only writes rad_acct: start it
// without plugins and translations, which are most of the cost of a request and are not used by it.
// Same choice as the dispatcher below: the header when it is not empty, otherwise ?action= (trimmed like _get()).
$radiusLight = $_SERVER['HTTP_X_FREERADIUS_SECTION'] ?? '';
if (empty($radiusLight)) {
    $radiusLight = trim((string) ($_GET['action'] ?? ''));
}
$radiusLight = $radiusLight === 'accounting';
// FreeRADIUS (and the router behind it) waits on every answer: an alert sent while answering must never hold it
$GLOBALS['radius_request'] = true;

include "init.php";

// Optional shared secret (Settings > FreeRadius > REST secret). When one is set, every request must carry it as
// the X-Radius-Token header or the "token" parameter, otherwise anybody could post forged accounting/authorize calls.
$radiusSecret = (string) ($config['radius_rest_secret'] ?? '');
if ($radiusSecret !== '') {
    $sentToken = (string) ($_SERVER['HTTP_X_RADIUS_TOKEN'] ?? _req('token'));
    if (!hash_equals($radiusSecret, $sentToken)) {
        show_radius_result(['Reply-Message' => 'Forbidden'], 403);
    }
}

$action = $_SERVER['HTTP_X_FREERADIUS_SECTION'] ?? '';
if (empty($action)) {
    $action = _get('action');
}

// the dashboard reads this to show the FreeRADIUS engine as online (REST setups have no radius database to ping)
if (class_exists('SystemInfo')) {
    SystemInfo::radiusTouch();
}

//debug
// if (!empty($action)) {
//     file_put_contents("$action.json", json_encode([
//         'header' => $_SERVER,
//         'get' => $_GET,
//         'post' => $_POST,
//         'time' => time()
//     ]));
// }

try {
    switch ($action) {
        case 'authenticate':
            // proves who the caller is (customer password, PPPoE password or a real RADIUS voucher); dies with 401 otherwise
            radius_identify(radius_credentials());
            header("HTTP/1.1 204 No Content");
            die();
            break;
        case 'authorize':
            $who = radius_identify(radius_credentials());
            $username = $who['username'];
            $tur = radius_find_recharge($username);
            if ($tur) {
                process_radiust_rest($tur);
            } else if ($who['voucher']) {
                $v = $who['voucher_row'];
                // the same redemption as the voucher login (login.php): the voucher is claimed atomically (one of two simultaneous
                // logins wins), given back only by its own claim and only when the recharge wrote nothing, and kept used once it did
                if ((int) $v['status'] !== 0) {
                    show_radius_result(['Reply-Message' => 'Voucher Expired...'], 401);
                }
                // (REDEEM_PARTIAL, logged for an admin, goes on: this reply is the access, served below from the recharge when it was
                // saved, and refused when it was not)
                if (!Package::redeemVoucher($v, 0, null, $username)) {
                    show_radius_result(['Reply-Message' => 'Voucher activation failed.'], 401);
                }
                $tur = radius_find_recharge($username);
                if ($tur) {
                    process_radiust_rest($tur);
                } else {
                    show_radius_result(['Reply-Message' => 'Voucher activation failed'], 401);
                }
            } else {
                show_radius_result(['Reply-Message' => 'Internet Plan Expired..'], 401);
            }
            break;
        case 'accounting':
            // Accounting is accepted (HTTP 200): the NAS gets its Accounting-Response whatever happens here, so it never
            // resends or logs "no response" because of a problem on this side. The one exception is a Stop that could be neither
            // written nor queued (HTTP 503 below). Anything that goes wrong is written to the logs
            // (Logs > Radius > Rest).
            // the order of packets is the order they arrived in: taken before any database work or lookup can delay this one
            $receivedAt = (int) round(microtime(true) * 1000000);
            $username = _req('username');
            // Accounting-On / Accounting-Off (RFC 2866, values 7 and 8): the NAS booted, or its RADIUS accounting was switched on or
            // off. It carries no user or session: it says the sessions that NAS had open are gone, so they are closed here
            $onOff = strtolower(trim((string) _req('acctStatusType', _req('acctstatustype'))));
            $onOff = ['accounting-on' => 'Accounting-On', '7' => 'Accounting-On', 'accounting-off' => 'Accounting-Off', '8' => 'Accounting-Off'][$onOff] ?? '';
            if ($onOff !== '') {
                // the same NAS key a session is stored under: the address, otherwise the NAS-Identifier
                $nasKey = RadiusSessions::normalizeNas(_req('nasIpAddress', _req('nasipaddress')));
                // the identifier is always passed: the sessions this NAS opened with only its identifier (or, from before the upgrade,
                // a blank address and this identifier) are closed too, whichever of the two this packet carries
                $byId = (string) _req('nasid');
                if ($nasKey === '') {
                    $nasKey = RadiusSessions::nasIdKey(_req('nasid')); // the whole identifier, hashed: never cut
                }
                // held (shared) while it writes, and the update mark checked once it is held: a database update never runs under it
                // taken inside the try: a lock that fails with an exception is queued (or refused 503) like any other failure, never
                // answered 200 with nothing stored
                $wl = null;
                try {
                    $wl = $nasKey !== '' ? RadiusSessions::writeLock() : null;
                    if ($nasKey !== '' && (!$wl || !RadiusSessions::schemaReady())) {
                        // a database update is running or unfinished: nothing is written to rad_acct meanwhile (queued below)
                        throw new RuntimeException('a database update is running');
                    }
                    $closed = RadiusSessions::closeNas($nasKey, $receivedAt, $byId);
                    RadiusRestLog::write('info', ($nasKey === '' ? "{$onOff} from a NAS that sent no NAS-IP-Address or NAS-Identifier: no sessions closed"
                        : "{$onOff} from NAS {$nasKey} (it restarted, or its RADIUS accounting was switched on or off): {$closed} open session(s) closed as Stale. "
                        . 'A session that is still up reopens with its next update.'), radius_log_context());
                } catch (Throwable $e) {
                    // nothing was changed. A NAS resends only a few times, while a database update can take minutes: the reset is kept
                    // in the accounting queue and applied by the cron's replay (closeNas() with this packet's time, so the order of the
                    // queue does not matter). Only one that cannot be queued either is refused, so the NAS sends it again
                    RadiusSessions::writeUnlock($wl);
                    $reset = ['_reset' => $onOff, 'nas' => $nasKey, 'nasid' => $byId, 'receivedAt' => $receivedAt, 'username' => '', 'acctsessionid' => ''];
                    if (RadiusSessions::queueAccounting($reset)) {
                        radius_log("{$onOff} from NAS {$nasKey}: its open sessions could not be closed now (" . $e->getMessage() . '); queued, the cron closes them', 'info');
                        show_radius_result(['Reply-Message' => 'Accepted'], 200);
                    }
                    radius_log("{$onOff} from NAS {$nasKey}: its open sessions could not be closed, the NAS is asked to send it again: " . $e->getMessage());
                    show_radius_result(['Reply-Message' => 'Not stored, please resend'], 503);
                }
                RadiusSessions::writeUnlock($wl);
                show_radius_result(['Reply-Message' => 'Accepted'], 200);
                die();
            }
            if (empty($username)) {
                radius_log('Accounting packet without a username was not stored. NAS: ' . (string) _req('nasIpAddress', _req('nasipaddress', _req('nasid'))) . ', session: ' . (string) _req('acctSessionId', _req('acctsessionid')));
                show_radius_result(['Reply-Message' => 'Accepted'], 200);
                die();
            }
            header("HTTP/1.1 200 OK");

            $acctSessionId = _req('acctSessionId', _req('acctsessionid'));
            $acctStatusType = (string) _req('acctStatusType', _req('acctstatustype'));
            // a REST mapping may send the type in another case ("stop"): the canonical spelling is kept, so a Stop is never dropped
            // or as its number (RFC 2866: 1 Start, 2 Stop, 3 Interim-Update), as Accounting-On/Off (7, 8) are taken above
            $acctStatusType = ['start' => 'Start', 'stop' => 'Stop', 'interim-update' => 'Interim-Update', '1' => 'Start', '2' => 'Stop', '3' => 'Interim-Update'][strtolower(trim($acctStatusType))] ?? $acctStatusType;
            // 32-bit octet counters wrap every 4 GiB; the NAS reports the number of wraps in the Gigawords attributes
            $acctInputOctets = intval(_req('acctInputOctets', _req('acctinputoctets', 0)))
                + intval(_req('acctInputGigawords', _req('acctinputgigawords', 0))) * 4294967296;
            $acctOutputOctets = intval(_req('acctOutputOctets', _req('acctoutputoctets', 0)))
                + intval(_req('acctOutputGigawords', _req('acctoutputgigawords', 0))) * 4294967296;
            $acctSessionTime = intval(_req('acctSessionTime', _req('acctsessiontime', 0)));
            $framedIPAddress = _req('framedIPAddress', _req('framedipaddress'));
            $nasIpAddress = RadiusSessions::normalizeNas(_req('nasIpAddress', _req('nasipaddress')));
            $nasGiven = (string) $nasIpAddress; // the address the packet carried (its NAS's reset mark), whatever row key it ends up with
            $nasUnresolved = false;
            $nasDeferred = false; // left open on purpose (packets of this session may still be queued), not because a lookup failed
            if ((string) $nasIpAddress === '') {
                // A NAS that sends no NAS-IP-Address is keyed by its own NAS-Identifier (stable, one per NAS; the column holds it,
                // see the 2026.11.28 update). Never the address the request came from: that is FreeRADIUS's, the same for every NAS
                // behind it. With neither, the packet has no NAS identity (kept as before, an empty one): the REST mapping must send
                // NAS-IP-Address or NAS-Identifier for sessions of several NASes to be told apart.
                $nasIpAddress = RadiusSessions::nasIdKey(_req('nasid'));
                if ($nasIpAddress !== '') {
                    // a session whose Start was stored before the upgrade has a blank address and this nasid: its Stop closes that
                    // row instead of adding a second one (a row already under the nasid wins)
                    try {
                        $nasIpAddress = RadiusSessions::legacyNasAddress((string) $username, (string) $acctSessionId, (string) _req('nasid'), $nasMiss);
                        // no row of this session found while packets wait in the queue: its Start (sent with the NAS's address) may be
                        // one of them. The identity is left open and the packet queued behind them, so the replay looks it up again
                        // once they are written, instead of fixing it now to the identifier's key and opening a second row
                        if ($nasMiss && RadiusSessions::hasQueued()) {
                            $nasUnresolved = $nasDeferred = true;
                        }
                    } catch (Throwable $e) {
                        // not looked up now: the packet says so, and a queued one is looked up again when it is replayed
                        $nasUnresolved = true;
                    }
                }
            } elseif ((string) _req('nasid') !== '') {
                // with its address: a session this NAS started with only its NAS-Identifier is closed or updated in that row, when
                // the identifier confirms it is the same NAS (RadiusSessions::addressedNasKey); another NAS's row is never taken
                try {
                    $nasIpAddress = RadiusSessions::addressedNasKey((string) $username, (string) $acctSessionId, (string) _req('nasid'), (string) $nasIpAddress);
                } catch (Throwable $e) {
                    $nasUnresolved = true; // the address is kept, and looked up again when the queued packet is replayed
                }
            }
            $nasPortId = _req('nasPortId', _req('nasportid'));
            $nasPortType = _req('nasPortType', _req('nasporttype'));
            $macAddr = _req('macAddr', _req('macaddr'));
            $realm = _req('realm');

            if ((string) $acctSessionId === '') {
                radius_log("Accounting packet without a session ID was not stored. Username: {$username}, type: {$acctStatusType}");
                show_radius_result(['Reply-Message' => 'Accepted'], 200);
                die();
            }

            // One statement for every accounting request, keyed on the unique (username, acctsessionid): a new session is
            // added, a known one updated (RadiusSessions::saveAccounting). Atomic, so a Start and the NAS's resend of it (or an
            // Interim arriving with it) can never both insert. Dates in PHP's timezone, as the cron and the dashboard compare them.
            $now = date('Y-m-d H:i:s', intdiv($receivedAt, 1000000)); // when the packet arrived, not after the NAS lookup
            $packet = [
                'acctsessionid' => (string) $acctSessionId, 'username' => (string) $username, 'realm' => (string) $realm,
                'nasid' => (string) _req('nasid'), 'nasipaddress' => (string) $nasIpAddress, 'nasportid' => $nasPortId,
                'nasporttype' => $nasPortType, 'framedipaddress' => (string) $framedIPAddress, 'acctsessiontime' => $acctSessionTime,
                'acctinputoctets' => $acctInputOctets, 'acctoutputoctets' => $acctOutputOctets,
                // the status changes only for a known type; the start fields stay as first written
                'acctstatustype' => in_array($acctStatusType, ['Start', 'Stop', 'Interim-Update'], true) ? $acctStatusType : null,
                'macaddr' => (string) $macAddr, 'dateAdded' => $now, 'dateUpdated' => $now,
                // when it was received, to the microsecond: the order of packets that arrive within one second
                'receivedAt' => $receivedAt,
            ];
            if ($nasUnresolved) {
                $packet['_nasid_unresolved'] = true;
            }
            if ($nasGiven !== '') {
                $packet['_nas_addr'] = $nasGiven;
            }
            // held (shared) while it writes, and the update mark checked once it is held (schemaReady()): a database update (Migrator::pause())
            // waits for this write, or this write sees its mark and queues. Taken inside the try (a lock that throws is queued like any
            // other failure), and the answer is only decided in here: show_radius_result() ends the request, so it is sent after the
            // finally has let the lock go (a held lock would otherwise last through the shutdown work, alerts included)
            $wl = null;
            $reply = null;
            try {
                $wl = RadiusSessions::writeLock();
                if ($nasDeferred) {
                    // queued behind the packets waiting before it (see above): an expected case, so no alert
                    if (!RadiusSessions::queueAccounting($packet)) {
                        throw new RuntimeException('The packet waits for queued packets of its NAS, and could not be queued');
                    }
                    $reply = [['Reply-Message' => 'Accepted'], 200];
                } elseif ($nasUnresolved) {
                    // the legacy-NAS lookup failed (the database is most likely unreachable): the packet is queued as it is and
                    // resolved when it is replayed, never written now under an address that may be wrong
                    throw new RuntimeException('NAS address not resolved');
                } elseif (!$wl || !RadiusSessions::schemaReady()) {
                    // a database update is running or did not finish (rad_acct is not in its new shape yet): queued, and written by
                    // the cron once it is. No alert for each packet: the update page says what is left to do
                    if (!RadiusSessions::queueAccounting($packet)) {
                        throw new RuntimeException('Accounting is waiting for the database update to finish, and the packet could not be queued');
                    }
                    $reply = [['Reply-Message' => 'Accepted'], 200];
                } else {
                    RadiusSessions::saveAccounting($packet);
                    if (($config['radius_rest_log_all'] ?? '0') === '1') {
                        // Settings > FreeRadius > Log every accounting packet: for finding out what a NAS really sends
                        RadiusRestLog::write('info', 'Accounting ' . ($packet['acctstatustype'] ?? 'unknown type') . ' stored: ' . $packet['acctsessiontime'] . ' s, in '
                            . $packet['acctinputoctets'] . ' B, out ' . $packet['acctoutputoctets'] . ' B, address ' . $packet['framedipaddress'], radius_log_context());
                    }
                    $reply = [['Reply-Message' => 'Saved'], 200];
                }
            } catch (Throwable $e) {
                // Not written: the packet is queued on disk (the cron writes it later, RadiusSessions::replayAccounting) and
                // the router is answered 200, since without an Accounting-Response it logs "no response" and resends, which
                // only adds load. Only a Stop that could not be queued either is refused, so the NAS sends it again: it
                // carries the session's final usage. A lost Start or Interim-Update is made up by the next update.
                $queued = RadiusSessions::queueAccounting($packet);
                radius_alert("Database save error on RADIUS accounting (" . ($queued ? 'queued for retry' : 'NOT queued') . ").\nUsername: {$username}\nSession ID: {$acctSessionId}\nError: " . $e->getMessage());
                if (!$queued) {
                    // kept nowhere else: the whole packet is in the PHP error log, so it can be entered by hand. Only a Stop is
                    // refused (503, below) so the NAS sends it again; any other packet is still answered 200.
                    @error_log('[RADIUS] accounting packet NOT stored: ' . json_encode($packet, JSON_INVALID_UTF8_SUBSTITUTE));
                }
                // a Stop carries the session's final usage: kept nowhere, it gets no Accounting-Response, so the NAS sends it again
                $reply = (!$queued && $acctStatusType === 'Stop')
                    ? [['Reply-Message' => 'Not stored, please resend'], 503]
                    : [['Reply-Message' => 'Accepted'], 200];
            } finally {
                RadiusSessions::writeUnlock($wl);
            }
            show_radius_result($reply[0], $reply[1]);
            break;
        case 'post-auth':
            // FreeRADIUS's rest module calls this after every login when post-auth is in its config: nothing to record here.
            // Answered "no content" (ok), never 401: a reject in post-auth can turn an accepted login into a rejected one.
            header("HTTP/1.1 204 No Content");
            die();
        default:
            show_radius_result(['Reply-Message' => 'Invalid Command : ' . $action], 401);
            break;
    }
} catch (Throwable $e) {
    // the trace without its arguments: getTraceAsString() can carry what a call was given (a voucher code, a password), and
    // this text goes to the REST log, the PHP error log and Telegram
    radius_alert("System Error.\n" . $e->getMessage() . "\n" . radius_trace($e));
    // accounting is always accepted (the error is in the logs, see above); a login that failed is refused
    show_radius_result(['Reply-Message' => $action === 'accounting' ? 'Accepted' : 'Command Failed : ' . $action], $action === 'accounting' ? 200 : 401);
}

/**
 * An error while answering FreeRADIUS: written to the log, and told on Telegram at most once every 5 minutes, after the answer is
 * sent and within a short time limit (Message::sendTelegram keeps it short in a RADIUS request). A burst of errors, or a Telegram that is slow or
 * blocked, must never hold the requests FreeRADIUS and the routers are waiting for. Never throws.
 */
function radius_alert($text)
{
    // Nothing is written or sent now: the answer goes out first (radius_alert_deliver). The error log is immediate; the database
    // write and the Telegram message come after the answer is out, because a slow or down database is the very reason most of these
    // alerts happen. The five-minute slot is taken at delivery, once there is time to send (radius_alert_reserve).
    try {
        RadiusRestLog::write('error', (string) $text, radius_log_context());
        $GLOBALS['radius_alert_log'][] = mb_substr((string) $text, 0, 1000);
        @error_log('[RADIUS] ' . mb_substr(str_replace("\n", ' | ', (string) $text), 0, 500));
        if (empty($GLOBALS['radius_alert_text'])) {
            $GLOBALS['radius_alert_text'] = mb_substr((string) $text, 0, 3000);
        }
        if (empty($GLOBALS['radius_alert_registered'])) {
            $GLOBALS['radius_alert_registered'] = true;
            register_shutdown_function('radius_alert_deliver');
        }
    } catch (Throwable $e) {
    }
}

/**
 * A Telegram notification raised while answering FreeRADIUS (a voucher's purchase note from Package::rechargeUser, say): queued and
 * sent once the answer is out (radius_alert_deliver), like an alert, but it is not an error, so it is not written to the RADIUS REST
 * log or the error log, and it is not held to the one alert in five minutes. Never throws.
 */
function radius_notify($text, $runHook = true)
{
    try {
        $GLOBALS['radius_notify_queue'] = $GLOBALS['radius_notify_queue'] ?? [];
        if (count($GLOBALS['radius_notify_queue']) < 10) {
            // $runHook false (Http's failure notice, say): sent later without the send_telegram hook, as its caller asked
            $GLOBALS['radius_notify_queue'][] = [mb_substr((string) $text, 0, 3000), (bool) $runHook];
        }
        if (empty($GLOBALS['radius_alert_registered'])) {
            $GLOBALS['radius_alert_registered'] = true;
            register_shutdown_function('radius_alert_deliver');
        }
    } catch (Throwable $e) {
    }
}

/** What the request in progress carries, for a log line: who, which session, which NAS, which accounting type */
function radius_log_context()
{
    return [
        'username' => _req('username'),
        'session' => _req('acctSessionId', _req('acctsessionid')),
        'nas' => _req('nasIpAddress', _req('nasipaddress', _req('nasid'))),
        'status' => _req('acctStatusType', _req('acctstatustype')),
    ];
}

/**
 * Writes a line to the logs without Telegram: the PHP error log at once, and Logs > System (type RADIUS) once the answer is out
 * (radius_alert_deliver). For events that need a record but not a message to the admins, such as an accounting packet that was
 * accepted but could not be stored. Never throws.
 */
function radius_log($text, $level = 'error')
{
    try {
        RadiusRestLog::write($level, (string) $text, radius_log_context()); // Logs > Radius REST: written at once, whatever the database does
        $GLOBALS['radius_alert_log'][] = mb_substr((string) $text, 0, 1000);
        @error_log('[RADIUS] ' . mb_substr(str_replace("\n", ' | ', (string) $text), 0, 500));
        if (empty($GLOBALS['radius_alert_registered'])) {
            $GLOBALS['radius_alert_registered'] = true;
            register_shutdown_function('radius_alert_deliver');
        }
    } catch (Throwable $e) {
    }
}

/** Takes the 5-minute Telegram slot (true: this request may send). The lock is held across the check and the write: at most one reservation. */
function radius_alert_reserve()
{
    global $CACHE_PATH;
    try {
        $mark = rtrim((string) $CACHE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'radius_alert.last';
        $fh = @fopen($mark, 'c+');
        if (!$fh) {
            return false;
        }
        $send = false;
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            $last = (int) stream_get_contents($fh);
            if (time() - $last >= 300) {
                ftruncate($fh, 0);
                rewind($fh);
                $stamp = (string) time();
                // reserved only when the whole time is written and flushed: a partial write would leave a mark that reads as an old time
                $send = fwrite($fh, $stamp) === strlen($stamp) && fflush($fh);
            }
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return $send;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Shutdown step of radius_alert(): once the RADIUS answer is out, sends the pending Telegram alert (first: it must not wait behind the
 * database) and then writes the log lines. Never throws.
 */
function radius_alert_deliver()
{
    try {
        $released = false;
        if (function_exists('fastcgi_finish_request')) {
            // false when the response could not be released: then the router is still waiting, as without FastCGI
            $released = (bool) @fastcgi_finish_request();
        } else {
            @flush();
        }
        $lines = (array) ($GLOBALS['radius_alert_log'] ?? []);
        $GLOBALS['radius_alert_log'] = [];
        $text = (string) ($GLOBALS['radius_alert_text'] ?? '');
        $GLOBALS['radius_alert_text'] = '';
        // One deadline for the alert and every notification together: 3 s from now once the answer is released, otherwise what is
        // left of the window FreeRADIUS waits (it gives up after 4 s). Each send gets only the time still left, so all of them
        // together stay inside it; with under 0.5 s left nothing more starts (an alert not sent is in the log)
        $deadline = $released ? microtime(true) + 3.0 : (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + 3.5;
        $timeLeft = function () use ($deadline) {
            $left = (int) floor(($deadline - microtime(true)) * 1000);
            return $left >= 500 ? $left : 0;
        };
        if ($text !== '') {
            if ($timeLeft() > 0 && radius_alert_reserve()) {
                // measured again once the slot is taken (the reservation can wait on the disk): the send gets only what is left,
                // and none starts with under 0.5 s left
                $budget = $timeLeft();
                if ($budget > 0) {
                    $GLOBALS['radius_alert_budget_ms'] = $budget;
                    Message::sendTelegram($text);
                }
            }
        }
        // the notifications (not errors), after the alert: each with the time still allowed, none once it has run out
        $notes = (array) ($GLOBALS['radius_notify_queue'] ?? []);
        $GLOBALS['radius_notify_queue'] = [];
        foreach ($notes as $note) {
            $budget = $timeLeft();
            if ($budget <= 0) {
                break;
            }
            $GLOBALS['radius_alert_budget_ms'] = $budget;
            try {
                [$noteText, $noteHook] = is_array($note) ? $note : [(string) $note, true];
                Message::sendTelegram($noteText, null, '', 3000, $noteHook);
            } catch (Throwable $e) {
            }
        }
        // Database logging only once the answer is released (unreleased, the lines are in the error log already), after Telegram, and
        // given up at the first failure: a database that is down must not hold the worker for every line
        if ($released) {
            foreach (array_slice($lines, 0, 5) as $line) {
                try {
                    _log($line, 'RADIUS');
                } catch (Throwable $e) {
                    break;
                }
            }
        }
    } catch (Throwable $e) {
    }
}

/** An exception's trace as "#0 file(line): function()" lines, without the arguments the calls were given (they can be credentials) */
function radius_trace(Throwable $e)
{
    $out = [];
    foreach ($e->getTrace() as $i => $f) {
        $out[] = '#' . $i . ' ' . (isset($f['file']) ? $f['file'] . '(' . ($f['line'] ?? '?') . ')' : '[internal function]') . ': '
            . ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '') . '()';
    }
    return implode("\n", $out);
}

function radius_credentials()
{
    return [
        'username' => _req('username'),
        'password' => _req('password'),
        'chap' => _req('CHAPassword'),
        'challenge' => _req('CHAPchallenge'),
    ];
}

function radius_reject($message = 'Username or Password is wrong')
{
    show_radius_result(['Reply-Message' => $message], 401);
}

/**
 * The recharge a RADIUS login is checked against. A username can have more than one row (an old expired plan next to the
 * new one, for example when two customer records share a phone number): the live one must win, otherwise a customer
 * with an active plan is told it has expired.
 */
function radius_find_recharge($username)
{
    return ORM::for_table('tbl_user_recharges')
        ->where_raw("username = ? AND BINARY username = ?", [$username, $username]) // the index, then the exact match
        ->where('routers', 'radius')
        ->order_by_expr("status = 'on' DESC")
        ->order_by_desc('id')
        ->find_one();
}

/** Does the PAP password or CHAP response in the request match this stored password? Never true for an empty one. */
function radius_password_ok($real, $cred)
{
    $real = (string) $real;
    if ($real === '') {
        return false;
    }
    if ($cred['chap'] !== '') {
        return Password::chap_verify($real, $cred['chap'], $cred['challenge']);
    }
    return $cred['password'] !== '' && hash_equals($real, (string) $cred['password']);
}

/** A voucher login uses the code as its own password (or sends none) */
function radius_voucher_credentials($code, $cred)
{
    if ($cred['chap'] !== '') {
        return Password::chap_verify($code, $cred['chap'], $cred['challenge'])
            || Password::chap_verify('', $cred['chap'], $cred['challenge']);
    }
    return $cred['password'] === '' || hash_equals($code, (string) $cred['password']);
}

/** Active customer by username, then by PPPoE username (cached when the RADIUS cache is on) */
function radius_find_customer($username)
{
    $useCache = class_exists('RedisCache') && RedisCache::isRadiusCacheEnabled();
    foreach (['username' => 'rad:cust_auth:', 'pppoe_username' => 'rad:cust_pppoe:'] as $column => $prefix) {
        $load = function () use ($column, $username) {
            $row = ORM::for_table('tbl_customers')->where_raw("$column = ? AND BINARY $column = ?", [$username, $username])->where('status', 'Active')->find_one();
            return $row ? $row->as_array() : null;
        };
        $c = $useCache ? RedisCache::remember($prefix . md5($username), RedisCache::getRadiusTTL(), $load) : $load();
        if ($c) {
            return $c;
        }
    }
    return null;
}

/**
 * Decide who is logging in. Returns ['voucher'=>bool, 'username'=>string (the customer's main username or the
 * voucher code), 'voucher_row'=>ORM|null] or answers 401 and stops. A customer account is only ever accepted
 * with its own password, an inactive account never falls back to being treated as a voucher.
 */
function radius_identify($cred)
{
    $username = $cred['username'];
    if ($username === '') {
        radius_reject('Login invalid......');
    }
    $c = radius_find_customer($username);
    if ($c) {
        if (radius_password_ok($c['password'], $cred) || radius_password_ok($c['pppoe_password'] ?? '', $cred)) {
            return ['voucher' => false, 'username' => $c['username'], 'voucher_row' => null];
        }
        radius_reject();
    }
    $exists = ORM::for_table('tbl_customers')
        ->where_raw("((username = ? AND BINARY username = ?) OR (pppoe_username = ? AND BINARY pppoe_username = ?))", [$username, $username, $username, $username])
        ->count();
    if ($exists) {
        radius_reject('Your account is not active, please contact customer support.');
    }
    $code = Text::alphanumeric($username, "-_.,");
    if ($code !== $username || !radius_voucher_credentials($code, $cred)) {
        radius_reject();
    }
    $v = ORM::for_table('tbl_voucher')->where_raw("code = ? AND BINARY code = ?", [$code, $code])->where('routers', 'radius')->find_one();
    if (!$v) {
        radius_reject('Invalid Voucher..');
    }
    return ['voucher' => true, 'username' => $code, 'voucher_row' => $v];
}

/** Bytes and seconds used by this username inside the current recharge window */
function radius_usage($tur)
{
    $startAt = $tur['recharged_on'] . ' ' . $tur['recharged_time'];
    $endAt = $tur['expiration'] . ' ' . $tur['time'];
    $row = ORM::for_table('rad_acct')
        ->select_expr('COALESCE(SUM(acctinputoctets + acctoutputoctets), 0)', 'used_bytes')
        ->select_expr('COALESCE(SUM(acctsessiontime), 0)', 'used_seconds')
        ->where('username', $tur['username'])
        ->where_raw('dateAdded >= ? AND dateAdded <= ?', [$startAt, $endAt])
        ->find_one();
    return [$row ? (int) $row['used_bytes'] : 0, $row ? (int) $row['used_seconds'] : 0];
}

function process_radiust_rest($tur)
{
    global $config;
    if (class_exists('RedisCache') && RedisCache::isRadiusCacheEnabled()) {
        $ttl = RedisCache::getRadiusTTL();
        $plan = RedisCache::remember('rad:plan:' . (int)$tur['plan_id'], $ttl, function () use ($tur) {
            $p = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
            return $p ? $p->as_array() : null;
        });
        $bw = ($plan && !empty($plan['id_bw'])) ? RedisCache::remember('rad:bw:' . (int)$plan['id_bw'], $ttl, function () use ($plan) {
            $b = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
            return $b ? $b->as_array() : null;
        }) : null;
    } else {
        $plan = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
        $bw = $plan ? ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']) : null;
    }
    if (!$plan || !$bw) {
        // no database write here (the router is waiting): the detail goes through the deferred alert, which also logs it
        radius_alert(
            "User {$tur['username']} has no valid internet plan. Please check immediately.\n" .
            "Plan ID: {$tur['plan_id']}, Expiration: {$tur['expiration']} {$tur['time']}, \n" .
            "Error at Radius-Rest authorize."
        );
        show_radius_result(['Reply-Message' => 'Invalid Internet Plan, Please contact customer support.'], 401);
    }
    // Count User Onlines
    $USRon = ORM::for_table('rad_acct')
        ->select('macaddr') // only the count and the MAC are used: don't pull whole accounting rows on every authorize
        ->where_raw(
            "username = ? AND BINARY username = ? AND (acctStatusType = 'Start' OR acctStatusType = 'Interim-Update' OR acctStatusType IS NULL)",
            [$tur['username'], $tur['username']]
        )
        ->find_array();

    // devices that already have a live session: the caller is identified by its MAC (Calling-Station-Id), which
    // FreeRADIUS sends on authorize, and not by anything the user can pick freely
    $normMac = function ($m) {
        return strtolower(str_replace('-', ':', trim((string) $m)));
    };
    $callerMac = $normMac(_req('macAddr'));
    $liveMacs = array_map($normMac, array_column($USRon, 'macaddr'));

    // Check if user reached shared_users limit, Hotspot only, and this device does not already have a session
    if ($plan['type'] == 'Hotspot') {
        if ($tur['status'] == 'on') {
            if (count($USRon) >= (int) $plan['shared_users'] && ($callerMac === '' || !in_array($callerMac, $liveMacs, true))) {
                if ((int) $plan['shared_users'] == 1) {
                    show_radius_result(['Reply-Message' => 'Your previous session is still active, Kindly disconnect it first then try again, or wait for 5 minutes. (If you are not the one who logged in, please contact customer support.)'], 401);
                } else {
                    show_radius_result(['Reply-Message' => 'You have reached your shared device limit, Kindly disconnect other devices and try again.'], 401);
                }
            }
        } else {
            show_radius_result(['Reply-Message' => 'Your internet Voucher/Plan has been expired. For more info please contact customer support.'], 401);
        }
    }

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

    if (!empty(trim($bw['burst']))) {
        $ratos = $rate . ' ' . $bw['burst'];
    } else {
        $ratos = $rates[0] . '/' . $rates[1];
    }

    $attrs = [];
    $timeexp = strtotime($tur['expiration'] . ' ' . $tur['time']);
    $attrs['Simultaneous-Use'] = $plan['shared_users'];
    $attrs['reply:Mikrotik-Wireless-Comment'] = $plan['name_plan'] . ' | ' . $tur['expiration'] . ' ' . $tur['time'];
    $attrs['reply:Mikrotik-Rate-Limit'] = $ratos;
    $attrs['reply:WISPr-Bandwidth-Max-Up'] = str_replace('M', '000000', str_replace('K', '000', $rates[0]));
    $attrs['reply:WISPr-Bandwidth-Max-Down'] = str_replace('M', '000000', str_replace('K', '000', $rates[1]));
    $attrs['reply:expiration'] = date('d M Y H:i:s', $timeexp);
    $attrs['reply:WISPr-Session-Terminate-Time'] = date('Y-m-d', $timeexp) . 'T' . date('H:i:sP', $timeexp);

    if ($plan['type'] == 'PPPOE') {
        $attrs['reply:Framed-Pool'] = $plan['pool'];
    }

    if ($plan['typebp'] == "Limited") {
        // usage inside this recharge's window only
        list($usedBytes, $usedSeconds) = radius_usage($tur);

        if ($plan['limit_type'] == "Data_Limit" || $plan['limit_type'] == "Both_Limit") {
            $remainingBytes = Text::convertDataUnit($plan['data_limit'], $plan['data_unit']) - $usedBytes;
            if ($remainingBytes <= 0) {
                show_radius_result(['Reply-Message' => 'You have exhausted your data limit.'], 401);
            }
            // Tell Mikrotik remaining bytes so it can auto-cut session. The attribute is 32 bit: the part above
            // 4 GiB goes in the Gigawords attribute.
            $remainingBytes = max(1, (int) $remainingBytes);
            if ($remainingBytes >= 4294967296) {
                $attrs['reply:Mikrotik-Total-Limit'] = $remainingBytes % 4294967296;
                $attrs['reply:Mikrotik-Total-Limit-Gigawords'] = intdiv($remainingBytes, 4294967296);
            } else {
                $attrs['reply:Mikrotik-Total-Limit'] = $remainingBytes;
            }
        }

        if ($plan['limit_type'] == "Time_Limit" || $plan['limit_type'] == "Both_Limit") {
            if ($plan['time_unit'] == 'Hrs') {
                $limitSeconds = $plan['time_limit'] * 60 * 60;
            } else {
                $limitSeconds = $plan['time_limit'] * 60;
            }
            $remainingSeconds = $limitSeconds - $usedSeconds;
            if ($remainingSeconds <= 0) {
                show_radius_result(['Reply-Message' => 'You have exceeded your time limit.'], 401);
            }
            // Tell Mikrotik remaining seconds so it can auto-cut session
            $attrs['reply:Max-All-Session'] = max(1, $remainingSeconds);
        }
    }

    $attrs['Reply-Message'] = 'success';
    $result = array_merge([
        "control:Auth-Type" => "Accept"
    ], $attrs);
    show_radius_result($result, 200);
}

function show_radius_result($array, $code = 200)
{
    if ($code == 204) {
        header("HTTP/1.1 204 No Content");
        die();
    }
    http_response_code((int) $code);
    die(json_encode($array));
}
