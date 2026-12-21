<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

$menu_registered = array();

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
 * @param string badge name of a function that gives the badge when the menu is drawn (a count, say), in place of label/color:
 * a label, [label, color], or a list of those; '' or [] for none. Called only for a menu shown to the signed-in user
 */
function register_menu($name, $admin, $function, $position, $icon = '', $label = '', $color = 'success', $auth = [], $badge = '')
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
        "auth" => $auth,
        "badge" => $badge,
    ];
}

/**
 * Register a submenu item under a parent menu function.
 * Renders as a nested <ul class="treeview-menu"> inside the parent in boot.php.
 *
 * @param string $parentFunction The function name of the parent register_menu() item
 * @param string $name           Name of the menu
 * @param bool   $admin          true if for admin and false for customer
 * @param string $function       function to run after menu clicks
 * @param string $position       position of menu (must match parent's position)
 * @param string $icon           icon class
 * @param string $label          badge label
 * @param string $color          badge color
 * @param array  $auth           authorization list
 * @param string $badge          function giving the badge when drawn (see register_menu)
 */
function register_submenu($parentFunction, $name, $admin, $function, $position, $icon = '', $label = '', $color = 'success', $auth = [], $badge = '')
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
        "auth" => $auth,
        "parent" => $parentFunction,
        "badge" => $badge,
    ];
}

$route_registered = array();

/**
 * Let an extension run its own licence rules. The developer decides how a key looks, where it is checked and how it is
 * stored; Marketplace shows the License button and the result. Both callbacks answer true / false or
 * ['state' => 'valid'|'invalid'|'unchecked'|'none', 'message' => '...']:
 *   register_license('acme_sms', 'acme_sms_license_status', 'acme_sms_license_save');
 * $type is 'plugin' (default), 'gateway', 'device' or 'theme'.
 */
function register_license($slug, $statusFunction, $saveFunction, $type = 'plugin')
{
    Extensions::registerLicense($type, $slug, $statusFunction, $saveFunction);
}

/**
 * Does the extension's licence unlock a feature (a name from the "features" its status callback returned, or "licensed" for
 * any valid licence)? Use it to guard pages and to decide which menus to register:
 *   if (license_has('acme_sms', 'merchants')) { register_menu(...); }
 */
function license_has($slug, $feature, $type = 'plugin')
{
    return Extensions::licenseHas($type, $slug, $feature);
}

/**
 * Declare a function a plugin page, webhook or API entry point: ?_route=plugin/<function> may run it.
 * Menu functions (register_menu / register_submenu, or "menus" in plugin.json) are allowed without this.
 *
 * @param string $function PHP function name, no arguments required; or a path under a function, "fn/section", to give
 *                         the pages of that section their own access (the longest declared path that the address starts
 *                         with decides, before the function's own access): a menu function whose staff pages are 'admin'
 *                         can open "fn/portal" to its own sign-in with 'public'
 * @param string $access   who may call it, checked by the core before the function runs:
 *                         'admin'    a signed-in staff member (_admin())
 *                         'customer' a signed-in customer (_auth())
 *                         'public'   anyone: webhooks, payment callbacks, a plugin's own API or login. The function
 *                                    must do its own checks (a signature, a token, its own session).
 *                         The default is 'admin', the safe choice when in doubt.
 * Folder plugins can declare the same in plugin.json: "routes": [{"function": "x_webhook", "access": "public"}].
 */
function register_route($function, $access = 'admin')
{
    global $route_registered;
    $function = (string) $function;
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\/[A-Za-z0-9_-]+)*$/', $function)) {
        return;
    }
    // PHP function names are case-insensitive (plugin/ADMIN_ACTION runs admin_action()), so the function part of the registry is
    // too. A path's sections keep their case: the plugin reads them as typed, and matching "fn/Portal" to a public "fn/portal"
    // would open a page its handler may not treat as the portal
    $function = plugin_route_key($function);
    $route_registered[$function] = in_array($access, ['admin', 'customer', 'public'], true) ? $access : 'admin';
}

/**
 * A route as the registry keys it: the function name in lower case (PHP's own rule for names), the sections after it as given.
 */
function plugin_route_key($path)
{
    $parts = explode('/', (string) $path, 2);
    $parts[0] = strtolower($parts[0]);
    return implode('/', $parts);
}

/**
 * How a function may be reached through plugin/<function>.
 * @return string|null 'admin' | 'customer' | 'public' for a declared route, 'menu' for a menu function (it checks the
 *                     sign-in itself, as it can serve several audiences), null when nothing declares it
 */
function plugin_route_access($function)
{
    global $route_registered, $menu_registered;
    $function = strtolower((string) $function); // see register_route(): any spelling of the name is the same function
    if (isset($route_registered[$function])) {
        return $route_registered[$function];
    }
    foreach ((array) $menu_registered as $menu) {
        // a menu function may carry a section: "myplugin/settings" runs myplugin()
        if (isset($menu['function']) && strtolower((string) strtok((string) $menu['function'], '/')) === $function) {
            return 'menu';
        }
    }
    return null;
}

/**
 * How the address plugin/<path> may be reached when a path route (register_route('fn/section', ...)) covers it: the
 * longest declared path that $path is, or starts with followed by "/". Null when no path route covers it (the function's
 * own access then decides, see plugin_route_access()). $path is the function and the address's segments as they came,
 * joined by "/": an empty segment ("fn/portal//x") matches no path route (nor does "fn/portal//"), a single trailing "/" is ignored. The function name is matched in any case, the
 * sections exactly.
 */
function plugin_route_access_path($path)
{
    global $route_registered;
    // sections compared as typed (see register_route). An address under a path route only when case is ignored (fn/ADMIN
    // for a declared fn/admin) gives 'refuse': it is not that route's page, and the function's own access may be looser
    // a trailing "/" (plugin/acme/portal/) is the same page; an empty segment inside the path is not under any path route
    $path = plugin_route_key($path);
    if (strpos($path, '//') !== false) { // looked for before trimming: "fn/portal//" has an empty segment
        return null;
    }
    $path = preg_replace('#/$#', '', $path);
    if ($path === '') {
        return null;
    }
    $best = null;
    $bestLen = -1;
    $foldedLen = -1; // the longest declared path the address is under with case ignored
    $lower = strtolower($path);
    foreach ((array) $route_registered as $declared => $access) {
        if (strpos($declared, '/') === false) {
            continue;
        }
        $len = strlen($declared);
        $folded = strtolower($declared);
        if ($len > $foldedLen && ($lower === $folded || strpos($lower, $folded . '/') === 0)) {
            $foldedLen = $len;
        }
        if ($len > $bestLen && ($path === $declared || strpos($path, $declared . '/') === 0)) {
            $best = $access;
            $bestLen = $len;
        }
    }
    return $foldedLen > $bestLen ? 'refuse' : $best;
}

/**
 * plugin/<function> ran a function nothing declares (see register_route). Only warns, at most once a day per function,
 * so a log does not fill up; the call still goes through unless plugin_routes_mode is 'enforce'.
 */
function plugin_route_warn($function)
{
    global $CACHE_PATH;
    $function = strtolower((string) $function);
    $file = rtrim((string) $CACHE_PATH, '/\\') . '/plugin_routes_warned.json';
    $seen = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    if (isset($seen[$function]) && time() - (int) $seen[$function] < 86400) {
        return;
    }
    $seen[$function] = time();
    @file_put_contents($file, json_encode($seen), LOCK_EX);
    _log("Plugin route '$function' is not declared. It still works, but a later release will refuse it: declare it with register_route('$function', 'public|admin|customer') or in the plugin.json \"routes\" list (see PLUGINS.md).", 'Plugin');
}

$hook_registered = array();

$dashboard_cards_registered = array();

/**
 * Register a card for the admin dashboard (both the default and the dynamic dashboard). The card is arranged like any
 * widget, so each admin can drag it where they want it.
 * @param string $id letters, digits and underscores, unique per plugin, e.g. 'routely'
 * @param string $title shown on the card's drag handle while an admin is arranging the dashboard
 * @param string $function function that returns the card's HTML (return it, do not echo it). Called on every dashboard
 *  load, so read saved data, never call a slow service. A function that fails or returns nothing is skipped.
 * @param array $auth user types that see it ['SuperAdmin', 'Admin', 'Agent', 'Sales', ...], empty array for everyone
 */
function register_dashboard_card($id, $title, $function, $auth = [])
{
    global $dashboard_cards_registered;
    $id = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $id));
    if ($id === '') {
        return;
    }
    $dashboard_cards_registered[$id] = ['id' => 'c_' . $id, 'title' => (string) $title, 'function' => $function, 'auth' => (array) $auth];
}

/**
 * The registered dashboard cards this admin may see, rendered: [['id' => 'c_x', 'title' => '...', 'html' => '...'], ...]
 * A card that throws, or whose function is missing, is left out so one plugin cannot break the dashboard.
 */
function dashboard_cards($userType)
{
    global $dashboard_cards_registered;
    $out = [];
    foreach ((array) $dashboard_cards_registered as $card) {
        if (!empty($card['auth']) && !in_array($userType, $card['auth'], true)) {
            continue;
        }
        if (!is_callable($card['function'])) {
            continue;
        }
        try {
            $html = call_user_func($card['function']);
        } catch (Throwable $e) {
            continue;
        }
        if (is_string($html) && trim($html) !== '') {
            $out[] = ['id' => $card['id'], 'title' => $card['title'], 'html' => $html];
        }
    }
    return $out;
}

function register_hook($action, $function){
    global $hook_registered;
    $hook_registered[] = [
        'action' => $action,
        'function' => $function
    ];
}

/**
 * Passes $value through every function registered for $action, in the order they were registered: each is called with what
 * the one before returned and $args, and returns the value to keep. Returns $value itself when none is registered. For a
 * plugin that adjusts something core works out.
 */
function filter_hook($action, $value, $args = []){
    global $hook_registered;
    foreach((array) $hook_registered as $hook){
        if($hook['action'] == $action && function_exists($hook['function'])){
            $value = call_user_func($hook['function'], $value, $args);
        }
    }
    return $value;
}

/**
 * The data limit, in bytes, that a device writes for a customer on a plan: the plan's own, or what a plugin makes of it through
 * the customer_data_limit hook (a plugin that sells extra data, say, raises it by what the customer bought). Each
 * plugin is given the last valid limit; an answer that is not a whole number of bytes above zero is ignored, and the limit
 * before it is kept. A plugin that throws stops the write (the caller reports it), so nothing is written with a limit missing.
 * @return string|null the limit in bytes as a string of digits; null when $bytes is null (the plan has no data limit). With no
 *                     customer the plan's own limit is returned (as a string) and no plugin is asked
 */
function customer_data_limit($bytes, $customer, $plan, $device){
    global $hook_registered;
    if ($bytes === null) {
        return null;
    }
    if (empty($customer)) {
        return (string) $bytes;
    }
    $limit = (string) $bytes;
    $args = ['customer' => $customer, 'plan' => $plan, 'device' => $device];
    foreach ((array) $hook_registered as $hook) {
        if ($hook['action'] == 'customer_data_limit' && function_exists($hook['function'])) {
            $out = call_user_func($hook['function'], $limit, $args);
            if ((is_string($out) || is_int($out)) && ctype_digit((string) $out) && ltrim((string) $out, '0') !== '') {
                $limit = (string) $out;
            }
        }
    }
    return $limit;
}

/**
 * Calls every function registered for $action, in the order they were registered. It used to stop at the first, so a second
 * plugin on the same hook (several hook cronjob_end) never ran. Returns what the first one returned, false when none ran.
 */
function run_hook($action, $args = []){
    global $hook_registered;
    $result = false;
    $ran = false;
    foreach((array) $hook_registered as $hook){
        if($hook['action'] == $action && function_exists($hook['function'])){
            $out = call_user_func($hook['function'], $args);
            if(!$ran){
                $result = $out;
                $ran = true;
            }
        }
    }
    return $result;
}
