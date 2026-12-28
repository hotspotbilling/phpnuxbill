<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/


header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Expires: Tue, 01 Jan 2000 00:00:00 GMT");
header("Pragma: no-cache");

// Check if the user is logged in
if ((empty($_SESSION['uid']) || !isset($_SESSION['uid'])) && (empty($_SESSION['aid']) || !isset($_SESSION['aid']))) {
    _alert(Lang::T('You are not logged in'), 'warning', "login");
}

run_hook('customer_logout'); #HOOK
if (!empty($_SESSION['uid'])) {
    User::revokeCookies($_SESSION['uid']); // a copied remember-me cookie must not outlive the logout
}
if (session_status() == PHP_SESSION_NONE) session_start();
if (!empty($_SESSION['aid']) && !empty($_COOKIE['aid'])) {
    Admin::revokeToken((string) $_COOKIE['aid']); // a copied staff cookie must not outlive the logout either
}
Admin::removeCookie();
User::removeCookie();
session_destroy();
_alert(Lang::T('Logout Successful'), 'warning', "login");
