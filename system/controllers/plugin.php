<?php
/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * Plugin dispatcher: ?_route=plugin/<functionName>
 *
 * Security: only explicitly registered plugin endpoints may be invoked.
 * Registration happens via register_menu() (snapshotted into
 * $GLOBALS['plugin_entrypoints'] in system/boot.php) or via
 * register_plugin_endpoint() for non-menu endpoints. Arbitrary function
 * names (including built-in PHP functions such as phpinfo) are rejected,
 * and the endpoint's realm/role restrictions are enforced here even if
 * the endpoint function itself forgets to check.
 **/

$function = $routes[1] ?? '';
if (!is_string($function) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $function)) {
    r2(getUrl('dashboard'), 'e', 'Function not found');
}

// Registry may live in $GLOBALS['plugin_entrypoints'] (boot.php / plugins) or,
// on the API path where boot.php does not run, still in $menu_registered.
$entrypoints = $GLOBALS['plugin_entrypoints'] ?? [];
if (empty($entrypoints) && !empty($GLOBALS['menu_registered']) && is_array($GLOBALS['menu_registered'])) {
    foreach ($GLOBALS['menu_registered'] as $menu) {
        if (!empty($menu['function']) && is_string($menu['function'])) {
            $entrypoints[$menu['function']] = ['admin' => !empty($menu['admin']), 'auth' => $menu['auth'] ?? []];
        }
    }
}

if (!isset($entrypoints[$function])) {
    r2(getUrl('dashboard'), 'e', 'Function not found');
}
$entry = $entrypoints[$function];

if (!function_exists($function)) {
    r2(getUrl('dashboard'), 'e', 'Function not found');
}

// The callable must be user-defined code shipped in the plugin directory,
// never a built-in or core function that merely shares the registered name.
$ref = new ReflectionFunction($function);
if (!$ref->isUserDefined()) {
    r2(getUrl('dashboard'), 'e', 'Function not found');
}
$pluginDir = isset($PLUGIN_PATH) ? realpath($PLUGIN_PATH) : false;
$definedIn = $ref->getFileName() ? realpath($ref->getFileName()) : false;
if ($pluginDir && $definedIn && strpos($definedIn, $pluginDir) !== 0) {
    r2(getUrl('dashboard'), 'e', 'Function not found');
}

// Enforce the realm (staff vs customer) and optional staff-role restriction
// recorded at registration time.
if (!empty($entry['admin'])) {
    if (!_admin(false)) {
        if (!_auth(false)) {
            r2(getUrl('login'));
        }
        _alert(Lang::T('You do not have permission to access this page'), 'danger', 'dashboard');
    }
    if (!empty($entry['auth']) && is_array($entry['auth'])) {
        global $admin;
        $role = is_array($admin) ? ($admin['user_type'] ?? '') : (is_object($admin) ? ($admin['user_type'] ?? '') : '');
        if (!in_array($role, $entry['auth'], true)) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', 'dashboard');
        }
    }
} else if (empty($entry['public'])) {
    if (!_auth(false)) {
        r2(getUrl('login'));
    }
}

call_user_func($function);
