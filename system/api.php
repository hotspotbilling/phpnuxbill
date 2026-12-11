<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * This File is for API Access
 **/


$isApi = true;

include "../init.php";

// CORS: only the origins listed in $config['api_cors_origins'] receive
// cross-origin headers. The default (empty) sends none at all.
$api_cors_allowed = [];
foreach (explode(',', (string) ($config['api_cors_origins'] ?? '')) as $api_cors_origin) {
    $api_cors_origin = rtrim(trim($api_cors_origin), '/');
    if ($api_cors_origin !== '') {
        $api_cors_allowed[] = $api_cors_origin;
    }
}
$api_cors_request = rtrim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
if ($api_cors_request !== '' && in_array($api_cors_request, $api_cors_allowed, true)) {
    header('Access-Control-Allow-Origin: ' . $api_cors_request);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Origin, X-Requested-With, Content-Type, Accept, Authorization');
    header('Access-Control-Max-Age: 600');
}

if ($_SERVER['REQUEST_METHOD'] === "OPTIONS" || $_SERVER['REQUEST_METHOD'] === "HEAD") {
    header("HTTP/1.1 200 OK");
    die();
}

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
    if (!empty($config['api_key']) && hash_equals((string) $config['api_key'], (string) $token)) {
        $admin = ORM::for_table('tbl_users')->where('user_type', 'SuperAdmin')->find_one();
        if (empty($admin)) {
            $admin = ORM::for_table('tbl_users')->where('user_type', 'Admin')->find_one();
            if (empty($admin)) {
                showResult(false, Lang::T("Token is invalid"));
            }
        }
    } else {
        # validate token
        $parts = explode('.', (string) $token);
        if (count($parts) !== 4 || !ctype_digit($parts[1]) || !ctype_digit($parts[2]) || (int) $parts[2] > time() + 300) {
            showResult(false, Lang::T("Token is invalid"));
        }
        list($tipe, $uid, $time, $sha1) = $parts;
        $expected = $tipe === 'a' ? Admin::signApiToken($uid, $time) : sha1($uid . '.' . $time . '.' . $api_secret);
        if ($expected === '' || !hash_equals($expected, $sha1)) {
            showResult(false, Lang::T("Token is invalid"));
        }

        #cek token expiration
        // 3 bulan
        if ($time != 0 && time() - $time > 7776000) {
            showResult(false, Lang::T("Token Expired"), [], ['login' => true]);
        }

        if ($tipe == 'a') {
            $_SESSION['aid'] = $uid;
            $admin = Admin::_info($uid);
        } else if ($tipe == 'c') {
            $_SESSION['uid'] = $uid;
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
    $sys_render = File::pathFixer($root_path . 'system/controllers/' . $handler . '.php');
    if (file_exists($sys_render)) {
        include($sys_render);
        showResult(true, $req, $ui->getAll());
    } else {
        showResult(false, Lang::T('Command not found'));
    }
} catch (Exception $e) {
    showResult(false, $e->getMessage());
}
