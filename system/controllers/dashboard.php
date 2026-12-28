<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
$ui->assign('_title', Lang::T('Dashboard'));
$ui->assign('_admin', $admin);

// Infrastructure data (disk, RAM, cron, services, sessions) is for SuperAdmin/Admin only
$canViewSystem = in_array($admin['user_type'], ['SuperAdmin', 'Admin'], true);
$ui->assign('can_view_system', $canViewSystem);

// customers whose PPPoE username FreeRADIUS does not use (Radius > PPPoE accounts): said until the owner has decided
$radiusNotice = 0;
if ($canViewSystem && !empty($config['radius_enable']) && !isset($config[RadiusAccount::SETTING]) && RadiusAccount::ready()) {
    try {
        $radiusNotice = RadiusAccount::customers()->count();
    } catch (Throwable $e) {
    }
}
$ui->assign('radius_account_notice', $radiusNotice);

if (isset($_GET['ajax_system_status'])) {
    header('Content-Type: application/json');
    if (!$canViewSystem) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden']);
        exit;
    }
    echo json_encode(SystemInfo::getInfo());
    exit;
}

// The role whose widgets are shown: ?user= when given, otherwise the admin's own role (SuperAdmin counts as Admin).
// A role that has no enabled widgets of its own (Report, Support...) keeps seeing the Admin ones.
// The slot count, the widgets loaded below and the widget ids a saved layout may use all follow this one role.
$tipeUser = _req("user");
if (empty($tipeUser)) {
    $tipeUser = in_array($admin['user_type'], ['SuperAdmin', 'Admin'], true) ? 'Admin' : $admin['user_type'];
    if ($tipeUser !== 'Admin' && ORM::for_table('tbl_widgets')->where('enabled', 1)->where('user', $tipeUser)->count() === 0) {
        $tipeUser = 'Admin';
    }
}
$ui->assign('tipeUser', $tipeUser);
// the plugin cards this admin may see, and how many places the layout has
$dashCards = dashboard_cards($admin['user_type']);
$slotCount = DashboardLayout::slotCount($config['dashboard_' . $tipeUser] ?? '');

// This page's own token for saving the layout. It lives for the session and is always checked: the core's csrf_token is
// replaced on every request (system/boot.php), so it cannot be compared with the one a page was given.
if (empty($_SESSION['dash_layout_token'])) {
    $_SESSION['dash_layout_token'] = bin2hex(random_bytes(16));
}

// ?_route=dashboard/layout : save or reset how this admin arranged the dashboard
if (($routes['1'] ?? '') === 'layout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['dash_layout_token'], (string) _post('token'))) {
        showResult(false, Lang::T('Invalid or Expired CSRF Token'));
    }
    $kind = _post('kind');
    if (!in_array($kind, DashboardLayout::KINDS, true)) {
        showResult(false, Lang::T('Invalid request'));
    }
    if (_post('do') === 'reset') {
        DashboardLayout::reset($kind, $admin['id']);
        showResult(true, Lang::T('Dashboard layout reset'));
    }
    $cardIds = array_column($dashCards, 'id');
    if ($kind === 'blocks') {
        $validIds = array_merge(DashboardLayout::BLOCKS, $cardIds);
    } else {
        $validIds = $cardIds;
        foreach (ORM::for_table('tbl_widgets')->select('id')->where('user', $tipeUser)->findMany() as $w) {
            $validIds[] = 'w' . (int) $w->id;
        }
    }
    $clean = DashboardLayout::sanitize($kind, json_decode((string) _post('layout'), true), $validIds, $slotCount);
    if ($clean === null) {
        showResult(false, Lang::T('Invalid request'));
    }
    DashboardLayout::save($kind, $admin['id'], $clean);
    showResult(true, Lang::T('Dashboard layout saved'));
}

$ui->assign('dash_token', $_SESSION['dash_layout_token']);

if (isset($_GET['refresh'])) {
    if (class_exists('RedisCache')) {
        RedisCache::flushPattern('dash:*');
    }
    // *.temp in the cache folder (older versions wrote the dashboard cache there) and in cache/dashboard/
    foreach ([$CACHE_PATH, $CACHE_PATH . DIRECTORY_SEPARATOR . 'dashboard'] as $cacheDir) {
        if (!is_dir($cacheDir)) {
            continue;
        }
        foreach (scandir($cacheDir) as $file) {
            $ext = pathinfo($file, PATHINFO_EXTENSION);
            if (is_file($cacheDir . DIRECTORY_SEPARATOR . $file) && $ext == 'temp') {
                unlink($cacheDir . DIRECTORY_SEPARATOR . $file);
            }
        }
    }
    r2(getUrl('dashboard'), 's', 'Data Refreshed');
}

// the database step of an update that never ran or never finished (a site that came from Legacy): said until it is done. Kept for a
// few minutes, as it reads the whole schema; update.php and system/cron/migrate.php delete the kept answer when they have run
$dbUnfinished = false;
if ($canViewSystem) {
    try {
        $dbUnfinished = RedisCache::rememberFile('dash:db_unfinished', 300, function () use ($root_path) {
            return (new Migrator(ORM::get_db(), $root_path . 'system/updates.json'))->unfinished();
        });
    } catch (Throwable $e) {
    }
}
$ui->assign('db_unfinished', $dbUnfinished);


$reset_day = $config['reset_day'];
if (empty($reset_day)) {
    $reset_day = 1;
}
//first day of month
if (date("d") >= $reset_day) {
    $start_date = date('Y-m-' . $reset_day);
} else {
    $start_date = date('Y-m-' . $reset_day, strtotime("-1 MONTH"));
}

$current_date = date('Y-m-d');
$ui->assign('start_date', $start_date);
$ui->assign('current_date', $current_date);


if ($config['dashboard_type'] === 'dynamic') {

    if (class_exists('RedisCache') && RedisCache::isDashboardCacheEnabled()) {
        $data = RedisCache::remember('dash:metrics_dynamic', RedisCache::getDashboardTTL(), [RedisCache::class, 'calculateDynamicDashboard']);
    } elseif (class_exists('RedisCache') && RedisCache::isDashboardFileCacheEnabled()) {
        $data = RedisCache::rememberFile('dash:metrics_dynamic', RedisCache::getDashboardTTL(), [RedisCache::class, 'calculateDynamicDashboard']);
    } else {
        $data = RedisCache::calculateDynamicDashboard();
    }

    foreach ($data as $key => $val) {
        $ui->assign($key, $val);
    }

    // Volatile metrics are never cached: computed once per request and merged into the cached chart payload
    if ($canViewSystem) {
        $systemStatus = SystemInfo::getInfo();
        $ui->assign('system_status', $systemStatus);
        $ui->assign('online_users', $systemStatus['online_users']);
        $dashJson = json_decode($data['dashboard_data_json'] ?? '{}', true);
        $dashJson = is_array($dashJson) ? $dashJson : [];
        $dashJson['systemStatus'] = $systemStatus; // replaces anything an older cache entry may still carry
        $ui->assign('dashboard_data_json', json_encode($dashJson));
    } else {
        $ui->assign('system_status', []);
        $onlineUsers = SystemInfo::getOnlineUsers();
        $onlineUsers['rest_sessions'] = [];  // usernames / IPs / MACs of live sessions are admin-only
        $onlineUsers['mysql_sessions'] = [];
        $ui->assign('online_users', $onlineUsers);
        // a cache entry written by an older version may still carry infrastructure data: never pass it on
        $dashJson = json_decode($data['dashboard_data_json'] ?? '{}', true);
        if (is_array($dashJson)) {
            unset($dashJson['systemStatus']);
            $ui->assign('dashboard_data_json', json_encode($dashJson));
        }
    }

    $ui->assign('dash_cards', $dashCards);
    $ui->assign('dash_order', DashboardLayout::blockOrder(DashboardLayout::load('blocks', $admin['id']), $dashCards));
    run_hook('view_dashboard'); #HOOK
    $ui->display('admin/dashboard-new.tpl');
} else {
    $computeWidgets = function () use ($WIDGET_PATH, $tipeUser) {
        $widgets = ORM::for_table('tbl_widgets')->where("enabled", 1)->where('user', $tipeUser)->order_by_asc("orders")->findArray();
        $count = count($widgets);
        for ($i = 0; $i < $count; $i++) {
            try {
                if (file_exists($WIDGET_PATH . DIRECTORY_SEPARATOR . $widgets[$i]['widget'] . ".php")) {
                    require_once $WIDGET_PATH . DIRECTORY_SEPARATOR . $widgets[$i]['widget'] . ".php";
                    $widgets[$i]['content'] = (new $widgets[$i]['widget'])->getWidget($widgets[$i]);
                } else {
                    $widgets[$i]['content'] = "Widget not found";
                }
            } catch (Throwable $e) {
                $widgets[$i]['content'] = $e->getMessage();
            }
        }
        return $widgets;
    };

    if (class_exists('RedisCache') && RedisCache::isDashboardCacheEnabled()) {
        // Agent/Sales widget output may depend on the logged-in admin, so scope the cache per admin
        $widgetCacheKey = 'dash:widgets_' . $tipeUser . ($tipeUser === 'Admin' ? '' : '_' . (int) $admin['id']);
        $widgets = RedisCache::remember($widgetCacheKey, RedisCache::getDashboardTTL(), $computeWidgets);
    } elseif (class_exists('RedisCache') && RedisCache::isDashboardFileCacheEnabled()) {
        $tipeKey = 'dash:widgets_' . $tipeUser . ($tipeUser === 'Admin' ? '' : '_' . (int) $admin['id']);
        $widgets = RedisCache::rememberFile($tipeKey, RedisCache::getDashboardTTL(), $computeWidgets);
    } else {
        $widgets = $computeWidgets();
    }

    // plugin cards are not cached with the widgets (they are cheap and may differ per admin); the admin's own arrangement is applied last
    $ui->assign('widgets', DashboardLayout::arrangeWidgets((array) $widgets, $dashCards, DashboardLayout::load('widgets', $admin['id']), $slotCount));
    run_hook('view_dashboard'); #HOOK
    $ui->display('admin/dashboard.tpl');
}
