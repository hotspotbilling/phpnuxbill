<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/


class Admin
{

    /**
     * Secret used to sign persistent login cookies. Generated once and stored in
     * tbl_appconfig so it survives restarts and is never derived from the DB password.
     */
    private static function appSecret()
    {
        global $config;
        static $secret = null;
        if ($secret !== null) {
            return $secret;
        }
        if (!empty($config['auth_secret'])) {
            return $secret = (string) $config['auth_secret'];
        }
        try {
            $row = ORM::for_table('tbl_appconfig')->where('setting', 'auth_secret')->order_by_asc('id')->find_one();
            if (!$row) {
                $row = ORM::for_table('tbl_appconfig')->create();
                $row->setting = 'auth_secret';
                $row->value = bin2hex(random_bytes(32));
                $row->save();
                // Re-read so concurrent first logins agree on the same secret.
                $row = ORM::for_table('tbl_appconfig')->where('setting', 'auth_secret')->order_by_asc('id')->find_one();
            }
            $secret = $row ? (string) $row->value : '';
            $config['auth_secret'] = $secret;
        } catch (Throwable $e) {
            error_log('PHPNuxBill could not read or create the auth secret: ' . $e->getMessage());
            $secret = '';
        }
        return $secret;
    }

    private static function sign($aid, $time)
    {
        $secret = self::appSecret();
        if ($secret === '') {
            return '';
        }
        return hash_hmac('sha256', $aid . '.' . $time, $secret);
    }

    private static function checkSignature($aid, $time, $signature)
    {
        $expected = self::sign($aid, $time);
        return $expected !== '' && hash_equals($expected, (string) $signature);
    }

    public static function getID()
    {
        global $config, $isApi;

        $enable_session_timeout = $config['enable_session_timeout'] == 1;
        $session_timeout_duration = $config['session_timeout_duration'] ? intval($config['session_timeout_duration'] * 60) : intval(60 * 60); // Convert minutes to seconds
        if ($isApi) {
            $enable_session_timeout = false;
        }
        if ($enable_session_timeout && !empty($_SESSION['aid']) && !empty($_SESSION['aid_expiration'])) {
            if ($_SESSION['aid_expiration'] > time()) {
                $isValid = self::validateToken($_SESSION['aid'], $_COOKIE['aid'] ?? '');
                if (!$isValid) {
                    self::removeCookie();
                    _alert(Lang::T('Token has expired. Please log in again.'), 'danger', "admin");
                    return 0;
                }
                // extend timeout duration
                $_SESSION['aid_expiration'] = time() + $session_timeout_duration;

                return $_SESSION['aid'];
            } else {
                // Session expired, log out the user
                self::removeCookie();
                _alert(Lang::T('Session has expired. Please log in again.'), 'danger', "admin");
                return 0;
            }
        } else if (!empty($_SESSION['aid'])) {
            $isValid = self::validateToken($_SESSION['aid'], $_COOKIE['aid'] ?? '');
            if (!$isValid) {
                self::removeCookie();
                _alert(Lang::T('Token has expired. Please log in again.'), 'danger', "admin");
                return 0;
            }
            return $_SESSION['aid'];
        }
        // Check if the cookie is set and valid
        elseif (isset($_COOKIE['aid'])) {
            $tmp = explode('.', (string) $_COOKIE['aid']);
            if (
                count($tmp) === 3
                && ctype_digit($tmp[0]) && ctype_digit($tmp[1])
                && (int) $tmp[1] <= time() + 300
                && self::checkSignature($tmp[0], $tmp[1], $tmp[2])
            ) {
                // Validate the token in the cookie
                $isValid = self::validateToken($tmp[0], $_COOKIE['aid']);
                if (!empty($_COOKIE['aid']) && !$isValid) {
                    self::removeCookie();
                    _alert(Lang::T('Token has expired. Please log in again.'), 'danger', "admin");
                    return 0;
                } else {
                    if (time() - $tmp[1] < 86400 * 7) {
                        $_SESSION['aid'] = $tmp[0];
                        if ($enable_session_timeout) {
                            $_SESSION['aid_expiration'] = time() + $session_timeout_duration;
                        }
                        return $tmp[0];
                    }
                }
            }
        }

        return 0;
    }

    public static function setCookie($aid)
    {
        global $config;
        $enable_session_timeout = $config['enable_session_timeout'];
        $session_timeout_duration = intval($config['session_timeout_duration']) * 60; // Convert minutes to seconds

        if (isset($aid)) {
            $time = time();
            $token = $aid . '.' . $time . '.' . self::sign($aid, $time);

            // Detect the current protocol
            $isSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            // Set cookie with security flags
            setcookie('aid', $token, [
                'expires' => time() + 86400 * 7, // 7 days
                'path' => '/',
                'domain' => '',
                'secure' => $isSecure,
                'httponly' => true,
                'samesite' => 'Lax', // or Strict
            ]);

            $_SESSION['aid'] = $aid;

            if ($enable_session_timeout) {
                $_SESSION['aid_expiration'] = $time + $session_timeout_duration;
            }

            self::upsertToken($aid, $token);

            return $token;
        }

        return '';
    }

    public static function removeCookie()
    {
        global $_app_stage;
        if (!empty($_SESSION['aid'])) {
            $account = ORM::for_table('tbl_users')->find_one($_SESSION['aid']);
            if ($account) {
                $account->login_token = '';
                $account->save();
            }
        }
        if (isset($_COOKIE['aid'])) {
            $isSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            setcookie('aid', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'domain' => '',
                'secure' => $isSecure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_destroy();
            session_unset();
            session_start();
            unset($_COOKIE['aid'], $_SESSION['aid']);
        }
    }

    public static function _info($id = 0)
    {
        if (empty($id) && $id == 0) {
            $id = Admin::getID();
        }
        if ($id) {
            return ORM::for_table('tbl_users')->find_one($id);
        } else {
            return null;
        }
    }

    public static function upsertToken($aid, $token)
    {
        $query = ORM::for_table('tbl_users')->findOne($aid);
        $query->login_token = sha1($token);
        $query->save();
    }

    public static function signApiToken($aid, $time)
    {
        $account = ORM::for_table('tbl_users')->find_one($aid);
        if (!$account || empty($account['login_token']) || $account['status'] !== 'Active') {
            return '';
        }
        return hash_hmac('sha256', $aid . '.' . $time . '.' . $account['password'] . '.' . $account['login_token'], self::appSecret());
    }

    public static function validateToken($aid, $cookieToken)
    {
        global $config, $isApi;
        if ($isApi) {
            $parts = explode('.', (string) _req('token'));
            if (count($parts) === 4 && $parts[0] === 'a' && (string) $aid === $parts[1]) {
                $expected = self::signApiToken($aid, $parts[2]);
                return $expected !== '' && hash_equals($expected, $parts[3]);
            }
        }
        $query =  ORM::for_table('tbl_users')->select('login_token')->findOne($aid);
        if ($config['single_session'] != 'yes') {
            return true; // For multi-session, any token is valid
        }
        if (empty($query)) {
            return true;
        }
        return hash_equals((string) $query->login_token, sha1($cookieToken));
    }
}
