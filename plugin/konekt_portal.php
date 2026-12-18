<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Konekt Portal plugin: Piso-WiFi style captive portal frontend backed by
 *  PHPNuxBill voucher recharges. The voucher code itself is the credential
 *  (mirroring the voucher-only flow in radius.php: customer_id = 0,
 *  username = code), so the status/voucher/pause endpoints are registered
 *  as public plugin endpoints and enforce throttling themselves.
 *  Keep the server on a trusted LAN; never expose it to the internet.
 **/

register_plugin_endpoint('konekt_portal_page', false, [], true);
register_plugin_endpoint('konekt_portal_status', false, [], true);
register_plugin_endpoint('konekt_portal_voucher', false, [], true);
register_plugin_endpoint('konekt_portal_pause', false, [], true);
register_menu('Konekt Portal', true, 'konekt_portal_admin', 'NETWORK', 'ph-bold ph-wifi-high');

function konekt_portal_page()
{
    global $ui;
    $ui->display('konekt/index.tpl');
}

function konekt_portal_admin()
{
    global $ui;
    _admin();
    $ui->assign('_title', Lang::T('Konekt Portal'));
    $ui->assign('_system_menu', 'konekt_portal');
    $ui->assign('portal_url', getUrl('plugin/konekt_portal_page'));
    $ui->assign('plans', ORM::for_table('tbl_plans')->where('enabled', 1)->where('type', 'Hotspot')->find_many());
    $ui->assign('routers_count', ORM::for_table('tbl_routers')->where('enabled', 1)->count());
    $ui->assign('vouchers_count', ORM::for_table('tbl_voucher')->where('status', '0')->count());
    $ui->display('konekt/admin.tpl');
}

function konekt_json($data, $code = 200)
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    http_response_code($code);
    echo json_encode($data);
    die();
}

function konekt_validity_seconds($plan)
{
    switch ($plan['validity_unit']) {
        case 'Mins':
            return (int) $plan['validity'] * 60;
        case 'Days':
            return (int) $plan['validity'] * 86400;
        case 'Months':
        case 'Period':
            return (int) $plan['validity'] * 30 * 86400;
        case 'Hrs':
        default:
            return (int) $plan['validity'] * 3600;
    }
}

function konekt_remaining($recharge)
{
    if (!$recharge) {
        return 0;
    }
    $exp = strtotime($recharge['expiration'] . ' ' . $recharge['time']);
    return $exp ? max(0, $exp - time()) : 0;
}

function konekt_recharge_for($username)
{
    if ($username === '' || $username === null) {
        return null;
    }
    return ORM::for_table('tbl_user_recharges')
        ->whereRaw("BINARY username = ?", array($username))
        ->order_by_desc('id')
        ->find_one();
}

function konekt_throttle_file()
{
    return __DIR__ . '/../uploads/konekt-throttle.json';
}

function konekt_throttle_load($fh)
{
    rewind($fh);
    $raw = stream_get_contents($fh);
    $data = $raw ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function konekt_throttle_check($ip)
{
    $file = konekt_throttle_file();
    if (!file_exists($file)) {
        return false;
    }
    $fh = fopen($file, 'r');
    if (!$fh) {
        return false;
    }
    flock($fh, LOCK_SH);
    $data = konekt_throttle_load($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    $row = $data[$ip] ?? null;
    return ($row && (int) $row['reset'] > time() && (int) $row['count'] >= 10);
}

function konekt_throttle_fail($ip)
{
    $fh = fopen(konekt_throttle_file(), 'c+');
    if (!$fh) {
        return;
    }
    flock($fh, LOCK_EX);
    $data = konekt_throttle_load($fh);
    $now = time();
    $row = $data[$ip] ?? ['count' => 0, 'reset' => $now + 600];
    if ((int) $row['reset'] <= $now) {
        $row = ['count' => 0, 'reset' => $now + 600];
    }
    $row['count'] = (int) $row['count'] + 1;
    $data[$ip] = $row;
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
}

function konekt_session_code()
{
    $code = alphanumeric((string) ($_COOKIE['portal_code'] ?? ''), "-_.");
    if ($code !== '') {
        return $code;
    }
    return alphanumeric((string) (_get('code') ?? ''), "-_.");
}

function konekt_status_payload($recharge)
{
    $remaining = konekt_remaining($recharge);
    $paused = !empty($_SESSION['portal_paused'])
        && isset($_SESSION['portal_code'])
        && $recharge
        && (string) $_SESSION['portal_code'] === (string) $recharge['username'];
    if (!$recharge || $remaining <= 0) {
        return ['status' => 'disconnected', 'remainingSeconds' => 0];
    }
    return [
        'status' => $paused ? 'paused' : 'connected',
        'remainingSeconds' => $remaining,
        'username' => $recharge['username'],
        'planName' => $recharge['namebp'],
        'expiresAt' => date('c', strtotime($recharge['expiration'] . ' ' . $recharge['time'])),
    ];
}

function konekt_portal_status()
{
    $plans = ORM::for_table('tbl_plans')
        ->where('enabled', 1)
        ->where('type', 'Hotspot')
        ->find_many();
    $rates = [];
    foreach ($plans as $p) {
        $price = is_numeric($p['price']) ? (float) $p['price'] : 0;
        $rates[] = [
            'planId' => (int) $p['id'],
            'name' => $p['name_plan'],
            'price' => $price,
            'priceLabel' => '₱' . ($price == floor($price) ? (string) (int) $price : rtrim(rtrim(number_format($price, 2, '.', ''), '0'), '.')),
            'durationSeconds' => konekt_validity_seconds($p),
            'durationLabel' => trim($p['validity'] . ' ' . $p['validity_unit']),
        ];
    }
    usort($rates, function ($a, $b) {
        return $a['price'] <=> $b['price'];
    });
    $recharge = konekt_recharge_for(konekt_session_code());
    konekt_json(['ok' => true, 'connected' => $recharge !== null] + konekt_status_payload($recharge) + ['rates' => $rates]);
}

function konekt_portal_voucher()
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        konekt_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (konekt_throttle_check($ip)) {
        konekt_json(['ok' => false, 'error' => 'too_many_attempts', 'message' => 'Too many failed attempts. Please wait a few minutes and try again.'], 429);
    }
    $code = alphanumeric((string) (_post('code') ?? ''), "-_.");
    if ($code === '') {
        konekt_throttle_fail($ip);
        konekt_json(['ok' => false, 'error' => 'invalid_voucher', 'message' => 'Invalid or expired voucher code.'], 401);
    }
    $v = ORM::for_table('tbl_voucher')->whereRaw("BINARY code = ?", array($code))->find_one();
    $plan = $v ? ORM::for_table('tbl_plans')->where('id', $v['id_plan'])->find_one() : null;
    if (!$v || !$plan || !$plan['enabled']) {
        konekt_throttle_fail($ip);
        konekt_json(['ok' => false, 'error' => 'invalid_voucher', 'message' => 'Invalid or expired voucher code.'], 401);
    }
    if ((string) $v['status'] === '0') {
        if (!Package::rechargeUser(0, $v['routers'], $v['id_plan'], "Voucher", $code)) {
            konekt_json(['ok' => false, 'error' => 'redeem_failed', 'message' => 'Failed to activate voucher. Please try again.'], 500);
        }
        $v->status = "1";
        $v->used_date = date('Y-m-d H:i:s');
        $v->save();
    }
    $recharge = konekt_recharge_for($code);
    if (!$recharge || konekt_remaining($recharge) <= 0) {
        konekt_json(['ok' => false, 'error' => 'invalid_voucher', 'message' => 'Invalid or expired voucher code.'], 401);
    }
    setcookie('portal_code', $code, [
        'expires' => time() + 30 * 86400,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_SESSION['portal_code'] = $code;
    $_SESSION['portal_paused'] = false;
    unset($_SESSION['portal_paused_at']);
    if (function_exists('_log')) {
        _log('Portal voucher redeemed ' . $code, 'User', 0);
    }
    $payload = konekt_status_payload($recharge);
    $payload['ok'] = true;
    $payload['plan'] = ['name' => $plan['name_plan'], 'validitySeconds' => konekt_validity_seconds($plan)];
    konekt_json($payload);
}

function konekt_portal_pause()
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        konekt_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    $code = konekt_session_code();
    $recharge = konekt_recharge_for($code);
    if (!$recharge || konekt_remaining($recharge) <= 0) {
        konekt_json(['ok' => false, 'error' => 'no_session', 'message' => 'No active session.'], 401);
    }
    $want = _post('action') === 'pause';
    if ($want && empty($_SESSION['portal_paused'])) {
        $_SESSION['portal_paused'] = true;
        $_SESSION['portal_paused_at'] = time();
    } else if (!$want && !empty($_SESSION['portal_paused'])) {
        $pausedFor = max(0, time() - (int) ($_SESSION['portal_paused_at'] ?? time()));
        if ($pausedFor > 0) {
            $exp = strtotime($recharge['expiration'] . ' ' . $recharge['time']) + $pausedFor;
            $recharge->expiration = date('Y-m-d', $exp);
            $recharge->time = date('H:i:s', $exp);
            $recharge->save();
            $recharge = konekt_recharge_for($code);
        }
        $_SESSION['portal_paused'] = false;
        unset($_SESSION['portal_paused_at']);
    }
    $payload = konekt_status_payload($recharge);
    $payload['ok'] = true;
    konekt_json($payload);
}
