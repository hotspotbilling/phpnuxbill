<?php
/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

// plugin/<function> runs a function a plugin defines, one that needs no arguments, and one the plugin has declared:
// a menu function, or a route (register_route() / "routes" in plugin.json, with who may call it). It used to run any
// PHP function by name, built-in ones included (plugin/phpinfo ...).
//
// plugin_routes_mode (Settings > General Settings > Security): 'warn' (the default) still runs an undeclared plugin function and logs it once
// a day; 'enforce' refuses it. See PLUGINS.md.
global $PLUGIN_PATH, $config, $_app_stage, $menu_registered, $admin;
$pluginFunction = (string) ($routes[1] ?? '');
$pluginRunnable = false;
$pluginRefusal = 'Function not found';
if ($pluginFunction !== '' && function_exists($pluginFunction)) {
    $reflection = new ReflectionFunction($pluginFunction);
    // the name as PHP resolves it: "\foo" (and any other spelling PHP accepts) runs foo, so the declared-route and menu checks below,
    // and the call, all use that one name, never a spelling that a check could read as another function
    $pluginFunction = $reflection->getName();
    $definedIn = $reflection->getFileName(); // false for a built-in function
    $pluginRoot = realpath($PLUGIN_PATH);
    $pluginRunnable = $definedIn && $pluginRoot
        && strpos((string) realpath($definedIn), $pluginRoot . DIRECTORY_SEPARATOR) === 0
        && $reflection->getNumberOfRequiredParameters() === 0;
}
if ($pluginRunnable) {
    // a path route ("fn/section", see register_route) decides for the pages under it; otherwise the function's own access
    $routePath = implode('/', array_merge([$pluginFunction], array_slice((array) $routes, 2)));
    // an empty segment inside the address (plugin/acme/admin//export) matches no path route, and would otherwise get the
    // function's own access, which may be looser than the section's: such an address is refused, never run (a trailing "/"
    // is the same page and stays allowed)
    $emptySegment = strpos($routePath, '//') !== false; // looked for before any trimming: "fn/admin//" is refused too
    $routeAccess = $emptySegment ? null : (plugin_route_access_path($routePath) ?? plugin_route_access($pluginFunction));
    // a section spelt in another case than a declared path route (plugin/acme/ADMIN for acme/admin) is refused the same way
    if ($emptySegment || $routeAccess === 'refuse') {
        $pluginRunnable = false;
    } elseif ($routeAccess === null) {
        if (($config['plugin_routes_mode'] ?? 'warn') === 'enforce') {
            $pluginRunnable = false;
            if ($_app_stage != 'Live') {
                $pluginRefusal = "Function not found: '$pluginFunction' is not a declared plugin route. Declare it with register_route('$pluginFunction', 'public|admin|customer') or in the plugin.json \"routes\" list (PLUGINS.md).";
            }
        } else {
            plugin_route_warn($pluginFunction);
        }
    } elseif ($routeAccess === 'admin') {
        _admin();
    } elseif ($routeAccess === 'customer') {
        _auth();
    } elseif ($routeAccess === 'menu') {
        // A menu function is as open as the menu entries that name it: their audience (admin or customer) must be signed in, and an
        // entry limited to some roles ($auth) is for those roles only. Hiding the entry from the sidebar is not access control.
        $menuFn = strtolower($pluginFunction);
        $menuOk = false;
        $menuAdmin = false;
        $menuCustomer = false;
        $adminOk = false;
        $customerOk = false;
        // the entries that decide are those for the page asked for: of the entries of this function, the ones whose whole path
        // ("fn/merchant/admin") is the longest that the requested path starts with. A role allowed on one submenu of a function is
        // not let into another submenu of it that is limited to other roles. A page no entry names (a form posted to "fn/save") is
        // decided by all the entries of the function, as before
        $requested = implode('/', array_merge([$menuFn], array_filter(array_map('strtolower', array_slice((array) $routes, 2)), 'strlen')));
        $menuAll = [];
        $menuMatches = [];
        $bestLen = -1;
        foreach ((array) $menu_registered as $menuEntry) {
            $entryPath = strtolower(trim((string) ($menuEntry['function'] ?? ''), '/'));
            if ((string) strtok($entryPath, '/') !== $menuFn) {
                continue;
            }
            $menuAll[] = $menuEntry;
            if ($requested !== $entryPath && strpos($requested . '/', $entryPath . '/') !== 0) {
                continue; // another page of this function
            }
            if (strlen($entryPath) > $bestLen) {
                $bestLen = strlen($entryPath);
                $menuMatches = [];
            }
            if (strlen($entryPath) === $bestLen) {
                $menuMatches[] = $menuEntry;
            }
        }
        foreach ($menuMatches ?: $menuAll as $menuEntry) {
            if (!empty($menuEntry['admin'])) {
                $menuAdmin = true;
                if (_admin(false) && (empty($menuEntry['auth']) || in_array($admin['user_type'] ?? '', (array) $menuEntry['auth'], true))) {
                    $menuOk = true;
                    $adminOk = true;
                }
            } else {
                $menuCustomer = true;
                if (_auth(false)) {
                    $menuOk = true;
                    $customerOk = true;
                }
            }
        }
        if (!$menuOk) {
            if (($menuAdmin && !_admin(false)) || ($menuCustomer && !$menuAdmin && !_auth(false))) {
                r2(getUrl('login')); // not signed in
            }
            r2(getUrl('dashboard'), 'e', Lang::T('You do not have permission to access this page'));
        }
        // the audience that was allowed is the one signed in for: a customer's grant never stands in for an admin entry whose role list
        // refused this admin (both can be signed in at once)
        if ($adminOk) {
            _admin();
        } elseif ($customerOk) {
            _auth();
        }
    }
    // 'public': the function does its own checks
}
if ($pluginRunnable) {
    call_user_func($pluginFunction);
} else {
    r2(getUrl('dashboard'), 'e', $pluginRefusal);
}
