<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

$menu_registered = array();

// Explicit endpoint registry for plugin routes (?_route=plugin/<function>).
// Menu functions are registered automatically in system/boot.php; plugins with
// non-menu endpoints (e.g. AJAX handlers) must call register_plugin_endpoint().
$GLOBALS['plugin_entrypoints'] = array();

function register_plugin_endpoint($function, $admin = true, $auth = [], $public = false)
{
    $GLOBALS['plugin_entrypoints'][$function] = [
        'admin' => (bool)$admin,
        'auth' => is_array($auth) ? $auth : [],
        // Public endpoints skip the staff/customer login gate (e.g. captive
        // portal APIs). They remain allowlisted and must enforce their own
        // credential checks (throttling, secrets) inside the function.
        'public' => (bool)$public,
    ];
}

/**
 * Register for global menu
 * @param string name Name of the menu
 * @param bool admin true if for admin and false for customer
 * @param string function function to run after menu clicks
 * @param string position position of menu, use AFTER_ for root menu |
 * Admin/Sales menu: AFTER_DASHBOARD, CUSTOMERS, PREPAID, SERVICES, REPORTS, VOUCHER, AFTER_ORDER, NETWORK, SETTINGS, AFTER_PAYMENTGATEWAY
 * | Customer menu: AFTER_DASHBOARD, ORDER, HISTORY, ACCOUNTS
 * @param string icon from ion icon, ion-person, only for AFTER_
 * @param string label for showing label or number of notification or update
 * @param string color Label color
 * @param string auth authorization ['SuperAdmin', 'Admin', 'Report', 'Agent', 'Sales'] will only show in this user, empty array for all users
 */
function register_menu($name, $admin, $function, $position, $icon = '', $label = '', $color = 'success', $auth = [])
{
    global $menu_registered;
    $menu_registered[] = [
        "name" => $name,
        "admin" => $admin,
        "position" => $position,
        "icon" => $icon,
        "function" => $function,
        "label" => $label,
        "color" => $color,
        "auth" => $auth
    ];
}

$hook_registered = array();

function register_hook($action, $function){
    global $hook_registered;
    $hook_registered[] = [
        'action' => $action,
        'function' => $function
    ];
}

function run_hook($action, $args = []){
    global $hook_registered;
    foreach($hook_registered as $hook){
        if($hook['action'] == $action){
            if(function_exists($hook['function'])){
                return call_user_func($hook['function'], $args);
            }
        }
    }
    return false;
}
