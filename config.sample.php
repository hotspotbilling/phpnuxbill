<?php

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || 
             (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";

// Check if HTTP_HOST is set, otherwise use a default value or SERVER_NAME
$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : (isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'localhost');

$baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
define('APP_URL', $protocol . $host . $baseDir);


$_app_stage = 'Live'; # Do not change this

$db_host    = "localhost"; # Database Host
$db_port    = "";   # Database Port. Keep it blank if you are un sure.
$db_user    = "root"; # Database Username
$db_pass    = ""; # Database Password
$db_name    = "phpnuxbill"; # Database Name

// Set to true in config.php to disable plugin/device/payment gateway installation and deletion.
$disable_plugin_installer = false;

// Shared secret required by radius.php (FreeRADIUS REST calls).
// Send it as header "X-Radius-Secret: <secret>" or "Authorization: Bearer <secret>".
// On Live installs radius.php rejects ALL calls when neither this secret nor
// $radius_rest_allowed_ips below is configured.
// $radius_rest_secret = "change-me-long-random-string";
// $radius_rest_allowed_ips = "127.0.0.1,10.0.0.5"; // FreeRADIUS server IPs

// Optional pinned SHA-256 checksum for update.php downloads.
// If unset, the SuperAdmin must supply the checksum in the updater form.
// $update_sha256 = "64 hex characters";

// Optional: fixed secret used to sign admin login cookies.
// Leave unset and one is generated and stored in tbl_appconfig automatically.
// $config['auth_secret'] = "";

// Comma-separated list of origins allowed to call the API from a browser,
// for example "https://admin.example.com,https://billing.example.com".
// Leave empty (default) to send no cross-origin headers at all.
$config['api_cors_origins'] = "";

// TTL (seconds, 5-300) for cached read-only MikroTik "is customer online?"
// polls. See Mikrotik::onlineCacheGet(). Default 45 when unset.
$config['router_status_ttl'] = 45;




//error reporting
if($_app_stage!='Live'){
    error_reporting(E_ERROR);
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
}else{
    error_reporting(E_ERROR);
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
}
