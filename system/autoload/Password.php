<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

class Password
{

    public static function _crypt($password)
    {
        return password_hash((string) $password, PASSWORD_DEFAULT);
    }

    public static function _verify($user_input, $hashed_password)
    {
        $hashed_password = (string) $hashed_password;
        if ($hashed_password === '') {
            return false;
        }
        if (password_verify((string) $user_input, $hashed_password)) {
            return true;
        }
        // Legacy unsalted SHA-1 hashes are still accepted until they are upgraded.
        if (preg_match('/^[0-9a-f]{40}$/i', $hashed_password)) {
            return hash_equals(strtolower($hashed_password), sha1((string) $user_input));
        }
        return false;
    }

    /**
     * True when the stored hash should be replaced with a modern hash after a successful login.
     */
    public static function needsRehash($hashed_password)
    {
        $hashed_password = (string) $hashed_password;
        if ($hashed_password === '' || preg_match('/^[0-9a-f]{40}$/i', $hashed_password)) {
            return true;
        }
        return password_needs_rehash($hashed_password, PASSWORD_DEFAULT);
    }

    /**
     * Customer passwords are kept as cleartext because the Radius and Mikrotik
     * drivers send them to the NAS, but the comparison must still be constant time.
     */
    public static function _uverify($user_input, $hashed_password)
    {
        return hash_equals((string) $hashed_password, (string) $user_input);
    }
    public static function _gen()
    {
        $pass = substr(str_shuffle(str_repeat('ABCDEFGHIJKLMNPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz@#!123456789', 8)), 0, 8);
        return $pass;
    }

    /**
     * verify CHAP password
     * @param string $realPassword
     * @param string $CHAPassword
     * @param string $CHAPChallenge
     * @return bool
     */
    public static function chap_verify($realPassword, $CHAPassword, $CHAPChallenge){
        $CHAPassword = (string)$CHAPassword;
        $CHAPChallenge = (string)$CHAPChallenge;
        if (strlen($CHAPassword) < 34 || strlen($CHAPChallenge) < 18) {
            return false;
        }
        $chapid = substr($CHAPassword, 0, 2);
        $receivedHash = substr($CHAPassword, 2);
        $challengeHex = substr($CHAPChallenge, 2);
        if (!ctype_xdigit($chapid) || !ctype_xdigit($challengeHex) || !ctype_xdigit($receivedHash)) {
            return false;
        }
        $idBin = hex2bin($chapid);
        $challengeBin = hex2bin($challengeHex);
        if ($idBin === false || $challengeBin === false) {
            return false;
        }
        $response = $chapid . md5($idBin . (string)$realPassword . $challengeBin);
        return hash_equals($response, $CHAPassword);
    }
}
