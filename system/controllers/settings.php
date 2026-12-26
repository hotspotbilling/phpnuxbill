<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/
_admin();

$ui->assign('_system_menu', 'settings');

$action = $routes['1'];
$ui->assign('_admin', $admin);

// Staff types the signed-in user may give to someone else. This mirrors what the add/edit forms offer, but it is
// enforced here: a posted user_type outside the list is refused, so nobody can promote an account to SuperAdmin
// by changing the form.
$assignableTypes = function ($actorType) {
    if ($actorType == 'SuperAdmin') {
        return ['SuperAdmin', 'Admin', 'Report', 'Agent', 'Sales', 'Asset', 'Support'];
    }
    if ($actorType == 'Admin') {
        return ['Report', 'Agent', 'Sales', 'Asset', 'Support'];
    }
    if ($actorType == 'Agent') {
        return ['Sales'];
    }
    return [];
};

switch ($action) {
    case 'docs':
        $d = ORM::for_table('tbl_appconfig')->where('setting', 'docs_clicked')->find_one();
        if ($d) {
            $d->value = 'yes';
            $d->save();
        } else {
            $d = ORM::for_table('tbl_appconfig')->create();
            $d->setting = 'docs_clicked';
            $d->value = 'yes';
            $d->save();
        }
        r2(APP_URL . '/docs');
        break;
    case 'devices':
        $devices = [];
        foreach (DeviceLoader::all() as $dev => $entry) {
            try {
                if (DeviceLoader::load($dev) === null) {
                    continue; // file does not define the expected class
                }
                $dvc = new $dev;
                $row = method_exists($dvc, 'description') ? $dvc->description() : null;
                if (is_array($row)) {
                    $row['file'] = $dev;
                } else {
                    $row = [
                        'title' => $entry['manifest']['name'] ?? $dev,
                        'description' => $entry['manifest']['description'] ?? '',
                        'author' => $entry['manifest']['author'] ?? 'unknown',
                        'url' => [],
                        'file' => $dev
                    ];
                }
                $devices[] = $row;
            } catch (Throwable $e) {
                continue; // a broken driver must not take the page down
            }
        }
        $ui->assign('_title', Lang::T('Devices'));
        $ui->assign('devices', $devices);
        $ui->display('admin/settings/devices.tpl');
        break;
    case 'app':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }

        if (!empty(_get('testWa'))) {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/app'), 'e', 'You cannot perform this action in Demo mode');
            }
            $result = Message::sendWhatsapp(_get('testWa'), 'PHPNuxBill Test Whatsapp');
            r2(getUrl('settings/app'), 's', 'Test Whatsapp has been send<br>Result: ' . $result);
        }
        if (!empty(_get('testSms'))) {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/app'), 'e', 'You cannot perform this action in Demo mode');
            }
            $result = Message::sendSMS(_get('testSms'), 'PHPNuxBill Test SMS');
            r2(getUrl('settings/app'), 's', 'Test SMS has been send<br>Result: ' . $result);
        }
        if (!empty(_get('testEmail'))) {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/app'), 'e', 'You cannot perform this action in Demo mode');
            }
            Message::sendEmail(_get('testEmail'), 'PHPNuxBill Test Email', 'PHPNuxBill Test Email Body');
            r2(getUrl('settings/app'), 's', 'Test Email has been send');
        }
        if (!empty(_get('testTg'))) {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/app'), 'e', 'You cannot perform this action in Demo mode');
            }
            $result = Message::sendTelegram('PHPNuxBill Test Telegram');
            r2(getUrl('settings/app'), 's', 'Test Telegram has been send<br>Result: ' . $result);
        }

        $UPLOAD_URL_PATH = str_replace($root_path, '', $UPLOAD_PATH);
        if (file_exists($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo.png')) {
            $logo = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'logo.png?' . time();
        } else {
            $logo = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'logo.default.png';
        }
        $ui->assign('logo', $logo);
        $ui->assign('site_favicon', File::favicon());
        $ui->assign('webapp_https', stripos(APP_URL, 'https://') === 0);
        $ui->assign('app_icon', File::appleTouchIcon());
        $ui->assign('app_icon_custom', File::hasAppIcon());
        $ui->assign('site_favicon_custom', is_file($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'favicon.png') || is_file($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'favicon.ico'));

        if (!empty($config['login_page_logo']) && file_exists($UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . $config['login_page_logo'])) {
            $login_logo = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . $config['login_page_logo'];
        } elseif (file_exists($UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'login-logo.png')) {
            $login_logo = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'login-logo.png';
        } else {
            $login_logo = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'login-logo.default.png';
        }

        if (!empty($config['login_page_wallpaper']) && file_exists($UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . $config['login_page_wallpaper'])) {
            $wallpaper = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . $config['login_page_wallpaper'];
        } elseif (file_exists($UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'wallpaper.png')) {
            $wallpaper = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'wallpaper.png';
        } else {
            $wallpaper = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'wallpaper.default.png';
        }

        if (!empty($config['login_page_favicon']) && file_exists($UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . $config['login_page_favicon'])) {
            $favicon = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . $config['login_page_favicon'];
        } elseif (file_exists($UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'favicon.png')) {
            $favicon = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'favicon.png';
        } else {
            $favicon = $UPLOAD_URL_PATH . DIRECTORY_SEPARATOR . 'favicon.default.png';
        }

        $ui->assign('login_logo', $login_logo);
        $ui->assign('wallpaper', $wallpaper);
        $ui->assign('favicon', $favicon);

        $themes = [];
        $files = scandir('ui/themes/');
        foreach ($files as $file) {
            if (is_dir('ui/themes/' . $file) && !in_array($file, ['.', '..'])) {
                $themes[] = $file;
            }
        }

        $template_files = glob('ui/ui/customer/login-custom-*.tpl');
        $templates = [];

        foreach ($template_files as $file) {
            $parts = explode('-', basename($file, '.tpl'));
            $template_identifier = $parts[2] ?? 'unknown';
            $templates[] = [
                'filename' => basename($file),
                'value' => $template_identifier,
                'name' => str_replace('_', ' ', ucfirst($template_identifier))
            ];
        }

        $r = ORM::for_table('tbl_routers')->find_many();
        $ui->assign('r', $r);
        if (function_exists("shell_exec")) {
            $which = stripos(php_uname('s'), "Win") === 0 ? 'where' : 'which';
            $php = trim(shell_exec("$which php"));
            if (empty($php)) {
                $php = 'php';
            }
        } else {
            $php = 'php';
        }
        if (empty($config['api_key'])) {
            $config['api_key'] = sha1(uniqid(rand(), true));
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'api_key')->find_one();
            if ($d) {
                $d->value = $config['api_key'];
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'api_key';
                $d->value = $config['api_key'];
                $d->save();
            }
        }
        if (empty($config['mikrotik_sms_command'])) {
            $config['mikrotik_sms_command'] = "/tool sms send";
        }
        $ui->assign('template_files', $templates);
        $ui->assign('_c', $config);
        $ui->assign('php', $php);
        $ui->assign('dir', str_replace('controllers', '', __DIR__));
        $ui->assign('themes', $themes);
        run_hook('view_app_settings'); #HOOK
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_title', Lang::T('Settings'));
        // Routely (an optional plugin, its own repository): the SMS and WhatsApp tabs say whether it is installed and sending
        $ours = function ($url) {
            return function_exists('routely_is_ours') && routely_is_ours((string) $url);
        };
        // A Routely address left behind without the plugin (its folder deleted by hand, so its uninstall step did not put the old
        // address back): messages still go out through Routely. The same test as the plugin's uninstall.php.
        $leftover = function ($url) {
            $url = (string) $url;
            return !function_exists('routely') && strpos($url, '/v1/') !== false && stripos($url, 'routely') !== false;
        };
        $ui->assign('routely', [
            'installed' => function_exists('routely'),
            'sms' => $ours($config['sms_url'] ?? ''),
            'wa' => $ours($config['wa_url'] ?? ''),
            'sms_orphan' => $leftover($config['sms_url'] ?? ''),
            'wa_orphan' => $leftover($config['wa_url'] ?? ''),
        ]);
        $ui->display('admin/settings/app.tpl');
        break;

    case 'app-post':

        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/app'), 'e', 'You cannot perform this action in Demo mode');
        }

        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $csrf_token = _post('csrf_token');

        if (!Csrf::check($csrf_token)) {
            r2(getUrl('settings/app'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $company = _post('CompanyName');
        $custom_tax_rate = filter_var(_post('custom_tax_rate'), FILTER_SANITIZE_SPECIAL_CHARS);
        if (preg_match('/[^0-9.]/', $custom_tax_rate)) {
            r2(getUrl('settings/app'), 'e', 'Special characters are not allowed in tax rate');
            die();
        }
        // days of finished RADIUS REST sessions kept in rad_acct (0 = all), removed by cron.php. Checked before any file is replaced:
        // a refused form changes nothing (the logo included)
        if (isset($_POST['frrest_keep_days'])) {
            // the whole value must be a whole number from 0 to 3650: anything else (a larger one too, rather than quietly saving
            // 3650 in its place) is refused and the saved value left as it is
            if (is_string($_POST['frrest_keep_days']) && preg_match('/^\s*\d{1,6}\s*$/', $_POST['frrest_keep_days'])
                && (int) $_POST['frrest_keep_days'] <= 3650) {
                $_POST['frrest_keep_days'] = (string) (int) $_POST['frrest_keep_days'];
            } else {
                r2(getUrl('settings/app'), 'e', Lang::T('Keep Finished Sessions must be a whole number of days, 0 to 3650'));
            }
        }
        // data usage (DataUsage): days kept and seconds per router, whole numbers in range, checked as the one above
        foreach (['data_usage_keep_days' => [0, 3650, 'Keep Data Usage must be a whole number of days, 0 to 3650'],
            'data_usage_timeout' => [5, 60, 'Time Limit per Router must be a whole number of seconds, 5 to 60']] as $key => [$min, $max, $msg]) {
            if (isset($_POST[$key])) {
                $n = $_POST[$key];
                if (!is_string($n) || !preg_match('/^\s*\d{1,6}\s*$/', $n) || (int) $n < $min || (int) $n > $max) {
                    r2(getUrl('settings/app'), 'e', Lang::T($msg));
                }
                $_POST[$key] = (string) (int) $n;
            }
        }
        if (isset($_POST['data_usage'])) {
            $_POST['data_usage'] = $_POST['data_usage'] === 'no' ? 'no' : 'yes';
        }
        if (isset($_POST['tax_auto_renewal'])) {
            $_POST['tax_auto_renewal'] = $_POST['tax_auto_renewal'] === 'yes' ? 'yes' : 'no';
        }
        // the app bar colours, light and dark (browser bar, installed app): #rrggbb, or empty for none. Checked here, before any
        // file is replaced
        foreach (['theme_color', 'theme_color_dark'] as $key) {
            if (isset($_POST[$key])) {
                $tc = strtolower(trim((string) $_POST[$key]));
                if ($tc !== '' && !preg_match('/^#[0-9a-f]{6}$/', $tc)) {
                    r2(getUrl('settings/app'), 'e', Lang::T('The app bar colour must be written as #RRGGBB, for example #4f46e5, or left empty'));
                }
                $_POST[$key] = $tc;
            }
        }
        run_hook('save_settings'); #HOOK
        // the site's favicon (every page) and the app icon (Settings > Web App; none: made from the favicon): a new one replaces
        // it, or "remove" goes back to the default. Neither is a setting. Both are checked and staged here, and put in place
        // together only once the rest of the form has passed (see commitIcons below), so a refused form changes neither
        $iconPlans = [];
        register_shutdown_function(function () use (&$iconPlans) {
            File::discardIcons($iconPlans); // a refused form (r2() ends the request) leaves no temporary files
        });
        foreach ([
            'favicon' => [Lang::T('The favicon could not be uploaded, try again.'), 'File::stageFavicon', 'File::faviconRemoval'],
            'app_icon' => [Lang::T('The app icon could not be uploaded, try again.'), 'File::stageAppIcon', 'File::appIconRemoval'],
        ] as $field => [$retry, $stage, $removal]) {
            if (!empty($_FILES[$field]['name'])) {
                $plan = is_uploaded_file($_FILES[$field]['tmp_name'])
                    ? call_user_func($stage, $_FILES[$field]['tmp_name'], $_FILES[$field]['name'])
                    : $retry;
                if (!is_array($plan)) {
                    r2(getUrl('settings/app'), 'e', $plan);
                }
                $iconPlans[] = $plan;
            } elseif (!empty($_POST[$field . '_remove'])) {
                $iconPlans[] = call_user_func($removal);
            }
            unset($_POST[$field . '_remove']);
        }
        // the logo is staged with the icons (a .part file next to it) and put in place by the same commit, so a form refused by any
        // check, an icon's included, keeps the logo it had
        if (!empty($_FILES['logo']['name'])) {
            if (!function_exists('imagecreatetruecolor')) {
                r2(getUrl('settings/app'), 'e', 'PHP GD is not installed');
            }
            $logoPart = $UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo.png.' . bin2hex(random_bytes(4)) . '.part';
            $iconPlans[] = ['put' => ['logo.png' => $logoPart], 'remove' => []]; // listed first: discarded at shutdown if refused
            if (!is_uploaded_file($_FILES['logo']['tmp_name'])
                || !File::resizeCropImage($_FILES['logo']['tmp_name'], $logoPart, 1078, 200, 100)) {
                r2(getUrl('settings/app'), 'e', Lang::T('Logo must be a JPG, JPEG, or PNG image.'));
            }
            if (file_exists($_FILES['logo']['tmp_name']))
                unlink($_FILES['logo']['tmp_name']);
        }
        if ($_POST['general'] && $company == '') {
            r2(getUrl('settings/app'), 'e', Lang::T('All field is required'));
        } else {
            if ($radius_enable) {
                try {
                    require_once $DEVICE_PATH . DIRECTORY_SEPARATOR . "Radius.php";
                    (new Radius())->getTableNas()->find_many();
                } catch (Exception $e) {
                    $ui->assign("error_title", "RADIUS Error");
                    $ui->assign("error_message", "Radius table not found.<br><br>" .
                        $e->getMessage() .
                        "<br><br>Download <a href=\"https://raw.githubusercontent.com/hotspotbilling/phpnuxbill/Development/install/radius.sql\">here</a> or <a href=\"https://raw.githubusercontent.com/hotspotbilling/phpnuxbill/master/install/radius.sql\">here</a> and import it to database.<br><br>Check config.php for radius connection details");
                    $ui->display('admin/error.tpl');
                    die();
                }
            }
            // Save all settings including tax system
            $_POST['man_fields_email'] = isset($_POST['man_fields_email']) ? 'yes' : 'no';
            $_POST['man_fields_fname'] = isset($_POST['man_fields_fname']) ? 'yes' : 'no';
            $_POST['man_fields_address'] = isset($_POST['man_fields_address']) ? 'yes' : 'no';
            $_POST['man_fields_custom'] = isset($_POST['man_fields_custom']) ? 'yes' : 'no';
            $enable_session_timeout = isset($_POST['enable_session_timeout']) ? 1 : 0;
            $_POST['enable_session_timeout'] = $enable_session_timeout;
            // RADIUS REST interim-update window (minutes, 0 = off), read by cron.php
            // the former REST-only stale minutes are now Clear Stale Sessions (the form shows them there, so they are carried
            // over): once that is saved, the old setting is retired so the two can never disagree
            // only an explicit choice retires it: Yes, or No after it was Yes. A site still on the legacy minutes that saves an
            // unrelated setting (the form posts No for it) keeps its 20-minute REST-only behaviour
            $csPosted = (string) ($_POST['clear_stale_sessions'] ?? '');
            // "REST only (legacy)" is only offered while the site is still on the legacy minutes (as app.tpl decides it). A form
            // opened before Yes or No was saved elsewhere still posts it: its cleanup fields are then ignored, so it can neither
            // bring the retired minutes back nor change the timeout that is now in use
            $csLegacyNow = (string) ($config['clear_stale_sessions'] ?? '') !== '1' && (int) ($config['frrest_interim_update'] ?? 0) > 0;
            if ($csPosted === 'legacy' && !$csLegacyNow) {
                unset($_POST['clear_stale_sessions'], $_POST['stale_session_timeout'], $_POST['frrest_interim_update'], $_POST['clear_stale_touched']);
                $csPosted = '';
            }
            if ($csPosted === 'legacy') {
                // "REST only (legacy)": the former REST-only minutes stay in use; the new setting is not saved as that word. The
                // timeout field shows those minutes, so an edit of it is saved to them (MySQL sessions stay untouched, as before),
                // and the new timeout keeps its own value
                $_POST['clear_stale_sessions'] = '0';
                if (isset($_POST['stale_session_timeout'])) {
                    $legacyMinutes = is_string($_POST['stale_session_timeout']) ? (int) trim($_POST['stale_session_timeout']) : 0;
                    if ($legacyMinutes >= 1) {
                        $_POST['frrest_interim_update'] = (string) min(RadiusSessions::MAX_STALE_MINUTES, $legacyMinutes);
                    }
                    unset($_POST['stale_session_timeout']);
                }
            }
            // "touched": the administrator changed this field in the form, so a No over the legacy minutes retires them too
            $csTouched = (string) ($_POST['clear_stale_touched'] ?? '') === '1';
            unset($_POST['clear_stale_touched']);
            if ($csPosted === '1' || ($csPosted === '0' && ((string) ($config['clear_stale_sessions'] ?? '') === '1' || $csTouched))) {
                $_POST['frrest_interim_update'] = '0';
            }
            // an empty, zero or negative timeout falls back to 10 minutes, as RadiusSessions::staleMinutes() reads it
            if (isset($_POST['stale_session_timeout'])) {
                $staleMinutes = is_string($_POST['stale_session_timeout']) ? (int) trim($_POST['stale_session_timeout']) : 0;
                $_POST['stale_session_timeout'] = (string) ($staleMinutes < 1 ? 10 : min(RadiusSessions::MAX_STALE_MINUTES, $staleMinutes));
            }
            if (isset($_POST['radius_rest_log_all'])) {
                $_POST['radius_rest_log_all'] = $_POST['radius_rest_log_all'] === '1' ? '1' : '0';
            }
            // Captcha: which logins are protected, one check box each
            $_POST['captcha_on_admin'] = isset($_POST['captcha_on_admin']) ? 'yes' : 'no';
            $_POST['captcha_on_customer'] = isset($_POST['captcha_on_customer']) ? 'yes' : 'no';
            $_POST['captcha_on_plugin'] = isset($_POST['captcha_on_plugin']) ? 'yes' : 'no';
            if (isset($_POST['turnstile_site_key'])) $_POST['turnstile_site_key'] = trim($_POST['turnstile_site_key']);
            if (isset($_POST['turnstile_secret_key'])) $_POST['turnstile_secret_key'] = trim($_POST['turnstile_secret_key']);
            if (isset($_POST['recaptcha_site_key'])) $_POST['recaptcha_site_key'] = trim($_POST['recaptcha_site_key']);
            if (isset($_POST['recaptcha_secret_key'])) $_POST['recaptcha_secret_key'] = trim($_POST['recaptcha_secret_key']);
            $_POST['notification_reminder_1day'] = isset($_POST['notification_reminder_1day']) ? 'yes' : 'no';
            $_POST['notification_reminder_3days'] = isset($_POST['notification_reminder_3days']) ? 'yes' : 'no';
            $_POST['notification_reminder_7days'] = isset($_POST['notification_reminder_7days']) ? 'yes' : 'no';
            //expired notification
            $_POST['user_notification_expired_sms'] = isset($_POST['user_notification_expired_sms']) ? '1' : '0';
            $_POST['user_notification_expired_wa'] = isset($_POST['user_notification_expired_wa']) ? '1' : '0';
            $_POST['user_notification_expired_email'] = isset($_POST['user_notification_expired_email']) ? '1' : '0';
            $_POST['user_notification_expired_inbox'] = isset($_POST['user_notification_expired_inbox']) ? '1' : '0';
            $_POST['user_notification_expired_push'] = isset($_POST['user_notification_expired_push']) ? '1' : '0';
            //payment notification
            $_POST['user_notification_payment_sms'] = isset($_POST['user_notification_payment_sms']) ? '1' : '0';
            $_POST['user_notification_payment_wa'] = isset($_POST['user_notification_payment_wa']) ? '1' : '0';
            $_POST['user_notification_payment_email'] = isset($_POST['user_notification_payment_email']) ? '1' : '0';
            $_POST['user_notification_payment_inbox'] = isset($_POST['user_notification_payment_inbox']) ? '1' : '0';
            $_POST['user_notification_payment_push'] = isset($_POST['user_notification_payment_push']) ? '1' : '0';
            //reminder notification
            $_POST['user_notification_reminder_sms'] = isset($_POST['user_notification_reminder_sms']) ? '1' : '0';
            $_POST['user_notification_reminder_wa'] = isset($_POST['user_notification_reminder_wa']) ? '1' : '0';
            $_POST['user_notification_reminder_email'] = isset($_POST['user_notification_reminder_email']) ? '1' : '0';
            $_POST['user_notification_reminder_inbox'] = isset($_POST['user_notification_reminder_inbox']) ? '1' : '0';
            $_POST['user_notification_reminder_push'] = isset($_POST['user_notification_reminder_push']) ? '1' : '0';

            // Login page post
            $login_page_title = _post('login_page_head');
            $login_page_description = _post('login_page_description');
            $login_Page_template = _post('login_Page_template');
            $login_page_type = _post('login_page_type');
            $csrf_token = _post('csrf_token');

            if (!Csrf::check($csrf_token)) {
                r2(getUrl('settings/app'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
            }

            if ($login_page_type == 'custom' && (empty($login_Page_template) || empty($login_page_title) || empty($login_page_description))) {
                r2(getUrl('settings/app'), 'e', 'Please fill all required fields');
                return;
            }

            if (strlen($login_page_title) > 25) {
                r2(getUrl('settings/app'), 'e', 'Login page title must not exceed 25 characters');
                return;
            }
            if (strlen($login_page_description) > 100) {
                r2(getUrl('settings/app'), 'e', 'Login page description must not exceed 50 characters');
                return;
            }

            $image_paths = [];
            $allowed_types = ['image/jpeg', 'image/png'];

            if ($_FILES['login_page_favicon']['name'] != '') {
                $favicon_type = $_FILES['login_page_favicon']['type'];
                if (in_array($favicon_type, $allowed_types) && preg_match('/\.(jpg|jpeg|png)$/i', $_FILES['login_page_favicon']['name'])) {
                    $extension = pathinfo($_FILES['login_page_favicon']['name'], PATHINFO_EXTENSION);
                    $favicon_path = $UPLOAD_PATH . DIRECTORY_SEPARATOR . uniqid('favicon_') . '.' . $extension;
                    File::resizeCropImage($_FILES['login_page_favicon']['tmp_name'], $favicon_path, 16, 16, 100);
                    $_POST['login_page_favicon'] = basename($favicon_path); // Save dynamic file name
                    if (file_exists($_FILES['login_page_favicon']['tmp_name']))
                        unlink($_FILES['login_page_favicon']['tmp_name']);
                } else {
                    r2(getUrl('settings/app'), 'e', 'Favicon must be a JPG, JPEG, or PNG image.');
                }
            }

            if ($_FILES['login_page_wallpaper']['name'] != '') {
                $wallpaper_type = $_FILES['login_page_wallpaper']['type'];
                if (in_array($wallpaper_type, $allowed_types) && preg_match('/\.(jpg|jpeg|png)$/i', $_FILES['login_page_wallpaper']['name'])) {
                    $extension = pathinfo($_FILES['login_page_wallpaper']['name'], PATHINFO_EXTENSION);
                    $wallpaper_path = $UPLOAD_PATH . DIRECTORY_SEPARATOR . uniqid('wallpaper_') . '.' . $extension;
                    File::resizeCropImage($_FILES['login_page_wallpaper']['tmp_name'], $wallpaper_path, 1920, 1080, 100);
                    $_POST['login_page_wallpaper'] = basename($wallpaper_path); // Save dynamic file name
                    if (file_exists($_FILES['login_page_wallpaper']['tmp_name']))
                        unlink($_FILES['login_page_wallpaper']['tmp_name']);
                } else {
                    r2(getUrl('settings/app'), 'e', 'Wallpaper must be a JPG, JPEG, or PNG image.');
                }
            }

            if ($_FILES['login_page_logo']['name'] != '') {
                $logo_type = $_FILES['login_page_logo']['type'];
                if (in_array($logo_type, $allowed_types) && preg_match('/\.(jpg|jpeg|png)$/i', $_FILES['login_page_logo']['name'])) {
                    $extension = pathinfo($_FILES['login_page_logo']['name'], PATHINFO_EXTENSION);
                    $logo_path = $UPLOAD_PATH . DIRECTORY_SEPARATOR . uniqid('logo_') . '.' . $extension;
                    File::resizeCropImage($_FILES['login_page_logo']['tmp_name'], $logo_path, 300, 60, 100);
                    $_POST['login_page_logo'] = basename($logo_path); // Save dynamic file name
                    if (file_exists($_FILES['login_page_logo']['tmp_name']))
                        unlink($_FILES['login_page_logo']['tmp_name']);
                } else {
                    r2(getUrl('settings/app'), 'e', 'Logo must be a JPG, JPEG, or PNG image.');
                }
            }
            if ($iconPlans && !File::commitIcons($iconPlans)) {
                r2(getUrl('settings/app'), 'e', Lang::T('The logo and icons could not be saved: check that system/uploads is writable.'));
            }
            $iconPlans = [];
            foreach ($_POST as $key => $value) {
                $d = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
                if ($d) {
                    $d->value = $value;
                    $d->save();
                } else {
                    $d = ORM::for_table('tbl_appconfig')->create();
                    $d->setting = $key;
                    $d->value = $value;
                    $d->save();
                }
            }
            _log('[' . $admin['username'] . ']: ' . Lang::T('Settings Saved Successfully'), $admin['user_type'], $admin['id']);

            r2(getUrl('settings/app'), 's', Lang::T('Settings Saved Successfully'));
        }
        break;

    case 'localisation':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $folders = [];
        $files = scandir('system/lan/');
        foreach ($files as $file) {
            if (is_file('system/lan/' . $file) && !in_array($file, ['index.html', 'country.json', '.DS_Store'])) {
                $file = str_replace(".json", "", $file);
                $folders[$file] = '';
            }
        }
        $ui->assign('lani', $folders);
        $lans = Lang::getIsoLang();
        foreach ($lans as $lan => $val) {
            if (isset($folders[$lan])) {
                unset($lans[$lan]);
            }
        }
        $ui->assign('lan', $lans);
        $timezonelist = Timezone::timezoneList();
        $ui->assign('tlist', $timezonelist);
        $ui->assign('xjq', ' $("#tzone").select2(); ');
        run_hook('view_localisation'); #HOOK
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_title', Lang::T('Localisation'));
        $ui->display('admin/settings/localisation.tpl');
        break;

    case 'localisation-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/localisation'), 'e', 'You cannot perform this action in Demo mode');
        }
        $csrf_token = _post('csrf_token');
        if (!Csrf::check($csrf_token)) {
            r2(getUrl('settings/localisation'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $tzone = _post('tzone');
        $date_format = _post('date_format');
        $country_code_phone = _post('country_code_phone');
        $lan = _post('lan');
        run_hook('save_localisation'); #HOOK
        if ($tzone == '' or $date_format == '' or $lan == '') {
            r2(getUrl('settings/localisation'), 'e', Lang::T('All field is required'));
        } else {
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'timezone')->find_one();
            $d->value = $tzone;
            $d->save();

            $d = ORM::for_table('tbl_appconfig')->where('setting', 'date_format')->find_one();
            $d->value = $date_format;
            $d->save();

            $dec_point = $_POST['dec_point'];
            if (strlen($dec_point) == '1') {
                $d = ORM::for_table('tbl_appconfig')->where('setting', 'dec_point')->find_one();
                $d->value = $dec_point;
                $d->save();
            }

            $thousands_sep = $_POST['thousands_sep'];
            if (strlen($thousands_sep) == '1') {
                $d = ORM::for_table('tbl_appconfig')->where('setting', 'thousands_sep')->find_one();
                $d->value = $thousands_sep;
                $d->save();
            }

            $d = ORM::for_table('tbl_appconfig')->where('setting', 'country_code_phone')->find_one();
            if ($d) {
                $d->value = $country_code_phone;
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'country_code_phone';
                $d->value = $country_code_phone;
                $d->save();
            }

            $d = ORM::for_table('tbl_appconfig')->where('setting', 'radius_plan')->find_one();
            if ($d) {
                $d->value = _post('radius_plan');
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'radius_plan';
                $d->value = _post('radius_plan');
                $d->save();
            }
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'hotspot_plan')->find_one();
            if ($d) {
                $d->value = _post('hotspot_plan');
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'hotspot_plan';
                $d->value = _post('hotspot_plan');
                $d->save();
            }
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'pppoe_plan')->find_one();
            if ($d) {
                $d->value = _post('pppoe_plan');
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'pppoe_plan';
                $d->value = _post('pppoe_plan');
                $d->save();
            }
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'vpn_plan')->find_one();
            if ($d) {
                $d->value = _post('vpn_plan');
                $d->save();
            } else {
                $d = ORM::for_table('tbl_appconfig')->create();
                $d->setting = 'vpn_plan';
                $d->value = _post('vpn_plan');
                $d->save();
            }

            $currency_code = $_POST['currency_code'];
            $d = ORM::for_table('tbl_appconfig')->where('setting', 'currency_code')->find_one();
            $d->value = $currency_code;
            $d->save();

            $d = ORM::for_table('tbl_appconfig')->where('setting', 'language')->find_one();
            $d->value = $lan;
            $d->save();
            _log('[' . $admin['username'] . ']: ' . 'Settings Saved Successfully', $admin['user_type'], $admin['id']);
            r2(getUrl('settings/localisation'), 's', 'Settings Saved Successfully');
        }
        break;

    case 'users':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $search = _req('search');
        if ($search != '') {
            if ($admin['user_type'] == 'SuperAdmin') {
                $query = ORM::for_table('tbl_users')
                    ->where_like('username', '%' . $search . '%')
                    ->order_by_asc('id');
                $d = Paginator::findMany($query, ['search' => $search]);
            } else if ($admin['user_type'] == 'Admin') {
                $query = ORM::for_table('tbl_users')
                    ->where_like('username', '%' . $search . '%')->where_any_is([
                        ['user_type' => 'Report'],
                        ['user_type' => 'Agent'],
                        ['user_type' => 'Sales'],
                        ['user_type' => 'Asset'],
                        ['user_type' => 'Support'],
                        ['id' => $admin['id']]
                    ])->order_by_asc('id');
                $d = Paginator::findMany($query, ['search' => $search]);
            } else {
                $query = ORM::for_table('tbl_users')
                    ->where_like('username', '%' . $search . '%')
                    ->where_any_is([
                        ['id' => $admin['id']],
                        ['root' => $admin['id']]
                    ])->order_by_asc('id');
                $d = Paginator::findMany($query, ['search' => $search]);
            }
        } else {
            if ($admin['user_type'] == 'SuperAdmin') {
                $query = ORM::for_table('tbl_users')->order_by_asc('id');
                $d = Paginator::findMany($query);
            } else if ($admin['user_type'] == 'Admin') {
                $query = ORM::for_table('tbl_users')->where_any_is([
                    ['user_type' => 'Report'],
                    ['user_type' => 'Agent'],
                    ['user_type' => 'Sales'],
                    ['user_type' => 'Asset'],
                    ['user_type' => 'Support'],
                    ['id' => $admin['id']]
                ])->order_by_asc('id');
                $d = Paginator::findMany($query);
            } else {
                $query = ORM::for_table('tbl_users')
                    ->where_any_is([
                        ['id' => $admin['id']],
                        ['root' => $admin['id']]
                    ])->order_by_asc('id');
                $d = Paginator::findMany($query);
            }
        }
        $admins = [];
        foreach ($d as $k) {
            if (!empty($k['root'])) {
                $admins[] = $k['root'];
            }
        }
        if (count($admins) > 0) {
            $adms = ORM::for_table('tbl_users')->where_in('id', $admins)->findArray();
            unset($admins);
            foreach ($adms as $adm) {
                $admins[$adm['id']] = $adm['fullname'];
            }
        }
        $ui->assign('admins', $admins);
        $ui->assign('d', $d);
        $ui->assign('search', $search);
        run_hook('view_list_admin'); #HOOK
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_title', Lang::T('Administrator Users'));
        $ui->display('admin/admin/list.tpl');
        break;

    case 'users-add':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_title', Lang::T('Add User'));
        $ui->assign('agents', ORM::for_table('tbl_users')->where('user_type', 'Agent')->find_many());
        $ui->display('admin/admin/add.tpl');
        break;
    case 'users-view':
        $ui->assign('_title', Lang::T('Edit User'));
        $id = $routes['2'];
        if (empty($id)) {
            $id = $admin['id'];
        }
        $d = null;
        //allow see himself
        if ($admin['id'] == $id) {
            $d = ORM::for_table('tbl_users')->where('id', $id)->find_array()[0];
        } else {
            if (in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
                // Super Admin can see anyone
                $d = ORM::for_table('tbl_users')->where('id', $id)->find_array()[0];
            } else if ($admin['user_type'] == 'Agent') {
                // Agent can see only the Sales accounts under them
                $d = ORM::for_table('tbl_users')->where('root', $admin['id'])->where('id', $id)->find_array()[0] ?? null;
            }
        }
        if ($d) {
            run_hook('view_edit_admin'); #HOOK
            if ($d['user_type'] == 'Sales') {
                $ui->assign('agent', ORM::for_table('tbl_users')->where('id', $d['root'])->find_array()[0]);
            }
            $ui->assign('d', $d);
            $ui->assign('_title', $d['username'] . ' ' . 'Details');
            $csrf_token = Csrf::generateAndStoreToken();
            $ui->assign('csrf_token', $csrf_token);
            $ui->display('admin/admin/view.tpl');
        } else {
            r2(getUrl('settings/users'), 'e', Lang::T('Account Not Found'));
        }
        break;
    case 'users-edit':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $id = $routes['2'];
        if (empty($id)) {
            $id = $admin['id'];
        }
        if ($admin['id'] == $id) {
            $d = ORM::for_table('tbl_users')->find_one($id);
        } else {
            if ($admin['user_type'] == 'SuperAdmin') {
                $d = ORM::for_table('tbl_users')->find_one($id);
                $ui->assign('agents', ORM::for_table('tbl_users')->where('user_type', 'Agent')->find_many());
            } else if ($admin['user_type'] == 'Admin') {
                $d = ORM::for_table('tbl_users')->where_any_is([
                    ['user_type' => 'Report'],
                    ['user_type' => 'Agent'],
                    ['user_type' => 'Sales'],
                    ['user_type' => 'Asset'],
                    ['user_type' => 'Support'],
                ])->find_one($id);
                $ui->assign('agents', ORM::for_table('tbl_users')->where('user_type', 'Agent')->find_many());
            } else {
                // Agent cannot move Sales to other Agent
                $ui->assign('agents', ORM::for_table('tbl_users')->where('id', $admin['id'])->find_many());
                $d = ORM::for_table('tbl_users')->where('root', $admin['id'])->find_one($id);
            }
        }
        if ($d) {
            if (isset($routes['3']) && $routes['3'] == 'deletePhoto') {
                if ($d['photo'] != '' && strpos($d['photo'], 'default') === false) {
                    if (file_exists($UPLOAD_PATH . $d['photo']) && strpos($d['photo'], 'default') === false) {
                        unlink($UPLOAD_PATH . $d['photo']);
                        if (file_exists($UPLOAD_PATH . $d['photo'] . '.thumb.jpg')) {
                            unlink($UPLOAD_PATH . $d['photo'] . '.thumb.jpg');
                        }
                    }
                    $d->photo = '/admin.default.png';
                    $d->save();
                    $ui->assign('notify_t', 's');
                    $ui->assign('notify', 'You have successfully deleted the photo');
                } else {
                    $ui->assign('notify_t', 'e');
                    $ui->assign('notify', 'No photo found to delete');
                }
            }
            $ui->assign('id', $id);
            $ui->assign('d', $d);
            run_hook('view_edit_admin'); #HOOK
            $csrf_token = Csrf::generateAndStoreToken();
            $ui->assign('csrf_token', $csrf_token);
            $ui->assign('_title', Lang::T('Edit') . ' ' . $d['username']);
            $ui->display('admin/admin/edit.tpl');
        } else {
            r2(getUrl('settings/users'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'users-delete':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/users'), 'e', 'You cannot perform this action in Demo mode');
        }
        // a form post with the CSRF token: a plain link could be followed by another site
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::sameOrigin() || !Csrf::check(_post('csrf_token'))) {
            r2(getUrl('settings/users'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $id = $routes['2'];
        if (($admin['id']) == $id) {
            r2(getUrl('settings/users'), 'e', 'Sorry You can\'t delete yourself');
        }
        if ($admin['user_type'] == 'SuperAdmin') {
            $d = ORM::for_table('tbl_users')->find_one($id);
        } else {
            // an Admin removes the accounts below them, never an Admin or SuperAdmin
            $d = ORM::for_table('tbl_users')->where_in('user_type', $assignableTypes('Admin'))->find_one($id);
        }
        if ($d) {
            run_hook('delete_admin'); #HOOK
            $d->delete();
            r2(getUrl('settings/users'), 's', Lang::T('User deleted Successfully'));
        } else {
            r2(getUrl('settings/users'), 'e', Lang::T('Account Not Found'));
        }
        break;

    case 'users-post':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin', 'Agent'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/users-add'), 'e', 'You cannot perform this action in Demo mode');
        }
        $csrf_token = _post('csrf_token');
        // the origin is checked too: the CSRF setting can be off, and staff accounts must not be made from another site
        if (!Csrf::sameOrigin() || !Csrf::check($csrf_token)) {
            r2(getUrl('settings/users-add'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $username = _post('username');
        $fullname = _post('fullname');
        $password = _post('password');
        $user_type = _post('user_type');
        $phone = _post('phone');
        $email = _post('email');
        $city = _post('city');
        $subdistrict = _post('subdistrict');
        $ward = _post('ward');
        $send_notif = _post('send_notif');
        $root = _post('root');
        $msg = '';
        if (!in_array($user_type, $assignableTypes($admin['user_type']), true)) {
            $msg .= Lang::T('You do not have permission to assign this user type') . '<br>';
        }
        if (Validator::Length($username, 45, 2) == false) {
            $msg .= Lang::T('Username should be between 3 to 45 characters') . '<br>';
        }
        if (Validator::Length($fullname, 45, 2) == false) {
            $msg .= Lang::T('Full Name should be between 3 to 45 characters') . '<br>';
        }
        if (!Validator::Length($password, 1000, 5)) {
            $msg .= Lang::T('Password should be minimum 6 characters') . '<br>';
        }

        $d = ORM::for_table('tbl_users')->where('username', $username)->find_one();
        if ($d) {
            $msg .= Lang::T('Account already axist') . '<br>';
        }
        $date_now = date("Y-m-d H:i:s");
        run_hook('add_admin'); #HOOK
        if ($msg == '') {
            $passwordC = Password::_crypt($password);
            $d = ORM::for_table('tbl_users')->create();
            $d->username = $username;
            $d->fullname = $fullname;
            $d->password = $passwordC;
            $d->user_type = $user_type;
            $d->phone = $phone;
            $d->email = $email;
            $d->city = $city;
            $d->subdistrict = $subdistrict;
            $d->ward = $ward;
            $d->status = 'Active';
            $d->creationdate = $date_now;
            if ($admin['user_type'] == 'Agent') {
                // Prevent hacking from form
                $d->root = $admin['id'];
            } else if ($user_type == 'Sales') {
                $d->root = $root;
            }
            $d->save();

            if ($send_notif == 'wa') {
                Message::sendWhatsapp(Lang::phoneFormat($phone), Lang::T('Hello, Your account has been created successfully.') . "\nUsername: $username\nPassword: $password\n\n" . $config['CompanyName']);
            } else if ($send_notif == 'sms') {
                Message::sendSMS($phone, Lang::T('Hello, Your account has been created successfully.') . "\nUsername: $username\nPassword: $password\n\n" . $config['CompanyName']);
            }

            _log('[' . $admin['username'] . ']: ' . "Created $user_type <b>$username</b>", $admin['user_type'], $admin['id']);
            r2(getUrl('settings/users'), 's', Lang::T('Account Created Successfully'));
        } else {
            r2(getUrl('settings/users-add'), 'e', $msg);
        }
        break;

    case 'users-edit-post':
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/users-edit/'), 'e', 'You cannot perform this action in Demo mode');
        }
        $csrf_token = _post('csrf_token');
        if (!Csrf::sameOrigin() || !Csrf::check($csrf_token)) {
            r2(getUrl('settings/users-edit/'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        $username = _post('username');
        $fullname = _post('fullname');
        $password = _post('password');
        $cpassword = _post('cpassword');
        $user_type = _post('user_type');
        $phone = _post('phone');
        $email = _post('email');
        $city = _post('city');
        $subdistrict = _post('subdistrict');
        $ward = _post('ward');
        $status = _post('status');
        $root = _post('root');
        $msg = '';
        if (Validator::Length($username, 45, 2) == false) {
            $msg .= Lang::T('Username should be between 3 to 45 characters') . '<br>';
        }
        if (Validator::Length($fullname, 45, 2) == false) {
            $msg .= Lang::T('Full Name should be between 3 to 45 characters') . '<br>';
        }
        if ($password != '') {
            if (!Validator::Length($password, 1000, 5)) {
                $msg .= Lang::T('Password should be minimum 6 characters') . '<br>';
            }
            if ($password != $cpassword) {
                $msg .= Lang::T('Passwords does not match') . '<br>';
            }
        }

        $id = _post('id');
        if ($admin['id'] == $id) {
            $d = ORM::for_table('tbl_users')->find_one($id);
        } else {
            if ($admin['user_type'] == 'SuperAdmin') {
                $d = ORM::for_table('tbl_users')->find_one($id);
            } else if ($admin['user_type'] == 'Admin') {
                $d = ORM::for_table('tbl_users')->where_any_is([
                    ['user_type' => 'Report'],
                    ['user_type' => 'Agent'],
                    ['user_type' => 'Sales'],
                    ['user_type' => 'Asset'],
                    ['user_type' => 'Support'],
                ])->find_one($id);
            } else {
                $d = ORM::for_table('tbl_users')->where('root', $admin['id'])->find_one($id);
            }
        }
        if (!$d) {
            $msg .= Lang::T('Data Not Found') . '<br>';
        } else if ($admin['id'] == $id) {
            // nobody changes their own type or status from this form
            $user_type = $d['user_type'];
            // a new password for your own account needs the current one, so a copied session cannot lock you out
            if ($password != '' && !Password::_verify(_post('current_password'), $d['password'])) {
                $msg .= Lang::T('Incorrect Current Password') . '<br>';
            }
        } else if (!in_array($user_type, $assignableTypes($admin['user_type']), true)) {
            $msg .= Lang::T('You do not have permission to assign this user type') . '<br>';
        }

        if ($d['username'] != $username) {
            $c = ORM::for_table('tbl_users')->where('username', $username)->find_one();
            if ($c) {
                $msg .= "<b>$username</b> " . Lang::T('Account already axist') . '<br>';
            }
        }
        run_hook('edit_admin'); #HOOK
        if ($msg == '') {
            if (!empty($_FILES['photo']['name']) && file_exists($_FILES['photo']['tmp_name'])) {
                if (function_exists('imagecreatetruecolor')) {
                    $hash = md5_file($_FILES['photo']['tmp_name']);
                    $subfolder = substr($hash, 0, 2);
                    $folder = $UPLOAD_PATH . DIRECTORY_SEPARATOR . 'photos' . DIRECTORY_SEPARATOR;
                    if (!file_exists($folder)) {
                        mkdir($folder);
                    }
                    $folder = $UPLOAD_PATH . DIRECTORY_SEPARATOR . 'photos' . DIRECTORY_SEPARATOR . $subfolder . DIRECTORY_SEPARATOR;
                    if (!file_exists($folder)) {
                        mkdir($folder);
                    }
                    $imgPath = $folder . $hash . '.jpg';
                    if (!file_exists($imgPath)) {
                        File::resizeCropImage($_FILES['photo']['tmp_name'], $imgPath, 1600, 1600, 100);
                    }
                    if (!file_exists($imgPath . '.thumb.jpg')) {
                        if (_post('faceDetect') == 'yes') {
                            try {
                                $detector = new svay\FaceDetector();
                                $detector->setTimeout(5000);
                                $detector->faceDetect($imgPath);
                                $detector->cropFaceToJpeg($imgPath . '.thumb.jpg', false);
                            } catch (Exception $e) {
                                File::makeThumb($imgPath, $imgPath . '.thumb.jpg', 200);
                            } catch (Throwable $e) {
                                File::makeThumb($imgPath, $imgPath . '.thumb.jpg', 200);
                            }
                        } else {
                            File::makeThumb($imgPath, $imgPath . '.thumb.jpg', 200);
                        }
                    }
                    if (file_exists($imgPath)) {
                        if ($d['photo'] != '' && strpos($d['photo'], 'default') === false) {
                            if (file_exists($UPLOAD_PATH . $d['photo'])) {
                                unlink($UPLOAD_PATH . $d['photo']);
                                if (file_exists($UPLOAD_PATH . $d['photo'] . '.thumb.jpg')) {
                                    unlink($UPLOAD_PATH . $d['photo'] . '.thumb.jpg');
                                }
                            }
                        }
                        $d->photo = '/photos/' . $subfolder . '/' . $hash . '.jpg';
                    }
                    if (file_exists($_FILES['photo']['tmp_name']))
                        unlink($_FILES['photo']['tmp_name']);
                } else {
                    r2(getUrl('settings/app'), 'e', 'PHP GD is not installed');
                }
            }

            $d->username = $username;
            if ($password != '') {
                $password = Password::_crypt($password);
                $d->password = $password;
            }

            $d->fullname = $fullname;
            if (($admin['id']) != $id) {
                $d->user_type = $user_type; // checked against $assignableTypes above
            }
            $d->phone = $phone;
            $d->email = $email;
            $d->city = $city;
            $d->subdistrict = $subdistrict;
            $d->ward = $ward;
            if (isset($_POST['status']) && $admin['id'] != $id && in_array($status, ['Active', 'Inactive'], true)) {
                $d->status = $status;
            }

            // the Agent a Sales account belongs to decides what that Agent can see, so nobody changes it for their own account
            if ($admin['id'] != $id) {
                if ($admin['user_type'] == 'Agent') {
                    // Prevent hacking from form
                    $d->root = $admin['id'];
                } else if ($user_type == 'Sales') {
                    $d->root = $root;
                }
            }

            $d->save();

            _log('[' . $admin['username'] . ']: $username ' . Lang::T('User Updated Successfully'), $admin['user_type'], $admin['id']);
            if ($password != '') {
                $ended = Admin::revokeCookies($id); // the old password's sign-ins end
                $notEnded = Lang::T('The password was changed, but the earlier sign-ins could not be ended. Check that system/cache is writable.');
                if ($admin['id'] == $id) {
                    Admin::removeCookie();
                    if ($ended) {
                        r2(getUrl('admin'), 's', Lang::T('Password changed successfully, Please login again'));
                    }
                    r2(getUrl('admin'), 'w', $notEnded);
                }
                if (!$ended) {
                    r2(getUrl('settings/users-view/') . $id, 'w', $notEnded);
                }
            }
            r2(getUrl('settings/users-view/') . $id, 's', 'User Updated Successfully');
        } else {
            r2(getUrl('settings/users-edit/') . $id, 'e', $msg);
        }
        break;

    case 'change-password':
        run_hook('view_change_password'); #HOOK
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_title', Lang::T('Change Password'));
        $ui->display('admin/change-password.tpl');
        break;

    case 'change-password-post':
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/change-password'), 'e', 'You cannot perform this action in Demo mode');
        }
        $password = _post('password');
        $csrf_token = _post('csrf_token');
        if (!Csrf::check($csrf_token)) {
            r2(getUrl('settings/change-password'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        if ($password != '') {
            $d = ORM::for_table('tbl_users')->where('username', $admin['username'])->find_one();
            run_hook('change_password'); #HOOK
            if ($d) {
                $d_pass = $d['password'];
                if (Password::_verify($password, $d_pass) == true) {
                    $npass = _post('npass');
                    $cnpass = _post('cnpass');
                    if (!Validator::Length($npass, 15, 5)) {
                        r2(getUrl('settings/change-password'), 'e', 'New Password must be 6 to 14 character');
                    }
                    if ($npass != $cnpass) {
                        r2(getUrl('settings/change-password'), 'e', 'Both Password should be same');
                    }

                    $npass = Password::_crypt($npass);
                    $d->password = $npass;
                    $d->save();
                    $ended = Admin::revokeCookies($d['id']); // every sign-in made with the old password ends, API tokens included
                    Admin::removeCookie(); // this one too, before the message and the redirect

                    if ($ended) {
                        _msglog('s', Lang::T('Password changed successfully, Please login again'));
                    } else {
                        _msglog('w', Lang::T('The password was changed, but the earlier sign-ins could not be ended. Check that system/cache is writable.'));
                    }
                    _log('[' . $admin['username'] . ']: Password changed successfully', $admin['user_type'], $admin['id']);

                    r2(getUrl('admin'));
                } else {
                    r2(getUrl('settings/change-password'), 'e', Lang::T('Incorrect Current Password'));
                }
            } else {
                r2(getUrl('settings/change-password'), 'e', Lang::T('Incorrect Current Password'));
            }
        } else {
            r2(getUrl('settings/change-password'), 'e', Lang::T('Incorrect Current Password'));
        }
        break;

    case 'notifications':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        run_hook('view_notifications'); #HOOK
        if (file_exists($UPLOAD_PATH . DIRECTORY_SEPARATOR . "notifications.json")) {
            $ui->assign('_json', json_decode(file_get_contents($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'notifications.json'), true));
        } else {
            $ui->assign('_json', json_decode(file_get_contents($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'notifications.default.json'), true));
        }

        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_default', json_decode(file_get_contents($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'notifications.default.json'), true));
        $ui->assign('_title', Lang::T('Notification Templates'));
        $ui->display('admin/settings/notifications.tpl');
        break;
    case 'notifications-post':
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/notifications'), 'e', 'You cannot perform this action in Demo mode');
        }
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        $csrf_token = _post('csrf_token');
        if (!Csrf::check($csrf_token)) {
            r2(getUrl('settings/notifications'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        file_put_contents($UPLOAD_PATH . "/notifications.json", json_encode($_POST));
        r2(getUrl('settings/notifications'), 's', Lang::T('Settings Saved Successfully'));
        break;
    case 'dbstatus':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }

        $dbc = new mysqli($db_host, $db_user, $db_pass, $db_name);
        if ($result = $dbc->query('SHOW TABLE STATUS')) {
            $tables = array();
            while ($row = $result->fetch_array()) {
                $tables[$row['Name']]['rows'] = ORM::for_table($row["Name"])->count();
                $tables[$row['Name']]['name'] = $row["Name"];
            }
            $ui->assign('tables', $tables);
            run_hook('view_database'); #HOOK
            $ui->display('admin/settings/dbstatus.tpl');
        }
        break;

    case 'dbbackup':
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/dbstatus'), 'e', 'You cannot perform this action in Demo mode');
        }
        if (!in_array($admin['user_type'], ['SuperAdmin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        // only names of tables that exist in this database, and at least one
        $posted = isset($_POST['tables']) && is_array($_POST['tables']) ? array_map('strval', $_POST['tables']) : [];
        $existing = ORM::get_db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $tables = array_values(array_intersect($posted, $existing));
        if (!$tables) {
            r2(getUrl('settings/dbstatus'), 'e', Lang::T('Choose at least one table to back up'));
        }
        set_time_limit(-1);
        header('Pragma: public');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Content-Type: application/force-download');
        header('Content-Type: application/octet-stream');
        header('Content-Type: application/download');
        header('Content-Disposition: attachment;filename="phpnuxbill_' . count($tables) . '_tables_' . date('Y-m-d_H_i') . '.json"');
        header('Content-Transfer-Encoding: binary');
        // the same JSON as json_encode() of every table's rows, written out a row at a time: a large table (logs, transactions)
        // is not held in memory whole. MySQL hands the rows over unbuffered, so they are not all fetched into PHP first either
        $db = ORM::get_db();
        $unbuffered = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($unbuffered) {
            $wasBuffered = $db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        try {
            echo '{';
            foreach ($tables as $i => $table) {
                echo ($i ? ',' : '') . json_encode((string) $table) . ':[';
                $st = $db->prepare('SELECT * FROM `' . str_replace('`', '``', $table) . '`');
                $st->execute();
                $n = 0;
                while (($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                    // encoded before anything is written: a row that cannot be (text that is not valid UTF-8) stops the backup here,
                    // left unfinished on purpose so a restore refuses the file instead of loading part of it
                    $json = json_encode($row);
                    if ($json === false) {
                        $st->closeCursor();
                        _log('Database backup stopped: a row of ' . $table . ' could not be written (' . json_last_error_msg() . ')', 'Error');
                        exit;
                    }
                    echo ($n++ ? ',' : '') . $json;
                }
                $st->closeCursor();
                echo ']';
            }
            echo '}';
        } finally {
            if ($unbuffered) {
                $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $wasBuffered);
            }
        }
        break;
    case 'dbrestore':
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/dbstatus'), 'e', 'You cannot perform this action in Demo mode');
        }
        if (!in_array($admin['user_type'], ['SuperAdmin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        // wipes and refills the database: only from this site's own form, with its token
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::sameOrigin() || !Csrf::check(_post('csrf_token'))) {
            r2(getUrl('settings/dbstatus'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
        }
        if (isset($_FILES['json']['tmp_name']) && file_exists($_FILES['json']['tmp_name'])) {
            $suc = 0;
            $fal = 0;
            $json = json_decode(file_get_contents($_FILES['json']['tmp_name']), true);
            if (!is_array($json)) {
                // before anything is switched off or emptied
                r2(getUrl('settings/dbstatus'), 'e', Lang::T('The file is not a database backup'));
            }
            $knownTables = ORM::get_db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            try {
                ORM::raw_execute("SET FOREIGN_KEY_CHECKS=0;");
            } catch (Throwable $e) {
            } catch (Exception $e) {
            }
            try {
                ORM::raw_execute("SET GLOBAL FOREIGN_KEY_CHECKS=0;");
            } catch (Throwable $e) {
            } catch (Exception $e) {
            }
            // only tables this database has, and only plain table names: the name is part of the TRUNCATE below
            foreach ($json as $table => $records) {
                if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table) || !in_array($table, $knownTables, true) || !is_array($records)) {
                    $fal++;
                    continue;
                }
                ORM::raw_execute("TRUNCATE `$table`;");
                foreach ($records as $rec) {
                    try {
                        $t = ORM::for_table($table)->create();
                        foreach ($rec as $k => $v) {
                            $t->set($k, $v);
                        }
                        if ($t->save()) {
                            $suc++;
                        } else {
                            $fal++;
                        }
                    } catch (Throwable $e) {
                        $fal++;
                    } catch (Exception $e) {
                        $fal++;
                    }
                }
            }
            try {
                ORM::raw_execute("SET FOREIGN_KEY_CHECKS=1;");
            } catch (Throwable $e) {
            } catch (Exception $e) {
            }
            try {
                ORM::raw_execute("SET GLOBAL FOREIGN_KEY_CHECKS=1;");
            } catch (Throwable $e) {
            } catch (Exception $e) {
            }
            if (file_exists($_FILES['json']['tmp_name']))
                unlink($_FILES['json']['tmp_name']);
            r2(getUrl('settings/dbstatus'), 's', "Restored $suc success $fal failed");
        } else {
            r2(getUrl('settings/dbstatus'), 'e', 'Upload failed');
        }
        break;
    case 'language':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
        }
        run_hook('view_add_language'); #HOOK
        if (file_exists($lan_file)) {
            $ui->assign('langs', json_decode(file_get_contents($lan_file), true));
        } else {
            $ui->assign('langs', []);
        }
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_title', Lang::T('Edit Languages'));
        $ui->display('admin/settings/language-add.tpl');
        break;

    case 'lang-post':
        if ($_app_stage == 'Demo') {
            r2(getUrl('settings/dbstatus'), 'e', 'You cannot perform this action in Demo mode');
        }
        $csrf_token = _post('csrf_token');
        if (!Csrf::check($csrf_token)) {
            r2(getUrl('settings/language'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
        }
        file_put_contents($lan_file, json_encode($_POST, JSON_PRETTY_PRINT));
        r2(getUrl('settings/language'), 's', Lang::T('Translation saved Successfully'));
        break;

    case 'maintenance':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
            exit;
        }

        if (_post('save') == 'save') {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/maintenance'), 'e', 'You cannot perform this action in Demo mode');
            }
            $csrf_token = _post('csrf_token');
            if (!Csrf::check($csrf_token)) {
                r2(getUrl('settings/maintenance'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
            }
            $status = isset($_POST['maintenance_mode']) ? 1 : 0; // Checkbox returns 1 if checked, otherwise 0
            $force_logout = isset($_POST['maintenance_mode_logout']) ? 1 : 0; // Checkbox returns 1 if checked, otherwise 0
            // the end date and time ("2026-12-01T09:30" from the form), kept as "2026-12-01 09:30"; anything else is dropped
            $date = '';
            // a value that is not text (maintenance_date[]=...) is refused, not read as blank: that would clear the saved end date
            if (isset($_POST['maintenance_date']) && !is_string($_POST['maintenance_date'])) {
                r2(getUrl('settings/maintenance'), 'e', Lang::T('The maintenance end date or time is not valid'));
            }
            $posted = is_string($_POST['maintenance_date'] ?? null) ? trim($_POST['maintenance_date']) : '';
            if ($posted !== '') {
                // the whole value is checked: a real calendar date and a real time (00:00 to 23:59, seconds as some browsers send
                // them are dropped); date-only input is midnight
                $validDate = false;
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::[0-5]\d(?:\.\d+)?)?)?$/', $posted, $dm)) {
                    $validDate = checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])
                        && (!isset($dm[4]) || ((int) $dm[4] <= 23 && (int) $dm[5] <= 59));
                }
                if (!$validDate) {
                    r2(getUrl('settings/maintenance'), 'e', Lang::T('The maintenance end date or time is not valid'));
                }
                $date = $dm[1] . '-' . $dm[2] . '-' . $dm[3] . ' ' . (isset($dm[4]) ? $dm[4] . ':' . $dm[5] : '00:00');
            }

            $settings = [
                'maintenance_mode' => $status,
                'maintenance_mode_logout' => $force_logout,
                'maintenance_date' => $date
            ];

            foreach ($settings as $key => $value) {
                $d = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
                if ($d) {
                    $d->value = $value;
                    $d->save();
                } else {
                    $d = ORM::for_table('tbl_appconfig')->create();
                    $d->setting = $key;
                    $d->value = $value;
                    $d->save();
                }
            }

            r2(getUrl('settings/maintenance'), 's', Lang::T('Settings Saved Successfully'));
        }
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_c', $config);
        $ui->assign('_title', Lang::T('Maintenance Mode Settings'));
        $ui->display('admin/settings/maintenance-mode.tpl');
        break;

    case 'miscellaneous':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
            exit;
        }
        if (_post('save') == 'save') {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/miscellaneous'), 'e', 'You cannot perform this action in Demo mode');
            }
            $csrf_token = _post('csrf_token');
            if (!Csrf::check($csrf_token)) {
                r2(getUrl('settings/miscellaneous'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
            }
            // only this page's settings, and only those sent: any other posted name (or the token and the button) is not
            // saved as a setting, and one the form no longer has (Router Check, now in Routers > Settings) keeps its value
            $miscKeys = ['new_version_notify', 'allow_phone_otp', 'phone_otp_type', 'allow_email_otp', 'show_bandwidth_plan',
                'hs_auth_method', 'check_customer_online', 'extend_expiry', 'router_check'];
            foreach ($miscKeys as $key) {
                if (!isset($_POST[$key]) || !is_string($_POST[$key])) {
                    continue;
                }
                $value = $_POST[$key];
                if ($key === 'router_check' && !in_array($value, ['0', '1'], true)) {
                    continue;
                }
                $d = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
                if ($d) {
                    $d->value = $value;
                    $d->save();
                } else {
                    $d = ORM::for_table('tbl_appconfig')->create();
                    $d->setting = $key;
                    $d->value = $value;
                    $d->save();
                }
            }

            r2(getUrl('settings/miscellaneous'), 's', Lang::T('Settings Saved Successfully'));
        }
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_c', $config);
        $ui->assign('_title', Lang::T('Miscellaneous Settings'));
        $ui->display('admin/settings/miscellaneous.tpl');
        break;

    case 'redis':
        if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
            exit;
        }

        // Test Connection Action
        if (_post('action') == 'test') {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/redis'), 'e', 'You cannot perform this action in Demo mode');
            }
            $csrf_token = _post('csrf_token');
            if (!Csrf::check($csrf_token)) {
                r2(getUrl('settings/redis'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
            }
            $host = _post('redis_host', '127.0.0.1');
            $port = (int) _post('redis_port', 6379);
            $pass = _post('redis_pass');
            if ($pass === '' || $pass === null) {
                // Retain the stored password when the field is left empty
                $pass = (string) ($config['redis_pass'] ?? '');
            }
            if (isset($_POST['redis_pass_clear'])) {
                $pass = '';
            }
            $res = RedisCache::testConnection($host, $port, $pass);
            if ($res['success']) {
                r2(getUrl('settings/redis'), 's', $res['message']);
            } else {
                r2(getUrl('settings/redis'), 'e', $res['message']);
            }
        }

        // Flush Cache Action
        if (_post('action') == 'flush') {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/redis'), 'e', 'You cannot perform this action in Demo mode');
            }
            $csrf_token = _post('csrf_token');
            if (!Csrf::check($csrf_token)) {
                r2(getUrl('settings/redis'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
            }
            $count = RedisCache::flushAll();
            r2(getUrl('settings/redis'), 's', Lang::T('Redis Cache cleared successfully. Flushed keys: ') . $count);
        }

        // Save Settings Action
        if (_post('save') == 'save') {
            if ($_app_stage == 'Demo') {
                r2(getUrl('settings/redis'), 'e', 'You cannot perform this action in Demo mode');
            }
            $csrf_token = _post('csrf_token');
            if (!Csrf::check($csrf_token)) {
                r2(getUrl('settings/redis'), 'e', Lang::T('Invalid or Expired CSRF Token') . ".");
            }

            $settings = [
                'redis_enabled' => isset($_POST['redis_enabled']) ? 1 : 0,
                'redis_host' => trim(_post('redis_host', '127.0.0.1')),
                'redis_port' => (int) _post('redis_port', 6379),
                'redis_pass' => isset($_POST['redis_pass_clear'])
                    ? ''
                    : (_post('redis_pass', '') !== '' ? _post('redis_pass', '') : (string) ($config['redis_pass'] ?? '')),
                'redis_cache_dashboard' => isset($_POST['redis_cache_dashboard']) ? 1 : 0,
                'redis_dashboard_ttl' => max(5, (int) _post('redis_dashboard_ttl', 60)),
                'redis_cache_radius' => isset($_POST['redis_cache_radius']) ? 1 : 0,
                'redis_radius_ttl' => max(5, (int) _post('redis_radius_ttl', 60)),
            ];

            foreach ($settings as $key => $value) {
                $d = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
                if ($d) {
                    $d->value = $value;
                    $d->save();
                } else {
                    $d = ORM::for_table('tbl_appconfig')->create();
                    $d->setting = $key;
                    $d->value = $value;
                    $d->save();
                }
            }

            r2(getUrl('settings/redis'), 's', Lang::T('Redis Settings Saved Successfully'));
        }

        $stats = RedisCache::getStats();
        $csrf_token = Csrf::generateAndStoreToken();
        $ui->assign('csrf_token', $csrf_token);
        $ui->assign('_c', $config);
        $ui->assign('stats', $stats);
        $ui->assign('_title', Lang::T('Redis Cache Settings'));
        $ui->display('admin/settings/redis.tpl');
        break;

    default:
        $ui->display('admin/404.tpl');
}
