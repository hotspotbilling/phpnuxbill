<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * This File is for API Access
 **/


if ($_SERVER['REQUEST_METHOD'] === "OPTIONS" || $_SERVER['REQUEST_METHOD'] === "HEAD") {
    header('Access-Control-Allow-Origin: *');
    header("Access-Control-Allow-Headers: Origin, X-Requested-With, Content-Type, Accept, Access-Control-Request-Method, Access-Control-Request-Headers, Authorization");
    header("HTTP/1.1 200 OK");
    die();
}

$isApi = true;

include "../init.php";

// Dummy Class
$ui = new class($key)
{
    var $assign = [];
    function display($key)
    {
        global $req;
        showResult(true, $req, $this->getAll());
    }
    function assign($key, $value)
    {
        $this->assign[$key] = $value;
    }
    function get($key)
    {
        if (isset($this->assign[$key])) {
            return $this->assign[$key];
        }
        return '';
    }
    function getTemplateVars($key)
    {
        if (isset($this->assign[$key])) {
            return $this->assign[$key];
        }
        return '';
    }
    function getAll()
    {

        $result = [];
        foreach ($this->assign as $key => $value) {
            if($value instanceof ORM){
                $result[$key] = $value->as_array();
            }else if($value instanceof IdiormResultSet){
                $count = count($value);
                for($n=0;$n<$count;$n++){
                    foreach ($value[$n] as $k=>$v) {
                        $result[$key][$n][$k] = $v;
                    }
                }
            }else{
                $result[$key] = $value;
            }
        }
        return $result;
    }

    function fetch()
    {
        return "";
    }
};

$req = _get('r');
# a/c.id.time.md5
# md5(a/c.id.time.$api_secret)
$token = _req('token');
$routes = explode('/', $req);
$handler = $routes[0];

if (!empty($token)) {
    $apiKey = (string) ($config['api_key'] ?? '');
    if ($apiKey !== '' && hash_equals($apiKey, (string) $token)) {
        // the API key acts as the first SuperAdmin (else the first Admin)
        $admin = ORM::for_table('tbl_users')->where('user_type', 'SuperAdmin')->order_by_asc('id')->find_one();
        if (empty($admin)) {
            $admin = ORM::for_table('tbl_users')->where('user_type', 'Admin')->order_by_asc('id')->find_one();
            if (empty($admin)) {
                showResult(false, Lang::T("Token is invalid"));
            }
        }
    } else {
        # validate token: type.id.time.signature
        $tokenParts = explode('.', (string) $token);
        if (count($tokenParts) !== 4) {
            showResult(false, Lang::T("Token is invalid"));
        }
        list($tipe, $uid, $time, $sha1) = $tokenParts;
        if (!ctype_digit((string) $uid) || !ctype_digit((string) $time)) {
            showResult(false, Lang::T("Token is invalid"));
        }
        if ($tipe !== 'a' && $tipe !== 'c') {
            showResult(false, Lang::T("Unknown Token"), [], ['login' => true]);
        }
        // staff and customer tokens are signed apart (Admin::sign, User::sign): the one cannot be passed off as the other, and a token
        // from before they were (signed the same for both) is neither
        $expected = $tipe === 'c' ? User::sign($uid, $time, $api_secret) : Admin::sign($uid, $time, $api_secret);
        if (!hash_equals($expected, trim($sha1))) {
            showResult(false, Lang::T("Token is invalid"));
        }

        // a token lasts 3 months from its issue time. One with time 0 (made outside the app) would never end and could never be
        // signed out, so it is refused: the API key is the lasting credential
        if ((int) $time === 0 || time() - (int) $time > 7776000) {
            showResult(false, Lang::T("Token Expired"), [], ['login' => true]);
        }

        // a token from before a password change, a reset or a logout is no longer good, a staff one or a customer one
        $revoked = $tipe == 'a' ? Admin::cookieRevoked($uid, (int) $time) : User::cookieRevoked($uid, (int) $time);
        if ($revoked) {
            showResult(false, Lang::T("Token is invalid"), [], ['login' => true]);
        }

        if ($tipe == 'a') {
            $_SESSION['aid'] = $uid;
            $_SESSION['aid_tok'] = $uid . '.' . $time . '.' . Admin::sign($uid, $time); // the session is for this verified token
            $admin = Admin::_info();
        } else if ($tipe == 'c') {
            $_SESSION['uid'] = $uid;
            $apiCustomer = ORM::for_table('tbl_customers')->select('password')->find_one($uid);
            if ($apiCustomer) { // this session is for this customer
                $_SESSION['uid_pv'] = Password::fingerprint($apiCustomer['password']);
                $_SESSION['uid_pv_id'] = $uid;
            }
        } else {
            showResult(false, Lang::T("Unknown Token"), [], ['login' => true]);
        }
    }

    if (!isset($handler) || empty($handler)) {
        showResult(true, Lang::T("Token is valid"));
    }


    if ($handler == 'isValid') {
        showResult(true, Lang::T("Token is valid"));
    }

    if ($handler == 'me') {
        $admin = Admin::_info();
        if (!empty($admin['id'])) {
            showResult(true, "", $admin);
        } else {
            showResult(false, Lang::T("Token is invalid"));
        }
    }
}else{
    unset($_COOKIE);
    unset($_SESSION);
}

try {
    // a controller name only (letters, digits, _ and -): a backslash would climb out of the folder on Windows, where it is a separator
    $sys_render = preg_match('/^[A-Za-z0-9_-]+$/', (string) $handler) ? File::pathFixer($root_path . 'system/controllers/' . $handler . '.php') : '';
    if ($sys_render !== '' && file_exists($sys_render)) {
        include($sys_render);
        showResult(true, $req, $ui->getAll());
    } else {
        showResult(false, Lang::T('Command not found'));
    }
} catch (Exception $e) {
    showResult(false, $e->getMessage());
}
