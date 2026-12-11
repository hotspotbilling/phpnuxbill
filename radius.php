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
 *
 * MYSQL TUNING
 *
 * [mysqld]
 * # Increase max connections (adjust according to server RAM).
 * # Rough estimate: ~10MB per connection for buffer
 * max_connections = 500

 * # Close idle connections sooner (default 28800 = 8 hours!)
 * wait_timeout = 60
 * interactive_timeout = 60

 * # Ensure persistent connections do not disconnect prematurely
 * max_allowed_packet = 64M
 */

header("Content-Type: application/json");

include "init.php";

// --- REST caller authentication -------------------------------------------
// This endpoint mutates state (voucher redemption, accounting). It must not
// be callable by unauthenticated clients. Configure ONE of:
//   $radius_rest_secret        in config.php (preferred), or the
//                              RADIUS_REST_SECRET environment variable, or
//                              $config['radius_rest_secret'] in tbl_appconfig
//   $radius_rest_allowed_ips   comma-separated IP allowlist in config.php /
//                              tbl_appconfig (e.g. the FreeRADIUS server IP)
// Callers send the secret as header "X-Radius-Secret: <secret>" or
// "Authorization: Bearer <secret>" (FreeRADIUS REST `header` option).
// Fail-closed on Live installs when neither is configured.
$radiusRestSecret = '';
if (!empty($radius_rest_secret)) {
    $radiusRestSecret = (string)$radius_rest_secret;
} elseif (!empty(getenv('RADIUS_REST_SECRET'))) {
    $radiusRestSecret = (string)getenv('RADIUS_REST_SECRET');
} elseif (!empty($config['radius_rest_secret'])) {
    $radiusRestSecret = (string)$config['radius_rest_secret'];
}
$radiusAllowedIpsRaw = $radius_rest_allowed_ips ?? ($config['radius_rest_allowed_ips'] ?? '');
$radiusAllowedIps = array_values(array_filter(array_map('trim', explode(',', (string)$radiusAllowedIpsRaw))));
$providedRadiusSecret = (string)($_SERVER['HTTP_X_RADIUS_SECRET'] ?? '');
if ($providedRadiusSecret === '' && !empty($_SERVER['HTTP_AUTHORIZATION']) && stripos((string)$_SERVER['HTTP_AUTHORIZATION'], 'Bearer ') === 0) {
    $providedRadiusSecret = trim(substr((string)$_SERVER['HTTP_AUTHORIZATION'], 7));
}
$remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$radiusIpOk = empty($radiusAllowedIps) || in_array($remoteIp, $radiusAllowedIps, true);
$radiusSecretOk = $radiusRestSecret !== '' && $providedRadiusSecret !== '' && hash_equals($radiusRestSecret, $providedRadiusSecret);
$radiusAuthorized = false;
if ($radiusRestSecret !== '') {
    $radiusAuthorized = $radiusSecretOk && $radiusIpOk;
} elseif (!empty($radiusAllowedIps)) {
    $radiusAuthorized = $radiusIpOk;
} elseif (($_app_stage ?? 'Live') !== 'Live') {
    error_log('PHPNuxBill radius.php: accepting unauthenticated REST calls because no secret/IP allowlist is configured (non-Live stage)');
    $radiusAuthorized = true;
}
if (!$radiusAuthorized) {
    error_log('PHPNuxBill radius.php: rejected unauthenticated REST call from ' . ($remoteIp !== '' ? $remoteIp : 'unknown'));
    header("HTTP/1.1 401 Unauthorized");
    die(json_encode(['control:Auth-Type' => 'Reject', 'reply:Reply-Message' => 'Authentication failed']));
}

$action = $_SERVER['HTTP_X_FREERADIUS_SECTION'];
if (empty($action)) {
    $action = _get('action');
}

$code = 200;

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
            $username = _req('username');
            $password = _req('password');
            $CHAPassword = _req('CHAPassword');
            $CHAPchallenge = _req('CHAPchallenge');
            $isCHAP = false;
            if (!empty($CHAPassword)) {
                $c = ORM::for_table('tbl_customers')->select('password')->select('pppoe_password')->whereRaw("(BINARY username = ? OR BINARY pppoe_username = ?) AND status = 'Active'", array($username, $username))->find_one();
                if ($c) {
                    if (Password::chap_verify($c['password'], $CHAPassword, $CHAPchallenge)) {
                        $password = $c['password'];
                        $isVoucher = false;
                        $isCHAP = true;
                    } else if (!empty($c['pppoe_password']) && Password::chap_verify($c['pppoe_password'], $CHAPassword, $CHAPchallenge)) {
                        $password = $c['pppoe_password'];
                        $isVoucher = false;
                        $isCHAP = true;
                    } else {
                        // check if voucher
                        if (Password::chap_verify($username, $CHAPassword, $CHAPchallenge)) {
                            $isVoucher = true;
                            $password = $username;
                        } else {
                            // no password is voucher
                            if (Password::chap_verify('', $CHAPassword, $CHAPchallenge)) {
                                $isVoucher = true;
                                $password = $username;
                            } else {
                                show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                            }
                        }
                    }
                }
            } else {
                if (!empty($username) && empty($password)) {
                    // Voucher with empty password
                    $isVoucher = true;
                    $password = $username;
                } else if (empty($username) || empty($password)) {
                    show_radius_result([
                        "control:Auth-Type" => "Reject",
                        "reply:Reply-Message" => 'Authentication failed'
                    ], 401);
                }
            }
            if ((string)$username === (string)$password) {
                $username = Text::alphanumeric($username, "-_.,");
                $d = ORM::for_table('tbl_voucher')->whereRaw("BINARY code = ?", array($username))->find_one();
            } else {
                $d = ORM::for_table('tbl_customers')->whereRaw("BINARY username = ? AND status = 'Active'", array($username))->find_one();
                if ($d) {
                    $storedPw = (string)($d['password'] ?? '');
                    $storedPppoePw = (string)($d['pppoe_password'] ?? '');
                    $pwOk = ($storedPw !== '' && hash_equals($storedPw, (string)$password))
                        || ($storedPppoePw !== '' && hash_equals($storedPppoePw, (string)$password));
                    if (!$pwOk) {
                        unset($d);
                    }
                }
            }
            if ($d) {
                header("HTTP/1.1 204 No Content");
                die();
            } else {
                show_radius_result([
                    "control:Auth-Type" => "Reject",
                    "reply:Reply-Message" => 'Authentication failed'
                ], 401);
            }
            break;
        case 'authorize':
            $username = _req('username');
            $password = _req('password');
            $isVoucher = ((string)$username === (string)$password);
            $CHAPassword = _req('CHAPassword');
            $CHAPchallenge = _req('CHAPchallenge');
            $isCHAP = false;
            if (!empty($CHAPassword)) {
                $inputUsername = $username;
                $c = ORM::for_table('tbl_customers')->select('password')->select('username')->select('pppoe_password')->whereRaw("(BINARY username = ? OR BINARY pppoe_username = ?) AND status = 'Active'", array($username, $username))->find_one();
                if ($c) {
                    if (Password::chap_verify($c['password'], $CHAPassword, $CHAPchallenge)) {
                        $password = $c['password'];
                        $username = $c['username'];
                        $isVoucher = false;
                        $isCHAP = true;
                    } else if (!empty($c['pppoe_password']) && Password::chap_verify($c['pppoe_password'], $CHAPassword, $CHAPchallenge)) {
                        $password = $c['pppoe_password'];
                        $username = $c['username'];
                        $isVoucher = false;
                        $isCHAP = true;
                    } else {
                        // check if voucher
                        if (Password::chap_verify($inputUsername, $CHAPassword, $CHAPchallenge)) {
                            $isVoucher = true;
                            $password = $inputUsername;
                        } else {
                            // no password is voucher
                            if (Password::chap_verify('', $CHAPassword, $CHAPchallenge)) {
                                $isVoucher = true;
                                $password = $inputUsername;
                            } else {
                                show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                            }
                        }
                    }
                }
            } else {
                if (!empty($username) && empty($password)) {
                    // Voucher with empty password
                    $isVoucher = true;
                    $password = $username;
                } else if (empty($username) || empty($password)) {
                    show_radius_result([
                        "control:Auth-Type" => "Reject",
                        "reply:Reply-Message" => 'Authentication failed'
                    ], 401);
                }
            }
            $tur = ORM::for_table('tbl_user_recharges')->whereRaw("BINARY username = ?", array($username))->find_one();
            if (!$tur) {
                // if check if pppoe_username
                $c = ORM::for_table('tbl_customers')->select('username')->select('pppoe_password')->whereRaw("BINARY pppoe_username = ?", array($username))->find_one();
                if ($c) {
                    $username = $c['username'];
                    $tur = ORM::for_table('tbl_user_recharges')->whereRaw("BINARY username = ?", array($username))->find_one();
                }
            }
            if ($tur) {
                // Voucher-shaped credentials (username == password, or empty
                // password) only skip the password check for voucher-only
                // recharges (customer_id = 0, username is the voucher code).
                // For a real customer recharge they must still prove the
                // account password -- otherwise knowing a username would be
                // enough to authenticate with an empty/equal password.
                $isVoucherOnly = $isVoucher && (int)($tur['customer_id'] ?? 0) === 0;
                if (!$isVoucherOnly && !$isCHAP) {
                    $d = ORM::for_table('tbl_customers')->select('password')->select('pppoe_password')->whereRaw("BINARY username = ? AND status = 'Active'", array($username))->find_one();
                    if (!$d) {
                        $d = ORM::for_table('tbl_customers')->select('password')->select('pppoe_password')->whereRaw("BINARY pppoe_username = ? AND status = 'Active'", array($username))->find_one();
                    }
                    $storedPw = $d ? (string)($d['password'] ?? '') : '';
                    $storedPppoePw = $d ? (string)($d['pppoe_password'] ?? '') : '';
                    $pwOk = ($storedPw !== '' && hash_equals($storedPw, (string)$password))
                        || ($storedPppoePw !== '' && hash_equals($storedPppoePw, (string)$password));
                    if (!$pwOk) {
                        show_radius_result(['control:Auth-Type' => 'Reject', 'reply:Reply-Message' => 'Authentication failed'], 401);
                    }
                }
                process_radiust_rest($tur, $code);
            } else {
                if ($isVoucher) {
                    $username = Text::alphanumeric($username, "-_.,");
                    $v = ORM::for_table('tbl_voucher')->whereRaw("BINARY code = ? AND routers = 'radius'", array($username))->find_one();
                    if ($v) {
                        if ($v['status'] == 0) {
                            if (Package::rechargeUser(0, $v['routers'], $v['id_plan'], "Voucher", $username)) {
                                $v->status = "1";
                                $v->used_date = date('Y-m-d H:i:s');
                                $v->save();
                                $tur = ORM::for_table('tbl_user_recharges')->whereRaw("BINARY username = ?", array($username))->find_one();
                                if ($tur) {
                                    process_radiust_rest($tur, $code);
                                } else {
                                    show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                                }
                            } else {
                                show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                            }
                        } else {
                            show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                        }
                    } else {
                        show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                    }
                } else {
                    show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
                }
            }
            break;
        case 'accounting':
            $username = _req('username');
            if (empty($username)) {
                show_radius_result([
                    "control:Auth-Type" => "Reject",
                    "reply:Reply-Message" => 'Authentication failed'
                ], 200);
                die();
            }
            header("HTTP/1.1 200 ok");
            $d = ORM::for_table('rad_acct')
                ->whereRaw("BINARY username = ? AND macaddr = ? AND nasid = ?", array($username, _post('macAddr'), _post('nasid')))
                ->findOne();
            if (!$d) {
                $d = ORM::for_table('rad_acct')->create();
            }
            $acctOutputOctets = _post('acctOutputOctets', 0);
            $acctInputOctets = _post('acctInputOctets', 0);
            if ($acctOutputOctets !== false && $acctInputOctets !== false) {
                $d->acctOutputOctets += intval($acctOutputOctets);
                $d->acctInputOctets += intval($acctInputOctets);
            } else {
                $d->acctOutputOctets = 0;
                $d->acctInputOctets = 0;
            }
            $d->acctsessionid = _post('acctSessionId');
            $d->username = $username;
            $d->realm = _post('realm');
            $d->nasipaddress = _post('nasIpAddress');
            $d->acctsessiontime = intval(_post('acctSessionTime'));
            $d->nasid = _post('nasid');
            $d->nasportid = _post('nasPortId');
            $d->nasporttype = _post('nasPortType');
            $d->framedipaddress = _post('framedIPAddress');
            if (in_array(_post('acctStatusType'), ['Start', 'Stop'])) {
                $d->acctstatustype = _post('acctStatusType');
            }
            $d->macaddr = _post('macAddr');
            $d->dateAdded = date('Y-m-d H:i:s');
            // pastikan data akunting yang disimpan memang customer aktif phpnuxbill
             $tur = ORM::for_table('tbl_user_recharges')->whereRaw("BINARY username = ? AND `status` = 'on' AND (`routers` = 'radius' OR `routers` = 'Radius')", array($username))->find_one();
            if (!$tur) {
                // check if pppoe_username
                $c = ORM::for_table('tbl_customers')->select('username')->whereRaw("BINARY pppoe_username = ?", array($username))->find_one();
                if ($c) {
                    $username = $c['username'];
                    $tur = ORM::for_table('tbl_user_recharges')->whereRaw("BINARY username = ?", array($username))->find_one();
                }
            }
            if ($tur) {
                $d->save();
                if (_post('acctStatusType') == 'Start') {
                    $plan = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
                    if ($plan['limit_type'] == "Data_Limit" || $plan['limit_type'] == "Both_Limit") {
                        $totalUsage = $d['acctOutputOctets'] + $d['acctInputOctets'];
                        $attrs['reply:Mikrotik-Total-Limit'] = Text::convertDataUnit($plan['data_limit'], $plan['data_unit']) - $totalUsage;
                        if ($attrs['reply:Mikrotik-Total-Limit'] < 0) {
                            $attrs['reply:Mikrotik-Total-Limit'] = 0;
                            show_radius_result(["control:Auth-Type" => "Reject", 'Reply-Message' => 'Authentication failed'], 401);
                        }
                    }
                }
                process_radiust_rest($tur, 200);
            }
            show_radius_result([
                "control:Auth-Type" => "Accept",
                "reply:Reply-Message" => 'Saved'
            ], 200);
            break;
    }
    die();
} catch (Throwable $e) {
    Message::sendTelegram(
        "Sistem Error.\n" .
            $e->getMessage() . "\n" .
            $e->getTraceAsString()
    );
    show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
} catch (Exception $e) {
    Message::sendTelegram(
        "Sistem Error.\n" .
            $e->getMessage() . "\n" .
            $e->getTraceAsString()
    );
    show_radius_result(['Reply-Message' => 'Authentication failed'], 401);
}
show_radius_result(['Reply-Message' => 'Authentication failed'], 401);

function process_radiust_rest($tur, $code)
{
    global $config;
    $plan = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
    $bw = ORM::for_table("tbl_bandwidth")->find_one($plan['id_bw']);
    // Count User Onlines
    $USRon = ORM::for_table('rad_acct')
        ->whereRaw("BINARY username = ? AND acctStatusType = 'Start'", array($tur['username']))
        ->find_array();

    // get all the IP
    $ips = array_column($USRon, 'framedipaddress');

    // Check if user reached shared_users limit, Hotspot only, and current IP is not already active
    if ($plan['type'] == 'Hotspot' && count($USRon) >= (int)$plan['shared_users'] && !in_array(_post('framedIPAddress'), $ips, true)) {
        if ((int)$plan['shared_users'] == 1) {
            show_radius_result(["control:Auth-Type" => "Reject", 'Reply-Message' => 'Authentication failed'], 401);
        } else {
            show_radius_result(["control:Auth-Type" => "Reject", 'Reply-Message' => 'Authentication failed'], 401);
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
  // --- Kode pengecekan masa aktif ---
    if ($timeexp < time()) {
        show_radius_result([
            "control:Auth-Type" => "Reject",
            "reply:Reply-Message" => "Authentication failed"
        ], 401);
        exit;
    }
    // --- AKHIR KODE TAMBAHAN ---


    $attrs['reply:Reply-Message'] = 'success';
    $attrs['Simultaneous-Use'] = $plan['shared_users'];
    $attrs['reply:Mikrotik-Wireless-Comment'] = $plan['name_plan'] . ' | ' . $tur['expiration'] . ' ' . $tur['time'];

    $attrs['reply:Ascend-Data-Rate'] = str_replace('M', '000000', str_replace('K', '000', $rates[1]));
    $attrs['reply:Ascend-Xmit-Rate'] = str_replace('M', '000000', str_replace('K', '000', $rates[0]));
    $attrs['reply:Mikrotik-Rate-Limit'] = $ratos;
    $attrs['reply:WISPr-Bandwidth-Max-Up'] = str_replace('M', '000000', str_replace('K', '000', $rates[0]));
    $attrs['reply:WISPr-Bandwidth-Max-Down'] = str_replace('M', '000000', str_replace('K', '000', $rates[1]));
    $attrs['reply:expiration'] = date('d M Y H:i:s', $timeexp);
    $attrs['reply:WISPr-Session-Terminate-Time'] = date('Y-m-d', $timeexp) . 'T' . date('H:i:sP', $timeexp);

    if ($plan['type'] == 'PPPOE') {
        $attrs['reply:Framed-Pool'] = $plan['pool'];
    }

    if ($plan['typebp'] == "Limited") {
        if ($plan['limit_type'] == "Data_Limit" || $plan['limit_type'] == "Both_Limit") {
            $raddact = ORM::for_table('rad_acct')->whereRaw("BINARY username = ?", array($tur['username']))->where('acctstatustype', 'Start')->find_one();
            $totalUsage = intval($raddact['acctOutputOctets']) + intval($raddact['acctInputOctets']);
            $attrs['reply:Mikrotik-Total-Limit'] = Text::convertDataUnit($plan['data_limit'], $plan['data_unit']) - $totalUsage;
            if ($attrs['reply:Mikrotik-Total-Limit'] < 0) {
                $attrs['reply:Mikrotik-Total-Limit'] = 0;
                show_radius_result(["control:Auth-Type" => "Accept", 'Reply-Message' => 'Authentication failed'], 401);
            }
        }
        if ($plan['limit_type'] == "Time_Limit") {
            if ($plan['time_unit'] == 'Hrs')
                $timelimit = $plan['time_limit'] * 60 * 60;
            else
                $timelimit = $plan['time_limit'] * 60;
            $attrs['reply:Max-All-Session'] = $timelimit;
            $attrs['reply:Expire-After'] = $timelimit;
        } else if ($plan['limit_type'] == "Data_Limit") {
            if ($plan['data_unit'] == 'GB')
                $datalimit = $plan['data_limit'] . "000000000";
            else
                $datalimit = $plan['data_limit'] . "000000";
            $attrs['reply:Max-Data'] = $datalimit;
            $attrs['reply:Mikrotik-Recv-Limit-Gigawords'] = $datalimit;
            $attrs['reply:Mikrotik-Xmit-Limit-Gigawords'] = $datalimit;
        } else if ($plan['limit_type'] == "Both_Limit") {
            if ($plan['time_unit'] == 'Hrs')
                $timelimit = $plan['time_limit'] * 60 * 60;
            else
                $timelimit = $plan['time_limit'] * 60;
            if ($plan['data_unit'] == 'GB')
                $datalimit = $plan['data_limit'] . "000000000";
            else
                $datalimit = $plan['data_limit'] . "000000";
            $attrs['reply:Max-All-Session'] = $timelimit;
            $attrs['reply:Max-Data'] = $datalimit;
            $attrs['reply:Mikrotik-Recv-Limit-Gigawords'] = $datalimit;
            $attrs['reply:Mikrotik-Xmit-Limit-Gigawords'] = $datalimit;
        }
    }
    $result = array_merge([
        "control:Auth-Type" => "Accept",
        "reply" =>  ["Reply-Message" => ['value' => 'success']]
    ], $attrs);
    show_radius_result($result, $code);
}

function show_radius_result($array, $code = 200)
{
    if ($code == 401) {
        header("HTTP/1.1 401 Unauthorized");
    } else if ($code == 200) {
        header("HTTP/1.1 200 OK");
    } else if ($code == 204) {
        header("HTTP/1.1 204 No Content");
        die();
    }
    die(json_encode($array));
}
