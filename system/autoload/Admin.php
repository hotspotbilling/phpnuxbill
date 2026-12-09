<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/


class Admin
{

    public static function getID()
    {
        global $db_pass, $config, $isApi;

        $enable_session_timeout = $config['enable_session_timeout'] == 1;
        $session_timeout_duration = $config['session_timeout_duration'] ? intval($config['session_timeout_duration'] * 60) : intval(60 * 60); // Convert minutes to seconds
        if ($isApi) {
            $enable_session_timeout = false;
        }
        if ($enable_session_timeout && !empty($_SESSION['aid']) && !empty($_SESSION['aid_expiration'])) {
            if ($_SESSION['aid_expiration'] > time()) {
                $isValid = self::sessionSigned($_SESSION['aid']) && self::validateToken($_SESSION['aid'], $_COOKIE['aid'] ?? '') && !self::revoked($_SESSION['aid']);
                if (!$isValid) {
                    self::dropSession();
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
            $isValid = self::sessionSigned($_SESSION['aid']) && self::validateToken($_SESSION['aid'], $_COOKIE['aid'] ?? '') && !self::revoked($_SESSION['aid']);
            if (!$isValid) {
                self::dropSession();
                self::removeCookie();
                _alert(Lang::T('Token has expired. Please log in again.'), 'danger', "admin");
                return 0;
            }
            return $_SESSION['aid'];
        }
        // Check if the cookie is set and valid
        elseif (isset($_COOKIE['aid'])) {
            $tmp = explode('.', (string) $_COOKIE['aid']);
            if (count($tmp) === 3 && ctype_digit($tmp[0]) && ctype_digit($tmp[1]) && hash_equals(self::sign($tmp[0], $tmp[1]), $tmp[2])) {
                // Validate the token in the cookie
                $isValid = self::validateToken($tmp[0], $_COOKIE['aid']);
                if ($isApi) {
                    // For now API need to always return true, next need to add revoke token API
                    $isValid = true;
                }
                if (!empty($_COOKIE['aid']) && !$isValid) {
                    self::removeCookie();
                    _alert(Lang::T('Token has expired. Please log in again.'), 'danger', "admin");
                    return 0;
                } else {
                    // a cookie that was signed out, or issued before the password changed, is not accepted again
                    if (time() - $tmp[1] < 86400 * 7 && !self::tokenRevoked((string) $_COOKIE['aid']) && !self::cookieRevoked($tmp[0], (int) $tmp[1])) {
                        $_SESSION['aid'] = $tmp[0];
                        // kept in the session: a later request without the cookie is still checked against a sign-out
                        $_SESSION['aid_at'] = (int) $tmp[1];
                        $_SESSION['aid_tok'] = (string) $_COOKIE['aid'];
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

    /**
     * The signature of a staff sign-in (cookie, API token). Customers' are signed apart (User::sign): both used to be
     * id.time.secret, so a customer's own cookie or token, with the type letter changed, was a valid one for the staff account with
     * the same number. Every sign-in made with the old signature is therefore ended by this change. $secret: the API passes its own.
     */
    public static function sign($aid, $time, $secret = null)
    {
        global $db_pass;
        return sha1('staff.' . $aid . '.' . $time . '.' . ($secret === null ? $db_pass : $secret));
    }

    /**
     * Was this session opened with a staff signature of today's kind? The sign-in it was opened with is kept in it (aid_tok) and
     * has to carry the signature for this account. A session from before staff and customer signatures were told apart has none,
     * and a session a customer opened with their own cookie before then cannot have one: both end here, and sign in again.
     */
    private static function sessionSigned($aid)
    {
        $tok = explode('.', (string) ($_SESSION['aid_tok'] ?? ''));
        return count($tok) === 3 && $tok[0] === (string) $aid && ctype_digit($tok[1]) && hash_equals(self::sign($tok[0], $tok[1]), $tok[2]);
    }

    /** What a staff session holds, forgotten (removeCookie() only does so for a request that sent the cookie) */
    private static function dropSession()
    {
        unset($_SESSION['aid'], $_SESSION['aid_at'], $_SESSION['aid_tok'], $_SESSION['aid_expiration']);
    }

    public static function setCookie($aid)
    {
        global $db_pass, $config;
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
            $_SESSION['aid_at'] = $time; // when this sign-in began: a password change after it ends the session
            $_SESSION['aid_tok'] = $token; // which cookie it is: a logout of that cookie ends it, whether or not a later request sends it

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

    /** How long a staff API token (see api.php: 3 months) stays acceptable, in days */
    const API_TOKEN_DAYS = 90;

    /**
     * Where the revocations are kept: a private folder, each file named by a keyed hash so a file name says nothing about an
     * account or cookie. An account's revocation ('staff') has to outlast the longest token it can still cancel, an API token,
     * plus a margin; a single cookie's ('cookie') only the 7 days a cookie lives, kept a month. The customer side sweeps
     * system/cache/revoked after 31 days, so none of this goes in there.
     */
    private static function revokeFile($name, $kind)
    {
        global $db_pass;
        return Extensions::privateDir($kind === 'staff' ? 'revoked-staff' : 'revoked-cookie') . DIRECTORY_SEPARATOR . hash_hmac('sha256', $name, (string) $db_pass) . '.txt';
    }

    /** Forget revocations that no token can still be affected by, now and then */
    private static function sweepRevocations()
    {
        if (random_int(1, 100) !== 1) {
            return;
        }
        foreach (['staff' => (self::API_TOKEN_DAYS + 10) * 86400, 'cookie' => 31 * 86400] as $kind => $keep) {
            foreach (glob(dirname(self::revokeFile('x', $kind)) . DIRECTORY_SEPARATOR . '*.txt') ?: [] as $f) {
                if (time() - (int) @filemtime($f) > $keep) {
                    @unlink($f);
                }
            }
        }
    }

    /** Record a revocation. False, and said in the log, when it could not be written: the sign-in is then NOT ended. */
    private static function writeRevocation($file, $what)
    {
        if (@file_put_contents($file, (string) time(), LOCK_EX) === false) {
            try {
                _log('Could not record the sign-out of ' . $what . ' (system/cache is not writable?): its old sign-ins stay valid', 'Admin');
            } catch (Throwable $ignored) {
            }
            return false;
        }
        self::sweepRevocations();
        return true;
    }

    /** Make every sign-in of this staff account issued before now stop working (a password change or reset); API tokens too. */
    public static function revokeCookies($aid)
    {
        return self::writeRevocation(self::revokeFile('aid|' . (int) $aid, 'staff'), 'staff account #' . (int) $aid);
    }

    /** Was this account's sign-in, issued at $issuedAt, ended by revokeCookies()? */
    public static function cookieRevoked($aid, $issuedAt)
    {
        $f = self::revokeFile('aid|' . (int) $aid, 'staff');
        return is_file($f) && (int) $issuedAt < (int) @file_get_contents($f);
    }

    /** Sign this one cookie out for good (logout): a copy of it, or of its token, stops working. Other devices stay signed in. */
    public static function revokeToken($cookie)
    {
        if ($cookie === '' || !is_string($cookie)) {
            return false;
        }
        return self::writeRevocation(self::revokeFile('tok|' . $cookie, 'cookie'), 'a staff session');
    }

    public static function tokenRevoked($cookie)
    {
        return $cookie !== '' && is_file(self::revokeFile('tok|' . $cookie, 'cookie'));
    }

    /** Has the sign-in of this session or cookie been ended by a logout or a password change? */
    private static function revoked($aid)
    {
        $cookie = (string) ($_COOKIE['aid'] ?? '');
        $stored = (string) ($_SESSION['aid_tok'] ?? '');
        // (a session from before these were kept has neither: it stays good until it ends, as it did)
        if (self::tokenRevoked($cookie) || ($stored !== '' && self::tokenRevoked($stored))) {
            return true;
        }
        $issued = (int) ($_SESSION['aid_at'] ?? 0);
        if ($issued === 0 && $cookie !== '') {
            $tmp = explode('.', $cookie);
            $issued = (count($tmp) === 3 && $tmp[0] === (string) $aid && ctype_digit($tmp[1])) ? (int) $tmp[1] : 0;
        }
        return $issued > 0 && self::cookieRevoked($aid, $issued);
    }

    public static function upsertToken($aid, $token)
    {
        $query = ORM::for_table('tbl_users')->findOne($aid);
        $query->login_token = sha1($token);
        $query->save();
    }

    public static function validateToken($aid, $cookieToken)
    {
        global $config;
        $query =  ORM::for_table('tbl_users')->select('login_token')->findOne($aid);
        if ($config['single_session'] != 'yes') {
            return true; // For multi-session, any token is valid
        }
        if (empty($query)) {
            return true;
        }
        return $query->login_token === sha1($cookieToken);
    }
}
