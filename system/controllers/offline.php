<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * The page the service worker (sw.js) shows when a page cannot be loaded because the device is offline. Kept by the worker, so
 * it is public and holds nothing private: the company name, the favicon and the language. Its own styles, so it needs no other file.
 */

$iso = Rtl::iso();
$lang = preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/i', $iso) ? $iso : 'en';
$name = trim((string) ($config['CompanyName'] ?? '')) ?: 'PHPNuxBill';
$e = function ($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
};
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>" dir="<?= Rtl::active() ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e(Lang::T('You are offline')) ?> - <?= $e($name) ?></title>
    <link rel="icon" href="<?= $e(File::favicon()) ?>">
    <style>
        :root { color-scheme: light dark; --bg: #f6f7f9; --card: #fff; --fg: #111827; --muted: #6b7280; --line: #e5e7eb; --btn: #111827; --btn-fg: #fff; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0b0f17; --card: #111827; --fg: #f3f4f6; --muted: #9ca3af; --line: #1f2937; --btn: #f3f4f6; --btn-fg: #111827; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--fg);
            font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { width: 100%; max-width: 380px; padding: 32px 24px; text-align: center; background: var(--card); border: 1px solid var(--line); border-radius: 14px; }
        img { width: 56px; height: 56px; object-fit: contain; }
        h1 { margin: 16px 0 8px; font-size: 20px; }
        p { margin: 0 0 24px; color: var(--muted); }
        button { padding: 10px 20px; border: 0; border-radius: 8px; background: var(--btn); color: var(--btn-fg); font: inherit; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
    <main>
        <img src="<?= $e(File::favicon()) ?>" alt="">
        <h1><?= $e(Lang::T('You are offline')) ?></h1>
        <p><?= $e(Lang::T('This page could not be loaded. Check your internet connection and try again.')) ?></p>
        <button type="button" onclick="location.reload()"><?= $e(Lang::T('Try again')) ?></button>
    </main>
    <script>
        // back by itself once the connection returns
        window.addEventListener('online', function () { location.reload(); });
    </script>
</body>
</html>
<?php
exit;
