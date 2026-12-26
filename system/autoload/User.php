<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/


class User
{
    public static function getID()
    {
        global $db_pass;
        if (isset($_SESSION['uid']) && !empty($_SESSION['uid'])) {
            if (self::sessionStillValid($_SESSION['uid'])) {
                return $_SESSION['uid'];
            }
            // the account is gone, or its password was changed or reset after this session began
            unset($_SESSION['uid'], $_SESSION['uid_pv'], $_SESSION['uid_pv_id']);
            self::removeCookie();
            return 0;
        } else if (isset($_COOKIE['uid'])) {
            // id.time.sha1
            $tmp = explode('.', (string) $_COOKIE['uid']);
            if (count($tmp) === 3 && ctype_digit($tmp[0]) && ctype_digit($tmp[1]) && hash_equals(self::sign($tmp[0], $tmp[1]), $tmp[2])) {
                if (time() - (int) $tmp[1] < 86400 * 30 && !self::cookieRevoked($tmp[0], (int) $tmp[1])) {
                    unset($_SESSION['uid_pv'], $_SESSION['uid_pv_id']); // a session opened from a cookie starts its own fingerprint
                    $_SESSION['uid'] = $tmp[0];
                    return $tmp[0];
                }
            }
        }
        return 0;
    }

    /**
     * Is this session still good? A session remembers a fingerprint of the password it was opened with (set the first time it is
     * checked), so a password change or reset ends it everywhere. One small query per request, kept for the rest of the request.
     */
    private static function sessionStillValid($uid)
    {
        static $checked = [];
        if (isset($checked[$uid])) {
            return $checked[$uid];
        }
        $row = ORM::for_table('tbl_customers')->select('password')->find_one($uid);
        if (!$row) {
            return $checked[$uid] = false;
        }
        $fp = Password::fingerprint($row['password']);
        // The fingerprint belongs to one customer. A session that has none yet starts one now. A session that names another customer than
        // the one its fingerprint was made for (an admin signing in as a customer) starts again. A fingerprint with no customer
        // recorded (an older session) is still compared, never refreshed: otherwise a password change would renew it.
        $have = (string) ($_SESSION['uid_pv'] ?? '');
        $haveId = (string) ($_SESSION['uid_pv_id'] ?? '');
        if ($have === '' || ($haveId !== '' && $haveId !== (string) $uid)) {
            $_SESSION['uid_pv'] = $fp;
            $_SESSION['uid_pv_id'] = $uid;
            return $checked[$uid] = true;
        }
        if (!hash_equals($have, $fp)) {
            return $checked[$uid] = false;
        }
        $_SESSION['uid_pv_id'] = $uid;
        return $checked[$uid] = true;
    }

    private static function revokeFile($uid)
    {
        global $db_pass;
        return Extensions::privateDir('revoked') . DIRECTORY_SEPARATOR . hash_hmac('sha256', 'uid|' . (int) $uid, (string) $db_pass) . '.txt';
    }

    /** Make every remember-me cookie issued before now stop working for this customer (logout, password change or reset). */
    public static function revokeCookies($uid)
    {
        @file_put_contents(self::revokeFile($uid), (string) time(), LOCK_EX);
        // forget revocations now and then, once older than the longest token they can cancel: an API token (90 days, system/api.php)
        // outlives a cookie (30 days), and one whose revocation was forgotten would work again
        if (random_int(1, 100) === 1) {
            foreach (glob(dirname(self::revokeFile(0)) . DIRECTORY_SEPARATOR . '*.txt') ?: [] as $f) {
                if (time() - (int) @filemtime($f) > 86400 * 100) {
                    @unlink($f);
                }
            }
        }
    }

    public static function cookieRevoked($uid, $issuedAt)
    {
        $f = self::revokeFile($uid);
        return is_file($f) && $issuedAt <= (int) @file_get_contents($f);
    }

    public static function getTawkToHash($email)
    {
        global $config;
        if (!empty($config['tawkto_api_key']) && !empty($email)) {
            return hash_hmac('sha256', $email, $config['tawkto_api_key']);
        }
        return '';
    }

    public static function getBills($id = 0)
    {
        if (!$id) {
            $id = User::getID();
            if (!$id) {
                return [];
            }
        }
        $addcost = 0;
        $bills = [];
        $attrs = User::getAttributes('Bill', $id);
        foreach ($attrs as $k => $v) {
            // if has : then its an installment
            if (strpos($v, ":") === false) {
                // Not installment
                $bills[$k] = $v;
                $addcost += $v;
            } else {
                // installment
                list($cost, $rem) = explode(":", $v);
                // :0 installment is done
                if (!empty($rem)) {
                    $bills[$k] = $cost;
                    $addcost += $cost;
                }
            }
        }
        return [$bills, $addcost];
    }

    public static function getBillNames($id = 0)
    {
        if (!$id) {
            $id = User::getID();
            if (!$id) {
                return [];
            }
        }
        $bills = [];
        $attrs = User::getAttributes('Bill', $id);
        foreach ($attrs as $k => $v) {
            $bills[] = str_replace(' Bill', '', $k);
        }
        return $bills;
    }

    public static function billsPaid($bills, $id = 0)
    {
        if (!$id) {
            $id = User::getID();
            if (!$id) {
                return [];
            }
        }
        foreach ($bills as $k => $paid) {
            // if has : then its an installment
            $v = User::getAttribute($k, $id);
            if (strpos($v, ":") === false) {
                // Not installment, no need decrement
            } else {
                // installment
                list($cost, $rem) = explode(":", $v);
                // :0 installment is done
                if ($rem != 0 && round((float) $paid, 2) < round((float) $cost, 2)) {
                    // raised after the order was made: what was paid does not cover an installment, so none is taken off
                    _log("Customer #$id paid $paid for the bill '$k', which is $cost now: the installment was not counted, check it", 'Package');
                } elseif ($rem != 0) {
                    User::setAttribute($k, "$cost:" . ($rem - 1), $id);
                }
            }
        }
    }

    public static function setAttribute($name, $value, $id = 0)
    {
        if (!$id) {
            $id = User::getID();
            if (!$id) {
                return '';
            }
        }
        $f = ORM::for_table('tbl_customers_fields')->where('field_name', $name)->where('customer_id', $id)->find_one();
        if (!$f) {
            $f = ORM::for_table('tbl_customers_fields')->create();
            $f->customer_id = $id;
            $f->field_name = $name;
            $f->field_value = $value;
            $f->save();
            $result = $f->id();
            if ($result) {
                return $result;
            }
        } else {
            $f->field_value = $value;
            $f->save();
            return $f['id'];
        }
        return 0;
    }

    public static function getAttribute($name, $id = 0, $default = '')
    {
        if (!$id) {
            $id = User::getID();
            if (!$id) {
                return [];
            }
        }
        $f = ORM::for_table('tbl_customers_fields')->where('field_name', $name)->where('customer_id', $id)->find_one();
        if ($f) {
            return $f['field_value'];
        }
        return $default;
    }

    public static function getAttributes($endWith, $id = 0)
    {
        if (!$id) {
            $id = User::getID();
            if (!$id) {
                return [];
            }
        }
        $attrs = [];
        $f = ORM::for_table('tbl_customers_fields')->where_like('field_name', "%$endWith")->where('customer_id', $id)->find_many();
        if ($f) {
            foreach ($f as $k) {
                $attrs[$k['field_name']] = $k['field_value'];
            }
            return $attrs;
        }
        return [];
    }

    /**
     * The signature of a customer's sign-in token (cookie, link, API token). It is made for customers only: a staff cookie is
     * signed id.time.secret, and a customer's was signed the same way, so a customer could present their own cookie as the
     * staff cookie of the account with the same number. $secret: the API passes its own.
     */
    public static function sign($uid, $time, $secret = null)
    {
        global $db_pass;
        return sha1('customer.' . $uid . '.' . $time . '.' . ($secret === null ? $db_pass : $secret));
    }

    public static function generateToken($uid, $validDays = 30)
    {
        global $db_pass;
        // the time is when the token was made: it lasts 30 days from then, and a sign-out or password change ends it (they end the
        // tokens made before them). $validDays is no longer used: a time set in the future made a token last up to 59 days and
        // outlive every sign-out, and one set in the past would be ended by a sign-out made before it was given
        $time = time();

        return [
            'time' => $time,
            'token' => $uid . '.' . $time . '.' . self::sign($uid, $time)
        ];
    }

    public static function setCookie($uid)
    {
        global $db_pass;
        if (isset($uid)) {
            $token = self::generateToken($uid);
            setcookie('uid', $token['token'], [
                'expires' => time() + 86400 * 30,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            return $token;
        } else {
            return false;
        }
    }

    public static function removeCookie()
    {
        if (isset($_COOKIE['uid'])) {
            setcookie('uid', '', [
                'expires' => time() - 86400,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function _info($id = 0)
    {
        global $config;
        if ($config['maintenance_mode'] == true) {
            if ($config['maintenance_mode_logout'] == true) {
                r2(getUrl('logout'), 'd', '');
            } else {
                displayMaintenanceMessage();
            }
        }
        if (!$id) {
            $id = User::getID();
        }
        $d = ORM::for_table('tbl_customers')->find_one($id);
        if ($d['status'] == 'Banned') {
            _alert(Lang::T('This account status') . ' : ' . Lang::T($d['status']), 'danger', "logout");
        }
        return $d;
    }

    public static function _infoByName($username)
    {
        global $config;
        if ($config['maintenance_mode'] == true) {
            if ($config['maintenance_mode_logout'] == true) {
                r2(getUrl('logout'), 'd', '');
            } else {
                displayMaintenanceMessage();
            }
        }
        $d = ORM::for_table('tbl_customers')->where("username", $username)->find_one();
        if ($d['status'] == 'Banned') {
            _alert(Lang::T('This account status') . ' : ' . Lang::T($d['status']), 'danger', "logout");
        }
        return $d;
    }

    public static function isUserVoucher($kode)
    {
        $regex = '/^GC\d+C.{10}$/';
        return preg_match($regex, $kode);
    }

    public static function _billing($id = 0)
    {
        if (!$id) {
            $id = User::getID();
        }
        $d = ORM::for_table('tbl_user_recharges')
            ->select('tbl_user_recharges.id', 'id')
            ->selects([
                'customer_id',
                'username',
                'plan_id',
                'namebp',
                'recharged_on',
                'recharged_time',
                'expiration',
                'time',
                'status',
                'method',
                'plan_type',
                ['tbl_user_recharges.routers', 'routers'],
                ['tbl_user_recharges.type', 'type'],
                'admin_id',
                'prepaid'
            ])
            ->left_outer_join('tbl_plans', ['tbl_plans.id', '=', 'tbl_user_recharges.plan_id'])
            ->left_outer_join('tbl_bandwidth', ['tbl_bandwidth.id', '=', 'tbl_plans.id_bw'])
            ->select('tbl_bandwidth.name_bw', 'name_bw')
            ->select('tbl_plans.price', 'price')
            ->where('customer_id', $id)
            ->find_many();
        return $d;
    }

    public static function setFormCustomField($uid = 0)
    {
        global $UPLOAD_PATH;
        $fieldPath = $UPLOAD_PATH . DIRECTORY_SEPARATOR . "customer_field.json";
        if (!file_exists($fieldPath)) {
            return '';
        }
        $fields = json_decode(file_get_contents($fieldPath), true);
        foreach ($fields as $field) {
            if (!empty(_post($field['name']))) {
                self::setAttribute($field['name'], _post($field['name']), $uid);
            }
        }
    }

    public static function getFormCustomField($ui, $register = false, $uid = 0)
    {
        global $UPLOAD_PATH;
        $fieldPath = $UPLOAD_PATH . DIRECTORY_SEPARATOR . "customer_field.json";
        if (!file_exists($fieldPath)) {
            return '';
        }
        $fields = json_decode(file_get_contents($fieldPath), true);
        $attrs = [];
        if (!$register) {
            $attrs = self::getAttributes('', $uid);
            $ui->assign('attrs', $attrs);
        }
        $html = '';
        $ui->assign('register', $register);
        foreach ($fields as $field) {
            if ($register) {
                if ($field['register']) {
                    $ui->assign('field', $field);
                    $html .= $ui->fetch('customer/custom_field.tpl');
                }
            } else {
                $ui->assign('field', $field);
                $html .= $ui->fetch('customer/custom_field.tpl');
            }
        }
        return $html;
    }
    public static function find($id)
    {
        return ORM::for_table('tbl_customers')->find_one($id);
    }
}


