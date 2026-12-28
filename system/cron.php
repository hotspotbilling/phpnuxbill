<?php


/**
 * Send package notifications to users who have less than $days days left for expiration
 *
 * @param array $config Configuration array
 * @param array $customer Customer array
 * @param string $planName Package name
 * @param float $price Package price
 * @param string $messageType Notification message type
 * @param int $days Days left for expiration
 * @return array Array of outputs from each notification method
 */

function sendReminderNotifications($config, $customer, $planName, $price, $messageType, $days)
{
    global $ds;
    $methods = ['sms', 'wa', 'email', 'inbox', 'push'];
    $outputs = [];
    // delivery is kept per channel and per expiry: a channel that delivered is not sent again on a later run (the device cleanup can
    // be retried for days), and one that failed is tried again then
    $stamp = isset($ds['expiration']) ? $ds['expiration'] . ' ' . ($ds['time'] ?? '') : '';
    $undelivered = false; // a channel failed: tried again later (see the expiry notice retry before the expiry loop)
    foreach ($methods as $method) {
        if (isset($config["user_notification_expired_$method"]) && $config["user_notification_expired_$method"]) {
            $key = isset($ds['id']) ? 'exp_notified_' . (int) $ds['id'] . '_' . $method : '';
            $row = $key !== '' ? ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one() : null;
            if ($row && (string) $row['value'] === $stamp) {
                continue; // delivered already for this expiry
            }
            try {
                $outputs[] = Message::sendPackageNotification(
                    $customer,
                    $planName,
                    $price,
                    $messageType,
                    $method
                ) . "\n";
                // a push with no subscriptions has nothing to send: marked done, not retried on every run
                if ((Message::$lastDelivered || Message::$lastNothingToSend) && $key !== '') {
                    if (!$row) {
                        $row = ORM::for_table('tbl_appconfig')->create();
                        $row->setting = $key;
                    }
                    $row->value = $stamp;
                    $row->save();
                }
                if (!Message::$lastDelivered && !Message::$lastNothingToSend) {
                    $undelivered = true;
                }
                // logged as sent only when something was delivered (nothing to send is done, but not a delivery)
                if (Message::$lastDelivered) {
                    _log(date('Y-m-d H:i:s') . " [SUCCESS] $method notification sent to {$customer['username']}.", 'Info');
                }
            } catch (Exception $e) {
                $undelivered = true;
                _log("Failed to send $days-day $method reminder to {$customer['username']}: {$e->getMessage()}", 'Error');
                sendTelegram("Failed to send $days-day $method reminder to {$customer['username']}: {$e->getMessage()}");
            }
        }
    }
    // A recharge turned off is never read by the expiry loop again, so a failed channel would never be retried from there: an
    // exp_retry_<id> marker (holding this expiry) keeps it for the retry pass, and is removed once every channel has delivered
    if (isset($ds['id']) && $stamp !== '') {
        try {
            $retryKey = 'exp_retry_' . (int) $ds['id'];
            $retryRow = ORM::for_table('tbl_appconfig')->where('setting', $retryKey)->find_one();
            if ($undelivered) {
                if (!$retryRow) {
                    $retryRow = ORM::for_table('tbl_appconfig')->create();
                    $retryRow->setting = $retryKey;
                }
                if ((string) $retryRow['value'] !== $stamp) {
                    $retryRow->value = $stamp;
                    $retryRow->save();
                }
            } elseif ($retryRow) {
                $retryRow->delete();
            }
        } catch (Throwable $e) {
            _log('Expiry notice retry marker for recharge #' . (int) $ds['id'] . ' not saved: ' . $e->getMessage(), 'Error');
        }
    }
    return $outputs;
}


session_start();

include __DIR__ . "/../init.php"; // from any folder: cron starts in the home folder, not here

// Determine if running from CLI or web
$isCli = (php_sapi_name() === 'cli');
// Set up HTML formatting for web interface
if (!$isCli) {
    echo "<pre>";
}


// Check if the user is authenticated and authorized or valid API key
if (!$isCli && (!isset($_SESSION['aid']) || empty($_SESSION['aid'])) && (!isset($_GET['secret']) || $_GET['secret'] !== $config['api_key'])) {
    // Log unauthorized access
    _log("Unauthorized access attempt to cron.php from " . $_SERVER['REMOTE_ADDR'] . " User-Agent: " . ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'), 'Warning');

    // Return HTTP 403 Forbidden
    header('HTTP/1.1 403 Forbidden');
    echo "Access denied. You do not have permission to access this resource.";
    exit(1);
}

// the session is closed first when the run ends, before the alert emails queued for then (cron.php's router check and
// RouterMonitor's, run in the order registered): a stalled mail server must not keep the session locked for the next run
// opened in the same browser. The run's own lock is released before the router history (below), so nothing else waits on SMTP.
register_shutdown_function('session_write_close');

$lockFile = "$CACHE_PATH/router_monitor.lock";

if (!is_dir($CACHE_PATH)) {
    echo "Directory '$CACHE_PATH' does not exist. Exiting...\n";
    exit;
}

$lock = fopen($lockFile, 'c');

if ($lock === false) {
    echo "Failed to open lock file. Exiting...\n";
    exit;
}

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Script is already running. Exiting...\n";
    fclose($lock);
    exit;
}

echo "PHP Time\t" . date('Y-m-d H:i:s') . "\n";
$res = ORM::raw_execute('SELECT NOW() AS WAKTU;');
$statement = ORM::get_last_statement();
$rows = [];
while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
    echo "MYSQL Time\t" . $row['WAKTU'] . "\n";
}

$_c = $config;


$textExpired = Lang::getNotifText('expired');

$d = ORM::for_table('tbl_user_recharges')->where('status', 'on')->where_lte('expiration', date("Y-m-d"))->find_many();
echo "Found " . count($d) . " user(s)\n";
run_hook('cronjob'); #HOOK

// Expiry notices a channel failed to deliver (exp_retry_<id>, written by sendReminderNotifications) for a recharge that is off now:
// the expiry loop no longer reads it, so the channels still undelivered are tried here on each run (the delivered ones are skipped
// by their exp_notified_ markers), for up to 3 days after the expiry. A recharge renewed meanwhile (another expiry date), or a
// customer with another active recharge of the same type (renewed onto a new recharge), is not told it expired. Run before the
// expiry loop, so a channel that failed in this run is not tried twice in it.
try {
    // a batch of 200 at a time, taken after the last one tried (a cursor kept across runs, wrapping round at the end), so markers
    // that stay (still pending, or failing again) cannot hold every run to the same 200 and keep later ones from being tried
    $retryCursorRow = ORM::for_table('tbl_appconfig')->where('setting', 'exp_retry_cursor')->find_one();
    $retryCursor = $retryCursorRow ? (int) $retryCursorRow['value'] : 0;
    // the literal prefix ("_" is a LIKE wildcard), and only a numeric suffix is a marker (checked below before anything is done)
    $retryRows = ORM::for_table('tbl_appconfig')->where_like('setting', 'exp\\_retry\\_%')->where_not_equal('setting', 'exp_retry_cursor')
        ->where_gt('id', $retryCursor)->order_by_asc('id')->limit(200)->find_many();
    $retryNext = count($retryRows) < 200 ? 0 : (int) $retryRows[count($retryRows) - 1]['id'];
    try {
        if (!$retryCursorRow) {
            $retryCursorRow = ORM::for_table('tbl_appconfig')->create();
            $retryCursorRow->setting = 'exp_retry_cursor';
        }
        if (!$retryCursorRow->id() || (int) $retryCursorRow['value'] !== $retryNext) {
            $retryCursorRow->value = (string) $retryNext;
            $retryCursorRow->save();
        }
    } catch (Throwable $e) {
    }
    foreach ($retryRows as $retryRow) {
        try {
            $suffix = substr((string) $retryRow['setting'], strlen('exp_retry_'));
            if (strpos((string) $retryRow['setting'], 'exp_retry_') !== 0 || $suffix === '' || !ctype_digit($suffix)) {
                continue; // not a retry marker: left alone
            }
            $rid = (int) $suffix;
            $u = $rid > 0 ? ORM::for_table('tbl_user_recharges')->find_one($rid) : false;
            $stamp = $u ? $u['expiration'] . ' ' . $u['time'] : '';
            if (!$u || (string) $retryRow['value'] !== $stamp || strtotime($stamp) < time() - 3 * 86400) {
                $retryRow->delete(); // removed, renewed, or too late to be worth telling: given up
                continue;
            }
            if ($u['status'] === 'on') {
                continue; // still being expired (a partial expiry): the expiry loop sends the notices itself
            }
            $c = ORM::for_table('tbl_customers')->where('id', $u['customer_id'])->find_one();
            $p = ORM::for_table('tbl_plans')->where('id', $u['plan_id'])->find_one();
            $renewed = ORM::for_table('tbl_user_recharges')->where('customer_id', $u['customer_id'])->where('type', $u['type'])
                ->where('status', 'on')->where_not_equal('id', $u['id'])->count() > 0;
            if (!$c || !$p || $renewed) {
                $retryRow->delete();
                continue;
            }
            echo "Expiry notice retry: " . ($isCli ? $u['username'] : Lang::maskText($u['username'])) . "\n";
            // [[expired_date]] and the markers are read from the global $ds
            $dsListed = $ds ?? null;
            $ds = $u;
            try {
                print_r(sendReminderNotifications(
                    $config,
                    $c,
                    $u['namebp'],
                    $p['price'],
                    Message::getMessageType($p['type'], $textExpired),
                    $config['user_notification_expired']
                ));
            } finally {
                $ds = $dsListed;
            }
        } catch (Throwable $e) {
            echo "Expiry notice retry: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
        }
    }
} catch (Throwable $e) {
    echo "Expiry notice retry: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

foreach ($d as $ds) {
    try {
        $date_now = strtotime(date("Y-m-d H:i:s"));
        $expiration = strtotime($ds['expiration'] . ' ' . $ds['time']);
        echo $ds['expiration'] . " : " . ($isCli ? $ds['username'] : Lang::maskText($ds['username']));

        if ($date_now >= $expiration) {
            echo " : EXPIRED \r\n";

            // One expiry at a time for this customer: the routers.php sync takes the same lock around its re-read and device call,
            // so it cannot send access back after this has read the recharge as on. Not taken where a database frees the locks a
            // connection holds when it takes another (MikrotikVpn::nestedLocks() false). Not got in time: skipped, the next run retries.
            $expLock = null;
            if ((class_exists('MikrotikVpn') || DeviceLoader::load('MikrotikVpn')) && MikrotikVpn::nestedLocks()) {
                $expLock = 'phpnuxbill_exp_c_' . (int) $ds['customer_id'];
                $gotExp = false;
                try {
                    $gotExp = (int) ORM::getDb()->query('SELECT GET_LOCK(' . ORM::getDb()->quote($expLock) . ', 5)')->fetchColumn() === 1;
                } catch (Throwable $e) {
                    $gotExp = false;
                }
                if (!$gotExp) {
                    $expLock = null;
                    echo "Busy (being changed by another request), retried next run\n";
                    continue;
                }
            }
            try {
                // Fetch user recharge details (read under the lock: a recharge turned off or renewed meanwhile is left alone)
                $u = ORM::for_table('tbl_user_recharges')->where('id', $ds['id'])->find_one();
                if (!$u) {
                    // deleted since the list was read (the customer or the recharge was removed, or another run handled it): nothing to expire
                    echo "Recharge #{$ds['id']} no longer exists, skipped\n";
                    continue;
                }
                if ($u['status'] !== 'on') {
                    continue;
                }
                // renewed while waiting for the lock: no longer expired, nothing is taken off
                if (strtotime($u['expiration'] . ' ' . $u['time']) > time()) {
                    continue;
                }

                // Fetch customer details
                $c = ORM::for_table('tbl_customers')->where('id', $ds['customer_id'])->find_one();
                if (!$c) {
                    $c = $u;
                }

                // Fetch plan details
                $p = ORM::for_table('tbl_plans')->where('id', $u['plan_id'])->find_one();
                if (!$p) {
                    // the plan was deleted: there is no device to take the customer off, and the error would come back on every run.
                    // The recharge is marked off, and a note says the router may still hold the user, to be removed by hand
                    $u->status = 'off';
                    $u->save();
                    _log("Plan #{$u['plan_id']} no longer exists: recharge of {$u['username']} ({$u['namebp']}) was marked off. Remove the user from router '{$u['routers']}' by hand if it is still there.", 'Router');
                    echo "Plan not found for ID {$u['plan_id']}: recharge marked off\n";
                    continue;
                }
                // the access is on the router the recharge was made for: a plan moved to another router since is taken off (and its
                // clean-up retried) there, never on the plan's new router
                Package::getDevice($p); // a legacy plan's device filled in first: the router choice reads it
                $p = Package::onRechargeRouter($p, $u);

                // A fixed-IP clear (or an address-list entry) the router refused leaves the recharge on, so the next run tries
                // again; the customer is told once (a marker in tbl_appconfig), and the recharge goes off when it succeeds.
                $pendingKey = 'exp_pending_' . (int) $u['id'];
                $pendingRow = ORM::for_table('tbl_appconfig')->where('setting', $pendingKey)->find_one();
                $partial = null;
                // the marker belongs to this expiry only (a renewed recharge has a later date and is told again)
                $pendingVal = $u['expiration'] . ' ' . $u['time'];
                if ($pendingRow && (string) $pendingRow['value'] !== $pendingVal) {
                    $pendingRow->delete();
                    $pendingRow = false;
                }

                // a Mikrotik plan whose router was deleted: there is nothing to take the customer off, and every run would fail
                // to connect. The recharge is marked off, and the log says the router entry may need removing by hand elsewhere
                if (empty($p['is_radius']) && (string) $p['routers'] !== '' && stripos((string) $p['device'], 'Mikrotik') === 0
                    && !ORM::for_table('tbl_routers')->where('name', $p['routers'])->find_one()) {
                    $u->status = 'off';
                    $u->save();
                    _log("Router '{$p['routers']}' no longer exists: recharge of {$u['username']} ({$u['namebp']}) was marked off without contacting a router.", 'Router');
                    echo "Router '" . ($isCli ? $p['routers'] : htmlspecialchars($p['routers'], ENT_QUOTES)) . "' not found: recharge marked off\n";
                    continue;
                }

                // the notice retry marker before the access is taken off: once the recharge is off the expiry loop never reads it
                // again, so a notice that fails below would never be retried without it. Not saved: the access is left as it is
                // for this run (the recharge stays on and is tried again next run). It is removed by sendReminderNotifications() once
                // every channel has delivered (or none is set); the retry pass leaves it alone while the recharge is still on
                try {
                    $retryKey = 'exp_retry_' . (int) $u['id'];
                    $retryRow = ORM::for_table('tbl_appconfig')->where('setting', $retryKey)->find_one();
                    if (!$retryRow) {
                        $retryRow = ORM::for_table('tbl_appconfig')->create();
                        $retryRow->setting = $retryKey;
                    }
                    if ((string) $retryRow['value'] !== $pendingVal) {
                        $retryRow->value = $pendingVal; // this expiry's stamp, as the retry pass compares it
                        $retryRow->save();
                    }
                } catch (Throwable $e) {
                    _log('Expiry of ' . $u['username'] . ' postponed: the notice retry marker could not be saved: ' . $e->getMessage(), 'Error');
                    echo "Notice retry marker not saved, retried next run\n";
                    continue;
                }

                $dvc = Package::getDevice($p);
                if ($_app_stage != 'demo') {
                    if (file_exists($dvc)) {
                        require_once $dvc;
                        try {
                            $r = (new $p['device'])->remove_customer($c, $p);
                            if (is_string($r) && $r !== '') {
                                $partial = $r; // MikrotikPppoe returns its partial result
                            }
                        } catch (Exception $e) {
                            if ($e->getCode() !== 207) {
                                throw $e;
                            }
                            $partial = $e->getMessage(); // the access is taken off, one later step was refused
                        }
                    } else {
                        throw new Exception("Cron error: Devices " . $p['device'] . "not found, cannot disconnect " . $c['username'] . "\n");
                    }
                }

                if ($partial !== null) {
                    _log('Expiry of ' . $c['username'] . ' is incomplete, retried next run: ' . $partial, 'Router');
                    echo "Partial: " . ($isCli ? $partial : htmlspecialchars($partial, ENT_QUOTES)) . "\n";
                }

                // Update user status first: the access is taken off already, and that is recorded whatever the notifications do
                // (a failed marker lookup or message must not leave the recharge on to be taken off again on every run)
                try {
                    if ($partial !== null) {
                        if (!$pendingRow) {
                            $pendingRow = ORM::for_table('tbl_appconfig')->create();
                            $pendingRow->setting = $pendingKey;
                            $pendingRow->value = $pendingVal;
                            $pendingRow->save();
                        }
                    } else {
                        // the access is off (the notice retry marker was saved before it was taken off): recorded before any notice
                        $u->status = 'off';
                        $u->save();
                        if ($pendingRow) {
                            $pendingRow->delete();
                        }
                    }
                    // [[expired_date]] is read from the global $ds: the expiry re-read under the lock, not the one listed earlier
                    $dsListed = $ds;
                    $ds = $u;
                    try {
                        print_r(sendReminderNotifications(
                            $config,
                            $c,
                            $u['namebp'],
                            Package::priceFor($p, $u['customer_id']),
                            Message::getMessageType($p['type'], $textExpired),
                            $config['user_notification_expired']
                        )) . "\n";
                    } finally {
                        $ds = $dsListed;
                    }
                } catch (Throwable $e) {
                    _log($e->getMessage());
                    sendTelegram($e->getMessage());
                    echo "Error: " . $e->getMessage() . "\n";
                }
            } finally {
                if ($expLock !== null) {
                    try {
                        ORM::getDb()->query('SELECT RELEASE_LOCK(' . ORM::getDb()->quote($expLock) . ')');
                    } catch (Throwable $e) {
                    }
                }
            }

            // an expiry still incomplete (retried next run) is not renewed from here again on every retry
            if ($partial !== null) {
                continue;
            }

            // Auto-renewal from deposit
            if ($config['enable_balance'] == 'yes' && $c['auto_renewal']) {
                // worked out once and given to rechargeUser(), which records it: what is taken and what the invoice says stay the
                // same when the plan's price is changed meanwhile (rechargeUser() reads the plan again, into the same global $p).
                // Tax only when Settings > Tax says so for auto-renewal
                $renewal = $p ? Checkout::plain($p, $ds['customer_id'], ($config['tax_auto_renewal'] ?? 'no') === 'yes') : null;
                $renewCost = $renewal ? $renewal['total'] : 0;

                if ($p && $c['balance'] >= $renewCost) {
                    if (Package::rechargeUser($ds['customer_id'], $ds['routers'], $p['id'], 'Customer', 'Balance', '', null, $renewal)) {
                        Balance::min($ds['customer_id'], $renewCost);
                        echo "plan enabled: " . (string) $p['enabled'] . " | User balance: " . (string) $c['balance'] . " | price " . (string) $renewCost . "\n";
                        echo "auto renewal Success\n";
                    } else {
                        echo "plan enabled: " . $p['enabled'] . " | User balance: " . $c['balance'] . " | price " . $renewCost . "\n";
                        echo "auto renewal Failed\n";
                        Message::sendTelegram("FAILED RENEWAL #cron\n\n#u." . $c['username'] . " #buy #Hotspot \n" . $p['name_plan'] .
                            "\nRouter: " . $p['routers'] .
                            "\nPrice: " . $renewCost);
                    }
                } else {
                    echo "no renewal | plan enabled: " . (string) $p['enabled'] . " | User balance: " . (string) $c['balance'] . " | price " . (string) $renewCost . "\n";
                }
            } else {
                echo "no renewal | balance" . $config['enable_balance'] . " auto_renewal " . $c['auto_renewal'] . "\n";
            }
        } else {
            echo " : ACTIVE \r\n";
        }
    } catch (Throwable $e) {
        // Catch any unexpected errors
        _log($e->getMessage());
        sendTelegram($e->getMessage());
        echo "Unexpected Error: " . $e->getMessage() . "\n";
    }
}

// VPN addresses held after a customer was moved off them (MikrotikVpn::holdAddress): those that are due are let go once no router
// uses them, here as well as when an address is next reserved (a site that assigns addresses by hand may never reserve one)
try {
    if ((class_exists('MikrotikVpn') || DeviceLoader::load('MikrotikVpn')) && ORM::for_table('tbl_appconfig')->where_like('setting', 'vpn_held\\_%')->count() > 0) {
        MikrotikVpn::reconcileHolds();
    }
} catch (Throwable $e) {
    echo "VPN address holds: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

// rows a router rename could not be followed on at the time (Package::followRename)
try {
    Package::repairRenames();
} catch (Throwable $e) {
}

// RADIUS sessions: those that stopped sending accounting updates, then old finished REST sessions (rad_acct)
try {
    // accounting packets radius.php could not save (database busy or down) and kept in a file: written now, oldest first,
    // before stale sessions are judged (a queued update may be what shows a session is still alive)
    $replayOk = true;
    try {
        RadiusSessions::replayAccounting();
    } catch (Throwable $e) {
        $replayOk = false; // updates may still be queued: no session is judged stale on what the table holds now
        // a failed replay (packets stay queued for the next run) must not skip the stale-session cleanup and retention below
        echo "RADIUS accounting replay: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
    }
    // Clear Stale Sessions (Settings > General): sessions that stopped sending accounting updates are closed, REST and MySQL
    // alike, on every run (system/cron/cleanup_stale_sessions.php does the same, for a site that runs it more often)
    $staleMinutes = RadiusSessions::staleMinutes($config);
    if ($staleMinutes > 0 && $replayOk) {
        foreach (RadiusSessions::closeStale($staleMinutes)['lines'] as $line) {
            echo "RADIUS: " . ($isCli ? $line : htmlspecialchars($line, ENT_QUOTES)) . "\n";
        }
    }
} catch (Throwable $e) {
    // (no rad_acct table: RADIUS REST is not used here)
    echo "RADIUS REST sessions: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

// Fair Usage Policy (Fup): each active plan that has one is counted and given the speed of the step it has reached
try {
    Fup::run(function ($line) use ($isCli) {
        echo "FUP: " . ($isCli ? $line : htmlspecialchars($line, ENT_QUOTES)) . "\n";
    });
} catch (Throwable $e) {
    echo "FUP: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

$usageCounted = false;
// Data usage (DataUsage): every active Hotspot and PPPoE customer's upload and download, added to the totals kept here
try {
    $usageCounted = DataUsage::run(function ($line) use ($isCli) {
        echo "Data usage: " . ($isCli ? $line : htmlspecialchars($line, ENT_QUOTES)) . "\n";
    });
} catch (Throwable $e) {
    echo "Data usage: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

// (after the data usage was counted, so no session is removed before it was)
try {
    // Finished sessions older than the number of days set in Settings (0 keeps them all), a few thousand rows per run so
    // the table is never locked for long. A session inside an active recharge is always kept: a limited plan adds up its
    // usage from these rows (radius.php, RestUsage::used(): rows of the recharge's own username or the customer's PPPoE
    // username with dateAdded between the recharge start and end, which is what the test below mirrors).
    $keepDays = (int) ($config['frrest_keep_days'] ?? 0);
    if ($keepDays > 0) {
        if (!$usageCounted) {
            // some sessions' data usage is not saved yet: those the next run can still read (DataUsage::FIRST_WINDOW) stay
            $keepDays = max($keepDays, (int) ceil(DataUsage::FIRST_WINDOW / 86400) + 1);
        }
        $before = date('Y-m-d H:i:s', time() - $keepDays * 86400);
        $beforeStale = date('Y-m-d H:i:s', time() - max($keepDays, 30) * 86400); // a reopenable Stale row is kept longer (below)
        $removed = 0;
        // A Stop row is deleted only while no accounting packet waits in the retry queue (one could recreate its session), and the
        // check and the deletes happen under the queue's lock: radius.php appends under it, so nothing queues in between.
        // The lock is taken for one batch at a time (the check, then at most 1000 rows) and let go between batches: radius.php waits
        // only 1.5 s for it to queue a packet it could not save (a Stop not queued is refused), so it is never held for the whole run.
        $pruneLock = @fopen(RadiusSessions::queueFile() . '.lock', 'c');
        $pruneStopped = !$pruneLock;
        try {
            for ($i = 0; $pruneLock && $i < 100; $i++) {
                if ($i > 0) {
                    usleep(50000); // a radius.php waiting for the lock (it tries every 10 ms) gets it before the next batch
                }
                if (!flock($pruneLock, LOCK_EX | LOCK_NB)) {
                    $pruneStopped = true;
                    break;
                }
                $pruneWl = null;
                try {
                    if (RadiusSessions::hasQueued()) {
                        $pruneStopped = true;
                        break;
                    }
                    // not while a database update changes rad_acct: the shared write lock, then the update mark, for every batch
                    // (an update that begins between two batches stops the rest; Migrator::pause() waits for a batch under way)
                    $pruneWl = RadiusSessions::writeLock();
                    if (!$pruneWl || RadiusSessions::updateBusy()) {
                        $pruneStopped = true;
                        break;
                    }
                    // A Stale row (closed by the stale cleanup or an Accounting-On/Off) can still be reopened by the NAS's next
                    // update, which keeps its start date (dateAdded only moves earlier). Deleted, a late update would insert the session
                    // again starting now, so its usage would land in the wrong period: a Stale row is kept for at least 30 days of
                    // silence (or the retention set, when longer) before it is removed; a Stop row is final and goes at the cutoff
                    ORM::raw_execute(
                        "DELETE FROM rad_acct
                          WHERE ((acctstatustype = 'Stop' AND COALESCE(dateUpdated, dateAdded) < ?)
                              OR (acctstatustype = 'Stale' AND COALESCE(dateUpdated, dateAdded) < ?))
                            AND NOT EXISTS (SELECT 1 FROM tbl_user_recharges r
                                 WHERE r.username = rad_acct.username AND r.status = 'on'
                                   AND rad_acct.dateAdded >= TIMESTAMP(r.recharged_on, r.recharged_time)
                                   AND rad_acct.dateAdded <= TIMESTAMP(r.expiration, r.time))
                            AND NOT EXISTS (SELECT 1 FROM tbl_customers c JOIN tbl_user_recharges r ON r.customer_id = c.id
                                 WHERE c.pppoe_username = rad_acct.username AND r.status = 'on'
                                   AND rad_acct.dateAdded >= TIMESTAMP(r.recharged_on, r.recharged_time)
                                   AND rad_acct.dateAdded <= TIMESTAMP(r.expiration, r.time))
                          LIMIT 1000",
                        [$before, $beforeStale]
                    );
                    $n = ORM::get_last_statement()->rowCount();
                } finally {
                    RadiusSessions::writeUnlock($pruneWl);
                    flock($pruneLock, LOCK_UN);
                }
                $removed += $n;
                if ($n < 1000) {
                    break;
                }
            }
        } finally {
            if ($pruneLock) {
                fclose($pruneLock);
            }
        }
        if ($pruneStopped) {
            echo "RADIUS REST: " . ($removed > 0 ? 'removal of finished sessions stopped early' : 'finished sessions are not removed this run')
                . " (accounting updates are queued, or the queue is busy)\n";
        }
        if ($removed > 0) {
            echo "RADIUS REST: removed $removed finished session(s) older than $keepDays day(s)\n";
        }
    }
} catch (Throwable $e) {
    // (no rad_acct table: RADIUS REST is not used here)
    echo "RADIUS REST sessions: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

if ($config['router_check']) {
    // the alert emails are sent when the run ends: SMTP has no overall time limit (minutes for each step), so a stalled mail
    // server must not hold up the router history and the nightly backups that run after this. Never throws.
    // queued here and sent by one shutdown function registered at the end of the run (below), so they go after the router history's
    // own alerts (Telegram, WhatsApp, SMS) and the backups, never before them
    $cronMailQueue = [];
    $routerCheckMail = function ($to, $subject, $message) use (&$cronMailQueue) {
        $cronMailQueue[] = [$to, $subject, $message];
    };
    echo "Checking router status...\n";
    $routers = ORM::for_table('tbl_routers')->where('enabled', '1')->find_many();
    if (!$routers) {
        // nothing to check, but the rest of the run (history pruning, nightly backups, the end hook) still goes ahead
        echo "No active routers found in the database.\n";
        $routers = [];
    }

    $offlineRouters = [];
    $errors = [];

    // the router's address-change generation: the newest "moved" event (written by routers.php under the endpoint lock whenever the
    // address changes, RouterMonitor::moved). A probe is kept only when this is the same after it, so an address changed and changed
    // back while it ran (the same address again) is not mistaken for no change at all.
    $moveGeneration = function ($rid) {
        try {
            return RouterMonitor::ready(true) ? (int) ORM::for_table('tbl_router_events')->where('router_id', (int) $rid)->where('type', 'moved')->max('id') : 0;
        } catch (Throwable $e) {
            return -1;
        }
    };
    foreach ($routers as $router) {
        $ip = (string) $router->ip_address;
        $isOnline = false;
        $probeGeneration = $moveGeneration($router->id);
        // kept for this router until the check below confirms the address checked is still the saved one and the router is
        // still enabled: an error for an address changed (or a router disabled) meanwhile must not reach the alert
        $probeError = null;

        try {
            // "host", "host:port", "[IPv6]" or "[IPv6]:port", read as the router pages and devices read it; a malformed saved
            // address is an error for this router only, the next one is still checked
            [$ip, $port] = RouterAddress::split($router->ip_address);
            $ip = (string) $ip;
            if ($ip === '') {
                throw new Exception("The router {$router->name} has no address saved");
            }
            $port = (int) ($port ?: 8728);
            $sockHost = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip; // an IPv6 address is written in brackets to connect
            $timeout = 5;
            if (is_callable('fsockopen') && false === stripos(ini_get('disable_functions'), 'fsockopen')) {
                $fsock = @fsockopen($sockHost, $port, $errno, $errstr, $timeout);
                if ($fsock) {
                    fclose($fsock);
                    $isOnline = true;
                } else {
                    throw new Exception("Unable to connect to $ip on port $port using fsockopen: $errstr ($errno)");
                }
            } elseif (is_callable('stream_socket_client') && false === stripos(ini_get('disable_functions'), 'stream_socket_client')) {
                $connection = @stream_socket_client("tcp://$sockHost:$port", $errno, $errstr, $timeout);
                if ($connection) {
                    fclose($connection);
                    $isOnline = true;
                } else {
                    throw new Exception("Unable to connect to $ip on port $port using stream_socket_client: $errstr ($errno)");
                }
            } else {
                throw new Exception("Neither fsockopen nor stream_socket_client are enabled on the server.");
            }
        } catch (Throwable $e) {
            $probeError = $e->getMessage();
        }

        // the result is kept only for the address that was checked: under the lock routers.php holds while it saves an edit, the
        // router is read again, and a result for an address changed meanwhile is dropped (the edit has cleared the status), as is
        // one for a router disabled meanwhile (no longer checked, so no status and no offline alert)
        $locked = false;
        try {
            $locked = (int) ORM::getDb()->query("SELECT GET_LOCK('phpnuxbill_router_endpoint', 20)")->fetchColumn() === 1;
            if (!$locked) {
                // timed out: nothing is saved for this router (the safeguard below), and the skipped check is reported
                _log("Router check skipped for {$router->name}: the router endpoint lock was busy");
                $errors[] = "Router check skipped for {$router->name}: the router endpoint lock was busy";
            }
        } catch (Throwable $e) {
            _log($e->getMessage());
            $errors[] = "Router check skipped for {$router->name}: " . $e->getMessage();
        }
        try {
            $cur = $locked ? ORM::for_table('tbl_routers')->select_many('ip_address', 'enabled')->find_one($router->id) : null;
            if (!$cur || (string) $cur['ip_address'] !== (string) $router->ip_address || (int) $cur['enabled'] !== 1
                || $probeGeneration === -1 || ($nowGeneration = $moveGeneration($router->id)) === -1 || $nowGeneration !== $probeGeneration) {
                // (a generation that could not be read, before or after, proves nothing: the result is dropped)
                continue;
            }
            if ($probeError !== null) {
                _log($probeError);
                $errors[] = "Error with router $ip: " . $probeError;
            }
            if ($isOnline) {
                $router->last_seen = date('Y-m-d H:i:s');
                $router->status = 'Online';
            } else {
                $router->status = 'Offline';
            }
            $router->save();
            // listed as offline only once the status is saved: a failed save stays in the error alert alone
            if (!$isOnline) {
                $offlineRouters[] = $router;
            }
        } catch (Throwable $e) {
            // a failed re-read or save is reported for this router only: the next router, the history and the nightly
            // backups below still run
            _log($e->getMessage());
            $errors[] = "Error with router {$router->name}: " . $e->getMessage();
        } finally {
            if ($locked) {
                try {
                    ORM::getDb()->query("SELECT RELEASE_LOCK('phpnuxbill_router_endpoint')");
                } catch (Throwable $e) {
                }
            }
        }
    }

    if (!empty($offlineRouters)) {
        $message = "Dear Administrator,\n";
        $message .= "The following routers are offline:\n";
        foreach ($offlineRouters as $router) {
            $message .= "Name: {$router->name}, IP: {$router->ip_address}, Last Seen: {$router->last_seen}\n";
        }
        $message .= "\nPlease check the router's status and take appropriate action.\n\nBest regards,\nRouter Monitoring System";

        $adminEmail = $config['mail_from'];
        $subject = "Router Offline Alert";
        $routerCheckMail($adminEmail, $subject, $message);
        // a short time limit (the default is minutes): a stalled Telegram must not hold up the monitor and the backups below,
        // and a failure there (or in a send_telegram plugin hook) must not stop them either
        try {
            Message::sendTelegram($message, null, '', 15);
        } catch (Throwable $e) {
            echo "Router alert Telegram note: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
        }
    }

    if (!empty($errors)) {
        $message = "The following errors occurred during router monitoring:\n";
        foreach ($errors as $error) {
            $message .= "$error\n";
        }

        $adminEmail = $config['mail_from'];
        $subject = "Router Monitoring Error Alert";
        $routerCheckMail($adminEmail, $subject, $message);
        // a short time limit (the default is minutes): a stalled Telegram must not hold up the monitor and the backups below,
        // and a failure there (or in a send_telegram plugin hook) must not stop them either
        try {
            Message::sendTelegram($message, null, '', 15);
        } catch (Throwable $e) {
            echo "Router alert Telegram note: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
        }
    }
    echo "Router monitoring finished checking.\n";
}

flock($lock, LOCK_UN);
fclose($lock);
unlink($lockFile);

$timestampFile = "$UPLOAD_PATH/cron_last_run.txt";
file_put_contents($timestampFile, time());

// Pre-warm Redis dashboard cache in the background
if (class_exists('RedisCache') && RedisCache::isDashboardCacheEnabled()) {
    try {
        echo "Updating Redis dashboard cache in background...\n";
        RedisCache::warmDashboard();
        echo "Redis dashboard cache successfully updated.\n";
    } catch (Throwable $e) {
        echo "Redis cache warm note: " . $e->getMessage() . "\n";
    }
}

// router history and alerts (Network > Routers > Settings), a reading of each router about every 5 minutes
try {
    // the lines hold what routers answered: shown as text, not markup, when the cron is opened in a browser
    foreach (RouterMonitor::run() as $line) {
        echo "Router monitor: " . ($isCli ? $line : htmlspecialchars($line, ENT_QUOTES)) . "\n";
    }
} catch (Throwable $e) {
    echo "Router monitor note: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

// nightly router backups (Network > Routers > Settings), once a day; saved on each router itself
try {
    foreach (RouterApi::nightlyBackups() as $line) {
        echo "Router backup: " . ($isCli ? $line : htmlspecialchars($line, ENT_QUOTES)) . "\n";
    }
} catch (Throwable $e) {
    echo "Router backup note: " . ($isCli ? $e->getMessage() : htmlspecialchars($e->getMessage(), ENT_QUOTES)) . "\n";
}

// the router check's emails, last: SMTP has no overall time limit, so it waits for everything else of the run
if (!empty($cronMailQueue)) {
    register_shutdown_function(function () use ($cronMailQueue) {
        foreach ($cronMailQueue as [$to, $subject, $message]) {
            try {
                Message::SendEmail($to, $subject, $message);
            } catch (Throwable $e) {
            }
        }
    });
}

run_hook('cronjob_end'); #HOOK
echo "Cron job finished and completed successfully.\n";
