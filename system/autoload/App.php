<?php
/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/


class App{
    public static function _run(){
        return true;
    }

    public static function getToken(){
        $token = md5(uniqid('', true) . random_bytes(8));
        if (!isset($_SESSION['app_tokens'])) {
            $_SESSION['app_tokens'] = [];
        }
        // prune tokens older than 1 hour
        $now = time();
        foreach ($_SESSION['app_tokens'] as $t => $ts) {
            if ($now - $ts > 3600) {
                unset($_SESSION['app_tokens'][$t]);
            }
        }
        // keep the list bounded
        if (count($_SESSION['app_tokens']) > 100) {
            $_SESSION['app_tokens'] = array_slice($_SESSION['app_tokens'], -80, null, true);
        }
        $_SESSION['app_tokens'][$token] = $now;
        return $token;
    }

    /**
     * Validate that a token was actually issued by getToken() and not yet consumed.
     * setToken($token, ...) marks a token as consumed, so replayed links are rejected.
     */
    public static function checkToken($token){
        if (empty($token) || !isset($_SESSION['app_tokens'][$token])) {
            return false;
        }
        return empty($_SESSION[$token]);
    }

    public static function setToken($token, $value){
        $_SESSION[$token] = $value;
    }

    public static function getTokenValue($key){
        if(empty($key)){
            return "";
        }
        if(isset($_SESSION[$key])){
            return $_SESSION[$key];
        }else{
            return "";
        }
    }

    public static function getVoucher(){
        return md5(microtime());
    }

    /**
     * Marks an action guarded by a one-time link or form value as done. Kept apart from setToken()'s marks (its own list in the
     * session), so clearVoucher() can only ever take back a mark of this kind: never a token setToken() consumed, which checkToken()
     * must keep refusing.
     */
    public static function setVoucher($token, $value){
        if (!isset($_SESSION['app_voucher_marks']) || !is_array($_SESSION['app_voucher_marks'])) {
            $_SESSION['app_voucher_marks'] = [];
        }
        unset($_SESSION['app_voucher_marks'][(string) $token]);
        $_SESSION['app_voucher_marks'][(string) $token] = $value;
        // Bounded, but only marks whose link can no longer be used are let go (oldest first): one made for a token getToken() no
        // longer holds (it keeps one an hour). Such a link is refused before its mark is looked at (plan/extend wants a token this
        // session still holds, plan/deposit checkToken() and its consumed token), so dropping the mark lets nothing run twice. A mark
        // whose token is still live is kept, so a link done minutes ago is never done again because many others were done since.
        if (count($_SESSION['app_voucher_marks']) > 200) {
            $issued = (isset($_SESSION['app_tokens']) && is_array($_SESSION['app_tokens'])) ? $_SESSION['app_tokens'] : [];
            foreach (array_keys($_SESSION['app_voucher_marks']) as $k) {
                if (count($_SESSION['app_voucher_marks']) <= 150) {
                    break;
                }
                // the token is the first 32 characters (plan/extend adds "_" and the row it was for)
                if (!isset($issued[substr((string) $k, 0, 32)])) {
                    unset($_SESSION['app_voucher_marks'][$k]);
                }
            }
            // no hard limit past this: dropping a mark whose token is still live would let its link run again. What is left is bounded
            // anyway: getToken() keeps at most 100 live tokens, each with one mark per row of the page it was given out on
        }
    }

    /** Takes back a setVoucher() mark (the action it guarded failed), so the same link can be used again */
    public static function clearVoucher($token){
        // only setVoucher()'s own list is touched: a request value never unsets other session state or a consumed token
        if (is_string($token) && $token !== '' && isset($_SESSION['app_voucher_marks']) && is_array($_SESSION['app_voucher_marks'])) {
            unset($_SESSION['app_voucher_marks'][$token]);
        }
    }

    public static function getVoucherValue($key){
        if(empty($key) || !is_scalar($key)){
            return "";
        }
        $key = (string) $key;
        if (isset($_SESSION['app_voucher_marks'][$key])) {
            return $_SESSION['app_voucher_marks'][$key];
        }
        // A mark made before the marks had their own list: setVoucher() wrote it straight to $_SESSION[$token]. Still read, so a
        // form or link done just before the upgrade is not done again in the same session. Only for a key of the shape setVoucher()
        // was given (a 32-character token, or plan/extend's token + "_" + 12 characters), so a request value never reads other
        // session state, and only a plain value (setToken()'s marks of a voucher batch are arrays). A token setToken() consumed for
        // another form reads as done here too: that only ever refuses a second action, never allows one.
        if (preg_match('/^[0-9a-f]{32}(_[0-9a-f]{12})?$/', $key) && isset($_SESSION[$key]) && is_scalar($_SESSION[$key])) {
            return $_SESSION[$key];
        }
        return "";
    }

}
