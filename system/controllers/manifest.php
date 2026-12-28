<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * The web app manifest, so the portal can be installed as an app (Add to Home Screen, Install): ?_route=manifest for the
 * customer portal, ?_route=manifest/admin for the admin side. Public (browsers fetch it without the sign-in cookie) and holds
 * nothing private: the company name, the language and the favicon uploaded in Settings > General Settings.
 */

$forAdmin = ($routes[1] ?? '') === 'admin';
$name = trim((string) ($config['CompanyName'] ?? '')) ?: 'PHPNuxBill';
$start = APP_URL . '/?_route=' . ($forAdmin ? 'dashboard' : 'home');
$manifest = [
    'id' => $start, // the two sides are two apps
    'name' => $forAdmin ? $name . ' Admin' : $name,
    'short_name' => mb_substr($forAdmin ? $name . ' Admin' : $name, 0, 24),
    'start_url' => $start,
    'scope' => APP_URL . '/',
    'display' => 'standalone',
    'background_color' => '#ffffff',
    'icons' => File::manifestIcons(),
];
// Settings > Web App > App Bar Colour: the installed app's title bar (none set: the browser's own). theme_color holds one colour,
// the light one. The dark one is given both as color_scheme_dark and in the older proposal's user_preferences.color_scheme.dark
// (browsers ignore members they do not know), and the pages' own theme-color tags (ui/ui/theme-color.tpl) switch to it in
// dark mode in any browser, the installed app included, once a page is open
$hex = function ($k) use ($config) {
    $v = strtolower(trim((string) ($config[$k] ?? '')));
    return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : '';
};
if ($hex('theme_color') !== '') {
    $manifest['theme_color'] = $hex('theme_color');
}
if ($hex('theme_color_dark') !== '') {
    $manifest['color_scheme_dark'] = ['theme_color' => $hex('theme_color_dark')];
    $manifest['user_preferences'] = ['color_scheme' => ['dark' => ['theme_color' => $hex('theme_color_dark')]]];
}
$iso = Rtl::iso();
if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/i', $iso)) {
    $manifest['lang'] = $iso;
    $manifest['dir'] = Rtl::active() ? 'rtl' : 'ltr';
}
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache'); // asked again each time, so a change in Settings > Web App shows at once
header('X-Content-Type-Options: nosniff');
echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
exit;
